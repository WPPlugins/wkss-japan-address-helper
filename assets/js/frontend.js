(function () {
  'use strict';

  var cfg = window.WKJPAH || {};
  var lastZipByName = {};

  function log() {
    if (cfg.debug === 'yes' && window.console && console.log) {
      console.log.apply(console, ['[WKJPAH]'].concat(Array.prototype.slice.call(arguments)));
    }
  }

  function normalizeZip(value) {
    return (value || '').toString().replace(/[^0-9]/g, '').slice(0, 7);
  }

  function cssEscape(value) {
    if (window.CSS && CSS.escape) return CSS.escape(value);
    return String(value).replace(/([ #;?%&,.+*~\':"!^$[\]()=>|/@])/g, '\\$1');
  }

  function byName(name) {
    if (!name) return null;
    return document.querySelector('[name="' + cssEscape(name) + '"]');
  }

  function dispatchEvents(el) {
    if (!el) return;
    ['input', 'change'].forEach(function (type) {
      var ev = new Event(type, { bubbles: true });
      el.dispatchEvent(ev);
    });
  }

  function setValue(el, value) {
    if (!el || value == null) return;
    if (cfg.overwrite !== 'always' && el.value) return;
    el.value = value;
    dispatchEvents(el);
  }

  function detectPrefix(postcodeEl) {
    var name = postcodeEl && postcodeEl.name ? postcodeEl.name : '';
    if (name.indexOf('[postcode]') !== -1) return name.replace('[postcode]', '');
    if (name === 'billing_postcode') return 'billing';
    if (name === 'shipping_postcode') return 'shipping';
    if (name === 'calc_shipping_postcode') return 'calc_shipping';
    return '';
  }

  function fieldsFor(prefix) {
    if (prefix === 'billing') {
      return {
        country: byName('billing_country'),
        postcode: byName('billing_postcode'),
        state: byName('billing_state'),
        city: byName('billing_city'),
        address1: byName('billing_address_1'),
        address2: byName('billing_address_2')
      };
    }
    if (prefix === 'shipping') {
      return {
        country: byName('shipping_country'),
        postcode: byName('shipping_postcode'),
        state: byName('shipping_state'),
        city: byName('shipping_city'),
        address1: byName('shipping_address_1'),
        address2: byName('shipping_address_2')
      };
    }
    if (prefix === 'calc_shipping') {
      return {
        country: byName('calc_shipping_country'),
        postcode: byName('calc_shipping_postcode'),
        state: byName('calc_shipping_state'),
        city: byName('calc_shipping_city'),
        address1: null,
        address2: null
      };
    }
    return {
      country: byName(prefix + '[country]'),
      postcode: byName(prefix + '[postcode]'),
      state: byName(prefix + '[state]'),
      city: byName(prefix + '[city]'),
      address1: byName(prefix + '[address_1]'),
      address2: byName(prefix + '[address_2]')
    };
  }

  function getCartStore() {
    if (window.wc && wc.wcBlocksData && wc.wcBlocksData.cartStore) return wc.wcBlocksData.cartStore;
    return null;
  }

  function getCustomerData() {
    try {
      var cartStore = getCartStore();
      if (!cartStore || !window.wp || !wp.data || !wp.data.select) return null;
      return wp.data.select(cartStore).getCustomerData();
    } catch (e) {
      return null;
    }
  }

  function updateCustomerData(payload) {
    try {
      var cartStore = getCartStore();
      if (!cartStore || !window.wp || !wp.data || !wp.data.dispatch) return false;
      wp.data.dispatch(cartStore).updateCustomerData(payload, true);
      return true;
    } catch (e) {
      log('updateCustomerData failed', e);
      return false;
    }
  }

  function mergeAddress(base, patch) {
    var out = {};
    base = base && typeof base === 'object' ? base : {};
    Object.keys(base).forEach(function (k) { out[k] = base[k]; });
    Object.keys(patch).forEach(function (k) {
      if (patch[k] !== '' && patch[k] != null) out[k] = patch[k];
    });
    return out;
  }

  function persistBlocks(prefix, zip, address) {
    var cd = getCustomerData() || {};
    var patch = {
      country: 'JP',
      postcode: zip,
      state: address.pref || '',
      city: address.city || '',
      address_1: cfg.autoFillAddr1 === 'yes' ? (address.town || '') : ''
    };
    var payload = {};
    if (prefix.indexOf('shipping_address') !== -1 || prefix === 'shipping' || prefix === 'calc_shipping') {
      payload.shippingAddress = mergeAddress(cd.shippingAddress || {}, patch);
    }
    if (prefix.indexOf('billing_address') !== -1 || prefix === 'billing') {
      payload.billingAddress = mergeAddress(cd.billingAddress || {}, patch);
    }
    if (Object.keys(payload).length) updateCustomerData(payload);
  }

  function applyAddress(postcodeEl, address) {
    var prefix = detectPrefix(postcodeEl);
    var fields = fieldsFor(prefix);
    var zip = normalizeZip(postcodeEl.value);

    setValue(fields.country, 'JP');
    setValue(fields.postcode, zip);
    setValue(fields.state, address.pref || '');
    setValue(fields.city, address.city || '');
    if (cfg.autoFillAddr1 === 'yes') setValue(fields.address1, address.town || '');

    persistBlocks(prefix, zip, address);
    log('applied', prefix, address);
  }

  function lookup(postcodeEl) {
    var zip = normalizeZip(postcodeEl.value);
    if (zip.length !== 7) return;
    if (lastZipByName[postcodeEl.name || postcodeEl.id || 'zip'] === zip) return;
    lastZipByName[postcodeEl.name || postcodeEl.id || 'zip'] = zip;

    var body = new URLSearchParams();
    body.append('action', cfg.action);
    body.append('nonce', cfg.nonce);
    body.append('zip', zip);

    fetch(cfg.ajaxUrl, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
      body: body.toString()
    })
      .then(function (res) { return res.json(); })
      .then(function (json) {
        if (!json || !json.success || !json.data || !json.data.addresses || !json.data.addresses.length) {
          log('not found', zip, json);
          return;
        }
        applyAddress(postcodeEl, json.data.addresses[0]);
      })
      .catch(function (e) { log('lookup error', e); });
  }

  function isPostcodeInput(el) {
    if (!el) return false;
    var name = el.name || '';
    var id = el.id || '';
    return name.endsWith('[postcode]') ||
      name === 'billing_postcode' ||
      name === 'shipping_postcode' ||
      name === 'calc_shipping_postcode' ||
      id === 'billing_postcode' ||
      id === 'shipping_postcode' ||
      id === 'calc_shipping_postcode';
  }

  function onInput(e) {
    var el = e.target;
    if (!isPostcodeInput(el)) return;
    var zip = normalizeZip(el.value);
    if (zip.length === 7) lookup(el);
  }

  document.addEventListener('input', onInput, true);
  document.addEventListener('change', onInput, true);
  document.addEventListener('blur', onInput, true);
})();
