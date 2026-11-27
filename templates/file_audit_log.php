<?php
function furui_custom_style() {
	global $_wp_admin_css_colors;
	$current_admin_color = get_user_option('admin_color');
	$current_color_scheme = isset($_wp_admin_css_colors[$current_admin_color]) ? $_wp_admin_css_colors[$current_admin_color] : null;
	$current = $current_color_scheme ? sanitize_hex_color($current_color_scheme->icon_colors['current']) : '#2271b1';
	$current_bg = $current_color_scheme ? sanitize_hex_color($current_color_scheme->colors[2]) : '#f0f0f1';
    $custom_css = ':root{ --furui_color_current: '.$current.';  --furui_color_currentbg: '.$current_bg.';  }';
    echo '<style>'.$custom_css.'</style>';
}
// add_action('wp_head', 'furui_custom_style');
furui_custom_style(); // 本当は↑でhead内に出力したい

$html = '';
$log_html = '';
$html.= '<div id="furui_log_wrapper">';
$html.= '<h1 id="furui_heading">Furui '.esc_html__('File Audit Log', 'furui').'</h1>'; // 仮
$logs = array_reverse($logs);
if($logs):
	$html.= '<ul id="furui_datelist">';
	foreach ($logs as $date => $log):
//		$html.= '<li class="furui_datelist_each">';
//		$html.= '<details>';
//		$icon = $log['risk'] === 2 ? '<span class="screen-reader-text">Caution:</span><span class="furui_icon dashicons-before dashicons-warning"></span>' : '';

