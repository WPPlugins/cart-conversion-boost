<?php


if (!defined('ABSPATH')) {
    exit;
}

class CPCCB_URL_Handler
{

    private CPCCB_Settings $settings;

    public function __construct()
    {
        $this->settings = new CPCCB_Settings();
        register_activation_hook(CPCCB_REDIRECTOR_FILE, [$this, 'activate']);
        register_deactivation_hook(CPCCB_REDIRECTOR_FILE, [$this, 'deactivate']);
        add_filter('query_vars', [$this, 'register_query_vars']);
        add_action('init', [$this, 'custom_pretty_url']);
        // Priority 1: before WordPress's own "add a trailing slash" redirect (priority 10),
        // so a /cpccb/ link goes to the checkout in one step instead of two.
        add_action('template_redirect', [$this, 'handle_redirect'], 1);

        // Kit plugin "Form Builder" block: it submits through WordPress and then
        // redirects with wp_redirect(), so the name and email can be added here.
        add_filter('wp_redirect', [$this, 'kit_form_builder_redirect'], 20);

        // Elementor Pro forms set to "Redirect" (Actions After Submit): the redirect address is sent
        // back to the browser after the form is processed, so the name and email can be added to it.
        add_action('elementor_pro/forms/new_record', [$this, 'elementor_form_redirect'], 99, 2);
        // Mark each Elementor form with the address it redirects to (used by the silent opt-in).
        add_filter('elementor/widget/render_content', [$this, 'elementor_form_marker'], 10, 2);
    }


    public function register_query_vars($vars)
    {
        $vars[] = 'cpccb_redirect';
        return $vars;
    }

    public function deactivate()
    {
        flush_rewrite_rules();
    }

    public function activate(): void
    {
        $this->custom_pretty_url();
        flush_rewrite_rules();
    }

    public function custom_pretty_url(): void
    {
        add_rewrite_rule(
            '^cpccb/([0-9]+)/?$',
            'index.php?cpccb_redirect=$matches[1]',
            'top'
        );
    }

    /**
     * Main redirect logic for /cpccb/{n} links.
     */
    public function handle_redirect(): void
    {
        // Check query param
        $value = get_query_var('cpccb_redirect');
        if (empty($value) && $value !== '0') {
            return;
        }

        // Check if plugin enabled
        if (!$this->settings->is_enabled()) {
            return;
        }

        // The number in the link is the product's permanent link number (not its
        // position in the list), so removing one product never changes another's link.
        $link_id = (int)$value;
        $products = $this->settings->get_products();

        if (empty($products)) {
            return;
        }

        // Find matching product
        $target_url = '';

        foreach ($products as $product) {
            if (isset($product['id']) && (int)$product['id'] === $link_id && !empty($product['url'])) {
                $target_url = $product['url'];
                break;
            }
        }

        if (empty($target_url)) {
            return; // no match → do nothing
        }

        // Measure only (the optional 2-week 'before' count): send the visitor on, nothing pre-filled.
        if (CPCCB_Woo_Stats::measuring()) {
            CPCCB_Woo_Stats::count_sent($target_url, false);
            // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the site owner's own saved checkout address.
            wp_redirect($target_url);
            exit;
        }

        /**
         * The free version pre-fills one product: the first one in the list.
         * A link for any other saved product (left over from Cart Conversion
         * Boost Pro) still takes the visitor to its checkout, so no sale is
         * lost, but the name and email are not passed through.
         */
        $active = $this->settings->get_active_product();
        if (!$active || (int)$active['id'] !== $link_id) {
            // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- goes to the site owner's own saved ThriveCart checkout address, on another host, so wp_safe_redirect() cannot be used.
            wp_redirect($target_url);
            exit;
        }

        /**
         * Name and email from the URL:
         * - Thrive Themes opt-ins ("Send form values"): tve_name / email, plus any
         *   first_name / last_name fields.
         * - Our own links: ccb_email / ccb_first / ccb_last / ccb_name.
         */
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a public link that carries the visitor's own name and email to the checkout; nothing is saved.
        $identity = CPCCB_Identity::from_request($_GET);

        if (CPCCB_Identity::is_empty($identity)) {
            /**
             * Nothing in the URL (e.g. a Kit form, which redirects without its
             * form values, or a visitor known from earlier in the session).
             * The details are in the visitor's browser session, so hand over to
             * the browser to add them. In Sitewide Identity Persistence mode they
             * are kept for the rest of the session; in URL mode they are cleared.
             */
            $settings = $this->settings->get_settings();
            $keep = ($settings['tve_inject_mode'] ?? 'url') === 'session';
            CPCCB_Woo_Stats::count_sent($target_url, false);
            CPCCB_Identity::render_session_hop(CPCCB_Woo_Stats::fresh($target_url), !$keep);
        }

        /**
         * Build final redirect URL.
         * - Values are URL-encoded, so emails with "+" and names with "&" survive.
         * - Full name, first name and last name are all sent (when known), so
         *   checkouts with one name field and checkouts with first / last name
         *   fields are both pre-filled.
         * - Uses "&" when the saved URL already has a query string (e.g. ?coupon=).
         * - Works for a ThriveCart URL and for the seller's own page with an embedded
         *   ThriveCart checkout (ThriveCart's embed script reads the page's query string).
         */
        $redirect_url = CPCCB_Woo_Stats::final_url($target_url, $identity);

        // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- goes to the site owner's own saved ThriveCart checkout address, on another host, so wp_safe_redirect() cannot be used.
        wp_redirect($redirect_url);
        exit();
    }

