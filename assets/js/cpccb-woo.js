(function () {
    'use strict';

    /* Cart Conversion Boost: WooCommerce hand-over, Add to cart pop-up and stats.
       Runs after the main script (cpccb-tve-inject.js), which captures the visitor's
       name and email and keeps them in the browser's session storage. */

    var cfg = (typeof cpccb_woo_config !== 'undefined') ? cpccb_woo_config : {};
    var KEY = 'cpccb_tve_params';       // the main script's storage key
    var SYNCED = 'cpccb_woo_synced';    // email already handed to WooCommerce this visit
    var RECOVER = 'cpccb_recover';      // arrived from a cart-abandon email
    var OPTED = 'cpccb_cart_optin';     // already added to a cart-abandon list this visit
    var SRC = 'cpccb_src';              // arrived from another email (newsletter, past customers...)
    var debug = /[?&]ccb_debug=1/.test(window.location.search);

    function log() {
        if (!debug || !window.console) return;
        try { console.log.apply(console, ['[CCB woo]'].concat([].slice.call(arguments))); } catch (e) {}
    }
    function ssGet(k) { try { return sessionStorage.getItem(k); } catch (e) { return null; } }
    function ssSet(k, v) { try { sessionStorage.setItem(k, v); } catch (e) {} }

    function identity() {
        var id = null;
        try { id = JSON.parse(ssGet(KEY) || 'null'); } catch (e) {}
        if (!id || !id.email) return null;
        var first = String(id.first || '').trim(), last = String(id.last || '').trim();
        var full = String(id.full || id.name || '').replace(/\s+/g, ' ').trim();
        if (!first && !last && full) { var p = full.split(' '); first = p.shift(); last = p.join(' '); }
        return { email: String(id.email).trim(), first: first, last: last, full: full || (first + ' ' + last).trim() };
    }

    function params() {
        try { return new URLSearchParams(window.location.search); } catch (e) { return null; }
    }

    function post(url, data, done) {
        try {
            var body = new URLSearchParams();
            Object.keys(data).forEach(function (k) { body.append(k, data[k]); });
            fetch(url, { method: 'POST', credentials: 'same-origin', body: body })
                .then(function (r) { return r.json(); })
                .then(function (j) { if (done) done(j); })
                .catch(function () { if (done) done(null); });
        } catch (e) { if (done) done(null); }
    }

    function stat(k) {
        if (!cfg.stat) return;
        try {
            var body = new URLSearchParams();
            body.append('action', 'cpccb_stat');
            body.append('k', k);
            if (navigator.sendBeacon) navigator.sendBeacon(cfg.stat, body);
            else fetch(cfg.stat, { method: 'POST', credentials: 'same-origin', body: body, keepalive: true });
        } catch (e) {}
    }

    /* ---------------------------------------------------------------
     * The marker on cart-abandon email links: ?ccb_recover=1 (only the exact value 1).
     * Links in other emails carry a name instead: ?ccb_src=newsletter
     * --------------------------------------------------------------- */
    function srcLabel(v) {
        return String(v || '').toLowerCase().trim().replace(/[^a-z0-9-]+/g, '-').replace(/-+/g, '-').replace(/^-|-$/g, '').slice(0, 20);
    }
    var qs = params();
    var cameByMarker = !!(qs && qs.get('ccb_recover') === '1');
    if (cameByMarker) ssSet(RECOVER, '1');
    var recovering = ssGet(RECOVER) === '1';
    var cameSrc = (!cameByMarker && qs) ? srcLabel(qs.get('ccb_src')) : '';
    if (cameSrc) ssSet(SRC, cameSrc); // the last email name seen in the visit gets the sale
    var source = recovering ? '' : srcLabel(ssGet(SRC));

    /* ---------------------------------------------------------------
     * Measure only: nothing is pre-filled and no pop-up opens. A Buy button that
     * opens a pop-up goes straight to the checkout instead, so no sale is lost.
     * --------------------------------------------------------------- */
    if (cfg.measuring) {
        window.addEventListener('click', function (e) {
            var a = e.target && e.target.closest ? e.target.closest('a[href*="#ccb-popup-"]') : null;
            if (!a || !cfg.fallback) return;
            e.preventDefault();
            e.stopPropagation();
            window.location.href = cfg.fallback;
        }, true);
    }

    /* ---------------------------------------------------------------
     * ThriveCart links: count visitors sent to the checkout, and carry the
     * marker through ThriveCart so a recovered sale can be seen afterwards.
     * --------------------------------------------------------------- */
    var tcHosts = (cfg.tc_hosts || []).map(function (h) { return String(h).toLowerCase(); });
    function isThriveCart(href) {
        try {
            var a = document.createElement('a');
            a.href = href;
            var host = a.hostname.toLowerCase();
            return /\.thrivecart\.com$/i.test(host) || tcHosts.indexOf(host) !== -1;
        } catch (e) { return false; }
    }
    function visitRef() {
        var s = '';
        try {
            var b = new Uint8Array(6);
            window.crypto.getRandomValues(b);
            for (var i = 0; i < b.length; i++) s += ('0' + b[i].toString(16)).slice(-2);
        } catch (e) { s = (Date.now().toString(16) + Math.random().toString(16).slice(2)).slice(0, 12); }
        return s;
    }
    /* What ThriveCart hands back in its order notification, so a sale can be matched to this visit. */
    function tcPairs() {
        var pairs = ['passthrough[ccb_id]=' + visitRef()];
        if (cfg.site) pairs.push('passthrough[ccb_site]=' + encodeURIComponent(cfg.site));
        if (recovering) pairs.push('passthrough[ccb_recover]=1');
        else if (source) pairs.push('passthrough[ccb_src]=' + encodeURIComponent(source));
        return pairs;
    }
    function isCpccb(href) {
        try {
            var a = document.createElement('a');
            a.href = href;
            return !!cfg.cpccb_base && a.href.indexOf(cfg.cpccb_base) === 0;
        } catch (e) { return false; }
    }
    function addParam(href, pair) {
        if (href.indexOf(pair.split('=')[0] + '=') !== -1) return href;
        var hash = '', h = href.indexOf('#');
        if (h !== -1) { hash = href.slice(h); href = href.slice(0, h); }
        return href + (href.indexOf('?') === -1 ? '?' : '&') + pair + hash;
    }
    document.addEventListener('click', function (e) {
        var a = e.target && e.target.closest ? e.target.closest('a[href]') : null;
        if (!a) return;
        var href = a.getAttribute('href') || '';
        if (isThriveCart(href)) {
            if (!/passthrough(\[|%5B)ccb_id/i.test(href)) {
                tcPairs().forEach(function (pair) { href = addParam(href, pair); });
                a.setAttribute('href', href);
            }
            stat('tc_sent');
            if (/passthrough(\[|%5B)customer_email/i.test(href)) stat('tc_prefilled');
        } else if (isCpccb(href)) {
            if (recovering) a.setAttribute('href', addParam(href, 'ccb_recover=1'));
            else if (source) a.setAttribute('href', addParam(href, 'ccb_src=' + encodeURIComponent(source)));
        }
    }, true);

    /* ThriveCart checkouts embedded in the page read their extra values from data-thrivecart-querystring. */
    function tagEmbeds() {
        var els = document.querySelectorAll('[data-thrivecart-account], [data-thrivecart-querystring]');
        for (var i = 0; i < els.length; i++) {
            var q = els[i].getAttribute('data-thrivecart-querystring') || '';
            if (/passthrough(\[|%5B)ccb_id/i.test(q)) continue;
            var add = tcPairs().join('&');
            els[i].setAttribute('data-thrivecart-querystring', q ? q + '&' + add : add);
        }
    }
    tagEmbeds();
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', tagEmbeds);

    if (!cfg.woo) return;

    /* ---------------------------------------------------------------
     * Hand the visitor's details to WooCommerce (its own 2-day session), so the
     * checkout opens pre-filled whichever button the buyer used.
     * --------------------------------------------------------------- */
    function setValue(el, value) {
        if (!el || el.value || !value) return false;
        try {
            var proto = Object.getPrototypeOf(el);
            var desc = Object.getOwnPropertyDescriptor(proto, 'value') || Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value');
            if (desc && desc.set) desc.set.call(el, value); else el.value = value;
        } catch (e) { el.value = value; }
        ['input', 'change', 'blur'].forEach(function (t) {
            try { el.dispatchEvent(new Event(t, { bubbles: true })); } catch (e) {}
        });
        return true;
    }

    /* The checkout was drawn before WooCommerce knew the visitor: fill the empty boxes.
       Classic checkout ids, then the block checkout's. Nothing a buyer typed is changed. */
    function fillCheckout(id) {
        if (!cfg.is_checkout || !id) return;
        var map = [
            ['#billing_email, #email', id.email],
            ['#billing_first_name, #billing-first_name', id.first],
            ['#billing_last_name, #billing-last_name', id.last],
            ['#shipping_first_name, #shipping-first_name', id.first],
            ['#shipping_last_name, #shipping-last_name', id.last]
        ];
        var did = false;
        map.forEach(function (m) {
            var els = document.querySelectorAll(m[0]);
            for (var i = 0; i < els.length; i++) if (setValue(els[i], m[1])) did = true;
        });
        if (did) log('filled the checkout in the page');
    }

    var syncing = false;
    /* A visitor who signs up on this page is usually being sent on (pop-up, opt-in
       redirect) to an address that carries their details and makes the next page
       write them itself. Handing them over from here at the same moment can race
       that page: a visitor with no WooCommerce session yet would get two sessions,
       and the basket could land in the one that loses. So a sign-up made on this
       page waits a moment, and nothing is sent while a pop-up is open or the page
       is being left. */
    var leaving = false;
    window.addEventListener('pagehide', function () { leaving = true; });
    window.addEventListener('beforeunload', function () {
        leaving = true;
        setTimeout(function () { leaving = false; }, 5000); // the page stayed (a mailto link, a cancelled leave)
    });
    var loadId = identity();
    var loadEmail = loadId ? loadId.email : '';
    var newSince = 0;
    function sync() {
        if (cfg.measuring || syncing || leaving) return;
        var id = identity();
        if (id && id.email !== loadEmail) {
            if (document.querySelector('.ccb-pop.is-open')) { newSince = 0; return; }
            if (!newSince) { newSince = Date.now(); return; }
            if (Date.now() - newSince < 3000) return;
        }
        var needMarker = recovering && ssGet(RECOVER + '_sent') !== '1';
        var needSrc = !recovering && source && ssGet(SRC + '_sent') !== source;
        if (!id && !needMarker && !needSrc) return;
        if (id && ssGet(SYNCED) === id.email && !needMarker && !needSrc) return;
        syncing = true;
        var data = {};
        if (id) { data.email = id.email; data.first = id.first; data.last = id.last; data.full = id.full; }
        if (needMarker) data.recover = '1';
        else if (needSrc) data.src = source;
        post(cfg.ajax, data, function (j) {
            syncing = false;
            if (!j) return;
            if (needMarker) ssSet(RECOVER + '_sent', '1');
            if (needSrc) ssSet(SRC + '_sent', source);
            if (id && j.ok) {
                ssSet(SYNCED, id.email);
                log('details handed to WooCommerce');
                var f = j.filled || {};
                if (f.email) {
                    var tries = 0;
                    (function again() {
                        fillCheckout({ email: f.email, first: f.first || '', last: f.last || '' });
                        if (++tries < 6) setTimeout(again, 500);
                    })();
                }
            }
        });
    }
    sync();
    setInterval(sync, 1500); // a visitor who signs up on this page becomes known a moment later

    /* ---------------------------------------------------------------
     * Tidy the address bar: once the details have been read, remove them (and the
     * add-to-cart instruction, so a page refresh does not add the product again).
     * --------------------------------------------------------------- */
    function tidy() {
        var p = params();
        if (!p || !window.history || !history.replaceState) return;
        var mine = ['ccb_email', 'ccb_first', 'ccb_last', 'ccb_name', 'ccb_fresh', 'ccb_recover', 'ccb_src', 'ccb_atc'];
        var had = false;
        mine.forEach(function (k) { if (p.has(k)) had = true; });
        var keys = [];
        p.forEach(function (v, k) { keys.push(k); });
        keys.forEach(function (k) { if (/^passthrough\[customer_/i.test(k)) had = true; });
        if (!had) return;
        if (p.has('ccb_email') && p.has('add-to-cart')) ssSet(OPTED, '1'); // came on from the pop-up sign-up
        keys.forEach(function (k) {
            if (mine.indexOf(k) !== -1 || /^passthrough\[customer_/i.test(k) || k === 'add-to-cart' || (k === 'quantity' && p.has('add-to-cart'))) p.delete(k);
        });
        var q = p.toString();
        try { history.replaceState(history.state, '', window.location.pathname + (q ? '?' + q : '') + window.location.hash); } catch (e) {}
    }
    if (document.readyState === 'complete') setTimeout(tidy, 300);
    else window.addEventListener('load', function () { setTimeout(tidy, 300); });

    /* ---------------------------------------------------------------
     * WooCommerce's own Add to cart buttons.
     * New visitor: the chosen "Buy" Button Pop-up opens first; after the sign-up the
     * product is added as WooCommerce intended. A visitor already on a cart-abandon
     * list this visit clicks straight through. A visitor known from another opt-in
     * is added once (Silent opt-in), then never again.
     * --------------------------------------------------------------- */
    var allPop = parseInt(cfg.popup, 10) || 0;    // the pop-up for every Add to cart button
    var byProduct = cfg.popups || {};              // product number -> its own pop-up
    var popId = 0;                                 // the pop-up for the button just clicked
    if ((!allPop && !Object.keys(byProduct).length) || cfg.measuring) return;

    /* The pop-up for a product: its own, else the one for every button. Free: its one product only. */
    function popupFor(pid) {
        var own = parseInt(byProduct[String(pid)], 10) || 0;
        if (own) return own;
        if (!cfg.pro && (!cfg.product || parseInt(cfg.product, 10) !== pid)) return 0;
        return allPop;
    }

    var BUTTONS = 'a.add_to_cart_button, button.single_add_to_cart_button, button[name="add-to-cart"], a[href*="add-to-cart="], .wc-block-components-product-button__button, .wp-block-button__link.add_to_cart_button';
    var pendingUrl = '';
    var trigger = null;

    function productIdOf(btn) {
        var id = btn.getAttribute('data-product_id') || '';
        if (!id && btn.value && /^\d+$/.test(btn.value)) id = btn.value;
        if (!id) {
            var m = (btn.getAttribute('href') || '').match(/[?&]add-to-cart=(\d+)/);
            if (m) id = m[1];
        }
        var form = btn.closest ? btn.closest('form.cart') : null;
        if (!id && form) {
            var f = form.querySelector('[name="add-to-cart"]');
            id = (f && f.value) || form.getAttribute('data-product_id') || '';
        }
        if (!id) {
            var ctx = btn.closest ? btn.closest('[data-wp-context]') : null;
            try { var c = ctx ? JSON.parse(ctx.getAttribute('data-wp-context')) : null; if (c && c.productId) id = String(c.productId); } catch (e) {}
        }
        return parseInt(id, 10) || 0;
    }

    /* The address that does what the button would have done. */
    function continueUrl(btn, pid) {
        var href = btn.getAttribute('href') || '';
        if (/[?&]add-to-cart=\d+/.test(href)) {
            var a = document.createElement('a');
            a.href = href;
            return a.href;
        }
        var form = btn.closest ? btn.closest('form.cart') : null;
        var base = window.location.href.split('#')[0];
        var q;
        if (form) {
            var a2 = document.createElement('a');
            a2.href = form.getAttribute('action') || base;
            base = a2.href.split('#')[0];
            try { q = new URLSearchParams(new FormData(form)); } catch (e) { q = new URLSearchParams(); }
        } else {
            q = new URLSearchParams();
        }
        if (!q.get('add-to-cart')) q.set('add-to-cart', String(pid));
        q.set('ccb_atc', '1'); // lets the next page tidy the address, so a refresh does not add the product again
        var parts = base.split('?');
        var existing = new URLSearchParams(parts[1] || '');
        q.forEach(function (v, k) { existing.set(k, v); });
        return parts[0] + '?' + existing.toString();
    }

    function ensureTrigger() {
        if (!trigger) {
            trigger = document.createElement('a');
            trigger.setAttribute('aria-hidden', 'true');
            trigger.setAttribute('tabindex', '-1');
            trigger.style.display = 'none';
            document.body.appendChild(trigger);
        }
        trigger.setAttribute('href', '#ccb-popup-' + popId);
        return trigger;
    }

    /* The pop-up sends the buyer on to its data-ccb-url after the sign-up: point that at the product. */
    function aimPopup() {
        if (!pendingUrl || !popId) return;
        // Signed up in the pop-up (or sent unseen): on the list for this visit. Noted here,
        // before the page changes, because some add-to-cart plugins redirect without the
        // details in the address, and the next page could not tell.
        if (identity() && ssGet(OPTED) !== '1') ssSet(OPTED, '1');
        var pop = document.getElementById('ccb-popup-' + popId);
        if (pop && pop.getAttribute('data-ccb-url') !== pendingUrl) pop.setAttribute('data-ccb-url', pendingUrl);
        if (pop) pop.setAttribute('data-ccb-going', 'One moment - taking you to your basket...');
        if (pop) relabel(pop);
    }

    /* An email tool's stock button text ("Subscribe", "Sign up") reads like a newsletter
       in an Add to cart pop-up. Swapped for words that say what happens next; a button the
       seller has worded themselves is left alone. */
    var STOCK_BUTTON = /^(subscribe|subscribe now|sign ?up|sign me up|sign up now|submit|send|join|join now|join the list|join our list|get started|ok|go)[.!]?$/i;
    var BASKET_TEXT = 'Continue to my basket';
    function relabel(pop) {
        var els = pop.querySelectorAll('button, input[type="submit"]');
        for (var i = 0; i < els.length; i++) {
            var el = els[i];
            if (el.hasAttribute('data-ccb-close') || el.closest('.ccb-pop__close')) continue;
            if (el.tagName === 'INPUT') {
                if (STOCK_BUTTON.test((el.value || '').trim())) el.value = BASKET_TEXT;
            } else if (el.children.length === 0 && STOCK_BUTTON.test((el.textContent || '').trim())) {
                el.textContent = BASKET_TEXT;
            }
        }
    }
    setInterval(aimPopup, 150);

    window.addEventListener('click', function (e) {
        var btn = e.target && e.target.closest ? e.target.closest(BUTTONS) : null;
        if (!btn || btn === trigger) return;
        if (btn.closest('.ccb-pop')) return;
        if (ssGet(OPTED) === '1') return;                         // already on the list this visit
        if (btn.classList.contains('disabled') || btn.disabled) return; // e.g. no variation chosen yet
        var pid = productIdOf(btn);
        if (!pid) return;
        var forThis = popupFor(pid);
        if (!forThis) return; // no pop-up for this product (free: not its one product)
        popId = forThis;
        e.preventDefault();
        e.stopPropagation();
        if (e.stopImmediatePropagation) e.stopImmediatePropagation();
        pendingUrl = continueUrl(btn, pid);
        aimPopup();
        log('Add to cart held for the pop-up; then on to', pendingUrl);
        ensureTrigger().click();
        // Never strand a buyer: if no pop-up opens (wrong number, pop-up switched off), carry on.
        var target = pendingUrl;
        setTimeout(function () {
            if (!document.querySelector('.ccb-pop.is-open') && pendingUrl === target) {
                log('no pop-up opened; carrying on to', target);
                window.location.href = target;
            }
        }, 4000);
    }, true);
})();
