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
    const VERSION     = '0.0.31';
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
        // Speed plugins that hold scripts back until the visitor's first click or scroll would
        // leave the Buy links unfilled for that first click. Keep this plugin's scripts out.
        add_filter('rocket_delay_js_exclusions', [__CLASS__, 'speed_exclusions']);    // WP Rocket
        add_filter('litespeed_optm_js_defer_exc', [__CLASS__, 'speed_exclusions']);   // LiteSpeed Cache
        add_filter('perfmatters_delay_js_exclusions', [__CLASS__, 'speed_exclusions']); // Perfmatters
        add_filter('sgo_js_async_exclude', [__CLASS__, 'speed_exclusion_handles']);    // SiteGround Speed Optimizer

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

        // ThriveCart order notifications (webhook) and the shared admin look.
        add_action('rest_api_init', [$this, 'register_rest']);
        // WooCommerce settings now sit on the Settings page and save with it.
        add_filter('pre_update_option_cpccb_redirector_settings', [$this, 'save_from_settings'], 10, 1);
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
            'email_tool'     => '',     // picks the merge fields for the email links
            'tc_secret'      => '',     // ThriveCart secret word (Settings > API & Webhooks > ThriveCart order validation)
        ];
    }

    /**
     * Merge fields for the cart-abandon email link, the same list as the Email Customizer
     * on cartconversionboost.com. 'name' fills tve_name (never name=, which WordPress reserves).
     */
    public static function email_tools(): array
    {
        return [
            'activecampaign'  => ['ActiveCampaign', '%FIRSTNAME%', '%EMAIL%'],
            'aweber'          => ['AWeber', '{{subscriber.first_name}}', '{{subscriber.email}}'],
            'birdsend'        => ['BirdSend', '%contact.first_name%', '%contact.email%'],
            'brevo'           => ['Brevo', '{{contact.FIRSTNAME}}', '{{contact.EMAIL}}'],
            'campaignmonitor' => ['Campaign Monitor', '[firstname]', '[email]'],
            'constantcontact' => ['Constant Contact', '[[firstName]]', '[[emailAddress]]'],
            'drip'            => ['Drip', '{{subscriber.first_name}}', '{{subscriber.email}}'],
            'emailoctopus'    => ['EmailOctopus', '{{FirstName}}', '{{EmailAddress}}'],
            'flodesk'         => ['Flodesk', '{{subscriber.firstName}}', '{{subscriber.email}}'],
            'fluentcrm'       => ['FluentCRM', '{{contact.first_name}}', '{{contact.email}}'],
            'getresponse'     => ['GetResponse', '{{CONTACT `subscriber_first_name`}}', '{{CONTACT `subscriber_email`}}'],
            'hubspot'         => ['HubSpot', '{{contact.firstname}}', '{{contact.email}}'],
            'keap'            => ['Keap', '~Contact.FirstName~', '~Contact.Email~'],
            'kit'             => ['Kit (ConvertKit)', '{{subscriber.first_name}}', '{{subscriber.email_address}}'],
            'mailchimp'       => ['Mailchimp', '*|URL:FNAME|*', '*|URL:EMAIL|*'],
            'mailerlite'      => ['MailerLite', '{$name}', '{$email}'],
            'mailpoet'        => ['MailPoet', '[mailpoet/subscriber-firstname]', '[mailpoet/subscriber-email]'],
            'moosend'         => ['Moosend', '#recipient:name#', '#recipient:email#'],
            'ontraport'       => ['Ontraport', '[First Name]', '[Email]'],
            'sendy'           => ['Sendy', '[Name,fallback=]', '[Email]'],
        ];
    }

    /* ------------------------------------------------------------------ email link markers */

    /** Preset names for links in emails other than cart-abandon emails. */
    const SRC_PRESETS = ['newsletter', 'customers'];
    /** Different names counted in one month before the rest go into 'other'. */
    const SRC_MAX = 10;

    /**
     * A link from a cart-abandon email carries ccb_recover=1. Only the exact value 1 counts:
     * any other value is ignored, so it can never be mistaken for a recovered sale.
     */
    public static function recover_param(): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a public email link; it only marks the visit.
        return isset($_GET['ccb_recover']) && is_scalar($_GET['ccb_recover']) && sanitize_text_field(wp_unslash((string) $_GET['ccb_recover'])) === '1';
    }

    /** A name for any other email (ccb_src=newsletter): lower-case letters, numbers and hyphens, 20 at most. */
    public static function src_label($raw): string
    {
        if (!is_scalar($raw)) {
            return '';
        }
        $l = strtolower(trim((string) $raw));
        $l = preg_replace('/[^a-z0-9-]+/', '-', $l);
        $l = trim(preg_replace('/-+/', '-', $l), '-');
        return substr($l, 0, 20);
    }

    public static function src_param(): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a public email link; it only names the visit.
        return (isset($_GET['ccb_src']) && is_scalar($_GET['ccb_src'])) ? self::src_label(sanitize_text_field(wp_unslash((string) $_GET['ccb_src']))) : '';
    }

    /**
     * A short code for this website, added to its ThriveCart links. One ThriveCart account can sell for
     * several websites; the code tells each site which orders it sent.
     */
    public static function site_code(): string
    {
        return substr(md5((string) wp_parse_url(home_url('/'), PHP_URL_HOST)), 0, 8);
    }

    /** A random reference for one trip to a ThriveCart checkout (no personal data). */
    public static function visit_ref(): string
    {
        return substr(str_replace('-', '', wp_generate_uuid4()), 0, 12);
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
        $recover = self::recover_param();
        $src = $recover ? '' : self::src_param();
        if (self::is_own_site($target)) {
            // WooCommerce site: our own neutral details as well (the receiver and the page script read either).
            $params = CPCCB_Identity::passthrough_params($identity);
            if (self::woo_active()) {
                $params = array_merge(CPCCB_Identity::ccb_params($identity), $params);
            }
            if ($recover) {
                $params['ccb_recover'] = '1';
            } elseif ($src !== '') {
                $params['ccb_src'] = $src;
            }
            return CPCCB_Identity::append(self::fresh($target), $params);
        }
        self::count_sent($target, !CPCCB_Identity::is_empty($identity));
        // A link from an email straight to a CCB URL never shows a page of this site, so the visit is counted here.
        $staff = is_user_logged_in() && current_user_can('manage_options');
        if ($recover && !$staff) {
            self::bump('recover_visits');
        } elseif ($src !== '' && !$staff) {
            self::bump_src('tc_src', $src, 'visits');
        }
        $params = CPCCB_Identity::passthrough_params($identity);
        // ThriveCart hands these back in its order notification, so the sale can be matched to this visit.
        $params['passthrough[ccb_id]'] = self::visit_ref();
        $params['passthrough[ccb_site]'] = self::site_code();
        if ($recover) {
            $params['passthrough[ccb_recover]'] = '1';
        } elseif ($src !== '') {
            $params['passthrough[ccb_src]'] = $src;
        }
        return CPCCB_Identity::append($target, $params);
    }

    /* ------------------------------------------------------------------ counters */

    /** Add to a running total. Totals are kept per month, plus a separate "measure only" set. */
    public static function bump(string $key, float $by = 1, string $bucket = ''): void
    {
        $data = get_option(self::DATA, []);
        if (!is_array($data)) {
            $data = [];
        }
        if ($bucket === '') {
            $bucket = self::measuring() ? 'measure' : gmdate('Y-m');
        }
        if (!isset($data['m'][$bucket][$key]) || !is_numeric($data['m'][$bucket][$key])) {
            $data['m'][$bucket][$key] = 0;
        }
        $data['m'][$bucket][$key] += $by;
        if (empty($data['since'])) {
            $data['since'] = time();
        }
        self::trim_months($data);
        update_option(self::DATA, $data, false);
    }

    /** Keep two years of months (plus the measure-only and test sets). */
    private static function trim_months(array &$data): void
    {
        if (isset($data['m']) && count($data['m']) > 27) {
            $keep = [];
            foreach (['measure', 'test'] as $k) {
                if (isset($data['m'][$k])) {
                    $keep[$k] = $data['m'][$k];
                    unset($data['m'][$k]);
                }
            }
            ksort($data['m']);
            $data['m'] = array_slice($data['m'], -24, null, true) + $keep;
        }
    }

    /**
     * Totals for one email name: 'src' (WooCommerce) or 'tc_src' (ThriveCart), field visits, sales or revenue.
     * More than SRC_MAX names in one month go into 'other'.
     */
    public static function bump_src(string $set, string $label, string $field, float $by = 1, string $bucket = ''): void
    {
        if ($label === '' || !in_array($set, ['src', 'tc_src'], true) || !in_array($field, ['visits', 'sales', 'revenue'], true)) {
            return;
        }
        $data = get_option(self::DATA, []);
        if (!is_array($data)) {
            $data = [];
        }
        if ($bucket === '') {
            $bucket = self::measuring() ? 'measure' : gmdate('Y-m');
        }
        $names = isset($data['m'][$bucket][$set]) && is_array($data['m'][$bucket][$set]) ? $data['m'][$bucket][$set] : [];
        if (!isset($names[$label]) && count($names) >= self::SRC_MAX) {
            $label = 'other';
        }
        $names[$label][$field] = ($names[$label][$field] ?? 0) + $by;
        $data['m'][$bucket][$set] = $names;
        if (empty($data['since'])) {
            $data['since'] = time();
        }
        self::trim_months($data);
        update_option(self::DATA, $data, false);
    }

    /** Totals: 'after' (every month since CCB was switched on) and 'measure' (the measure-only period). */
    public static function totals(): array
    {
        $data = get_option(self::DATA, []);
        $out = ['after' => [], 'measure' => [], 'test' => [], 'months' => [], 'src' => [], 'tc_src' => []];
        if (!is_array($data) || empty($data['m'])) {
            return $out;
        }
        foreach ($data['m'] as $bucket => $row) {
            if (!is_array($row)) {
                continue;
            }
            $to = in_array($bucket, ['measure', 'test'], true) ? $bucket : 'after';
            $flat = [];
            foreach ($row as $k => $v) {
                if (is_array($v)) {
                    // Email names: added up for the Results page only.
                    if ($to === 'after' && in_array($k, ['src', 'tc_src'], true)) {
                        foreach ($v as $label => $f) {
                            foreach ((array) $f as $fk => $fv) {
                                $out[$k][$label][$fk] = ($out[$k][$label][$fk] ?? 0) + (float) $fv;
                            }
                        }
                    }
                    continue;
                }
                $out[$to][$k] = ($out[$to][$k] ?? 0) + $v;
                $flat[$k] = $v;
            }
            if ($to === 'after') {
                $out['months'][$bucket] = $flat;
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
        if ($p && !empty($p['url'])) {
            $q = (string) wp_parse_url($p['url'], PHP_URL_QUERY);
            parse_str($q, $args);
            if (!empty($args['add-to-cart'])) {
                return absint($args['add-to-cart']);
            }
        }
        // No saved product: the product picked on the pop-up's own page ("Which Buy buttons open it").
        $map = self::popup_map();
        return $map ? (int) array_key_first($map) : 0;
    }

    /**
     * Products that have their own pop-up, picked on the pop-up's page: WooCommerce product
     * number => pop-up number. Pro: every pop-up; free: its one pop-up.
     */
    public static function popup_map(): array
    {
        $d = get_option('cpccb_popups', []);
        $items = (is_array($d) && isset($d['items']) && is_array($d['items'])) ? $d['items'] : [];
        ksort($items);
        if (!self::IS_PRO) {
            $items = array_slice($items, 0, 1, true);
        }
        $map = [];
        foreach ($items as $id => $p) {
            $w = is_array($p) ? (string) ($p['attach_woo'] ?? '') : '';
            if (ctype_digit($w) && (int) $w > 0) {
                $map[(int) $w] = (int) $id;
            }
        }
        return $map;
    }

    /** Set (or clear) the pop-up for every Add to basket button, from a pop-up's own page. */
    public static function set_all_popup(int $id, bool $on): void
    {
        $o = self::opts();
        if ($on) {
            $o['woo_popup'] = $id;
        } elseif ((int) $o['woo_popup'] === $id) {
            $o['woo_popup'] = 0;
        } else {
            return;
        }
        update_option(self::OPT, $o, false);
        self::purge_page_cache();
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
        if (self::recover_param() && !$this->is_staff()) {
            self::bump('recover_visits');
            $this->marker_counted = true;
        } elseif (self::src_param() !== '' && !$this->is_staff() && !$this->src_counted) {
            self::bump_src('src', self::src_param(), 'visits');
            $this->src_counted = true;
        }
    }

    private $marker_counted = false;
    private $src_counted = false;

    /** The visit marker and the details in the page address, once per request. */
    private $address_taken = false;
    private function take_address(): void
    {
        if ($this->address_taken) {
            return;
        }
        $this->address_taken = true;
        $marker = self::recover_param();
        $src = $marker ? '' : self::src_param();
        $s = $this->session();
        if ($marker && $s) {
            $this->start_session();
            $s->set('cpccb_marker', 1);
            $this->marker_now = true;
        } elseif ($src !== '' && $s) {
            // The last email name seen in the visit gets the sale (unless it turns out to be a recovered sale).
            $this->start_session();
            $s->set('cpccb_src', $src);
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
        $marker = self::recover_param();

        // A ThriveCart thank-you page: ThriveCart adds the order to the address.
        if (isset($_GET['thrivecart']) && is_array($_GET['thrivecart']) && !empty($_GET['thrivecart']['order_id'])) {
            $this->thrivecart_order(wp_unslash($_GET));
        }
        // phpcs:enable

        // A ThriveCart thank-you page carries ccb_recover back as a plain key: that is the order, not a visit.
        $tc_thanks = isset($_GET['thrivecart']) && is_array($_GET['thrivecart']); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ($marker && !$tc_thanks && !$this->is_staff() && !$this->marker_counted) {
            self::bump('recover_visits');
        } elseif (!$marker && !$tc_thanks && self::src_param() !== '' && !$this->is_staff() && !$this->src_counted) {
            self::bump_src(self::woo_active() ? 'src' : 'tc_src', self::src_param(), 'visits');
            $this->src_counted = true;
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
        } elseif (!empty($_POST['src'])) {
            $s = $this->session();
            $label = self::src_label(sanitize_text_field(wp_unslash($_POST['src'])));
            if ($s && $label !== '') {
                $this->start_session();
                $s->set('cpccb_src', $label);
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
        $src = '';
        if ($s) {
            if ($s->get('cpccb_marker')) {
                $how = 'marker';
            } elseif ($s->get('cpccb_returned')) {
                $how = 'session';
            }
            if ($how === '') {
                // Not a recovered sale: the last email name seen in the visit gets it.
                $src = self::src_label((string) $s->get('cpccb_src'));
            }
            foreach (['cpccb_marker', 'cpccb_returned', 'cpccb_last_view', 'cpccb_seen_cart', 'cpccb_seen_checkout', 'cpccb_prefilled', 'cpccb_src'] as $k) {
                $s->set($k, null);
            }
        }
        $order->update_meta_data('_cpccb_seen', self::measuring() ? 'measure' : '1');
        if ($how !== '') {
            $order->update_meta_data('_cpccb_recovered', $how);
        } elseif ($src !== '') {
            $order->update_meta_data('_cpccb_src', $src);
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
        } else {
            $src = self::src_label((string) $order->get_meta('_cpccb_src'));
            if ($src !== '') {
                self::bump_src('src', $src, 'sales');
                self::bump_src('src', $src, 'revenue', $total);
            }
        }
        $data = get_option(self::DATA, []);
        if (is_array($data) && empty($data['currency'])) {
            $data['currency'] = $order->get_currency();
            update_option(self::DATA, $data, false);
        }
    }

    /** ThriveCart thank-you page on this site: count the order once (by its ThriveCart order number). */
    /** The value of the first key with this name anywhere in a nested array (ThriveCart nests passthrough values). */
    private static function deep_value($arr, string $key): string
    {
        if (!is_array($arr)) {
            return '';
        }
        foreach ($arr as $k => $v) {
            if ((string) $k === $key && is_scalar($v)) {
                return (string) $v;
            }
        }
        foreach ($arr as $v) {
            if (is_array($v)) {
                $found = self::deep_value($v, $key);
                if ($found !== '') {
                    return $found;
                }
            }
        }
        return '';
    }

    /** Where a ThriveCart order is counted: the test set, the measure-only set or this month. */
    private static function tc_bucket(bool $test): string
    {
        if ($test) {
            return 'test';
        }
        return self::measuring() ? 'measure' : gmdate('Y-m');
    }

    /**
     * Count one ThriveCart order, once, whether it is reported by the order notification (webhook)
     * or seen on the seller's thank-you page first.
     *
     * $how: 'hook' or 'thanks'. $marks: ccb (came through CCB), recover ('1' from a cart-abandon email), src (email name).
     * Returns 'counted', 'added' (more revenue on a known order), 'known' or 'duplicate'.
     */
    private static function record_tc_order(string $oid, float $total, array $marks, string $how, string $bucket, string $event = '', string $currency = ''): string
    {
        $data = get_option(self::DATA, []);
        if (!is_array($data)) {
            $data = [];
        }
        $map = isset($data['tc_map']) && is_array($data['tc_map']) ? $data['tc_map'] : [];
        $events = isset($data['tc_events']) && is_array($data['tc_events']) ? $data['tc_events'] : [];
        // Orders seen on the thank-you page before this version.
        $old = isset($data['tc_ids']) && is_array($data['tc_ids']) ? $data['tc_ids'] : [];
        $hash = substr(md5($oid), 0, 12);
        if ($event !== '') {
            $eh = substr(md5($event), 0, 12);
            if (in_array($eh, $events, true)) {
                return 'duplicate';
            }
            $events[] = $eh;
            $data['tc_events'] = array_slice($events, -500);
        }
        if ($currency !== '' && empty($data['tc_currency'])) {
            $data['tc_currency'] = strtoupper(sanitize_key($currency));
        }
        $ccb = !empty($marks['ccb']) || !empty($marks['recover']) || ($marks['src'] ?? '') !== '';
        $recover = !empty($marks['recover']);
        $src = $recover ? '' : (string) ($marks['src'] ?? '');
        $bumps = [];
        $src_bumps = [];

        if (isset($map[$hash]) || in_array($hash, $old, true)) {
            $m = $map[$hash] ?? ['b' => $bucket, 'c' => 1, 'r' => 0, 's' => '', 'w' => 0, 't' => time()];
            $result = 'known';
            if ($how === 'hook' && empty($m['w'])) {
                // Seen on the thank-you page first: only the all-orders figure is new.
                $m['w'] = 1;
                $bumps[] = ['tc_all_orders', 1, $m['b']];
                $bumps[] = ['tc_all_value', $total, $m['b']];
                if (empty($m['c']) && $ccb) {
                    $m['c'] = 1;
                    $m['r'] = $recover ? 1 : 0;
                    $m['s'] = $src;
                    $bumps[] = ['tc_orders', 1, $m['b']];
                    $bumps[] = ['tc_order_value', $total, $m['b']];
                    if ($recover) {
                        $bumps[] = ['tc_recovered_orders', 1, $m['b']];
                        $bumps[] = ['tc_recovered_value', $total, $m['b']];
                    } elseif ($src !== '') {
                        $src_bumps[] = [$src, 'sales', 1, $m['b']];
                        $src_bumps[] = [$src, 'revenue', $total, $m['b']];
                    }
                }
                $result = 'counted';
            } elseif ($how === 'hook' && $event !== '') {
                // A new notification for the same order (an upsell, for example): more revenue, not another sale.
                $bumps[] = ['tc_all_value', $total, $m['b']];
                if (!empty($m['c'])) {
                    $bumps[] = ['tc_order_value', $total, $m['b']];
                }
                if (!empty($m['r'])) {
                    $bumps[] = ['tc_recovered_value', $total, $m['b']];
                } elseif (!empty($m['s'])) {
                    $src_bumps[] = [$m['s'], 'revenue', $total, $m['b']];
                }
                $result = 'added';
            }
            $map[$hash] = $m;
        } else {
            $map[$hash] = ['b' => $bucket, 'c' => $ccb ? 1 : 0, 'r' => $recover ? 1 : 0, 's' => $src, 'w' => $how === 'hook' ? 1 : 0, 't' => time()];
            if ($how === 'hook') {
                $bumps[] = ['tc_all_orders', 1, $bucket];
                $bumps[] = ['tc_all_value', $total, $bucket];
            }
            if ($ccb || $how === 'thanks') {
                // The thank-you page fallback counts every order it sees, as before.
                $map[$hash]['c'] = 1;
                $bumps[] = ['tc_orders', 1, $bucket];
                $bumps[] = ['tc_order_value', $total, $bucket];
            }
            if ($recover) {
                $bumps[] = ['tc_recovered_orders', 1, $bucket];
                $bumps[] = ['tc_recovered_value', $total, $bucket];
            } elseif ($src !== '') {
                $src_bumps[] = [$src, 'sales', 1, $bucket];
                $src_bumps[] = [$src, 'revenue', $total, $bucket];
            }
            $result = 'counted';
        }

        // Keep about 90 days of orders (2,000 at most) so refunds can find them.
        $cut = time() - 90 * DAY_IN_SECONDS;
        $map = array_filter($map, function ($m) use ($cut) {
            return (int) ($m['t'] ?? 0) >= $cut;
        });
        if (count($map) > 2000) {
            $map = array_slice($map, -2000, null, true);
        }
        $data['tc_map'] = $map;
        update_option(self::DATA, $data, false);

        foreach ($bumps as $b) {
            self::bump($b[0], (float) $b[1], $b[2]);
        }
        foreach ($src_bumps as $b) {
            self::bump_src('tc_src', $b[0], $b[1], (float) $b[2], $b[3]);
        }
        return $result;
    }

    /**
     * Remember a ThriveCart product from an order notification and say whether its order counts on this site.
     * A product counts unless it has only ever sold through another website's links, or the seller unticked it.
     * An order sent by another website never counts here.
     */
    private static function tc_product_seen(string $pid, string $name, string $site, bool $test): bool
    {
        $own = self::site_code();
        if ($pid === '') {
            return $site === '' || $site === $own;
        }
        $data = get_option(self::DATA, []);
        if (!is_array($data)) {
            $data = [];
        }
        $list = isset($data['tc_products']) && is_array($data['tc_products']) ? $data['tc_products'] : [];
        $row = isset($list[$pid]) && is_array($list[$pid]) ? $list[$pid] : ['n' => '', 'own' => 0, 'other' => 0, 'man' => null];
        $name = trim(sanitize_text_field($name));
        if ($name !== '') {
            $row['n'] = substr($name, 0, 120);
        }
        if (!$test && $site === $own) {
            $row['own'] = 1;
        } elseif (!$test && $site !== '') {
            $row['other'] = 1;
        }
        $row['t'] = time();
        $list[$pid] = $row;
        if (count($list) > 200) {
            uasort($list, function ($a, $b) {
                return (int) ($b['t'] ?? 0) <=> (int) ($a['t'] ?? 0);
            });
            $list = array_slice($list, 0, 200, true);
        }
        $data['tc_products'] = $list;
        update_option(self::DATA, $data, false);
        if ($site !== '' && $site !== $own) {
            return false;
        }
        return self::tc_product_counts($row);
    }

    /** Ticked: set by the seller, otherwise yes unless only another website has sold it. */
    public static function tc_product_counts(array $row): bool
    {
        if (isset($row['man']) && $row['man'] !== null) {
            return (bool) $row['man'];
        }
        return !empty($row['own']) || empty($row['other']);
    }

    /** A ThriveCart refund: take the amount off the figures the order was counted in. */
    private static function record_tc_refund(string $oid, float $amount, string $event = ''): string
    {
        $data = get_option(self::DATA, []);
        if (!is_array($data)) {
            $data = [];
        }
        $events = isset($data['tc_events']) && is_array($data['tc_events']) ? $data['tc_events'] : [];
        if ($event !== '') {
            $eh = substr(md5($event), 0, 12);
            if (in_array($eh, $events, true)) {
                return 'duplicate';
            }
            $events[] = $eh;
            $data['tc_events'] = array_slice($events, -500);
            update_option(self::DATA, $data, false);
        }
        $hash = substr(md5($oid), 0, 12);
        $m = isset($data['tc_map'][$hash]) && is_array($data['tc_map'][$hash]) ? $data['tc_map'][$hash] : null;
        if (!$m) {
            return 'unknown';
        }
        $b = (string) $m['b'];
        self::bump('tc_refunds', 1, $b);
        self::bump('tc_refund_value', $amount, $b);
        if (!empty($m['w'])) {
            self::bump('tc_all_value', -$amount, $b);
        }
        if (!empty($m['c'])) {
            self::bump('tc_order_value', -$amount, $b);
        }
        if (!empty($m['r'])) {
            self::bump('tc_recovered_value', -$amount, $b);
        } elseif (!empty($m['s'])) {
            self::bump_src('tc_src', (string) $m['s'], 'revenue', -$amount, $b);
        }
        return 'refunded';
    }

    /** Fallback: the buyer lands on the seller's thank-you page with ThriveCart's order details in the address. */
    private function thrivecart_order(array $get): void
    {
        $tc = $get['thrivecart'];
        $oid = sanitize_text_field((string) ($tc['order_id'] ?? ''));
        if ($oid === '' || $this->is_staff()) {
            return;
        }
        // Once ThriveCart's order notifications arrive, they count every order; the thank-you page steps aside.
        $data = get_option(self::DATA, []);
        if (is_array($data) && !empty($data['tc_last']) && time() - (int) $data['tc_last'] < 30 * DAY_IN_SECONDS) {
            return;
        }
        // ThriveCart gives the order total in the smallest unit (cents, pence).
        $total = isset($tc['order_total']) && is_numeric($tc['order_total']) ? ((float) $tc['order_total']) / 100 : 0;
        $site = sanitize_key(self::deep_value($get, 'ccb_site'));
        if ($site !== '' && $site !== self::site_code()) {
            return; // sent by another website on the same ThriveCart account
        }
        $marks = [
            'ccb'     => self::deep_value($get, 'ccb_id') !== '',
            'recover' => self::deep_value($get, 'ccb_recover') === '1',
            'src'     => self::src_label(self::deep_value($get, 'ccb_src')),
        ];
        self::record_tc_order($oid, $total, $marks, 'thanks', self::tc_bucket(false), '', (string) ($tc['order_currency'] ?? ''));
    }

    /* ------------------------------------------------------------------ ThriveCart order notifications */

    /** The address to paste into ThriveCart: Settings > API & Webhooks > Webhooks. */
    public static function webhook_url(): string
    {
        return rest_url('cpccb/v1/thrivecart');
    }

    public function register_rest(): void
    {
        register_rest_route('cpccb/v1', '/thrivecart', [
            'methods'             => ['GET', 'HEAD', 'POST'],
            'callback'            => [$this, 'webhook'],
            // ThriveCart cannot log in; each notification is checked against the seller's secret word instead.
            'permission_callback' => '__return_true',
        ]);
    }

    /**
     * ThriveCart order notification. Always answers 200 quickly, so ThriveCart keeps the webhook switched on.
     * Counts nothing unless the secret word matches the one saved on the Results page.
     */
    public function webhook(\WP_REST_Request $req)
    {
        $reply = function (string $status) {
            return new \WP_REST_Response(['ok' => true, 'status' => $status], 200);
        };
        if ($req->get_method() !== 'POST') {
            return $reply('ready'); // ThriveCart checks the address with HEAD (or GET) before saving it.
        }
        $p = $req->get_params();
        if (!is_array($p) || empty($p['event'])) {
            return $reply('ignored');
        }
        $opts = self::opts();
        $secret = (string) ($opts['tc_secret'] ?? '');
        $given = isset($p['thrivecart_secret']) && is_scalar($p['thrivecart_secret']) ? (string) $p['thrivecart_secret'] : '';
        $data = get_option(self::DATA, []);
        if (!is_array($data)) {
            $data = [];
        }
        if ($secret === '' || $given === '' || !hash_equals($secret, $given)) {
            // Remembered so the Results page can say the secret word is missing or does not match.
            $data['tc_unverified'] = time();
            update_option(self::DATA, $data, false);
            return $reply('secret');
        }
        $account = isset($p['thrivecart_account']) && is_scalar($p['thrivecart_account']) ? sanitize_key((string) $p['thrivecart_account']) : '';
        if ($account !== '') {
            if (empty($data['tc_account'])) {
                $data['tc_account'] = $account;
            } elseif ($data['tc_account'] !== $account) {
                return $reply('account');
            }
        }
        $test = isset($p['mode']) && (string) $p['mode'] === 'test';
        $data['tc_last'] = time();
        $data['tc_last_mode'] = $test ? 'test' : 'live';
        update_option(self::DATA, $data, false);

        $event = sanitize_text_field((string) $p['event']);
        $event_id = isset($p['event_id']) && is_scalar($p['event_id']) ? sanitize_text_field((string) $p['event_id']) : '';
        $oid = isset($p['order_id']) && is_scalar($p['order_id']) ? sanitize_text_field((string) $p['order_id']) : '';
        if ($oid === '' && isset($p['order']['id']) && is_scalar($p['order']['id'])) {
            $oid = sanitize_text_field((string) $p['order']['id']);
        }
        if ($oid === '') {
            return $reply('ignored');
        }
        if ($event === 'order.success') {
            // Which website sent this order? One ThriveCart account can sell for several sites.
            $site = sanitize_key(self::deep_value($p, 'ccb_site'));
            $pid = isset($p['base_product']) && is_scalar($p['base_product']) ? sanitize_key((string) $p['base_product']) : '';
            $pname = self::deep_value($p, 'base_product_name');
            if (!self::tc_product_seen($pid, $pname, $site, $test)) {
                return $reply($site !== '' && $site !== self::site_code() ? 'other-site' : 'other-product');
            }
            $cents = isset($p['order']['total']) && is_numeric($p['order']['total']) ? (float) $p['order']['total'] : 0;
            $marks = [
                'ccb'     => self::deep_value($p, 'ccb_id') !== '',
                'recover' => self::deep_value($p, 'ccb_recover') === '1',
                'src'     => self::src_label(self::deep_value($p, 'ccb_src')),
            ];
            $currency = isset($p['currency']) && is_scalar($p['currency']) ? (string) $p['currency'] : '';
            return $reply(self::record_tc_order($oid, $cents / 100, $marks, 'hook', self::tc_bucket($test), $event_id, $currency));
        }
        if ($event === 'order.refund') {
            $cents = isset($p['refund']['amount']) && is_numeric($p['refund']['amount']) ? (float) $p['refund']['amount'] : 0;
            return $reply(self::record_tc_refund($oid, $cents / 100, $event_id));
        }
        return $reply('ignored');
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
            'popups'      => ($woo && !$measuring) ? (object) self::popup_map() : (object) [],
            'product'     => $this->free_product_id(),
            'pro'         => self::IS_PRO,
            'cpccb_base'  => esc_url_raw(home_url('/cpccb/')),
            'tc_hosts'    => $this->tc_hosts(),
            'site'        => self::site_code(),
        ]);
    }

    /** Parts of this plugin's script addresses and inline settings, for the speed plugins' "don't delay" lists. */
    public static function speed_exclusions($list)
    {
        $list = is_array($list) ? $list : (is_string($list) && $list !== '' ? [$list] : []);
        foreach (['cart-conversion-boost/assets/js', 'Cart_Conversion_Boost_Pro/assets/js', 'cpccb_inject_config', 'cpccb_woo_config', 'cpccb-greeting-head-css'] as $part) {
            if (!in_array($part, $list, true)) {
                $list[] = $part;
            }
        }
        return $list;
    }

    /** The same, as script handles (SiteGround Speed Optimizer). */
    public static function speed_exclusion_handles($list)
    {
        $list = is_array($list) ? $list : [];
        foreach (['cpccb-tve-inject', 'cpccb-woo', 'cpccb-greeting'] as $h) {
            if (!in_array($h, $list, true)) {
                $list[] = $h;
            }
        }
        return $list;
    }

    /** ThriveCart checkouts on the seller's own domain (pay.example.com), so their links get the same values. */
    private function tc_hosts(): array
    {
        $all = $this->settings->get_settings();
        $hosts = [];
        foreach ((array) ($all['checkout_domains'] ?? []) as $d) {
            $h = strtolower(trim((string) $d));
            $h = (string) preg_replace('#^https?://#', '', $h);
            $h = (string) preg_replace('#[/:].*$#', '', $h);
            if ($h !== '') {
                $hosts[] = $h;
            }
        }
        return array_values(array_unique($hosts));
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
        add_submenu_page('cart-conversion-boost', 'Results', 'Results', 'manage_options', self::PAGE, [$this, 'render']);
    }

    public function save(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('Not allowed.');
        }
        check_admin_referer('cpccb_stats_save');
        $o = self::opts();
        $in = wp_unslash($_POST);

        // The WooCommerce choices now live on the Settings page (save_from_settings).
        if (isset($in['tc_secret']) && is_string($in['tc_secret']) && trim($in['tc_secret']) !== '') {
            $o['tc_secret'] = trim(sanitize_text_field($in['tc_secret']));
        }
        if (!empty($in['tc_products_present'])) {
            // The seller's ticks: kept only where they differ from what the plugin worked out.
            $data = get_option(self::DATA, []);
            if (is_array($data) && !empty($data['tc_products']) && is_array($data['tc_products'])) {
                $ticked = isset($in['tc_products']) && is_array($in['tc_products']) ? array_map('sanitize_key', array_keys($in['tc_products'])) : [];
                foreach ($data['tc_products'] as $pid => $row) {
                    $row['man'] = null;
                    $auto = self::tc_product_counts($row);
                    $want = in_array((string) $pid, $ticked, true);
                    $data['tc_products'][$pid]['man'] = $want === $auto ? null : ($want ? 1 : 0);
                }
                update_option(self::DATA, $data, false);
            }
        }
        if (!empty($in['tc_secret_clear'])) {
            $o['tc_secret'] = '';
        }
        $tool = isset($in['email_tool']) ? sanitize_key($in['email_tool']) : '';
        $o['email_tool'] = isset(self::email_tools()[$tool]) ? $tool : '';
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
        $view = isset($in['checkout']) ? sanitize_key($in['checkout']) : '';
        wp_safe_redirect(add_query_arg(array_filter(['page' => self::PAGE, 'saved' => 1, 'checkout' => $view]), admin_url('admin.php')));
        exit;
    }

    /**
     * The WooCommerce choices on the Settings page are posted with the main settings form
     * (options.php checks its nonce and the user's rights before saving). Save them here.
     */
    public function save_from_settings($value)
    {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- options.php has already checked the settings form's nonce.
        if (!is_admin() || !current_user_can('manage_options') || !isset($_POST['option_page']) || $_POST['option_page'] !== 'cpccb_settings_group'
            || empty($_POST['cpccb_woo']) || !is_array($_POST['cpccb_woo'])) {
            return $value;
        }
        $o = self::opts();
        $o['woo_popup'] = isset($_POST['cpccb_woo']['woo_popup']) ? absint(wp_unslash($_POST['cpccb_woo']['woo_popup'])) : 0;
        $o['empty_cart'] = !empty($_POST['cpccb_woo']['empty_cart']);
        // phpcs:enable
        update_option(self::OPT, $o, false);
        self::purge_page_cache();
        return $value;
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
        $data = is_array($data) ? $data : [];
        $woo = self::woo_active();
        $measuring = self::measuring();
        $g = function (array $row, string $k) {
            return (float) ($row[$k] ?? 0);
        };
        $all_products = (array) $this->settings->get_products();
        $products = self::IS_PRO ? $all_products : array_slice($all_products, 0, 1);
        $kind = CPCCB_Admin_Screens::checkout_kind($all_products);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- chooses which checkout's numbers to show.
        $want = isset($_GET['checkout']) ? sanitize_key(wp_unslash($_GET['checkout'])) : '';
        $view = $kind === 'both' ? ($want === 'thrivecart' ? 'thrivecart' : ($want === 'woo' ? 'woo' : 'thrivecart')) : $kind;
        $tc = $view === 'thrivecart';
        $cur = $tc ? (string) ($data['tc_currency'] ?? '') : (string) ($data['currency'] ?? '');
        $money = function ($v) use ($cur) {
            return trim(self::n($v, 2) . ' ' . $cur);
        };
        $came_back = $g($a, 'recover_visits');
        if ($tc) {
            $filled = $g($a, 'tc_prefilled');
            $sales = $g($a, 'tc_orders');
            $sales_value = $g($a, 'tc_order_value');
            $rec = $g($a, 'tc_recovered_orders');
            $rec_value = $g($a, 'tc_recovered_value');
            $left = max(0, $g($a, 'tc_sent') - $sales);
            $src = $t['tc_src'];
        } else {
            $filled = $g($a, 'checkouts_prefilled');
            $sales = $g($a, 'orders');
            $sales_value = $g($a, 'order_value');
            $rec = $g($a, 'recovered_orders');
            $rec_value = $g($a, 'recovered_value');
            $left = max(0, $g($a, 'checkout_visitors') - $sales);
            $src = $t['src'];
        }
        ksort($src);
        $src_sales = 0;
        $src_value = 0;
        foreach ($src as $row) {
            $src_sales += (float) ($row['sales'] ?? 0);
            $src_value += (float) ($row['revenue'] ?? 0);
        }
        $connected = !empty($data['tc_last']);
        $refused = !empty($data['tc_unverified']) && (int) $data['tc_unverified'] > (int) ($data['tc_last'] ?? 0);
        $tests = $t['test'];
        $page_key = $o['supplied_page'] === 'checkout' ? 'checkout_visitors' : 'cart_visitors';
        $base = $woo && function_exists('wc_get_checkout_url') ? wc_get_checkout_url() : home_url('/');
        $tools = self::email_tools();
        $tool = isset($tools[$o['email_tool']]) ? $o['email_tool'] : '';
        $first = $tool ? $tools[$tool][1] : '[first name]';
        $mail = $tool ? $tools[$tool][2] : '[email]';
        $link_options = [];
        if ($tc || !$woo) {
            $link_options['page'] = 'A page on your site (your sales page, for example)';
        }
        if ($woo && !$tc) {
            $link_options[$base] = 'Your checkout page';
        }
        foreach ($products as $p) {
            if (!empty($p['url']) && isset($p['id'])) {
                $u = home_url('/cpccb/' . (int) $p['id']);
                $link_options[$u] = (string) $p['name'] . ', Cart Conversion Boost URL (' . preg_replace('#^https?://#', '', $u) . ')';
            }
        }
        if ($woo && $tc) {
            $link_options[$base] = 'Your WooCommerce checkout page';
        }
        $link_home = home_url('/');
        $link_base = $link_options ? (string) array_key_first($link_options) : $base;
        if ($link_base === 'page') {
            $link_base = $link_home;
        }
        $nice = function ($ts) {
            return wp_date(get_option('date_format'), (int) $ts);
        };
        ?>
        <div class="wrap ccb-admin">
            <header class="ccb-head">
                <div class="ccb-head-text">
                    <h1>Results</h1>
                    <p class="ccb-intro">How many buyers Cart Conversion Boost sends to your checkout, how many buy, and how many come back from your cart-abandon emails. Totals only: no names, emails or order details are kept.</p>
                </div>
                <?php if ($kind === 'both') : ?>
                    <nav class="ccb-switcher" aria-label="Checkout">
                        <a href="<?php echo esc_url(add_query_arg(['page' => self::PAGE, 'checkout' => 'thrivecart'], admin_url('admin.php'))); ?>"<?php echo $tc ? ' aria-current="page"' : ''; ?>>ThriveCart</a>
                        <a href="<?php echo esc_url(add_query_arg(['page' => self::PAGE, 'checkout' => 'woo'], admin_url('admin.php'))); ?>"<?php echo $tc ? '' : ' aria-current="page"'; ?>>WooCommerce</a>
                    </nav>
                <?php endif; ?>
            </header>
            <?php if (!empty($_GET['saved'])) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
                <div class="notice notice-success is-dismissible"><p>Saved.</p></div>
            <?php endif; ?>
            <?php if ($measuring) : ?>
                <div class="notice notice-warning"><p><strong>Measure only is on until <?php echo esc_html($nice($o['measure_until'])); ?>.</strong> Cart Conversion Boost is counting your checkout visitors and sales, and is not filling in checkouts or showing pop-ups yet. Your Buy links still go to your checkout.</p></div>
            <?php endif; ?>

            <p class="ccb-summary">
                <?php if ($tc) : ?>
                    Since you installed Cart Conversion Boost, <strong><?php echo esc_html(self::n($filled)); ?> buyers</strong> reached your ThriveCart checkout already filled in<?php if ($connected) : ?>, and <strong><?php echo esc_html(self::n($sales)); ?> of them bought</strong><?php endif; ?>.
                    <?php if ($connected || $rec > 0) : ?>Another <strong><?php echo esc_html(self::n($rec)); ?></strong> left without buying, came back from your cart-abandon emails and bought, worth <strong><?php echo esc_html($money($rec_value)); ?></strong>.<?php endif; ?>
                    <?php if (!$connected) : ?>Connect your ThriveCart sales below to see how many of them bought.<?php endif; ?>
                <?php else : ?>
                    Since you installed Cart Conversion Boost, <strong><?php echo esc_html(self::n($filled)); ?> buyers</strong> reached your WooCommerce checkout already filled in, and your shop took <strong><?php echo esc_html(self::n($sales)); ?> paid orders</strong>. Another <strong><?php echo esc_html(self::n($rec)); ?></strong> left without buying, came back and bought, worth <strong><?php echo esc_html($money($rec_value)); ?></strong> (<?php echo esc_html(self::n($g($a, 'recovered_marker'))); ?> of them from your cart-abandon emails).
                <?php endif; ?>
                <?php if ($src_sales > 0) : ?>Your other emails brought back <strong><?php echo esc_html(self::n($src_sales)); ?> more buyers</strong>, worth <strong><?php echo esc_html($money($src_value)); ?></strong>.<?php endif; ?>
            </p>

            <div class="ccb-tiles">
                <div class="ccb-tile"><div class="ccb-tile-k">Checkouts opened filled in</div><div class="ccb-tile-v"><?php echo esc_html(self::n($filled)); ?></div></div>
                <div class="ccb-tile"><div class="ccb-tile-k"><?php echo $tc ? 'Sales from those buyers' : 'Sales (paid orders)'; ?></div><div class="ccb-tile-v"><?php echo ($tc && !$connected) ? '-' : esc_html(self::n($sales)); ?></div><div class="ccb-tile-s"><?php echo ($tc && !$connected) ? 'Connect your ThriveCart sales below' : esc_html($money($sales_value)); ?></div></div>
                <div class="ccb-tile"><div class="ccb-tile-k">Came back from your emails</div><div class="ccb-tile-v"><?php echo esc_html(self::n($came_back)); ?></div></div>
                <div class="ccb-tile ccb-tile-main"><div class="ccb-tile-k">Recovered sales</div><div class="ccb-tile-v"><?php echo esc_html(self::n($rec)); ?></div><div class="ccb-tile-s"><?php echo esc_html($money($rec_value)); ?></div></div>
            </div>
            <p class="ccb-small"><?php echo $tc ? 'ThriveCart sales come from ThriveCart\'s order notifications (set up below), or from your thank-you page until you connect them.' : 'WooCommerce sales count once the order is paid (Processing or Completed).'; ?></p>

            <details>
                <summary>All figures, with before and after</summary>
                <div class="ccb-table-wrap" style="margin-top:10px">
                    <table class="ccb-table" style="background:#fff;border:1px solid #dcdcde;max-width:820px">
                        <thead><tr><th scope="col"></th><th scope="col" class="ccb-num">Before (measure only)</th><th scope="col" class="ccb-num">With Cart Conversion Boost</th></tr></thead>
                        <tbody>
                        <?php
                        $rows = [];
                        if ($tc) {
                            $rows = [
                                ['Visitors sent to your checkout', self::n($g($m, 'tc_sent')), self::n($g($a, 'tc_sent'))],
                                ['Checkouts opened filled in', '-', self::n($filled)],
                                ['Sales from those visitors', self::n($g($m, 'tc_orders')), self::n($sales)],
                                ['Revenue from those sales', $money($g($m, 'tc_order_value')), $money($sales_value)],
                                ['Share who bought', self::rate($g($m, 'tc_orders'), $g($m, 'tc_sent')), self::rate($sales, $g($a, 'tc_sent'))],
                                ['Checkouts left without buying', '-', self::n($left)],
                                ['Came back from your cart-abandon emails', '-', self::n($came_back)],
                                ['Recovered sales', '-', self::n($rec)],
                                ['Recovered revenue', '-', $money($rec_value)],
                                ['Recovery rate (recovered sales / checkouts left)', '-', self::rate($rec, $left)],
                                ['All ThriveCart orders (from notifications)', self::n($g($m, 'tc_all_orders')), self::n($g($a, 'tc_all_orders'))],
                                ['Share of all orders sent by Cart Conversion Boost', '-', self::rate($sales, $g($a, 'tc_all_orders'))],
                                ['Refunds', '-', self::n($g($a, 'tc_refunds')) . ' (' . $money($g($a, 'tc_refund_value')) . ')'],
                            ];
                        } else {
                            $rows = [
                                ['Visitors to the basket', self::n($g($m, 'cart_visitors')), self::n($g($a, 'cart_visitors'))],
                                ['Visitors to the checkout', self::n($g($m, 'checkout_visitors')), self::n($g($a, 'checkout_visitors'))],
                                ['Checkouts opened filled in', '-', self::n($filled)],
                                ['Sales (paid orders)', self::n($g($m, 'orders')), self::n($sales)],
                                ['Revenue', $money($g($m, 'order_value')), $money($sales_value)],
                                ['Share of ' . ($o['supplied_page'] === 'checkout' ? 'checkout' : 'basket') . ' visitors who bought', self::rate($g($m, 'orders'), $g($m, $page_key)), self::rate($sales, $g($a, $page_key))],
                                ['Checkouts left without buying', '-', self::n($left)],
                                ['Came back from your cart-abandon emails', '-', self::n($came_back)],
                                ['Recovered sales', '-', self::n($rec) . ' (' . self::n($g($a, 'recovered_marker')) . ' from your emails, ' . self::n($g($a, 'recovered_session')) . ' came back on their own)'],
                                ['Recovered revenue', '-', $money($rec_value)],
                                ['Recovery rate (recovered sales / checkouts left)', '-', self::rate($rec, $left)],
                            ];
                        }
                        foreach ($rows as $r) : ?>
                            <tr><th scope="row" style="font-weight:400;color:#1d2327"><?php echo esc_html($r[0]); ?></th><td class="ccb-num"><?php echo esc_html($r[1]); ?></td><td class="ccb-num"><?php echo esc_html($r[2]); ?></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($o['baseline'] === 'supplied' && $o['supplied_visitors'] !== '' && $o['supplied_sales'] !== '') : ?>
                    <p>Your own figures for the month before: <?php echo esc_html(self::n($o['supplied_visitors'])); ?> <?php echo esc_html($o['supplied_page'] === 'checkout' ? 'checkout' : 'basket'); ?> visitors, <?php echo esc_html(self::n($o['supplied_sales'])); ?> sales = <?php echo esc_html(self::rate($o['supplied_sales'], $o['supplied_visitors'])); ?> (given by you, not measured by the plugin).</p>
                <?php endif; ?>
            </details>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:24px;display:flex;flex-direction:column;gap:20px">
                <input type="hidden" name="action" value="cpccb_stats_save">
                <input type="hidden" name="checkout" value="<?php echo esc_attr($kind === 'both' ? $view : ''); ?>">
                <?php wp_nonce_field('cpccb_stats_save'); ?>

                <section class="ccb-panel">
                    <h2>Sales from your other emails</h2>
                    <p style="margin:0 0 12px;max-width:760px">Buyers who came back from your newsletter or other emails and bought. Many of them might have bought anyway, so these are not counted as recovered sales.</p>
                    <?php if ($src) : ?>
                        <div class="ccb-table-wrap" style="margin-top:6px">
                            <table class="ccb-table" style="max-width:640px">
                                <thead><tr><th scope="col">Emails</th><th scope="col" class="ccb-num">Visits</th><th scope="col" class="ccb-num">Sales</th><th scope="col" class="ccb-num">Revenue</th></tr></thead>
                                <tbody>
                                <?php foreach ($src as $label => $row) : ?>
                                    <tr><th scope="row" style="font-weight:400;color:#1d2327"><?php echo esc_html((string) $label); ?></th><td class="ccb-num"><?php echo esc_html(self::n($row['visits'] ?? 0)); ?></td><td class="ccb-num"><?php echo esc_html(self::n($row['sales'] ?? 0)); ?></td><td class="ccb-num"><?php echo esc_html($money($row['revenue'] ?? 0)); ?></td></tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else : ?>
                        <p class="ccb-small">Nothing yet. Make a link for your newsletter or other emails below, and these figures fill in as people buy.</p>
                    <?php endif; ?>
                </section>

                <?php if ($kind !== 'woo') : ?>
                <section class="ccb-panel" id="connect">
                    <div class="ccb-panel-top">
                        <h2>Connect your ThriveCart sales</h2>
                        <?php if ($refused) : ?>
                            <span class="ccb-badge ccb-badge-warn">Secret word missing or wrong</span>
                        <?php elseif ($connected) : ?>
                            <span class="ccb-badge ccb-badge-ok">Connected: last order <?php echo esc_html($nice($data['tc_last'])); ?><?php echo ($data['tc_last_mode'] ?? '') === 'test' ? ' (test)' : ''; ?></span>
                        <?php else : ?>
                            <span class="ccb-badge">Waiting for your first order</span>
                        <?php endif; ?>
                    </div>
                    <?php if (!$connected) : ?>
                    <div class="ccb-why">
                        <div><div class="ccb-k">What it does</div><p>ThriveCart tells your site about each completed order. Cart Conversion Boost then counts the sales, revenue and recovered sales from the buyers it sent to your checkout.</p></div>
                        <div><div class="ccb-k ccb-k-why">Why it helps you</div><p>ThriveCart checkouts run off your site, so without this the plugin can't see your sales. With it you get the same numbers as a WooCommerce shop.</p></div>
                    </div>
                    <?php endif; ?>
                    <?php if ($connected) : ?>
                    <p style="margin:12px 0 0">ThriveCart tells this site about each order. Everything is counted automatically.</p>
                    <?php
                    $tc_list = isset($data['tc_products']) && is_array($data['tc_products']) ? $data['tc_products'] : [];
                    $shared = false;
                    foreach ($tc_list as $row) {
                        if (!empty($row['other'])) {
                            $shared = true;
                        }
                    }
                    if ($shared) :
                        uasort($tc_list, function ($a, $b) {
                            return strcasecmp((string) ($a['n'] ?? ''), (string) ($b['n'] ?? ''));
                        }); ?>
                        <details style="margin-top:10px">
                            <summary>Your ThriveCart account also sells for another website. Check which products count here</summary>
                            <input type="hidden" name="tc_products_present" value="1">
                            <table class="ccb-table" style="max-width:640px;margin-top:8px">
                                <thead><tr><th scope="col" style="width:90px">Counts here</th><th scope="col">ThriveCart product</th><th scope="col">How we know</th></tr></thead>
                                <tbody>
                                <?php foreach ($tc_list as $pid => $row) : ?>
                                    <tr>
                                        <td><input type="checkbox" name="tc_products[<?php echo esc_attr((string) $pid); ?>]" value="1" aria-label="<?php echo esc_attr(($row['n'] ?? '') !== '' ? $row['n'] : 'Product ' . $pid); ?> counts here" <?php checked(self::tc_product_counts($row)); ?>></td>
                                        <td><?php echo esc_html(($row['n'] ?? '') !== '' ? $row['n'] : 'Product ' . $pid); ?></td>
                                        <td style="color:#50575e"><?php echo !empty($row['own']) ? 'Sold through this site' : (!empty($row['other']) ? 'Sold through another website' : 'Not sold through any Cart Conversion Boost link yet'); ?><?php echo (isset($row['man']) && $row['man'] !== null) ? ' (changed by you)' : ''; ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                            <p class="ccb-small" style="margin-top:6px">Orders from another website's links never count here. The ticks only decide which other orders count under "All ThriveCart orders". Change one only if this site sells a product some other way, then click Save changes.</p>
                        </details>
                    <?php endif; ?>
                    <details style="margin-top:10px">
                        <summary>Set-up steps and secret word</summary>
                    <?php endif; ?>
                    <ol class="ccb-steps">
                        <li><strong>Copy your webhook URL</strong>
                            <div class="ccb-copyline"><input type="text" readonly id="cpccb-webhook" value="<?php echo esc_attr(self::webhook_url()); ?>" aria-label="Webhook URL" onclick="this.select()"><button type="button" class="ccb-btn-2" data-ccb-copy-from="#cpccb-webhook">Copy</button></div></li>
                        <li><strong>Add it in ThriveCart</strong>
                            <p>In ThriveCart, click your profile picture (top right), then Settings, then API &amp; Webhooks. Under "Webhooks &amp; notifications", click View settings, then "+ Add another webhook". Fill it in like this:</p>
                            <table class="ccb-table" style="max-width:560px;margin-top:8px">
                                <tr><th scope="row" style="width:190px">Webhook name</th><td><code>Cart Conversion Boost</code> (any name works; only you see it)</td></tr>
                                <tr><th scope="row">Webhook URL</th><td>The URL you copied in step 1</td></tr>
                                <tr><th scope="row">Receive results as JSON</th><td>Tick it or leave it: Cart Conversion Boost reads both</td></tr>
                            </table>
                            <p>Then click "Save this webhook".</p></li>
                        <li><label for="cpccb-tc-secret">Paste your ThriveCart secret word</label>
                            <p>Back on ThriveCart's API &amp; Webhooks page, open "ThriveCart order validation" and copy the secret word shown there. Paste it here, then click Save changes at the bottom of this page. Your site uses it to check that each order really came from your ThriveCart account.</p>
                            <input type="password" id="cpccb-tc-secret" name="tc_secret" class="ccb-input" autocomplete="off" value="" placeholder="<?php echo $o['tc_secret'] !== '' ? 'Saved (paste a new one to change it)' : ''; ?>">
                            <?php if ($o['tc_secret'] !== '') : ?>
                                <p class="ccb-small" style="margin-top:6px"><label><input type="checkbox" name="tc_secret_clear" value="1"> Remove the saved secret word</label></p>
                            <?php endif; ?></li>
                        <li><strong>Check it works</strong>
                            <p>Switch your ThriveCart product to test mode and buy it with a test card. Reload this page a minute later: the label at the top of this box now says "Connected", with the date. Test orders are kept apart from your real figures.</p></li>
                    </ol>
                    <?php if ($connected) : ?></details><?php endif; ?>
                    <p class="ccb-small">Only totals are kept. The buyer's details in each notification are not stored.<?php echo $tests ? ' Test orders received: ' . esc_html(self::n($tests['tc_all_orders'] ?? 0)) . ' (kept apart from your figures).' : ''; ?></p>
                </section>
                <?php endif; ?>

                <section class="ccb-panel" id="links">
                    <h2>Your email links</h2>
                    <div class="ccb-why" style="margin-top:12px">
                        <div><div class="ccb-k">What it does</div><p>Gives you a link to put in your emails. When someone clicks it and buys, Results shows which emails brought them back.</p></div>
                        <div><div class="ccb-k ccb-k-why">Why it helps you</div><p>You see what your cart-abandon emails earn you, and what your other emails bring in, as separate numbers.</p></div>
                    </div>
                    <ol class="ccb-steps">
                        <li><label for="cpccb-link-product">Where the link goes</label>
                            <select id="cpccb-link-product" class="ccb-input">
                                <?php foreach ($link_options as $u => $label) : ?>
                                    <option value="<?php echo esc_attr($u); ?>"><?php echo esc_html($label); ?></option>
                                <?php endforeach; ?>
                                <?php if (!$link_options) : ?><option value="<?php echo esc_attr($base); ?>">Your checkout page</option><?php endif; ?>
                            </select>
                            <div id="cpccb-link-page-wrap"<?php echo isset($link_options['page']) ? '' : ' hidden'; ?> style="margin-top:8px">
                                <label class="ccb-label" for="cpccb-link-page">Address of the page</label>
                                <input type="url" id="cpccb-link-page" class="ccb-input" style="max-width:520px" value="<?php echo esc_attr($link_home); ?>" placeholder="<?php echo esc_attr($link_home); ?>">
                                <p class="ccb-small" style="margin-top:6px">Paste the page your email should open, usually your sales page. The Buy links on it then open your checkout filled in.</p>
                            </div></li>
                        <li><label for="cpccb-email-tool">Your email tool</label>
                            <select id="cpccb-email-tool" name="email_tool" class="ccb-input">
                                <option value="" <?php selected($tool, ''); ?>>Choose your email tool...</option>
                                <?php foreach ($tools as $key => $tt) : ?>
                                    <option value="<?php echo esc_attr($key); ?>" data-first="<?php echo esc_attr($tt[1]); ?>" data-email="<?php echo esc_attr($tt[2]); ?>" <?php selected($tool, $key); ?>><?php echo esc_html($tt[0]); ?></option>
                                <?php endforeach; ?>
                                <option value="other" data-first="[first name]" data-email="[email]">Another tool (not listed)</option>
                            </select>
                            <p class="ccb-small" id="cpccb-tool-note"<?php echo $tool ? ' hidden' : ''; ?>>Choose your email tool and the link fills in its merge fields for you. If your tool is not listed, replace [first name] and [email] with its merge fields. Never use name= in a link; WordPress reserves it.</p></li>
                        <li><strong>Which emails is this link for?</strong>
                            <fieldset class="ccb-cards" style="margin-top:8px">
                                <legend class="ccb-sr">Which emails is this link for?</legend>
                                <label class="ccb-card"><input type="radio" name="cpccb_link_kind" value="recover" checked><span><strong>Cart-abandon emails</strong> (recommended)<small>The emails you send to people who left your checkout without buying</small></span></label>
                                <label class="ccb-card"><input type="radio" name="cpccb_link_kind" value="newsletter"><span><strong>Newsletter</strong></span></label>
                                <label class="ccb-card"><input type="radio" name="cpccb_link_kind" value="customers"><span><strong>Past customers</strong></span></label>
                                <label class="ccb-card"><input type="radio" name="cpccb_link_kind" value="other"><span><strong>Something else</strong></span></label>
                            </fieldset>
                            <div id="cpccb-link-custom-wrap" hidden>
                                <label class="ccb-label" for="cpccb-link-custom">Name for these emails</label>
                                <input type="text" id="cpccb-link-custom" class="ccb-input" maxlength="20" style="max-width:260px" placeholder="black-friday">
                                <p class="ccb-small" style="margin-top:6px">Letters and numbers only. This name shows in your Results.</p>
                            </div></li>
                        <li><label for="cpccb-email-link">Copy your link</label>
                            <div class="ccb-copyline"><input type="text" readonly id="cpccb-email-link" data-base="<?php echo esc_attr($link_base); ?>" value="<?php echo esc_attr($link_base . (strpos($link_base, '?') === false ? '?' : '&') . 'ccb_recover=1&tve_name=' . $first . '&email=' . $mail); ?>" onclick="this.select()"><button type="button" class="ccb-btn-2" data-ccb-copy-from="#cpccb-email-link">Copy</button></div></li>
                        <li><strong>Where it goes</strong><p id="cpccb-link-how">Put this link on every button and link in your cart-abandon emails, and nowhere else. Sales from it count as recovered sales.</p></li>
                    </ol>
                    <details>
                        <summary>Why keep them separate?</summary>
                        <p>A recovered sale is someone who left your checkout without buying, then came back from a cart-abandon email and bought. If the cart-abandon link also goes in your newsletter, newsletter buyers are counted as recovered, and that number stops telling you what your cart-abandon emails earn.</p>
                        <p>Every link keeps the name and email merge fields, so the checkout is filled in again on any device.</p>
                    </details>
                    <?php if ($tc) : ?>
                    <details>
                        <summary>Linking straight to your ThriveCart checkout instead?</summary>
                        <p>Add your email tool's merge fields to your ThriveCart product page address like this:</p>
                        <p><code>?passthrough[customer_firstname]=<?php echo esc_html($first); ?>&amp;passthrough[customer_email]=<?php echo esc_html($mail); ?></code></p>
                        <p>In cart-abandon emails, add <code>&amp;passthrough[ccb_recover]=1</code> to the end, so the sale counts as recovered. If your email tool breaks the square brackets, write <code>[</code> as <code>%5B</code> and <code>]</code> as <code>%5D</code>.</p>
                    </details>
                    <?php endif; ?>
                </section>

                <section class="ccb-panel">
                    <h2>A true before-and-after picture <span class="ccb-opt">(optional)</span></h2>
                    <div class="ccb-why" style="margin-top:12px">
                        <div><div class="ccb-k">What it does</div><p>Compares how many checkout visitors bought before Cart Conversion Boost with how many buy now.</p></div>
                        <div><div class="ccb-k ccb-k-why">Why it helps you</div><p>You see the difference on your own shop, not someone else's average.</p></div>
                    </div>
                    <fieldset class="ccb-cards">
                        <legend class="ccb-sr">Choose one</legend>
                        <label class="ccb-card"><input type="radio" name="baseline" value="" <?php checked($o['baseline'], ''); ?>><span><strong>Skip this</strong></span></label>
                        <label class="ccb-card"><input type="radio" name="baseline" value="measure" <?php checked($o['baseline'], 'measure'); ?>><span><strong>Measure for 2 weeks first</strong><small>Counts for 14 days with nothing filled in and no pop-ups, then switches itself on.</small></span></label>
                        <label class="ccb-card"><input type="radio" name="baseline" value="supplied" <?php checked($o['baseline'], 'supplied'); ?>><span><strong>Enter last month's figures</strong><small>Checkout visitors and sales, from Google Analytics or <?php echo $kind === 'woo' ? 'WooCommerce' : 'ThriveCart'; ?>'s reports.</small></span></label>
                    </fieldset>
                    <?php if ($o['baseline'] === 'measure' && (int) $o['measure_from']) : ?>
                        <p class="ccb-small">Started <?php echo esc_html($nice($o['measure_from'])); ?>, <?php echo $measuring ? 'ends' : 'ended'; ?> <?php echo esc_html($nice($o['measure_until'])); ?>.</p>
                        <?php if ($measuring) : ?><p class="ccb-small"><label><input type="checkbox" name="measure_end" value="1"> End measure only now and switch Cart Conversion Boost on</label></p><?php endif; ?>
                    <?php endif; ?>
                    <div id="cpccb-supplied" style="margin-top:14px">
                        <label class="ccb-label" for="cpccb-sup-v">Visitors to your <?php echo $o['supplied_page'] === 'checkout' ? 'checkout' : 'basket'; ?> in the month before you installed Cart Conversion Boost</label>
                        <input type="number" min="0" step="1" id="cpccb-sup-v" name="supplied_visitors" class="ccb-input" style="max-width:200px" value="<?php echo esc_attr($o['supplied_visitors']); ?>">
                        <p class="ccb-small" style="margin-top:6px">Unique visitors to that page only, not your whole site. Which page?
                            <label><input type="radio" name="supplied_page" value="cart" <?php checked($o['supplied_page'], 'cart'); ?>> basket</label>
                            <label style="margin-left:10px"><input type="radio" name="supplied_page" value="checkout" <?php checked($o['supplied_page'], 'checkout'); ?>> checkout</label></p>
                        <label class="ccb-label" for="cpccb-sup-s">Sales in the same month</label>
                        <input type="number" min="0" step="1" id="cpccb-sup-s" name="supplied_sales" class="ccb-input" style="max-width:200px" value="<?php echo esc_attr($o['supplied_sales']); ?>">
                    </div>
                    <p class="ccb-small">Later: fill these in for you by connecting Google Analytics.</p>
                </section>

                <section class="ccb-panel">
                    <h2>Share your totals with us <span class="ccb-opt">(optional)</span></h2>
                    <p style="margin:12px 0 0"><label><input type="checkbox" name="share" value="1" <?php checked(!empty($o['share'])); ?>> Send this page's totals to Cart Conversion Boost once a week</label></p>
                    <p class="ccb-small">Off unless you tick it. Sends your site address, plugin version, the totals on this page and your before figures. Never anything about your visitors or customers, and never the names you give your emails. Untick to stop.</p>
                </section>

                <div class="ccb-save"><?php submit_button('Save changes', 'primary', 'submit', false); ?>
                    <span class="ccb-small" style="margin-left:10px">If your site uses a page cache, saving asks it to clear.</span></div>
            </form>
        </div>
        <?php
    }
}
