(function(){
	function ready(fn){
		if(document.readyState !== 'loading'){
			fn();
			return;
		}
		document.addEventListener('DOMContentLoaded', fn);
	}
	ready(function(){
		var wrap = document.querySelector('.wkjpah-wrap');
		var toggle = document.getElementById('wkjpah-detail-toggle');
		var compactToggle = document.getElementById('wkjpah-compact-detail-toggle');
		var collapse = document.querySelector('.wkjpah-header-collapse');
		var expand = document.querySelector('.wkjpah-header-expand');
		var compactHeader = document.getElementById('wkjpah-compact-header');
		var mainHeader = document.getElementById('wkjpah-main-header');
		if(!wrap || !toggle){
			return;
		}
		var key = 'wkjpah_detail_display';
		var saved = '';
		try{
			saved = window.localStorage.getItem(key) || '';
		}catch(e){}
		if(saved === 'simple'){
			toggle.checked = false;
		}
		function apply(){
			wrap.classList.toggle('wkjpah-detail-on', toggle.checked);
			wrap.classList.toggle('wkjpah-detail-off', !toggle.checked);
			if(compactToggle){
				compactToggle.checked = toggle.checked;
			}
			try{
				window.localStorage.setItem(key, toggle.checked ? 'detail' : 'simple');
			}catch(e){}
		}
		toggle.addEventListener('change', apply);
		if(compactToggle){
			compactToggle.addEventListener('change', function(){
				toggle.checked = compactToggle.checked;
				apply();
			});
		}
		function setCompact(isCompact, moveFocus){
			document.documentElement.classList.toggle('wkjpah-header-compact', isCompact);
			if(mainHeader){
				mainHeader.setAttribute('aria-hidden', isCompact ? 'true' : 'false');
			}
			if(compactHeader){
				compactHeader.setAttribute('aria-hidden', isCompact ? 'false' : 'true');
			}
			if(collapse){
				collapse.setAttribute('aria-expanded', isCompact ? 'false' : 'true');
			}
			if(expand){
				expand.setAttribute('aria-expanded', isCompact ? 'false' : 'true');
			}
			try{
				window.localStorage.setItem('wkss_ui_header_compact', isCompact ? '1' : '0');
			}catch(e){}
			if(moveFocus){
				(isCompact ? expand : collapse).focus();
			}
		}
		if(collapse && expand){
			collapse.addEventListener('click', function(){ setCompact(true, true); });
			expand.addEventListener('click', function(){ setCompact(false, true); });
			setCompact(document.documentElement.classList.contains('wkjpah-header-compact'), false);
		}
		var clock = document.querySelector('.wkjpah-server-time');
		if(clock){
			var epoch = parseInt(clock.getAttribute('data-server-epoch'), 10) * 1000;
			var offset = parseInt(clock.getAttribute('data-server-offset'), 10) * 1000;
			var started = Date.now();
			function pad(value){ return String(value).padStart(2, '0'); }
			function updateClock(){
				var current = new Date(epoch + (Date.now() - started) + offset);
				clock.textContent = current.getUTCFullYear() + '-' + pad(current.getUTCMonth() + 1) + '-' + pad(current.getUTCDate()) + ' ' + pad(current.getUTCHours()) + ':' + pad(current.getUTCMinutes()) + ':' + pad(current.getUTCSeconds());
			}
			updateClock();
			window.setInterval(updateClock, 1000);
		}
		apply();
		document.querySelectorAll('.wkjpah-wrap form').forEach(function(form){
			form.addEventListener('submit', function(){
				var state = form.querySelector('.wkjpah-save-state');
				if(state){
					state.textContent = '保存中…';
				}
				var importState = form.querySelector('.wkjpah-import-state');
				if(importState){
					form.setAttribute('aria-busy', 'true');
					importState.textContent = '郵便番号データを取り込んでいます。完了メッセージが表示されるまで、この画面を閉じたり再読み込みしたりせず、そのままお待ちください。';
				}
			});
		});
	});
})();
