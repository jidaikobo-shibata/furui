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

	/**
	 * update
	 * @return Void
	 */
	public static function update()
	{
		// clean up
		self::deleteOldLogs();

		// add record
		$vals = array(
			// files
			'level2-1' => FileAudit::$modified_important_files_in_doc_root,
			'level2-2' => FileAudit::$increased_in_doc_root,
			'level2-3' => FileAudit::$added_different_executables,
			'level2-4' => FileAudit::$modified_different_executables,
			'level1-1' => FileAudit::$added_same_executables,
			'level1-2' => FileAudit::$modified_same_executables,
			'level1-3' => FileAudit::$added_modified_maybe_non_executables,
			// update datetime
			'core_upgrade_datetime'   => FileAudit::$core_upgrade_datetime,
			'plugin_install_datetime' => FileAudit::$plugin_install_datetime,
			'plugin_upgrade_datetime' => FileAudit::$plugin_upgrade_datetime,
			'theme_upgrade_datetime'  => FileAudit::$theme_upgrade_datetime,
		);
		$optname = self::$prefix.wp_date('Y-m-d');
		$opt = get_option($optname);
		$opt = $opt === false ? array() : $opt;
		$opt[wp_date('H:i:s')] = $vals;
		update_option($optname, $opt);
	}

	/**
	 * get all
	 * @return Array
	 */
	public static function getAll()
	{
		global $wpdb;

		// get options name
		$sql = 'SELECT `option_name` FROM '.$wpdb->options;
		$sql.= ' WHERE `option_name` LIKE "'.self::$prefix.'%";';

		// get records by options name
		$logs = array();
		foreach ($wpdb->get_results($sql) as $opt_name)
		{
			$date_string = str_replace(self::$prefix, '', $opt_name->option_name);
			$logs[$date_string] = get_option($opt_name->option_name);
		}

		return $logs;
	}

	/**
	 * delete old logs
	 * @return Void
	 */
	public static function deleteOldLogs()
	{
		$furui_log_retention_period = get_option('furui_log_retention_period', 90);
		$retention_period = wp_date('U') - ($furui_log_retention_period * 86400);
		foreach (array_keys(self::getAll()) as $date)
		{
			if (strtotime($date) > $retention_period) continue;
			delete_option(self::$prefix.$date);
		}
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
