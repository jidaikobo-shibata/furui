jQuery(function($) {
// 開いた時に#link_が来ていてもfocus扱いにして、当該ログを開く？
	if( typeof $('#furui_log_wrapper') === 'undefined' ) return;

	const $datelist = $('#furui_datelist'),
				$loglist = $('#furui_loglist'),
				$each_log_trigger = $datelist.find('a'),
				$each_log_target = $loglist.find('.furui_loglist_each'),
				$each_log_return_link = $each_log_target.find('.furui_return_link');
	let target = '';
	if(location.href.indexOf('#')) target_id = location.href.split('#')[1];
	$each_log_target.each(function(){
		$(this).attr('tabindex', -1);
		if(this.id === target_id){
			$each_log_trigger.filter('#link_'+target_id).attr('aria-current', true).closest('details').prop('open',true);
		}else{
			$(this).addClass('furui_dn');
		}
	});

	$each_log_trigger.on('click focus',function(e){
		const $trigger = $(this),
					$target = $($trigger.attr('href')),
					type = e.type;
		if(type === 'click' ){
			e.preventDefault();
		}
		$each_log_trigger.removeAttr('aria-current');
		$each_log_target.addClass('furui_dn').removeClass('hide-if-js');
		$trigger.attr('aria-current', true);
		$target.removeClass('furui_dn');
		if(type === 'click' ){
			$target.focus();
			window.location.hash = $target.attr('id');
			return false;
		}
	});

	$each_log_return_link.on('click', function(e){
		const $trigger = $(this),
					$target = $($trigger.attr('href'));
		e.preventDefault();
		$target.focus();
		return false;
	});

});
