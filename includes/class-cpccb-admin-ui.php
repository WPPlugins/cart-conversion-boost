<?php

if (!defined('ABSPATH')) {
    exit;
}

class CPCCB_Admin_UI
{

    private $settings;

    public function __construct()
    {
        $this->settings = new CPCCB_Settings();

        add_action('admin_menu', [$this, 'register_menu']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_frontend_assets']);
        add_action('wp_ajax_cpccb_upgrade_prefill', [$this, 'ajax_upgrade_prefill']);
    }

    /**
     * Upgrade page address.
     *
     * On by default (Duncan's decision, 16 Nov 2026): the link carries the logged-in
     * admin's WordPress first name (or display name) and email, so the upgrade page and
     * checkout arrive pre-filled. Each admin can untick "Fill in my name and email when I
     * open the upgrade page" (stored on their own user account) and the link is then
     * plain. Nothing is sent until they click the link. "tve_name" is used, never "name":
     * WordPress reserves "name" on the front end.
     */
    public const UPGRADE_URL = 'https://cartconversionboost.com/plugin-upgrade/';
    public const UPGRADE_PREFILL_META = 'cpccb_upgrade_prefill';

    public static function upgrade_prefill_on(): bool
    {
        $user_id = get_current_user_id();
        // Not saved yet = on. Only an explicit untick ('0') turns it off.
        return $user_id && get_user_meta($user_id, self::UPGRADE_PREFILL_META, true) !== '0';
    }

    /** The upgrade address with the admin's name and email added (unless they have unticked the box). */
    public static function upgrade_url_filled(): string
    {
        $user = wp_get_current_user();
        if (!$user || !$user->exists()) {
            return self::UPGRADE_URL;
        }
        // First and last name from the WordPress profile. The display name is used only when it
        // looks like a name: on many sites it is the email address or the login name, and then
        // the upgrade page gets the email only (the buyer types their name there).
        $name = trim($user->first_name . ' ' . $user->last_name);
        if ($name === '') {
            $display = trim((string) $user->display_name);
            if ($display !== '' && strpos($display, '@') === false && strcasecmp($display, (string) $user->user_login) !== 0) {
                $name = $display;
            }
        }
        $args = [];
        if ($name !== '') {
            $args['tve_name'] = rawurlencode($name);
        }
        if (is_email($user->user_email)) {
            $args['email'] = rawurlencode($user->user_email);
        }
        return $args ? add_query_arg($args, self::UPGRADE_URL) : self::UPGRADE_URL;
    }

    public static function upgrade_url(): string
    {
        return self::upgrade_prefill_on() ? self::upgrade_url_filled() : self::UPGRADE_URL;
    }

    /** Attributes for an upgrade link, so the tick box can switch it at once without a page reload. */
    public static function upgrade_link_attrs(): string
    {
        return 'href="' . esc_url(self::upgrade_url()) . '"'
            . ' data-cpccb-upgrade="1"'
            . ' data-plain="' . esc_url(self::UPGRADE_URL) . '"'
            . ' data-filled="' . esc_url(self::upgrade_url_filled()) . '"';
    }

    /** Saves the admin's own tick box choice (their user account only). */
    public function ajax_upgrade_prefill(): void
    {
        check_ajax_referer('cpccb_upgrade_prefill');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(null, 403);
        }
        $on = isset($_POST['on']) && sanitize_text_field(wp_unslash($_POST['on'])) === '1';
        update_user_meta(get_current_user_id(), self::UPGRADE_PREFILL_META, $on ? '1' : '0');
        wp_send_json_success(['on' => $on]);
    }

    /**
     * Menu
     */
    public function register_menu(): void
    {
        add_menu_page(
                'Cart Conversion Boost',
                'Cart Conversion Boost',
                'manage_options',
                'cart-conversion-boost',
                [$this, 'render_page'],
                CPCCB_REDIRECTOR_URL . '/assets/images/menu-icon.png',
                25
        );
    }

    /**
     * Register settings (WP API)
     */
    public function register_settings(): void
    {
        register_setting(
                'cpccb_settings_group',
                'cpccb_redirector_settings',
                [$this, 'sanitize_settings']
        );
    }

