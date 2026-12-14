/* Cart Conversion Boost admin screens: copy buttons, switches, product rows and the email link builder. */
(function () {
    'use strict';

    /* ---------------------------------------------------------------- copy */
    function copyText(text, btn) {
        var done = function () {
            if (!btn) return;
            var original = btn.getAttribute('data-label') || btn.textContent;
            btn.setAttribute('data-label', original);
            btn.textContent = 'Copied';
            btn.disabled = true;
            setTimeout(function () { btn.textContent = original; btn.disabled = false; }, 1500);
        };
        var fallback = function () {
            var t = document.createElement('textarea');
            t.value = text;
            t.setAttribute('readonly', '');
            t.style.position = 'absolute';
            t.style.left = '-9999px';
            document.body.appendChild(t);
            t.select();
            try { document.execCommand('copy'); done(); } catch (e) {}
            document.body.removeChild(t);
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(done, fallback);
        } else {
            fallback();
        }
    }

    document.addEventListener('click', function (e) {
        var btn = e.target && e.target.closest ? e.target.closest('[data-ccb-copy], [data-ccb-copy-from], .cpccb-copy-btn, .cpccb-greet-copy, .cpccb-copy') : null;
        if (!btn) return;
        var text = '';
        if (btn.hasAttribute('data-ccb-copy-from')) {
            var src = document.querySelector(btn.getAttribute('data-ccb-copy-from'));
            text = src ? (src.value !== undefined ? src.value : src.textContent) : '';
        } else {
            text = btn.getAttribute('data-ccb-copy') || btn.getAttribute('data-url') || btn.getAttribute('data-copy') || '';
        }
        if (text) {
            e.preventDefault();
            copyText(text, btn);
        }
    });

    /* ------------------------------------------------- radio cards and switches */
    function syncCards() {
        document.querySelectorAll('.ccb-card').forEach(function (card) {
            var input = card.querySelector('input');
            card.classList.toggle('is-on', !!(input && input.checked));
        });
        document.querySelectorAll('[data-ccb-switch]').forEach(function (box) {
            var label = box.closest('.ccb-switch');
            var text = label ? label.querySelector('.ccb-switch-text') : null;
            if (text) text.textContent = box.checked ? 'On' : 'Off';
            var key = box.getAttribute('data-ccb-switch');
            var state = key ? document.querySelector('[data-ccb-state="' + key + '"]') : null;
            if (state) {
                state.textContent = box.checked ? 'On' : 'Off';
                state.className = box.checked ? 'ccb-on' : 'ccb-off';
            }
        });
    }
    document.addEventListener('change', function (e) {
        if (e.target && e.target.closest && (e.target.closest('.ccb-card') || e.target.hasAttribute('data-ccb-switch'))) syncCards();
    });

    /* --------------------------------------------------- products table rows */
    function setupProducts() {
        var wrapper = document.getElementById('cpccb-products-wrapper');
        var addBtn = document.getElementById('cpccb-add-row');
        if (!wrapper) return;
        // Each new row gets a form index not used on this page, so it can never overwrite another row.
        var nextIndex = wrapper.querySelectorAll('.cpccb-product-row').length + 100;
        if (addBtn && addBtn.tagName === 'BUTTON') {
            addBtn.addEventListener('click', function () {
                var i = nextIndex++;
                var tr = document.createElement('tr');
                tr.className = 'cpccb-product-row';
                tr.innerHTML =
                    '<td><input type="text" name="cpccb_redirector_settings[products][' + i + '][name]" aria-label="Product name" placeholder="Product name"></td>' +
                    '<td><input type="url" name="cpccb_redirector_settings[products][' + i + '][url]" aria-label="Checkout address" placeholder="https://"></td>' +
                    '<td><span class="ccb-off">Made when you save</span></td>' +
                    '<td><button type="button" class="ccb-link-del cpccb-remove-row">Remove</button></td>';
                wrapper.appendChild(tr);
                var first = tr.querySelector('input');
                if (first) first.focus();
            });
        }
        // Free version: "Use this" on a ThriveCart page found on the site fills the product and saves.
        document.addEventListener('click', function (e) {
            var use = e.target && e.target.closest ? e.target.closest('.cpccb-use-found') : null;
            if (!use) return;
            var row = wrapper.querySelector('.cpccb-product-row');
            if (!row) return;
            var url = row.querySelector('input[type="url"]');
            var name = row.querySelector('input[type="text"]');
            if (url) url.value = use.getAttribute('data-url') || '';
            if (name && !name.value) name.value = use.getAttribute('data-name') || '';
            use.disabled = true;
            use.textContent = 'Saving...';
            var form = wrapper.closest('form');
            if (form) { if (form.requestSubmit) form.requestSubmit(); else form.submit(); }
        });
        wrapper.addEventListener('click', function (e) {
            var rm = e.target && e.target.closest ? e.target.closest('.cpccb-remove-row') : null;
            if (!rm) return;
            var row = rm.closest('.cpccb-product-row');
            if (row) row.parentNode.removeChild(row);
            var note = document.getElementById('cpccb-remove-note');
            if (note) note.hidden = false;
        });
    }

    /* ------------------------------------------------------ email link builder */
    function setupLinks() {
        var box = document.getElementById('cpccb-email-link');
        if (!box) return;
        var product = document.getElementById('cpccb-link-product');
        var tool = document.getElementById('cpccb-email-tool');
        var custom = document.getElementById('cpccb-link-custom');
        var note = document.getElementById('cpccb-tool-note');
        var how = document.getElementById('cpccb-link-how');
        var customWrap = document.getElementById('cpccb-link-custom-wrap');
        function label(v) {
            return String(v || '').toLowerCase().trim().replace(/[^a-z0-9-]+/g, '-').replace(/-+/g, '-').replace(/^-|-$/g, '').slice(0, 20);
        }
        function fill() {
            var kindEl = document.querySelector('input[name="cpccb_link_kind"]:checked');
            var kind = kindEl ? kindEl.value : 'recover';
            var base = product && product.value ? product.value : box.getAttribute('data-base');
            var pageWrap = document.getElementById('cpccb-link-page-wrap');
            var pageEl = document.getElementById('cpccb-link-page');
            if (pageWrap) pageWrap.hidden = base !== 'page';
            if (base === 'page') base = (pageEl && pageEl.value.trim()) || box.getAttribute('data-base');
            var o = tool ? tool.options[tool.selectedIndex] : null;
            var first = (o && o.getAttribute('data-first')) || '[first name]';
            var mail = (o && o.getAttribute('data-email')) || '[email]';
            var marker = 'ccb_recover=1', name = '';
            if (kind !== 'recover') {
                name = kind === 'other' ? label(custom ? custom.value : '') : kind;
                marker = 'ccb_src=' + (name || 'other');
            }
            box.value = base + (base.indexOf('?') === -1 ? '?' : '&') + marker + '&tve_name=' + first + '&email=' + mail;
            if (note) note.hidden = !!(tool && tool.value && tool.value !== 'other');
            if (customWrap) customWrap.hidden = kind !== 'other';
            if (how) {
                var words = {newsletter: 'newsletter', customers: 'past-customer'};
                how.textContent = kind === 'recover'
                    ? 'Put this link on every button and link in your cart-abandon emails, and nowhere else. Sales from it count as recovered sales.'
                    : 'Put this link on every button and link in your ' + (words[kind] || ('"' + (name || 'other') + '"')) + ' emails. Sales from it show under Sales from your other emails, not as recovered sales.';
            }
        }
        [product, tool, custom, document.getElementById('cpccb-link-page')].forEach(function (el) { if (el) { el.addEventListener('change', fill); el.addEventListener('input', fill); } });
        document.querySelectorAll('input[name="cpccb_link_kind"]').forEach(function (r) { r.addEventListener('change', fill); });
        fill();
    }

    /* ------------------------------------------------------------- baseline */
    function setupBaseline() {
        var radios = document.querySelectorAll('input[name="baseline"]');
        var supplied = document.getElementById('cpccb-supplied');
        if (!radios.length || !supplied) return;
        function show() {
            var on = document.querySelector('input[name="baseline"]:checked');
            supplied.hidden = !(on && on.value === 'supplied');
        }
        radios.forEach(function (r) { r.addEventListener('change', show); });
        show();
    }

    function init() {
        syncCards();
        setupProducts();
        setupLinks();
        setupBaseline();
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();
