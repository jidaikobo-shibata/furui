<?php echo wp_kses_post($update_message); ?>

<form action="" method="post">

<!-- wrap -->
<div class="wrap">
<div id="icon-themes" class="icon32"><br /></div>
<h2>Furui <?php echo esc_html__('Option', 'furui') ?></h2>

<!-- inside -->
<div class="inside">
<input type="hidden" name="is_edit" value="Y" />

<?php
$html = '';

// others
$html.= '<dl>';

// furui_notify_condition
$key = 'furui_notify_condition';
$html.= '<dt><label for="'.esc_attr($key).'" style="font-weight: bold;">'.esc_html__(\Furui\Option::$opts[$key], 'furui').'</label></dt>';
$html.= '<dd style="margin-left:0;"><ul>';
foreach (\Furui\Option::$conditions as $k => $v):
	$checked = $furui_notify_condition == $k ? ' checked="checked"' : '' ;
	$html.= '<li><label style="font-weight: bold;">';
	$html.= '<input type="radio" name="'.esc_attr($key).'" value="'.esc_attr($k).'"'.$checked.' />';
	if ($k == 'not_notify'):
		$html.= esc_html__("Not Notify", 'furui').'</label>';
	else:
		$html.= esc_html(sprintf(__("Notify '%s' and above", 'furui'), __(\Furui\Option::$conditions_str[$k], 'furui'))).'</label>';
	endif;
	$html.= '<ul style="padding: 5px 3em 0; list-style-type: disc;">';
	foreach ($v as $vv):
		$html.= '<li>'.esc_html__($vv, 'furui').'</li>';
	endforeach;
	$html.= '</ul>';
	$html.= '</li>';
endforeach;
$html.= '</ul></dd>';

// furui_log_retention_period
$key = 'furui_log_retention_period';
$html.= '<dt style="font-weight: bold;margin-top:20px;"><label for="'.esc_attr($key).'">'.esc_html__(\Furui\Option::$opts[$key], 'furui').'</label><br>';
$html.= '</dt>';
$html.= '<dd style="margin-left:0;">';
$html.= '<input type="number" min="1" step="1" name="'.esc_attr($key).'" id="'.esc_attr($key).'" value="'.intval($furui_log_retention_period).'">';
$html.= '</dd>';

// furui_log_retention_period
$key = 'furui_notification_email';
$html.= '<dt style="font-weight: bold;margin-top:20px;"><label for="'.esc_attr($key).'">'.esc_html__(\Furui\Option::$opts[$key], 'furui').'</label><br>';
$html.= '</dt>';
$html.= '<dd style="margin-left:0;">';
$html.= '<input name="'.esc_attr($key).'" id="'.esc_attr($key).'" size="30" value="'.esc_attr($furui_notification_email).'">';
$html.= '</dd>';

// furui_ignore_specified_strings
$key = 'furui_ignore_specified_strings';
$html.= '<dt style="font-weight: bold;margin-top:20px;"><label for="'.esc_attr($key).'">'.esc_html__(\Furui\Option::$opts[$key], 'furui').'</label><br>';
$html.= '</dt>';
$html.= '<dd style="margin-left:0;">'.esc_html__('Input string each line.', 'furui').'<br>';
$html.= '<textarea name="'.esc_attr($key).'" id="'.esc_attr($key).'" cols="35" rows="7">';
$html.= esc_textarea($furui_ignore_specified_strings);
$html.= '</textarea></dd>';

// furui_check_frequency
$key = 'furui_check_frequency';
$html.= '<dt style="font-weight: bold;margin-top:20px;"><label for="'.esc_attr($key).'">'.esc_html__(\Furui\Option::$opts[$key], 'furui').'</label></dt>';
$html.= '<dd style="margin-left:0;">';
$html.= '<select name="'.esc_attr($key).'" id="'.esc_attr($key).'">';
foreach (array('daily', 'twicedaily', 'hourly') as $k => $v):
	$selected = $furui_check_frequency == $v ? ' selected="selected"' : '' ;
	$html.= '<option value="'.esc_attr($v).'"'.$selected.' />'.esc_html__($v, 'furui').'</option>';
endforeach;
$html.= '</select></dd>';

// latest check time
$latest_check_time = get_option('furui_latest_check_time') ?: __('Not recorded', 'furui') ;
$diff_found = get_option('furui_latest_diff_found') ? __('diff found', 'furui') : __('diff not found', 'furui') ;

$html.= '<dd style="margin-left:0;">'.esc_html(sprintf(__('Latest check time: %s', 'furui'), $latest_check_time)).' '.esc_html($diff_found).'</dd>';

if (get_option('furui_audit_failed')) {
	$html.= '<dd>'.esc_html__('The last audit did not complete. The comparison snapshot was not updated.', 'furui').'</dd>';
}

// next check time
$next = \Furui\FileAudit::dateString(wp_next_scheduled('furui_cron_hook'));
$html.= '<dd style="margin-left:0;">'.esc_html(sprintf(__('Next planned check time: %s', 'furui'), $next)).'</dd>';

$html.= '</dl>';

echo $html;
?>

<?php wp_nonce_field('furui_option', 'furui_nonce'); ?>

<p><input class="button-primary" type="submit" value="<?php esc_attr_e('Submit') ?>" /></p>

</div><!-- /inside -->

</div><!-- /wrap -->

</form>
