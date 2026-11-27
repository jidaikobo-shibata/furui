<?php
/*
Plugin Name: Furui
Plugin URI: https://www.jidaikobo.com
// Plugin URI: https://wordpress.org/plugins/furui/
Description: Change detection of files in the WordPress directory.
Author: Jidaikobo Inc.
Text Domain: furui
Domain Path: /languages/
Version: 1.1.4
Author URI: https://www.jidaikobo.com/
Description:
License: GPL2

Copyright 2023 jidaikobo (email : support@jidaikobo.com)

This program is free software; you can redistribute it and/or modify
it under the terms of the GNU General Public License, version 2, as
published by the Free Software Foundation.

This program is distributed in the hope that it will be useful,
but WITHOUT ANY WARRANTY; without even the implied warranty of
MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
See the GNU General Public License for more details.

You should have received a copy of the GNU General Public License
along with this program; if not, write to the Free Software Foundation, Inc.,
51 Franklin St, Fifth Floor, Boston, MA 02110-1301 USA
*/

// === WP_INSTALLING ===
if (defined('WP_INSTALLING') && WP_INSTALLING)
{
	return;
}

// === language ===
load_plugin_textdomain(
	'furui',
	FALSE,
	plugin_basename(dirname(__FILE__)).'/languages'
);

// === require ===
require_once 'classes/FileAudit.php';
require_once 'classes/FileAuditDb.php';
require_once 'classes/FileAuditLog.php';
require_once 'classes/FileAuditMail.php';
require_once 'classes/Option.php';
require_once 'classes/PluginUpdateEvidence.php';
require_once 'classes/MediaUploadEvidence.php';
require_once 'classes/TranslationUpdateEvidence.php';

add_filter('upgrader_source_selection', array('\\Furui\\PluginUpdateEvidence', 'capture'), PHP_INT_MAX, 4);
add_filter('upgrader_install_package_result', array('\\Furui\\PluginUpdateEvidence', 'recordResult'), PHP_INT_MAX, 2);

add_filter('wp_handle_upload', array('\\Furui\\MediaUploadEvidence', 'captureUpload'), PHP_INT_MAX);
add_action('add_attachment', array('\\Furui\\MediaUploadEvidence', 'recordAttachment'));
add_filter('wp_update_attachment_metadata', array('\\Furui\\MediaUploadEvidence', 'captureMetadata'), PHP_INT_MAX, 2);
add_action('added_post_meta', array('\\Furui\\MediaUploadEvidence', 'recordMetadata'), 10, 4);
add_action('updated_post_meta', array('\\Furui\\MediaUploadEvidence', 'recordMetadata'), 10, 4);

add_filter('upgrader_package_options', [\Furui\TranslationUpdateEvidence::class, 'prepare'], PHP_INT_MAX);
add_filter('upgrader_install_package_result', [\Furui\TranslationUpdateEvidence::class, 'recordResult'], PHP_INT_MAX, 2);

// === force check ===
//\Furui\FileAudit::check();

// === header ===
add_action(
	'admin_enqueue_scripts',
	function ()
	{
		wp_enqueue_style(
			'furui_css',
			plugin_dir_url( __FILE__ ).'css/furui.css'
		);
		wp_enqueue_script(
			'furui_js',
			plugin_dir_url( __FILE__ ).'js/furui.js',
			array('jquery')
		);
	});

// === admin_menu ===
add_action(
	'admin_menu',
	function ()
	{
		add_menu_page(
				__('File Audit Log', 'furui'),
				'Furui',
				'manage_options',
				'furui',
				array('\\Furui\\FileAuditLog', 'view'));

		add_submenu_page(
			'furui',
			'Furui'.__('Option', 'furui'),
			'Furui'.__('Option', 'furui'),
			'manage_options',
			'furui/option',
			array('\\Furui\\Option', 'option'));
	});

add_action('plugins_loaded', array('\\Furui\\Option', 'fixAutoload'));

