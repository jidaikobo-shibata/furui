<?php
/**
 * Furui\FileAudit
 *
 * @package    part of Furui
 * @author     Jidaikobo Inc.
 * @license    GPL2
 * @copyright  Jidaikobo Inc.
 * @link       https://www.jidaikobo.com
 */
namespace Furui;

class FileAudit
{
	// public
	public static $modified_important_files_in_doc_root = array();
	public static $increased_in_doc_root                = array();
	public static $added_same_executables               = array();
	public static $added_different_executables          = array();
	public static $added_modified_maybe_non_executables = array();
	public static $modified_same_executables            = array();
	public static $modified_different_executables       = array();
	public static $deleted_files                        = array();

	// public update date
	public static $core_upgrade_datetime   = '';
	public static $plugin_install_datetime = array();
	public static $plugin_upgrade_datetime = array();
	public static $theme_upgrade_datetime  = array();

	// private files
	private static $current_files  = array();
	private static $past_files     = array();
	private static $snapshot_dir   = 'furui';
	private static $snapshot_file  = 'file-list.php';
	private static $snapshot_guard = "<?php exit; ?>\n";
	private static $snapshot_directory_path = null;
	private static $hash_extensions = array(
		'php',
		'phtml',
		'phar',
		'js',
		'html',
		'htm',
		'htaccess',
		'conf',
		'inc',
		'sh',
		'pl',
		'py',
		'cgi',
	);

	// private modified files
	private static $modified_all       = array();
	private static $modified_same      = array();
	private static $modified_different = array();
	private static $added_all          = array();
	private static $added_same         = array();
	private static $added_different    = array();

	// private important files
	private static $important_files = array(
		ABSPATH.'index.php',
		ABSPATH.'wp-blog-header.php',
		ABSPATH.'wp-load.php',
		ABSPATH.'wp-config.php',
		ABSPATH.'wp-settings.php',
		ABSPATH.'.htaccess',
	);

	/**
	 * check
	 * @return Void
	 */
	public static function check()
	{
		// set past/current file list
		static::setPastFiles();
		static::scanCurrentFiles();

		// at the first run (= install)
		if (empty(self::$past_files))
		{
			static::saveCurrentFiles();
			static::deleteLegacyTransient();
			return;
		}

		// set update Year/Month/Date/Hour
		static::setUpdateDatetime();

		// record check time after get latest check time to compare
		Option::update('furui_latest_check_time', self::dateString(time()));
		Option::update('furui_latest_check_utime', self::getLocaltime(time()));

		// check modified files
		self::setModified();

		// modifying important files in document root
		self::setModifiedImportantFilesInDocRoot();

		// Increase of files in document root
		self::setIncreasedInDocRoot();

		// Increase of files
		self::setAdded();

		// Deletion of files
		self::setDeleted();

		// Increasing and changing executables/non-executables files
		self::setExecutables();

		// nothing to notify and update log
		if (empty(self::$modified_all + self::$added_all + self::$deleted_files))
		{
			static::saveCurrentFiles();
			static::deleteLegacyTransient();
			return;
		}

		// record result
		Option::update('furui_latest_diff_found', true);

		// update log
		FileAuditDb::update();

		// send mail to notify
		FileAuditMail::sendmail();

		// update file snapshot after detecting and recording changes
		static::saveCurrentFiles();
		static::deleteLegacyTransient();
	}

	/**
	 * date string
	 *
	 * @param Integer $unixtime
	 * @return String
	 */
	public static function dateString($unixtime)
	{
		$date_time_format = get_option('date_format').' '.get_option('time_format');
		return wp_date($date_time_format, $unixtime);
	}

	/**
	 * set current files
	 * @return Void
	 */
	public static function setCurrentFiles()
	{
		static::scanCurrentFiles();
		static::saveCurrentFiles();
		static::deleteLegacyTransient();
	}

	/**
	 * scan current files
	 * @return Void
	 */
	private static function scanCurrentFiles()
	{
		self::$current_files = self::simplify(self::scan(ABSPATH));
	}

