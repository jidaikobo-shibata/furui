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

		if (get_option(self::$autoload_fixed_option) === '2') return;

		$where = $wpdb->prepare(
			"autoload NOT IN ('no', 'off', 'auto-off') AND (option_name LIKE %s OR option_name = %s)",
			$wpdb->esc_like('furui_').'%',
			'_transient_furui_file_list'
		);
		$names = $wpdb->get_col("SELECT option_name FROM {$wpdb->options} WHERE {$where}");
		if ($wpdb->last_error !== '') return;

		if ($names && function_exists('wp_set_option_autoload_values')) {
			wp_set_option_autoload_values(array_fill_keys($names, false));
		} elseif ($names) {
			if (false === $wpdb->query("UPDATE {$wpdb->options} SET autoload = 'no' WHERE {$where}")) {
				return;
			}
			wp_cache_delete('alloptions', 'options');
			foreach ($names as $name) {
				wp_cache_delete($name, 'options');
			}
		}

		$remaining = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->options} WHERE {$where}");
		if ($remaining !== null && (int) $remaining === 0) {
			self::update(self::$autoload_fixed_option, '2');
		}
	}

	public static function retentionDays($value): ?int
	{
		$days = filter_var($value, FILTER_VALIDATE_INT, array(
			'options' => array('min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, 86400)),
		));
		return $days === false ? null : $days;
	}

	public static function auditSchedule($value): string
	{
		return in_array($value, self::$recurrence, true) ? $value : 'hourly';
	}

	/**
	 * auth
	 *
	 * @return Void
	 */
	private static function auth()
	{
		if ( ! current_user_can('manage_options')) {
			wp_die(esc_html__('Forbidden', 'furui'), '', ['response' => 403]);
		}
		if (filter_input(INPUT_SERVER, 'REQUEST_METHOD') == 'POST')
		{
			if ( ! wp_verify_nonce(filter_input(INPUT_POST, 'furui_nonce'), 'furui_option'))
			{
				wp_die(esc_html__('Forbidden', 'furui'), '', ['response' => 403]);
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
			$retentionDays = self::retentionDays(filter_input(INPUT_POST, 'furui_log_retention_period'));
			if ($retentionDays === null) {
				$update_message = '<div class="notice notice-error"><p>'.esc_html__(
					'Enter a positive whole number of days to keep audit logs.', 'furui'
				).'</p></div>';
			} else {
				$oldSchedule = get_option('furui_check_frequency', 'hourly');
				$schedule = self::auditSchedule(filter_input(INPUT_POST, 'furui_check_frequency'));
				if ($oldSchedule !== $schedule) {
					wp_clear_scheduled_hook('furui_cron_hook');
					wp_schedule_event(time(), $schedule, 'furui_cron_hook');
				}

				foreach (array_keys(self::$opts) as $option) {
					$value = filter_input(INPUT_POST, $option);
					if ($option === 'furui_log_retention_period') {
						$value = $retentionDays;
					} elseif ($option === 'furui_check_frequency') {
						$value = $schedule;
					}
					if ($value) {
						self::update($option, $value);
					} else {
						delete_option($option);
					}
				}

				$update_message = '<div class="updated"><p><strong>'.__('updated', 'furui').'</strong></p></div>';
			}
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
