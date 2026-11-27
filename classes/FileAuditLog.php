<?php
/**
 * Furui\FileAuditLog
 *
 * @package    part of Furui
 * @author     Jidaikobo Inc.
 * @license    GPL2
 * @copyright  Jidaikobo Inc.
 * @link       https://www.jidaikobo.com
 */
namespace Furui;

class FileAuditLog
{
	/**
	 * view
	 * @return Void
	 */
	public static function view()
	{
		// clean up
		FileAuditDb::deleteOldLogs();

		// get logs
		$logs = FileAuditDb::getAll();

		// set highest level and count
		foreach ($logs as $date => $times)
		{
			$logs[$date]['count'] = count($times);

			foreach ($times as $time => $changes) {
				$risk = max(array_merge(array(0), FileAudit::getRiskLevels($changes)));
				$logs[$date][$time]['risk'] = $risk;
				$logs[$date]['risk'] = max($logs[$date]['risk'] ?? 0, $risk);
			}
		}

		// render
		require(plugin_dir_path(dirname(__FILE__)).'templates/file_audit_log.php');
		exit();
	}
}
