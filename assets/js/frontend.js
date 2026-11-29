(function () {
  'use strict';

  var cfg = window.WKJPAH || {};
  var lastZipByScope = {};
  var addressRowsByScope = {};
  var addressRowsZipByScope = {};
  var managedTownByScope = {};
  var lookupSeqByScope = {};
  var selectedCountryByScope = {};
  var wkjpahWritingElements = typeof WeakSet !== 'undefined' ? new WeakSet() : null;

  var prefectureByCode = {
    JP01: '北海道', JP02: '青森県', JP03: '岩手県', JP04: '宮城県', JP05: '秋田県', JP06: '山形県', JP07: '福島県',
    JP08: '茨城県', JP09: '栃木県', JP10: '群馬県', JP11: '埼玉県', JP12: '千葉県', JP13: '東京都', JP14: '神奈川県',
    JP15: '新潟県', JP16: '富山県', JP17: '石川県', JP18: '福井県', JP19: '山梨県', JP20: '長野県', JP21: '岐阜県',
    JP22: '静岡県', JP23: '愛知県', JP24: '三重県', JP25: '滋賀県', JP26: '京都府', JP27: '大阪府', JP28: '兵庫県',
    JP29: '奈良県', JP30: '和歌山県', JP31: '鳥取県', JP32: '島根県', JP33: '岡山県', JP34: '広島県', JP35: '山口県',
    JP36: '徳島県', JP37: '香川県', JP38: '愛媛県', JP39: '高知県', JP40: '福岡県', JP41: '佐賀県', JP42: '長崎県',
    JP43: '熊本県', JP44: '大分県', JP45: '宮崎県', JP46: '鹿児島県', JP47: '沖縄県'
  };

  var prefectureCodeByName = {};
  Object.keys(prefectureByCode).forEach(function (code) {
    prefectureCodeByName[prefectureByCode[code]] = code;
  });

  function log() {
    if (cfg.debug === 'yes' && window.console && console.log) {
      console.log.apply(console, ['[WKJPAH]'].concat(Array.prototype.slice.call(arguments)));
    }
  }

  function normalizeZip(value) {
    return (value || '').toString().replace(/[^0-9]/g, '').slice(0, 7);
  }

  function normalizeText(value) {
    return (value || '').toString().replace(/[\s　]+/g, '').trim();
  }

  function isJapaneseCountry(value) {
    value = (value || '').toString().trim().toUpperCase();
    return value === '' || value === 'JP';
  }

  function countryAllowsJapan(scope, value) {
    if (scope && Object.prototype.hasOwnProperty.call(selectedCountryByScope, scope)) {
      return isJapaneseCountry(selectedCountryByScope[scope]);
    }
    return isJapaneseCountry(value);
  }

  function cssEscape(value) {
    if (window.CSS && CSS.escape) return CSS.escape(value);
    return String(value).replace(/([ #;?%&,.+*~\':"!^$[\]()=>|/@])/g, '\\$1');
  }

  function byName(name) {
    if (!name) return null;
    return document.querySelector('[name="' + cssEscape(name) + '"]');
  }

  function byAutocomplete(section, field) {
    if (!section || !field) return null;
    return document.querySelector(
      '[autocomplete~="section-' + cssEscape(section) + '"][autocomplete~="' + cssEscape(field) + '"]'
    );
  }

  function inputKey(el) {
    if (!el) return '';
    return el.name || el.id || 'zip';
  }

  function dispatchEvents(el) {
    if (!el) return;
    if (wkjpahWritingElements) wkjpahWritingElements.add(el);
    try {
      ['input', 'change'].forEach(function (type) {
        var ev = new Event(type, { bubbles: true });
        el.dispatchEvent(ev);
      });
    } finally {
      if (wkjpahWritingElements) wkjpahWritingElements.delete(el);
    }
  }

  function writeElementValue(el, value) {
    if (!el) return;
    var prototype = el.tagName && el.tagName.toLowerCase() === 'select'
      ? window.HTMLSelectElement && window.HTMLSelectElement.prototype
      : window.HTMLInputElement && window.HTMLInputElement.prototype;
    var descriptor = prototype ? Object.getOwnPropertyDescriptor(prototype, 'value') : null;

    // Blocks fields are controlled by React. Calling the native setter makes the
    // subsequent input/change events visible to React as well as classic checkout.
    if (descriptor && typeof descriptor.set === 'function') {
      descriptor.set.call(el, value);
    } else {
      el.value = value;
    }
  }

  function setValue(el, value) {
    if (!el || value == null) return;
    if (cfg.overwrite !== 'always' && el.value) return;
    if ((el.value || '').toString() === value.toString()) return;
    writeElementValue(el, value);
    dispatchEvents(el);
  }

  // Prefecture and municipality are deterministic postal-code components.
  // Unlike street/town address, they must be corrected even when an old value exists.
  function setValueForced(el, value) {
    if (!el || value == null || value === '') return;
    if ((el.value || '').toString() === value.toString()) return;
    writeElementValue(el, value);
    dispatchEvents(el);
  }

  // In empty-only mode, WJAH may replace a non-empty town only when this page
  // session still knows that exact value was written by WJAH and the shopper has
  // not edited it since. This state is kept only in JavaScript memory.
  function canReplaceManagedTown(currentValue, managedState, newTown) {
    if (!newTown) return false;
    if (cfg.overwrite === 'always') return true;

    var current = normalizeText(currentValue);
    if (!current) return true;
    if (!managedState || managedState.userModified) return false;

    var previous = normalizeText(managedState.town || '');
    return !!previous && current === previous;
  }

  function prefectureCode(prefecture) {
    return prefectureCodeByName[(prefecture || '').toString()] || '';
  }

  function setPrefectureForced(el, prefecture) {
    if (!el || !prefecture) return;

    var code = prefectureCode(prefecture);
    var tag = el.tagName ? el.tagName.toLowerCase() : '';

    if (tag === 'select') {
      var desired = '';
      Array.prototype.some.call(el.options || [], function (option) {
        var optionValue = (option.value || '').toString();
        var optionText = (option.text || '').toString();
        var displayFromCode = prefectureByCode[optionValue.toUpperCase()] || '';
        if ((code && optionValue.toUpperCase() === code) ||
            normalizeText(optionText) === normalizeText(prefecture) ||
            normalizeText(displayFromCode) === normalizeText(prefecture) ||
            normalizeText(optionValue) === normalizeText(prefecture)) {
          desired = optionValue;
          return true;
        }
        return false;
      });
      setValueForced(el, desired || code || prefecture);
      return;
    }

    // WooCommerce commonly stores Japanese states as JP01-JP47.
    // Preserve that representation when the current field already uses a code.
    var current = (el.value || '').toString().toUpperCase();
    setValueForced(el, /^JP\d{2}$/.test(current) && code ? code : prefecture);
  }

  function detectPrefix(postcodeEl) {
    var name = postcodeEl && postcodeEl.name ? postcodeEl.name : '';
    if (name.indexOf('[postcode]') !== -1) return name.replace('[postcode]', '');
    if (name === 'billing_postcode') return 'billing';
    if (name === 'shipping_postcode') return 'shipping';
    if (name === 'calc_shipping_postcode') return 'calc_shipping';
    return '';
  }

  function stateScope(prefix, el) {
    var value = (prefix || '').toString().toLowerCase();
    if (value.indexOf('calc_shipping') !== -1) return 'calc_shipping';
    if (value.indexOf('shipping') !== -1) return 'shipping';
    if (value.indexOf('billing') !== -1) return 'billing';
    return value || inputKey(el);
  }

  function detectAddressPrefix(addressEl) {
    if (!addressEl) return '';
    var name = addressEl.name || '';
    var id = addressEl.id || '';
    if (name.indexOf('[address_1]') !== -1) return name.replace('[address_1]', '');
    if (name === 'billing_address_1' || id === 'billing_address_1') return 'billing';
    if (name === 'shipping_address_1' || id === 'shipping_address_1') return 'shipping';
    return '';
  }

  function detectCountryPrefix(countryEl) {
    if (!countryEl) return '';
    var name = countryEl.name || '';
    var id = countryEl.id || '';
    var autocomplete = (countryEl.getAttribute && countryEl.getAttribute('autocomplete') || '').toString().toLowerCase();
    if (name.indexOf('[country]') !== -1) return name.replace('[country]', '');
    if (name === 'billing_country' || id === 'billing_country') return 'billing';
    if (name === 'shipping_country' || id === 'shipping_country') return 'shipping';
    if (name === 'calc_shipping_country' || id === 'calc_shipping_country') return 'calc_shipping';
    // Checkout Blocks country selects can be anonymous. Their autocomplete
    // tokens are the stable public signal that identifies the address scope.
    if (autocomplete.split(/\s+/).indexOf('country') !== -1) {
      if (autocomplete.split(/\s+/).indexOf('section-shipping') !== -1) return 'shipping';
      if (autocomplete.split(/\s+/).indexOf('section-billing') !== -1) return 'billing';
    }
    return '';
  }

  function noteAddressEdit(el) {
    var prefix = detectAddressPrefix(el);
    if (!prefix) return;
    var scope = stateScope(prefix, el);
    var managed = managedTownByScope[scope];
    if (!managed) return;
    if (wkjpahWritingElements && wkjpahWritingElements.has(el)) return;

    // Any value that no longer exactly matches WJAH's last managed town is treated
    // as shopper/external input and is never auto-overwritten in empty-only mode.
    if (normalizeText(el.value || '') !== normalizeText(managed.town || '')) {
      managed.userModified = true;
    }
  }

  function bootstrapManagedTown(scope, fields, zip, rows) {
    if (!scope || managedTownByScope[scope] || !fields || !fields.address1) return;
    var current = normalizeText(fields.address1.value || '');
    if (!current) return;

    var matchedTown = '';
    (rows || []).some(function (row) {
      var town = row && row.town ? row.town.toString() : '';
      if (town && current === normalizeText(town)) {
        matchedTown = town;
        return true;
      }
      return false;
    });

    // Migration/re-render fallback: if address_1 contains only the exact postal town
    // for the currently resolved postcode, it is safe to treat that town as managed.
    // Any added house number, building text, or other edit prevents ownership.
    if (matchedTown) {
      managedTownByScope[scope] = {
        postcode: zip,
        town: matchedTown,
        userModified: false
      };
    }
  }

  function fieldsFor(prefix) {
    if (prefix === 'billing') {
      return {
        country: byName('billing_country') || byAutocomplete('billing', 'country'),
        postcode: byName('billing_postcode'),
        state: byName('billing_state'),
        city: byName('billing_city'),
        address1: byName('billing_address_1'),
        address2: byName('billing_address_2')
      };
    }
    if (prefix === 'shipping') {
      return {
        country: byName('shipping_country') || byAutocomplete('shipping', 'country'),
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
      var dispatcher = wp.data.dispatch(cartStore);

      // Keep the Blocks-controlled inputs in sync immediately. updateCustomerData
      // persists the same payload to Store API, while these actions update the
      // local cart store that renders the address fields.
      if (payload.shippingAddress && typeof dispatcher.setShippingAddress === 'function') {
        dispatcher.setShippingAddress(payload.shippingAddress);
      }
      if (payload.billingAddress && typeof dispatcher.setBillingAddress === 'function') {
        dispatcher.setBillingAddress(payload.billingAddress);
      }
      // Let the Store API response update the cart store as one complete address.
      // With editing=true, WooCommerce intentionally keeps the existing customer
      // data in the store; a controlled Blocks state selector can therefore retain
      // the old prefecture even though the city input has already changed.
      dispatcher.updateCustomerData(payload, false);
      return true;
    } catch (e) {
      log('updateCustomerData failed', e);
      return false;
    }
  }

  function blocksAddressMatches(current, expected) {
    current = current && typeof current === 'object' ? current : {};
    expected = expected && typeof expected === 'object' ? expected : {};
    return normalizeZip(current.postcode || '') === normalizeZip(expected.postcode || '') &&
      normalizeText(current.state || '') === normalizeText(expected.state || '') &&
      normalizeText(current.city || '') === normalizeText(expected.city || '');
  }

  function setBlocksAddressLocal(prefix, address) {
    try {
      var cartStore = getCartStore();
      if (!cartStore || !window.wp || !wp.data || !wp.data.dispatch) return false;
      var dispatcher = wp.data.dispatch(cartStore);
      if ((prefix.indexOf('shipping') !== -1 || prefix === 'calc_shipping') &&
          typeof dispatcher.setShippingAddress === 'function') {
        dispatcher.setShippingAddress(address);
        return true;
      }
      if (prefix === 'billing' && typeof dispatcher.setBillingAddress === 'function') {
        dispatcher.setBillingAddress(address);
        return true;
      }
    } catch (e) {
      log('setBlocksAddressLocal failed', e);
    }
    return false;
  }

  // Checkout Blocks can finish its own debounced postcode update after WJAH's
  // lookup and restore the address snapshot that existed before autofill. Recheck
  // only the deterministic postcode/state/city components for a short bounded
  // period and restore the already-built complete address when that race occurs.
  function scheduleBlocksReconcile(prefix, postcodeEl, expectedAddress) {
    var scope = stateScope(prefix, postcodeEl);
    var scheduledSequence = lookupSeqByScope[scope] || 0;
    [100, 400, 1000, 2000, 3500, 6000, 10000, 15000].forEach(function (delay) {
      window.setTimeout(function () {
        // A postcode or country edit invalidates every reconciliation scheduled
        // for the older address snapshot.
        if ((lookupSeqByScope[scope] || 0) !== scheduledSequence) return;

        var currentData = getCustomerData() || {};
        var current = (prefix.indexOf('shipping') !== -1 || prefix === 'calc_shipping')
          ? currentData.shippingAddress
          : currentData.billingAddress;
        if (current && !isJapaneseCountry(current.country)) return;
        if (!blocksAddressMatches(current, expectedAddress)) {
          setBlocksAddressLocal(prefix, expectedAddress);
          log('reconciled delayed Blocks address snapshot', prefix, normalizeZip(expectedAddress.postcode || ''));
        }
      }, delay);
    });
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

  function buildBlocksAddress(base, zip, address, managedState) {
    base = base && typeof base === 'object' ? base : {};
    var patch = {
      postcode: zip,
      state: prefectureCode(address.pref || '') || address.pref || '',
      city: address.city || ''
    };
    var townManaged = false;

    if (cfg.autoFillAddr1 === 'yes' && canReplaceManagedTown(base.address_1 || '', managedState, address.town || '')) {
      patch.address_1 = address.town || '';
      townManaged = true;
    }

    return {
      address: mergeAddress(base, patch),
      townManaged: townManaged
    };
  }

  function persistBlocks(prefix, postcodeEl, zip, address, managedState) {
    var cd = getCustomerData() || {};
    var payload = {};
    var townManaged = false;
    var built;

    if (prefix.indexOf('shipping_address') !== -1 || prefix === 'shipping' || prefix === 'calc_shipping') {
      built = buildBlocksAddress(cd.shippingAddress || {}, zip, address, managedState);
      payload.shippingAddress = built.address;
      townManaged = townManaged || built.townManaged;
    }
    if (prefix.indexOf('billing_address') !== -1 || prefix === 'billing') {
      built = buildBlocksAddress(cd.billingAddress || {}, zip, address, managedState);
      payload.billingAddress = built.address;
      townManaged = townManaged || built.townManaged;
    }
    if (Object.keys(payload).length) updateCustomerData(payload);
    if (payload.shippingAddress) scheduleBlocksReconcile(prefix, postcodeEl, payload.shippingAddress);
    if (payload.billingAddress) scheduleBlocksReconcile(prefix, postcodeEl, payload.billingAddress);
    return townManaged;
  }

  function isBlocksAddressInput(el) {
    if (!el || typeof el.closest !== 'function') return false;
    return !!el.closest('.wc-block-checkout, .wc-block-cart, .wc-block-components-address-form');
  }

  function applyAddress(postcodeEl, address) {
    var prefix = detectPrefix(postcodeEl);
    var scope = stateScope(prefix, postcodeEl);
    var fields = fieldsFor(prefix);
    if (fields.country && !countryAllowsJapan(scope, fields.country.value)) return;
    var customerData = getCustomerData() || {};
    var blocksAddress = (prefix.indexOf('shipping') !== -1 || prefix === 'calc_shipping')
      ? customerData.shippingAddress
      : customerData.billingAddress;
    if (blocksAddress && !isJapaneseCountry(blocksAddress.country)) return;
    var zip = normalizeZip(postcodeEl.value);
    bootstrapManagedTown(scope, fields, zip, [address]);
    var managedState = managedTownByScope[scope] || null;
    var townManaged = false;

    // Persist only for Blocks-controlled inputs. Classic Checkout may load the
    // Blocks data store too; writing that store from a Classic field can replay
    // an older JP customer country and undo a shopper's foreign-country choice.
    if (isBlocksAddressInput(postcodeEl)) {
      townManaged = persistBlocks(prefix, postcodeEl, zip, address, managedState) || townManaged;
    }

    if (fields.country && !fields.country.value) setValue(fields.country, 'JP');
    setValue(fields.postcode, zip);

    // Postal code defines prefecture and municipality, so stale values must not survive.
    setPrefectureForced(fields.state, address.pref || '');
    setValueForced(fields.city, address.city || '');

    // Town is replaced only when the current value is blank or still exactly matches
    // the WJAH-managed town for this billing/shipping scope. Detailed shopper input
    // remains untouched in empty-only mode.
    if (cfg.autoFillAddr1 === 'yes' && fields.address1 && canReplaceManagedTown(fields.address1.value || '', managedState, address.town || '')) {
      setValueForced(fields.address1, address.town || '');
      townManaged = true;
    }

    if (townManaged && address.town) {
      managedTownByScope[scope] = {
        postcode: zip,
        town: address.town,
        userModified: false
      };
    } else if (managedState && fields.address1 && normalizeText(fields.address1.value || '') !== normalizeText(managedState.town || '')) {
      managedState.userModified = true;
    }

    log('applied', prefix, address);
  }

  function stateDisplayValue(el) {
    if (!el) return '';
    var value = (el.value || '').toString();
    var upper = value.toUpperCase();
    if (prefectureByCode[upper]) return prefectureByCode[upper];
    if (el.tagName && el.tagName.toLowerCase() === 'select' && el.selectedIndex >= 0) {
      var option = el.options[el.selectedIndex];
      if (option && option.text) return option.text;
    }
    return value;
  }

  function uniqueExpected(rows, key) {
    var out = [];
    (rows || []).forEach(function (row) {
      var value = row && row[key] ? row[key].toString() : '';
      if (value && out.indexOf(value) === -1) out.push(value);
    });
    return out;
  }

  function matchesAny(value, expected) {
    var needle = normalizeText(value);
    if (!needle) return true;
    return expected.some(function (candidate) {
      return needle === normalizeText(candidate);
    });
  }

  function targetIncludesPrefix(prefix) {
    var target = cfg.addressCheckTarget || 'both';
    var scope = stateScope(prefix, null);
    if (target === 'both') return scope === 'billing' || scope === 'shipping';
    if (target === 'billing') return scope === 'billing';
    if (target === 'shipping') {
      if (scope === 'shipping') return true;
      if (scope !== 'billing') return false;
      return !byName('shipping_postcode') && !byName('shipping_address_1');
    }
    return false;
  }

  function addressHasHouseNumberLikeText(value) {
    return /[0-9０-９]/.test(value) || /(丁目|番地|番|号|-)/.test(value);
  }

  function ensureWarning(postcodeEl) {
    if (!postcodeEl) return null;
    if (postcodeEl._wkjpahConsistencyWarning && document.documentElement.contains(postcodeEl._wkjpahConsistencyWarning)) {
      return postcodeEl._wkjpahConsistencyWarning;
    }
    var notice = document.createElement('div');
    notice.className = 'wkjpah-consistency-warning';
    notice.setAttribute('role', 'status');
    notice.setAttribute('aria-live', 'polite');
    notice.hidden = true;
    var anchor = postcodeEl.parentElement || postcodeEl;
    if (anchor.parentNode) anchor.parentNode.insertBefore(notice, anchor.nextSibling);
    postcodeEl._wkjpahConsistencyWarning = notice;
    return notice;
  }

  function clearWarning(postcodeEl) {
    var notice = postcodeEl && postcodeEl._wkjpahConsistencyWarning;
    if (!notice) return;
    notice.textContent = '';
    notice.hidden = true;
  }

  function checkConsistency(postcodeEl) {
    if (!postcodeEl || cfg.addressCheckMode === 'off') {
      clearWarning(postcodeEl);
      return;
    }

    var zip = normalizeZip(postcodeEl.value);
    var prefix = detectPrefix(postcodeEl);
    if (!targetIncludesPrefix(prefix)) {
      clearWarning(postcodeEl);
      return;
    }
    var scope = stateScope(prefix, postcodeEl);
    var rows = addressRowsByScope[scope] || [];
    if (zip.length !== 7 || addressRowsZipByScope[scope] !== zip || !rows.length) {
      clearWarning(postcodeEl);
      return;
    }

    var fields = fieldsFor(prefix);
    if (fields.country && !countryAllowsJapan(scope, fields.country.value)) {
      clearWarning(postcodeEl);
      return;
    }
    var messages = [];
    var expectedPref = uniqueExpected(rows, 'pref');
    var expectedCity = uniqueExpected(rows, 'city');

    if (cfg.checkPrefectureMatch === 'yes' && fields.state && fields.state.value && !matchesAny(stateDisplayValue(fields.state), expectedPref)) {
      messages.push('郵便番号 ' + zip.slice(0, 3) + '-' + zip.slice(3) + ' の都道府県は「' + expectedPref.join(' / ') + '」です。現在の都道府県を確認してください。');
    }

    if (cfg.checkCityMatch === 'yes' && fields.city && fields.city.value && !matchesAny(fields.city.value, expectedCity)) {
      messages.push('郵便番号 ' + zip.slice(0, 3) + '-' + zip.slice(3) + ' の市区町村は「' + expectedCity.join(' / ') + '」です。現在の市区町村を確認してください。');
    }

    var address1 = fields.address1 ? normalizeText(fields.address1.value || '') : '';
    var minimumLength = parseInt(cfg.addressCheckMinLength, 10) || 0;
    var expectedTown = uniqueExpected(rows, 'town');
    var addressProblem = !address1;
    if (!addressProblem && minimumLength > 0 && Array.from(address1).length < minimumLength) addressProblem = true;
    if (!addressProblem && cfg.checkPostalTownOnly === 'yes' && expectedTown.some(function (town) { return address1 === normalizeText(town); })) addressProblem = true;
    if (!addressProblem && cfg.requireHouseNumber === 'yes' && !addressHasHouseNumberLikeText(address1)) addressProblem = true;
    if (addressProblem) {
      messages.push(cfg.addressCheckWarningMessage || '番地以降が未入力の可能性があります。住所を確認してください。');
    }

    if (!messages.length) {
      clearWarning(postcodeEl);
      return;
    }

    var notice = ensureWarning(postcodeEl);
    if (!notice) return;
    var suffix = cfg.addressCheckMode === 'block' ? ' このままでは注文を確定できません。' : ' 入力内容を確認してください。';
    notice.textContent = messages.join(' ') + suffix;
    notice.hidden = false;
  }

  function checkAllConsistency() {
    Array.prototype.forEach.call(document.querySelectorAll('input, select'), function (el) {
      if (isPostcodeInput(el)) checkConsistency(el);
    });
  }

  function lookup(postcodeEl) {
    var zip = normalizeZip(postcodeEl.value);
    var prefix = detectPrefix(postcodeEl);
    var scope = stateScope(prefix, postcodeEl);
    var fields = fieldsFor(prefix);
    if (fields.country && !countryAllowsJapan(scope, fields.country.value)) {
      addressRowsByScope[scope] = [];
      addressRowsZipByScope[scope] = '';
      clearWarning(postcodeEl);
      return;
    }
    var customerData = getCustomerData() || {};
    var blocksAddress = (prefix.indexOf('shipping') !== -1 || prefix === 'calc_shipping')
      ? customerData.shippingAddress
      : customerData.billingAddress;
    if (blocksAddress && !isJapaneseCountry(blocksAddress.country)) {
      addressRowsByScope[scope] = [];
      addressRowsZipByScope[scope] = '';
      clearWarning(postcodeEl);
      return;
    }
    if (zip.length !== 7) {
      clearWarning(postcodeEl);
      return;
    }

    // Before changing postcode state, recover ownership from the previously resolved
    // postcode when address_1 still consists only of that postcode's exact town.
    if (addressRowsByScope[scope] && addressRowsByScope[scope].length) {
      bootstrapManagedTown(scope, fieldsFor(prefix), lastZipByScope[scope] || '', addressRowsByScope[scope]);
    }

    if (lastZipByScope[scope] === zip && addressRowsZipByScope[scope] === zip && addressRowsByScope[scope] && addressRowsByScope[scope].length) {
      applyAddress(postcodeEl, addressRowsByScope[scope][0]);
      window.setTimeout(function () { checkConsistency(postcodeEl); }, 0);
      return;
    }
    lastZipByScope[scope] = zip;
    addressRowsByScope[scope] = [];
    addressRowsZipByScope[scope] = '';
    lookupSeqByScope[scope] = (lookupSeqByScope[scope] || 0) + 1;
    var requestSeq = lookupSeqByScope[scope];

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
        // Ignore an older response if the shopper has already entered another postcode.
        if (requestSeq !== lookupSeqByScope[scope] || normalizeZip(postcodeEl.value) !== zip) {
          log('stale lookup ignored', zip);
          return;
        }
        if (!json || !json.success || !json.data || !json.data.addresses || !json.data.addresses.length) {
          addressRowsByScope[scope] = [];
          clearWarning(postcodeEl);
          log('not found', zip, json);
          return;
        }
        addressRowsByScope[scope] = json.data.addresses;
        addressRowsZipByScope[scope] = zip;
        applyAddress(postcodeEl, json.data.addresses[0]);
        window.setTimeout(function () { checkConsistency(postcodeEl); }, 0);
      })
      .catch(function (e) {
        if (requestSeq === lookupSeqByScope[scope]) {
          addressRowsByScope[scope] = [];
          addressRowsZipByScope[scope] = '';
          clearWarning(postcodeEl);
        }
        log('lookup error', e);
      });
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
    noteAddressEdit(el);
    var countryPrefix = detectCountryPrefix(el);
    if (countryPrefix) {
      var countryScope = stateScope(countryPrefix, el);
      selectedCountryByScope[countryScope] = (el.value || '').toString().trim().toUpperCase();
      lookupSeqByScope[countryScope] = (lookupSeqByScope[countryScope] || 0) + 1;
      addressRowsByScope[countryScope] = [];
      addressRowsZipByScope[countryScope] = '';
      lastZipByScope[countryScope] = '';
      delete managedTownByScope[countryScope];

      var countryFields = fieldsFor(countryPrefix);
      if (!countryAllowsJapan(countryScope, el.value)) {
        clearWarning(countryFields.postcode);
        return;
      }
      if (countryFields.postcode && normalizeZip(countryFields.postcode.value).length === 7) {
        lookup(countryFields.postcode);
      }
      return;
    }
    if (isPostcodeInput(el)) {
      var zip = normalizeZip(el.value);
      var postcodePrefix = detectPrefix(el);
      var postcodeScope = stateScope(postcodePrefix, el);

      // Invalidate reconciliation for the previous postcode as soon as editing
      // starts, including while the new value is still shorter than seven digits.
      // Without this, a delayed Blocks response can restore the old address while
      // the shopper is entering the replacement postcode.
      if (zip !== normalizeZip(lastZipByScope[postcodeScope] || '')) {
        lookupSeqByScope[postcodeScope] = (lookupSeqByScope[postcodeScope] || 0) + 1;
      }
      if (zip.length === 7) lookup(el);
      else clearWarning(el);
      return;
    }
    // State/city edits may create or resolve a mismatch after postal lookup.
    checkAllConsistency();
  }

  function scanExistingPostcodes() {
    Array.prototype.forEach.call(document.querySelectorAll('input, select'), function (el) {
      if (isPostcodeInput(el) && normalizeZip(el.value).length === 7) lookup(el);
    });
  }

  document.addEventListener('input', onInput, true);
  document.addEventListener('change', onInput, true);
  document.addEventListener('blur', onInput, true);

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', scanExistingPostcodes);
  } else {
    scanExistingPostcodes();
  }
  window.setTimeout(scanExistingPostcodes, 600);
})();
