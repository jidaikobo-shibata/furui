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
	private static $db_version = '1';
	private static $tables_checked = false;
	private static $legacy_logs_deleted_option = 'furui_legacy_option_logs_deleted';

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
			risk tinyint(3) unsigned NOT NULL DEFAULT 0,
			core_upgrade_datetime text NULL,
			plugin_install_datetime longtext NULL,
			plugin_upgrade_datetime longtext NULL,
			theme_upgrade_datetime longtext NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY checked_at (checked_at),
			KEY risk (risk)
		) {$charset_collate};";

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
		) {$charset_collate};";

		dbDelta($sql);

		Option::update('furui_db_version', self::$db_version);
		self::deleteLegacyOptionLogs();
		self::$tables_checked = true;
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
	 * update
	 * @return Void
	 */
	public static function update()
	{
		global $wpdb;

		self::maybeCreateTables();

		// clean up
		self::deleteOldLogs();

		// add record
		$vals = array(
			// files
			'level2-1' => FileAudit::$modified_important_files_in_doc_root,
			'level2-2' => FileAudit::$increased_in_doc_root,
			'level2-3' => FileAudit::$added_different_executables,
			'level2-4' => FileAudit::$modified_different_executables,
			'level2-5' => FileAudit::$deleted_files,
			'level1-1' => FileAudit::$added_same_executables,
			'level1-2' => FileAudit::$modified_same_executables,
			'level1-3' => FileAudit::$added_modified_maybe_non_executables,
			// update datetime
			'core_upgrade_datetime'   => FileAudit::$core_upgrade_datetime,
			'plugin_install_datetime' => FileAudit::$plugin_install_datetime,
			'plugin_upgrade_datetime' => FileAudit::$plugin_upgrade_datetime,
			'theme_upgrade_datetime'  => FileAudit::$theme_upgrade_datetime,
		);

		$risk = self::getRisk($vals);
		$checked_at = current_time('mysql');
		$created_at = current_time('mysql');

		$wpdb->insert(
			self::getEventsTableName(),
			array(
				'checked_at' => $checked_at,
				'risk' => $risk,
				'core_upgrade_datetime' => maybe_serialize($vals['core_upgrade_datetime']),
				'plugin_install_datetime' => maybe_serialize($vals['plugin_install_datetime']),
				'plugin_upgrade_datetime' => maybe_serialize($vals['plugin_upgrade_datetime']),
				'theme_upgrade_datetime' => maybe_serialize($vals['theme_upgrade_datetime']),
				'created_at' => $created_at,
			),
			array('%s', '%d', '%s', '%s', '%s', '%s', '%s')
		);

		$event_id = intval($wpdb->insert_id);
		if ($event_id <= 0) return;

		foreach ($vals as $level => $paths)
		{
			if (strpos($level, 'level') !== 0 || empty($paths) || ! is_array($paths)) continue;

			foreach ($paths as $path => $mtime)
			{
				$wpdb->insert(
					self::getEventItemsTableName(),
					array(
						'event_id' => $event_id,
						'level' => $level,
						'change_type' => self::getChangeType($level),
						'path' => $path,
						'detected_mtime' => intval($mtime),
						'created_at' => $created_at,
					),
					array('%d', '%s', '%s', '%s', '%d', '%s')
				);
			}
		}
	}

	/**
	 * get all
	 * @return Array
	 */
	public static function getAll()
	{
		global $wpdb;

		self::maybeCreateTables();

		return self::getAllFromTables();
	}

	/**
	 * delete old logs
	 * @return Void
	 */
	public static function deleteOldLogs()
	{
		global $wpdb;

		$furui_log_retention_period = get_option('furui_log_retention_period', 90);
		$retention_period = wp_date('U') - ($furui_log_retention_period * 86400);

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

	/**
	 * delete legacy option logs
	 * @return Void
	 */
	private static function deleteLegacyOptionLogs()
	{
		global $wpdb;

		if (get_option(self::$legacy_logs_deleted_option)) return;

		$option_names = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT option_name FROM '.$wpdb->options.' WHERE option_name LIKE %s',
				$wpdb->esc_like(self::$prefix).'%'
			)
		);

		foreach ($option_names as $option_name)
		{
			delete_option($option_name);
		}

		add_option(self::$legacy_logs_deleted_option, '1', '', 'no');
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
			$date_string = wp_date('Y-m-d', strtotime($event->checked_at));
			$time_string = wp_date('H:i:s', strtotime($event->checked_at));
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
	 * get risk
	 * @param Array $vals
	 * @return Integer
	 */
	private static function getRisk($vals)
	{
		foreach ($vals as $level => $paths)
		{
			if (strpos($level, 'level2-') === 0 && ! empty($paths)) return 2;
		}

		foreach ($vals as $level => $paths)
		{
			if (strpos($level, 'level1-') === 0 && ! empty($paths)) return 1;
		}

		return 0;
	}

	/**
	 * get change type
	 * @param String $level
	 * @return String
	 */
	private static function getChangeType($level)
	{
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
