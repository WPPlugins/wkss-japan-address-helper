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
			try{
				window.localStorage.setItem(key, toggle.checked ? 'detail' : 'simple');
			}catch(e){}
		}
		toggle.addEventListener('change', apply);
		apply();
		document.querySelectorAll('.wkjpah-wrap form').forEach(function(form){
			form.addEventListener('submit', function(){
				var state = form.querySelector('.wkjpah-save-state');
				if(state){
					state.textContent = '保存中…';
				}
			});
		});
	});
})();