    /**
     * Sanitize settings
     */
    public function sanitize_settings($input): array
    {
        $clean = [
                'enabled' => !empty($input['enabled']),
                'tve_inject_enabled' => !empty($input['tve_inject_enabled']),
                'optin_prefill_enabled' => !empty($input['optin_prefill_enabled']),
                'tve_inject_mode' => (isset($input['tve_inject_mode']) && $input['tve_inject_mode'] === 'session') ? 'session' : 'url',
                'silent_optin_enabled' => !empty($input['silent_optin_enabled']),
                'popup_enabled' => !empty($input['popup_enabled']),
                'silent_optin_message' => (isset($input['silent_optin_message']) && trim((string) $input['silent_optin_message']) !== '')
                        ? sanitize_text_field($input['silent_optin_message'])
                        : 'One moment - taking you to your order...',
                'products' => []
        ];

        /**
         * Permanent link numbers.
         * A product that is already saved keeps its number (matched by its hidden
         * uuid). A new product gets the next unused number. Numbers are never
         * changed and never handed out twice, so removing a product cannot change
         * the Cart Conversion Boost URL of any other product.
         */
        $existing = $this->settings->get_settings();
        $next_id = (int) $existing['next_product_id'];
        $id_by_uuid = [];
        $uuid_by_id = [];
        foreach ($existing['products'] as $saved) {
            $saved_uuid = (string) ($saved['uuid'] ?? '');
            $uuid_by_id[(int) $saved['id']] = $saved_uuid;
            if ($saved_uuid !== '') {
                $id_by_uuid[$saved_uuid] = (int) $saved['id'];
            }
        }
        $taken = [];

        if (!empty($input['products']) && is_array($input['products'])) {
            // The free version saves one product: the first row of the form.
            foreach (array_slice($input['products'], 0, 1) as $product) {

                if (empty($product['name']) || empty($product['url'])) {
                    continue;
                }

                $uuid = !empty($product['uuid']) ? sanitize_text_field($product['uuid']) : '';
                $posted_id = (isset($product['id']) && is_numeric($product['id'])) ? (int) $product['id'] : null;

                if ($uuid !== '' && isset($id_by_uuid[$uuid]) && !isset($taken[$id_by_uuid[$uuid]])) {
                    $id = $id_by_uuid[$uuid]; // already saved: keep its number
                } elseif ($posted_id !== null && isset($uuid_by_id[$posted_id]) && $uuid_by_id[$posted_id] === '' && !isset($taken[$posted_id])) {
                    $id = $posted_id; // saved by a very old version without a uuid: keep its number
                } else {
                    $id = $next_id; // new product: next unused number
                    $next_id++;
                }
                $taken[$id] = true;

                $clean['products'][] = [
                        'name' => sanitize_text_field($product['name']),
                        'url' => esc_url_raw($product['url']),
                        'uuid' => $uuid !== '' ? $uuid : wp_generate_uuid4(),
                        'id' => $id,
                ];
            }
        }

        /**
         * The free version shows and uses one product (the first in the list). Any
         * other products saved by Cart Conversion Boost Pro are kept as they are,
         * with their link numbers, so they are still there if Pro is activated again.
         */
        foreach (array_slice($existing['products'], 1) as $saved) {
            if (!empty($saved['url']) && !isset($taken[(int) $saved['id']])) {
                $taken[(int) $saved['id']] = true;
                $clean['products'][] = $saved;
            }
        }

        $clean['next_product_id'] = $next_id;

        return $clean;
    }

    /**
     * Render page
     */
    public function render_page(): void
    {
        CPCCB_Admin_Screens::render_settings($this->settings);
    }

    public function enqueue_assets($hook): void
    {
        if ($hook !== 'toplevel_page_cart-conversion-boost') {
            return;
        }
        CPCCB_Admin_Screens::assets();
        // Upgrade links: plain, or with the admin's name and email once they tick the box.
        wp_add_inline_script('cpccb-admin-js', "document.addEventListener('DOMContentLoaded',function(){var pre=document.getElementById('cpccb-upgrade-prefill');if(!pre){return;}pre.addEventListener('change',function(){var on=pre.checked;document.querySelectorAll('a[data-cpccb-upgrade]').forEach(function(a){a.href=a.getAttribute(on?'data-filled':'data-plain');});var body=new URLSearchParams();body.append('action','cpccb_upgrade_prefill');body.append('_ajax_nonce',pre.getAttribute('data-nonce'));body.append('on',on?'1':'0');fetch(ajaxurl,{method:'POST',credentials:'same-origin',body:body});});});");
    }

    /**
     * Enqueue frontend ThriveCart link injection script
     */
    public function enqueue_frontend_assets(): void
    {
        if (is_admin()) {
            return;
        }

        $settings = $this->settings->get_settings();

        // Load whenever the plugin is enabled: the Kit form capture is needed for
        // the /cpccb/ link even when the other front-end features are switched off.
        if (empty($settings['enabled'])) {
            return;
        }

        // Measure only: count, but do not pre-fill or open pop-ups yet.
        if (CPCCB_Woo_Stats::measuring()) {
            return;
        }

        wp_enqueue_script(
                'cpccb-tve-inject',
                CPCCB_REDIRECTOR_URL . 'assets/js/cpccb-tve-inject.js',
                [],
                filemtime(CPCCB_REDIRECTOR_PATH . '/assets/js/cpccb-tve-inject.js'),
                true // load in footer
        );

        // Pass the Cart Conversion Boost URL and the saved product's checkout address to JS.
        // The free version works with one product: the first one in the list.
        $active = $this->settings->get_active_product();
        $products = $active ? [$active] : [];
        $cpccb_urls = [];
        foreach (array_values($products) as $index => $p) {
            if (!empty($p['url'])) {
                $cpccb_urls[] = home_url('/cpccb/' . (int) ($p['id'] ?? $index));
            }
        }

        $product_urls = [];
        foreach ($products as $p) {
            if (!empty($p['url'])) {
                $product_urls[] = $p['url'];
            }
        }

        $mode = isset($settings['tve_inject_mode']) ? $settings['tve_inject_mode'] : 'url';

        wp_localize_script('cpccb-tve-inject', 'cpccb_inject_config', [
                'mode' => $mode,
                'cpccb_urls' => $cpccb_urls,
                'product_urls' => $product_urls, // the saved product: links, embedded / popup checkouts and the silent opt-in
                'links' => !empty($settings['tve_inject_enabled']),
                'optin_prefill' => !empty($settings['optin_prefill_enabled']),
                'silent_optin' => !empty($settings['silent_optin_enabled']),
                'silent_message' => (string) ($settings['silent_optin_message'] ?? ''),
                // How long to wait for the hidden opt-in before showing the lightbox as normal (milliseconds).
                'silent_timeout' => (int) apply_filters('cpccb_silent_optin_timeout', 12000),
                // "Buy" Button Pop-ups: where to fetch a pop-up for a Buy button added after the page loaded.
                'popup_rest' => !empty($settings['popup_enabled']) ? esc_url_raw(rest_url('cpccb/v1/popup/')) : '',
        ]);
    }

}