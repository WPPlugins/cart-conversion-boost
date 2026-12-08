<?php
/**
 * Cart Conversion Boost: the admin screens' shared look, the menu, and the Settings page.
 *
 * Every feature panel has the same parts in the same order: title, What it does,
 * Why it helps you, the switch or control, small print, and set-up detail folded away.
 * Option names and page slugs are unchanged, so old links and saved settings still work.
 */

if (!defined('ABSPATH')) {
    exit;
}

class CPCCB_Admin_Screens
{
    const IS_PRO = false;
    const UPGRADE = 'https://cartconversionboost.com/plugin-upgrade/';
    const VIDEO = 'https://cartconversionboost.com/how-to-use-cart-conversion-boost-plugin/';

    public static function init(): void
    {
        add_action('admin_enqueue_scripts', [__CLASS__, 'assets']);
        add_action('admin_menu', [__CLASS__, 'menu_order'], 999);
    }

    /** Our admin screens, by page slug. */
    public static function is_ours(): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only decides whether to load the admin look.
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        return $page === 'cart-conversion-boost' || $page === 'cpccb-popups' || $page === 'cpccb-stats'
            || (self::IS_PRO && substr($page, -8) === '-license');
    }

    public static function assets(): void
    {
        if (!self::is_ours()) {
            return;
        }
        $base = CPCCB_REDIRECTOR_URL . 'assets/';
        $path = CPCCB_REDIRECTOR_PATH . '/assets/';
        wp_enqueue_style('cpccb-admin', $base . 'css/cpccb-admin.css', [], (string) filemtime($path . 'css/cpccb-admin.css'));
        wp_enqueue_script('cpccb-admin-js', $base . 'js/cpccb-admin.js', [], (string) filemtime($path . 'js/cpccb-admin.js'), true);
    }

    /** Menu: Settings, Pop-ups, Results, Licence, in that order, with plain names. */
    public static function menu_order(): void
    {
        global $submenu;
        if (empty($submenu['cart-conversion-boost']) || !is_array($submenu['cart-conversion-boost'])) {
            return;
        }
        $names = [
            'cart-conversion-boost' => 'Settings',
            'cpccb-popups'          => 'Pop-ups',
            'cpccb-stats'           => 'Results',
        ];
        $order = ['cart-conversion-boost' => 0, 'cpccb-popups' => 1, 'cpccb-stats' => 2];
        $items = [];
        foreach ($submenu['cart-conversion-boost'] as $item) {
            $slug = (string) ($item[2] ?? '');
            if (isset($names[$slug])) {
                $item[0] = $names[$slug];
            } elseif (substr($slug, -8) === '-license') {
                $item[0] = 'Licence';
                $order[$slug] = 3;
            }
            $items[] = $item;
        }
        usort($items, function ($a, $b) use ($order) {
            return ($order[$a[2]] ?? 9) <=> ($order[$b[2]] ?? 9);
        });
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- reorders our own submenu only.
        $submenu['cart-conversion-boost'] = $items;
    }

    public static function upgrade_url(): string
    {
        if (!self::IS_PRO && class_exists('CPCCB_Admin_UI') && method_exists('CPCCB_Admin_UI', 'upgrade_url')) {
            return CPCCB_Admin_UI::upgrade_url();
        }
        return self::UPGRADE;
    }

    /** Attributes for an upgrade link (the free version can fill in the admin's name and email). */
    public static function upgrade_attrs(): string
    {
        if (!self::IS_PRO && class_exists('CPCCB_Admin_UI') && method_exists('CPCCB_Admin_UI', 'upgrade_link_attrs')) {
            return CPCCB_Admin_UI::upgrade_link_attrs();
        }
        return 'href="' . esc_url(self::UPGRADE) . '"';
    }

    /* ------------------------------------------------------------ pieces */

    private static function what_why(string $what, string $why): void
    {
        ?>
        <div class="ccb-why">
            <div><div class="ccb-k">What it does</div><p><?php echo wp_kses_post($what); ?></p></div>
            <div><div class="ccb-k ccb-k-why">Why it helps you</div><p><?php echo wp_kses_post($why); ?></p></div>
        </div>
        <?php
    }

    /** A panel title with its On/Off switch. */
    private static function switch_top(string $title, string $name, bool $on, string $key): void
    {
        $id = 'ccb-sw-' . $key;
        ?>
        <div class="ccb-panel-top">
            <h2 id="<?php echo esc_attr($id); ?>-t"><?php echo esc_html($title); ?></h2>
            <label class="ccb-switch"><input type="checkbox" name="<?php echo esc_attr($name); ?>" value="1" data-ccb-switch="<?php echo esc_attr($key); ?>" aria-labelledby="<?php echo esc_attr($id); ?>-t" <?php checked($on); ?>> <span class="ccb-switch-text"><?php echo $on ? 'On' : 'Off'; ?></span></label>
        </div>
        <?php
    }

    private static function state(bool $on, string $key = ''): string
    {
        return '<span class="' . ($on ? 'ccb-on' : 'ccb-off') . '"' . ($key !== '' ? ' data-ccb-state="' . esc_attr($key) . '"' : '') . '>' . ($on ? 'On' : 'Off') . '</span>';
    }

    /** Which checkout the site sells through: 'woo', 'thrivecart' or 'both'. */
    public static function checkout_kind(array $products): string
    {
        $woo = class_exists('WooCommerce');
        $home = wp_parse_url(home_url('/'), PHP_URL_HOST);
        $off_site = false;
        foreach ($products as $p) {
            $host = wp_parse_url((string) ($p['url'] ?? ''), PHP_URL_HOST);
            if ($host && $host !== $home) {
                $off_site = true;
            }
        }
        if (!$woo) {
            return 'thrivecart';
        }
        return $off_site ? 'both' : 'woo';
    }

    /* ------------------------------------------------------------ Settings */

    /**
     * The Settings page. $settings is the plugin's settings object (get_settings(), get_products()).
     */
    public static function render_settings($settings_obj): void
    {
        $settings = $settings_obj->get_settings();
        $all_products = (array) ($settings['products'] ?? []);
        $products = self::IS_PRO ? $all_products : array_slice($all_products, 0, 1);
        $shown = $products ?: [['name' => '', 'url' => '', 'uuid' => '']];
        $kind = self::checkout_kind($all_products);
        $woo = class_exists('WooCommerce');
        $tc_words = $kind !== 'woo';
        $woo_o = class_exists('CPCCB_Woo_Stats') ? CPCCB_Woo_Stats::opts() : ['woo_popup' => 0, 'empty_cart' => false];
        $popups = [];
        $pd = get_option('cpccb_popups', []);
        if (is_array($pd) && !empty($pd['items']) && is_array($pd['items'])) {
            foreach ($pd['items'] as $pid => $p) {
                $popups[(int) $pid] = (is_array($p) && ($p['name'] ?? '') !== '') ? (string) $p['name'] : 'Pop-up ' . (int) $pid;
            }
            ksort($popups);
        }
        $count = count($products);
        $mode = ($settings['tve_inject_mode'] ?? 'url') === 'session' ? 'session' : 'url';
        $woo_on = (int) $woo_o['woo_popup'] > 0 || !empty($woo_o['empty_cart']);
        $kind_name = ['woo' => 'WooCommerce', 'thrivecart' => 'ThriveCart', 'both' => 'ThriveCart and WooCommerce'][$kind];
        ?>
        <div class="wrap ccb-admin">
            <form method="post" action="options.php">
                <?php settings_fields('cpccb_settings_group'); ?>
                <header class="ccb-head">
                    <div class="ccb-head-text">
                        <h1><?php echo self::IS_PRO ? 'Cart Conversion Boost Pro' : 'Cart Conversion Boost'; ?></h1>
                        <p class="ccb-intro">Your visitors give you their name and email on an opt-in form. Cart Conversion Boost (<strong>CCB</strong>) carries those details to your checkout, so it opens already filled in. Fewer boxes to type means fewer people give up at the checkout.</p>
                        <p style="margin:10px 0 0"><a href="<?php echo esc_url(self::VIDEO); ?>" target="_blank" rel="noopener">Watch the set-up video</a></p>
                    </div>
                    <div class="ccb-status">
                        <div class="ccb-box">
                            <div class="ccb-box-label" id="ccb-plugin-l">Plugin</div>
                            <label class="ccb-switch" style="margin-top:4px"><input type="checkbox" name="cpccb_redirector_settings[enabled]" value="1" data-ccb-switch="enabled" aria-labelledby="ccb-plugin-l" <?php checked(!empty($settings['enabled'])); ?>> <span class="ccb-switch-text"><?php echo !empty($settings['enabled']) ? 'On' : 'Off'; ?></span></label>
                        </div>
                        <div class="ccb-box">
                            <div class="ccb-box-label">Your checkout</div>
                            <div class="ccb-box-value"><?php echo esc_html($kind_name); ?></div>
                            <div class="ccb-box-small"><?php echo $kind === 'thrivecart' ? 'From your checkout links' : 'Found on this site'; ?></div>
                        </div>
                    </div>
                </header>
                <?php if (!empty($_GET['settings-updated'])) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only shows a notice. ?>
                    <div class="notice notice-success is-dismissible" style="margin-top:16px"><p>Saved.</p></div>
                <?php endif; ?>

                <div class="ccb-layout">
                    <nav class="ccb-index" aria-label="Features">
                        <div class="ccb-index-title">On this page</div>
                        <a href="#remember">Remember visitors <?php echo self::state(!empty($settings['tve_inject_enabled']), 'links'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from fixed text. ?></a>
                        <a href="#links">Your checkout links <span class="ccb-off"><?php echo $count ? esc_html($count . ' product' . ($count === 1 ? '' : 's')) : 'Needs setting up'; ?></span></a>
                        <a href="#fill">Fill in opt-in forms <?php echo self::state(!empty($settings['optin_prefill_enabled']), 'fill'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></a>
                        <a href="#skip">Silent opt-in: skip the form for people you know <?php echo self::state(!empty($settings['silent_optin_enabled']), 'silent'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></a>
                        <a href="#popup">Buy-button pop-up <?php echo self::state(!empty($settings['popup_enabled']), 'popup'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></a>
                        <?php if ($woo) : ?>
                            <a href="#woo">WooCommerce <?php echo self::state($woo_on); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></a>
                        <?php endif; ?>
                        <a href="#greet">Greet visitors by name <span class="ccb-off">Shortcodes</span></a>
                        <a href="#guides" class="ccb-index-last">Set-up guides for your tools</a>
                    </nav>

                    <div class="ccb-main">

                        <section id="remember" class="ccb-panel">
                            <?php self::switch_top('Remember visitors', 'cpccb_redirector_settings[tve_inject_enabled]', !empty($settings['tve_inject_enabled']), 'links'); ?>
                            <?php self::what_why(
                                'Keeps a visitor\'s name and email for their whole visit, not only the page they landed on, and adds them to the Buy links on your pages.',
                                'If a buyer reads a few more pages before clicking Buy, their checkout is still filled in.'
                            ); ?>
                            <fieldset class="ccb-cards">
                                <legend class="ccb-sr">How long to remember them</legend>
                                <label class="ccb-card"><input type="radio" name="cpccb_redirector_settings[tve_inject_mode]" value="session" <?php checked($mode, 'session'); ?>><span><strong>Whole visit</strong> (recommended)<small>Until they close the browser tab</small></span></label>
                                <label class="ccb-card"><input type="radio" name="cpccb_redirector_settings[tve_inject_mode]" value="url" <?php checked($mode, 'url'); ?>><span><strong>This page only</strong><small>Only where the link carries their name and email</small></span></label>
                            </fieldset>
                            <p class="ccb-small">Privacy: details stay in the visitor's own browser and are cleared when they close the tab. Nothing is stored on your server or sent to us. No cookies.<?php echo $woo ? ' On a WooCommerce shop the name and email are also handed to WooCommerce\'s own customer session, so its checkout can fill them in.' : ''; ?></p>
                        </section>

                        <section id="links" class="ccb-panel">
                            <h2>Your checkout links</h2>
                            <?php self::what_why(
                                'Gives each product a Cart Conversion Boost URL (CCB URL) that opens your checkout with the buyer\'s name and email filled in.',
                                'Use the CCB URL as the destination of any opt-in that leads to a sale. You get the lead before the checkout, and the buyer types nothing twice.'
                            ); ?>
                            <div class="ccb-table-wrap">
                                <table class="ccb-table ccb-products">
                                    <thead><tr><th scope="col">Product name</th><th scope="col">Checkout address</th><th scope="col">CCB URL</th><th scope="col"><span class="ccb-sr">Actions</span></th></tr></thead>
                                    <tbody id="cpccb-products-wrapper">
                                    <?php foreach ($shown as $index => $product) :
                                        $num = (int) ($product['id'] ?? $index);
                                        $url = home_url('/cpccb/' . $num);
                                        $field = 'cpccb_redirector_settings[products][' . (int) $index . ']'; ?>
                                        <tr class="cpccb-product-row">
                                            <td><input type="text" name="<?php echo esc_attr($field); ?>[name]" value="<?php echo esc_attr((string) ($product['name'] ?? '')); ?>" aria-label="Product name" placeholder="Product name"></td>
                                            <td><input type="url" name="<?php echo esc_attr($field); ?>[url]" value="<?php echo esc_attr((string) ($product['url'] ?? '')); ?>" aria-label="Checkout address" placeholder="https://"></td>
                                            <td style="white-space:nowrap">
                                                <?php if (!empty($product['uuid'])) : ?>
                                                    <code><?php echo esc_html(preg_replace('#^https?://#', '', $url)); ?></code>
                                                    <button type="button" class="ccb-btn-2 cpccb-copy-btn" data-url="<?php echo esc_attr($url); ?>" style="margin-left:6px">Copy</button>
                                                <?php else : ?>
                                                    <span class="ccb-off">Made when you save</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if (self::IS_PRO) : ?><button type="button" class="ccb-link-del cpccb-remove-row">Remove</button><?php endif; ?>
                                                <input type="hidden" name="<?php echo esc_attr($field); ?>[uuid]" value="<?php echo esc_attr((string) ($product['uuid'] ?? '')); ?>">
                                                <?php if (!empty($product['uuid']) && isset($product['id'])) : ?>
                                                    <input type="hidden" name="<?php echo esc_attr($field); ?>[id]" value="<?php echo (int) $product['id']; ?>">
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <?php if (self::IS_PRO) : ?>
                                <button type="button" class="ccb-btn-2" id="cpccb-add-row" style="margin-top:12px">Add a product</button>
                                <p class="ccb-small" id="cpccb-remove-note" hidden>Click Save changes to confirm the removal.</p>
                            <?php else : ?>
                                <p class="ccb-small">The free version works with one product. For more, <a <?php echo self::upgrade_attrs(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped with esc_url() where it is built. ?> target="_blank" rel="noopener">get Cart Conversion Boost Pro</a>.</p>
                                <?php $extra = max(0, count($all_products) - 1); if ($extra > 0) : ?>
                                    <p class="ccb-small"><strong><?php echo (int) $extra; ?> more <?php echo $extra === 1 ? 'product is' : 'products are'; ?> saved from Cart Conversion Boost Pro.</strong> The free version fills in the first product only. Links for the <?php echo $extra === 1 ? 'other product' : 'others'; ?> still take buyers to the checkout, without filling it in, and are kept for when you go back to Pro.</p>
                                <?php endif; ?>
                            <?php endif; ?>
                            <details>
                                <summary>What goes in "Checkout address"?</summary>
                                <p>The page where your buyer pays:<?php echo $tc_words ? ' your ThriveCart product page (for example https://yourname.thrivecart.com/your-product/), the same page on your own checkout domain (https://pay.yourdomain.com/your-product/), or a page of yours with an embedded ThriveCart cart' : ''; ?><?php echo $woo ? ($tc_words ? ', or' : '') . ' your WooCommerce checkout with the product added, for example <code>' . esc_html(function_exists('wc_get_checkout_url') ? wc_get_checkout_url() : home_url('/checkout/')) . '?add-to-cart=123</code>' : ''; ?>.</p>
                                <p>Then use the CCB URL wherever you send the buyer to the checkout. An opt-in that leads to the checkout must use the CCB URL as its destination (Target URL in Thrive, redirect address in Kit and Elementor). A plain Buy link can use the CCB URL too<?php echo (self::IS_PRO && $tc_words) ? ', or link straight to your ThriveCart checkout: Pro fills in every link to a ThriveCart checkout, saved here or not' : ''; ?>.</p>
                            </details>
                            <?php if (self::IS_PRO) : ?>
                                <details>
                                    <summary>Using your own checkout domain?</summary>
                                    <p>Only if ThriveCart runs on a domain of yours, such as pay.yourdomain.com, instead of yourname.thrivecart.com. One per line. Links to these domains get the name and email added too. Embedded and pop-up ThriveCart checkouts on your own pages are handled for you.</p>
                                    <textarea class="ccb-input" aria-label="Your own checkout domains" name="cpccb_redirector_settings[checkout_domains]" rows="3" placeholder="pay.yourdomain.com" style="max-width:520px"><?php echo esc_textarea(implode("\n", (array) ($settings['checkout_domains'] ?? []))); ?></textarea>
                                </details>
                            <?php endif; ?>
                            <p class="ccb-small">A CCB URL never changes, even when you remove other products.</p>
                        </section>

                        <section id="fill" class="ccb-panel">
                            <?php self::switch_top('Fill in opt-in forms', 'cpccb_redirector_settings[optin_prefill_enabled]', !empty($settings['optin_prefill_enabled']), 'fill'); ?>
                            <?php self::what_why(
                                'When a visitor arrives from one of your emails, their name and email go straight into your Thrive, Kit and Elementor opt-in forms.',
                                'One click and they are through. People you already know are not asked to type their details again.'
                            ); ?>
                            <p class="ccb-small">Anything the visitor has typed is never overwritten.</p>
                        </section>

                        <section id="skip" class="ccb-panel">
                            <?php self::switch_top('Silent opt-in: Skip the form for people you know', 'cpccb_redirector_settings[silent_optin_enabled]', !empty($settings['silent_optin_enabled']), 'silent'); ?>
                            <?php self::what_why(
                                'If you already know the visitor, the Buy button invisibly sends their details through your pop-up opt-in for them and takes them straight to the filled-in checkout.',
                                'You still capture the lead for your cart-abandon emails, but the buyer never sees a form they have already filled in.'
                            ); ?>
                            <label class="ccb-label" for="cpccb-silent-message">Message on the Buy button while the checkout loads</label>
                            <input type="text" id="cpccb-silent-message" class="ccb-input" name="cpccb_redirector_settings[silent_optin_message]" value="<?php echo esc_attr((string) ($settings['silent_optin_message'] ?? '')); ?>">
                            <details>
                                <summary>When does the form still show?</summary>
                                <p>When it has a tick box, a captcha or a required box we cannot fill, when it does not lead to your checkout, or when the hidden sign-up does not go through. The visitor then sees the form as normal, filled in where possible.</p>
                                <p>It works with a Thrive Architect lightbox, a Thrive Leads 2-step lightbox (ThriveBox), a Kit form opened by a link or button, an Elementor Pro popup opened by a button, and Cart Conversion Boost's own Buy-button pop-up. The pop-up form must lead to your CCB URL (Target URL in Thrive, redirect address in Kit, Redirect in Elementor). For Thrive forms, also tick "Send form values".</p>
                            </details>
                        </section>

                        <section id="popup" class="ccb-panel">
                            <?php self::switch_top('Buy-button pop-up', 'cpccb_redirector_settings[popup_enabled]', !empty($settings['popup_enabled']), 'popup'); ?>
                            <?php self::what_why(
                                'Opens a pop-up with your email tool\'s form when someone clicks Buy, then sends them to the filled-in checkout. For Flodesk, MailerLite, Mailchimp, Brevo, form plugins and others.',
                                'You collect the email before the checkout, so you can follow up with anyone who doesn\'t buy.'
                            ); ?>
                            <?php if (!empty($settings['popup_enabled'])) : ?>
                                <p style="margin:16px 0 0"><a class="ccb-btn" href="<?php echo esc_url(admin_url('admin.php?page=cpccb-popups')); ?>">Set up your pop-ups</a></p>
                            <?php else : ?>
                                <p class="ccb-small">Switch it on and save, then set up your pop-ups under Pop-ups.</p>
                            <?php endif; ?>
                            <p class="ccb-small">Thrive, Elementor Pro and Kit pop-ups already work without this.</p>
                        </section>

                        <?php if ($woo) : ?>
                        <section id="woo" class="ccb-panel">
                            <h2 style="margin-bottom:4px">WooCommerce</h2>
                            <p class="ccb-panel-sub">Shown because this site runs WooCommerce.</p>
                            <input type="hidden" name="cpccb_woo[present]" value="1">
                            <div class="ccb-cols">
                                <div>
                                    <h3 style="margin-bottom:8px">Pop-up on Add to basket</h3>
                                    <p style="margin:0"><span class="ccb-k">What it does</span><br>A new visitor who clicks Add to basket sees one of your pop-ups first, then carries on.</p>
                                    <p style="margin:10px 0 0"><span class="ccb-k ccb-k-why">Why it helps you</span><br>You get their email before the checkout, so your cart-abandon emails reach the people who don't finish.</p>
                                    <label class="ccb-label" for="cpccb-woo-popup">Pop-up to show</label>
                                    <select id="cpccb-woo-popup" class="ccb-input" name="cpccb_woo[woo_popup]">
                                        <option value="0" <?php selected((int) $woo_o['woo_popup'], 0); ?>>None</option>
                                        <?php foreach ($popups as $pid => $pname) : ?>
                                            <option value="<?php echo (int) $pid; ?>" <?php selected((int) $woo_o['woo_popup'], $pid); ?>><?php echo esc_html($pname); ?></option>
                                        <?php endforeach; ?>
                                        <?php if ((int) $woo_o['woo_popup'] > 0 && !isset($popups[(int) $woo_o['woo_popup']])) : ?>
                                            <option value="<?php echo (int) $woo_o['woo_popup']; ?>" selected>Pop-up <?php echo (int) $woo_o['woo_popup']; ?> (deleted)</option>
                                        <?php endif; ?>
                                    </select>
                                    <p class="ccb-small" style="margin-top:8px">A visitor you already know never sees it.<?php echo $popups ? '' : ' You have no pop-ups yet: switch on Buy-button pop-up above, save, then add one under Pop-ups.'; ?><?php echo self::IS_PRO ? '' : ' In the free version this works for the one product in your checkout links (save its address with ?add-to-cart= and the product number).'; ?></p>
                                </div>
                                <div>
                                    <div class="ccb-panel-top" style="margin-bottom:8px">
                                        <h3 id="ccb-empty-t">Start from an empty basket</h3>
                                        <label class="ccb-switch"><input type="checkbox" name="cpccb_woo[empty_cart]" value="1" data-ccb-switch="empty" aria-labelledby="ccb-empty-t" <?php checked(!empty($woo_o['empty_cart'])); ?>> <span class="ccb-switch-text"><?php echo !empty($woo_o['empty_cart']) ? 'On' : 'Off'; ?></span></label>
                                    </div>
                                    <p style="margin:0"><span class="ccb-k">What it does</span><br>Empties the basket before a CCB URL adds the product.</p>
                                    <p style="margin:10px 0 0"><span class="ccb-k ccb-k-why">Why it helps you</span><br>On a one-product sales page, a second click no longer makes the quantity 2.</p>
                                </div>
                            </div>
                            <details>
                                <summary>How the WooCommerce checkout is filled in</summary>
                                <p>The name and email are written into WooCommerce's own customer session, which WooCommerce keeps for 2 days. Logged-in customers are never changed, and nor is anything a buyer has already typed, unless a different person signs up on the same device within those 2 days.</p>
                            </details>
                        </section>
                        <?php endif; ?>

                        <section id="greet" class="ccb-panel">
                            <h2>Greet visitors by name</h2>
                            <?php self::what_why(
                                'Shows a visitor\'s first name on your pages once you know them, for example "Hi Sam". New visitors see a word you choose, such as "friend".',
                                'A page that uses their name feels written for them. Nothing to switch on: paste a shortcode where you want the name.'
                            ); ?>
                            <div class="ccb-copyline" style="margin-top:14px">
                                <input type="text" readonly value="Hi [ccb_first_name default=&quot;friend&quot;]" aria-label="Example shortcode" onclick="this.select()">
                                <button type="button" class="ccb-btn-2" data-ccb-copy='Hi [ccb_first_name default="friend"]'>Copy</button>
                            </div>
                            <details>
                                <summary>More shortcodes, and page builders without shortcodes</summary>
                                <?php
                                $examples = [
                                    'Hi [ccb_first_name default="friend"], your checkout is ready.',
                                    '<span class="ccb-first-name">friend</span>',
                                    '[ccb_known]Welcome back! Your details are saved, so checkout takes seconds.[/ccb_known]',
                                    '[ccb_unknown]Join the list and get the free guide.[/ccb_unknown]',
                                    'Hi [ccb_first_name][ccb_known tag="span"], good to see you again[/ccb_known]!',
                                ];
                                foreach ($examples as $i => $ex) : ?>
                                    <div class="ccb-copyline">
                                        <input type="text" readonly value="<?php echo esc_attr($ex); ?>" aria-label="Example <?php echo (int) $i + 2; ?>" onclick="this.select()">
                                        <button type="button" class="ccb-btn-2" data-ccb-copy="<?php echo esc_attr($ex); ?>">Copy</button>
                                    </div>
                                <?php endforeach; ?>
                                <p>[ccb_known] shows its text only to visitors you know, and [ccb_unknown] only to new visitors. Add tag="span" to use them inside a sentence. With Remember visitors set to Whole visit, the greeting follows them to every page. Works on cached pages.</p>
                                <p>Page builder without shortcodes (Thrive Architect text, Elementor headings): add the CSS class ccb-first-name to a text element whose text is just the default word, for example "friend" (Elementor: Advanced, CSS Classes). The classes ccb-known and ccb-unknown show or hide any element or section in the same way. The name can take a moment to appear after the page loads.</p>
                            </details>
                        </section>

                        <section id="guides" class="ccb-panel ccb-guides">
                            <h2 style="margin-bottom:4px">Set-up guides for your tools</h2>
                            <p style="margin:0 0 12px;color:#3c434a">Open the one you use. Each guide says where to paste your CCB URL.</p>
                            <details>
                                <summary>Thrive Architect and Thrive Leads</summary>
                                <p><strong>Opt-in form that goes straight to the checkout.</strong> Click your opt-in form, then in the left menu choose "After successful submission", "Redirect to Custom URL", and paste your CCB URL as the Target URL. Tick "Send form values to thank you page". You get the lead before the checkout, and the checkout opens filled in.</p>
                                <p><strong>Opt-in page, then a sales page, then the checkout.</strong> Set the opt-in form's Target URL to your sales page and tick "Send form values to thank you page". On the sales page, link your Buy button to your CCB URL<?php echo (self::IS_PRO && $tc_words) ? ' or straight to your ThriveCart product page' : ''; ?>. The visitor arrives already known, so the checkout opens filled in.</p>
                                <p><strong>Buy button that opens a lightbox opt-in.</strong> The lightbox form's Target URL must be your CCB URL. With Silent opt-in on, visitors you already know skip the lightbox.</p>
                            </details>
                            <details>
                                <summary>Kit (ConvertKit)</summary>
                                <p><strong>Kit form embedded on your page, or added with the Kit plugin's Form block.</strong> In Kit, open your form, then Settings, "After subscribing", choose "Redirect to an external page" and paste your CCB URL. Or redirect to your sales page, or show Kit's success message: with Remember visitors set to Whole visit, the Buy links on your pages are filled in for the rest of the visit.</p>
                                <p><strong>Kit plugin "Form Builder" block.</strong> Set the block's Redirect to your CCB URL (to go straight to the checkout) or to your sales page. The name and email are passed for you.</p>
                                <p><strong>Names.</strong> Kit forms usually ask for a first name only. That's fine: the first name is filled in, and if your checkout asks for a last name the buyer types it. If you add a Kit custom field for the last name (key last_name), that is passed too. Kit-hosted landing pages (on Kit's own domain) are not supported: put the Kit form on a page of your own WordPress site.</p>
                            </details>
                            <details>
                                <summary>Elementor</summary>
                                <p><strong>Elementor Pro form that goes straight to the checkout.</strong> In your form, open "Actions After Submit", add "Redirect", and paste your CCB URL as the redirect address. The name and email typed into the form are added for you. No shortcodes needed.</p>
                                <p><strong>Form that goes to your sales page.</strong> Set the form's Redirect to your sales page instead. The visitor arrives already known, so the Buy links and checkout are filled in.</p>
                                <p><strong>Buy button that opens an Elementor popup.</strong> Give the button the "Open popup" action (Link, Dynamic Tags, Actions, Popup), put your opt-in form in the popup, and set the form's Redirect to your CCB URL. With Silent opt-in on, a visitor you already know never sees the popup.</p>
                                <p><strong>Names.</strong> Name boxes are recognised by their ID (name, first_name, last_name) or their label (Name, First name, Last name).</p>
                            </details>
                            <details>
                                <summary>Other forms (Flodesk, MailerLite, Mailchimp, ConvertBox and more)</summary>
                                <p><strong>Flodesk, MailerLite, Mailchimp, Brevo, HubSpot, Contact Form 7, WPForms, Fluent Forms, Gravity Forms, Divi and any other form on your page.</strong> Set the form to send people to your CCB URL after they sign up. Cart Conversion Boost reads the name and email as the form is sent, keeps them in the visitor's browser, and the checkout opens filled in. This works for forms that sit on your page; a form shown inside a frame from another website cannot be read. No pop-up builder? Use the Buy-button pop-up above.</p>
                                <p><strong>Flodesk.</strong> In the form's settings choose On success, then Redirect, and paste your CCB URL. Keep the boxes labelled (for example "First name" and "Email"): Cart Conversion Boost finds them by their labels.</p>
                                <p><strong>Mailchimp.</strong> Its standard embed code opens a new tab when the form is sent. That is fine: Cart Conversion Boost passes the name and email across to the new tab, so the checkout there is filled in too.</p>
                                <p><strong>ConvertBox.</strong> In the box's Actions, redirect to your CCB URL and turn on passing the form fields in the URL, with the names email and name (or first_name and last_name).</p>
                            </details>
                        </section>

                        <?php if (!self::IS_PRO) : ?>
                        <section class="ccb-panel">
                            <h2>Get the most from the free version</h2>
                            <p style="margin:12px 0 0"><a class="ccb-btn-2" href="https://cartconversionboost.com/plugin-get-video" target="_blank" rel="noopener">Download the video: 5 steps for the best conversion, plus tips</a></p>
                            <p style="margin:16px 0 0"><label><input type="checkbox" id="cpccb-upgrade-prefill" value="1" data-nonce="<?php echo esc_attr(wp_create_nonce('cpccb_upgrade_prefill')); ?>" <?php checked(class_exists('CPCCB_Admin_UI') && method_exists('CPCCB_Admin_UI', 'upgrade_prefill_on') ? CPCCB_Admin_UI::upgrade_prefill_on() : true); ?>> Fill in my name and email when I open the upgrade page</label></p>
                            <p class="ccb-small">On by default. When you click an upgrade link, the Cart Conversion Boost Pro page opens with your name and email already filled in, so you go straight to choosing a plan. Your details are only sent when you click. Untick this if you'd rather type them yourself.</p>
                        </section>
                        <?php endif; ?>

                        <div class="ccb-save"><?php submit_button('Save changes', 'primary', 'submit', false); ?></div>
                    </div>
                </div>
            </form>
        </div>
        <?php
    }
}