//		$html.= '<summary>'.$icon.$date.'</summary>';

		$log = array_reverse($log);
		$html.= '<ul class="furui_timelist">';
		foreach ($log as $time => $records):
			if(in_array($time, array('risk', 'count'))) continue;
			$log_id = str_replace([':','-'],'',$date.$time);
			$icon = $records['risk'] === 2 ? '<span class="screen-reader-text">Caution:</span><span class="furui_icon dashicons-before dashicons-warning"></span>' : '';
			$html.= '<li class="furui_timelist_each">';
			$html.= '<a href="#'.esc_attr($log_id).'" id="link_'.esc_attr($log_id).'">'.$icon.'<span class="furui_time">'.esc_html($date.' '.$time).'</span>'.'</a>';

			$log_html.= '<li id="'.esc_attr($log_id).'" class="furui_loglist_each hide_if_js">';
			$log_html.= '<div class="furui_log_header">';
			$log_html.= '<h2 class="furui_each_log_heading">'.esc_html($date.' '.$time).'</h2>';
			$log_html.= '<p class="furui_log_util">';
			$log_html.= '<a href="#link_'.esc_attr($log_id).'" class="furui_return_link">戻る</a>';
			$log_html.= '</p>';
			$log_html.= '</div>';
			// Upgrade date-time WordPress
			$log_html.= '<table class="furui_tbl">';
			$log_html.= '<tr>';
			$log_html.= '<th>'.esc_html__('Last update datetime of WordPress', 'furui').'</th>';
			$log_html.= '<td>';
			if (isset($records['core_upgrade_datetime'])):
				$log_html.= '<ul class="disc">';
				$log_html.= '<li>'.esc_html($records['core_upgrade_datetime']).'</li>';
				$log_html.= '</ul>';
			endif;
			$log_html.= '</td>';
			$log_html.= '</tr>';

			// Install date-time Plugins
			$log_html.= '<tr>';
			$log_html.= '<th>'.esc_html__('Install datetime of plugins', 'furui').'</th>';
			$log_html.= '<td>';
			if (is_array($records['plugin_install_datetime'] ?? null)):
				$log_html.= '<ul class="disc">';
				foreach ($records['plugin_install_datetime'] as $k => $v):
					$log_html.= '<li>'.esc_html($k).' ('.esc_html($v).')</li>';
				endforeach;
				$log_html.= '</ul>';
			endif;
			$log_html.= '</td>';
			$log_html.= '</tr>';

			// Update date-time Plugins
			$log_html.= '<tr>';
			$log_html.= '<th>'.esc_html__('Last update datetime of plugins', 'furui').'</th>';
			$log_html.= '<td>';
			if (is_array($records['plugin_upgrade_datetime'] ?? null)):
				$log_html.= '<ul class="disc">';
				foreach ($records['plugin_upgrade_datetime'] as $k => $v):
					$log_html.= '<li>'.esc_html($k).' ('.esc_html($v).')</li>';
				endforeach;
				$log_html.= '</ul>';
			endif;
			$log_html.= '</td>';
			$log_html.= '</tr>';

			// Update date-time Themes
			$log_html.= '<tr>';
			$log_html.= '<th>'.esc_html__('Last update datetime of themes', 'furui').'</th>';
			$log_html.= '<td>';
			if (is_array($records['theme_upgrade_datetime'] ?? null)):
				$log_html.= '<ul class="disc">';
				foreach ($records['theme_upgrade_datetime'] as $k => $v):
					$log_html.= '<li>'.esc_html($k).' ('.esc_html($v).')</li>';
				endforeach;
				$log_html.= '</ul>';
			endif;
			$log_html.= '</td>';
			$log_html.= '</tr>';
			$log_html.= '</table>';

			// each level - ugly...
			foreach ($records as $level => $paths):
				if (! in_array($level, \Furui\FileAudit::INFORMATIONAL_CATEGORIES, true) && strpos($level, 'level') !== 0) continue;
				if (empty($paths)) continue;
				$log_html.= '<section class="furui_section_risk furui_risk_'.esc_attr($level).'">';
				if ($level === \Furui\FileAudit::VERIFIED_UPDATE):
					$log_html.= '<h4 class="furui_risk_heading">'.esc_html__('Changes verified against the plugin update package', 'furui').'</h4>';
				endif;
				if ($level === \Furui\FileAudit::VERIFIED_MEDIA):
					$log_html.= '<h4 class="furui_risk_heading">'.esc_html__('Images verified against WordPress media processing', 'furui').'</h4>';
				endif;
				if ($level === \Furui\FileAudit::VERIFIED_TRANSLATION):
					$log_html.= '<h4 class="furui_risk_heading">'.esc_html__('Changes verified against the translation update package', 'furui').'</h4>';
				endif;
				if ($level === \Furui\FileAudit::BACKUP_CLEANUP):
					$log_html.= '<h4 class="furui_risk_heading">'.esc_html__('Temporary plugin backup directory removed', 'furui').'</h4>';
				endif;
				foreach (\Furui\Option::$conditions as $category => $conditions):
					if ( ! isset($conditions[$level])) continue;
					$log_html.= '<h4 class="furui_risk_heading dashicons-before dashicons-warning">';
					$log_html.= esc_html__(\Furui\Option::$conditions_str[$category], 'furui').' - ';
					$log_html.= esc_html__($conditions[$level], 'furui');
					$log_html.= '</h4>';
				endforeach;
//				$log_html.= '<ul class="disc">';
				$log_html.= '<table class="furui_tbl">';
				foreach ($paths as $path => $time):
//					$log_html.= '<li>'.$path.' ('.wp_date('Y-m-d H:i:s', $time).")</li>";
					$log_html.= '<tr><td class="furui_tc_path">'.esc_html($path).'</td><td class="furui_tc_time">'.esc_html(wp_date('Y-m-d H:i:s', $time)).'</td></tr>';
				endforeach;
//				$log_html.= '</ul>';
				$log_html.= '</table>';
				$log_html.= '</section>';
			endforeach;
			$log_html.= '<div class="furui_log_footer">';
			$log_html.= '<p class="furui_log_util">';
			$log_html.= '<a href="#link_'.esc_attr($log_id).'" class="furui_return_link">戻る</a>';
			$log_html.= '</p>';
			$log_html.= '</div>';
			$log_html.= '</li>';
			$html.= '</li>';
		endforeach;
		$html.= '</ul>' ; // 時間のリスト
//		$html.= '</details>';
//		$html.= '</li>';
	endforeach;
	$html.= '</ul>';
	$html.= '<div><ul id="furui_loglist">'.$log_html.'</ul></div>';
endif;
$html.= '</div>';
echo $html;