    /**
     * Kit "Form Builder" block support.
     *
     * When a Kit Form Builder form is submitted and Kit redirects the visitor:
     * - to a /cpccb/ link or another page on this site: add ccb_* params so the
     *   bridge (or the sales page) knows the name and email;
     * - straight to the ThriveCart checkout saved in the settings: add the
     *   ThriveCart passthrough params directly.
     */
    public function kit_form_builder_redirect($location)
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the Kit plugin's own form post, which Kit has already handled; nothing is saved here.
        if (!is_string($location) || empty($_REQUEST['convertkit']) || !is_array($_REQUEST['convertkit'])) {
            return $location;
        }
        if (!$this->settings->is_enabled()) {
            return $location;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- from_request() picks out the name and email and cleans them (sanitize_email, trimming); they are only added to the redirect address, where they are URL-encoded.
        $identity = CPCCB_Identity::from_request($_REQUEST['convertkit']);
        if (CPCCB_Identity::is_empty($identity)) {
            return $location;
        }

        return $this->bridge_location($location, $identity);
    }

    /**
     * Add the visitor's details to the address an opt-in form sends them to: to a checkout we
     * pre-fill as ThriveCart's own details, and to a Cart Conversion Boost URL or another page on
     * this site as ccb_* details. Any other address is left as it is.
     */
    private function bridge_location(string $location, array $identity): string
    {
        // Straight to the saved product's checkout (on thrivecart.com, on your own
        // checkout domain, or your page with its embedded checkout).
        if ($this->matches_saved_product($location)) {
            return CPCCB_Identity::append($location, CPCCB_Identity::passthrough_params($identity));
        }
        // Free version: only the product saved in the settings.
        if (CPCCB_Identity::is_thrivecart_url($location)) {
            return $location;
        }

        $site_host = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
        $loc_host  = strtolower((string) wp_parse_url($location, PHP_URL_HOST));
        if ($loc_host === '' || $loc_host === $site_host) {
            return CPCCB_Identity::append($location, CPCCB_Identity::ccb_params($identity));
        }

        return $location;
    }

