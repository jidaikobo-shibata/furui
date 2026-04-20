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

	// public update date
	public static $core_upgrade_datetime   = '';
	public static $plugin_install_datetime = array();
	public static $plugin_upgrade_datetime = array();
	public static $theme_upgrade_datetime  = array();

	// private files
	private static $current_files  = array();
	private static $past_files     = array();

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
		static::setCurrentFiles();

		// at the first run (= install)
		if (empty(self::$past_files)) return;

		// set update Year/Month/Date/Hour
		static::setUpdateDatetime();

		// record check time after get latest check time to compare
		update_option('furui_latest_check_time', self::dateString(time()));
		update_option('furui_latest_check_utime', self::getLocaltime(time()));

		// check modified files
		self::setModified();

		// modifying important files in document root
		self::setModifiedImportantFilesInDocRoot();

		// Increase of files in document root
		self::setIncreasedInDocRoot();

		// Increase of files
		self::setAdded();

		// Increasing and changing executables/non-executables files
		self::setExecutables();

		// nothing to notify and update log
		if (empty(self::$modified_all + self::$added_all)) return;

		// record result
		update_option('furui_latest_diff_found', true);

		// update log
		FileAuditDb::update();

		// send mail to notify
		FileAuditMail::sendmail();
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
		self::$current_files = self::simplify(self::scan(ABSPATH));
		set_transient('furui_file_list', self::$current_files);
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
		$past_files = get_transient('furui_file_list');
		self::$past_files = $past_files === false ? array() : $past_files;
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
			else if (is_file($dir.$file))
			{
				$list[$dir.$file] = filemtime($dir.$file);
			}
			else if(is_dir($dir.$file))
			{
				$list[$dir.$file.DIRECTORY_SEPARATOR] = filemtime($dir.$file);
				$list = array_merge($list, self::scan($dir.$file.DIRECTORY_SEPARATOR));
			}
		}
		return $list;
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
		foreach (self::$past_files as $past_file_path => $past_file_mtime)
		{
			// ignore deleted files
			if ( ! array_key_exists($past_file_path, self::$current_files)) continue;

			// ignore directory
			// Folder updates are not checked because they are affected by updates to content such as images.
			if (is_dir($past_file_path)) continue;

			// there are no changes at modified time
			$current_file_mtime = self::$current_files[$past_file_path];
			if ($current_file_mtime == $past_file_mtime) continue;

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
		self::$increased_in_doc_root = array_diff_key($current_doc_root, $past_doc_root);
	}

	/**
	 * set Added files
	 * @return Void
	 */
	private static function setAdded()
	{
		self::$added_all = array_diff_key(self::$current_files, self::$past_files);
		// $deleted = array_diff_key($past_files, $current_files);

		foreach (self::$added_all as $file_path => $file_mtime)
		{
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
