(function () {
    'use strict';

    var SESSION_KEY = 'cpccb_tve_params';
    var cfg = (typeof cpccb_inject_config !== 'undefined') ? cpccb_inject_config : {};
    var linksOn = cfg.links !== false && cfg.links !== '' && cfg.links !== '0';
    var sessionMode = cfg.mode === 'session';

    /* ------------------------------------------------------------------
     * Identity: first name, last name, full name, email.
     * Opt-ins may ask for a full name (Thrive), first name only (Kit),
     * first + last name, or email only. Keep the parts we have, never
     * invent a part, and only split a full name when that's all we have.
     * ------------------------------------------------------------------ */
    // The customer_* keys are ThriveCart's own (passthrough[customer_email] and so on). They are on the
    // page address when a Cart Conversion Boost URL sends the buyer to a page with an embedded checkout.
    var EMAIL_KEYS = ['ccb_email', 'email', 'tve_email', 'email_address', 'customer_email'];
    var FULL_KEYS  = ['ccb_name', 'tve_name', 'name', 'full_name', 'fullname', 'customer_name'];
    var FIRST_KEYS = ['ccb_first', 'first_name', 'firstname', 'fname', 'customer_firstname'];
    var LAST_KEYS  = ['ccb_last', 'last_name', 'lastname', 'lname', 'surname', 'customer_lastname'];

    function normalise(id) {
        id = id || {};
        var first = String(id.first || '').trim();
        var last  = String(id.last || '').trim();
        // "name" is the key used by older versions for the full name.
        var full  = String(id.full || id.name || '').replace(/\s+/g, ' ').trim();
        // A raw "+" in an email arrives as a space, so put it back (emails never contain spaces)
        var email = String(id.email || '').trim().replace(/ /g, '+');
        if (!first && !last && full) {
            var p = full.split(' ');
            first = p.shift();
            last = p.join(' ');
        } else if (first && !last && full && full.toLowerCase().indexOf(first.toLowerCase() + ' ') === 0) {
            last = full.slice(first.length).trim();
        }
        if (!full) full = (first + ' ' + last).trim();
        return { first: first, last: last, full: full, email: email };
    }

    function isEmpty(id) {
        return !id || (!id.email && !id.full && !id.first);
    }

    function getParams(search) {
        var params = {};
        var str = search.charAt(0) === '?' ? search.slice(1) : search;
        if (!str) return params;
        var pairs = str.split('&');
        for (var i = 0; i < pairs.length; i++) {
            var eq = pairs[i].indexOf('=');
            var k = eq === -1 ? pairs[i] : pairs[i].slice(0, eq);
            var v = eq === -1 ? '' : pairs[i].slice(eq + 1);
            if (!k) continue;
            try {
                k = decodeURIComponent(k.replace(/\+/g, ' ')).toLowerCase();
                // fields[first_name] -> first_name
                var b = k.match(/\[([^\[\]]+)\]$/);
                if (b) k = b[1];
                if (!params[k]) params[k] = decodeURIComponent(v.replace(/\+/g, ' '));
            } catch (e) {}
        }
        return params;
    }

    function pick(params, keys) {
        for (var i = 0; i < keys.length; i++) {
            if (params[keys[i]]) return String(params[keys[i]]).trim();
        }
        return '';
    }

    function fromParams(params) {
        return normalise({
            first: pick(params, FIRST_KEYS),
            last:  pick(params, LAST_KEYS),
            full:  pick(params, FULL_KEYS),
            email: pick(params, EMAIL_KEYS)
        });
    }

    /* ThriveCart passthrough params: full name AND first / last name (when known). */
    function toThriveCartParams(id) {
        var p = {};
        if (id.email) p['passthrough[customer_email]'] = id.email;
        if (id.full)  p['passthrough[customer_name]'] = id.full;
        if (id.first) p['passthrough[customer_firstname]'] = id.first;
        if (id.last)  p['passthrough[customer_lastname]'] = id.last;
        return p;
    }

    /* Our neutral params for /cpccb/ links. */
    function toCpccbParams(id) {
        var p = {};
        if (id.email) p['ccb_email'] = id.email;
        if (id.first) p['ccb_first'] = id.first;
        if (id.last)  p['ccb_last'] = id.last;
        if (id.full)  p['ccb_name'] = id.full;
        return p;
    }

    /* Build "a=1&b=2" with values URL-encoded (so "+" in emails and "&" in names survive). */
    function toQuery(params) {
        var parts = [];
        for (var key in params) {
            if (params.hasOwnProperty(key) && params[key] !== '') {
                parts.push(key + '=' + encodeURIComponent(params[key]));
            }
        }
        return parts.join('&');
    }

    /* Append params to a URL (preserves existing params and #hash, never duplicates). */
    function appendParams(url, params) {
        var q = toQuery(params);
        if (!q) return url;
        if (/(passthrough(\[|%5B)customer_email(\]|%5D)|ccb_email)=/i.test(url)) return url;
        var hash = '';
        var h = url.indexOf('#');
        if (h !== -1) { hash = url.slice(h); url = url.slice(0, h); }
        return url + (url.indexOf('?') !== -1 ? '&' : '?') + q + hash;
    }

    /* Checkout addresses saved in the Products list: a ThriveCart checkout (on thrivecart.com
       or the seller's own checkout domain), or a page of the seller's with an embedded checkout. */
    var productPages = {};   // host + path
    (cfg.product_urls || []).forEach(function (u) {
        var hp = hostPath(u);
        if (!hp) return;
        productPages[hp] = true;
    });

    /* PRODUCT SCOPE START - the only part that differs between the free and Pro versions.
       Free: works with the one product saved in the settings. */

    /* Is this the address of the checkout we pre-fill? The saved product's own address: its
       ThriveCart checkout (on thrivecart.com or your own checkout domain), or the page of
       yours that holds its embedded checkout. */
    function isCheckoutUrl(url) {
        var hp = hostPath(url);
        return !!hp && !!productPages[hp];
    }

    /* Is this embedded / popup checkout the saved product's? Yes when the page it is on is the
       saved checkout page, or when the embed names the saved product. (pageUrl is only passed
       when checking another page; it is null there, so that page must be matched by the embed.) */
    function isOurEmbed(el, pageUrl) {
        var page = pageUrl === undefined ? window.location.href : pageUrl;
        if (page && productPages[hostPath(page)]) return true;
        var acc = (el.getAttribute('data-thrivecart-account') || el.getAttribute('data-thrivecart-account_ref') || '').toLowerCase();
        var prod = (el.getAttribute('data-thrivecart-product') || el.getAttribute('data-thrivecart-product_ref') || '').toLowerCase();
        return !!(acc && prod && productPages[acc + '.thrivecart.com/' + prod]);
    }

    /* PRODUCT SCOPE END */

    function hostPath(url) {
        try {
            var a = document.createElement('a');
            a.href = url;
            return a.hostname.toLowerCase() + a.pathname.replace(/\/$/, '');
        } catch (e) {
            return '';
        }
    }

    var cpccbSet = {};
    (cfg.cpccb_urls || []).forEach(function (u) {
        var hp = hostPath(u);
        if (hp) cpccbSet[hp] = true;
    });

    /* ------------------------------------------------------------------
     * Links and ThriveCart embeds / popups.
     * ------------------------------------------------------------------ */
    function processLink(el, id) {
        var href = el.getAttribute('href');
        if (!href || /^(javascript:|#|mailto:|tel:)/i.test(href)) return;
        if (isCheckoutUrl(href)) {
            el.setAttribute('href', appendParams(href, toThriveCartParams(id)));
        } else if (cpccbSet[hostPath(href)]) {
            el.setAttribute('href', appendParams(href, toCpccbParams(id)));
        }
    }

    /**
     * ThriveCart EMBEDDED and POPUP checkouts: ThriveCart's embed script builds the
     * checkout from the element's data-thrivecart-querystring (plus the page URL),
     * so we hand the passthrough values over there.
     */
    function processEmbed(el, id) {
        if (!isOurEmbed(el)) return;
        var cur = (el.getAttribute('data-thrivecart-querystring') || '').replace(/^\?/, '');
        if (cur.indexOf('passthrough[customer_email]') !== -1) return;
        var q = toQuery(toThriveCartParams(id));
        if (q) el.setAttribute('data-thrivecart-querystring', (cur ? cur + '&' : '') + q);
    }

    var EMBED_SELECTOR = '.tc-v2-embeddable-target, .tc-v2-embeddable-trigger';

    function injectAll(root, id) {
        if (!root.querySelectorAll) return;
        var links = root.querySelectorAll('a[href]');
        for (var i = 0; i < links.length; i++) processLink(links[i], id);
        var embeds = root.querySelectorAll(EMBED_SELECTOR);
        for (var e = 0; e < embeds.length; e++) processEmbed(embeds[e], id);
    }

    /* ------------------------------------------------------------------
     * Opt-in pre-fill (Thrive Themes and Kit forms) for a known visitor.
     * Each box gets the right part: first-name boxes the first name,
     * last-name boxes the last name, full-name boxes the full name.
     * Never overwrites anything the visitor has typed.
     * ------------------------------------------------------------------ */
    function setVal(input, val) {
        if (!input || !val || input.value) return;
        input.value = val;
        try {
            input.dispatchEvent(new Event('input',  { bubbles: true }));
            input.dispatchEvent(new Event('change', { bubbles: true }));
        } catch (e) {}
    }

    var LAST_FIELD = 'input[name="last_name"], input[data-field="last_name"], input[name="fields[last_name]"], input[name="convertkit[custom_fields][last_name]"], input[name="form_fields[last_name]"], input[name="form_fields[lastname]"], input[name="form_fields[lname]"], input[name="LNAME"], input[name="lastName"], input[name$="[last]"], input[name*="surname" i], input[data-field*="surname" i]';
    var FIRST_FIELD = 'input[name="first_name"], input[data-field="first_name"], input[name="fields[first_name]"], input[name="convertkit[first_name]"], input[name="form_fields[first_name]"], input[name="form_fields[firstname]"], input[name="form_fields[fname]"], input[name="FNAME"], input[name="firstName"], input[name$="[first]"]';
    var THRIVE_NAME_FIELD = 'input[data-field="name"], input[name="name"], input[name="form_fields[name]"], input[name="form_fields[full_name]"], input[name="form_fields[fullname]"], input[name="fields[name]"]';
    var EMAIL_FIELD = 'input[data-field="email"], input[name="email"], input[name="email_address"], input[name="convertkit[email]"], input[name="form_fields[email]"], input[type="email"]';

    /* Name boxes found by their label or placeholder, for forms whose boxes have no telling name
       (Elementor, for example, gives a new box an id such as field_a1b2c3d). */
    var LABEL_FIRST = /^\s*(your\s+)?(first|given)(\s*name\b|\s*\*?\s*:?\s*$)/i;
    var LABEL_LAST  = /^\s*(your\s+)?(last|family|sur)(\s*name\b|\s*\*?\s*:?\s*$)/i;
    var LABEL_FULL  = /^\s*(your\s+)?(full\s+)?name\s*\*?\s*:?\s*$/i;

    function fieldLabel(input) {
        var text = input.getAttribute('placeholder') || input.getAttribute('aria-label') || '';
        if (!text && input.id) {
            try {
                var lab = document.querySelector('label[for="' + input.id.replace(/["\\]/g, '') + '"]');
                if (lab) text = lab.textContent || '';
            } catch (e) {}
        }
        return String(text).trim();
    }

    function labelledField(form, re) {
        var inputs = form.querySelectorAll('input[type="text"], input:not([type])');
        for (var i = 0; i < inputs.length; i++) {
            if (re.test(fieldLabel(inputs[i]))) return inputs[i];
        }
        return null;
    }

    function nameFields(form) {
        return {
            last: safeQuery(form, LAST_FIELD) || labelledField(form, LABEL_LAST),
            first: safeQuery(form, FIRST_FIELD) || labelledField(form, LABEL_FIRST),
            full: safeQuery(form, THRIVE_NAME_FIELD) || labelledField(form, LABEL_FULL)
        };
    }

    function safeQuery(form, selector) {
        try { return form.querySelector(selector); } catch (e) {
            // Older browsers without the " i" attribute flag: retry without it.
            try { return form.querySelector(selector.replace(/ i\]/g, ']')); } catch (e2) { return null; }
        }
    }

    function fillForm(form, id) {
        var f = nameFields(form);
        setVal(safeQuery(form, EMAIL_FIELD), id.email);
        if (f.last) setVal(f.last, id.last);
        if (f.first) setVal(f.first, id.first);
        if (f.full && f.full !== f.first) {
            // A single "name" box is a full-name box, unless the form also has a last-name box.
            setVal(f.full, f.last && !f.first ? id.first : id.full);
        }
    }

    var OPTIN_FORMS = '.thrv_lead_generation form, .tve_p_lb_content form, form.formkit-form, form[data-sv-form], form[action*="kit.com/forms"], form[action*="convertkit.com/forms"], form.elementor-form';

    function fillOptins(id) {
        if (isEmpty(id)) return;
        var forms = document.querySelectorAll(OPTIN_FORMS);
        for (var i = 0; i < forms.length; i++) fillForm(forms[i], id);
        // Kit plugin Form Builder blocks
        var kitBuilder = document.querySelectorAll('input[name="convertkit[email]"]');
        for (var k = 0; k < kitBuilder.length; k++) {
            if (kitBuilder[k].form) fillForm(kitBuilder[k].form, id);
        }
    }

    /* ------------------------------------------------------------------
     * Session storage. Stays in this browser, is never sent to us, and is
     * cleared when the visitor closes the browser tab or window.
     * ------------------------------------------------------------------ */
    function saveToSession(id) {
        try { sessionStorage.setItem(SESSION_KEY, JSON.stringify(id)); } catch (e) {}
    }

    /* A sign-up form that opens a new browser tab (Mailchimp's standard embed does this).
       Session storage belongs to one tab, so the new tab cannot see it. For that one case the
       details are also left in local storage for up to two minutes, and deleted as soon as
       the new tab (or the Cart Conversion Boost URL) has picked them up. */
    var HANDOFF_KEY = 'cpccb_handoff';
    var HANDOFF_MS = 120000;

    function opensNewTab(form) {
        var t = String((form && form.getAttribute && form.getAttribute('target')) || '').toLowerCase();
        return t !== '' && t !== '_self' && t !== '_parent' && t !== '_top';
    }

    function saveHandoff(id) {
        try { localStorage.setItem(HANDOFF_KEY, JSON.stringify({ id: id, exp: Date.now() + HANDOFF_MS })); } catch (e) {}
    }

    /* Take (and always delete) a hand-off left by a form in another tab. Expired ones are ignored. */
    function takeHandoff() {
        try {
            var raw = localStorage.getItem(HANDOFF_KEY);
            if (!raw) return null;
            localStorage.removeItem(HANDOFF_KEY);
            var h = JSON.parse(raw);
            return (h && h.id && h.exp > Date.now()) ? normalise(h.id) : null;
        } catch (e) {
            return null;
        }
    }

    function loadFromSession() {
        try {
            var raw = sessionStorage.getItem(SESSION_KEY);
            return raw ? normalise(JSON.parse(raw)) : null;
        } catch (e) {
            return null;
        }
    }

    /* ------------------------------------------------------------------
     * Apply an identity to the page (links, embeds, opt-ins).
     * ------------------------------------------------------------------ */
    var current = null;
    var observing = false;

    function observe() {
        if (observing || !window.MutationObserver || !document.body) return;
        observing = true;
        new MutationObserver(function (mutations) {
            if (isEmpty(current) || !linksOn) return;
            for (var m = 0; m < mutations.length; m++) {
                var nodes = mutations[m].addedNodes;
                for (var n = 0; n < nodes.length; n++) {
                    var node = nodes[n];
                    if (node.nodeType !== 1) continue;
                    if (node.tagName === 'A') processLink(node, current);
                    if (node.matches && node.matches(EMBED_SELECTOR)) processEmbed(node, current);
                    injectAll(node, current);
                }
            }
        }).observe(document.body, { childList: true, subtree: true });
    }

    function apply(id) {
        current = id;
        if (isEmpty(id)) return;
        if (cfg.optin_prefill) fillOptins(id);
        if (!linksOn) return;
        injectAll(document, id);
        observe();
    }

    /* ------------------------------------------------------------------
     * Kit form capture.
     * Kit's own forms redirect without passing the form values, so we read
     * the name and email as the form is submitted and keep them in session
     * storage for the /cpccb/ link that follows. If Kit is set to "show a
     * message" instead, the Buy links on the same page are pre-filled straight away.
     * ------------------------------------------------------------------ */
    var KIT_FORM_SELECTOR = 'form.formkit-form, form[data-sv-form], form[action*="kit.com/forms"], form[action*="convertkit.com/forms"]';

    function isKitForm(form) {
        if (!form || !form.matches) return false;
        return form.matches(KIT_FORM_SELECTOR) || !!form.querySelector('input[name="convertkit[email]"]');
    }

    function fieldValue(form, selectors) {
        for (var i = 0; i < selectors.length; i++) {
            var el = safeQuery(form, selectors[i]);
            if (el && el.value && String(el.value).trim()) return String(el.value).trim();
        }
        return '';
    }

    function readKitForm(form) {
        return normalise({
            email: fieldValue(form, ['input[name="email_address"]', 'input[name="convertkit[email]"]', 'input[type="email"]']),
            first: fieldValue(form, ['input[name="fields[first_name]"]', 'input[name="convertkit[first_name]"]', 'input[name="first_name"]']),
            last:  fieldValue(form, ['input[name="fields[last_name]"]', 'input[name="convertkit[custom_fields][last_name]"]', 'input[name*="last_name"]', 'input[name*="surname"]']),
            full:  fieldValue(form, ['input[name="fields[name]"]', 'input[name="fields[full_name]"]', 'input[name="convertkit[custom_fields][full_name]"]'])
        });
    }

    /* Any other opt-in form on the page (Elementor, WPForms, Fluent Forms, Gravity Forms, MailerLite,
       Mailchimp and so on): read its email and name boxes. Never a login, sign-up, search, comment
       or shop checkout form. */
    var NOT_OPTIN = 'form#commentform, form.comment-form, form[role="search"], form.search-form, form.woocommerce-checkout, form.checkout, form.cart, form[action*="wp-login"]';

    function readAnyForm(form) {
        if (!form || !form.querySelector || !form.matches) return null;
        try { if (form.matches(NOT_OPTIN)) return null; } catch (e) {}
        if (form.querySelector('input[type="password"]')) return null;
        var emailEl = safeQuery(form, EMAIL_FIELD) || safeQuery(form, 'input[name*="email" i]');
        var email = emailEl ? String(emailEl.value || '').trim() : '';
        if (!email) return null;
        var f = nameFields(form);
        var v = function (el) { return el && el.value ? String(el.value).trim() : ''; };
        var first = v(f.first), last = v(f.last), full = '';
        if (f.full && f.full !== f.first) {
            // A "name" box next to a last-name box holds the first name.
            if (f.last && !f.first) first = v(f.full); else full = v(f.full);
        }
        return normalise({ email: email, first: first, last: last, full: full });
    }

    function capture(form) {
        var id = isKitForm(form) ? readKitForm(form) : readAnyForm(form);
        if (!id || !id.email || id.email.indexOf('@') === -1) return;
        // Same person as we already know (same email): keep the parts of their name
        // this form does not ask for (Kit forms usually ask for a first name only).
        if (!isEmpty(current) && current.email && current.email.toLowerCase() === id.email.toLowerCase()) {
            id = normalise({ email: id.email, first: id.first || current.first, last: id.last || current.last });
        }
        saveToSession(id);
        if (opensNewTab(form)) saveHandoff(id);
        current = id;
        if (linksOn) {
            injectAll(document, id);
            observe();
        }
    }

    document.addEventListener('submit', function (e) { capture(e.target); }, true);
    // Backup: some form scripts handle the button click without a submit event.
    document.addEventListener('click', function (e) {
        var btn = e.target && e.target.closest ? e.target.closest('button, input[type="submit"]') : null;
        if (btn && btn.form) capture(btn.form);
    }, true);

    /* ------------------------------------------------------------------
     * Silent opt-in (a pop-up opt-in on a Buy button).
     *
     * 3-step funnel: squeeze opt-in -> sales page -> checkout. The sales page
     * Buy button opens a pop-up opt-in, so that only people who click Buy
     * join the seller's cart-abandonment list. When we already know the
     * visitor, that pop-up is a second form asking for details they have
     * just given. So for a known visitor the pop-up is never shown: its
     * form is filled in and submitted unseen. The form's own software adds
     * them to the list and redirects exactly as if they had pressed its
     * button, and the next thing they see is the pre-filled checkout.
     *
     * Works with three kinds of pop-up, each opened in its own way:
     * - Thrive Architect lightbox  (Thrive's "thrive_lightbox" action)
     * - Thrive Leads 2-step lightbox / ThriveBox  (TL_Front.open_two_step_lightbox)
     * - Kit (ConvertKit) modal form opened by a link or button  (data-formkit-toggle)
     *
     * "A checkout" means: a Cart Conversion Boost URL, a ThriveCart checkout on
     * thrivecart.com or on the seller's own checkout domain, or a page on this
     * site with an embedded ThriveCart checkout (see silentIsCheckout).
     *
     * The pop-up is shown as normal instead when: the visitor is not known,
     * the form does not redirect to a checkout (for Thrive: with its values),
     * it has a captcha to answer, a tick box or any other choice to make, a
     * required field we cannot fill, the form rejects a value, or nothing has
     * happened after cfg.silent_timeout milliseconds.
     * ------------------------------------------------------------------ */
    var silentOn = !!cfg.silent_optin && cfg.silent_optin !== '0';
    var silentTimeout = parseInt(cfg.silent_timeout, 10) || 12000;
    var silentMessage = cfg.silent_message || 'One moment - taking you to your order...';
    var silentBusy = false;     // a hidden submit is in progress
    var silentGaveUp = false;   // it did not go through on this page: use the pop-up from now on
    var silentTrigger = null;   // the Buy button that was clicked
    var silentClickAt = 0;      // when the visitor last clicked anything
    var silentRestore = null;   // puts the Buy button back as it was

    var SILENT_CHOICES = 'input[type="checkbox"], input[type="radio"], input[type="file"], input[type="password"], select, textarea';
    var SILENT_CAPTCHA = '.tve-captcha-container, .g-recaptcha, .cf-turnstile, .h-captcha, iframe[src*="recaptcha"], iframe[src*="turnstile"], iframe[src*="hcaptcha"], .elementor-g-recaptcha, .elementor-field-type-recaptcha, .elementor-field-type-recaptcha_v3';

    function silentHidden(form, name) {
        var el = form.querySelector('input[name="' + name + '"]');
        return el ? String(el.value || '') : '';
    }

    function silentReady() {
        return silentOn && !silentGaveUp && !isEmpty(current) && !!current.email;
    }

    /* A Thrive opt-in form (Architect lightbox or Thrive Leads 2-step), if it is one we may submit for the visitor. */
    function silentThriveForm(box) {
        if (!box || !box.querySelectorAll) return null;
        var forms = box.querySelectorAll('.thrv_lead_generation form');
        if (forms.length !== 1) return null;
        var form = forms[0];
        // Must redirect, with the form values, to a checkout we pre-fill.
        if (silentHidden(form, '_submit_option') !== 'redirect') return null;
        if (silentHidden(form, '_sendParams') !== '1') return null;
        if (!silentIsCheckout(silentHidden(form, '_back_url'))) return null;
        // Never answer a captcha, a consent tick box or any other choice for the visitor.
        if (silentHidden(form, '_use_captcha') === '1') return null;
        if (box.querySelector(SILENT_CAPTCHA)) return null;
        if (form.querySelector(SILENT_CHOICES)) return null;
        return form;
    }

    /* A Kit modal form, if it is one we may submit for the visitor. Kit keeps the form's
       settings (what happens after subscribing) in its data-options attribute. */
    function silentKitForm(form) {
        if (!form || !isKitForm(form)) return null;
        var options = null;
        try { options = JSON.parse(form.getAttribute('data-options') || 'null'); } catch (e) { return null; }
        var after = options && options.settings && options.settings.after_subscribe;
        if (!after || after.action !== 'redirect' || !silentIsCheckout(after.redirect_url)) return null;
        if (form.querySelector(SILENT_CAPTCHA)) return null;
        if (form.querySelector(SILENT_CHOICES)) return null;
        return form;
    }

    /* An Elementor form, if it is one we may submit for the visitor. Cart Conversion Boost marks
       each Elementor form with the address it redirects to (data-cpccb-redirect). */
    function silentElementorForm(form) {
        if (!form || !form.matches || !form.matches('form.elementor-form')) return null;
        if (!silentIsCheckout(form.getAttribute('data-cpccb-redirect') || '')) return null;
        if (form.querySelector(SILENT_CAPTCHA + ', .e-form__step, .elementor-field-type-step')) return null;
        if (form.querySelector(SILENT_CHOICES)) return null;
        return form;
    }

    /* The forms inside an Elementor popup. Elementor keeps a popup's content as HTML until it opens. */
    function elementorPopupForms(id) {
        try {
            var docs = window.elementorFrontend && window.elementorFrontend.documentsManager && window.elementorFrontend.documentsManager.documents;
            var html = docs && docs[id] && docs[id].elementHTML;
            if (!html) return [];
            var tpl = document.createElement('template');
            tpl.innerHTML = String(html);
            return tpl.content.querySelectorAll('form');
        } catch (e) {
            return [];
        }
    }

    function silentPathKey(url) { return hostPath(url); }

    /* A checkout we can recognise from the address alone: a Cart Conversion Boost URL, or a
       checkout address this version pre-fills (see isCheckoutUrl). */
    function silentKnownCheckout(url) {
        var hp = hostPath(url);
        if (!hp) return false;
        return !!cpccbSet[hp] || isCheckoutUrl(url);
    }

    /* An embedded (or popup) ThriveCart checkout that we pre-fill, in this document? */
    function silentHasEmbed(doc) {
        try {
            var els = doc.querySelectorAll(EMBED_SELECTOR + ', [data-thrivecart-account][data-thrivecart-product]');
            for (var i = 0; i < els.length; i++) {
                if (isOurEmbed(els[i], doc === document ? window.location.href : null)) return true;
            }
        } catch (e) {}
        return false;
    }

    /* Pages on this site that the pop-up forms send people to: does each one hold an embedded checkout?
       Looked up once per page view, in the background, and only for a visitor we already know. */
    var silentEmbedPages = {};   // host + path -> true / false (false also while the answer is on its way)

    function silentCheckTargets() {
        if (!silentOn || isEmpty(current) || !window.fetch || !window.DOMParser) return;
        // Where each pop-up opt-in form sends people: Thrive forms keep it in _back_url, Kit forms in data-options.
        var targets = [];
        var thriveForms = document.querySelectorAll('.thrv_lead_generation form');
        for (var t = 0; t < thriveForms.length; t++) targets.push(silentHidden(thriveForms[t], '_back_url'));
        var kitForms = document.querySelectorAll('form[data-format="modal"][data-options]');
        for (var k = 0; k < kitForms.length; k++) {
            try {
                var o = JSON.parse(kitForms[k].getAttribute('data-options') || 'null');
                targets.push(o && o.settings && o.settings.after_subscribe ? o.settings.after_subscribe.redirect_url : '');
            } catch (e) {}
        }
        // Elementor forms: on the page, and inside popups (still HTML until they open).
        var elForms = Array.prototype.slice.call(document.querySelectorAll('form.elementor-form[data-cpccb-redirect]'));
        try {
            var docs = window.elementorFrontend && window.elementorFrontend.documentsManager && window.elementorFrontend.documentsManager.documents;
            for (var d in docs) {
                if (docs.hasOwnProperty(d)) elForms = elForms.concat(Array.prototype.slice.call(elementorPopupForms(d)));
            }
        } catch (e) {}
        for (var ef = 0; ef < elForms.length; ef++) targets.push(elForms[ef].getAttribute('data-cpccb-redirect') || '');
        var asked = 0;
        for (var i = 0; i < targets.length && asked < 3; i++) {
            (function (url) {
                if (!url) return;
                var a = document.createElement('a');
                a.href = url;
                if (a.hostname.toLowerCase() !== window.location.hostname.toLowerCase()) return; // only pages on this site
                var hp = silentPathKey(url);
                if (!hp || silentEmbedPages.hasOwnProperty(hp) || hp === silentPathKey(window.location.href) || silentKnownCheckout(url)) return;
                silentEmbedPages[hp] = false;
                asked++;
                try {
                    window.fetch(a.protocol + '//' + a.host + a.pathname, { credentials: 'same-origin' })
                        .then(function (r) { return r.ok ? r.text() : ''; })
                        .then(function (html) {
                            if (html) silentEmbedPages[hp] = silentHasEmbed(new DOMParser().parseFromString(html, 'text/html'));
                        })
                        .catch(function () {});
                } catch (e) {}
            })(targets[i]);
        }
    }

    /**
     * Does this form send the visitor on to a checkout we pre-fill? Covers:
     * - a Cart Conversion Boost URL (whatever the checkout behind it is: thrivecart.com,
     *   your own checkout domain, or a page of yours with an embedded checkout);
     * - a ThriveCart checkout address directly (see silentKnownCheckout);
     * - a page on this site that holds an embedded ThriveCart checkout, including this page.
     */
    function silentIsCheckout(url) {
        if (!url) return false;
        if (silentKnownCheckout(url)) return true;
        var hp = silentPathKey(url);
        if (!hp) return false;
        if (hp === silentPathKey(window.location.href)) return silentHasEmbed(document);
        return silentEmbedPages[hp] === true;
    }

    /* Fill the form. True only when every box the visitor would have had to fill has a value. */
    function silentFill(form, id) {
        fillForm(form, id);
        var emailEl = safeQuery(form, EMAIL_FIELD);
        if (!emailEl || String(emailEl.value).indexOf('@') < 1) return false;
        var inputs = form.querySelectorAll('input');
        for (var i = 0; i < inputs.length; i++) {
            var type = (inputs[i].getAttribute('type') || 'text').toLowerCase();
            if (type === 'hidden' || type === 'submit' || type === 'button') continue;
            var required = inputs[i].getAttribute('data-required') === '1' || inputs[i].hasAttribute('required');
            if (required && !String(inputs[i].value || '').trim()) return false;
        }
        return true;
    }

    /* Tell the visitor something is happening: the checkout can take a few seconds to load. */
    function silentShowWait() {
        var btn = (silentTrigger && document.body.contains(silentTrigger)) ? silentTrigger : null;
        // The button's text: a Thrive button label, or a plain link / button that only holds text.
        var label = btn ? (btn.querySelector('.tcb-button-text, .elementor-button-text') || (btn.children.length === 0 && btn.textContent.trim() ? btn : null)) : null;
        var toast = null;
        var oldText = label ? label.textContent : null;
        var oldPointer = btn ? btn.style.pointerEvents : '';
        var oldOpacity = btn ? btn.style.opacity : '';
        if (label) {
            label.textContent = silentMessage;
        } else {
            toast = document.createElement('div');
            toast.setAttribute('role', 'status');
            toast.textContent = silentMessage;
            toast.style.cssText = 'position:fixed;left:50%;bottom:24px;transform:translateX(-50%);z-index:2147483000;max-width:90%;padding:12px 18px;border-radius:6px;background:#1d2327;color:#fff;font:16px/1.4 sans-serif;box-shadow:0 4px 14px rgba(0,0,0,.25);';
            document.body.appendChild(toast);
        }
        if (btn) {
            btn.style.pointerEvents = 'none';
            btn.style.opacity = '0.8';
            btn.setAttribute('aria-busy', 'true');
        }
        silentRestore = function () {
            if (label && oldText !== null) label.textContent = oldText;
            if (toast && toast.parentNode) toast.parentNode.removeChild(toast);
            if (btn) {
                btn.style.pointerEvents = oldPointer;
                btn.style.opacity = oldOpacity;
                btn.removeAttribute('aria-busy');
            }
            silentRestore = null;
        };
    }

    /**
     * Submit the form unseen, and fall back to the pop-up if it does not go through.
     * kind: 'thrive' (press Thrive's own submit button) or 'kit' (Kit listens for the form's submit event).
     */
    function silentRun(openPopup, form, kind) {
        silentBusy = true;
        var settled = false;
        var timer = null;
        var watch = null;

        function stopWatching() {
            clearTimeout(timer);
            clearInterval(watch);
            window.removeEventListener('beforeunload', leaving);
            window.removeEventListener('pagehide', leaving);
        }
        // The page is moving on to the checkout: leave the wait message in place.
        function leaving() {
            if (settled) return;
            settled = true;
            stopWatching();
        }
        // It did not go through: put the button back and show the pop-up as normal.
        function giveUp() {
            if (settled) return;
            settled = true;
            stopWatching();
            silentBusy = false;
            silentGaveUp = true;
            if (silentRestore) silentRestore();
            try { openPopup(); } catch (e) {}
        }
        // Thrive marks a box it will not accept with "tve-lg-error"; Kit lists problems in its errors element.
        function rejected() {
            if (kind === 'kit') {
                var errors = form.querySelector('[data-element="errors"]');
                return !!errors && !!errors.textContent.trim();
            }
            if (kind === 'elementor') return !!form.querySelector('.elementor-message-danger, .elementor-error');
            return !!form.querySelector('.tve-lg-error');
        }
        // Kit sometimes needs the visitor (a "confirm you are human" check, a consent box, or its
        // recommendations). It puts that inside the pop-up, so the pop-up has to be shown.
        function needsVisitor() {
            return kind === 'kit' && !!form.parentNode && !!form.parentNode.querySelector('iframe');
        }

        window.addEventListener('beforeunload', leaving);
        window.addEventListener('pagehide', leaving);
        timer = setTimeout(giveUp, silentTimeout);
        watch = setInterval(function () { if (rejected() || needsVisitor()) giveUp(); }, 200);

        silentShowWait();
        try {
            if (kind === 'kit') {
                // Our own capture() hears this too, and keeps the details for the checkout link.
                form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
            } else if (kind === 'elementor') {
                // Elementor attaches its own submit handler as the popup is built: wait for it, then submit.
                var tries = 0;
                var send = function () {
                    if (settled) return;
                    var events = window.jQuery && window.jQuery._data ? window.jQuery._data(form, 'events') : null;
                    if (events && events.submit) {
                        form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
                        return;
                    }
                    if (++tries > 60) { giveUp(); return; }
                    setTimeout(send, 50);
                };
                send();
            } else {
                var submit = form.querySelector('.tve-form-button-submit') || form.querySelector('input[type="submit"], button[type="submit"], button:not([type])');
                if (!submit) { giveUp(); return; }
                submit.click();
            }
        } catch (e) {
            giveUp();
        }
    }

    /* 1. Thrive Architect lightbox. Thrive opens every lightbox through this one function. */
    function silentWrap() {
        var reg = window.TVE_Event_Manager_Registered_Callbacks;
        if (!reg || typeof reg.thrive_lightbox !== 'function' || reg.thrive_lightbox.cpccbSilent) return;
        var original = reg.thrive_lightbox;
        var wrapped = function (trigger, action, config) {
            var self = this, args = arguments;
            try {
                if (silentOn && trigger === 'click') {
                    if (silentBusy) return false; // second click while the first is on its way
                    if (silentReady()) {
                        var lightbox = document.getElementById('tve_thrive_lightbox_' + (config && config.l_id));
                        var form = silentThriveForm(lightbox);
                        if (form && silentFill(form, current)) {
                            silentRun(function () { return original.apply(self, args); }, form, 'thrive');
                            return false;
                        }
                    }
                }
            } catch (e) {}
            return original.apply(self, args);
        };
        wrapped.cpccbSilent = true;
        reg.thrive_lightbox = wrapped;
    }

    var SILENT_HIDE = 'data-cpccb-silent';
    function silentHide(box) {
        if (!document.getElementById('cpccb-silent-style')) {
            var style = document.createElement('style');
            style.id = 'cpccb-silent-style';
            style.textContent = '[' + SILENT_HIDE + ']{display:none !important;}';
            (document.head || document.documentElement).appendChild(style);
        }
        box.setAttribute(SILENT_HIDE, '1');
    }

    /* 2. Thrive Leads 2-step lightbox (ThriveBox). Thrive Leads opens it with
          TL_Front.open_two_step_lightbox(lightbox, clickEvent). */
    function silentWrapLeads() {
        var tl = window.TL_Front;
        if (!tl || typeof tl.open_two_step_lightbox !== 'function' || tl.open_two_step_lightbox.cpccbSilent) return;
        var original = tl.open_two_step_lightbox;
        var wrapped = function (target, ev) {
            var self = this, args = arguments;
            var stop = function () {
                try { if (ev && ev.preventDefault) { ev.preventDefault(); ev.stopPropagation(); } } catch (e) {}
            };
            try {
                // Only for a box the visitor has just clicked to open (never an exit-intent or timed one).
                var clicked = !(ev && ev.tve_trigger === 'exit') && (Date.now() - silentClickAt) < 2000;
                if (silentOn && clicked) {
                    if (silentBusy) { stop(); return; }
                    if (silentReady()) {
                        var box = target && (target.nodeType === 1 ? target : (target[0] || null));
                        var form = silentThriveForm(box);
                        if (form && silentFill(form, current)) {
                            stop();
                            // Thrive Leads un-hides the box just before it opens it (and again on
                            // every further click), so keep it hidden with a rule it does not reset.
                            silentHide(box);
                            silentRun(function () {
                                box.removeAttribute(SILENT_HIDE);
                                return original.apply(self, args);
                            }, form, 'thrive');
                            return;
                        }
                    }
                }
            } catch (e) {}
            return original.apply(self, args);
        };
        wrapped.cpccbSilent = true;
        tl.open_two_step_lightbox = wrapped;
    }

    /* Hide something with a style rule its own script does not reset. Returns the function that shows it again. */
    var silentRules = [];
    function silentHideRule(selector) {
        var style = document.createElement('style');
        style.textContent = selector + '{display:none !important;}';
        (document.head || document.documentElement).appendChild(style);
        silentRules.push(style);
        return function () {
            if (style.parentNode) style.parentNode.removeChild(style);
        };
    }

    /* 4. Elementor Pro popup. A button with the "Open popup" action calls
          elementorProFrontend.modules.popup.showPopup({ id: ... }). Elementor only builds the popup's
          content as it opens, so we let it open, keep it hidden, and submit its form unseen. */
    function silentElementorReady(id) {
        var forms = elementorPopupForms(id);
        return forms.length === 1 && !!silentElementorForm(forms[0]);
    }

    function silentWrapElementor() {
        var pro = window.elementorProFrontend;
        var mod = pro && pro.modules && pro.modules.popup;
        if (!mod || typeof mod.showPopup !== 'function' || mod.showPopup.cpccbSilent) return;
        var original = mod.showPopup;
        var wrapped = function (settings, ev) {
            var self = this, args = arguments;
            var opened = false;
            var result;
            try {
                // Only for a popup the visitor has just clicked to open (never a timed or exit-intent one).
                var clicked = (Date.now() - silentClickAt) < 2000;
                var id = settings && parseInt(settings.id, 10);
                if (silentOn && clicked && id) {
                    if (silentBusy) return;
                    var modalId = 'elementor-popup-modal-' + id;
                    var existing = document.getElementById(modalId);
                    var isOpen = existing && existing.style.display !== 'none' && existing.offsetParent !== null;
                    if (!isOpen && silentReady() && silentElementorReady(id)) {
                        var unhide = silentHideRule('#' + modalId);
                        opened = true;
                        result = original.apply(self, args);
                        var modal = document.getElementById(modalId);
                        var form = modal ? silentElementorForm(modal.querySelector('form.elementor-form')) : null;
                        if (form && silentFill(form, current)) {
                            silentRun(unhide, form, 'elementor');
                        } else {
                            unhide();
                        }
                        return result;
                    }
                }
            } catch (e) {
                if (opened) {
                    for (var i = 0; i < silentRules.length; i++) {
                        if (silentRules[i].parentNode) silentRules[i].parentNode.removeChild(silentRules[i]);
                    }
                    return result;
                }
            }
            return original.apply(self, args);
        };
        wrapped.cpccbSilent = true;
        mod.showPopup = wrapped;
    }

    /* 3. Kit modal form. Kit opens it when a link or button with data-formkit-toggle="<form uid>"
          is clicked, so we step in on that click (before Kit hears it). */
    function silentKitClick(e, el) {
        var uid = el && el.dataset ? (el.dataset.formkitToggle || el.dataset.svToggle) : '';
        if (!uid || !/^[\w-]+$/.test(uid) || !silentOn) return;
        if (silentBusy) { e.preventDefault(); e.stopPropagation(); return; }
        if (!silentReady()) return;
        var form = silentKitForm(document.querySelector('form[data-uid="' + uid + '"]'));
        if (!form || !silentFill(form, current)) return;
        e.preventDefault();
        e.stopPropagation();
        // If it does not go through, click the link again: by then we have stepped aside, so Kit opens its form.
        silentRun(function () { el.click(); }, form, 'kit');
    }

    if (silentOn) {
        // On the window, in the capture phase: this runs before Thrive's and Kit's own click handlers.
        window.addEventListener('click', function (e) {
            silentClickAt = Date.now();
            var el = e.target && e.target.closest ? e.target.closest('a, button, [data-tcb-events], .tve-leads-two-step-trigger') : null;
            if (el && !silentBusy) silentTrigger = el;
            silentWrap();
            silentWrapLeads();
            silentWrapElementor();
            if (el) silentKitClick(e, el);
        }, true);
        var silentWrapAll = function () { silentWrap(); silentWrapLeads(); silentWrapElementor(); };
        silentWrapAll();
        document.addEventListener('DOMContentLoaded', silentWrapAll);
        window.addEventListener('load', silentWrapAll);
        // Once the page has settled, find out which of the pop-up forms lead to an embedded checkout.
        if (document.readyState === 'complete') {
            setTimeout(silentCheckTargets, 300);
        } else {
            window.addEventListener('load', function () { setTimeout(silentCheckTargets, 300); });
        }
        // Back from the checkout with the browser's Back button: put the Buy button back as it was.
        window.addEventListener('pageshow', function (e) {
            if (e.persisted) {
                silentBusy = false;
                if (silentRestore) silentRestore();
                var kept = document.querySelectorAll('[' + SILENT_HIDE + ']');
                for (var i = 0; i < kept.length; i++) kept[i].removeAttribute(SILENT_HIDE);
                for (var r = 0; r < silentRules.length; r++) {
                    if (silentRules[r].parentNode) silentRules[r].parentNode.removeChild(silentRules[r]);
                }
            }
        });
    }

    /* ------------------------------------------------------------------
     * Page load.
     * URL mode: only use name / email in this page's URL.
     * Session mode (Sitewide Identity Persistence): also remember them for
     * the rest of the browsing session.
     * ------------------------------------------------------------------ */
    function getIdentity() {
        var fromUrl = fromParams(getParams(window.location.search));
        var handoff = takeHandoff();
        if (!sessionMode) return isEmpty(fromUrl) && handoff ? handoff : fromUrl;
        if (!isEmpty(fromUrl)) {
            saveToSession(fromUrl);
            return fromUrl;
        }
        var stored = loadFromSession();
        if (!stored && handoff) {
            saveToSession(handoff);
            return handoff;
        }
        return stored || {};
    }

    var identity = getIdentity();

    // Run straight away (this script loads in the footer, so the page's links and
    // embeds already exist) - this beats ThriveCart's embed script, which reads its
    // settings at DOMContentLoaded. Then again at DOMContentLoaded, then watch for more.
    if (!isEmpty(identity)) {
        current = identity;
        if (linksOn) injectAll(document, identity);
    }

    if (cfg.optin_prefill) {
        // Fill again whenever a lightbox / modal is opened (Thrive and Kit can re-render on open)
        document.addEventListener('click', function (e) {
            if (isEmpty(current)) return;
            if (e.target && e.target.closest && e.target.closest('.tve_ea_thrive_lightbox, [data-tcb-events*="thrive_lightbox"], [data-formkit-toggle]')) {
                setTimeout(function () { fillOptins(current); }, 50);
                setTimeout(function () { fillOptins(current); }, 400);
            }
        }, true);
    }

    function init() {
        apply(identity);
        // Elementor builds a popup's content as it opens: fill its form then.
        if (cfg.optin_prefill && window.jQuery) {
            window.jQuery(document).on('elementor/popup/show', function () {
                if (isEmpty(current)) return;
                setTimeout(function () { fillOptins(current); }, 30);
                setTimeout(function () { fillOptins(current); }, 400);
            });
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

})();