	/**
	 * save current files
	 * @return Bool
	 */
	private static function saveCurrentFiles()
	{
		$path = self::getSnapshotFilePath();
		if (empty($path) || ! self::ensureSnapshotDirectory()) return false;

		$json = wp_json_encode(self::$current_files);
		if ( ! is_string($json)) return false;

		return file_put_contents(
			$path,
			self::$snapshot_guard.$json,
			LOCK_EX
		) !== false;
	}

	/**
	 * set update datetime
	 * @return Void
	 */
	private static function setUpdateDatetime()
	{
		// system upgrade date
		$tmp_core_upgrade_datetime = get_option('furui_core_upgrade_datetime');
		self::$core_upgrade_datetime = isset($tmp_core_upgrade_datetime['core']) ?
													 $tmp_core_upgrade_datetime['core'] :
													 false;

		// use mtime of version.php instaed of upgrader_process_complete hook's time
		// (= WordPress installed time)
		if (self::$core_upgrade_datetime == false)
		{
			$config_path = ABSPATH.'wp-includes/version.php';
			$config_path = file_exists($config_path) ? $config_path : dirname(ABSPATH).'/wp-config.php';
			$config_mtime = filemtime($config_path);
			self::$core_upgrade_datetime = $config_mtime ? wp_date('Y-m-d H:i:s', $config_mtime) : false;
		}

		// plugin install dates
		$tmp_plugin_install_datetime = get_option('furui_plugin_install_datetime');
		self::$plugin_install_datetime = is_array($tmp_plugin_install_datetime) ?
															 $tmp_plugin_install_datetime :
															 array();

		// plugin upgrade dates
		$tmp_plugin_upgrade_datetime = get_option('furui_plugin_upgrade_datetime');
		self::$plugin_upgrade_datetime = is_array($tmp_plugin_upgrade_datetime) ?
															 $tmp_plugin_upgrade_datetime :
															 array();

		// theme upgrade dates
		$tmp_theme_upgrade_datetime = get_option('furui_theme_upgrade_datetime');
		self::$theme_upgrade_datetime = is_array($tmp_theme_upgrade_datetime) ?
															 $tmp_theme_upgrade_datetime :
															 array();
	}

	/**
	 * set past files
	 * @return Void
	 */
	private static function setPastFiles()
	{
		$past_files = self::loadSnapshot();
		if ( ! empty($past_files))
		{
			self::$past_files = $past_files;
			return;
		}

		$legacy_files = get_transient('furui_file_list');
		self::$past_files = is_array($legacy_files) ? self::normalizeFileList($legacy_files) : array();
	}

	/**
	 * load snapshot
	 * @return Array
	 */
	private static function loadSnapshot()
	{
		$path = self::getSnapshotFilePath();
		if (empty($path) || ! is_readable($path)) return array();

		$contents = file_get_contents($path);
		if ( ! is_string($contents)) return array();

		if (strpos($contents, self::$snapshot_guard) === 0)
		{
			$contents = substr($contents, strlen(self::$snapshot_guard));
		}

		$files = json_decode($contents, true);
		return is_array($files) ? self::normalizeFileList($files) : array();
	}

	/**
	 * delete legacy transient
	 * @return Void
	 */
	private static function deleteLegacyTransient()
	{
		delete_transient('furui_file_list');
	}

	/**
	 * get snapshot directory path
	 * @return String|Bool
	 */
	private static function getSnapshotDirectoryPath()
	{
		if (self::$snapshot_directory_path !== null) return self::$snapshot_directory_path;

		$upload_dir = wp_upload_dir(null, false);
		if ( ! empty($upload_dir['error']) || empty($upload_dir['basedir'])) return false;

		self::$snapshot_directory_path = trailingslashit($upload_dir['basedir']).self::$snapshot_dir;
		return self::$snapshot_directory_path;
	}

	/**
	 * get snapshot file path
	 * @return String|Bool
	 */
	private static function getSnapshotFilePath()
	{
		$dir = self::getSnapshotDirectoryPath();
		if (empty($dir)) return false;

		return trailingslashit($dir).self::$snapshot_file;
	}

