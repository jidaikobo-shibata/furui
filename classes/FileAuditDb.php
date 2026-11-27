<?php
/**
 * Furui\FileAuditDb
 *
 * @package    part of Furui
 * @author     Jidaikobo Inc.
 * @license    GPL2
 * @copyright  Jidaikobo Inc.
 * @link       https://www.jidaikobo.com
 */
namespace Furui;

class FileAuditDb
{
	// private
	private static $prefix = 'furui_log_date_';
	private static $events_table = 'furui_events';
	private static $event_items_table = 'furui_event_items';
	private static $db_version = '2';
	private static $tables_checked = false;
	private static $legacy_logs_migrated_option = 'furui_legacy_option_logs_migrated';

	/**
	 * create tables
	 * @return Void
	 */
	public static function createTables()
	{
		global $wpdb;

		require_once ABSPATH.'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();
		$events_table = self::getEventsTableName();
		$event_items_table = self::getEventItemsTableName();

		$sql = "CREATE TABLE {$events_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			checked_at datetime NOT NULL,
			legacy_checked_at datetime NULL DEFAULT NULL,
			risk tinyint(3) unsigned NOT NULL DEFAULT 0,
			core_upgrade_datetime text NULL,
			plugin_install_datetime longtext NULL,
			plugin_upgrade_datetime longtext NULL,
			theme_upgrade_datetime longtext NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY checked_at (checked_at),
			UNIQUE KEY legacy_checked_at (legacy_checked_at),
			KEY risk (risk)
		) ENGINE=InnoDB {$charset_collate};";

		dbDelta($sql);

