<?php
/**
 * Furui\Option
 *
 * @package    part of Furigana
 * @author     Jidaikobo Inc.
 * @license    GPL2
 * @copyright  Jidaikobo Inc.
 * @link       https://www.jidaikobo.com
 */
namespace Furui;

class Option
{
	// public
	public static $conditions = array(
		'confirmation_required_behavior' => array(
			'level2-1' => 'Modifying important files in document root',
			'level2-2' => 'Increase of files/folders in document root',
			'level2-3' => 'Adding the executable file at a different time when WordPress added the file',
			'level2-4' => 'Executable file changes made at different times when WordPress updated the file',
			'level2-5' => 'Deletion of files/folders',
		),
		'possibility_ordinary_behavior' => array(
			'level1-1' => 'Addition of the executable file at the same time WordPress added the file',
			'level1-2' => 'Executable file changes made at the same time when WordPress updates the file',
			'level1-3' => 'Increasing and changing non-executable files such as images or so',
		),
		'not_notify' => array(
		),
	);
	public static $conditions_str = array(
		'confirmation_required_behavior' => 'Confirmation required behavior',
		'possibility_ordinary_behavior'  => 'Possibility ordinary behavior',
		'not_notify'                     => 'Not Notify',
	);

	// private
	private static $opts = array(
		'furui_notify_condition'         => 'Notify Condition',
		'furui_log_retention_period'     => 'Log retention period (unit: days)',
		'furui_notification_email'       => 'Notification Email (empty: admin email)',
		'furui_ignore_specified_strings' => 'Ignore path that specified strings included',
		'furui_check_frequency'          => 'Check frequency',
	);
	private static $recurrence = array('daily', 'twicedaily', 'hourly');
	private static $autoload_fixed_option = 'furui_options_autoload_fixed';

	/**
	 * update option without autoload
	 *
	 * @param String $name
	 * @param Mixed $value
	 * @return Bool
	 */
	public static function update($name, $value)
	{
		if (get_option($name, null) === null)
		{
			return add_option($name, $value, '', 'no');
		}

		return update_option($name, $value, false);
	}

	/**
	 * fix autoload for Furui options
	 * @return Void
	 */
	public static function fixAutoload()
	{
		global $wpdb;

		if (get_option(self::$autoload_fixed_option)) return;

		$wpdb->query(
			$wpdb->prepare(
				'UPDATE '.$wpdb->options.' SET autoload = %s WHERE option_name LIKE %s',
				'no',
				$wpdb->esc_like('furui_').'%'
			)
		);

		add_option(self::$autoload_fixed_option, '1', '', 'no');
	}

	/**
	 * auth
	 *
	 * @return Void
	 */
	private static function auth()
	{
		if ( ! current_user_can('manage_options')) exit();
		if (filter_input(INPUT_SERVER, 'REQUEST_METHOD') == 'POST')
		{
			if ( ! wp_verify_nonce(filter_input(INPUT_POST, 'furui_nonce'), 'furui_option'))
			{
				$e = new \WP_Error();
				$e->add('403', 'Forbidden', array('title' => 'Nonce check failed'));
				wp_die($return);
			}
		}
	}

	/**
	 * option
	 *
	 * @return Void
	 */
	public static function option()
	{
		self::auth();

		//edit
		$update_message = '';
		if (filter_input(INPUT_POST, 'is_edit') == 'Y')
		{
			// change schedule
			$old_schedule = get_option('furui_check_frequency', 'hourly');
			$posted_schedule = filter_input(INPUT_POST, 'furui_check_frequency');
			if ($old_schedule != $posted_schedule)
			{
				wp_clear_scheduled_hook('furui_cron_hook');
				$posted_schedule = in_array($posted_schedule, static::$recurrence) ? $posted_schedule : 'hourly';
				wp_schedule_event(time(), $posted_schedule, 'furui_cron_hook');
			}

			foreach (array_keys(static::$opts) as $opt)
			{
				// delete all options
				delete_option($opt);

				// update options
				if ($val = filter_input(INPUT_POST, $opt))
				{
					$val = $opt == 'furui_log_retention_period' ? intval($val) : $val;
					self::update($opt, $val);
				}
			}

			//message
			$update_message = '<div class="updated"><p><strong>'.__('updated', 'furui').'</strong></p></div>';
		}

		//vals
		foreach (array_keys(static::$opts) as $opt)
		{
			${$opt} = get_option($opt);
		}

		//form
		require(plugin_dir_path(dirname(__FILE__)).'templates/option.php');
		exit();
	}
}