	/**
	 * ensure snapshot directory
	 * @return Bool
	 */
	private static function ensureSnapshotDirectory()
	{
		$dir = self::getSnapshotDirectoryPath();
		if (empty($dir)) return false;

		if ( ! wp_mkdir_p($dir)) return false;

		$index_path = trailingslashit($dir).'index.php';
		if ( ! file_exists($index_path))
		{
			file_put_contents($index_path, "<?php\n// Silence is golden.\n", LOCK_EX);
		}

		$htaccess_path = trailingslashit($dir).'.htaccess';
		if ( ! file_exists($htaccess_path))
		{
			file_put_contents(
				$htaccess_path,
				"<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n".
				"<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
				LOCK_EX
			);
		}

		return true;
	}

	/**
	 * scan
	 * thx https://php-archive.net/php/file-tree/
	 * @param String $dir
	 * @return Array
	 */
	private static function scan($dir)
	{
		$list = array();
		$files = scandir($dir);
		foreach($files as $file){
			if($file == '.' || $file == '..')
			{
				continue;
			}
			else if (is_link($dir.$file))
			{
				if (self::isSnapshotPath($dir.$file)) continue;
				$list[$dir.$file] = self::getFileMeta($dir.$file);
			}
			else if (is_file($dir.$file))
			{
				if (self::isSnapshotPath($dir.$file)) continue;
				$list[$dir.$file] = self::getFileMeta($dir.$file);
			}
			else if(is_dir($dir.$file))
			{
				if (self::isSnapshotPath($dir.$file.DIRECTORY_SEPARATOR)) continue;
				$list[$dir.$file.DIRECTORY_SEPARATOR] = self::getFileMeta($dir.$file);
				$list = array_merge($list, self::scan($dir.$file.DIRECTORY_SEPARATOR));
			}
		}
		return $list;
	}

	/**
	 * get file meta
	 * @param String $path
	 * @return Array
	 */
	private static function getFileMeta($path)
	{
		$mtime = filemtime($path);
		$size = is_file($path) ? filesize($path) : null;

		$meta = array(
			'type'  => is_dir($path) ? 'dir' : 'file',
			'mtime' => $mtime === false ? 0 : $mtime,
			'size'  => $size === false ? null : $size,
		);

		if (is_link($path))
		{
			$meta['type'] = 'link';
			$meta['target'] = readlink($path);
		}

		if (self::shouldHashFile($path))
		{
			$hash = hash_file('sha256', $path);
			if (is_string($hash)) $meta['hash'] = $hash;
		}

		return $meta;
	}

	/**
	 * normalize file list
	 * @param Array $files
	 * @return Array
	 */
	private static function normalizeFileList($files)
	{
		$normalized = array();
		foreach ($files as $path => $meta)
		{
			$normalized[$path] = self::normalizeFileMeta($path, $meta);
		}

		return $normalized;
	}

	/**
	 * normalize file meta
	 * @param String $path
	 * @param Mixed $meta
	 * @return Array
	 */
	private static function normalizeFileMeta($path, $meta)
	{
		if (is_array($meta))
		{
			$normalized = $meta;
			$normalized['type'] = isset($normalized['type']) ? $normalized['type'] : (is_dir($path) ? 'dir' : 'file');
			$normalized['mtime'] = isset($normalized['mtime']) ? intval($normalized['mtime']) : 0;
			$normalized['size'] = array_key_exists('size', $normalized) ? $normalized['size'] : null;
			return $normalized;
		}

		return array(
			'type'  => is_dir($path) ? 'dir' : 'file',
			'mtime' => intval($meta),
			'size'  => null,
		);
	}

	/**
	 * should hash file
	 * @param String $path
	 * @return Bool
	 */
	private static function shouldHashFile($path)
	{
		if ( ! is_file($path) || ! is_readable($path)) return false;

		$filename = basename($path);
		if ($filename == '.htaccess') return true;

		$ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
		return in_array($ext, self::$hash_extensions);
	}

