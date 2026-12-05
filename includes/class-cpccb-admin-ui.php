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
        $settings = $this->settings->get_settings();
        $products = $settings['products'];
        if (count($products) == 0) {
            $products = [['name' => '', 'url' => '', 'uuid' => '']];
        }
        ?>

        <div class="wrap">
            <div>
                <img src="<?php echo esc_url(CPCCB_REDIRECTOR_URL) ?>assets/images/logo.png" alt="Plugin Logo"
                     width="300">
            </div>

            <form method="post" action="options.php">
                <?php settings_fields('cpccb_settings_group'); ?>

                <table class="form-table" id="cpccb-products-table">
                    <tbody>

                    <tr>
                        <th scope="row">Enable Cart Conversion Boost</th>
                        <td>
                            <label>
                                <input type="checkbox" name="cpccb_redirector_settings[enabled]" value="1"
                                        <?php checked($settings['enabled'], true); ?>>
                                Enable plugin
                            </label>

                        </td>
                    </tr>
                    <tr>
                        <th scope="row"></th>
                        <td>
                            <p>How to use Cart Conversion Boost plugin - <a
                                        href="https://cartconversionboost.com/how-to-use-cart-conversion-boost-plugin/"
                                        target="_blank">Watch
                                    this quick video</a></p>
                        </td>
                    </tr>

                    <tr>
                        <td colspan="2">
                            <hr style="border-top: 1px solid #ccd0d4; margin: 10px 0;">
                        </td>
                    </tr>

                    <tr>
                        <th scope="row">Auto-Fill ThriveCart Links with Visitor's Name &amp; Email</th>
                        <td>
                            <label>
                                <input type="checkbox" name="cpccb_redirector_settings[tve_inject_enabled]" value="1"
                                        <?php checked(!empty($settings['tve_inject_enabled']), true); ?>>
                                Enable this feature
                            </label>

                            <div style="margin-top: 12px; padding: 12px 15px; background: #f0f6fc; border-left: 4px solid #0073aa; max-width: 640px; font-size: 13.5px; line-height: 1.6;">
                                <strong>What does this do?</strong><br><br>
                                If you have a 3-step funnel ie <br>
                                1. Squeeze / Lead-magnet optin page / form, that leads to... <br>
                                2. Sales page, that leads to... <br>
                                3. ThriveCart shopping page...<br>
                                <br>
                                ... then this is for you.<br>
                                <br>
                                When a visitor lands on that sales page, after the optin, with their <strong>name and
                                    email in the URL</strong>,
                                this feature automatically adds their name and email
                                to the links on your sales page that go to your <strong>ThriveCart Product URL</strong> (the one saved below) or to your <strong>Cart Conversion
                                    Boost URL</strong> - so when they click your "Buy Now"
                                button, the ThriveCart cart page is
                                pre-filled for them. &nbsp; Smoother flow = More sales<br><br>

                                This means your visitors <strong>don't have to type their details again</strong> on the
                                checkout page, which helps increase conversions.<br><br>
                                <b>How To Set Up A 3-Step Funnel</b><br>
                                In your ThriveThemes opt-in form - click on your opt-in form - in the left menu - "After
                                successful submission" - "Redirect to Custom URL", with Target URL as your sales page,
                                and tick / check the "Send form values to thankyou page" option. <br>
                                Then on your sales page, make your "Buy now" links or button link to your ThriveCart
                                Product URL (the one saved below) or to your Cart Conversion Boost URL. For a plain Buy link or button, either works. If your Buy button opens an opt-in instead, that opt-in's Target URL must be your Cart Conversion Boost URL.<br>
                                <br>
                                <b>How To Set Up A 2-Step Funnel</b><br>
                                At the bottom of this page, you generate your CCB URL (your Cart Conversion Boost URL). Paste in your ThriveCart product URL, name the product and hit save.<br>
                                Then, in any opt-in that goes to your ThriveCart product page, paste that CCB URL into the "Target URL" for the opt-in. Then you'll have the lead pre-cart, and the cart form gets pre-filled with name and email.<br>
                                For Thrive forms, also tick / check "Send form values".<br>
                                <br>
                                <b>One product</b><br>
                                This free version works with one product: the one saved below. Its checkout can be on thrivecart.com, on your own checkout domain (for example pay.yourdomain.com), or embedded on one of your pages (save the address of that page as the product's URL). For more than one product, <a <?php echo self::upgrade_link_attrs(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every value is escaped with esc_url() in upgrade_link_attrs() ?> target="_blank">get Cart Conversion Boost Pro</a>.
                            </div>

                            <div style="margin-top: 18px; max-width: 640px;">
                                <strong>Customer Memory Mode:</strong>
                                <div style="margin-top: 8px; display: flex; gap: 0; border: 1px solid #ccd0d4; border-radius: 4px; overflow: hidden; width: fit-content;">
                                    <label style="display:flex; align-items:center; gap:8px; padding: 10px 18px; cursor:pointer; background: <?php echo (!isset($settings['tve_inject_mode']) || $settings['tve_inject_mode'] === 'url') ? '#0073aa; color:#fff;' : '#fff; color:#333;' ?>">
                                        <input type="radio" name="cpccb_redirector_settings[tve_inject_mode]"
                                               value="url"
                                                <?php checked(($settings['tve_inject_mode'] ?? 'url'), 'url'); ?>
                                               style="accent-color:#fff;">
                                        <span>
                                            <strong>URL Mode</strong><br>
                                            <small style="font-weight:normal; opacity:0.85;">Only fills on the page where the URL contains name &amp; email</small>
                                        </span>
                                    </label>
                                    <label style="display:flex; align-items:center; gap:8px; padding: 10px 18px; cursor:pointer; border-left: 1px solid #ccd0d4; background: <?php echo (isset($settings['tve_inject_mode']) && $settings['tve_inject_mode'] === 'session') ? '#0073aa; color:#fff;' : '#fff; color:#333;' ?>">
                                        <input type="radio" name="cpccb_redirector_settings[tve_inject_mode]"
                                               value="session"
                                                <?php checked(($settings['tve_inject_mode'] ?? 'url'), 'session'); ?>
                                               style="accent-color:#fff;">
                                        <span>
                                            <strong>Sitewide Identity Persistence</strong><br>
                                            <small style="font-weight:normal; opacity:0.85;">Remembers visitor across all pages until they close the browser tab or window</small>
                                        </span>
                                    </label>
                                </div>

                                <div style="margin-top: 10px; padding: 10px 14px; background: #fff8e5; border-left: 4px solid #f0b849; max-width: 600px; font-size: 13px; line-height: 1.6;"
                                     id="cpccb-session-note" <?php echo (isset($settings['tve_inject_mode']) && $settings['tve_inject_mode'] === 'session') ? '' : 'style="display:none;"'; ?>>
                                    <strong>Sitewide Identity Persistence Uses Session Memory:</strong> The visitor's name and email are saved for their
                                    entire browsing session.
                                    So even if they navigate to a different page before clicking a ThriveCart link,
                                    their details are still auto-filled.
                                    The details are kept in the visitor's browser session storage, which is cleared when the visitor closes the browser tab or window. (If a sign-up form opens a new tab, they are also kept for up to two minutes so the new tab can pick them up, then deleted.) No
                                    personal data is stored on your server, and nothing is sent to us. This is NOT a cookie.
                                </div>
                            </div>
                        </td>
                    </tr>

                    <tr>
                        <td colspan="2">
                            <hr style="border-top: 1px solid #ccd0d4; margin: 10px 0;">
                        </td>
                    </tr>

                    <tr>
                        <th scope="row">Pre-fill Thrive, Kit and Elementor opt-in forms</th>
                        <td>
                            <label>
                                <input type="checkbox" name="cpccb_redirector_settings[optin_prefill_enabled]" value="1"
                                        <?php checked(!empty($settings['optin_prefill_enabled']), true); ?>>
                                Enable this feature
                            </label>
                            <p class="description" style="max-width: 640px;">When a visitor arrives with their name and email in the link (for example from your emails, ?tve_name=...&amp;email=...), their details are filled into your Thrive Themes, Kit (ConvertKit) and Elementor opt-in forms, including 2-step lightbox / modal / popup opt-ins. First-name boxes get the first name, last-name boxes the last name, and full-name boxes the full name. One click and they're through. Anything the visitor has already typed is never overwritten.<br>
                            With Sitewide Identity Persistence on, it also works on later pages they visit in the same session.</p>
                        </td>
                    </tr>

                    <tr>
                        <td colspan="2">
                            <hr style="border-top: 1px solid #ccd0d4; margin: 10px 0;">
                        </td>
                    </tr>

                    <tr>
                        <th scope="row">Silent opt-in for visitors you already know</th>
                        <td>
                            <label>
                                <input type="checkbox" name="cpccb_redirector_settings[silent_optin_enabled]" value="1"
                                        <?php checked(!empty($settings['silent_optin_enabled']), true); ?>>
                                Enable this feature
                            </label>
                            <p class="description" style="max-width: 640px;">Similar to the 'pre-fill optin' above - but the whole opt-in is invisible. Even after a squeeze page opt-in, or a link from an email which carries their details, it is wise to recapture the name and email <em>if and only if</em> they do click through to cart, in order to follow-up with cart abandonment emails.<br>
                            When a visitor arrives on a sales page with a Buy button popup optin form (Thrive Architect lightbox, a Thrive Leads 2-step lightbox (ThriveBox), a Kit (ConvertKit) modal form opened by a link or button, or an Elementor Pro popup opened by a button), and their name and email are known (whether in the URL or from Sitewide Identity Persistence), then the Buy button can invisibly pre-fill the opt-in and click the button for them. They go straight from visible button to ThriveCart page pre-filled with their name and email address. They are still added to your cart-abandonment email sequence.<br>
                            For visitors where the name and email are as-yet unknown, they will see the opt-in form as normal.<br>
                            The pop-up is also shown as normal (pre-filled where possible) if its form has a tick box, a captcha or a required field we cannot fill, or if it does not lead to your checkout, or if the hidden submit does not go through.<br>
                            <strong>The pop-up form's Target URL (Thrive), redirect address (Kit) or Redirect (Elementor) must be your Cart Conversion Boost URL, or the cart will not be pre-filled.</strong> For Thrive forms, "Send form values" must be ticked.</p>
                            <p style="margin-top: 10px;">
                                <label for="cpccb-silent-message"><strong>Message on the Buy button while the checkout loads:</strong></label><br>
                                <input type="text" id="cpccb-silent-message" class="regular-text" name="cpccb_redirector_settings[silent_optin_message]"
                                       value="<?php echo esc_attr($settings['silent_optin_message'] ?? ''); ?>">
                            </p>
                        </td>
                    </tr>

                    <tr>
                        <td colspan="2">
                            <hr style="border-top: 1px solid #ccd0d4; margin: 10px 0;">
                        </td>
                    </tr>

                    <tr>
                        <th scope="row">"Buy" Button Pop-up</th>
                        <td>
                            <label>
                                <input type="checkbox" name="cpccb_redirector_settings[popup_enabled]" value="1"
                                        <?php checked(!empty($settings['popup_enabled']), true); ?>>
                                Use Cart Conversion Boost's own click-to-open pop-up
                            </label>
                            <p class="description" style="max-width: 640px;">For opt-in forms from Flodesk, MailerLite, Mailchimp, Brevo, form plugins and others, on sites with no pop-up builder. Your Buy button opens a pop-up holding your form; visitors sign up and go straight to your pre-filled checkout, and visitors you already know can skip it (Silent opt-in). Thrive, Elementor Pro and Kit users don't need this.</p>
                            <?php if (!empty($settings['popup_enabled'])): ?>
                                <p><a class="button" href="<?php echo esc_url(admin_url('admin.php?page=cpccb-popups')); ?>">Set up your pop-ups</a></p>
                            <?php endif; ?>
                        </td>
                    </tr>

                    <tr>
                        <td colspan="2">
                            <hr style="border-top: 1px solid #ccd0d4; margin: 10px 0;">
                        </td>
                    </tr>

                    <tr>
                        <th scope="row">Using Kit (ConvertKit) forms</th>
                        <td>
                            <div style="padding: 12px 15px; background: #f0f6fc; border-left: 4px solid #0073aa; max-width: 640px; font-size: 13.5px; line-height: 1.6;">
                                <b>Kit forms (designed in Kit and embedded on your page, or added with the Kit plugin's Form block):</b><br>
                                2-step funnel: in Kit, open your form - Settings - <em>After subscribing</em> - choose <em>Redirect to an external page</em> - and paste your Cart Conversion Boost URL (copy it from below).<br>
                                3-step funnel or "show a message": set Kit to redirect to your sales page, or to show its success message. With <em>Sitewide Identity Persistence</em> on, the Buy links and ThriveCart checkout for your product are pre-filled for the rest of the visit.<br><br>
                                <b>Kit plugin "Form Builder" block:</b><br>
                                Set the block's <em>Redirect</em> setting to your Cart Conversion Boost URL (to go straight to the checkout), or to your sales page. The name and email are passed automatically.<br><br>
                                <b>Names:</b> Kit forms usually ask for a first name only. That's fine - the first name is pre-filled, and if your checkout asks for a last name the buyer types it. If you add a Kit custom field for the last name (key <code>last_name</code>), that is passed too.<br>
                                Kit-hosted landing pages (on Kit's own domain) are not supported - put the Kit form on a page on your own WordPress site.
                            </div>
                        </td>
                    </tr>

                    <tr>
                        <td colspan="2">
                            <hr style="border-top: 1px solid #ccd0d4; margin: 10px 0;">
                        </td>
                    </tr>

                    <tr>
                        <th scope="row">Using Elementor forms</th>
                        <td>
                            <div style="padding: 12px 15px; background: #f0f6fc; border-left: 4px solid #0073aa; max-width: 640px; font-size: 13.5px; line-height: 1.6;">
                                <b>Elementor Pro forms:</b><br>
                                2-step funnel: in your Elementor form, open <em>Actions After Submit</em>, add <em>Redirect</em>, and paste your Cart Conversion Boost URL as the redirect address. The name and email typed into the form are added automatically - no shortcodes needed.<br>
                                3-step funnel: set the form's Redirect to your sales page instead. The visitor arrives there already known, so the Buy links and checkout are pre-filled.<br><br>
                                <b>Buy button that opens an Elementor popup:</b><br>
                                Give the button the <em>Open popup</em> action (Link - Dynamic Tags - Actions - Popup), put your opt-in form in the popup, and set the form's Redirect to your Cart Conversion Boost URL. With Silent opt-in on, a visitor you already know never sees the popup.<br><br>
                                <b>Names:</b> name boxes are recognised by their ID (name, first_name, last_name) or their label (Name, First name, Last name).
                            </div>
                        </td>
                    </tr>

                    <tr>
                        <td colspan="2">
                            <hr style="border-top: 1px solid #ccd0d4; margin: 10px 0;">
                        </td>
                    </tr>

                    <tr>
                        <th scope="row">Other opt-in forms</th>
                        <td>
                            <div style="padding: 12px 15px; background: #f0f6fc; border-left: 4px solid #0073aa; max-width: 640px; font-size: 13.5px; line-height: 1.6;">
                                <b>Flodesk, MailerLite, Mailchimp, Brevo, HubSpot, Contact Form 7, WPForms, Fluent Forms, Gravity Forms, Divi and any other form on your page:</b><br>
                                Set the form to send people to your Cart Conversion Boost URL after they sign up. Cart Conversion Boost reads the name and email as the form is sent, keeps them in the visitor's browser, and the checkout arrives pre-filled. This works for forms that sit on your page; a form shown inside a frame from another website cannot be read.<br><br>
                                <b>Flodesk:</b> in the form's settings choose On success, then Redirect, and paste your Cart Conversion Boost URL. Keep the boxes labelled (for example "First name" and "Email"): Cart Conversion Boost finds them by their labels.<br><br>
                                <b>Mailchimp:</b> its standard embed code opens a new tab when the form is sent. That is fine - Cart Conversion Boost passes the name and email across to the new tab, so the checkout there is pre-filled too.<br><br>
                                <b>ConvertBox:</b> in the box's Actions, redirect to your Cart Conversion Boost URL and turn on passing the form fields in the URL, with the names <code>email</code> and <code>name</code> (or <code>first_name</code> and <code>last_name</code>).
                            </div>
                        </td>
                    </tr>

                    <tr>
                        <td colspan="2">
                            <hr style="border-top: 1px solid #ccd0d4; margin: 10px 0;">
                        </td>
                    </tr>

                    <tr>
                        <th scope="row">Products</th>
                        <td>


                            <div style="margin-bottom: 14px; padding: 12px 15px; background: #f0f6fc; border-left: 4px solid #0073aa; max-width: 640px; font-size: 13.5px; line-height: 1.6;">
                                <b>What to paste in the "Checkout URL" box</b><br>
                                Paste the address of the page where your buyer pays. It is one of these three:<br>
                                <strong>1. A thrivecart.com product page</strong> - paste your product's ThriveCart address, for example <code>https://yourname.thrivecart.com/your-product/</code><br>
                                <strong>2. Your own checkout domain (a subdomain)</strong> - if your ThriveCart checkout runs on your own domain, paste the product's address there, for example <code>https://pay.yourdomain.com/your-product/</code><br>
                                <strong>3. An embedded checkout</strong> - if the ThriveCart cart is embedded on one of your own pages, paste the address of that page, for example <code>https://yourdomain.com/checkout/</code><br>
                                <br>
                                <b>How to use it</b><br>
                                <strong>Step 1.</strong> Type a product name, paste the Checkout URL and click "Save Changes". Your Cart Conversion Boost URL (CCB URL) appears beside it. Click "Copy".<br>
                                <strong>Step 2.</strong> Use the CCB URL wherever you send the buyer to the cart:<br>
                                <strong>If an opt-in form sends the buyer to the cart</strong> (a 2-step funnel, or a pop-up opt-in on your Buy button): paste the CCB URL into the opt-in as its Target URL (Thrive) or redirect address (Kit). For Thrive forms, also tick / check "Send form values". An opt-in must always use the CCB URL, or the cart will not be pre-filled.<br>
                                <strong>If a plain Buy link or button sends the buyer to the cart</strong> (a 3-step funnel): link it to your CCB URL. Linking it straight to the Checkout URL you saved here works too.<br>
                                This is the same for all three kinds of checkout. For an embedded checkout, the CCB URL takes the buyer to your page and the cart on it arrives pre-filled.
                            </div>

                            <div id="cpccb-products-wrapper">

                                <?php
                                $product = $products[0] ?? [];
                                // The link uses the product's permanent number, which never changes.
                                $cpccb_url = home_url('/cpccb/' . (int) ($product['id'] ?? 0)); ?>

                                <div class="cpccb-product-row" style="margin-bottom:10px;">

                                    <input type="text"
                                           name="cpccb_redirector_settings[products][0][name]"
                                           value="<?php echo esc_attr($product['name']); ?>"
                                           placeholder="Product Name"/>

                                    <input type="url"
                                           name="cpccb_redirector_settings[products][0][url]"
                                           value="<?php echo esc_url($product['url']); ?>"
                                           placeholder="Checkout URL"/>

                                    <input type="text"
                                           value="<?php echo empty($product['uuid']) ? 'Will generate after save' : esc_attr($cpccb_url); ?>"
                                           readonly/>

                                    <button type="button"
                                            class="button cpccb-copy-btn"
                                            data-url="<?php echo esc_attr($cpccb_url); ?>">
                                        Copy
                                    </button>

                                    <input type="hidden"
                                           name="cpccb_redirector_settings[products][0][uuid]"
                                           value="<?php echo esc_attr($product['uuid']); ?>">
                                    <?php if (!empty($product['uuid']) && isset($product['id'])): ?>
                                        <input type="hidden"
                                               name="cpccb_redirector_settings[products][0][id]"
                                               value="<?php echo (int) $product['id']; ?>">
                                    <?php endif; ?>
                                </div>


                            </div>

                            <a <?php echo self::upgrade_link_attrs(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every value is escaped with esc_url() in upgrade_link_attrs() ?> target="_blank" class="button"
                               id="cpccb-add-row">
                                + Add Another Product
                            </a>
                            <?php $cpccb_extra = max(0, count($settings['products']) - 1); ?>
                            <?php if ($cpccb_extra > 0): ?>
                                <div style="margin: 12px 0; padding: 10px 14px; background: #fff8e5; border-left: 4px solid #f0b849; max-width: 640px; font-size: 13px; line-height: 1.6;">
                                    <strong><?php echo (int) $cpccb_extra; ?> more <?php echo $cpccb_extra === 1 ? 'product is' : 'products are'; ?> saved from Cart Conversion Boost Pro.</strong>
                                    The free version pre-fills the first product only (the one shown above). Links for the other <?php echo $cpccb_extra === 1 ? 'product' : 'products'; ?> still take buyers to the checkout, without pre-filling.
                                    They are kept, with the same Cart Conversion Boost URLs, for when you go back to Pro.
                                </div>
                            <?php endif; ?>
                            <p class="description" style="max-width: 640px;">Your Cart Conversion Boost URL is permanent.<br>
                            The free version works with one product. Cart Conversion Boost Pro is the same plugin with unlimited products.</p>
                            <?php submit_button(); ?>
                        </td>
                    </tr>

                    </tbody>
                </table>


            </form>

            <?php CPCCB_Greeting::render_help(); ?>

            <a href="https://cartconversionboost.com/plugin-get-video" target="_blank" class="button">
                Download Video of 5 Steps For Best Conversion + Tips
            </a>

            <p style="margin: 24px 0 0; max-width: 640px;">
                <label>
                    <input type="checkbox" id="cpccb-upgrade-prefill" value="1"
                           data-nonce="<?php echo esc_attr(wp_create_nonce('cpccb_upgrade_prefill')); ?>"
                           <?php checked(self::upgrade_prefill_on()); ?>>
                    Fill in my name and email when I open the upgrade page
                </label>
                <br><small style="color:#646970;">On by default. When you click an upgrade link, the Cart Conversion Boost Pro page opens with your name and email already filled in, so you go straight to choosing a plan. Your details are only sent when you click. Untick this if you'd rather type them yourself.</small>
            </p>

        </div>
        <?php
    }


    public function enqueue_assets($hook): void
    {

        // Only load on our plugin page
        if ($hook !== 'toplevel_page_cart-conversion-boost') {
            return;
        }

        wp_enqueue_script(
                'cpccb-admin-js',
                CPCCB_REDIRECTOR_URL . 'assets/js/cpccb-admin.js',
                [],
                filemtime(CPCCB_REDIRECTOR_PATH . '/assets/js/cpccb-admin.js'),
                true
        );

        // Inline JS to toggle session note and radio label colours
        wp_add_inline_script('cpccb-admin-js', "
            document.addEventListener('DOMContentLoaded', function () {
                var radios = document.querySelectorAll('input[name=\"cpccb_redirector_settings[tve_inject_mode]\"]');
                var note   = document.getElementById('cpccb-session-note');
                var labels = document.querySelectorAll('input[name=\"cpccb_redirector_settings[tve_inject_mode]\"]');

                function updateUI(val) {
                    if (note) note.style.display = (val === 'session') ? 'block' : 'none';
                    radios.forEach(function(r) {
                        var lbl = r.closest('label');
                        if (!lbl) return;
                        lbl.style.background = (r.value === val) ? '#0073aa' : '#fff';
                        lbl.style.color      = (r.value === val) ? '#fff'   : '#333';
                    });
                }

                radios.forEach(function(r) {
                    r.addEventListener('change', function() { updateUI(this.value); });
                });

                // Upgrade links: plain, or with the admin's name and email once they tick the box.
                var pre = document.getElementById('cpccb-upgrade-prefill');
                if (pre) {
                    pre.addEventListener('change', function () {
                        var on = pre.checked;
                        document.querySelectorAll('a[data-cpccb-upgrade]').forEach(function (a) {
                            a.href = a.getAttribute(on ? 'data-filled' : 'data-plain');
                        });
                        var body = new URLSearchParams();
                        body.append('action', 'cpccb_upgrade_prefill');
                        body.append('_ajax_nonce', pre.getAttribute('data-nonce'));
                        body.append('on', on ? '1' : '0');
                        fetch(ajaxurl, { method: 'POST', credentials: 'same-origin', body: body });
                    });
                }
            });
        ");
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