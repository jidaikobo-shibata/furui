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

		$changes = FileAudit::getFileChanges();
		$changes = array_diff_key($changes, array_flip(FileAudit::INFORMATIONAL_CATEGORIES));
		$risk = max(array_merge(array(0), FileAudit::getRiskLevels($changes)));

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

		foreach ($changes as $k => $v)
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