	/**
	 * get meta mtime
	 * @param Mixed $meta
	 * @return Integer
	 */
	private static function getMetaMtime($meta)
	{
		if (is_array($meta) && isset($meta['mtime'])) return intval($meta['mtime']);
		return intval($meta);
	}

	/**
	 * check changed meta
	 * @param Mixed $past_meta
	 * @param Mixed $current_meta
	 * @return Bool
	 */
	private static function isChangedMeta($past_meta, $current_meta)
	{
		$past_meta = self::normalizeFileMeta('', $past_meta);
		$current_meta = self::normalizeFileMeta('', $current_meta);

		if ($past_meta['type'] !== $current_meta['type']) return true;
		if ($past_meta['mtime'] !== $current_meta['mtime']) return true;

		if (
			isset($past_meta['target'], $current_meta['target']) &&
			$past_meta['target'] !== $current_meta['target']
		) return true;

		if (
			isset($past_meta['size'], $current_meta['size']) &&
			$past_meta['size'] !== $current_meta['size']
		) return true;

		if (
			isset($past_meta['hash'], $current_meta['hash']) &&
			$past_meta['hash'] !== $current_meta['hash']
		) return true;

		return false;
	}

	/**
	 * convert file list values to mtimes
	 * @param Array $files
	 * @return Array
	 */
	private static function fileListToMtimes($files)
	{
		foreach ($files as $path => $meta)
		{
			$files[$path] = self::getMetaMtime($meta);
		}

		return $files;
	}

	/**
	 * check snapshot path
	 * @param String $path
	 * @return Bool
	 */
	private static function isSnapshotPath($path)
	{
		$dir = self::getSnapshotDirectoryPath();
		if (empty($dir)) return false;

		$dir = trailingslashit($dir);
		return strpos($path, $dir) === 0;
	}

	/**
	 * Simplify file list array
	 * @param Array $arr
	 * @return Array
	 */
	private static function simplify($arr)
	{
		// ignore specified strings
		$strings = explode("\n", get_option('furui_ignore_specified_strings'));
		$strings = array_map('trim', $strings);

		foreach ($strings as $string)
		{
			if (empty($string)) continue;
			$arr = self::removeSpecifiedPath($arr, $string, ARRAY_FILTER_USE_KEY);
		}

		return $arr;
	}

	/**
	 * remove specified path
	 * @param Array $arr
	 * @param String $path
	 * @param Integer $mode | 0 check value only
	 * @return Array
	 */
	private static function removeSpecifiedPath($arr, $path, $mode = 0)
	{
		return array_filter($arr, function($v) use ($path) {return strpos($v, $path) === false;}, $mode);
	}

	/**
	 * get specified path
	 * @param Array $arr
	 * @param String $path
	 * @return Array
	 */
	private static function getSpecifiedPath($arr, $path)
	{
		return array_filter($arr, function($v) use ($path) {return strpos($v, $path) !== false;});
	}

