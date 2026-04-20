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

			foreach ($times as $time => $levels)
			{
				foreach ($levels as $level_str => $files)
				{
					if (empty($files)) continue;
					$level = intval(substr($level_str, 5, 6));

					// time risk
					if ( ! isset($logs[$date][$time]['risk'])) $logs[$date][$time]['risk'] = 0;
					if ($logs[$date][$time]['risk'] <= $level)
					{
						$logs[$date][$time]['risk'] = $level;
					}

					// date risk
					if (isset($logs[$date]['risk']) && $logs[$date]['risk'] >= $level) continue;
					$logs[$date]['risk'] = $level;
				}
			}
		}

		// render
		require(plugin_dir_path(dirname(__FILE__)).'templates/file_audit_log.php');
		exit();
	}
}