		$sql = "CREATE TABLE {$event_items_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_id bigint(20) unsigned NOT NULL,
			level varchar(20) NOT NULL,
			change_type varchar(40) NOT NULL,
			path text NOT NULL,
			detected_mtime bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY event_id (event_id),
			KEY level (level),
			KEY change_type (change_type)
		) ENGINE=InnoDB {$charset_collate};";

		dbDelta($sql);

		$index = $wpdb->get_row("SHOW INDEX FROM {$events_table} WHERE Key_name = 'legacy_checked_at'");
		self::$tables_checked = $index && (int) $index->Non_unique === 0 && self::tablesExist();
		if (self::$tables_checked) {
			Option::update('furui_db_version', self::$db_version);
		}
	}

	/**
	 * maybe create tables
	 * @return Void
	 */
	private static function maybeCreateTables()
	{
		if (self::$tables_checked) return;

		if (
			get_option('furui_db_version') === self::$db_version &&
			self::tablesExist()
		) {
			self::$tables_checked = true;
			return;
		}

		self::createTables();
	}

	/**
	 * Record the latest audit event.
	 * @return Bool
	 */
	public static function update()
	{
		self::maybeCreateTables();
		if (! self::$tables_checked) {
			return false;
		}

		self::deleteOldLogs();

		$vals = FileAudit::getFileChanges() + array(
			'core_upgrade_datetime'   => FileAudit::$core_upgrade_datetime,
			'plugin_install_datetime' => FileAudit::$plugin_install_datetime,
			'plugin_upgrade_datetime' => FileAudit::$plugin_upgrade_datetime,
			'theme_upgrade_datetime'  => FileAudit::$theme_upgrade_datetime,
		);

		return self::insertEvent($vals, current_time('mysql'));
	}

	private static function insertEvent(array $vals, string $checkedAt, bool $legacy = false): bool
	{
		global $wpdb;

		$eventsTable = self::getEventsTableName();
		$itemsTable = self::getEventItemsTableName();
		if ($legacy && $wpdb->get_var($wpdb->prepare(
			"SELECT id FROM {$eventsTable} WHERE legacy_checked_at = %s",
			$checkedAt
		))) {
			return true;
		}
		if (false === $wpdb->query('START TRANSACTION')) {
			return false;
		}

		$createdAt = current_time('mysql');
		$event = array(
			'checked_at' => $checkedAt,
			'legacy_checked_at' => $legacy ? $checkedAt : null,
			'risk' => max(array_merge(array(0), FileAudit::getRiskLevels($vals))),
			'created_at' => $createdAt,
		);
		foreach (array('core_upgrade_datetime', 'plugin_install_datetime', 'plugin_upgrade_datetime', 'theme_upgrade_datetime') as $key) {
			$event[$key] = maybe_serialize($vals[$key] ?? '');
		}

		if (false === $wpdb->insert($eventsTable, $event)) {
			$wpdb->query('ROLLBACK');
			return $legacy && (bool) $wpdb->get_var($wpdb->prepare(
				"SELECT id FROM {$eventsTable} WHERE legacy_checked_at = %s",
				$checkedAt
			));
		}

		$eventId = $wpdb->insert_id;
		foreach ($vals as $level => $paths) {
			if ((! in_array($level, FileAudit::INFORMATIONAL_CATEGORIES, true) && ! preg_match('/^level[12]-[1-5]$/D', (string) $level)) || ! is_array($paths)) {
				continue;
			}
			foreach ($paths as $path => $mtime) {
				if (false === $wpdb->insert($itemsTable, array(
					'event_id' => $eventId,
					'level' => $level,
					'change_type' => self::getChangeType($level),
					'path' => $path,
					'detected_mtime' => (int) $mtime,
					'created_at' => $createdAt,
				))) {
					$wpdb->query('ROLLBACK');
					return false;
				}
			}
		}

		return false !== $wpdb->query('COMMIT');
	}

	/**
	 * get all
	 * @return Array
	 */
	public static function getAll()
	{
		self::maybeCreateTables();
		$migrated = self::$tables_checked && self::migrateLegacyOptionLogs();
		$logs = self::$tables_checked ? self::getAllFromTables() : array();
		if ($migrated) {
			return $logs;
		}

		foreach (self::legacyLogNames() ?? array() as $name) {
			$date = substr($name, strlen(self::$prefix));
			$legacy = get_option($name);
			if (is_array($legacy)) {
				$logs[$date] = array_replace($legacy, $logs[$date] ?? array());
			}
		}
		return $logs;
	}

	/**
	 * delete old logs
	 * @return Void
	 */
	public static function deleteOldLogs()
	{
		global $wpdb;

		self::maybeCreateTables();
		if (! self::$tables_checked || ! self::migrateLegacyOptionLogs()) {
			return;
		}

		$days = Option::retentionDays(get_option('furui_log_retention_period', 90));
		if ($days === null) return;
		$retention_period = wp_date('U') - ($days * 86400);

		$event_ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM '.self::getEventsTableName().' WHERE checked_at <= %s',
				wp_date('Y-m-d H:i:s', $retention_period)
			)
		);

		if ( ! empty($event_ids))
		{
			$ids = implode(',', array_map('intval', $event_ids));
			$wpdb->query('DELETE FROM '.self::getEventItemsTableName().' WHERE event_id IN ('.$ids.')');
			$wpdb->query('DELETE FROM '.self::getEventsTableName().' WHERE id IN ('.$ids.')');
		}

	}

	private static function legacyLogNames(): ?array
	{
		global $wpdb;

		$names = $wpdb->get_col($wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name",
			$wpdb->esc_like(self::$prefix).'%'
		));
		if ($wpdb->last_error !== '') {
			return null;
		}
		return array_filter($names, static function ($name) {
			return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/D', substr($name, strlen(self::$prefix)));
		});
	}

	private static function migrateLegacyOptionLogs(): bool
	{
		if (get_option(self::$legacy_logs_migrated_option)) {
			return true;
		}

		$names = self::legacyLogNames();
		if ($names === null) {
			return false;
		}
		foreach ($names as $name) {
			$date = substr($name, strlen(self::$prefix));
			$records = get_option($name);
			if (! is_array($records)) {
				return false;
			}
			foreach ($records as $time => $record) {
				if (! preg_match('/^\d{2}:\d{2}:\d{2}$/D', (string) $time) || ! is_array($record)) {
					return false;
				}
				if (! self::insertEvent($record, $date.' '.$time, true)) {
					return false;
				}
			}
		}

		Option::update(self::$legacy_logs_migrated_option, '1');
		return (bool) get_option(self::$legacy_logs_migrated_option);
	}

	/**
	 * get all from tables
	 * @return Array
	 */
	private static function getAllFromTables()
	{
		global $wpdb;

		$events_table = self::getEventsTableName();
		$event_items_table = self::getEventItemsTableName();
		$events = $wpdb->get_results('SELECT * FROM '.$events_table.' ORDER BY checked_at ASC, id ASC');
		if (empty($events)) return array();

		$logs = array();
		foreach ($events as $event)
		{
			$date_string = substr($event->checked_at, 0, 10);
			$time_string = substr($event->checked_at, 11, 8);
			$record = array(
				'level2-1' => array(),
				'level2-2' => array(),
				'level2-3' => array(),
				'level2-4' => array(),
				'level2-5' => array(),
				'level1-1' => array(),
				'level1-2' => array(),
				'level1-3' => array(),
				'core_upgrade_datetime' => maybe_unserialize($event->core_upgrade_datetime),
				'plugin_install_datetime' => maybe_unserialize($event->plugin_install_datetime),
				'plugin_upgrade_datetime' => maybe_unserialize($event->plugin_upgrade_datetime),
				'theme_upgrade_datetime' => maybe_unserialize($event->theme_upgrade_datetime),
			);

			$items = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM '.$event_items_table.' WHERE event_id = %d ORDER BY id ASC',
					$event->id
				)
			);

			foreach ($items as $item)
			{
				if ( ! isset($record[$item->level])) $record[$item->level] = array();
				$record[$item->level][$item->path] = intval($item->detected_mtime);
			}

			if ( ! isset($logs[$date_string])) $logs[$date_string] = array();
			$logs[$date_string][$time_string] = $record;
		}

		return $logs;
	}

	/**
	 * get change type
	 * @param String $level
	 * @return String
	 */
	private static function getChangeType($level)
	{
		if ($level === FileAudit::VERIFIED_UPDATE) return 'verified_plugin_update';
		if ($level === FileAudit::VERIFIED_MEDIA) return 'verified_media_upload';
		if ($level === FileAudit::VERIFIED_TRANSLATION) return 'verified_translation_update';
		if ($level === FileAudit::BACKUP_CLEANUP) return 'temporary_backup_cleanup';
		if ($level == 'level2-5') return 'deleted';
		if (in_array($level, array('level2-3', 'level1-1'))) return 'added';
		if ($level == 'level2-2') return 'added_in_doc_root';
		return 'modified';
	}

	/**
	 * check tables exist
	 * @return Bool
	 */
	private static function tablesExist()
	{
		global $wpdb;

		$events_table = self::getEventsTableName();
		$event_items_table = self::getEventItemsTableName();

		$events_exists = $wpdb->get_var(
			$wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($events_table))
		);
		$event_items_exists = $wpdb->get_var(
			$wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($event_items_table))
		);

		return $events_exists === $events_table && $event_items_exists === $event_items_table;
	}

	/**
	 * get events table name
	 * @return String
	 */
	private static function getEventsTableName()
	{
		global $wpdb;
		return $wpdb->prefix.self::$events_table;
	}

	/**
	 * get event items table name
	 * @return String
	 */
	private static function getEventItemsTableName()
	{
		global $wpdb;
		return $wpdb->prefix.self::$event_items_table;
	}

	/**
	 * delete all
	 * for development
	 * @return Void
	 */
	private static function deleteAllLogs()
	{
		foreach (array_keys(self::getAll()) as $date)
		{
			delete_option(self::$prefix.$date);
		}
	}
}