	/**
	 * get specified extension
	 * @param Array $arr
	 * @param String $ext
	 * @return Array
	 */
	private static function getSpecifiedExtension($arr, $ext)
	{
		return array_filter(
			$arr,
			function($v) use ($ext) {
				return substr($v, 0 - strlen($ext)) == $ext;
			},
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * get document root files
	 * @param Array $arr
	 * @return Array
	 */
	private static function getDocumentRootFiles($arr)
	{
		return array_filter(
			$arr,
			function($v) {
				return substr_count(ABSPATH, '/') === substr_count($v, '/');
			},
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * get document root directories
	 * @param Array $arr
	 * @return Array
	 */
	private static function getDocumentRootDirectories($arr)
	{
		return array_filter(
			$arr,
			function($v) {
				if ( ! is_dir($v)) return false;
				return substr_count(ABSPATH, '/') + 1 === substr_count($v, '/');
			},
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * get dotfiles
	 * @param Array $arr
	 * @return Array
	 */
	private static function getDotfiles($arr)
	{
		return array_filter($arr, function($v) {
			$file = substr($v, strrpos($v, '/') + 1);
			return substr($file, 0, 1) == '.';
		});
	}

	/**
	 * get modified
	 * @return Array
	 */
	private static function setModified()
	{
		// set modified
		foreach (self::$past_files as $past_file_path => $past_file_meta)
		{
			// ignore deleted files
			if ( ! array_key_exists($past_file_path, self::$current_files)) continue;

			// ignore directory
			// Folder updates are not checked because they are affected by updates to content such as images.
			if (is_dir($past_file_path)) continue;

			$current_file_meta = self::$current_files[$past_file_path];
			if ( ! self::isChangedMeta($past_file_meta, $current_file_meta)) continue;
			$current_file_mtime = self::getMetaMtime($current_file_meta);

			// set modified_all
			self::$modified_all[$past_file_path] = $current_file_mtime;

			// set modified_same or modified_different
			$is_same = self::isSameDatetime($past_file_path, $current_file_mtime);

			// store data
			if ($is_same)
			{
				self::$modified_same[$past_file_path] = $current_file_mtime;
			}
			else
			{
				self::$modified_different[$past_file_path] = $current_file_mtime;
			}
		}
	}

	/**
	 * Set modified Important Files in Document Root
	 * @return Void
	 */
	private static function setModifiedImportantFilesInDocRoot()
	{
		foreach (self::$important_files as $path)
		{
			if (array_key_exists($path, self::$modified_all))
			{
				self::$modified_important_files_in_doc_root[$path] = self::$modified_all[$path];
			}
		}
	}

	/**
	 * set Increased files or directory of Document Root
	 * @return Void
	 */
	private static function setIncreasedInDocRoot()
	{
		$past_doc_root = self::getDocumentRootFiles(self::$past_files);
		$past_doc_root = array_merge(
			$past_doc_root,
			self::getDocumentRootDirectories(self::$past_files)
		);

		$current_doc_root = self::getDocumentRootFiles(self::$current_files);
		$current_doc_root = array_merge(
			$current_doc_root,
			self::getDocumentRootDirectories(self::$current_files)
		);

		// set
		self::$increased_in_doc_root = self::fileListToMtimes(array_diff_key($current_doc_root, $past_doc_root));
	}

	/**
	 * set Added files
	 * @return Void
	 */
	private static function setAdded()
	{
		self::$added_all = array_diff_key(self::$current_files, self::$past_files);

		foreach (self::$added_all as $file_path => $file_meta)
		{
			$file_mtime = self::getMetaMtime($file_meta);
			self::$added_all[$file_path] = $file_mtime;

			// set modified_same or modified_different
			$is_same = self::isSameDatetime($file_path, $file_mtime);

			// store data
			if ($is_same)
			{
				self::$added_same[$file_path] = $file_mtime;
			}
			else
			{
				self::$added_different[$file_path] = $file_mtime;
			}
		}
	}

	/**
	 * set Deleted files
	 * @return Void
	 */
	private static function setDeleted()
	{
		self::$deleted_files = self::fileListToMtimes(
			array_diff_key(self::$past_files, self::$current_files)
		);
	}

	/**
	 * check within a few minutes
	 * @param String $target_udatetime | unixtime
	 * @param String $criteria_datetime | datetime string
	 * @return Bool
	 */
	private static function isWithinAFewMinutes($target_udatetime, $criteria_datetime)
	{
		$target_udatetime = self::getLocaltime($target_udatetime);
		$before_utime = strtotime($criteria_datetime) - 60;
		$after_utime  = strtotime($criteria_datetime) + 300;

		// error_log('criteria_datetime: '.$criteria_datetime);
		// error_log('target_udatetime: '.date('Y-m-d H:i:s', $target_udatetime));
		// error_log('before_utime: '.date('Y-m-d H:i:s', $before_utime));
		// error_log('after_utime: '.date('Y-m-d H:i:s', $after_utime));
		// error_log('result: '.$before_utime <= $target_udatetime && $after_utime >= $target_udatetime);

		return $before_utime <= $target_udatetime && $after_utime >= $target_udatetime;
	}

	/**
	 * check same datetime
	 * @param String $file_path
	 * @param String $file_mtime
	 * @return Bool
	 */
	private static function isSameDatetime($file_path, $file_mtime)
	{
		$is_same = null;

		// check plugin install
		foreach (self::$plugin_install_datetime as $plugin_name => $install_date)
		{
			$haystack = WP_PLUGIN_DIR.'/'.dirname($file_path);
			$needle = '/'.$plugin_name;
			// use upgrade check not install check when upgrade record exists
			if (array_key_exists($plugin_name, self::$plugin_upgrade_datetime)) continue;
			if (strpos($haystack, $needle) === false) continue;
			$is_same = self::isWithinAFewMinutes($file_mtime, $install_date);
		}

		// error_log('----');
		// error_log(is_null($is_same) ? 'null' : 'not null');

		// check plugin update
		if (is_null($is_same))
		{
			foreach (self::$plugin_upgrade_datetime as $plugin_name => $upgrade_date)
			{
				$haystack = WP_PLUGIN_DIR.'/'.dirname($file_path);
				$needle = '/'.$plugin_name;
				if (strpos($haystack, $needle) === false) continue;
				$is_same = self::isWithinAFewMinutes($file_mtime, $upgrade_date);
			}
		}

		// check theme update
		if (is_null($is_same))
		{
			foreach (self::$theme_upgrade_datetime as $theme_name => $upgrade_date)
			{
				if (strpos($file_path, '/'.$theme_name) === false) continue;
				$is_same = self::isWithinAFewMinutes($file_mtime, $upgrade_date);
			}
		}

		// maybe core update
		$is_same = is_null($is_same) ?
						 self::isWithinAFewMinutes($file_mtime, self::$core_upgrade_datetime) :
						 $is_same;

		return $is_same;
	}

	/**
	 * set executables
	 * @return Void
	 */
	private static function setExecutables()
	{
		$exts = array(
			'php', 'js',  'sh',  'pl',  'py',  'exe', 'bat', 'pif',
			'scr', 'vbs', 'wsf', 'wsh', 'hta', 'html', 'htm'
		);
		$added_executables = array();
		foreach ($exts as $ext)
		{
			$ext = '.'.$ext;
			// added
			$added_executables = array_merge(
				$added_executables,
				self::getSpecifiedExtension(self::$added_all, $ext)
			);
			self::$added_same_executables = array_merge(
				self::$added_same_executables,
				self::getSpecifiedExtension(self::$added_same, $ext)
			);
			self::$added_different_executables = array_merge(
				self::$added_different_executables,
				self::getSpecifiedExtension(self::$added_different, $ext)
			);
			// mod
			self::$modified_same_executables = array_merge(
				self::$modified_same_executables,
				self::getSpecifiedExtension(self::$modified_same, $ext)
			);
			self::$modified_different_executables = array_merge(
				self::$modified_different_executables,
				self::getSpecifiedExtension(self::$modified_different, $ext)
			);
		}

		// set maybe non executables
		$added_maybe_non_executables = array_diff_key(
			self::$added_all,
			$added_executables
		);
		$modified_same_maybe_non_executables = array_diff_key(
			self::$modified_same,
			self::$modified_same_executables
		);
		$modified_different_maybe_non_executables = array_diff_key(
			self::$modified_different,
			self::$modified_different_executables
		);
		$added_modified_maybe_non_executables = array_merge(
			$added_maybe_non_executables,
			$modified_same_maybe_non_executables,
			$modified_different_maybe_non_executables,
		);
		self::$added_modified_maybe_non_executables = array_diff_key(
			$added_modified_maybe_non_executables,
			self::$increased_in_doc_root
		);
	}

	/**
	 * get local unixtime
	 * for lower compatible
	 *
	 * @param Integer $unixtime
	 * @return Integer
	 */
	private static function getLocaltime($unixtime)
	{
		return $unixtime + (HOUR_IN_SECONDS * get_option('gmt_offset'));
	}
}