// === plugin activate hook ===
register_activation_hook(
	__FILE__,
	function () {
		add_option('furui_log_retention_period', 90, '', false);
		add_option('furui_check_frequency', 'hourly', '', false);
		add_option('furui_notify_condition', 'confirmation_required_behavior', '', false);

		if (! wp_next_scheduled('furui_cron_hook')) {
			$schedule = \Furui\Option::auditSchedule(get_option('furui_check_frequency'));
			wp_schedule_event(time(), $schedule, 'furui_cron_hook');
		}

		\Furui\FileAuditDb::createTables();
		\Furui\FileAudit::initializeSnapshot();

		$installDates = get_option('furui_plugin_install_datetime', array());
		$installDates = is_array($installDates) ? $installDates : array();
		if (! isset($installDates['furui'])) {
			$installDates['furui'] = current_time('mysql');
			\Furui\Option::update('furui_plugin_install_datetime', $installDates);
		}
	}
);
add_action('furui_cron_hook', array('\\Furui\\FileAudit', 'check'));

register_deactivation_hook(
	__FILE__,
	function ()
	{
		wp_clear_scheduled_hook('furui_cron_hook');
	});

// === plugin install hook ===
add_action(
	'http_api_debug',
	function ($response, $res, $class, $args, $url)
	{
		if (strpos($url, 'https://api.wordpress.org/plugins/') === false) return;
		$parsed_url = wp_parse_url($url);

		// value check
		if (
			! isset($parsed_url['host']) ||
			! isset($parsed_url['path']) ||
			! isset($parsed_url['query'])
		) return;
		if (
			$parsed_url['host'] != 'api.wordpress.org' ||
			strpos($parsed_url['path'], '/plugins/info/') === false
		) return;

		// parse URL
		parse_str($parsed_url['query'], $query_vars);
		if (
			! isset($query_vars['action']) ||
			$query_vars['action'] != 'plugin_information' ||
			! isset($query_vars['request']['slug'])
		) return;

		// error_log(var_export($query_vars, true));

		// record the time when plugin installed
		$opt_name = 'furui_plugin_install_datetime';
		$install_datetime = date('Y-m-d H:i:s', time() + (3600 * get_option('gmt_offset')));
		$install_datetimes = get_option($opt_name);
		$install_datetimes = is_array($install_datetimes) ? $install_datetimes : array();
		$install_datetimes[$query_vars['request']['slug']] = $install_datetime;
		\Furui\Option::update($opt_name, $install_datetimes);
	},
	10,
	5
);

// === when activate wp_version_check ===
add_action(
	'upgrader_process_complete',
	function ($upgrader_object, $options)
	{
		// error_log('upgrader_process_complete - called.');
		// error_log(var_export($options, true));

		if ($options['action'] == 'update')
		{
			// date
			$update_datetime = date('Y-m-d H:i:s', time() + (3600 * get_option('gmt_offset')));

			// option name
			$opt_name = 'furui_'.$options['type'].'_upgrade_datetime';

			// stored data
			$update_datetimes = get_option($opt_name);
			$update_datetimes = is_array($update_datetimes) ? $update_datetimes : array();

			// manual update provides $options['plugins']
			if (isset($options['plugins']) && is_array($options['plugins']))
			{
				foreach($options['plugins'] as $each_plugin)
				{
					$each_plugin = stripslashes(dirname($each_plugin));
					// error_log($each_plugin);
					$update_datetimes[$each_plugin] = $update_datetime;
				}
			}
			// wp-cron's plugin update provides $options['plugin']
			elseif (isset($options['plugin']))
			{
				$each_plugin = stripslashes(dirname($options['plugin']));
				// error_log($each_plugin);
				$update_datetimes[$each_plugin] = $update_datetime;
			}
			// translation update provides $options['translations']
			elseif (isset($options['translations']))
			{
				foreach($options['translations'] as $each_translation)
				{
					$each_translation = stripslashes($each_translation['slug']);
					$update_datetimes[$each_translation] = $update_datetime;
				}
			}
			// core update provides $options['type']
			elseif ($options['type'] == 'core')
			{
				$update_datetimes['core'] = $update_datetime;
			}
			// theme update provides $options['themes']
			elseif (isset($options['themes']) && is_array($options['themes']))
			{
				foreach($options['themes'] as $each_theme)
				{
					$update_datetimes[$each_theme] = $update_datetime;
				}
			}

			\Furui\Option::update($opt_name, $update_datetimes);
		}
	},
	10,
	2
);