    /**
     * Elementor Pro form, set to "Redirect" after submit.
     *
     * Elementor sends the redirect address back to the browser once the form is processed.
     * Add the name and email typed into the form, the same way as for the Kit Form Builder block:
     * to a Cart Conversion Boost URL or another page on this site as ccb_* details, and to a
     * checkout we pre-fill as ThriveCart's own details.
     */
    public function elementor_form_redirect($record, $ajax_handler): void
    {
        if (!is_object($ajax_handler) || !isset($ajax_handler->data) || !is_array($ajax_handler->data)) {
            return;
        }
        $location = $ajax_handler->data['redirect_url'] ?? '';
        if (!is_string($location) || $location === '' || (isset($ajax_handler->is_success) && !$ajax_handler->is_success)) {
            return;
        }
        if (!$this->settings->is_enabled()) {
            return;
        }
        $fields = (is_object($record) && method_exists($record, 'get')) ? $record->get('fields') : [];
        $identity = self::identity_from_form_fields(is_array($fields) ? $fields : []);
        if (CPCCB_Identity::is_empty($identity)) {
            return;
        }
        $ajax_handler->data['redirect_url'] = $this->bridge_location($location, $identity);
    }

    /**
     * Name and email from a form's fields (Elementor: id, type, title and value of each field).
     * The email is the email-type field; name parts come from the field id, or else its label.
     */
    public static function identity_from_form_fields(array $fields): array
    {
        $map = [];
        foreach ($fields as $key => $field) {
            if (!is_array($field)) {
                continue;
            }
            $value = (isset($field['value']) && is_scalar($field['value'])) ? trim((string) $field['value']) : '';
            if ($value === '') {
                continue;
            }
            $id = strtolower((string) ($field['id'] ?? $key));
            if (!isset($map[$id])) {
                $map[$id] = $value;
            }
            $type = strtolower((string) ($field['type'] ?? ''));
            $title = strtolower(trim((string) ($field['title'] ?? '')));
            if ($type === 'email') {
                if (!isset($map['email'])) {
                    $map['email'] = $value;
                }
            } elseif ($title !== '') {
                if (preg_match('/^(your\s+)?(first|given)\s*name\b/', $title)) {
                    $map['first_name'] = $map['first_name'] ?? $value;
                } elseif (preg_match('/^(your\s+)?(last|family|sur)\s*name\b/', $title)) {
                    $map['last_name'] = $map['last_name'] ?? $value;
                } elseif (preg_match('/^(your\s+)?(full\s+)?name\s*\*?\s*:?$/', $title)) {
                    $map['name'] = $map['name'] ?? $value;
                }
            }
        }
        return CPCCB_Identity::from_request($map);
    }

    /**
     * Add data-cpccb-redirect="(the redirect address)" to each Elementor form set to "Redirect",
     * so the silent opt-in can tell whether a popup's form leads to the checkout.
     */
    public function elementor_form_marker($content, $widget = null)
    {
        if (!is_string($content) || !is_object($widget) || !method_exists($widget, 'get_name') || $widget->get_name() !== 'form') {
            return $content;
        }
        if (!$this->settings->is_enabled()) {
            return $content;
        }
        $settings = method_exists($widget, 'get_settings_for_display') ? $widget->get_settings_for_display() : [];
        $actions = isset($settings['submit_actions']) ? (array) $settings['submit_actions'] : [];
        $redirect = $settings['redirect_to'] ?? '';
        if (!in_array('redirect', $actions, true) || !is_string($redirect) || trim($redirect) === '') {
            return $content;
        }
        return preg_replace('/<form\b/i', '<form data-cpccb-redirect="' . esc_attr(trim($redirect)) . '"', $content, 1);
    }

    private function matches_saved_product(string $url): bool
    {
        $norm = function ($u) {
            $p = wp_parse_url($u);
            return strtolower(($p['host'] ?? '') . rtrim($p['path'] ?? '', '/'));
        };
        // The free version works with one product: the first one in the list.
        $product = $this->settings->get_active_product();
        return $product !== null && $norm($product['url']) === $norm($url);
    }

    /**
     * Kept for backwards compatibility: append ThriveCart passthrough parameters
     * for a single name string and an email.
     */
    public static function add_passthrough(string $url, string $name, string $email): string
    {
        return CPCCB_Identity::append($url, CPCCB_Identity::passthrough_params(['full' => $name, 'email' => $email]));
    }
}
