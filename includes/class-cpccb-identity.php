<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Visitor identity (first name, last name, full name, email) and the
 * ThriveCart passthrough parameters built from it.
 *
 * Opt-in forms ask for names in different ways:
 *   - one "full name" field (Thrive Themes default)
 *   - first name only (Kit default)
 *   - first name + last name as separate fields
 *   - email only
 * ThriveCart checkouts ask for either one "full name" field or separate first
 * and last name fields. We always send full, first and last name (when known),
 * so whichever the checkout shows is pre-filled.
 *
 * Rules: keep the parts we were given, never invent a part we were not given,
 * and only split a full name when no separate first / last name was supplied.
 */
class CPCCB_Identity
{
    /** Accepted keys (lower case) for each part. */
    const EMAIL_KEYS = ['ccb_email', 'email', 'tve_email', 'email_address'];
    const FULL_KEYS  = ['ccb_name', 'tve_name', 'name', 'full_name', 'fullname'];
    const FIRST_KEYS = ['ccb_first', 'first_name', 'firstname', 'fname'];
    const LAST_KEYS  = ['ccb_last', 'last_name', 'lastname', 'lname', 'surname'];

    /**
     * Read an identity from a request array ($_GET or $_POST).
     * Keys are matched case-insensitively. Kit-style nested fields such as
     * fields[first_name] and convertkit[custom_fields][last_name] are flattened first.
     */
    public static function from_request(array $source): array
    {
        $flat = [];
        self::flatten($source, $flat);

        $email = self::first_match($flat, self::EMAIL_KEYS);
        // A raw "+" in an email can arrive as a space; emails never contain spaces.
        $email = sanitize_email(str_replace(' ', '+', $email));

        return self::normalise([
            'first' => self::first_match($flat, self::FIRST_KEYS),
            'last'  => self::first_match($flat, self::LAST_KEYS),
            'full'  => self::first_match($flat, self::FULL_KEYS),
            'email' => $email,
        ]);
    }

    /**
     * Fill in missing parts from the parts we have.
     */
    public static function normalise(array $id): array
    {
        $first = trim((string) ($id['first'] ?? ''));
        $last  = trim((string) ($id['last'] ?? ''));
        $full  = trim(preg_replace('/\s+/', ' ', (string) ($id['full'] ?? '')));
        $email = trim((string) ($id['email'] ?? ''));

        if ($first === '' && $last === '' && $full !== '') {
            // Only a full name: split on the first space.
            $parts = explode(' ', $full, 2);
            $first = $parts[0];
            $last  = $parts[1] ?? '';
        } elseif ($first !== '' && $last === '' && $full !== '' && stripos($full, $first . ' ') === 0) {
            // First name and full name, e.g. first "Mary", full "Mary Smith": last = "Smith".
            $last = trim(substr($full, strlen($first)));
        }

        if ($full === '') {
            $full = trim($first . ' ' . $last);
        }

        return ['first' => $first, 'last' => $last, 'full' => $full, 'email' => $email];
    }

    public static function is_empty(array $id): bool
    {
        return ($id['email'] ?? '') === '' && ($id['full'] ?? '') === '' && ($id['first'] ?? '') === '';
    }

    /**
     * ThriveCart passthrough parameters for an identity.
     */
    public static function passthrough_params(array $id): array
    {
        $id = self::normalise($id);
        $params = [];
        if ($id['email'] !== '') {
            $params['passthrough[customer_email]'] = $id['email'];
        }
        if ($id['full'] !== '') {
            $params['passthrough[customer_name]'] = $id['full'];
        }
        if ($id['first'] !== '') {
            $params['passthrough[customer_firstname]'] = $id['first'];
        }
        if ($id['last'] !== '') {
            $params['passthrough[customer_lastname]'] = $id['last'];
        }
        return $params;
    }

    /**
     * Our own neutral parameters, used when sending a visitor to a page on the
     * same site (e.g. a sales page or a /cpccb/ link).
     */
    public static function ccb_params(array $id): array
    {
        $id = self::normalise($id);
        $params = [];
        if ($id['email'] !== '') $params['ccb_email'] = $id['email'];
        if ($id['first'] !== '') $params['ccb_first'] = $id['first'];
        if ($id['last'] !== '')  $params['ccb_last']  = $id['last'];
        if ($id['full'] !== '')  $params['ccb_name']  = $id['full'];
        return $params;
    }

    /**
     * Append params to a URL. Values are URL-encoded (so "+" in emails and "&"
     * in names survive), "&" is used when the URL already has a query string,
     * a #hash is kept at the end, and a URL that already has the email is left alone.
     */
    public static function append(string $url, array $params): string
    {
        if (empty($params)) {
            return $url;
        }
        foreach (array_keys($params) as $key) {
            if (strpos($url, $key . '=') !== false || strpos($url, rawurlencode($key) . '=') !== false) {
                return $url;
            }
        }
        $pairs = [];
        foreach ($params as $key => $value) {
            $pairs[] = $key . '=' . rawurlencode($value);
        }
        $hash = '';
        if (($pos = strpos($url, '#')) !== false) {
            $hash = substr($url, $pos);
            $url = substr($url, 0, $pos);
        }
        return $url . (strpos($url, '?') === false ? '?' : '&') . implode('&', $pairs) . $hash;
    }

