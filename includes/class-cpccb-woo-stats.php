<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * WooCommerce support and stats.
 *
 * WooCommerce: a visitor's name and email (already captured by the opt-in) are written to
 * WooCommerce's own customer session, so the classic checkout and the block checkout both
 * open pre-filled. WooCommerce keeps that session for 2 days; nothing new is stored in the
 * browser. A pop-up can open on WooCommerce's own Add to cart buttons for new visitors.
 *
 * Stats: running totals only (no names, emails or order details). Cart and checkout
 * visitors, sales, and recovered sales: a buyer who left without ordering, came back and
 * bought. Shared with Cart Conversion Boost only when the site owner ticks the box.
 */
class CPCCB_Woo_Stats
{
    const IS_PRO      = false;
    const VERSION     = '0.0.22';
    const OPT         = 'cpccb_woo_stats';
    const DATA        = 'cpccb_stats_data';
    const PAGE        = 'cpccb-stats';
    const CRON        = 'cpccb_stats_send';
    const REPORT_URL  = 'https://cartconversionboost.com/wp-json/ccb-stats/v1/report';
    /** Set when this request itself came from a cart-abandon email link. */
    private $marker_now = false;

    const RETURN_GAP  = 3600;   // a return after this many seconds counts as "came back" (stats only)
    const MEASURE_DAYS = 14;

    private CPCCB_Settings $settings;

    public function __construct(CPCCB_Settings $settings)
    {
        $this->settings = $settings;

        add_action('before_woocommerce_init', [$this, 'declare_compat']);
        add_action('admin_menu', [$this, 'menu'], 20);
        add_action('admin_post_cpccb_stats_save', [$this, 'save']);
        add_action('wp_enqueue_scripts', [$this, 'enqueue'], 20);

        // Visitor details and the "came back from a cart-abandon email" marker.
        add_action('template_redirect', [$this, 'on_request'], 5);
        // Before WooCommerce adds the product (wp_loaded, 20): an add-to-cart address may be
        // redirected straight on (WooCommerce's own "redirect to the basket" setting or an
        // add-to-cart plugin), and the details in it would never reach template_redirect.
        add_action('wp_loaded', [$this, 'early_request'], 18);
        add_action('wc_ajax_cpccb_identity', [$this, 'ajax_identity']);
        add_action('wc_ajax_nopriv_cpccb_identity', [$this, 'ajax_identity']);
        add_action('wp_ajax_cpccb_stat', [$this, 'ajax_stat']);
        add_action('wp_ajax_nopriv_cpccb_stat', [$this, 'ajax_stat']);
        add_action('woocommerce_add_to_cart', [$this, 'apply_pending'], 20);
        add_action('wp_loaded', [$this, 'maybe_empty_cart'], 15);

        // Orders.
        add_action('woocommerce_checkout_order_processed', [$this, 'order_placed'], 20, 1);
        add_action('woocommerce_store_api_checkout_order_processed', [$this, 'order_placed'], 20, 1);
        add_action('woocommerce_order_status_changed', [$this, 'order_status'], 20, 3);

        // Sharing (only when the site owner has ticked the box).
        add_action(self::CRON, [$this, 'send_report']);
        add_action(self::CRON . '_first', [$this, 'send_report']);
        add_action('init', [$this, 'schedule']);
    }

    /* ------------------------------------------------------------------ settings */

    public static function defaults(): array
    {
        return [
            'woo_popup'      => 0,      // pop-up to open on WooCommerce's own Add to cart buttons (0 = off)
            'empty_cart'     => false,  // a Cart Conversion Boost URL to a WooCommerce product empties the cart first
            'baseline'       => '',     // '' = skipped, 'measure' or 'supplied'
            'measure_from'   => 0,
            'measure_until'  => 0,
            'supplied_page'  => 'cart', // 'cart' or 'checkout'
            'supplied_visitors' => '',
            'supplied_sales' => '',
            'share'          => false,  // off unless the site owner ticks it
        ];
    }

    public static function opts(): array
    {
        $saved = get_option(self::OPT, []);
        return wp_parse_args(is_array($saved) ? $saved : [], self::defaults());
    }

    public static function woo_active(): bool
    {
        return class_exists('WooCommerce') && function_exists('WC');
    }

    /** In the 2-week "measure only" period: count, but do not pre-fill or show pop-ups. */
    public static function measuring(): bool
    {
        $o = self::opts();
        return $o['baseline'] === 'measure' && (int) $o['measure_until'] > time();
    }

    private function licensed(): bool
    {
        if (!self::IS_PRO) {
            return true;
        }
        return function_exists('cplm_client_is_licensed') && cplm_client_is_licensed();
    }

    private function active(): bool
    {
        return $this->settings->is_enabled() && $this->licensed() && !self::measuring();
    }

