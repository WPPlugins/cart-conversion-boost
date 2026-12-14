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

    /* Strip stray quote marks around a value, e.g. a hand-made link with
       ?tve_name=%22Duncan%22&email=%22x@y.com%22 (straight, curly or still-encoded
       %22 / %27 quotes). Real redirects never add them, but a quoted email is marked
       invalid by Thrive, which stops Silent opt-in. */
    var QUOTE_RE = /^(?:["'\u2018\u2019\u201C\u201D`]|%22|%27)+|(?:["'\u2018\u2019\u201C\u201D`]|%22|%27)+$/gi;
    function unquote(v) {
        var s = String(v || '').trim(), prev;
        do { prev = s; s = s.replace(QUOTE_RE, '').trim(); } while (s !== prev);
        return s;
    }

    function normalise(id) {
        id = id || {};
        var first = unquote(id.first);
        var last  = unquote(id.last);
        // "name" is the key used by older versions for the full name.
        var full  = unquote(String(id.full || id.name || '').replace(/\s+/g, ' '));
        // A raw "+" in an email arrives as a space, so put it back (emails never contain spaces)
        var email = unquote(id.email).replace(/ /g, '+');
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
    /* ------------------------------------------------------------------
     * Finding the name and email boxes in any opt-in form.
     *
     * Works with any form or site builder that puts its form in the page
     * itself (not inside an iframe): Thrive, Kit, Elementor, Divi, Flodesk,
     * MailerLite, Mailchimp, Contact Form 7, WPForms, Fluent Forms, Gravity
     * Forms, Brevo, Beaver Builder, Bricks, Squarespace-style embeds and
     * hand-written HTML. Boxes are found, in this order, by:
     *   1. the names the well-known tools use,
     *   2. the browser hints (type="email", autocomplete="given-name" ...),
     *   3. the box's name or id ("your-email", "fname", "input_3_1" + label ...),
     *   4. the words the visitor sees: label, placeholder or aria-label.
     * Bot-trap boxes (hidden "honeypot" boxes) are never read or filled.
     * ------------------------------------------------------------------ */
    var LAST_FIELD = 'input[name="last_name"], input[data-field="last_name"], input[name="fields[last_name]"], input[name="convertkit[custom_fields][last_name]"], input[name="form_fields[last_name]"], input[name="form_fields[lastname]"], input[name="form_fields[lname]"], input[name="LNAME"], input[name="lastName"], input[name$="[last]"], input[autocomplete~="family-name"]';
    var FIRST_FIELD = 'input[name="first_name"], input[data-field="first_name"], input[name="fields[first_name]"], input[name="convertkit[first_name]"], input[name="form_fields[first_name]"], input[name="form_fields[firstname]"], input[name="form_fields[fname]"], input[name="FNAME"], input[name="firstName"], input[name$="[first]"], input[autocomplete~="given-name"]';
    var THRIVE_NAME_FIELD = 'input[data-field="name"], input[name="name"], input[name="form_fields[name]"], input[name="form_fields[full_name]"], input[name="form_fields[fullname]"], input[name="fields[name]"], input[name="your-name"], input[autocomplete="name"]';
    var EMAIL_FIELD = 'input[data-field="email"], input[name="email"], input[name="email_address"], input[name="convertkit[email]"], input[name="form_fields[email]"], input[name="EMAIL"], input[name="your-email"], input[type="email"], input[autocomplete~="email"]';

    // Words the visitor sees next to a box.
    var LABEL_EMAIL = /\be-?mail\b|\bcourriel\b|\bcorreo\b/i;
    var LABEL_FIRST = /^\s*(your\s+|enter\s+(your\s+)?)?(first|given|fore)(\s*-?\s*name\b|\s*\*?\s*:?\s*$)|\bfirst\s*name\b|\bvorname\b|\bpr[eé]nom\b/i;
    var LABEL_LAST  = /^\s*(your\s+|enter\s+(your\s+)?)?(last|family|sur)(\s*-?\s*name\b|\s*\*?\s*:?\s*$)|\blast\s*name\b|\bsurname\b|\bnachname\b|\bnom\s+de\s+famille\b|\bapellidos?\b/i;
    var LABEL_FULL  = /^\s*(your\s+|enter\s+(your\s+)?)?(full\s+)?name\s*\*?\s*:?\s*$|\bfull\s+name\b|^\s*(your\s+)?name\s*\(/i;
    // Names that look like a name box but are not the person's name.
    var NOT_PERSON = /(^|[^a-z])(company|business|organi[sz]ation|user|login|domain|website|shop|store|brand|pet|child|kid|baby|card|bank|street|city|town|event|product|team|nick)/i;

    // A box's name or id.
    var ID_EMAIL = /(^|[^a-z0-9])e-?mail|email([^a-z]|$)/i;
    var ID_FIRST = /(^|[^a-z])(first[-_ ]?name|firstname|fname|f_name|given[-_ ]?name|first)([^a-z]|$)/i;
    var ID_LAST  = /(^|[^a-z])(last[-_ ]?name|lastname|lname|l_name|surname|family[-_ ]?name|last)([^a-z]|$)/i;
    var ID_FULL  = /(^|[^a-z])(full[-_ ]?name|fullname|your[-_]name|name)([^a-z]|$)/i;

    // Boxes and areas that are bot traps.
    var TRAP = '.gform_validation_container, .wpforms-field-hp, [class*="honeypot" i], [id*="honeypot" i], [name*="honeypot" i], [class*="hp-field" i], .ak_hp_textarea, [aria-hidden="true"], .ff-el-hp, .fluentform-hp';

    function setVal(input, val) {
        if (!input || !val || input.value) return;
        input.value = val;
        try {
            input.dispatchEvent(new Event('input',  { bubbles: true }));
            input.dispatchEvent(new Event('change', { bubbles: true }));
        } catch (e) {}
    }

    function safeQuery(root, selector) {
        try { return root.querySelector(selector); } catch (e) {
            // Older browsers without the " i" attribute flag: retry without it.
            try { return root.querySelector(selector.replace(/ i\]/g, ']')); } catch (e2) { return null; }
        }
    }

    function safeMatches(el, selector) {
        try { return el.matches(selector); } catch (e) {
            try { return el.matches(selector.replace(/ i\]/g, ']')); } catch (e2) { return false; }
        }
    }

    function safeClosest(el, selector) {
        try { return el.closest(selector); } catch (e) {
            try { return el.closest(selector.replace(/ i\]/g, ']')); } catch (e2) { return null; }
        }
    }

    function isShown(el) {
        return !!(el && (el.offsetWidth || el.offsetHeight || (el.getClientRects && el.getClientRects().length)));
    }

    /* Text of an element, leaving out any part styled display:none. Each part's own style is used,
       so it reads correctly even when the whole label is hidden (some tools hide the label as the
       visitor types, and Flodesk mixes hidden letters into its labels to stop bots). */
    function shownText(el) {
        var out = '';
        for (var n = el.firstChild; n; n = n.nextSibling) {
            if (n.nodeType === 3) out += n.nodeValue;
            else if (n.nodeType === 1 && n.tagName !== 'SCRIPT' && n.tagName !== 'STYLE' && n.tagName !== 'INPUT' && n.tagName !== 'SELECT' && n.tagName !== 'TEXTAREA') {
                var d = '';
                try { d = window.getComputedStyle(n).display; } catch (e) {}
                if (d !== 'none') out += shownText(n);
            }
        }
        return out;
    }

    function labelOf(input) {
        var lab = null;
        try {
            if (input.labels && input.labels.length) lab = input.labels[0];
            else if (input.id) lab = document.querySelector('label[for="' + input.id.replace(/["\\]/g, '') + '"]');
        } catch (e) {}
        if (!lab) {
            // Labelled by another element
            var by = input.getAttribute('aria-labelledby');
            if (by) lab = document.getElementById(by.split(' ')[0]);
        }
        return lab ? shownText(lab).replace(/\s+/g, ' ').trim() : '';
    }

    function wordsOf(input) {
        return [input.getAttribute('placeholder') || '', input.getAttribute('aria-label') || '', labelOf(input)];
    }

    // Text boxes a person could type a name or email into.
    function textBoxes(root) {
        var all = root.querySelectorAll('input');
        var out = [];
        for (var i = 0; i < all.length; i++) {
            var t = (all[i].getAttribute('type') || 'text').toLowerCase();
            if (t === 'text' || t === 'email' || t === '') out.push(all[i]);
        }
        return out;
    }

    // A bot trap: inside a known trap area, or hidden while the rest of its form is showing.
    function isTrap(input, root) {
        if (safeClosest(input, TRAP)) return true;
        if (input.getAttribute('tabindex') === '-1' && !isShown(input)) return true;
        return isShown(root) && !isShown(input);
    }

    function pickBox(root, known, test) {
        var el = safeQuery(root, known);
        if (el && !isTrap(el, root)) return el;
        var boxes = textBoxes(root);
        for (var i = 0; i < boxes.length; i++) {
            if (!isTrap(boxes[i], root) && test(boxes[i])) return boxes[i];
        }
        return null;
    }

    // anyEmail: an email box may say "Business email" or "Work email", a name box may not.
    function anyWord(input, re, anyEmail) {
        var w = wordsOf(input);
        for (var i = 0; i < w.length; i++) if (w[i] && re.test(w[i]) && (anyEmail || !NOT_PERSON.test(w[i]))) return true;
        return false;
    }

    function idWord(input, re, anyEmail) {
        var s = (input.getAttribute('name') || '') + ' ' + (input.id || '');
        return re.test(s) && (anyEmail || !NOT_PERSON.test(s));
    }

    function emailField(root) {
        return pickBox(root, EMAIL_FIELD, function (b) {
            return idWord(b, ID_EMAIL, true) || anyWord(b, LABEL_EMAIL, true);
        });
    }

    function nameFields(root) {
        var email = emailField(root);
        var not = function (b) { return b !== email; };
        var last = pickBox(root, LAST_FIELD, function (b) { return not(b) && (anyWord(b, LABEL_LAST) || (!anyWord(b, LABEL_FIRST) && idWord(b, ID_LAST))); });
        var first = pickBox(root, FIRST_FIELD, function (b) { return not(b) && b !== last && (anyWord(b, LABEL_FIRST) || (!anyWord(b, LABEL_LAST) && idWord(b, ID_FIRST))); });
        var full = pickBox(root, THRIVE_NAME_FIELD, function (b) {
            return not(b) && b !== last && b !== first && (anyWord(b, LABEL_FULL) || (!anyWord(b, LABEL_FIRST) && !anyWord(b, LABEL_LAST) && !anyWord(b, LABEL_EMAIL) && idWord(b, ID_FULL) && !idWord(b, ID_FIRST) && !idWord(b, ID_LAST)));
        });
        if (full && (full === first || full === last)) full = null;
        return { last: last, first: first, full: full, email: email };
    }

    function fillForm(root, id) {
        var f = nameFields(root);
        setVal(f.email, id.email);
        if (f.last) setVal(f.last, id.last);
        if (f.first) setVal(f.first, id.first);
        if (f.full) {
            // A single "name" box is a full-name box, unless the form also has a last-name box.
            setVal(f.full, f.last && !f.first ? id.first : id.full);
        }
    }

    /* Forms that are never opt-ins: login, sign-up, password, search, comments, shop checkout, cart. */
    var NOT_OPTIN = 'form#commentform, form.comment-form, form[role="search"], form.search-form, form.searchform, form.woocommerce-checkout, form.checkout, form.cart, form.woocommerce-cart-form, form[action*="wp-login"], form#loginform, form.woocommerce-form-login, form.woocommerce-form-register, form.lost_reset_password, form.edd_form, form#edd_purchase_form, form#adminbarsearch';

    function notOptin(root) {
        if (!root || !root.querySelector) return true;
        if (root.matches && safeMatches(root, NOT_OPTIN)) return true;
        if (root.querySelector('input[type="password"], input[type="search"]')) return true;
        if (safeClosest(root, '#wpadminbar, .woocommerce-MyAccount-content')) return true;
        return false;
    }

    /* The form (or, for builders that use no <form> tag, the nearest block) an email box sits in. */
    function rootOf(input) {
        if (input.form) return input.form;
        // The nearest block that also holds its button (a link styled as a button counts).
        var el = input.parentElement, several = null;
        for (var up = 0; el && el !== document.body && up < 8; up++, el = el.parentElement) {
            if (safeQuery(el, 'button, input[type="submit"], input[type="button"], [role="button"], a[class*="button" i], a[class*="btn" i]')) return el;
            if (!several && textBoxes(el).length > 1) several = el;
        }
        return several || input.parentElement;
    }

    /* Every opt-in on the page: each form or block that has an email box. */
    function optinRoots() {
        var roots = [];
        var seen = function (r) { for (var j = 0; j < roots.length; j++) if (roots[j] === r) return true; return false; };
        var forms = document.querySelectorAll('form');
        for (var i = 0; i < forms.length; i++) {
            if (forms[i].closest && forms[i].closest('[data-ccb-basic]')) continue; // a pop-up the free version doesn't pre-fill
            if (!notOptin(forms[i]) && emailField(forms[i])) roots.push(forms[i]);
        }
        // Builders that use no <form> tag.
        var loose = textBoxes(document);
        for (var k = 0; k < loose.length; k++) {
            if (loose[k].form) continue;
            var r = rootOf(loose[k]);
            if (r && !seen(r) && !notOptin(r) && emailField(r) === loose[k] && !(r.closest && r.closest('[data-ccb-basic]'))) roots.push(r);
        }
        return roots;
    }

    function fillOptins(id) {
        if (isEmpty(id)) return;
        var roots = optinRoots();
        for (var i = 0; i < roots.length; i++) {
            var adapter = adapterFor(roots[i]);
            adapter.fill(roots[i], id);
            ccbDebug('pre-filled an opt-in form, adapter: ' + adapter.id);
        }
    }

    /* ------------------------------------------------------------------
     * Session storage. Stays in this browser, is never sent to us, and is
     * cleared when the visitor closes the browser tab or window.
     * ------------------------------------------------------------------ */
    function saveToSession(id) {
        try { sessionStorage.setItem(SESSION_KEY, JSON.stringify(id)); } catch (e) {}
        // A visitor who becomes known on this page (opt-in, pop-up sign-up) is greeted at once.
        greetApply(id);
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
     * Name greeting (0.0.19 / Pro 0.0.22). Uses the same visitor details as
     * everything else here (this page's address, then session memory); nothing
     * extra is stored and no cookies are used.
     *   [ccb_first_name default="friend"] prints <span class="ccb-first-name">friend</span>
     *   Any element with the class ccb-first-name: its text becomes the first name
     *   (its own text is the default, shown when no name is known).
     *   [ccb_known] / class ccb-known: shown only to known visitors.
     *   [ccb_unknown] / class ccb-unknown: shown only to new visitors.
     * The show / hide is done by a small stylesheet the plugin prints in the page
     * head, keyed on one class on <html>, so blocks added later (pop-ups, lightboxes)
     * follow it too and new visitors never see a known-only block flash.
     * Names are always set with textContent, never as HTML.
     * ------------------------------------------------------------------ */
    var GREET_CLASS = 'ccb-first-name';
    var GREET_KNOWN = 'ccb-visitor-known';
    var GREET_MAX = 30;
    var greetObserving = false;
    var greetLast = null;

    /* The first name to show: first word only, trimmed, stray quotes and edge
       punctuation removed, no control characters, never an email address,
       first letter capitalised, at most about 30 characters. '' when unknown. */
    function greetName(id) {
        if (!id) return '';
        // The full name first, so a tag split across first and last name is still removed whole.
        var s = unquote(id.full || id.name || '') || unquote(id.first || '');
        s = s.replace(/<[^>]*>/g, ' ').replace(/[<>]/g, ' ');
        s = s.replace(/[\u0000-\u001F\u007F-\u009F\u200B-\u200F\u2028-\u202E\u2060-\u206F\uFEFF]/g, ' ').trim();
        s = s.split(/\s+/)[0] || '';
        s = unquote(s);
        s = s.replace(/^[\s.,;:!?()\[\]{}<>\/\\|*_~^"'`\u2018\u2019\u201C\u201D-]+|[\s.,;:!?()\[\]{}<>\/\\|*_~^"'`\u2018\u2019\u201C\u201D-]+$/g, '');
        if (!s || s.indexOf('@') !== -1) return '';
        var chars = Array.from ? Array.from(s) : s.split('');
        if (chars.length > GREET_MAX) chars = chars.slice(0, GREET_MAX);
        chars[0] = chars[0].toLocaleUpperCase ? chars[0].toLocaleUpperCase() : chars[0].toUpperCase();
        return chars.join('');
    }

    /* Where the name goes inside an element with the class: page builders put a class
       on a wrapper (Elementor: Advanced > CSS Classes is on the widget, the text is in
       the heading inside it), so step down through single wrappers to the element
       that actually holds the text. */
    function greetTarget(el) {
        var t = el;
        for (var depth = 0; depth < 6; depth++) {
            var kids = t.children;
            if (!kids || kids.length !== 1) break;
            var ownText = false;
            for (var n = t.firstChild; n; n = n.nextSibling) {
                if (n.nodeType === 3 && /\S/.test(n.nodeValue)) { ownText = true; break; }
            }
            if (ownText) break;
            t = kids[0];
        }
        return t;
    }

    function greetFill(root, name) {
        var els;
        try {
            els = root.querySelectorAll ? root.querySelectorAll('.' + GREET_CLASS) : [];
        } catch (e) { return; }
        var list = [].slice.call(els);
        if (root.classList && root.classList.contains(GREET_CLASS)) list.unshift(root);
        for (var i = 0; i < list.length; i++) {
            var el = list[i];
            var t = greetTarget(el);
            if (!el.hasAttribute('data-ccb-default')) el.setAttribute('data-ccb-default', t.textContent);
            var text = name || el.getAttribute('data-ccb-default') || '';
            if (t.textContent !== text) t.textContent = text;
        }
    }

    /* Greetings and blocks added to the page later (pop-ups, Elementor popups, lazy
       sections) get the name too. Only needed once a name is known. */
    function greetObserve() {
        if (greetObserving || !window.MutationObserver || !document.body) return;
        greetObserving = true;
        new MutationObserver(function (mutations) {
            var name = greetName(greetLast);
            if (!name) return;
            for (var m = 0; m < mutations.length; m++) {
                var nodes = mutations[m].addedNodes;
                for (var n = 0; n < nodes.length; n++) {
                    if (nodes[n].nodeType === 1) greetFill(nodes[n], name);
                }
            }
        }).observe(document.body, { childList: true, subtree: true });
    }

    /* Last resort: if neither the plugin's head stylesheet nor its head script reached the
       page (a builder or optimiser removed both), add the same two rules here. */
    function greetEnsureStyle() {
        if (document.getElementById('cpccb-greeting-inline-css') || document.getElementById('cpccb-greeting-head-css') || document.getElementById('cpccb-greeting-js-css')) return;
        var st = document.createElement('style');
        st.id = 'cpccb-greeting-js-css';
        st.textContent = 'html:not(.ccb-visitor-known) .ccb-known{display:none!important}html.ccb-visitor-known .ccb-unknown{display:none!important}';
        (document.head || document.documentElement).appendChild(st);
    }

    function greetApply(id) {
        try {
            greetEnsureStyle();
            greetLast = id || null;
            var known = !isEmpty(id);
            var html = document.documentElement;
            if (html && html.classList) {
                if (known) html.classList.add(GREET_KNOWN);
                else html.classList.remove(GREET_KNOWN);
            }
            var name = greetName(id);
            greetFill(document, name);
            if (name) greetObserve();
            ccbDebug('greeting: ' + (known ? 'known visitor' : 'new visitor') + (name ? ', first name shown' : ', default shown'));
        } catch (e) {}
    }

    /* ------------------------------------------------------------------
     * Apply an identity to the page (links, embeds, opt-ins).
     * ------------------------------------------------------------------ */
    var current = null;
    var observing = false;

    /* Does this newly added part of the page hold an opt-in form (or is it one)?
       Kit adds its embedded (inline) forms with its own script, after the page has
       loaded, so they are not there yet when we first fill the page. */
    function holdsOptin(node) {
        try {
            if (node.tagName === 'INPUT' || node.tagName === 'FORM') return true;
            return !!(node.querySelector && node.querySelector('input'));
        } catch (e) {
            return false;
        }
    }

    function observe() {
        if (observing || !window.MutationObserver || !document.body) return;
        observing = true;
        var fillQueued = false;
        new MutationObserver(function (mutations) {
            if (isEmpty(current)) return;
            for (var m = 0; m < mutations.length; m++) {
                var nodes = mutations[m].addedNodes;
                for (var n = 0; n < nodes.length; n++) {
                    var node = nodes[n];
                    if (node.nodeType !== 1) continue;
                    if (linksOn) {
                        if (node.tagName === 'A') processLink(node, current);
                        if (node.matches && node.matches(EMBED_SELECTOR)) processEmbed(node, current);
                        injectAll(node, current);
                    }
                    // A form arrived after the page loaded: fill it (once per burst of changes).
                    if (cfg.optin_prefill && !fillQueued && holdsOptin(node)) {
                        fillQueued = true;
                        setTimeout(function () { fillQueued = false; fillOptins(current); }, 50);
                    }
                }
            }
        }).observe(document.body, { childList: true, subtree: true });
    }

    function apply(id) {
        current = id;
        if (isEmpty(id)) return;
        if (cfg.optin_prefill) {
            fillOptins(id);
            // Belt and braces for forms that load late: fill again shortly after the page
            // has finished loading. setVal never overwrites anything already typed.
            var late = function () {
                setTimeout(function () { fillOptins(current); }, 300);
                setTimeout(function () { fillOptins(current); }, 1500);
                setTimeout(function () { fillOptins(current); }, 4000);
            };
            if (document.readyState === 'complete') late();
            else window.addEventListener('load', late);
        }
        if (linksOn) injectAll(document, id);
        if (linksOn || cfg.optin_prefill) observe();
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

    /* Any other opt-in on the page (Elementor, Flodesk, WPForms, Fluent Forms, Gravity Forms, MailerLite,
       Mailchimp, Divi, Brevo, hand-written HTML and so on): read its email and name boxes. Never a
       login, sign-up, search, comment or shop checkout form. */
    var LOOKS_LIKE_EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

    function readAnyForm(root) {
        if (notOptin(root)) return null;
        var f = nameFields(root);
        var v = function (el) { return el && el.value ? String(el.value).trim() : ''; };
        var email = v(f.email);
        if (!LOOKS_LIKE_EMAIL.test(email)) {
            // No box we could name: take a visible box whose value is an email address.
            email = '';
            var boxes = textBoxes(root);
            for (var i = 0; i < boxes.length; i++) {
                if (!isTrap(boxes[i], root) && LOOKS_LIKE_EMAIL.test(v(boxes[i]))) { email = v(boxes[i]); break; }
            }
        }
        if (!email) return null;
        var first = v(f.first), last = v(f.last), full = '';
        if (f.full) {
            // A "name" box next to a last-name box holds the first name.
            if (f.last && !f.first) first = v(f.full); else full = v(f.full);
        }
        return normalise({ email: email, first: first, last: last, full: full });
    }

    /* ------------------------------------------------------------------
     * Form adapters.
     *
     * Everything Cart Conversion Boost knows about one tool lives in that tool's
     * adapter, and the rest of this file only ever asks the adapter:
     *   match(form)        is this form (or block) mine?
     *   read(form)         the visitor's details typed into it
     *   fill(form, id)     pre-fill it for a known visitor
     *   silentForm(root)   the form inside this pop-up, if Silent opt-in may send it
     *   rejected(form)     did the tool refuse what was sent?
     *   needsVisitor(form) does the tool now need the visitor (a human check, say)?
     *   submit(form, run)  send it the way the tool expects
     *   openers            how its pop-ups are opened: each one hooks a way in
     *   onClick(e, el)     for tools whose pop-up is opened by a plain click
     * The generic adapter comes last and handles any other opt-in form. A tool's
     * adapter only says what it does differently.
     * ------------------------------------------------------------------ */
    var GENERIC_ADAPTER = {
        id: 'generic',
        match: function () { return true; },
        read: function (form) { return readAnyForm(form); },
        fill: function (form, id) { fillForm(form, id); }
    };

    var ADAPTERS = [
        {
            id: 'kit',
            match: function (form) { return isKitForm(form); },
            read: function (form) { return readKitForm(form); },
            fill: function (form, id) { fillForm(form, id); },
            silentForm: function (form) { return silentKitForm(form); },
            // Kit lists problems in its errors element.
            rejected: function (form) {
                var errors = form.querySelector('[data-element="errors"]');
                return !!errors && !!errors.textContent.trim();
            },
            // Kit sometimes needs the visitor (a "confirm you are human" check, a consent box, or its
            // recommendations). It puts that inside the pop-up, so the pop-up has to be shown.
            needsVisitor: function (form) { return !!form.parentNode && !!form.parentNode.querySelector('iframe'); },
            // Our own capture() hears this too, and keeps the details for the checkout link.
            submit: function (form) { form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })); },
            openers: [],
            onClick: function (e, el) { silentKitClick(e, el); }
        },
        {
            id: 'thrive',
            match: function (form) { return !!(form && form.closest && form.closest('.thrv_lead_generation')); },
            read: function (form) { return readAnyForm(form); },
            fill: function (form, id) { fillForm(form, id); },
            silentForm: function (box) { return silentThriveForm(box); },
            // Thrive marks a box it will not accept with "tve-lg-error".
            rejected: function (form) { return !!form.querySelector('.tve-lg-error'); },
            needsVisitor: function () { return false; },
            // The email tool's server said no (for example a connection that is no longer active).
            // Thrive puts that in its AJAX reply, not in the form: see thriveWatchRefusal.
            refused: function (form) { return form.getAttribute('data-cpccb-refused') === '1'; },
            target: function (form) { return silentHidden(form, '_back_url'); },
            submit: function (form, run) {
                thriveWatchRefusal(form);
                var submit = form.querySelector('.tve-form-button-submit') || form.querySelector('input[type="submit"], button[type="submit"], button:not([type])');
                if (!submit) { run.giveUp(); return; }
                submit.click();
            },
            // Thrive Architect lightboxes, and Thrive Leads ThriveBoxes and "On Click" pop-ups.
            openers: [function () { silentWrap(); }, function () { silentWrapLeads(); }]
        },
        {
            id: 'elementor',
            match: function (form) { return !!(form && form.matches && safeMatches(form, 'form.elementor-form')); },
            read: function (form) { return readAnyForm(form); },
            fill: function (form, id) { fillForm(form, id); },
            silentForm: function (form) { return silentElementorForm(form); },
            rejected: function (form) { return form.getAttribute('data-cpccb-refused') !== '1' && !!form.querySelector('.elementor-message-danger, .elementor-error'); },
            refused: function (form) { return form.getAttribute('data-cpccb-refused') === '1'; },
            needsVisitor: function () { return false; },
            // Elementor attaches its own submit handler as the popup is built: wait for it, then submit.
            submit: function (form, run) {
                elementorWatchRefusal(form);
                var tries = 0;
                var send = function () {
                    if (run.settled()) return;
                    var events = window.jQuery && window.jQuery._data ? window.jQuery._data(form, 'events') : null;
                    if (events && events.submit) {
                        form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
                        return;
                    }
                    if (++tries > 60) { run.giveUp(); return; }
                    setTimeout(send, 50);
                };
                send();
            },
            openers: [function () { silentWrapElementor(); }]
        }
    ];

    /* Cart Conversion Boost's own "Buy" Button Pop-up, whatever form it holds: press the
       form's own button; on success we go to the checkout. ccbWatch reports a rejected form itself. */
    var POPUP_ADAPTER = {
        id: 'ccb',
        rejected: function () { return false; },
        needsVisitor: function () { return false; },
        submit: function (form, run) {
            ccbWatch(run.pop, form, run.giveUp);
            if (!ccbSubmit(form)) run.giveUp();
        }
    };

    /* The adapter for a form (or a block with no <form> tag). */
    function adapterFor(form) {
        for (var i = 0; i < ADAPTERS.length; i++) {
            try { if (ADAPTERS[i].match(form)) return ADAPTERS[i]; } catch (e) {}
        }
        return GENERIC_ADAPTER;
    }

    function adapterById(id) {
        if (id === 'ccb') return POPUP_ADAPTER;
        for (var i = 0; i < ADAPTERS.length; i++) if (ADAPTERS[i].id === id) return ADAPTERS[i];
        return GENERIC_ADAPTER;
    }

    /* Hook every way a tool opens its pop-ups. Safe to call again: each hook is only placed once. */
    function installOpeners() {
        for (var i = 0; i < ADAPTERS.length; i++) {
            var openers = ADAPTERS[i].openers || [];
            for (var j = 0; j < openers.length; j++) {
                try { openers[j](); } catch (e) {}
            }
        }
    }

    /* For a site owner checking their own setup: add ?ccb_debug=1 to the page address and
       open the browser console. Nothing is shown to visitors. */
    var ccbDebugOn = /[?&]ccb_debug=1(&|$)/.test(window.location.search);
    function ccbDebug() {
        if (!ccbDebugOn || !window.console || !console.log) return;
        try { console.log.apply(console, ['[Cart Conversion Boost]'].concat([].slice.call(arguments))); } catch (e) {}
    }

    var tcPending = null; // {id, until}: a sign-up just happened on this page
    try {
        if (window.navigation && window.navigation.addEventListener) {
            window.navigation.addEventListener('navigate', function (e) {
                if (!tcPending || Date.now() > tcPending.until || !e.cancelable || !e.destination) return;
                if (e.navigationType === 'traverse' || e.downloadRequest) return;
                var url = String(e.destination.url || '');
                if (!url || !isCheckoutUrl(url) || /passthrough(\[|%5B)customer_email/i.test(url)) return;
                var id = tcPending.id;
                tcPending = null;
                e.preventDefault();
                ccbDebug('a form sent the visitor straight to the checkout: name and email added');
                window.location.href = appendParams(url, toThriveCartParams(id));
            });
        }
    } catch (err) {}

    /* AWeber keeps the page to show after sign-up in hidden fields of the form itself
       ('redirect', and 'meta_redirect_onlist' for people already on the list). When one of them
       is a ThriveCart checkout, add the name and email to it as the form is sent, so the
       checkout opens filled in with no Cart Conversion Boost URL. */
    var REDIRECT_FIELDS = ['redirect', 'meta_redirect_onlist'];
    function redirectFieldsToCheckout(form, id) {
        for (var i = 0; i < REDIRECT_FIELDS.length; i++) {
            var el = form.querySelector('input[type="hidden"][name="' + REDIRECT_FIELDS[i] + '"]');
            if (!el) continue;
            var to = String(el.value || '');
            if (!to || !isCheckoutUrl(to)) continue;
            to = to.replace(/([?&])passthrough(\[|%5B)customer_(email|name|firstname|lastname)(\]|%5D)=[^&#]*/gi, '$1').replace(/[?&]+(#|$)/, '$1').replace(/\?&+/, '?').replace(/&{2,}/g, '&');
            el.value = appendParams(to, toThriveCartParams(id));
            ccbDebug('form goes straight to the checkout (' + REDIRECT_FIELDS[i] + '): name and email added');
        }
    }

    /* BirdSend sends a form to its own server and, when the form is set to redirect, the server
       does the redirect, out of reach of any page script. Set to show a message instead, BirdSend
       sends the form in the background and puts its message on the page (class bs-message).
       If that message holds a link to a ThriveCart checkout, go there straight away, filled in. */
    try {
        if (window.MutationObserver && document.documentElement) {
            new MutationObserver(function (list) {
                if (!tcPending || Date.now() > tcPending.until) return;
                for (var i = 0; i < list.length; i++) {
                    var added = list[i].addedNodes;
                    for (var j = 0; j < added.length; j++) {
                        var n = added[j];
                        if (!n || n.nodeType !== 1) continue;
                        var msg = (n.classList && n.classList.contains('bs-message')) ? n : (n.querySelector ? n.querySelector('.bs-message') : null);
                        if (!msg) continue;
                        var links = msg.querySelectorAll('a[href]');
                        for (var k = 0; k < links.length; k++) {
                            var href = links[k].getAttribute('href') || '';
                            if (!isCheckoutUrl(href)) continue;
                            var id = tcPending.id; tcPending = null;
                            ccbDebug('BirdSend message links to the checkout: going there, filled in');
                            window.location.href = /passthrough(\[|%5B)customer_email/i.test(href) ? href : appendParams(href, toThriveCartParams(id));
                            return;
                        }
                    }
                }
            }).observe(document.documentElement, { childList: true, subtree: true });
        }
    } catch (err) {}

    function thriveTargetToCheckout(form, id) {
        var el = form.querySelector('input[name="_back_url"]');
        var to = el ? String(el.value || '') : '';
        if (!to || !isCheckoutUrl(to)) return;
        to = to.replace(/([?&])passthrough(\[|%5B)customer_(email|name|firstname|lastname)(\]|%5D)=[^&#]*/gi, '$1').replace(/[?&]+(#|$)/, '$1').replace(/\?&+/, '?').replace(/&{2,}/g, '&');
        el.value = appendParams(to, toThriveCartParams(id));
        ccbDebug('Thrive form goes straight to the checkout: name and email added');
    }

    function kitStayInPopup(form) {
        try {
            if (!form.closest || !form.closest('.ccb-pop') || !form.hasAttribute('data-sv-form')) return;
            var kf = window.__sv_forms || [];
            for (var k = 0; k < kf.length; k++) {
                var as = kf[k] && kf[k].element === form && kf[k].settings ? kf[k].settings.after_subscribe : null;
                if (as && as.action === 'redirect') {
                    as.action = 'message';
                    ccbDebug('Kit form in a pop-up: shows its message, the pop-up sends the buyer on');
                }
            }
        } catch (e) {}
    }

    function capture(form) {
        if (!form || !form.querySelector) return;
        kitStayInPopup(form);
        var adapter = adapterFor(form);
        var id = adapter.read(form);
        ccbDebug('form submitted, adapter: ' + adapter.id + (id && id.email ? ', details read' : ', no email found'));
        if (!id || !id.email || id.email.indexOf('@') === -1) return;
        // Same person as we already know (same email): keep the parts of their name
        // this form does not ask for (Kit forms usually ask for a first name only).
        if (!isEmpty(current) && current.email && current.email.toLowerCase() === id.email.toLowerCase()) {
            id = normalise({ email: id.email, first: id.first || current.first, last: id.last || current.last });
        }
        saveToSession(id);
        if (opensNewTab(form)) saveHandoff(id);
        current = id;
        if (adapter.id === 'thrive') thriveTargetToCheckout(form, id);
        tcPending = { id: id, until: Date.now() + 30000 };
        redirectFieldsToCheckout(form, id);
        if (adapter.id === 'thrive' && !silentBusy) {
            thriveWatchRefusal(form, function () { thriveCarryOn(form); });
        }
        if (adapter.id === 'elementor' && !silentBusy) {
            elementorWatchRefusal(form, function () { elementorCarryOn(form); });
        }
        if (linksOn) {
            injectAll(document, id);
            observe();
        }
    }

    document.addEventListener('submit', function (e) { capture(e.target); }, true);
    // Backup: some form scripts handle the button click without a submit event, and some
    // builders use no <form> tag at all: then read the block around the button.
    document.addEventListener('click', function (e) {
        var btn = e.target && e.target.closest ? e.target.closest('button, input[type="submit"], input[type="button"], input[type="image"], [role="button"], a') : null;
        if (!btn) return;
        if (btn.form) { capture(btn.form); return; }
        if (btn.tagName === 'A' && !/button|btn|submit/i.test(btn.className || '')) return;
        var el = btn.parentElement;
        for (var up = 0; el && el !== document.body && up < 8; up++, el = el.parentElement) {
            if (el.tagName === 'FORM') { capture(el); return; }
            var em = emailField(el);
            if (em) {
                // No <form> tag: read the block. A form whose own button this is (Thrive Leads and
                // Thrive Architect send by AJAX from a link, with no submit event): read that form.
                if (!em.form) capture(el);
                else if (em.form.contains(btn)) capture(em.form);
                return;
            }
        }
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
     * - Thrive Leads 2-step lightbox / ThriveBox / pop-up opened "On Click"
     *   (TL_Front.open_lightbox; TL_Front.open_two_step_lightbox in older Thrive Leads)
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

    /* Thrive sends its forms with jQuery. A reply holding an error message means the email
       tool's server refused the sign-up (a dead API connection, for example), so sending the
       same form again would fail the same way. Marks the form; calls onRefused if given. */
    function thriveWatchRefusal(form, onRefused) {
        var $ = window.jQuery;
        if (!$ || !form || !form.setAttribute) return;
        form.removeAttribute('data-cpccb-refused');
        var done = false;
        var handler = function (e, xhr) {
            if (done) return;
            var text = '';
            try { text = xhr && typeof xhr.responseText === 'string' ? xhr.responseText : ''; } catch (err) {}
            if (!text || text.indexOf('error_message') === -1) return;
            var msg = null;
            try { msg = JSON.parse(text).error_message; } catch (err) { return; }
            var has = typeof msg === 'string' ? !!msg.trim() : !!(msg && (msg.length || (typeof msg === 'object' && Object.keys(msg).length)));
            if (!has) return;
            done = true;
            form.setAttribute('data-cpccb-refused', '1');
            ccbDebug('the email tool refused the sign-up: ' + String(typeof msg === 'string' ? msg : (msg[0] || '')).slice(0, 160));
            if (onRefused) onRefused();
        };
        try { $(document).on('ajaxComplete', handler); } catch (e) { return; }
        setTimeout(function () { try { $(document).off('ajaxComplete', handler); } catch (e) {} }, (parseInt(cfg.silent_timeout, 10) || 12000) + 3000);
    }

    /* Where a refused Thrive form would have sent the visitor: on there, with their details,
       when it is a checkout we pre-fill. The sale matters more than the list. True if sent on. */
    function thriveCarryOn(form) {
        var to = silentHidden(form, '_back_url');
        if (!to || isEmpty(current) || !silentIsCheckout(to)) return false;
        to = isCheckoutUrl(to) ? appendParams(to, toThriveCartParams(current)) : appendParams(to, toCpccbParams(current));
        ccbDebug('the email tool refused the sign-up: going on to the checkout');
        window.location.href = to;
        return true;
    }

    /* Elementor sends its forms with jQuery. A reply with success:false whose errors name none
       of the form's own fields (Akismet, an email-tool action that failed) means the server
       refused the sign-up; errors on a field (a mistyped email) are for the visitor to fix. */
    function elementorWatchRefusal(form, onRefused) {
        var $ = window.jQuery;
        if (!$ || !form || !form.setAttribute) return;
        form.removeAttribute('data-cpccb-refused');
        var idEl = form.querySelector('input[name="form_id"]');
        var formId = idEl ? String(idEl.value || '') : '';
        var fields = {};
        var ins = form.querySelectorAll('[name^="form_fields["]');
        for (var i = 0; i < ins.length; i++) {
            var m = String(ins[i].getAttribute('name') || '').match(/^form_fields\[([^\]]+)\]/);
            if (m) fields[m[1]] = true;
        }
        var done = false;
        var handler = function (e, xhr, opts) {
            if (done) return;
            var sent = opts && opts.data;
            try {
                var fid = sent && typeof sent.get === 'function' ? sent.get('form_id') : (String(sent || '').match(/(?:^|&)form_id=([^&]*)/) || [])[1];
                if (formId && fid && String(fid) !== formId) return;
            } catch (err) {}
            var j = null;
            try { j = JSON.parse(xhr && typeof xhr.responseText === 'string' ? xhr.responseText : ''); } catch (err) { return; }
            if (!j || j.success !== false || !j.data) return;
            var errs = j.data.errors && typeof j.data.errors === 'object' ? j.data.errors : {};
            for (var k in errs) { if (Object.prototype.hasOwnProperty.call(errs, k) && fields[k]) return; }
            done = true;
            form.setAttribute('data-cpccb-refused', '1');
            ccbDebug('the form refused the sign-up: ' + String(j.data.message || '').replace(/<[^>]*>/g, ' ').slice(0, 160));
            if (onRefused) onRefused();
        };
        try { $(document).on('ajaxComplete', handler); } catch (e) { return; }
        setTimeout(function () { try { $(document).off('ajaxComplete', handler); } catch (e) {} }, (parseInt(cfg.silent_timeout, 10) || 12000) + 3000);
    }

    /* Where a refused Elementor form would have sent the visitor: on there, with their
       details, when it is a checkout we pre-fill. True if sent on. */
    function elementorCarryOn(form) {
        var to = form.getAttribute('data-cpccb-redirect') || '';
        if (!to || isEmpty(current) || !silentIsCheckout(to)) return false;
        to = isCheckoutUrl(to) ? appendParams(to, toThriveCartParams(current)) : appendParams(to, toCpccbParams(current));
        ccbDebug('the form refused the sign-up: going on to the checkout');
        window.location.href = to;
        return true;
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

    /* ------------------------------------------------------------------
     * Kit form settings (what happens after subscribing).
     * Older Kit forms keep them on the page, in the form's data-options attribute.
     * Kit's current forms (data-version="5") do not: they keep them in the form's
     * own script, https://<account>.kit.com/<form uid>/index.js, as
     *   var data = {"version":"5","settings":{"after_subscribe":{...}}}
     * For those we read the script once, in the background, for a visitor we already
     * know, so the answer is ready before they click Buy. Until it is (or if it cannot
     * be read) the form is treated as unknown and the pop-up is shown as normal.
     * ------------------------------------------------------------------ */
    var kitSettings = {};       // form uid -> {settings: {after_subscribe: {...}}}, or false if it could not be read
    var kitSettingsAsked = {};  // form uid -> true once a lookup has started

    function kitFormOptions(form) {
        var raw = form.getAttribute('data-options');
        if (raw) {
            try { return JSON.parse(raw); } catch (e) { return null; }
        }
        var uid = form.getAttribute('data-uid');
        return (uid && kitSettings[uid]) ? kitSettings[uid] : null;
    }

    /* The address of a Kit form's own script: the embed tag if it is still on the page,
       otherwise the browser's record of what it loaded (Kit's script can replace its own tag). */
    function kitScriptUrl(uid) {
        var tag = document.querySelector('script[data-uid="' + uid + '"][src]');
        if (tag && tag.src) return tag.src;
        try {
            var entries = window.performance && performance.getEntriesByType ? performance.getEntriesByType('resource') : [];
            for (var i = 0; i < entries.length; i++) {
                var a = document.createElement('a');
                a.href = entries[i].name;
                if (a.pathname.replace(/\/$/, '') === '/' + uid + '/index.js') return entries[i].name;
            }
        } catch (e) {}
        return '';
    }

    /* Pull the after_subscribe settings out of a Kit form script. Reads the JSON object
       that follows "after_subscribe", allowing for braces and quotes inside its strings. */
    function kitParseSettings(js) {
        var key = js.indexOf('"after_subscribe"');
        if (key < 0) return null;
        var start = js.indexOf('{', key);
        if (start < 0) return null;
        var depth = 0, inString = false, escaped = false;
        for (var i = start; i < js.length; i++) {
            var c = js.charAt(i);
            if (inString) {
                if (escaped) escaped = false;
                else if (c === '\\') escaped = true;
                else if (c === '"') inString = false;
                continue;
            }
            if (c === '"') inString = true;
            else if (c === '{') depth++;
            else if (c === '}') {
                depth--;
                if (depth === 0) {
                    try {
                        var after = JSON.parse(js.slice(start, i + 1));
                        return (after && typeof after === 'object') ? { settings: { after_subscribe: after } } : null;
                    } catch (e) { return null; }
                }
            }
        }
        return null;
    }

    function kitLoadSettings(uid, done) {
        if (!uid || !/^[\w-]+$/.test(uid) || kitSettingsAsked[uid] || !window.fetch) return;
        var url = kitScriptUrl(uid);
        if (!url) return; // Kit has not loaded it yet: we try again shortly
        kitSettingsAsked[uid] = true;
        try {
            window.fetch(url, { credentials: 'omit' })
                .then(function (r) { return r.ok ? r.text() : ''; })
                .then(function (js) {
                    var options = js ? kitParseSettings(js) : null;
                    kitSettings[uid] = options || false;
                    if (options && done) done(options);
                })
                .catch(function () { kitSettings[uid] = false; });
        } catch (e) {
            kitSettings[uid] = false;
        }
    }

    /* Read the settings of every Kit form on the page that does not carry them itself,
       and of every Kit form a Buy button opens. Only for a visitor we already know. */
    function kitPrefetch() {
        if (!silentOn || isEmpty(current)) return;
        var uids = {};
        var forms = document.querySelectorAll('form[data-uid]');
        for (var f = 0; f < forms.length; f++) {
            if (isKitForm(forms[f]) && !forms[f].getAttribute('data-options')) uids[forms[f].getAttribute('data-uid')] = true;
        }
        var toggles = document.querySelectorAll('[data-formkit-toggle], [data-sv-toggle]');
        for (var t = 0; t < toggles.length; t++) {
            var u = toggles[t].getAttribute('data-formkit-toggle') || toggles[t].getAttribute('data-sv-toggle');
            var known = document.querySelector('form[data-uid="' + u + '"]');
            if (u && /^[\w-]+$/.test(u) && !(known && known.getAttribute('data-options'))) uids[u] = true;
        }
        Object.keys(uids).forEach(function (uid) {
            // Once read, check where the form sends people (an embedded checkout page, for example).
            kitLoadSettings(uid, function () { silentCheckTargets(); });
        });
    }

    /* A Kit modal form, if it is one we may submit for the visitor. */
    function silentKitForm(form) {
        if (!form || !isKitForm(form)) return null;
        var options = kitFormOptions(form);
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
        // Where each pop-up opt-in form sends people: Thrive forms keep it in _back_url; Kit forms in
        // data-options (older forms) or in their own script (version 5, read by kitPrefetch).
        var targets = [];
        var thriveForms = document.querySelectorAll('.thrv_lead_generation form');
        for (var t = 0; t < thriveForms.length; t++) targets.push(silentHidden(thriveForms[t], '_back_url'));
        var kitForms = document.querySelectorAll('form[data-format="modal"][data-uid]');
        for (var k = 0; k < kitForms.length; k++) {
            var o = kitFormOptions(kitForms[k]);
            targets.push(o && o.settings && o.settings.after_subscribe ? o.settings.after_subscribe.redirect_url : '');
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
        var emailEl = emailField(form);
        if (!emailEl || String(emailEl.value).indexOf('@') < 1) return false;
        var inputs = form.querySelectorAll('input');
        for (var i = 0; i < inputs.length; i++) {
            var type = (inputs[i].getAttribute('type') || 'text').toLowerCase();
            if (type === 'hidden' || type === 'submit' || type === 'button') continue;
            if (isTrap(inputs[i], form)) continue; // a hidden bot-trap box stays empty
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
    function silentRun(openPopup, form, kind, pop) {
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
        // The tool's adapter says whether the tool refused the form, or now needs the visitor.
        var adapter = adapterById(kind);
        var run = { pop: pop, giveUp: giveUp, settled: function () { return settled; } };
        function rejected() { return adapter.rejected(form); }
        function needsVisitor() { return adapter.needsVisitor(form); }
        function refused() { return typeof adapter.refused === 'function' && adapter.refused(form); }
        // Refused outright by the tool: showing the form again would fail the same way.
        function carryOn() {
            if (settled) return;
            var sent = kind === 'thrive' ? thriveCarryOn(form) : (kind === 'elementor' ? elementorCarryOn(form) : false);
            if (!sent) { giveUp(); return; }
            settled = true;
            stopWatching();
        }
        ccbDebug('Silent opt-in started, adapter: ' + adapter.id);

        window.addEventListener('beforeunload', leaving);
        window.addEventListener('pagehide', leaving);
        timer = setTimeout(giveUp, silentTimeout);
        watch = setInterval(function () { if (refused()) carryOn(); else if (rejected() || needsVisitor()) giveUp(); }, 200);

        silentShowWait();
        try {
            adapter.submit(form, run);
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

    /* 2. Thrive Leads 2-step lightbox (ThriveBox) and pop-up with the "On Click" display rule.
          Older Thrive Leads opens a ThriveBox with TL_Front.open_two_step_lightbox(lightbox, clickEvent).
          Thrive Leads 11.3 opens both through TL_Front.open_lightbox(lightbox, event), and keeps
          open_two_step_lightbox only as another name for it. So both names are wrapped. */
    function silentWrapLeads() {
        var tl = window.TL_Front;
        if (!tl) return;
        silentWrapLeadsFn(tl, 'open_lightbox');
        silentWrapLeadsFn(tl, 'open_two_step_lightbox');
    }

    function silentWrapLeadsFn(tl, name) {
        if (typeof tl[name] !== 'function' || tl[name].cpccbSilent) return;
        var original = tl[name];
        var wrapped = function (target, ev) {
            var self = this, args = arguments;
            var stop = function () {
                try { if (ev && ev.preventDefault) { ev.preventDefault(); ev.stopPropagation(); } } catch (e) {}
            };
            try {
                // Only for a box the visitor has just clicked to open (never an exit-intent or timed one).
                // Never a box that Thrive is only switching to another state of, or one opened by
                // an event that is not a click (scroll, timer, exit intent).
                var clicked = !(ev && ev.tve_trigger === 'exit') && (Date.now() - silentClickAt) < 2000;
                if (window.tve_lb_switch_state) clicked = false;
                if (ev && ev.type && !/^(click|mouseup|touchend|pointerup)$/.test(ev.type)) clicked = false;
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
        tl[name] = wrapped;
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
        var kitEl = document.querySelector('form[data-uid="' + uid + '"]');
        var form = silentKitForm(kitEl);
        if (!form && kitEl && !kitEl.getAttribute('data-options')) kitLoadSettings(uid); // Kit v5, not read yet: ready next time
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
            installOpeners();
            if (el) {
                for (var a = 0; a < ADAPTERS.length; a++) {
                    if (ADAPTERS[a].onClick) ADAPTERS[a].onClick(e, el);
                }
            }
        }, true);
        var silentWrapAll = function () { installOpeners(); };
        silentWrapAll();
        document.addEventListener('DOMContentLoaded', silentWrapAll);
        window.addEventListener('load', silentWrapAll);
        // Once the page has settled, find out which of the pop-up forms lead to an embedded checkout.
        var silentLookups = function () {
            setTimeout(silentCheckTargets, 300);
            setTimeout(kitPrefetch, 1500);  // Kit adds its forms a moment after the page loads
            setTimeout(kitPrefetch, 4000);
        };
        if (document.readyState === 'complete') {
            silentLookups();
        } else {
            window.addEventListener('load', silentLookups);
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
     * "Buy" Button Pop-ups (Cart Conversion Boost's own pop-up).
     *
     * A Buy button linked to #ccb-popup-1 opens pop-up 1, which holds the seller's
     * embedded opt-in form. The form's code waits in a <template> until the page has
     * loaded (or the Buy button comes into view), so it never slows the first view.
     * When the form reports success, the buyer is sent to the product's Cart
     * Conversion Boost URL. A visitor we already know skips the pop-up (silent opt-in).
     * ------------------------------------------------------------------ */
    var ccbActivated = {};      // pop-up id -> true once its form code has run, or a list of callbacks while it runs
    var ccbOpenPop = null;
    var ccbLastFocus = null;
    var ccbGoing = false;
    var ccbWatches = {};

    /* ------------------------------------------------------------------
     * GetResponse. Its current forms ("Embedded in a page" forms and its pop-ups)
     * are sealed inside the page (a closed shadow root), so no other script can
     * read or fill them. Cart Conversion Boost reads the sign-up GetResponse
     * sends instead (the visitor's name and email), and the form settings
     * GetResponse loads (so Silent opt-in can send a known visitor's sign-up
     * itself, for a form that only asks for a name and email).
     * ------------------------------------------------------------------ */
    var GR_SIGNUP = /^https:\/\/([^\/?#]+\.)?getresponse\.com\/api\/popups\/([0-9a-f-]{36})\/contacts\/?(\?|$)/i;
    var GR_SETTINGS = /^https:\/\/([^\/?#]+\.)?getresponse\.com\/v2\/popup\/\d+\/([0-9a-f-]{36})\/?(\?|$)/i;
    var grForms = {};       // form id -> what Silent opt-in needs, or false (the form asks for more)
    var grFetch = window.fetch ? window.fetch.bind(window) : null;

    /* Did GetResponse take the sign-up? "Contact already exists" (code 1008) counts: they are on the list. */
    function grAccepted(r) {
        if (!r) return Promise.resolve(false);
        if (r.ok) return Promise.resolve(true);
        if (r.status !== 400) return Promise.resolve(false);
        return r.clone().text().then(function (t) { return /"code"\s*:\s*1008\b/.test(t); }, function () { return false; });
    }

    function grSettings(formUuid, url, data) {
        try {
            var c = typeof data.content === 'string' ? JSON.parse(data.content) : data.content;
            var page = c && c.pages && c.pages[0];
            var form = null;
            var find = function (o, depth) {
                if (form || !o || typeof o !== 'object' || depth > 40) return;
                if (o.type === 'wb-form' && o.properties) { form = o; return; }
                for (var k in o) if (Object.prototype.hasOwnProperty.call(o, k)) find(o[k], depth + 1);
            };
            find(page, 0);
            if (!page || !page.uuid || !form) { grForms[formUuid] = false; return; }
            var p = form.properties;
            var names = (p.fieldsIds || []).map(function (f) {
                var d = p.fieldsById && p.fieldsById[f];
                return d ? String(d.name || '') : '';
            });
            var simple = names.indexOf('email') !== -1 &&
                names.every(function (n) { return n === 'email' || n === 'name'; }) &&
                !p.isRecaptchaEnabled && !p.areGDPRSEnabled && !(p.gdprFieldsIds && p.gdprFieldsIds.length) &&
                !(p.trackingConsent && p.trackingConsent.isEnabled) &&
                (p.autoresponderDay === null || p.autoresponderDay === undefined) &&
                /^\d+$/.test(String(p.subscriptionListId || ''));
            grForms[formUuid] = simple ? {
                url: url.replace(/\/v2\/popup\/.*$/, '/api/popups/' + formUuid + '/contacts'),
                pageId: String(page.uuid),
                formId: String(form.id),
                campaignId: parseInt(p.subscriptionListId, 10),
                doubleOptIn: !!p.doubleOptIn,
                isContactUpdateEnabled: !!p.isContactUpdateEnabled,
                name: names.indexOf('name') !== -1
            } : false;
        } catch (e) {}
    }

    /* GetResponse loaded a form's settings before this script started: fetch them again (once). */
    var grLooked = {};
    function grLookup(formUuid) {
        if (grLooked[formUuid] || !grFetch || !window.performance || !performance.getEntriesByType) return;
        grLooked[formUuid] = true;
        try {
            var all = performance.getEntriesByType('resource');
            for (var i = all.length - 1; i >= 0; i--) {
                var m = String(all[i].name || '').match(GR_SETTINGS);
                if (m && m[2].toLowerCase() === formUuid) {
                    var url = all[i].name;
                    grFetch(url).then(function (r) { return r.ok ? r.json() : null; })
                        .then(function (d) { if (d) grSettings(formUuid, url, d); }, function () {});
                    return;
                }
            }
        } catch (e) {}
    }

    /* The GetResponse form in a pop-up (its form id), if there is one. */
    function grFormIn(pop) {
        var el = pop && pop.querySelector('.ccb-pop__form getresponse-form[form-id]');
        return el ? String(el.getAttribute('form-id')).toLowerCase() : '';
    }

    /* A visitor signed up through a GetResponse form: remember them, and from a pop-up go on to the checkout. */
    function grSignedUp(formUuid, body) {
        var id = normalise({ full: String(body.name || ''), email: String(body.email || '') });
        if (!id.email || id.email.indexOf('@') < 1) return;
        if (!id.full && !isEmpty(current) && current.email && current.email.toLowerCase() === id.email.toLowerCase()) {
            id = normalise({ email: id.email, first: current.first, last: current.last });
        }
        saveToSession(id);
        current = id;
        if (linksOn) {
            injectAll(document, id);
            observe();
        }
        var pop = ccbOpenPop;
        if (pop && grFormIn(pop) && !silentBusy) ccbGo(pop);
    }

    if (grFetch) {
        window.fetch = function (input, init) {
            var url = '';
            try { url = String(input && input.url ? input.url : input); } catch (e) {}
            var res = grFetch.apply(window, arguments);
            try {
                var sign = url.match(GR_SIGNUP);
                var conf = sign ? null : url.match(GR_SETTINGS);
                if (sign) {
                    var body = null;
                    try { body = JSON.parse(init && typeof init.body === 'string' ? init.body : ''); } catch (e2) {}
                    if (body && body.email) {
                        res.then(grAccepted).then(function (ok) { if (ok) grSignedUp(sign[2].toLowerCase(), body); }, function () {});
                    }
                } else if (conf) {
                    res.then(function (r) {
                        if (r && r.ok) r.clone().json().then(function (d) { grSettings(conf[2].toLowerCase(), url, d); }, function () {});
                    }, function () {});
                }
            } catch (e3) {}
            return res;
        };
    }

    /* Silent opt-in with a GetResponse form: send the known visitor's sign-up the way the form
       would. True if it started; on any problem the pop-up opens as normal. */
    function grSilent(pop, formUuid) {
        var s = grForms[formUuid];
        if (!s || !grFetch || silentBusy || !silentReady()) return false;
        if (s.name && !current.full) return false; // the form asks for a name we don't have
        var body = {
            email: current.email,
            customFields: [],
            consents: [],
            pageId: s.pageId,
            formId: s.formId,
            campaignId: s.campaignId,
            doubleOptIn: s.doubleOptIn,
            isContactUpdateEnabled: s.isContactUpdateEnabled
        };
        if (s.name) body = Object.assign({ name: current.full }, body);
        silentBusy = true;
        silentShowWait();
        var settled = false;
        var giveUp = function () {
            if (settled) return;
            settled = true;
            silentBusy = false;
            silentGaveUp = true;
            if (silentRestore) silentRestore();
            ccbOpen(pop);
        };
        var timer = setTimeout(giveUp, silentTimeout);
        grFetch(s.url, {
            method: 'PUT',
            credentials: 'include',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(body)
        }).then(grAccepted).then(function (ok) {
            if (settled) return;
            if (!ok) { clearTimeout(timer); giveUp(); return; }
            settled = true;
            clearTimeout(timer);
            ccbGo(pop);
        }, function () { clearTimeout(timer); giveUp(); });
        return true;
    }

    function ccbPop(id) { return id ? document.getElementById('ccb-popup-' + id) : null; }

    /* host/path of an address, the way pop-ups match links (no query, no trailing slash). */
    function ccbAttachKey(href) {
        try {
            var a = document.createElement('a');
            a.href = href;
            return a.hostname.toLowerCase() + '/' + a.pathname.replace(/^\/+|\/+$/g, '');
        } catch (e) { return ''; }
    }

    /* Drop any name and email already added to a checkout address, so the details from the
       sign-up that just happened are the ones that go. */
    function ccbStripDetails(url) {
        return String(url || '').replace(/([?&])passthrough(\[|%5B)customer_(email|name|firstname|lastname)(\]|%5D)=[^&#]*/gi, '$1').replace(/[?&]+(#|$)/, '$1').replace(/\?&+/, '?').replace(/&{2,}/g, '&');
    }

    /* Where a pop-up sends the buyer, with their details: a checkout on another website gets
       ThriveCart's fields, a Cart Conversion Boost URL on this site gets ours. */
    function ccbWithDetails(url) {
        if (isEmpty(current)) return url;
        var a = document.createElement('a');
        a.href = url;
        if (a.hostname && a.hostname.toLowerCase() !== window.location.hostname.toLowerCase()) {
            return appendParams(ccbStripDetails(url), toThriveCartParams(current));
        }
        return appendParams(url, toCpccbParams(current));
    }

    /* A link to a checkout page that a pop-up is set to open on. The pop-up remembers the
       link, so the buyer goes on to exactly that page after signing up. */
    function ccbAttachedId(el) {
        var a = el && el.closest ? el.closest('a[href]') : null;
        if (!a || safeClosest(a, '.ccb-pop')) return 0;
        var href = a.getAttribute('href') || '';
        if (!/^(https?:)?\/\//i.test(href)) return 0;
        var key = ccbAttachKey(a.href);
        var pops = document.querySelectorAll('.ccb-pop[data-ccb-attach]');
        for (var i = 0; i < pops.length; i++) {
            if (pops[i].getAttribute('data-ccb-attach') === key) {
                pops[i].setAttribute('data-ccb-url', a.href);
                return parseInt(pops[i].getAttribute('data-ccb-popup'), 10) || 0;
            }
        }
        return 0;
    }

    function ccbLinkId(el) {
        var a = el && el.closest ? el.closest('a[href*="#ccb-popup-"]') : null;
        if (!a) return ccbAttachedId(el);
        var m = (a.getAttribute('href') || '').match(/#ccb-popup-(\d+)/);
        return m ? parseInt(m[1], 10) : 0;
    }

    function ccbScriptKey(src) {
        try {
            var a = document.createElement('a');
            a.href = src;
            return a.hostname.toLowerCase() + a.pathname;
        } catch (e) {
            return src;
        }
    }

    /* A header snippet the site already loads (for example GetResponse Web Connect added by
       another plugin, or a second pop-up with the same tool): don't load it twice. */
    function ccbAlreadyLoaded(s) {
        if (s.src) {
            var key = ccbScriptKey(s.src);
            var all = document.querySelectorAll('script[src]');
            for (var i = 0; i < all.length; i++) {
                if (ccbScriptKey(all[i].src) === key) return true;
            }
            return false;
        }
        var t = s.text || s.textContent || '';
        if (/assets\.flodesk\.com/.test(t) && /FlodeskObject/.test(t) && window.FlodeskObject) return true;
        if (/assets\.mailerlite\.com\/js\/universal\.js/.test(t) && typeof window.ml === 'function') return true;
        return false;
    }

    /* MailerLite's script was already on the page before the pop-up's form went in, so it has not
       drawn the form. Ask it to, using its own loader. Only for empty MailerLite form boxes. */
    function ccbMailerLiteLate(box, account) {
        var ml = window.ml;
        if (!box || typeof ml !== 'function' || !ml.fn || !ml.fn.jsonpRequest || typeof ml.fn.jsonpRequest.make !== 'function') return;
        var acct = account;
        if (!acct) {
            try { acct = typeof ml.fn.account_id === 'function' ? ml.fn.account_id() : ml.fn.account_id; } catch (e) { acct = ''; }
        }
        if (!acct) return;
        var divs = box.querySelectorAll('.ml-embedded[data-form]');
        for (var i = 0; i < divs.length; i++) {
            var slug = divs[i].getAttribute('data-form');
            if (!slug || divs[i].children.length) continue;
            try { ml.fn.jsonpRequest.make('/jsonp/' + acct + '/forms/' + slug, 'renderEmbeddedForm'); ccbDebug('MailerLite form drawn in the pop-up (its script was already on the page)'); } catch (e) {}
        }
    }

    /* Keep other pop-up tools quiet for the rest of this page view once ours has opened. */
    var ccbQuiet = false;
    function ccbQuietOthers() {
        if (ccbQuiet) return;
        ccbQuiet = true;
        var root = document.documentElement;
        root.classList.add('ccb-pop-seen');
        try {
            var st = document.createElement('style');
            st.id = 'ccb-quiet-others';
            st.textContent = 'html.ccb-pop-seen .hustle-ui.hustle-popup,html.ccb-pop-seen .hustle-ui.hustle-slidein,'
                + 'html.ccb-pop-seen .pum-overlay,html.ccb-pop-seen .om-holder,html.ccb-pop-seen .om-popup'
                + '{display:none!important;visibility:hidden!important}';
            (document.head || root).appendChild(st);
        } catch (e) {}
        // Hidden pop-ups must not leave the page unable to scroll.
        var unlock = function () {
            var els = [root, document.body];
            for (var i = 0; i < els.length; i++) {
                // Only touch the class list when there is something to remove: writing it
                // again would fire the observer below and loop.
                if (els[i] && els[i].classList) {
                    if (els[i].classList.contains('hustle-no-scroll')) els[i].classList.remove('hustle-no-scroll');
                    if (els[i].classList.contains('hustle-scroll-forbidden')) els[i].classList.remove('hustle-scroll-forbidden');
                }
            }
        };
        unlock();
        if (window.MutationObserver) {
            try {
                var mo = new MutationObserver(unlock);
                mo.observe(root, { attributes: true, attributeFilter: ['class'] });
                if (document.body) mo.observe(document.body, { attributes: true, attributeFilter: ['class'] });
            } catch (e) {}
        }
    }

    /* Put the form's code into the pop-up and run its scripts, in order. */
    function ccbActivate(pop, done) {
        if (!pop) return;
        var id = pop.getAttribute('data-ccb-popup');
        var state = ccbActivated[id];
        if (state === true) { if (done) done(); return; }
        if (state) { if (done) state.push(done); return; }
        var box = pop.querySelector('.ccb-pop__form');
        var tpl = pop.querySelector('template.ccb-pop__code');
        if (!box || !tpl || box.getAttribute('data-ccb-ready')) {
            ccbActivated[id] = true;
            if (done) done();
            return;
        }
        var waiting = ccbActivated[id] = done ? [done] : [];
        var frag;
        if (tpl.content) {
            frag = tpl.content.cloneNode(true);
        } else {
            frag = document.createDocumentFragment();
            var tmp = document.createElement('div');
            tmp.innerHTML = tpl.innerHTML;
            while (tmp.firstChild) frag.appendChild(tmp.firstChild);
        }
        var found = frag.querySelectorAll('script');
        var list = [];
        for (var i = 0; i < found.length; i++) {
            var ph = document.createComment('ccb');
            found[i].parentNode.replaceChild(ph, found[i]);
            list.push({ old: found[i], ph: ph });
        }
        box.appendChild(frag);
        box.setAttribute('data-ccb-ready', '1');
        if (tpl.parentNode) tpl.parentNode.removeChild(tpl);

        var n = 0;
        var mlLate = false, mlAccount = '';
        var finish = function () {
            if (mlLate) {
                setTimeout(function () { ccbMailerLiteLate(box, mlAccount); }, 300);
                setTimeout(function () { ccbReveal(pop); }, 2500);
            }
            ccbActivated[id] = true;
            ccbReveal(pop);
            setTimeout(function () { ccbReveal(pop); }, 400);
            for (var w = 0; w < waiting.length; w++) {
                try { waiting[w](); } catch (e) {}
            }
        };
        var next = function () {
            if (n >= list.length) { finish(); return; }
            var item = list[n++];
            var old = item.old;
            var parent = item.ph.parentNode;
            var skip = ccbAlreadyLoaded(old) || (old.hasAttribute('nomodule') && ('noModule' in document.createElement('script')));
            if (skip && !old.src) {
                var mlText = old.text || old.textContent || '';
                if (/assets\.mailerlite\.com\/js\/universal\.js/.test(mlText)) {
                    mlLate = true;
                    var mlm = mlText.match(/ml\(\s*['"]account['"]\s*,\s*['"]?(\d+)/);
                    if (mlm) mlAccount = mlm[1];
                }
            }
            if (skip) {
                if (parent) parent.removeChild(item.ph);
                next();
                return;
            }
            var s = document.createElement('script');
            for (var a = 0; a < old.attributes.length; a++) {
                s.setAttribute(old.attributes[a].name, old.attributes[a].value);
            }
            if (old.src) {
                var moved = false;
                var go = function () {
                    if (moved) return;
                    moved = true;
                    s.onload = s.onerror = null;
                    next();
                };
                s.async = false;
                s.onload = go;
                s.onerror = go;
                setTimeout(go, 6000); // a slow script never holds the pop-up up for long
                if (parent) parent.replaceChild(s, item.ph); else box.appendChild(s);
            } else {
                s.text = old.text || old.textContent || '';
                if (parent) parent.replaceChild(s, item.ph); else box.appendChild(s);
                next();
            }
        };
        next();
    }

    /* Load each pop-up's form after the page, or sooner when its Buy button comes into view. */
    function ccbSchedule() {
        var pops = document.querySelectorAll('.ccb-pop[data-ccb-popup]');
        if (!pops.length) return;
        var all = function () {
            for (var i = 0; i < pops.length; i++) ccbActivate(pops[i]);
        };
        var later = function () {
            if (window.requestIdleCallback) window.requestIdleCallback(all, { timeout: 2500 });
            else setTimeout(all, 1200);
            if ('IntersectionObserver' in window) {
                var io = new IntersectionObserver(function (entries) {
                    entries.forEach(function (en) {
                        if (en.isIntersecting) {
                            ccbActivate(ccbPop(ccbLinkId(en.target)));
                            io.unobserve(en.target);
                        }
                    });
                });
                var links = document.querySelectorAll('a[href*="#ccb-popup-"]');
                for (var l = 0; l < links.length; l++) io.observe(links[l]);
            }
        };
        if (document.readyState === 'complete') later();
        else window.addEventListener('load', later);
    }

    /* Some email tools (BirdSend) keep their form hidden until their own script shows it, and
       that script only looks once, as the page loads. A pop-up's form arrives later, so it would
       stay hidden. If the pop-up has no email box showing, show the one the tool hid. */
    var CCB_STOCK = /^(newsletter|(the |our )?newsletter sign ?-?up|sign ?-?up( (for|to) (news|our newsletter|the newsletter|updates)[^]{0,60})?|subscribe( (to|for) (our |the )?(newsletter|updates|news)[^]{0,40})?|join (our|the|my) (newsletter|mailing list|list)[^]{0,40}|stay (up to date|in the loop|updated)[^]{0,40}|get (our |the )?(latest )?(news|updates)[^]{0,40}|signup for news and special offers)[.!:]?$/i;
    function ccbHideStock(box) {
        if (!box) return;
        var els = box.querySelectorAll('h1, h2, h3, h4, h5, h6, p, strong, span, div, legend');
        for (var i = 0; i < els.length; i++) {
            var el = els[i];
            if (el.getAttribute('data-ccb-stock')) continue;
            if (el.querySelector('input, select, textarea, button, a, img, label, form')) continue;
            if (safeClosest(el, 'label, button, a, .ccb-pop__skip')) continue;
            var t = String(el.textContent || '').replace(/\s+/g, ' ').trim();
            if (!t || t.length > 90 || !CCB_STOCK.test(t)) continue;
            el.setAttribute('data-ccb-stock', '1');
            el.style.setProperty('display', 'none', 'important');
        }
    }

    function ccbReveal(pop) {
        var box = pop && pop.querySelector('.ccb-pop__form');
        if (!box) return;
        ccbHideStock(box);
        if (!box.getAttribute('data-ccb-stock-watch') && window.MutationObserver) {
            box.setAttribute('data-ccb-stock-watch', '1');
            try {
                var smo = new MutationObserver(function () { ccbHideStock(box); });
                smo.observe(box, { childList: true, subtree: true, characterData: true });
                setTimeout(function () { smo.disconnect(); }, 30000);
            } catch (e) {}
        }
        var all = box.querySelectorAll('input[type="email"], input[name="email" i]');
        for (var i = 0; i < all.length; i++) if (isShown(all[i])) return;
        var em = box.querySelector('input[type="email"]') || box.querySelector('input[name="email" i]');
        if (!em || safeClosest(em, TRAP)) return;
        for (var el = em.parentElement; el && el !== box; el = el.parentElement) {
            if (el.style && el.style.display === 'none') el.style.removeProperty('display');
        }
    }

    /* Is there a form to fill in showing in this (open) pop-up? */
    function ccbHasForm(pop) {
        var root = ccbFormRoot(pop);
        var em = root && emailField(root);
        return !!(em && isShown(em));
    }

    /* The pop-up opened but the email tool showed no form (some hide it from people who already
       signed up). Never leave the buyer stuck: someone we know goes straight on to the pre-filled
       checkout; anyone else gets a link to carry on. */
    function ccbNoForm(pop) {
        if (ccbOpenPop !== pop || ccbGoing) return;
        ccbReveal(pop);
        if (ccbHasForm(pop)) return;
        var box = pop.querySelector('.ccb-pop__form');
        if (box && box.querySelector('iframe, getresponse-form')) return; // a form in a frame (or GetResponse's sealed form): we can't see it, but the visitor can
        if (!isEmpty(current)) { ccbGo(pop); return; }
        var url = pop.getAttribute('data-ccb-url') || '';
        if (!box || !url || box.querySelector('.ccb-pop__skip')) return;
        var p = document.createElement('p');
        p.className = 'ccb-pop__skip';
        p.style.cssText = 'text-align:center;margin:14px 0 0';
        var a = document.createElement('a');
        a.href = url;
        a.textContent = 'Continue to checkout \u203a';
        a.style.cssText = 'font-weight:700';
        p.appendChild(a);
        box.appendChild(p);
    }

    /* The opt-in form in a pop-up: a <form> with an email box, or (for builders with no
       <form> tag) the block around the email box. */
    function ccbFormRoot(pop) {
        var box = pop && pop.querySelector('.ccb-pop__form');
        if (!box) return null;
        var forms = box.querySelectorAll('form');
        for (var i = 0; i < forms.length; i++) {
            if (!notOptin(forms[i]) && emailField(forms[i])) return forms[i];
        }
        var em = emailField(box);
        return em ? rootOf(em) : null;
    }

    function ccbOpen(pop) {
        if (!pop) return;
        ccbActivate(pop);
        if (ccbOpenPop && ccbOpenPop !== pop) ccbClose(ccbOpenPop);
        ccbLastFocus = document.activeElement;
        pop.removeAttribute('inert');
        pop.classList.add('is-open');
        document.documentElement.classList.add('ccb-pop-locked');
        ccbQuietOthers();
        ccbOpenPop = pop;
        ccbReveal(pop);
        setTimeout(function () { ccbNoForm(pop); }, 2500);
        if (cfg.optin_prefill && !isEmpty(current)) {
            setTimeout(function () { fillOptins(current); }, 50);
            setTimeout(function () { fillOptins(current); }, 700);
        }
        setTimeout(function () {
            var first = pop.querySelector('.ccb-pop__form input:not([type="hidden"]):not([disabled])');
            var target = (first && isShown(first)) ? first : pop.querySelector('.ccb-pop__close');
            try { if (target) target.focus({ preventScroll: true }); } catch (e) {}
        }, 120);
    }

    function ccbClose(pop) {
        if (!pop) return;
        pop.classList.remove('is-open');
        pop.setAttribute('inert', '');
        if (ccbOpenPop === pop) ccbOpenPop = null;
        document.documentElement.classList.remove('ccb-pop-locked');
        try { if (ccbLastFocus && ccbLastFocus.focus) ccbLastFocus.focus({ preventScroll: true }); } catch (e) {}
    }

    /* Signed up: on to the product's Cart Conversion Boost URL (pre-filled). */
    function ccbGoingNote(pop) {
        var box = pop.querySelector('.ccb-pop__box');
        if (!box || box.querySelector('.ccb-pop__going')) return;
        var kids = box.children;
        for (var i = 0; i < kids.length; i++) {
            var k = kids[i];
            if (k.classList.contains('ccb-pop__close') || k.classList.contains('ccb-pop__step') || k.classList.contains('ccb-pop__bar') || k.classList.contains('ccb-pop__headline')) continue;
            if (!k.hasAttribute('data-ccb-hid')) { k.setAttribute('data-ccb-hid', k.style.display || ''); k.style.display = 'none'; }
        }
        var p = document.createElement('p');
        p.className = 'ccb-pop__going';
        p.setAttribute('role', 'status');
        p.style.cssText = 'margin:14px 0 6px;font-size:17px;font-weight:600;text-align:center';
        p.textContent = pop.getAttribute('data-ccb-going') || silentMessage;
        box.appendChild(p);
    }

    function ccbGoingUndo(pop) {
        if (!pop) return;
        var note = pop.querySelector('.ccb-pop__going');
        if (note) note.parentNode.removeChild(note);
        var hid = pop.querySelectorAll('[data-ccb-hid]');
        for (var i = 0; i < hid.length; i++) {
            hid[i].style.display = hid[i].getAttribute('data-ccb-hid');
            hid[i].removeAttribute('data-ccb-hid');
        }
    }

    function ccbGo(pop) {
        if (ccbGoing || !pop) return;
        var url = pop.getAttribute('data-ccb-url') || '';
        if (!url) return;
        ccbGoing = true;
        ccbGoingNote(pop);
        window.location.href = ccbWithDetails(url);
    }

    /* Send adapters: how a plain HTML form in the pop-up is sent, by the email tool it posts to.
     *   hosts           the tool's form address
     *   sendMode        'in-page': the form leaves the page as normal. For tools that can ask for
     *                   a captcha before they save a sign-up (sent in the background, the captcha
     *                   is never seen and the sign-up is lost).
     *                   'hidden-frame': sent quietly in the background, then on to the checkout.
     *   redirectFields  hidden fields the tool uses for the page to show after sign-up. They are
     *                   pointed at the product's Cart Conversion Boost URL, so the tool sends the
     *                   buyer on to the pre-filled checkout without any setting to change.
     * To add a tool that shows captchas, add one entry here. Every other tool gets PLAIN_SEND. */
    var SEND_ADAPTERS = [
        { id: 'birdsend', hosts: /(^|\.)birdsend\.co$/i, sendMode: 'in-page', redirectFields: ['redirect', 'meta_redirect_onlist'] },
        { id: 'aweber', hosts: /(^|\.)aweber\.com$/i, sendMode: 'in-page', redirectFields: ['redirect', 'meta_redirect_onlist'] }
    ];
    var PLAIN_SEND = { id: 'plain', sendMode: 'hidden-frame', redirectFields: [] };

    function sendAdapterFor(hostname) {
        for (var i = 0; i < SEND_ADAPTERS.length; i++) {
            if (SEND_ADAPTERS[i].hosts.test(hostname)) return SEND_ADAPTERS[i];
        }
        return PLAIN_SEND;
    }

    /* Success signals: events a tool fires when it has accepted a sign-up.
       on: 'window' or 'document' for a browser event, 'jquery' for a jQuery event on the document. */
    var SUCCESS_SIGNALS = [
        { id: 'flodesk', on: 'window', event: 'redirectThankYou' },
        { id: 'kit', on: 'document', event: 'ckjs:submission:complete' },
        { id: 'contact-form-7', on: 'document', event: 'wpcf7mailsent' },
        { id: 'gravity-forms', on: 'jquery', event: 'gform_confirmation_loaded' },
        { id: 'fluent-forms', on: 'jquery', event: 'fluentform_submission_success' },
        { id: 'wpforms', on: 'jquery', event: 'wpformsAjaxSubmitSuccess' }
    ];
    var CCB_OK = '[class*="success" i], [id*="success" i], [class*="thank" i], [class*="confirmation" i], .formkit-alert-success, .ml-form-successBody, #success-message, .wpcf7-mail-sent-ok, .gform_confirmation_message, .ff-message-success, .wpforms-confirmation-container';
    var CCB_BAD = '[class*="error" i], [class*="invalid" i], [role="alert"], .mce_inline_error, .wpcf7-not-valid-tip, .formkit-alert-error';

    function ccbVisibleWithText(root, selector) {
        var out = [];
        var els;
        try { els = root.querySelectorAll(selector); } catch (e) {
            try { els = root.querySelectorAll(selector.replace(/ i\]/g, ']')); } catch (e2) { return out; }
        }
        for (var i = 0; i < els.length; i++) {
            if (els[i].tagName === 'FORM' || els[i].tagName === 'INPUT' || els[i].tagName === 'BUTTON') continue;
            if (isShown(els[i]) && String(els[i].textContent || '').trim()) out.push(els[i]);
        }
        return out;
    }

    /* After a pop-up's form is sent: watch for its success (then go to the checkout) or its error. */
    function ccbWatch(pop, form, onFail) {
        var id = pop.getAttribute('data-ccb-popup');
        if (ccbWatches[id]) ccbWatches[id].stop();
        var box = pop.querySelector('.ccb-pop__box') || pop;
        var okBefore = ccbVisibleWithText(box, CCB_OK);
        var badBefore = ccbVisibleWithText(box, CCB_BAD);
        var started = Date.now();
        var done = false;
        var fresh = function (now, before) {
            for (var i = 0; i < now.length; i++) {
                if (before.indexOf(now[i]) === -1) return true;
            }
            return false;
        };
        var succeed = function () {
            if (done) return;
            stop();
            ccbGo(pop);
        };
        var fail = function () {
            if (done) return;
            stop();
            if (onFail) onFail();
        };
        var onEvent = function (e) {
            var t = e && e.target;
            if (!t || t === window || t === document || (t.nodeType === 1 && box.contains(t))) succeed();
        };
        var timer = setInterval(function () {
            if (form && (!document.documentElement.contains(form) || (!isShown(form) && isShown(box)))) { succeed(); return; }
            if (fresh(ccbVisibleWithText(box, CCB_OK), okBefore)) { succeed(); return; }
            if (fresh(ccbVisibleWithText(box, CCB_BAD), badBefore)) { fail(); return; }
            if (Date.now() - started > 60000) stop();
        }, 150);
        var mo = null;
        try {
            mo = new MutationObserver(function () {
                if (!done && fresh(ccbVisibleWithText(box, CCB_OK), okBefore)) succeed();
            });
            mo.observe(box, { subtree: true, childList: true, attributes: true, characterData: true });
        } catch (e) {}
        var jq = window.jQuery;
        var signals = function (add) {
            var jqNames = [];
            for (var s = 0; s < SUCCESS_SIGNALS.length; s++) {
                var sig = SUCCESS_SIGNALS[s];
                if (sig.on === 'jquery') { jqNames.push(sig.event + '.ccb'); continue; }
                var target = sig.on === 'window' ? window : document;
                if (add) target.addEventListener(sig.event, onEvent); else target.removeEventListener(sig.event, onEvent);
            }
            if (jq && add && jqNames.length) jq(document).on(jqNames.join(' '), onEvent);
            if (jq && !add) jq(document).off('.ccb');
        };
        signals(true);
        function stop() {
            done = true;
            clearInterval(timer);
            if (mo) mo.disconnect();
            signals(false);
            if (ccbWatches[id] && ccbWatches[id].stop === stop) delete ccbWatches[id];
        }
        ccbWatches[id] = { stop: stop };
        return stop;
    }

    /* Send a pop-up's form: press its own button, so its own script handles it as usual. */
    function ccbSubmit(root) {
        var btn = root.querySelector('button[type="submit"], input[type="submit"], input[type="image"], button:not([type])');
        if (!btn && root.tagName !== 'FORM') btn = root.querySelector('button, [role="button"], a[class*="button" i], a[class*="btn" i]');
        if (btn) { btn.click(); return true; }
        if (root.tagName === 'FORM') {
            if (root.requestSubmit) root.requestSubmit();
            else root.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
            return true;
        }
        return false;
    }

    /* A known visitor clicks Buy: fill and send the pop-up's form unseen. True if it started. */
    function ccbSilent(pop) {
        if (!silentOn || !silentReady() || silentBusy) return false;
        var root = ccbFormRoot(pop);
        if (!root) return false;
        if (pop.querySelector(SILENT_CAPTCHA) || root.querySelector(SILENT_CHOICES)) return false;
        if (ccbNotReady(root)) return false; // still not ready after the wait: show the pop-up instead
        if (!silentFill(root, current)) return false;
        silentRun(function () { ccbOpen(pop); }, root, 'ccb', pop);
        return true;
    }

    function ccbFetch(id, then) {
        var base = cfg.popup_rest || '';
        if (!base || !window.fetch) return;
        window.fetch(base + id, { credentials: 'same-origin' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (j) {
                if (!j || !j.html) return;
                var holder = document.createElement('div');
                holder.innerHTML = j.html;
                while (holder.firstChild) document.body.appendChild(holder.firstChild);
                then(ccbPop(id));
            })
            .catch(function () {});
    }

    /* A form whose tool is still setting it up: sent now, the tool would refuse it.
       EmailOctopus with reCAPTCHA on: ready once the form has data-recaptcha-widget-id. */
    function ccbNotReady(root) {
        if (!root || !root.classList) return false;
        if (root.classList.contains('emailoctopus-form')) {
            // Only a form with its reCAPTCHA switched on: EmailOctopus adds the reCAPTCHA script
            // (its address names the form) as it builds the form. With it off, send at once.
            if (root.getAttribute('data-recaptcha-widget-id') !== null) return false;
            var holder = root.closest ? root.closest('[data-form]') : null;
            var fid = holder ? String(holder.getAttribute('data-form') || '').replace(/-/g, '') : '';
            var sel = fid ? 'script[src*="loadRecaptchaFor' + fid + '"]' : 'script[src*="recaptcha"]';
            try { return !!document.querySelector(sel); } catch (e) { return false; }
        }
        // Kit: ready once its script (ck.5.js) has started the form, which marks it initialized.
        if (root.matches && root.matches(KIT_FORM_SELECTOR) && root.hasAttribute('data-sv-form')) {
            var kf = window.__sv_forms;
            if (!kf || !kf.length) return true;
            for (var k = 0; k < kf.length; k++) {
                if (kf[k] && kf[k].element === root) return !kf[k].initialized;
            }
            return true;
        }
        // MailerLite: ready once its own script has taken over the form's sending.
        if (root.classList.contains('ml-block-form')) {
            var mj = window.ml_jQuery;
            if (!mj) return true;
            try { var ev = mj._data ? mj._data(root, 'events') : null; return !(ev && ev.submit); } catch (e) { return false; }
        }
        return false;
    }

    function ccbClicked(pop) {
        if (!pop) return;
        if (!(silentOn && silentReady()) || pop.hasAttribute('data-ccb-basic')) { ccbOpen(pop); return; }
        // Known visitor: wait (briefly) for the form to be built, then send it unseen.
        silentShowWait();
        var t0 = Date.now();
        ccbActivate(pop, function poll() {
            ccbReveal(pop);
            // A GetResponse form: wait (briefly) for GetResponse to load its settings.
            var gr = grFormIn(pop);
            if (gr) {
                if (Date.now() - t0 > 1500) grLookup(gr);
                if (Object.prototype.hasOwnProperty.call(grForms, gr) || Date.now() - t0 > 6000) {
                    if (silentRestore) silentRestore();
                    if (!grSilent(pop, gr)) ccbOpen(pop);
                    return;
                }
                setTimeout(poll, 100);
                return;
            }
            var root = ccbFormRoot(pop);
            if ((root && !ccbNotReady(root)) || Date.now() - t0 > 3000) {
                if (silentRestore) silentRestore();
                if (!ccbSilent(pop)) ccbOpen(pop);
                return;
            }
            setTimeout(poll, 100);
        });
    }

    // Buy buttons: on the window, in the capture phase, so the page builder's own click handling never sees them.
    window.addEventListener('click', function (e) {
        var id = ccbLinkId(e.target);
        if (!id) return;
        e.preventDefault();
        e.stopPropagation();
        if (silentBusy || ccbGoing) return;
        silentClickAt = Date.now();
        silentTrigger = e.target.closest('a');
        var pop = ccbPop(id);
        if (pop) ccbClicked(pop); else ccbFetch(id, ccbClicked);
    }, true);

    // Closing: the close button, a click on the darkened page, or Escape.
    document.addEventListener('click', function (e) {
        var c = e.target && e.target.closest ? e.target.closest('.ccb-pop [data-ccb-close]') : null;
        if (c) {
            e.preventDefault();
            ccbClose(c.closest('.ccb-pop'));
            return;
        }
        // A button pressed in a pop-up's form with no <form> tag: watch for its success too.
        var b = e.target && e.target.closest ? e.target.closest('.ccb-pop button, .ccb-pop [role="button"], .ccb-pop a[class*="button" i]') : null;
        if (b && !b.form && !b.closest('[data-ccb-close]')) {
            var p = b.closest('.ccb-pop');
            if (p && !silentBusy) ccbWatch(p, ccbFormRoot(p));
        }
    });
    document.addEventListener('keydown', function (e) {
        if ((e.key === 'Escape' || e.keyCode === 27) && ccbOpenPop) ccbClose(ccbOpenPop);
    });

    // Some email tools (EmailOctopus) stop their form's submit event before it reaches the
    // window, so the listener below never hears it. Start watching for the sign-up here, in
    // the capture phase; the listener below starts the watch again for forms it does hear.
    window.addEventListener('submit', function (e) {
        var form = e.target;
        var pop = form && form.closest ? form.closest('.ccb-pop') : null;
        if (pop && !silentBusy) ccbWatch(pop, form);
    }, true);

    // A pop-up's form is sent. Runs last (on the window), after the form's own scripts.
    window.addEventListener('submit', function (e) {
        var form = e.target;
        var pop = form && form.closest ? form.closest('.ccb-pop') : null;
        if (!pop) return;
        if (!silentBusy) ccbWatch(pop, form);
        if (e.defaultPrevented) return; // the form's own script sends it
        var t = String(form.getAttribute('target') || '').toLowerCase();
        if (t && t !== '_self' && t !== '_top' && t !== '_parent') {
            // Opens a new tab (Mailchimp's classic form): send this tab on to the checkout.
            setTimeout(function () { ccbGo(pop); }, 400);
            return;
        }
        var action = form.getAttribute('action') || '';
        if (!/^(https?:)?\/\//i.test(action)) return; // posts to this site: it reloads the page as usual
        try {
            var a = document.createElement('a');
            a.href = action;
            if (a.hostname.toLowerCase() === window.location.hostname.toLowerCase()) return;
            // A tool that can ask for a captcha (see SEND_ADAPTERS): let the form go as normal. The
            // tool shows its captcha if it needs one, then redirects to the Cart Conversion Boost
            // URL (BirdSend: set as the form's Post-Submit redirect; AWeber: set here, in the
            // form's own redirect fields).
            var sender = sendAdapterFor(a.hostname);
            ccbDebug('pop-up form posts to ' + a.hostname + ', send adapter: ' + sender.id + ' (' + sender.sendMode + ')');
            if (sender.sendMode === 'in-page') {
                var to = pop.getAttribute('data-ccb-url') || '';
                if (to) {
                    to = ccbWithDetails(to);
                    for (var r = 0; r < sender.redirectFields.length; r++) {
                        var box = form.querySelector('input[type="hidden"][name="' + sender.redirectFields[r] + '"]');
                        if (box) box.value = to;
                    }
                }
                return;
            }
        } catch (err) { return; }
        // A plain HTML form that would leave for the email tool's own page: send it quietly
        // in the background instead, then go on to the checkout.
        e.preventDefault();
        var name = 'ccb-pop-sink-' + Date.now();
        var frame = document.createElement('iframe');
        frame.name = name;
        frame.title = '';
        frame.setAttribute('aria-hidden', 'true');
        frame.style.cssText = 'position:absolute;width:1px;height:1px;border:0;left:-9999px;top:0;';
        document.body.appendChild(frame);
        frame.addEventListener('load', function () { ccbGo(pop); });
        form.setAttribute('target', name);
        try { HTMLFormElement.prototype.submit.call(form); } catch (err2) {}
    }, false);

    window.addEventListener('pageshow', function (e) {
        if (e.persisted) {
            ccbGoing = false;
            var going = document.querySelectorAll('.ccb-pop__going');
            for (var g = 0; g < going.length; g++) ccbGoingUndo(going[g].closest('[data-ccb-popup]'));
            if (ccbOpenPop) ccbClose(ccbOpenPop);
        }
    });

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

    // Greet a known visitor (and show / hide the known and new-visitor blocks) straight away.
    greetApply(identity);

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
        greetApply(isEmpty(current) ? identity : current);
        ccbSchedule();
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
