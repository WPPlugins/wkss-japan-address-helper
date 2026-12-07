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
		var collapse = document.querySelector('.wkjpah-header-collapse');
		var expand = document.querySelector('.wkjpah-header-expand');
		var compactHeader = document.getElementById('wkjpah-compact-header');
		var mainHeader = document.getElementById('wkjpah-main-header');
		if(!wrap){
			return;
		}
		var guidanceKey = 'wkss_ui_guidance_mode';
		var modes = ['guide', 'standard', 'compact'];
		var summaries = {
			guide: '入力のしかた・操作後の動き・注意点まで確認できます。',
			standard: '要点を確認しながら設定できます。',
			compact: '説明を抑えて操作項目を優先します。'
		};
		function normalizeMode(mode){
			return modes.indexOf(mode) !== -1 ? mode : 'standard';
		}
		function readGuidanceMode(){
			try{
				var saved = window.localStorage.getItem(guidanceKey);
				if(saved){ return normalizeMode(saved); }
				var legacy = window.localStorage.getItem('wkjpah_detail_display');
				if(legacy === 'detail'){ return 'guide'; }
				if(legacy === 'simple'){ return 'compact'; }
			}catch(e){}
			return 'standard';
		}
		function applyGuidanceMode(mode, saveMode){
			var normalized = normalizeMode(mode);
			modes.forEach(function(name){ wrap.classList.remove('wkjpah-guidance-' + name); });
			wrap.classList.add('wkjpah-guidance-' + normalized);
			wrap.classList.toggle('wkjpah-detail-on', normalized === 'guide');
			wrap.classList.toggle('wkjpah-detail-off', normalized !== 'guide');
			wrap.dataset.wkjpahGuidanceMode = normalized;
			document.querySelectorAll('.wkjpah-guidance-button').forEach(function(button){
				var active = button.getAttribute('data-wkjpah-guidance-mode') === normalized;
				button.classList.toggle('is-active', active);
				button.setAttribute('aria-pressed', active ? 'true' : 'false');
			});
			document.querySelectorAll('.wkjpah-guidance-select').forEach(function(select){ select.value = normalized; });
			document.querySelectorAll('.wkjpah-guidance-summary').forEach(function(summary){ summary.textContent = summaries[normalized]; });
			if(saveMode !== false){
				try{ window.localStorage.setItem(guidanceKey, normalized); }catch(e){}
			}
		}
		document.querySelectorAll('.wkjpah-guidance-button').forEach(function(button){
			button.addEventListener('click', function(){ applyGuidanceMode(button.getAttribute('data-wkjpah-guidance-mode'), true); });
		});
		document.querySelectorAll('.wkjpah-guidance-select').forEach(function(select){
			select.addEventListener('change', function(){ applyGuidanceMode(select.value, true); });
		});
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
		function syncGuidanceMode(){
			applyGuidanceMode(readGuidanceMode(), false);
		}
		window.addEventListener('storage', function(event){
			if(event.key === guidanceKey || event.key === null){
				syncGuidanceMode();
			}
		});
		window.addEventListener('pageshow', syncGuidanceMode);
		window.addEventListener('focus', syncGuidanceMode);
		syncGuidanceMode();
		document.querySelectorAll('.wkjpah-context-help').forEach(function(help, index){
			var toggle = help.querySelector('.wkjpah-context-help-toggle');
			if(!toggle){ return; }
			var body = document.createElement('div');
			var bodyId = 'wkjpah-context-help-' + (index + 1);
			body.className = 'wkjpah-context-help-body';
			body.id = bodyId;
			while(toggle.nextSibling){ body.appendChild(toggle.nextSibling); }
			help.appendChild(body);
			toggle.setAttribute('aria-controls', bodyId);
			toggle.setAttribute('aria-expanded', 'false');
			toggle.setAttribute('aria-label', toggle.textContent.trim() + 'の説明を開く');
			body.hidden = true;
			help.classList.add('wkjpah-context-help-ready');
			toggle.addEventListener('click', function(){
				var expanded = toggle.getAttribute('aria-expanded') === 'true';
				toggle.setAttribute('aria-expanded', expanded ? 'false' : 'true');
				toggle.setAttribute('aria-label', toggle.textContent.trim() + (expanded ? 'の説明を開く' : 'の説明を閉じる'));
				body.hidden = expanded;
			});
		});
		document.querySelectorAll('.wkjpah-test-preset').forEach(function(button){
			button.addEventListener('click', function(){
				var form = button.closest('.wkjpah-diagnostic-form');
				if(!form){ return; }
				var values = {
					test_country: button.getAttribute('data-country') || 'JP',
					test_postcode: button.getAttribute('data-postcode') || '',
					test_state: button.getAttribute('data-state') || '',
					test_city: button.getAttribute('data-city') || '',
					test_address_1: button.getAttribute('data-address') || ''
				};
				Object.keys(values).forEach(function(name){
					var field = form.querySelector('[name="' + name + '"]');
					if(field){ field.value = values[name]; }
				});
				var status = form.querySelector('.wkjpah-preset-status');
				if(status){ status.textContent = button.textContent + 'を入力しました。内容を確認して「住所をテストする」を押してください。'; }
				var firstField = form.querySelector('[name="test_country"]');
				if(firstField){ firstField.focus(); }
			});
		});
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