    public function declare_compat(): void
    {
        if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', CPCCB_REDIRECTOR_FILE, true);
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', CPCCB_REDIRECTOR_FILE, true);
        }
    }

    /* ------------------------------------------------------------------ Cart Conversion Boost URLs */

    public static function is_own_site(string $url): bool
    {
        $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
        return $host === '' || $host === strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
    }

    /** A visitor is sent on to a checkout on another site (ThriveCart): count it. */
    public static function count_sent(string $target, bool $prefilled): void
    {
        if (self::is_own_site($target) || (is_user_logged_in() && current_user_can('manage_options'))) {
            return;
        }
        self::bump('tc_sent');
        if ($prefilled) {
            self::bump('tc_prefilled');
        }
    }

    /** WooCommerce add-to-cart address on this site: start from an empty cart if the seller chose that. */
    public static function fresh(string $target): string
    {
        if (self::is_own_site($target) && !empty(self::opts()['empty_cart']) && strpos($target, 'add-to-cart=') !== false && strpos($target, 'ccb_fresh=') === false) {
            return CPCCB_Identity::append($target, ['ccb_fresh' => '1']);
        }
        return $target;
    }

    /**
     * Where a Cart Conversion Boost URL sends the visitor. A checkout on this site (WooCommerce,
     * or a page with an embedded checkout) gets our own neutral details, which the WooCommerce
     * receiver and the page script both read; ThriveCart gets its passthrough details.
     */
    public static function final_url(string $target, array $identity): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $recover = !empty($_GET['ccb_recover']);
        if (self::is_own_site($target)) {
            // WooCommerce site: our own neutral details as well (the receiver and the page script read either).
            $params = CPCCB_Identity::passthrough_params($identity);
            if (self::woo_active()) {
                $params = array_merge(CPCCB_Identity::ccb_params($identity), $params);
            }
            if ($recover) {
                $params['ccb_recover'] = '1';
            }
            return CPCCB_Identity::append(self::fresh($target), $params);
        }
        self::count_sent($target, !CPCCB_Identity::is_empty($identity));
        $params = CPCCB_Identity::passthrough_params($identity);
        if ($recover) {
            $params['passthrough[ccb_recover]'] = '1';
        }
        return CPCCB_Identity::append($target, $params);
    }

    /* ------------------------------------------------------------------ counters */

    /** Add to a running total. Totals are kept per month, plus a separate "measure only" set. */
    public static function bump(string $key, float $by = 1): void
    {
        $data = get_option(self::DATA, []);
        if (!is_array($data)) {
            $data = [];
        }
        $bucket = self::measuring() ? 'measure' : gmdate('Y-m');
        if (!isset($data['m'][$bucket][$key])) {
            $data['m'][$bucket][$key] = 0;
        }
        $data['m'][$bucket][$key] += $by;
        if (empty($data['since'])) {
            $data['since'] = time();
        }
        // Keep two years of months.
        if (isset($data['m']) && count($data['m']) > 26) {
            $keep = $data['m']['measure'] ?? null;
            unset($data['m']['measure']);
            ksort($data['m']);
            $data['m'] = array_slice($data['m'], -24, null, true);
            if ($keep !== null) {
                $data['m']['measure'] = $keep;
            }
        }
        update_option(self::DATA, $data, false);
    }

    /** Totals: 'after' (every month since CCB was switched on) and 'measure' (the measure-only period). */
    public static function totals(): array
    {
        $data = get_option(self::DATA, []);
        $out = ['after' => [], 'measure' => [], 'months' => []];
        if (!is_array($data) || empty($data['m'])) {
            return $out;
        }
        foreach ($data['m'] as $bucket => $row) {
            if (!is_array($row)) {
                continue;
            }
            $to = $bucket === 'measure' ? 'measure' : 'after';
            foreach ($row as $k => $v) {
                $out[$to][$k] = ($out[$to][$k] ?? 0) + $v;
            }
            if ($bucket !== 'measure') {
                $out['months'][$bucket] = $row;
            }
        }
        return $out;
    }

    private function is_staff(): bool
    {
        return is_user_logged_in() && (current_user_can('manage_options') || current_user_can('manage_woocommerce'));
    }

    /* ------------------------------------------------------------------ WooCommerce session */

    private function session()
    {
        if (!self::woo_active() || !isset(WC()->session) || !WC()->session) {
            return null;
        }
        return WC()->session;
    }

    private function start_session(): void
    {
        $s = $this->session();
        if ($s && method_exists($s, 'has_session') && !$s->has_session() && !headers_sent()) {
            $s->set_customer_session_cookie(true);
        }
    }

    /** The one product the free version covers on WooCommerce (0 = none found). */
    private function free_product_id(): int
    {
        if (self::IS_PRO || !method_exists($this->settings, 'get_active_product')) {
            return 0;
        }
        $p = $this->settings->get_active_product();
        if (!$p || empty($p['url'])) {
            return 0;
        }
        $q = (string) wp_parse_url($p['url'], PHP_URL_QUERY);
        parse_str($q, $args);
        return isset($args['add-to-cart']) ? absint($args['add-to-cart']) : 0;
    }

    /** May this visitor's checkout be pre-filled now? Pro: always. Free: when its one product is in the cart. */
    private function prefill_allowed(): bool
    {
        if (self::IS_PRO) {
            return true;
        }
        $pid = $this->free_product_id();
        if (!$pid || !isset(WC()->cart) || !WC()->cart) {
            return false;
        }
        foreach (WC()->cart->get_cart() as $item) {
            if ((int) ($item['product_id'] ?? 0) === $pid || (int) ($item['variation_id'] ?? 0) === $pid) {
                return true;
            }
        }
        return false;
    }

    /**
     * Write the visitor's details to WooCommerce's customer session. Never overwrites: a
     * logged-in customer and any detail WooCommerce already holds are left alone.
     * Returns the details now held (for the page script), or [] if nothing was done.
     */
    private function write_identity(array $id): array
    {
        if (!self::woo_active() || is_user_logged_in() || !isset(WC()->customer) || !WC()->customer) {
            return [];
        }
        $id = CPCCB_Identity::normalise($id);
        if ($id['email'] === '' || !is_email($id['email'])) {
            return [];
        }
        $this->start_session();
        if (!$this->prefill_allowed()) {
            $s = $this->session();
            if ($s) {
                $s->set('cpccb_pending', $id);
            }
            return [];
        }
        $c = WC()->customer;
        $s = $this->session();
        // A detail may be set if it is empty, or if this plugin put it there itself earlier
        // (so a newer sign-up replaces an older one). Anything the buyer typed is left alone.
        $mine = ($s && is_array($s->get('cpccb_written'))) ? $s->get('cpccb_written') : [];
        $changed = false;
        $set = function (string $field, string $value) use ($c, &$mine, &$changed): void {
            if ($value === '') {
                return;
            }
            $current = (string) $c->{"get_{$field}"}();
            if ($current === '' || (isset($mine[$field]) && $current === $mine[$field])) {
                if ($current !== $value) {
                    $c->{"set_{$field}"}($value);
                    $changed = true;
                }
                $mine[$field] = $value;
            }
        };
        // A different person on the same device: the email this plugin wrote (not one the buyer
        // typed) is being replaced by a new one, so the names belong to the earlier person.
        // Replace them too, even if typed, and clear a last name the new sign-up did not give.
        $old_email = (string) $c->get_billing_email();
        $new_person = $old_email !== ''
            && strtolower($old_email) !== strtolower($id['email'])
            && isset($mine['billing_email']) && $old_email === $mine['billing_email'];
        $set('billing_email', $id['email']);
        foreach (['billing', 'shipping'] as $type) {
            foreach (['first_name' => $id['first'], 'last_name' => $id['last']] as $part => $value) {
                $field = "{$type}_{$part}";
                if ($new_person && (string) $c->{"get_{$field}"}() !== $value) {
                    $c->{"set_{$field}"}($value);
                    $changed = true;
                    if ($value === '') {
                        unset($mine[$field]);
                    } else {
                        $mine[$field] = $value;
                    }
                } else {
                    $set($field, $value);
                }
            }
        }
        if ($s) {
            $s->set('cpccb_written', $mine);
            $s->set('cpccb_pending', null);
            if ($new_person) {
                // A cart-abandon email visit or an earlier return belongs to the earlier person
                // (unless this very request came from a cart-abandon email link).
                $keys = $this->marker_now ? ['cpccb_returned', 'cpccb_last_view'] : ['cpccb_marker', 'cpccb_returned', 'cpccb_last_view'];
                foreach ($keys as $k) {
                    $s->set($k, null);
                }
            }
        }
        if ($changed) {
            $c->save();
            if ($s && !$s->get('cpccb_prefilled')) {
                $s->set('cpccb_prefilled', 1);
            }
        }
        return [
            'email' => $c->get_billing_email(),
            'first' => $c->get_billing_first_name(),
            'last'  => $c->get_billing_last_name(),
        ];
    }

    /** Free: the details were waiting for its one product to be added to the cart. */
    public function apply_pending(): void
    {
        $s = $this->session();
        if (!$s || !$this->active()) {
            return;
        }
        $pending = $s->get('cpccb_pending');
        if (is_array($pending) && $this->prefill_allowed()) {
            $this->write_identity($pending);
        }
    }

    /** Details in the page address: ccb_*, a form's own keys, or ThriveCart-style passthrough[customer_*]. */
    private function identity_from_get(): array
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- a public link that carries the visitor's own name and email.
        $src = wp_unslash($_GET);
        if (isset($src['passthrough']) && is_array($src['passthrough'])) {
            $p = $src['passthrough'];
            $src['ccb_email'] = $src['ccb_email'] ?? ($p['customer_email'] ?? '');
            $src['ccb_name']  = $src['ccb_name'] ?? ($p['customer_name'] ?? '');
            $src['ccb_first'] = $src['ccb_first'] ?? ($p['customer_firstname'] ?? '');
            $src['ccb_last']  = $src['ccb_last'] ?? ($p['customer_lastname'] ?? '');
            unset($src['passthrough']);
        }
        // phpcs:enable
        return CPCCB_Identity::from_request(is_array($src) ? $src : []);
    }

    private static function has_key_deep($arr, string $key): bool
    {
        if (!is_array($arr)) {
            return false;
        }
        foreach ($arr as $k => $v) {
            if ((string) $k === $key && (string) (is_scalar($v) ? $v : '') !== '' && (string) $v !== '0') {
                return true;
            }
            if (is_array($v) && self::has_key_deep($v, $key)) {
                return true;
            }
        }
        return false;
    }

    /** A Cart Conversion Boost URL to a WooCommerce product can start from an empty cart. */
    public function maybe_empty_cart(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (empty($_GET['ccb_fresh']) || empty($_GET['add-to-cart']) || !self::woo_active() || is_admin()) {
            return;
        }
        if (isset(WC()->cart) && WC()->cart && !WC()->cart->is_empty()) {
            WC()->cart->empty_cart();
        }
    }

    /** An add-to-cart address: take its details before WooCommerce (or a plugin) redirects. */
    public function early_request(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (empty($_GET['add-to-cart']) || is_admin() || wp_doing_ajax() || !$this->settings->is_enabled() || !self::woo_active()) {
            return;
        }
        $this->take_address();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (!empty($_GET['ccb_recover']) && !$this->is_staff()) {
            self::bump('recover_visits');
            $this->marker_counted = true;
        }
    }

    private $marker_counted = false;

    /** The visit marker and the details in the page address, once per request. */
    private $address_taken = false;
    private function take_address(): void
    {
        if ($this->address_taken) {
            return;
        }
        $this->address_taken = true;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $marker = !empty($_GET['ccb_recover']);
        $s = $this->session();
        if ($marker && $s) {
            $this->start_session();
            $s->set('cpccb_marker', 1);
            $this->marker_now = true;
        }
        if ($this->active()) {
            $id = $this->identity_from_get();
            if (!CPCCB_Identity::is_empty($id)) {
                $this->write_identity($id);
            }
        }
    }

    /** Every front-end page view. */
    public function on_request(): void
    {
        if (is_admin() || !$this->settings->is_enabled()) {
            return;
        }
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $marker = !empty($_GET['ccb_recover']);

        // A ThriveCart thank-you page: ThriveCart adds the order to the address.
        if (isset($_GET['thrivecart']) && is_array($_GET['thrivecart']) && !empty($_GET['thrivecart']['order_id'])) {
            $this->thrivecart_order(wp_unslash($_GET));
        }
        // phpcs:enable

        // A ThriveCart thank-you page carries ccb_recover back as a plain key: that is the order, not a visit.
        $tc_thanks = isset($_GET['thrivecart']) && is_array($_GET['thrivecart']); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ($marker && !$tc_thanks && !$this->is_staff() && !$this->marker_counted) {
            self::bump('recover_visits');
        }

        if (!self::woo_active()) {
            return;
        }
        $s = $this->session();
        $this->take_address();

        // Cart and checkout visitors, counted once per WooCommerce session (no new cookie).
        $on_cart = function_exists('is_cart') && is_cart();
        $on_checkout = function_exists('is_checkout') && is_checkout() && !(function_exists('is_order_received_page') && is_order_received_page());

        // A cart or checkout shows the buyer's details. WooCommerce stops page caches storing its own
        // cart and checkout pages, but not another page holding the checkout (a funnel or test page),
        // so make sure no cache keeps a copy of any of them.
        if ($on_cart || (function_exists('is_checkout') && is_checkout())) {
            self::no_cache();
        }
        if (($on_cart || $on_checkout) && $s && !$this->is_staff() && isset(WC()->cart) && WC()->cart && !WC()->cart->is_empty()) {
            $now = time();
            $last = (int) $s->get('cpccb_last_view');
            if ($last && ($now - $last) >= self::RETURN_GAP) {
                $s->set('cpccb_returned', 1);
            }
            $s->set('cpccb_last_view', $now);
            if ($on_cart && !$s->get('cpccb_seen_cart')) {
                $s->set('cpccb_seen_cart', 1);
                self::bump('cart_visitors');
            }
            if ($on_checkout && !$s->get('cpccb_seen_checkout')) {
                $s->set('cpccb_seen_checkout', 1);
                self::bump('checkout_visitors');
                if ($s->get('cpccb_prefilled')) {
                    self::bump('checkouts_prefilled');
                }
            }
        }
    }

    /** Tell WordPress page caches, LiteSpeed and browsers not to keep this page. */
    public static function no_cache(): void
    {
        if (!defined('DONOTCACHEPAGE')) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the page cache plugins' own constant.
            define('DONOTCACHEPAGE', true);
        }
        if (!defined('DONOTCACHEOBJECT')) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the page cache plugins' own constant.
            define('DONOTCACHEOBJECT', true);
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own hook.
        do_action('litespeed_control_set_nocache', 'Cart Conversion Boost: cart or checkout page');
        if (!headers_sent()) {
            nocache_headers();
        }
    }

    /** The page script hands over the details it holds in the browser (Sitewide Identity Persistence). */
    public function ajax_identity(): void
    {
        nocache_headers();
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- writes only the caller's own session, with the caller's own details; cached pages cannot carry a nonce.
        $out = ['ok' => false, 'filled' => []];
        if (!empty($_POST['recover'])) {
            $s = $this->session();
            if ($s) {
                $this->start_session();
                $s->set('cpccb_marker', 1);
                $this->marker_now = true;
            }
        }
        if ($this->active() && self::woo_active()) {
            $id = CPCCB_Identity::from_request([
                'ccb_email' => isset($_POST['email']) ? sanitize_text_field(wp_unslash($_POST['email'])) : '',
                'ccb_first' => isset($_POST['first']) ? sanitize_text_field(wp_unslash($_POST['first'])) : '',
                'ccb_last'  => isset($_POST['last']) ? sanitize_text_field(wp_unslash($_POST['last'])) : '',
                'ccb_name'  => isset($_POST['full']) ? sanitize_text_field(wp_unslash($_POST['full'])) : '',
            ]);
            $out['filled'] = $this->write_identity($id);
            $out['ok'] = true;
        }
        // phpcs:enable
        wp_send_json($out);
    }

    /** Counters the page script reports (ThriveCart sites: a visitor sent on to the checkout). */
    public function ajax_stat(): void
    {
        nocache_headers();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- adds one to a running total; no personal data, cached pages cannot carry a nonce.
        $key = isset($_POST['k']) ? sanitize_key(wp_unslash($_POST['k'])) : '';
        $allowed = ['tc_sent', 'tc_prefilled', 'tc_recover_sent'];
        if ($this->settings->is_enabled() && in_array($key, $allowed, true) && !$this->is_staff()) {
            self::bump($key);
        }
        wp_send_json(['ok' => true]);
    }

    /* ------------------------------------------------------------------ orders */

    /** The order is created: note, on the order, how this visitor got here. */
    public function order_placed($order): void
    {
        if (is_numeric($order)) {
            $order = wc_get_order($order);
        }
        if (!$order || !is_a($order, 'WC_Order') || $order->get_meta('_cpccb_seen')) {
            return;
        }
        $s = $this->session();
        $how = '';
        if ($s) {
            if ($s->get('cpccb_marker')) {
                $how = 'marker';
            } elseif ($s->get('cpccb_returned')) {
                $how = 'session';
            }
            foreach (['cpccb_marker', 'cpccb_returned', 'cpccb_last_view', 'cpccb_seen_cart', 'cpccb_seen_checkout', 'cpccb_prefilled'] as $k) {
                $s->set($k, null);
            }
        }
        $order->update_meta_data('_cpccb_seen', self::measuring() ? 'measure' : '1');
        if ($how !== '') {
            $order->update_meta_data('_cpccb_recovered', $how);
        }
        $order->save();
    }

    /** The order is paid: count the sale once, and the recovered sale if it was one. */
    public function order_status($order_id, $from, $to): void
    {
        if (!in_array($to, ['processing', 'completed'], true)) {
            return;
        }
        $order = wc_get_order($order_id);
        if (!$order || !$order->get_meta('_cpccb_seen') || $order->get_meta('_cpccb_counted')) {
            return;
        }
        $order->update_meta_data('_cpccb_counted', 1);
        $order->save();
        $total = (float) $order->get_total();
        self::bump('orders');
        self::bump('order_value', $total);
        $how = (string) $order->get_meta('_cpccb_recovered');
        if ($how !== '') {
            self::bump('recovered_orders');
            self::bump('recovered_value', $total);
            self::bump($how === 'marker' ? 'recovered_marker' : 'recovered_session');
        }
        $data = get_option(self::DATA, []);
        if (is_array($data) && empty($data['currency'])) {
            $data['currency'] = $order->get_currency();
            update_option(self::DATA, $data, false);
        }
    }

    /** ThriveCart thank-you page on this site: count the order once (by its ThriveCart order number). */
    private function thrivecart_order(array $get): void
    {
        $tc = $get['thrivecart'];
        $oid = sanitize_text_field((string) $tc['order_id']);
        if ($oid === '' || $this->is_staff()) {
            return;
        }
        $data = get_option(self::DATA, []);
        if (!is_array($data)) {
            $data = [];
        }
        $seen = isset($data['tc_ids']) && is_array($data['tc_ids']) ? $data['tc_ids'] : [];
        $hash = substr(md5($oid), 0, 12);
        if (in_array($hash, $seen, true)) {
            return;
        }
        $seen[] = $hash;
        $data['tc_ids'] = array_slice($seen, -500);
        if (empty($data['tc_currency']) && !empty($tc['order_currency'])) {
            $data['tc_currency'] = strtoupper(sanitize_key((string) $tc['order_currency']));
        }
        update_option(self::DATA, $data, false);

        // ThriveCart gives the order total in the smallest unit (cents, pence).
        $total = isset($tc['order_total']) && is_numeric($tc['order_total']) ? ((float) $tc['order_total']) / 100 : 0;
        self::bump('tc_orders');
        self::bump('tc_order_value', $total);
        if (self::has_key_deep($get, 'ccb_recover')) {
            self::bump('tc_recovered_orders');
            self::bump('tc_recovered_value', $total);
        }
    }

    /* ------------------------------------------------------------------ front end */

    public function enqueue(): void
    {
        if (is_admin() || !$this->settings->is_enabled() || !$this->licensed()) {
            return;
        }
        $o = self::opts();
        $measuring = self::measuring();
        $woo = self::woo_active();
        $deps = wp_script_is('cpccb-tve-inject', 'enqueued') ? ['cpccb-tve-inject'] : [];
        wp_enqueue_script(
            'cpccb-woo',
            CPCCB_REDIRECTOR_URL . 'assets/js/cpccb-woo.js',
            $deps,
            filemtime(CPCCB_REDIRECTOR_PATH . '/assets/js/cpccb-woo.js'),
            true
        );
        $fallback = '';
        if ($measuring) {
            $products = $this->settings->get_products();
            $first = is_array($products) ? reset($products) : false;
            $fallback = (is_array($first) && !empty($first['url'])) ? $first['url'] : '';
        }
        wp_localize_script('cpccb-woo', 'cpccb_woo_config', [
            'woo'         => $woo,
            'measuring'   => $measuring,
            'fallback'    => esc_url_raw($fallback),
            'ajax'        => $woo ? esc_url_raw(add_query_arg('wc-ajax', 'cpccb_identity', home_url('/'))) : '',
            'stat'        => esc_url_raw(admin_url('admin-ajax.php')),
            'is_cart'     => $woo && function_exists('is_cart') && is_cart(),
            'is_checkout' => $woo && function_exists('is_checkout') && is_checkout(),
            'popup'       => ($woo && !$measuring) ? (int) $o['woo_popup'] : 0,
            'product'     => $this->free_product_id(),
            'pro'         => self::IS_PRO,
            'cpccb_base'  => esc_url_raw(home_url('/cpccb/')),
        ]);
    }

    /* ------------------------------------------------------------------ sharing */

    public function schedule(): void
    {
        $share = !empty(self::opts()['share']);
        $next = wp_next_scheduled(self::CRON);
        if ($share && !$next) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'weekly', self::CRON);
        } elseif (!$share && $next) {
            wp_unschedule_event($next, self::CRON);
        }
    }

    /** What is sent when the box is ticked. Totals only: no visitor or order details. */
    public static function report(): array
    {
        $o = self::opts();
        $data = get_option(self::DATA, []);
        $t = self::totals();
        return [
            'site'      => home_url('/'),
            'plugin'    => self::IS_PRO ? 'pro' : 'free',
            'version'   => self::VERSION,
            'woo'       => self::woo_active(),
            'currency'  => is_array($data) ? (string) ($data['currency'] ?? ($data['tc_currency'] ?? '')) : '',
            'since'     => is_array($data) ? (int) ($data['since'] ?? 0) : 0,
            'baseline'  => [
                'type'     => (string) $o['baseline'],
                'from'     => (int) $o['measure_from'],
                'until'    => (int) $o['measure_until'],
                'page'     => (string) $o['supplied_page'],
                'visitors' => $o['supplied_visitors'] === '' ? null : (int) $o['supplied_visitors'],
                'sales'    => $o['supplied_sales'] === '' ? null : (int) $o['supplied_sales'],
                'measured' => $t['measure'],
            ],
            'totals'    => $t['after'],
            'months'    => $t['months'],
        ];
    }

    public function send_report(): void
    {
        if (empty(self::opts()['share'])) {
            return;
        }
        wp_remote_post(self::REPORT_URL, [
            'timeout' => 8,
            'headers' => ['Content-Type' => 'application/json'],
            'body'    => wp_json_encode(self::report()),
        ]);
        $data = get_option(self::DATA, []);
        if (is_array($data)) {
            $data['sent'] = time();
            update_option(self::DATA, $data, false);
        }
    }

    /* ------------------------------------------------------------------ admin */

    public function menu(): void
    {
        add_submenu_page('cart-conversion-boost', 'WooCommerce & Stats', 'WooCommerce & Stats', 'manage_options', self::PAGE, [$this, 'render']);
    }

    public function save(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('Not allowed.');
        }
        check_admin_referer('cpccb_stats_save');
        $o = self::opts();
        $in = wp_unslash($_POST);

        $o['woo_popup']  = isset($in['woo_popup']) ? absint($in['woo_popup']) : 0;
        $o['empty_cart'] = !empty($in['empty_cart']);
        $was_sharing     = !empty($o['share']);
        $o['share']      = !empty($in['share']);
        if ($o['share'] && !$was_sharing && !wp_next_scheduled(self::CRON . '_first')) {
            // Just ticked: send the first report in a minute, then weekly.
            wp_schedule_single_event(time() + 30, self::CRON . '_first');
        }

        $baseline = isset($in['baseline']) ? sanitize_key($in['baseline']) : '';
        if (!in_array($baseline, ['', 'measure', 'supplied'], true)) {
            $baseline = '';
        }
        if ($baseline === 'measure' && $o['baseline'] !== 'measure') {
            // Length: 14 days. A shorter test period can be posted as measure_days (1 to 14); not shown on the page.
            $days = isset($in['measure_days']) ? max(1, min(self::MEASURE_DAYS, absint($in['measure_days']))) : self::MEASURE_DAYS;
            $o['measure_from']  = time();
            $o['measure_until'] = time() + $days * DAY_IN_SECONDS;
        }
        if (!empty($in['measure_end']) && $o['baseline'] === 'measure') {
            $o['measure_until'] = time();
            $baseline = 'measure';
        }
        $o['baseline'] = $baseline;
        $o['supplied_page'] = (isset($in['supplied_page']) && $in['supplied_page'] === 'checkout') ? 'checkout' : 'cart';
        $o['supplied_visitors'] = (isset($in['supplied_visitors']) && $in['supplied_visitors'] !== '') ? (string) absint($in['supplied_visitors']) : '';
        $o['supplied_sales'] = (isset($in['supplied_sales']) && $in['supplied_sales'] !== '') ? (string) absint($in['supplied_sales']) : '';

        update_option(self::OPT, $o, false);
        $this->schedule();
        self::purge_page_cache();
        wp_safe_redirect(add_query_arg(['page' => self::PAGE, 'saved' => 1], admin_url('admin.php')));
        exit;
    }

    /**
     * Cached pages carry the old settings (which pop-up, measure only on or off) until the
     * cache is emptied, so ask the common page-cache plugins to empty theirs after a save.
     */
    private static function purge_page_cache(): void
    {
        if (function_exists('wp_cache_clear_cache')) {
            wp_cache_clear_cache(); // WP Super Cache
        }
        if (function_exists('rocket_clean_domain')) {
            rocket_clean_domain(); // WP Rocket
        }
        if (function_exists('w3tc_flush_all')) {
            w3tc_flush_all(); // W3 Total Cache
        }
        if (function_exists('wpfc_clear_all_cache')) {
            wpfc_clear_all_cache(true); // WP Fastest Cache
        }
        if (function_exists('sg_cachepress_purge_cache')) {
            sg_cachepress_purge_cache(); // SiteGround
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own hook.
        do_action('litespeed_purge_all');
    }

    private static function n($v, int $dec = 0): string
    {
        return number_format_i18n((float) $v, $dec);
    }

    private static function rate($sales, $visitors): string
    {
        return ((float) $visitors > 0) ? self::n(((float) $sales / (float) $visitors) * 100, 1) . '%' : '-';
    }

    public function render(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $o = self::opts();
        $t = self::totals();
        $a = $t['after'];
        $m = $t['measure'];
        $data = get_option(self::DATA, []);
        $cur = is_array($data) ? (string) ($data['currency'] ?? '') : '';
        $tc_cur = is_array($data) ? (string) ($data['tc_currency'] ?? '') : '';
        $woo = self::woo_active();
        $measuring = self::measuring();
        $g = function (array $row, string $k) {
            return $row[$k] ?? 0;
        };
        $page_key = $o['supplied_page'] === 'checkout' ? 'checkout_visitors' : 'cart_visitors';
        $recover_link = add_query_arg(['ccb_recover' => 1], $woo && function_exists('wc_get_checkout_url') ? wc_get_checkout_url() : home_url('/'));
        ?>
        <div class="wrap" style="max-width:900px">
            <h1>Cart Conversion Boost: WooCommerce &amp; Stats</h1>
            <?php if (!empty($_GET['saved'])) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
                <div class="notice notice-success"><p>Saved.</p></div>
            <?php endif; ?>
            <?php if ($measuring) : ?>
                <div class="notice notice-warning"><p><strong>Measure only is on until <?php echo esc_html(wp_date(get_option('date_format'), (int) $o['measure_until'])); ?>.</strong> Cart Conversion Boost is counting your cart visitors and sales, and is not pre-filling or showing pop-ups yet. Your Buy links still go to your checkout.</p></div>
            <?php endif; ?>

            <h2>Your numbers</h2>
            <p>Running totals only. No names, emails or order details are kept here.</p>
            <table class="widefat striped" style="max-width:760px">
                <thead><tr><th></th><th>Before (measure only)</th><th>With Cart Conversion Boost</th></tr></thead>
                <tbody>
                <?php if ($woo) : ?>
                    <tr><td>Visitors to the cart</td><td><?php echo esc_html(self::n($g($m, 'cart_visitors'))); ?></td><td><?php echo esc_html(self::n($g($a, 'cart_visitors'))); ?></td></tr>
                    <tr><td>Visitors to the checkout</td><td><?php echo esc_html(self::n($g($m, 'checkout_visitors'))); ?></td><td><?php echo esc_html(self::n($g($a, 'checkout_visitors'))); ?></td></tr>
                    <tr><td>Checkouts opened pre-filled</td><td>-</td><td><?php echo esc_html(self::n($g($a, 'checkouts_prefilled'))); ?></td></tr>
                    <tr><td>Sales (paid orders)</td><td><?php echo esc_html(self::n($g($m, 'orders'))); ?></td><td><?php echo esc_html(self::n($g($a, 'orders'))); ?></td></tr>
                    <tr><td>Share of <?php echo esc_html($o['supplied_page']); ?> visitors who bought</td><td><?php echo esc_html(self::rate($g($m, 'orders'), $g($m, $page_key))); ?></td><td><?php echo esc_html(self::rate($g($a, 'orders'), $g($a, $page_key))); ?></td></tr>
                    <tr><td><strong>Recovered sales</strong> (left without buying, came back and bought)</td><td>-</td><td><strong><?php echo esc_html(self::n($g($a, 'recovered_orders'))); ?></strong> (<?php echo esc_html(self::n($g($a, 'recovered_marker'))); ?> from your emails, <?php echo esc_html(self::n($g($a, 'recovered_session'))); ?> came back on their own)</td></tr>
                    <tr><td><strong>Recovered revenue</strong></td><td>-</td><td><strong><?php echo esc_html(self::n($g($a, 'recovered_value'), 2) . ' ' . $cur); ?></strong></td></tr>
                <?php endif; ?>
                    <tr><td>Visits from your cart-abandon emails</td><td>-</td><td><?php echo esc_html(self::n($g($a, 'recover_visits'))); ?></td></tr>
                    <tr><td>ThriveCart: visitors sent to your checkout</td><td><?php echo esc_html(self::n($g($m, 'tc_sent'))); ?></td><td><?php echo esc_html(self::n($g($a, 'tc_sent'))); ?> (<?php echo esc_html(self::n($g($a, 'tc_prefilled'))); ?> pre-filled)</td></tr>
                    <tr><td>ThriveCart: sales seen on your thank-you page</td><td><?php echo esc_html(self::n($g($m, 'tc_orders'))); ?></td><td><?php echo esc_html(self::n($g($a, 'tc_orders'))); ?></td></tr>
                    <tr><td>ThriveCart: recovered sales and revenue</td><td>-</td><td><?php echo esc_html(self::n($g($a, 'tc_recovered_orders')) . ' / ' . self::n($g($a, 'tc_recovered_value'), 2) . ' ' . $tc_cur); ?></td></tr>
                </tbody>
            </table>
            <?php if ($o['baseline'] === 'supplied' && $o['supplied_visitors'] !== '' && $o['supplied_sales'] !== '') : ?>
                <p><strong>Your own figures for the month before:</strong> <?php echo esc_html(self::n($o['supplied_visitors'])); ?> <?php echo esc_html($o['supplied_page']); ?> visitors, <?php echo esc_html(self::n($o['supplied_sales'])); ?> sales = <?php echo esc_html(self::rate($o['supplied_sales'], $o['supplied_visitors'])); ?> (supplied by you, not measured by the plugin).</p>
            <?php endif; ?>
            <p class="description">A sale is counted when the order is paid (Processing or Completed). ThriveCart sales can only be seen if ThriveCart sends buyers to a thank-you page on this site ("Send them to a URL" in your ThriveCart product).</p>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="cpccb_stats_save">
                <?php wp_nonce_field('cpccb_stats_save'); ?>

                <h2>Recovered sales: one thing to add to your emails</h2>
                <p>Add <code>ccb_recover=1</code> to every link in your cart-abandon emails. It tells the plugin that the visitor came back from one of those emails, so their order can be counted as a recovered sale. Add your email tool's name and email merge fields too, so the checkout is pre-filled again on any device:</p>
                <p><input type="text" readonly class="large-text code" onclick="this.select()" value="<?php echo esc_attr($recover_link . '&tve_name=[first name]&email=[email]'); ?>"></p>
                <p class="description">Replace [first name] and [email] with your email tool's merge fields. Never use <code>name=</code> in a link; WordPress reserves it.</p>

                <?php if ($woo) : ?>
                <h2>WooCommerce</h2>
                <table class="form-table" role="presentation">
                    <tr><th scope="row">Pop-up on Add to cart buttons</th><td>
                        <label>Pop-up number <input type="number" min="0" step="1" name="woo_popup" value="<?php echo esc_attr((string) $o['woo_popup']); ?>" style="width:80px"></label>
                        <p class="description">0 = off. Enter the number of one of your "Buy" Button Pop-ups (the 1 in <code>#ccb-popup-1</code>). A new visitor who clicks a WooCommerce Add to cart button sees that pop-up first, then carries on. A visitor you already know never sees it, and is only added to your cart-abandon list once per visit.<?php echo self::IS_PRO ? '' : ' In the free version this works for the one product in your Products list (save its address with <code>?add-to-cart=</code> and the product number).'; ?></p>
                    </td></tr>
                    <tr><th scope="row">Start from an empty cart</th><td>
                        <label><input type="checkbox" name="empty_cart" value="1" <?php checked(!empty($o['empty_cart'])); ?>> When a Cart Conversion Boost URL goes to a WooCommerce add-to-cart address, empty the cart first</label>
                        <p class="description">For sales pages that sell one product. Stops a second click from making the quantity 2.</p>
                    </td></tr>
                </table>
                <p class="description">Your checkout is pre-filled by writing the name and email into WooCommerce's own session, which WooCommerce keeps for 2 days. Logged-in customers are never changed, and nor is anything a buyer has already typed, unless a different person signs up on the same device within those 2 days. To send a Buy button straight to the checkout with a product, save an address like <code><?php echo esc_html(function_exists('wc_get_checkout_url') ? wc_get_checkout_url() : home_url('/checkout/')); ?>?add-to-cart=123</code> in your Products list.</p>
                <?php endif; ?>

                <h2>A true before-and-after picture (optional)</h2>
                <p>This is optional. It is here to give you a true before-and-after picture: how many of your cart visitors bought before Cart Conversion Boost, and how many buy with it. Pick one way, or skip it.</p>
                <p><label><input type="radio" name="baseline" value="" <?php checked($o['baseline'], ''); ?>> Skip this</label></p>
                <p><label><input type="radio" name="baseline" value="measure" <?php checked($o['baseline'], 'measure'); ?>> <strong>a) Measure only for 2 weeks.</strong> The plugin counts your cart visitors and sales for 14 days without pre-filling or showing pop-ups, then switches itself on.</label>
                <?php if ($o['baseline'] === 'measure' && (int) $o['measure_from']) : ?>
                    <br><span class="description">Started <?php echo esc_html(wp_date(get_option('date_format'), (int) $o['measure_from'])); ?>, <?php echo $measuring ? 'ends' : 'ended'; ?> <?php echo esc_html(wp_date(get_option('date_format'), (int) $o['measure_until'])); ?>.</span>
                    <?php if ($measuring) : ?><br><label><input type="checkbox" name="measure_end" value="1"> End measure only now and switch Cart Conversion Boost on</label><?php endif; ?>
                <?php endif; ?></p>
                <p><label><input type="radio" name="baseline" value="supplied" <?php checked($o['baseline'], 'supplied'); ?>> <strong>b) Give your own figures for the month before you installed Cart Conversion Boost.</strong></label></p>
                <table class="form-table" role="presentation" style="margin-left:24px">
                    <tr><th scope="row">Total unique visitors to your cart</th><td>
                        <input type="number" min="0" step="1" name="supplied_visitors" value="<?php echo esc_attr($o['supplied_visitors']); ?>">
                        <p class="description">From Google Analytics, for that month. This must be visitors to your <strong>cart</strong>, not to your whole site. If your Buy buttons skip the cart and go straight to the checkout, give checkout visitors and choose "checkout" below.</p>
                        <label><input type="radio" name="supplied_page" value="cart" <?php checked($o['supplied_page'], 'cart'); ?>> cart page</label> &nbsp; <label><input type="radio" name="supplied_page" value="checkout" <?php checked($o['supplied_page'], 'checkout'); ?>> checkout page</label>
                    </td></tr>
                    <tr><th scope="row">Total number of sales</th><td><input type="number" min="0" step="1" name="supplied_sales" value="<?php echo esc_attr($o['supplied_sales']); ?>"><p class="description">For the same month.</p></td></tr>
                </table>

                <h2>Share your totals with Cart Conversion Boost (optional)</h2>
                <p><label><input type="checkbox" name="share" value="1" <?php checked(!empty($o['share'])); ?>> Share my site's totals with Cart Conversion Boost</label></p>
                <p class="description">Off unless you tick it. Once a week the plugin then sends: your site address, the plugin version, the totals on this page (visitors, sales, recovered sales and recovered revenue, with your currency) and your before figures. It never sends anything about your visitors or customers: no names, no emails, no order details. Untick it at any time to stop.</p>

                <p class="description">If your site uses a page cache, saving this page asks it to clear. If a change does not show for visitors, clear your page cache by hand.</p>
                <?php submit_button('Save'); ?>
            </form>
        </div>
        <?php
    }
}
