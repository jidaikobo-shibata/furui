<?php
/**
 * Mail
 *
 * @package    part of Furui
 * @author     Jidaikobo Inc.
 * @license    GPL2
 * @copyright  Jidaikobo Inc.
 * @link       https://www.jidaikobo.com
 */
namespace Furui;

class FileAuditMail
{
	/**
	 * send a mail
	 * @return Void
	 */
	public static function sendmail()
	{
		$condition = get_option('furui_notify_condition', 'confirmation_required_behavior');
		if ($condition == 'not_notify') return;

		// notify or not
		$risk = 0;
		if ( ! empty(
				FileAudit::$added_same_executables +
				FileAudit::$modified_same_executables +
				FileAudit::$added_modified_maybe_non_executables
			))
		{
			$risk++;
		}

		if ( ! empty(
			FileAudit::$modified_important_files_in_doc_root +
			FileAudit::$increased_in_doc_root +
			FileAudit::$added_different_executables +
			FileAudit::$modified_different_executables +
			FileAudit::$deleted_files
			)) {
			$risk+= 2;
		}

		// not notify
		if ($risk == 0) return;
		if ($risk == 1 && $condition == 'confirmation_required_behavior') return;

		// header
		$to = get_option('furui_notification_email');
		$to = empty($to) ? get_option('admin_email') : $to;
		$prefix = $risk == 2 ? __('[CAUTION]', 'furui') : '';
		$subject = get_option('blogname').': '.$prefix.__('File list update was detected', 'furui');

		// body
		$message = '';

		$message.= __('It has the following settings:', 'furui')."\n\n";
		$message.= sprintf(__("Notify '%s' and above", 'furui'), __(Option::$conditions_str[$condition], 'furui'))."\n\n";

		$message.= __("You can change this setting on the following page.", 'furui')."\n";
		$message.= admin_url('/admin.php?page=furui')."\n\n";

		$message.= __('Following changes were detected.', 'furui')."\n";

		$vals = array(
			'level2-1' => FileAudit::$modified_important_files_in_doc_root,
			'level2-2' => FileAudit::$increased_in_doc_root,
			'level2-3' => FileAudit::$added_different_executables,
			'level2-4' => FileAudit::$modified_different_executables,
			'level2-5' => FileAudit::$deleted_files,
			'level1-1' => FileAudit::$added_same_executables,
			'level1-2' => FileAudit::$modified_same_executables,
			'level1-3' => FileAudit::$added_modified_maybe_non_executables,
		);
		foreach ($vals as $k => $v)
		{
			$message = empty($v) ? $message : self::filelistString($k, $message, $v);
		}

		// footer
		$message.= "\n-- \n".__('This mail sent by WordPress Plugin Furui', 'furui')."\n";

		if ( ! function_exists('wp_mail'))
		{
			require(ABSPATH.'/wp-includes/pluggable.php');
		}

		if (wp_mail($to, $subject, $message) == false)
		{
			error_log('Warning: Furui Notification mail was not sent.');
		}
	}

	/**
	 * mail text: file list
	 *
	 * @param String $heading
	 * @param String $message
	 * @param Array $arr
	 * @return String
	 */
	private static function filelistString($heading, $message, $arr)
	{
		// message
		$msgs = array();
		foreach (Option::$conditions as $k => $v)
		{
			foreach ($v as $kk => $vv)
			{
				$msgs[$kk] = __($vv, 'furui').' - '.__(Option::$conditions_str[$k], 'furui');
			}
		}

		// text
		$message.= "\n".$msgs[$heading]."\n";

		foreach ($arr as $k => $v)
		{
			$message.= '- '.$k.' '.wp_date('Y-m-d H:i:s', $v)."\n";
		}
		return $message;
	}
}
