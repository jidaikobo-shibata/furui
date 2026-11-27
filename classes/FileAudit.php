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
	public const VERIFIED_UPDATE = 'verified-update';
	public const VERIFIED_MEDIA = 'verified-media';
	public const VERIFIED_TRANSLATION = 'verified-translation';
	public const BACKUP_CLEANUP = 'backup-cleanup';
	public const INFORMATIONAL_CATEGORIES = [
		self::VERIFIED_UPDATE,
		self::VERIFIED_MEDIA,
		self::VERIFIED_TRANSLATION,
		self::BACKUP_CLEANUP,
	];
	// public
	public static $modified_important_files_in_doc_root = array();
	public static $increased_in_doc_root                = array();
	public static $added_same_executables               = array();
	public static $added_different_executables          = array();
	public static $added_modified_maybe_non_executables = array();
	public static $modified_same_executables            = array();
	public static $modified_different_executables       = array();
	public static $deleted_files                        = array();

	public static $verified_plugin_updates = array();
	public static $verified_media_uploads = array();
	public static $verified_translations = array();
	private static $backup_cleanup = array();

	// public update date
	public static $core_upgrade_datetime   = '';
	public static $plugin_install_datetime = array();
	public static $plugin_upgrade_datetime = array();
	public static $theme_upgrade_datetime  = array();

	// private files
	private static $snapshot_time = 0;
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

	public static function getFileChanges(): array
	{
		return array(
			'level2-1' => self::$modified_important_files_in_doc_root,
			'level2-2' => self::$increased_in_doc_root,
			'level2-3' => self::$added_different_executables,
			'level2-4' => self::$modified_different_executables,
			'level2-5' => self::$deleted_files,
			'level1-1' => self::$added_same_executables,
			'level1-2' => self::$modified_same_executables,
			'level1-3' => self::$added_modified_maybe_non_executables,
			self::VERIFIED_UPDATE => self::$verified_plugin_updates,
			self::VERIFIED_MEDIA => self::$verified_media_uploads,
			self::VERIFIED_TRANSLATION => self::$verified_translations,
			self::BACKUP_CLEANUP => self::$backup_cleanup,
		);
	}

	/**
	 * Each risk level appears at most once, even when several categories are present.
	 */
	public static function getRiskLevels(array $changes): array
	{
		$levels = array();
		foreach ($changes as $category => $paths) {
			if (empty($paths) || ! preg_match('/^level([12])-/', (string) $category, $matches)) {
				continue;
			}
			$level = (int) $matches[1];
			$levels[$level] = $level;
		}
		return array_values($levels);
	}

	/**
	 * check
	 * @return Void
	 */
	public static function check()
	{
		self::withAuditLock(static function () {
			PluginUpdateEvidence::migrateLegacyEvidence();
			self::runAudit();
		});
	}

	private static function withAuditLock(callable $callback): void
	{
		global $wpdb;
		static $running = false;
		if ($running) return;
		$lock = 'furui_' . substr(hash('sha256', DB_NAME . ':' . $wpdb->prefix), 0, 56);
		$result = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock));
		if ((string) $result !== '1') {
			if ($result === null) Option::update('furui_audit_failed', true);
			return;
		}
		$running = true;
		try {
			$callback();
		} finally {
			$running = false;
			$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
		}
	}

	private static function runAudit(): void
	{
		self::$verified_plugin_updates = array();
		self::$verified_media_uploads = array();
		self::$verified_translations = array();

		// set past/current file list
		if (! self::setPastFiles() || ! self::scanCurrentFiles()) return;

		// at the first run (= install)
		if (empty(self::$past_files))
		{
			self::finishAudit(false);
			return;
		}

		// set update Year/Month/Date/Hour
		static::setUpdateDatetime();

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

		$hasUnverifiedChanges = ! empty(self::$modified_all + self::$added_all + self::$deleted_files);
		$hasChanges = $hasUnverifiedChanges || self::$verified_plugin_updates || self::$verified_media_uploads || self::$verified_translations || self::$backup_cleanup;
		if ($hasChanges && ! FileAuditDb::update()) {
			Option::update('furui_audit_failed', true);
			return;
		}

		// A completed audit has a persisted snapshot and, if needed, a log entry.
		if (self::finishAudit($hasUnverifiedChanges) && $hasChanges) {
			FileAuditMail::sendmail();
		}
	}

	private static function finishAudit(bool $hasUnverifiedChanges): bool
	{
		if (! self::saveCurrentFiles()) {
			Option::update('furui_audit_failed', true);
			return false;
		}

		$now = time();
		Option::update('furui_latest_check_time', self::dateString($now));
		Option::update('furui_latest_check_utime', self::getLocaltime($now));
		Option::update('furui_latest_diff_found', $hasUnverifiedChanges);
		Option::update('furui_audit_failed', false);
		return true;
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
		self::withAuditLock(static function () {
			self::createSnapshot();
		});
	}

	private static function createSnapshot(): void
	{
		if (self::scanCurrentFiles() && ! self::saveCurrentFiles()) {
			Option::update('furui_audit_failed', true);
		}
	}

	public static function initializeSnapshot(): void
	{
		self::withAuditLock(static function () {
			if (self::setPastFiles() && empty(self::$past_files)) {
				self::createSnapshot();
			}
		});
	}

	private static function scanCurrentFiles(): bool
	{
		$files = self::scan(ABSPATH);
		if ($files === null) {
			Option::update('furui_audit_failed', true);
			return false;
		}
		self::$current_files = self::simplify($files);
		return true;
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

		$temporaryPath = dirname($path).'/'.wp_generate_uuid4().'.php';
		$contents = self::$snapshot_guard.$json;
		if (file_put_contents($temporaryPath, $contents, LOCK_EX) !== strlen($contents) ||
			! rename($temporaryPath, $path)) {
			if (is_file($temporaryPath)) {
				unlink($temporaryPath);
			}
			return false;
		}

		Option::update('furui_snapshot_initialized', '1');
		return true;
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
	private static function setPastFiles(): bool
	{
		self::$snapshot_time = 0;
		self::$past_files = array();
		$path = self::getSnapshotFilePath();
		if (!$path) return self::snapshotFailure();

		if (file_exists($path) || is_link($path)) {
			if (is_link($path) || !is_file($path) || !is_readable($path)) {
				return self::snapshotFailure();
			}
			$contents = @file_get_contents($path);
			$mtime = @filemtime($path);
			if (!is_string($contents) || $mtime === false) return self::snapshotFailure();
			if (strpos($contents, self::$snapshot_guard) === 0) {
				$contents = substr($contents, strlen(self::$snapshot_guard));
			}
			$files = json_decode($contents, true);
			if (!self::validSnapshot($files)) return self::snapshotFailure();
			self::$past_files = self::normalizeFileList($files);
			self::$snapshot_time = $mtime;
			Option::update('furui_snapshot_initialized', '1');
			return true;
		}

		if (get_option('furui_snapshot_initialized')) return self::snapshotFailure();

		// Import legacy state only before a file-based snapshot has been established.
		$legacy = get_option('furui_storage_version') === '1'
			? get_option('_transient_furui_file_list')
			: get_transient('furui_file_list');
		if ($legacy !== false) {
			if (!self::validSnapshot($legacy)) return self::snapshotFailure();
			self::$past_files = self::normalizeFileList($legacy);
			return true;
		}

		return !get_option('furui_latest_check_time') || self::snapshotFailure();
	}

	private static function validSnapshot($files): bool
	{
		if (!is_array($files) || !$files) return false;
		foreach ($files as $path => $meta) {
			if (!is_string($path) || strpos($path, ABSPATH) !== 0) return false;
			if (is_array($meta)) {
				if (!isset($meta['mtime']) || !is_numeric($meta['mtime'])) return false;
				if (isset($meta['type']) && !in_array($meta['type'], ['file', 'dir', 'link'], true)) return false;
			} elseif (!is_numeric($meta)) {
				return false;
			}
		}
		return true;
	}

	private static function snapshotFailure(): bool
	{
		Option::update('furui_audit_failed', true);
		return false;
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
	 * @return array|null Null indicates an incomplete scan.
	 */
	private static function scan($dir): ?array
	{
		$list = array();
		$files = @scandir($dir);
		if ($files === false) return null;
		foreach($files as $file){
			if ($file === '.' || $file === '..') continue;
			if (@lstat($dir.$file) === false) return null;

			if (is_link($dir.$file))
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
				$children = self::scan($dir.$file.DIRECTORY_SEPARATOR);
				if ($children === null) return null;
				$list += $children;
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

			$current_file_meta = self::$current_files[$past_file_path];
			// Directory mtimes change when children change. Links have their own metadata.
			if ($past_file_meta['type'] === 'dir' && $current_file_meta['type'] === 'dir') continue;
			if ( ! self::isChangedMeta($past_file_meta, $current_file_meta)) continue;
			$current_file_mtime = self::getMetaMtime($current_file_meta);

			if (
				$past_file_meta['type'] === 'file' &&
				TranslationUpdateEvidence::matchesFile($past_file_path, $current_file_meta, self::$snapshot_time)
			) {
				self::$verified_translations[$past_file_path] = $current_file_mtime;
				continue;
			}
			if (PluginUpdateEvidence::forChange($past_file_path, $past_file_meta, $current_file_meta, self::$snapshot_time)) {
				self::$verified_plugin_updates[$past_file_path] = $current_file_mtime;
				continue;
			}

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
			if (TranslationUpdateEvidence::matchesFile($file_path, $file_meta, self::$snapshot_time)) {
				self::$verified_translations[$file_path] = $file_mtime;
				unset(self::$added_all[$file_path]);
				continue;
			}
			if (MediaUploadEvidence::matchesAddition($file_path, $file_meta, self::$snapshot_time)) {
				self::$verified_media_uploads[$file_path] = $file_mtime;
				unset(self::$added_all[$file_path]);
				continue;
			}
			if (PluginUpdateEvidence::forChange($file_path, null, $file_meta, self::$snapshot_time)) {
				self::$verified_plugin_updates[$file_path] = $file_mtime;
				unset(self::$added_all[$file_path]);
				continue;
			}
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
		self::$deleted_files = array();
		self::$backup_cleanup = array();
		$backupDirectory = trailingslashit(WP_CONTENT_DIR) . 'upgrade-temp-backup/plugins';
		foreach (array_diff_key(self::$past_files, self::$current_files) as $path => $meta) {
			$mtime = self::getMetaMtime($meta);
			if (
				$path === $backupDirectory . '/' &&
				$meta['type'] === 'dir' &&
				! file_exists($backupDirectory) &&
				! is_link($backupDirectory)
			) {
				self::$backup_cleanup[$path] = $mtime;
				continue;
			}
			if (PluginUpdateEvidence::forChange($path, $meta, null, self::$snapshot_time)) {
				self::$verified_plugin_updates[$path] = $mtime;
				continue;
			}
			self::$deleted_files[$path] = $mtime;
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
		foreach (self::$theme_upgrade_datetime as $themeName => $date) {
			$themePath = trailingslashit(get_theme_root($themeName)) . $themeName . '/';
			if (strpos($file_path, $themePath) === 0) {
				return self::isWithinAFewMinutes($file_mtime, $date);
			}
		}

		// The core timestamp applies only to core-managed files.
		$relative = substr($file_path, strlen(ABSPATH));
		$isCore = strpos($relative, 'wp-admin/') === 0
			|| strpos($relative, 'wp-includes/') === 0;
		return $isCore && self::isWithinAFewMinutes($file_mtime, self::$core_upgrade_datetime);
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