    /**
     * Is this a ThriveCart checkout URL (*.thrivecart.com or one of the given domains)?
     */
    public static function is_thrivecart_url(string $url, array $extra_hosts = []): bool
    {
        $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
        if ($host === '') {
            return false;
        }
        if (substr($host, -strlen('.thrivecart.com')) === '.thrivecart.com') {
            return true;
        }
        return in_array($host, array_map('strtolower', $extra_hosts), true);
    }

    private static function flatten(array $source, array &$flat): void
    {
        foreach ($source as $key => $value) {
            if (is_array($value)) {
                self::flatten($value, $flat);
                continue;
            }
            if (!is_string($key) || !is_scalar($value)) {
                continue;
            }
            $k = strtolower($key);
            if (!isset($flat[$k]) || $flat[$k] === '') {
                $flat[$k] = sanitize_text_field(wp_unslash((string) $value));
            }
        }
    }

    private static function first_match(array $flat, array $keys): string
    {
        foreach ($keys as $key) {
            if (isset($flat[$key]) && $flat[$key] !== '') {
                return $flat[$key];
            }
        }
        return '';
    }

    /**
     * Session "hop" page for the /cpccb/ bridge.
     *
     * Used when the visitor arrives at a /cpccb/ link with no name or email in
     * the URL (e.g. Kit's own forms, which redirect without passing form values).
     * The details captured from the form are in the visitor's browser session
     * storage, which the server cannot read, so this tiny page reads them in the
     * browser, adds them to the checkout URL and forwards the visitor straight on.
     * If nothing is stored, the visitor still goes to the checkout (no lost sale).
     *
     * @param string $target       Checkout URL (ThriveCart or a page with an embedded checkout).
     * @param bool   $clear_after  Remove the stored details once used.
     */
    public static function render_session_hop(string $target, bool $clear_after): void
    {
        nocache_headers();
        header('Content-Type: text/html; charset=utf-8');
        $target_js = wp_json_encode($target);
        $clear_js  = $clear_after ? 'true' : 'false';
        ?><!doctype html>
<html><head><meta charset="utf-8"><meta name="robots" content="noindex,nofollow">
<title><?php echo esc_html__('Redirecting to checkout', 'cart-conversion-boost'); ?></title>
<noscript><meta http-equiv="refresh" content="0;url=<?php echo esc_url($target); ?>"></noscript>
</head><body>
<script>
(function () {
    var url = <?php echo $target_js; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON from wp_json_encode(). ?>;
    var KEY = 'cpccb_tve_params';
    var id = null;
    try { id = JSON.parse(sessionStorage.getItem(KEY) || 'null'); } catch (e) {}
    // A form that opened this page in a new tab leaves the details for up to two minutes; take them and delete them.
    try {
        var h = JSON.parse(localStorage.getItem('cpccb_handoff') || 'null');
        localStorage.removeItem('cpccb_handoff');
        if (!id && h && h.id && h.exp > Date.now()) {
            id = h.id;
            try { sessionStorage.setItem(KEY, JSON.stringify(id)); } catch (e) {}
        }
    } catch (e) {}
    if (id) {
        var first = String(id.first || '').trim(), last = String(id.last || '').trim();
        var full = String(id.full || id.name || '').replace(/\s+/g, ' ').trim(), email = String(id.email || '').trim();
        if (!first && !last && full) { var p = full.split(' '); first = p.shift(); last = p.join(' '); }
        else if (first && !last && full && full.toLowerCase().indexOf(first.toLowerCase() + ' ') === 0) { last = full.slice(first.length).trim(); }
        if (!full) full = (first + ' ' + last).trim();
        var q = [];
        if (email) q.push('passthrough[customer_email]=' + encodeURIComponent(email));
        if (full)  q.push('passthrough[customer_name]=' + encodeURIComponent(full));
        if (first) q.push('passthrough[customer_firstname]=' + encodeURIComponent(first));
        if (last)  q.push('passthrough[customer_lastname]=' + encodeURIComponent(last));
        if (q.length && url.indexOf('passthrough[customer_email]=') === -1) {
            var hash = '', h = url.indexOf('#');
            if (h !== -1) { hash = url.slice(h); url = url.slice(0, h); }
            url = url + (url.indexOf('?') === -1 ? '?' : '&') + q.join('&') + hash;
        }
        if (<?php echo $clear_js; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the literal true or false, set just above. ?>) { try { sessionStorage.removeItem(KEY); } catch (e) {} }
    }
    window.location.replace(url);
})();
</script>
<p><a href="<?php echo esc_url($target); ?>"><?php echo esc_html__('Continue to checkout', 'cart-conversion-boost'); ?></a></p>
</body></html><?php
        exit;
    }
}
