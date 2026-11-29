(function () {
  'use strict';

  var cfg = window.WKJPAHAdminOrder || {};
  var scopes = ['billing', 'shipping'];
  var stateByPrefecture = {
    '北海道':'JP01','青森県':'JP02','岩手県':'JP03','宮城県':'JP04','秋田県':'JP05','山形県':'JP06','福島県':'JP07',
    '茨城県':'JP08','栃木県':'JP09','群馬県':'JP10','埼玉県':'JP11','千葉県':'JP12','東京都':'JP13','神奈川県':'JP14',
    '新潟県':'JP15','富山県':'JP16','石川県':'JP17','福井県':'JP18','山梨県':'JP19','長野県':'JP20','岐阜県':'JP21',
    '静岡県':'JP22','愛知県':'JP23','三重県':'JP24','滋賀県':'JP25','京都府':'JP26','大阪府':'JP27','兵庫県':'JP28',
    '奈良県':'JP29','和歌山県':'JP30','鳥取県':'JP31','島根県':'JP32','岡山県':'JP33','広島県':'JP34','山口県':'JP35',
    '徳島県':'JP36','香川県':'JP37','愛媛県':'JP38','高知県':'JP39','福岡県':'JP40','佐賀県':'JP41','長崎県':'JP42',
    '熊本県':'JP43','大分県':'JP44','宮崎県':'JP45','鹿児島県':'JP46','沖縄県':'JP47'
  };
  var runtime = { billing: { sequence: 0 }, shipping: { sequence: 0 } };
  var writing = false;

  function normalizeZip(value) {
    return (value || '').toString().replace(/[^0-9]/g, '');
  }

  function field(scope, name) {
    return document.querySelector('#_' + scope + '_' + name + ', [name="_' + scope + '_' + name + '"]');
  }

  function fields(scope) {
    return {
      country: field(scope, 'country'),
      postcode: field(scope, 'postcode'),
      state: field(scope, 'state'),
      city: field(scope, 'city'),
      address1: field(scope, 'address_1')
    };
  }

  function dispatch(el) {
    if (!el) return;
    ['input', 'change'].forEach(function (type) {
      el.dispatchEvent(new Event(type, { bubbles: true }));
    });
    if (window.jQuery) window.jQuery(el).trigger('change');
  }

  function write(el, value) {
    if (!el || value == null || (el.value || '').toString() === value.toString()) return;
    writing = true;
    el.value = value;
    dispatch(el);
    writing = false;
  }

  function writeState(el, prefecture) {
    if (!el || !prefecture) return;
    if ((el.tagName || '').toLowerCase() !== 'select') {
      write(el, prefecture);
      return;
    }
    var canonical = stateByPrefecture[prefecture] || '';
    var numeric = canonical.replace(/^JP/, '');
    var desired = '';
    Array.prototype.some.call(el.options || [], function (option) {
      var value = (option.value || '').toUpperCase();
      if (value === canonical || value === numeric || (option.text || '').trim() === prefecture) {
        desired = option.value;
        return true;
      }
      return false;
    });
    if (desired) write(el, desired);
  }

  function statusElement(postcode) {
    if (!postcode) return null;
    var parent = postcode.parentElement || postcode;
    var status = parent.querySelector('.wkjpah-admin-order-status');
    if (!status) {
      status = document.createElement('span');
      status.className = 'wkjpah-admin-order-status';
      status.setAttribute('role', 'status');
      status.setAttribute('aria-live', 'polite');
      parent.appendChild(status);
    }
    return status;
  }

  function showStatus(postcode, message, state) {
    var status = statusElement(postcode);
    if (!status) return;
    status.textContent = message || '';
    status.className = 'wkjpah-admin-order-status' + (state ? ' is-' + state : '');
  }

  function applyAddress(scope, postcode, requestedZip, address, sequence) {
    var current = fields(scope);
    if (runtime[scope].sequence !== sequence || normalizeZip(postcode.value) !== requestedZip) return;
    if (!current.country || (current.country.value || '').toUpperCase() !== 'JP') {
      showStatus(postcode, '日本国外の住所には補完しません。', 'neutral');
      return;
    }
    writeState(current.state, address.pref || '');
    write(current.city, address.city || '');
    if (cfg.autoFillAddr1 === 'yes' && current.address1 && address.town) {
      var present = (current.address1.value || '').trim();
      var managed = runtime[scope].managedTown || '';
      var replace = cfg.overwrite === 'always' || !present || (!runtime[scope].userModified && managed && present === managed);
      if (replace) {
        write(current.address1, address.town);
        runtime[scope].managedTown = address.town;
        runtime[scope].userModified = false;
      }
    }
    showStatus(postcode, '郵便番号から住所候補を入力しました。内容を確認して注文を保存してください。', 'success');
  }

  function lookup(scope, postcode) {
    var current = fields(scope);
    var zip = normalizeZip(postcode.value);
    runtime[scope].sequence += 1;
    var sequence = runtime[scope].sequence;
    if (runtime[scope].controller) runtime[scope].controller.abort();
    if (zip.length !== 7) {
      showStatus(postcode, '', '');
      return;
    }
    if (!current.country || (current.country.value || '').toUpperCase() !== 'JP') {
      showStatus(postcode, '国が日本の場合だけ住所を補完します。', 'neutral');
      return;
    }
    runtime[scope].controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
    showStatus(postcode, '住所候補を確認しています…', 'loading');
    var body = new URLSearchParams({ action: cfg.action || '', nonce: cfg.nonce || '', zip: zip });
    fetch(cfg.ajaxUrl, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
      body: body.toString(),
      signal: runtime[scope].controller ? runtime[scope].controller.signal : undefined
    }).then(function (response) {
      return response.json();
    }).then(function (json) {
		if (runtime[scope].sequence !== sequence || normalizeZip(postcode.value) !== zip) return;
      if (!json || !json.success || !json.data || !json.data.addresses || !json.data.addresses.length) {
        showStatus(postcode, '該当する住所候補が見つかりません。', 'warning');
        return;
      }
      applyAddress(scope, postcode, zip, json.data.addresses[0], sequence);
    }).catch(function (error) {
      if (error && error.name === 'AbortError') return;
      if (runtime[scope].sequence === sequence) showStatus(postcode, '住所候補を取得できませんでした。', 'warning');
    });
  }

  function bindScope(scope) {
    var current = fields(scope);
    if (!current.postcode || current.postcode.dataset.wkjpahAdminOrderBound === '1') return;
    current.postcode.dataset.wkjpahAdminOrderBound = '1';
    var timer = null;
    function schedule() {
      window.clearTimeout(timer);
      timer = window.setTimeout(function () { lookup(scope, current.postcode); }, 300);
    }
    current.postcode.addEventListener('input', schedule);
    current.postcode.addEventListener('change', schedule);
    if (current.country) {
      current.country.addEventListener('change', function () {
        runtime[scope].sequence += 1;
        if (runtime[scope].controller) runtime[scope].controller.abort();
        if ((current.country.value || '').toUpperCase() === 'JP') schedule();
        else showStatus(current.postcode, '日本国外の住所には補完しません。', 'neutral');
      });
    }
    if (current.address1) {
      current.address1.addEventListener('input', function () {
        if (!writing) runtime[scope].userModified = true;
      });
    }
  }

  function bindAll() {
    scopes.forEach(bindScope);
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', bindAll);
  else bindAll();
  new MutationObserver(bindAll).observe(document.documentElement, { childList: true, subtree: true });
}());
