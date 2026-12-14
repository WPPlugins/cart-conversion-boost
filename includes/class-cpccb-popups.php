<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * "Buy" Button Pop-ups.
 *
 * Cart Conversion Boost's own click-to-open pop-up. It wraps any embedded opt-in form
 * (Flodesk, MailerLite, Mailchimp, Brevo, a form plugin's shortcode...) so that a Buy
 * button can open it, the form can be pre-filled, and a visitor we already know can skip
 * it (silent opt-in). After sign-up the buyer is always sent to the product's
 * Cart Conversion Boost URL.
 *
 * - Switched on with a tick box on the main settings page (popup_enabled, off by default).
 * - A Buy button opens pop-up 1 when it links to #ccb-popup-1 (or uses [ccb_buy_button popup="1"]).
 * - A pop-up is only added to pages that link to it: the finished page is checked for
 *   "#ccb-popup-" links just before it is sent.
 */
class CPCCB_Popups
{
    const IS_PRO = false;
    const OPTION = 'cpccb_popups';
    const PAGE = 'cpccb-popups';

    /** @var CPCCB_Settings */
    private $settings;
    private static $button_css_done = false;

    public function __construct($settings)
    {
        $this->settings = $settings;

        add_action('admin_menu', [$this, 'register_menu'], 20);
        add_action('admin_post_cpccb_popup_save', [$this, 'handle_save']);
        add_action('admin_post_cpccb_popup_delete', [$this, 'handle_delete']);
        add_action('admin_enqueue_scripts', [$this, 'admin_assets']);
        add_action('template_redirect', [$this, 'maybe_preview'], 0);
        add_action('template_redirect', [$this, 'start_buffer'], 1);
        add_action('rest_api_init', [$this, 'register_rest']);
        add_shortcode('ccb_buy_button', [$this, 'shortcode']);
    }

    /* ------------------------------------------------------------------
     * Settings and data
     * ------------------------------------------------------------------ */

    private function licensed(): bool
    {
        // The free version has no licence: pop-ups are always available.
        return true;
    }

    public function is_on(): bool
    {
        $s = $this->settings->get_settings();
        return !empty($s['enabled']) && !empty($s['popup_enabled']) && $this->licensed();
    }

    public static function defaults(): array
    {
        return [
            'name' => '',
            'code' => '',
            'product_id' => 0,
            'load_with_page' => false,
            'look' => 'order',
            'width' => 540,
            'bg' => '#ffffff',
            'radius' => 14,
            'dim' => 60,
            'close_on' => true,
            'close_style' => 'dark',
            'step_on' => true,
            'step_text' => 'Step 1 of 2',
            'bar_color' => '#5C57F2',
            'headline_on' => true,
            // A WooCommerce shop sells things to post or collect, not downloads.
            'headline' => class_exists('WooCommerce') ? 'Where should we email your order details?' : 'Where should we send your download link?',
            'subline_on' => false,
            'subline' => '',
            'note_on' => true,
            'note' => 'Next step may take a few seconds to load',
            'css_class' => '',
            'attach_url' => '', // open on every link to this checkout page
            'attach_woo' => '', // WooCommerce product number whose Add to basket buttons open it
        ];
    }

    private function data(): array
    {
        $d = get_option(self::OPTION, []);
        if (!is_array($d)) {
            $d = [];
        }
        $d['next_id'] = max(1, (int) ($d['next_id'] ?? 1));
        $d['items'] = (isset($d['items']) && is_array($d['items'])) ? $d['items'] : [];
        ksort($d['items']);
        return $d;
    }

    /** Every saved pop-up, keyed by its permanent number. */
    public function all(): array
    {
        $out = [];
        foreach ($this->data()['items'] as $id => $p) {
            $out[(int) $id] = array_merge(self::defaults(), is_array($p) ? $p : []);
        }
        return $out;
    }

    /** The pop-ups this version uses: all of them in Pro, the first one in the free version. */
    public function usable(): array
    {
        $all = $this->all();
        return self::IS_PRO ? $all : array_slice($all, 0, 1, true);
    }

    /** Products a pop-up can lead to, keyed by their permanent number. */
    private function products(): array
    {
        $out = [];
        if (self::IS_PRO) {
            foreach ((array) $this->settings->get_products() as $p) {
                if (!empty($p['url']) && isset($p['id'])) {
                    $out[(int) $p['id']] = $p;
                }
            }
        } else {
            $p = $this->settings->get_active_product();
            if ($p && !empty($p['url']) && isset($p['id'])) {
                $out[(int) $p['id']] = $p;
            }
        }
        return $out;
    }

    private function ccb_url(array $popup): string
    {
        $products = $this->products();
        $pid = (int) $popup['product_id'];
        if (!isset($products[$pid])) {
            $pid = (int) (array_key_first($products) ?? 0);
        }
        return $products ? home_url('/cpccb/' . $pid) : '';
    }

    /* ------------------------------------------------------------------
     * Front end
     * ------------------------------------------------------------------ */

    public function shortcode($atts, $content = null): string
    {
        $a = shortcode_atts([
            'popup' => '1',
            'text' => 'Buy Now',
            'class' => '',
            'style' => 'default',
        ], $atts, 'ccb_buy_button');
        $text = ($content !== null && trim((string) $content) !== '') ? do_shortcode($content) : esc_html($a['text']);
        $classes = 'ccb-buy-button';
        if ($a['style'] !== 'plain') {
            $classes .= ' ccb-buy-button--default';
        }
        if (trim((string) $a['class']) !== '') {
            $classes .= ' ' . implode(' ', array_map('sanitize_html_class', preg_split('/\s+/', trim((string) $a['class']))));
        }
        $css = '';
        if ($a['style'] !== 'plain' && !self::$button_css_done) {
            self::$button_css_done = true;
            $css = '<style>.ccb-buy-button--default{display:inline-block;background:#5C57F2;color:#fff !important;text-decoration:none !important;font-weight:700;font-size:17px;line-height:1.2;border-radius:10px;padding:14px 26px;text-align:center;cursor:pointer;transition:filter .15s}.ccb-buy-button--default:hover{filter:brightness(1.08)}</style>';
        }
        return $css . '<a href="#ccb-popup-' . (int) $a['popup'] . '" class="' . esc_attr($classes) . '">' . $text . '</a>';
    }

    /** Check the finished page for #ccb-popup- links, and add just those pop-ups. */
    public function start_buffer(): void
    {
        if (is_admin() || wp_doing_ajax() || is_feed() || (defined('REST_REQUEST') && REST_REQUEST) || is_robots() || is_trackback()) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only checks whether this is a preview request; nothing is read from it or saved.
        if (isset($_GET['ccb_popup_preview']) || !$this->is_on() || !$this->all()) {
            return;
        }
        ob_start([$this, 'filter_page']);
    }

    public function filter_page($html)
    {
        if (!is_string($html) || stripos($html, '</body>') === false) {
            return $html;
        }
        $ids = preg_match_all('/#ccb-popup-(\d+)/', $html, $m) ? array_map('intval', $m[1]) : [];
        // Pop-ups set to open on links to a checkout page: add them where the page links to it.
        $flat = str_replace(['\/', '&#038;', '&amp;'], ['/', '&', '&'], $html);
        foreach ($this->usable() as $pid => $pp) {
            $key = (string) ($pp['attach_url'] ?? '') !== '' ? self::attach_key((string) $pp['attach_url']) : '';
            if ($key !== '' && stripos($flat, '//' . $key) !== false) {
                $ids[] = (int) $pid;
            }
        }
        if (!$ids) {
            return $html;
        }
        $all = $this->all();
        $markup = '';
        foreach (array_unique($ids) as $id) {
            if (isset($all[$id]) && strpos($html, 'id="ccb-popup-' . $id . '"') === false) {
                $markup .= $this->render($id, $all[$id]);
            }
        }
        if ($markup === '') {
            return $html;
        }
        $markup = $this->css() . $markup;
        $pos = strripos($html, '</body>');
        return substr($html, 0, $pos) . $markup . substr($html, $pos);
    }

    public function css(): string
    {
        return '<style id="ccb-pop-css">'
            . '.ccb-pop{position:fixed;inset:0;z-index:2147482000;display:flex;align-items:center;justify-content:center;padding:16px;box-sizing:border-box;visibility:hidden;opacity:0;pointer-events:none;transition:opacity .2s}'
            . '.ccb-pop.is-open{visibility:visible;opacity:1;pointer-events:auto}'
            . '.ccb-pop *,.ccb-pop *:before,.ccb-pop *:after{box-sizing:border-box}'
            . '.ccb-pop__overlay{position:absolute;inset:0;background:rgba(10,20,22,var(--ccb-dim,.6))}'
            . '.ccb-pop__box{position:relative;width:min(var(--ccb-w,540px),100%);max-height:calc(100vh - 32px);overflow:auto;background:var(--ccb-bg,#fff);border-radius:var(--ccb-r,14px);padding:30px 28px 22px;box-shadow:0 18px 50px rgba(0,0,0,.25);color:#204147;font-family:inherit;text-align:left}'
            . '.ccb-pop__close{position:absolute;top:10px;right:12px;width:34px;height:34px;border:0;border-radius:50%;background:transparent;font:26px/34px Arial,sans-serif;cursor:pointer;color:#204147;padding:0}'
            . '.ccb-pop__close--light{color:#fff}.ccb-pop__close:hover{background:rgba(0,0,0,.06)}'
            . '.ccb-pop__step{font-size:12px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:#4f676b;margin:0 0 6px}'
            . '.ccb-pop__bar{height:6px;border-radius:999px;background:#e3e9ea;margin:0 0 18px;overflow:hidden}.ccb-pop__bar span{display:block;width:50%;height:100%;background:var(--ccb-bar,#5C57F2);border-radius:999px}'
            . '.ccb-pop__headline{font-size:clamp(21px,3vw,27px);line-height:1.25;margin:0 0 8px;font-weight:800;color:#204147}'
            . '.ccb-pop__sub{font-size:15px;line-height:1.5;margin:0 0 14px;color:#4f676b}'
            . '.ccb-pop__form{margin:6px 0 0}'
            . '.ccb-pop__note{font-size:13px;line-height:1.45;margin:12px 0 0;color:#5b7479;text-align:center}'
            . '.ccb-pop [hidden]{display:none !important}'
            . 'html.ccb-pop-locked,html.ccb-pop-locked body{overflow:hidden}'
            . '@media (max-width:600px){.ccb-pop{padding:10px}.ccb-pop__box{padding:26px 18px 18px}}'
            . '</style>';
    }

    /** Is this code a form shown inside an iframe (which no plugin on the page can read)? */
    public static function is_iframe_code(string $code): bool
    {
        return stripos($code, '<iframe') !== false && stripos($code, '<form') === false;
    }

    /** Some codes must run while the page is first written (document.write): always load those with the page. */
    public static function needs_page_load(string $code): bool
    {
        return stripos($code, 'document.write') !== false;
    }

    /**
     * Run a form plugin's shortcode, and keep the styles and scripts it asks WordPress to load.
     * The pop-up is added as the page finishes, after WordPress has printed them, so they are
     * added to the pop-up itself (BirdSend's form styles, for example). Scripts already on the
     * page are skipped when the pop-up loads.
     */
    private function run_shortcodes(string $code): string
    {
        $styles = function_exists('wp_styles') ? wp_styles() : null;
        $scripts = function_exists('wp_scripts') ? wp_scripts() : null;
        $s0 = $styles ? (array) $styles->queue : [];
        $j0 = $scripts ? (array) $scripts->queue : [];
        $code = do_shortcode($code);
        $extra = '';
        if ($styles) {
            foreach (array_diff((array) $styles->queue, $s0) as $h) {
                $dep = $styles->registered[$h] ?? null;
                if ($dep && $dep->src && !in_array($h, (array) $styles->done, true)) {
                    // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- a stylesheet the pop-up's shortcode enqueued. The pop-up is returned as a string of HTML (REST and page template), so it travels with that HTML.
                    $extra .= '<link rel="stylesheet" href="' . esc_url(self::asset_url($dep->src, $dep->ver, $styles->base_url)) . '">';
                }
            }
        }
        if ($scripts) {
            foreach (array_diff((array) $scripts->queue, $j0) as $h) {
                $dep = $scripts->registered[$h] ?? null;
                if ($dep && $dep->src && !in_array($h, (array) $scripts->done, true)) {
                    // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- a script the pop-up's shortcode enqueued. The pop-up is returned as a string of HTML (REST and page template), so it travels with that HTML.
                    $extra .= '<script src="' . esc_url(self::asset_url($dep->src, $dep->ver, $scripts->base_url)) . '"></script>';
                }
            }
        }
        return $extra . $code;
    }

    private static function asset_url(string $src, $ver, $base): string
    {
        if (!preg_match('#^(https?:)?//#i', $src)) {
            $src = rtrim((string) $base, '/') . '/' . ltrim($src, '/');
        }
        if ($ver !== false && $ver !== null && $ver !== '') {
            $src = add_query_arg('ver', $ver, $src);
        }
        return $src;
    }

    public function render(int $id, array $p, bool $open = false): string
    {
        $p = array_merge(self::defaults(), $p);
        $code = (string) $p['code'];
        if (trim($code) !== '' && stripos($code, '[') !== false) {
            $code = $this->run_shortcodes($code);
        }
        $with_page = !empty($p['load_with_page']) || self::needs_page_load($code);
        $style = sprintf(
            '--ccb-w:%dpx;--ccb-bg:%s;--ccb-r:%dpx;--ccb-dim:%s;--ccb-bar:%s',
            max(300, min(900, (int) $p['width'])),
            esc_attr(sanitize_hex_color($p['bg']) ?: '#ffffff'),
            max(0, min(40, (int) $p['radius'])),
            esc_attr(number_format(max(0, min(90, (int) $p['dim'])) / 100, 2, '.', '')),
            esc_attr(sanitize_hex_color($p['bar_color']) ?: '#5C57F2')
        );
        $classes = 'ccb-pop ccb-pop--' . sanitize_html_class($p['look']);
        if (trim((string) $p['css_class']) !== '') {
            $classes .= ' ' . implode(' ', array_map('sanitize_html_class', preg_split('/\s+/', trim((string) $p['css_class']))));
        }
        if ($open) {
            $classes .= ' is-open';
        }
        // A pop-up saved by Pro that the free version doesn't use: it still opens from its Buy
        // buttons (so none breaks), but without pre-fill or silent opt-in.
        $basic = !isset($this->usable()[$id]);
        $label = $p['headline_on'] && $p['headline'] !== '' ? $p['headline'] : ($p['name'] !== '' ? $p['name'] : 'Sign up');

        $h = '<div class="' . esc_attr($classes) . '" id="ccb-popup-' . $id . '" data-ccb-popup="' . $id . '"'
            . ' data-ccb-url="' . esc_url($this->ccb_url($p) !== '' ? $this->ccb_url($p) : (string) $p['attach_url']) . '"'
            . ((string) $p['attach_url'] !== '' && !$basic ? ' data-ccb-attach="' . esc_attr(self::attach_key((string) $p['attach_url'])) . '"' : '') . ' data-ccb-load="' . ($with_page ? 'page' : 'later') . '"'
            . ($basic ? ' data-ccb-basic="1"' : '') . ($open ? '' : ' inert') . ' style="' . $style . '">';
        $h .= '<div class="ccb-pop__overlay" data-ccb-close></div>';
        $h .= '<div class="ccb-pop__box" role="dialog" aria-modal="true" aria-label="' . esc_attr($label) . '">';
        $h .= '<button type="button" class="ccb-pop__close ccb-pop__close--' . ($p['close_style'] === 'light' ? 'light' : 'dark') . '" data-ccb-close aria-label="Close"' . ($p['close_on'] ? '' : ' hidden') . '>&times;</button>';
        $h .= '<div class="ccb-pop__step"' . ($p['step_on'] ? '' : ' hidden') . '>' . esc_html($p['step_text']) . '</div>';
        $h .= '<div class="ccb-pop__bar"' . ($p['step_on'] ? '' : ' hidden') . '><span></span></div>';
        $h .= '<div class="ccb-pop__headline"' . ($p['headline_on'] ? '' : ' hidden') . '>' . esc_html($p['headline']) . '</div>';
        $h .= '<p class="ccb-pop__sub"' . ($p['subline_on'] ? '' : ' hidden') . '>' . esc_html($p['subline']) . '</p>';
        if ($with_page) {
            $h .= '<div class="ccb-pop__form" data-ccb-ready="1">' . $code . '</div>';
        } else {
            $h .= '<div class="ccb-pop__form"></div><template class="ccb-pop__code">' . $code . '</template>';
        }
        $h .= '<p class="ccb-pop__note"' . ($p['note_on'] ? '' : ' hidden') . '>' . esc_html($p['note']) . '</p>';
        $h .= '</div></div>';
        return $h;
    }

    /** A pop-up fetched on demand: for a Buy button added to the page after it loaded. */
    public function register_rest(): void
    {
        register_rest_route('cpccb/v1', '/popup/(?P<id>\d+)', [
            'methods' => 'GET',
            'permission_callback' => '__return_true',
            'callback' => function ($req) {
                $id = (int) $req['id'];
                $all = $this->all();
                if (!$this->is_on() || !isset($all[$id])) {
                    return new WP_Error('cpccb_no_popup', 'No such pop-up', ['status' => 404]);
                }
                return ['html' => $this->css() . $this->render($id, $all[$id])];
            },
        ]);
    }

    /* ------------------------------------------------------------------
     * Admin
     * ------------------------------------------------------------------ */

    public function register_menu(): void
    {
        $s = $this->settings->get_settings();
        if (empty($s['popup_enabled']) || !$this->licensed()) {
            return;
        }
        add_submenu_page('cart-conversion-boost', 'Pop-ups', 'Pop-ups', 'manage_options', self::PAGE, [$this, 'render_admin']);
    }

    public function admin_assets($hook): void
    {
        if (strpos((string) $hook, self::PAGE) === false) {
            return;
        }
        wp_enqueue_style('wp-color-picker');
        wp_enqueue_script('wp-color-picker');
    }

    private function admin_url_for(array $args = []): string
    {
        return add_query_arg(array_merge(['page' => self::PAGE], $args), admin_url('admin.php'));
    }

    public function render_admin(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- chooses which admin screen to show; nothing is saved.
        $edit = isset($_GET['edit']) ? sanitize_text_field(wp_unslash($_GET['edit'])) : '';
        echo '<div class="wrap ccb-admin">';
        if ($edit !== '') {
            $this->render_edit($edit === 'new' ? 0 : (int) $edit);
        } else {
            $this->render_list();
        }
        echo '</div>';
    }

    private function notice(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- chooses which notice to show; nothing is saved.
        $msg = isset($_GET['cpccb_msg']) ? sanitize_key(wp_unslash($_GET['cpccb_msg'])) : '';
        $texts = [
            'saved' => ['success', 'Pop-up saved.'],
            'deleted' => ['success', 'Pop-up deleted.'],
            'limit' => ['warning', 'The free version has one pop-up. Cart Conversion Boost Pro has unlimited pop-ups.'],
            'stripped' => ['warning', 'Saved, but your WordPress user is not allowed to save scripts, so the form code was cleaned. Ask an administrator to paste the code.'],
        ];
        if (isset($texts[$msg])) {
            printf('<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr($texts[$msg][0]), esc_html($texts[$msg][1]));
        }
    }

    private function render_list(): void
    {
        $all = $this->all();
        $usable = $this->usable();
        $products = $this->products();
        $can_add = self::IS_PRO || count($all) < 1;
        $woo_popup = (class_exists('CPCCB_Woo_Stats') && CPCCB_Woo_Stats::woo_active()) ? (int) CPCCB_Woo_Stats::opts()['woo_popup'] : 0;
        $new = $this->admin_url_for(['edit' => 'new']);
        ?>
        <header class="ccb-head">
            <div class="ccb-head-text">
                <h1>Pop-ups</h1>
                <p class="ccb-intro">A pop-up holds your email tool's form. Choose which Buy buttons open it, and visitors sign up before they reach your checkout, which then opens already filled in. Your Buy buttons stay as they are. Visitors you already know skip it (silent opt-in).</p>
            </div>
            <?php if ($can_add && $all) : ?>
                <a class="ccb-btn" href="<?php echo esc_url($new); ?>">Add a pop-up</a>
            <?php endif; ?>
        </header>
        <hr class="wp-header-end">
        <?php $this->notice(); ?>
        <div class="ccb-layout">
            <div class="ccb-cards-list">
                <?php if (!$all) : ?>
                    <section class="ccb-panel">
                        <h2>No pop-ups yet</h2>
                        <p style="margin:6px 0 0">You'll need the embed code of a form from your email tool.</p>
                        <p style="margin:16px 0 0"><a class="ccb-btn" href="<?php echo esc_url($new); ?>">Add your first pop-up</a></p>
                    </section>
                <?php endif; ?>
                <?php foreach ($all as $id => $p) :
                    $pid = (int) $p['product_id'];
                    $prod = isset($products[$pid]) ? $products[$pid] : ($products ? reset($products) : null);
                    $prod_id = $prod ? (int) $prod['id'] : 0;
                    $off = !isset($usable[$id]);
                    $link = '#ccb-popup-' . (int) $id;
                    $code = '[ccb_buy_button popup="' . (int) $id . '" text="Buy Now"]'; ?>
                    <article class="ccb-panel ccb-pop-card<?php echo $off ? ' is-off' : ''; ?>">
                        <div class="ccb-pop-card-top">
                            <div>
                                <h2><?php echo esc_html($p['name'] !== '' ? $p['name'] : 'Pop-up ' . $id); ?></h2>
                                <?php if ((string) $p['attach_url'] !== '') : ?>
                                    <p>Opens on links to: <?php echo esc_html(preg_replace('#^https?://#', '', (string) $p['attach_url'])); ?></p>
                                <?php elseif ((string) $p['attach_woo'] !== '' || $woo_popup === (int) $id) : ?>
                                    <p>Leads to: the basket, with the product added</p>
                                <?php else : ?>
                                    <p>Leads to: <?php echo $prod ? esc_html($prod['name'] . ' (' . preg_replace('#^https?://#', '', home_url('/cpccb/' . $prod_id)) . ')') : 'no product yet'; ?></p>
                                <?php endif; ?>
                                <?php if ($off) : ?><p><em>Saved by Pro: still opens from its Buy buttons, without filling in or silent opt-in.</em></p><?php endif; ?>
                            </div>
                            <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
                                <?php if ($woo_popup === (int) $id) : ?><span class="ccb-badge ccb-badge-info">Shown on every Add to basket</span><?php endif; ?>
                                <?php if ((string) $p['attach_woo'] !== '' && class_exists('WooCommerce')) : ?><span class="ccb-badge ccb-badge-info">Shown on Add to basket: <?php echo esc_html(get_the_title((int) $p['attach_woo'])); ?></span><?php endif; ?>
                                <a class="ccb-btn" href="<?php echo esc_url($this->admin_url_for(['edit' => $id])); ?>">Edit<span class="ccb-sr"> <?php echo esc_html($p['name']); ?></span></a>
                            </div>
                        </div>
                        <div class="ccb-pop-use">
                            <div class="ccb-k"><?php echo (string) $p['attach_url'] !== '' ? 'Or open it from any other button (use either)' : 'Put it on a Buy button (use either)'; ?></div>
                            <div class="ccb-pop-use-row">
                                <code><?php echo esc_html($link); ?></code><button type="button" class="ccb-btn-2" data-ccb-copy="<?php echo esc_attr($link); ?>">Copy link</button>
                                <code><?php echo esc_html($code); ?></code><button type="button" class="ccb-btn-2" data-ccb-copy="<?php echo esc_attr($code); ?>">Copy shortcode</button>
                            </div>
                        </div>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:10px" onsubmit="return confirm('Delete this pop-up? Buy buttons linked to it will stop opening it.');">
                            <?php wp_nonce_field('cpccb_popup_delete_' . $id); ?>
                            <input type="hidden" name="action" value="cpccb_popup_delete">
                            <input type="hidden" name="id" value="<?php echo (int) $id; ?>">
                            <button class="ccb-link-del" style="padding-left:0">Delete pop-up</button>
                        </form>
                    </article>
                <?php endforeach; ?>
                <?php if (!$can_add) : ?>
                    <p class="ccb-small" style="margin:0">The free version has one pop-up. <a href="<?php echo esc_url(CPCCB_Admin_Screens::upgrade_url()); ?>" target="_blank" rel="noopener">Cart Conversion Boost Pro</a> has unlimited pop-ups, one or more for each product.</p>
                <?php endif; ?>
            </div>
            <aside class="ccb-aside">
                <div class="ccb-panel">
                    <h2>Who needs these?</h2>
                    <p>Sellers whose form comes from Flodesk, MailerLite, Mailchimp, Brevo, a form plugin and others.</p>
                    <p>Using Thrive, Elementor Pro or Kit? Their own pop-ups already work with Cart Conversion Boost, so you don't need one here.</p>
                </div>
                <?php if (class_exists('WooCommerce')) : ?>
                <div class="ccb-panel">
                    <h2>Selling with WooCommerce?</h2>
                    <p>Open a pop-up on your Add to basket buttons: on the pop-up's page, step 2, pick every Add to basket button or one product's. No link needed.</p>
                </div>
                <?php endif; ?>
                <div class="ccb-panel">
                    <h2>Button style</h2>
                    <p>The shortcode makes a button in Cart Conversion Boost's style. Add style="plain" to use your theme's button style, or class="..." for your own.</p>
                </div>
            </aside>
        </div>
        <?php
    }

    private function render_edit(int $id): void
    {
        $all = $this->all();
        if ($id === 0 && !self::IS_PRO && count($all) >= 1) {
            echo '<h1>Pop-ups</h1><div class="notice notice-warning"><p>The free version has one pop-up. <a href="' . esc_url(CPCCB_Admin_Screens::upgrade_url()) . '" target="_blank" rel="noopener">Cart Conversion Boost Pro</a> has unlimited pop-ups.</p></div>';
            return;
        }
        $p = ($id && isset($all[$id])) ? $all[$id] : self::defaults();
        $products = $this->products();
        $preview = $id ? add_query_arg(['ccb_popup_preview' => $id, '_wpnonce' => wp_create_nonce('cpccb_popup_preview_' . $id)], home_url('/')) : '';
        $field = function ($k) { return 'popup[' . $k . ']'; };
        $woo = class_exists('WooCommerce');
        ?>
        <p style="margin:0 0 6px"><a href="<?php echo esc_url($this->admin_url_for()); ?>">&larr; All pop-ups</a></p>
        <h1><?php echo $id ? 'Edit pop-up' : 'Add a pop-up'; ?></h1>
        <p class="ccb-intro">A pop-up holds your email tool's form. When someone clicks your Buy button, they sign up here first, then go to a checkout that is already filled in. Your Buy buttons stay as they are.</p>
        <hr class="wp-header-end">
        <?php $this->notice(); ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="cpccb-popup-form">
            <?php wp_nonce_field('cpccb_popup_save'); ?>
            <input type="hidden" name="action" value="cpccb_popup_save">
            <input type="hidden" name="id" value="<?php echo (int) $id; ?>">
            <div class="ccb-edit">
                <div class="ccb-edit-main">
                    <div>
                        <label class="ccb-label" for="ccb-name" style="margin-top:0">Pop-up name <span class="ccb-opt">(only you see this)</span></label>
                        <input type="text" id="ccb-name" class="ccb-input" name="<?php echo esc_attr($field('name')); ?>" value="<?php echo esc_attr($p['name']); ?>" placeholder="Course pop-up">
                    </div>

                    <section class="ccb-panel">
                        <h2><span class="ccb-num-badge" aria-hidden="true">1</span>Your form</h2>
                        <p style="margin:0">Paste the embed code from your email tool: Flodesk, MailerLite, Mailchimp, Brevo ("HTML" option), Kit, ActiveCampaign, AWeber, GetResponse, EmailOctopus, a form plugin's shortcode and others. If your tool gives you a header snippet and a form code, paste both.</p>
                        <p class="ccb-small" style="margin-top:6px"><strong>Turn off double opt-in</strong> (the "please confirm your email" step) on the form in your email tool. With it on, people who leave the checkout only join your list after clicking the confirmation email, so your cart-abandon emails miss most of them.</p>
                        <textarea id="ccb-code" aria-label="Form embed code" name="<?php echo esc_attr($field('code')); ?>" rows="8" class="ccb-input" style="margin-top:10px"><?php echo esc_textarea($p['code']); ?></textarea>
                        <div id="ccb-code-warn" class="notice notice-warning inline" style="display:none;margin:8px 0 0"><p></p></div>
                        <div class="ccb-note-box">
                            <div class="ccb-k" style="color:#614a00">Before you paste: two things to set in your email tool</div>
                            <p><strong>Add a name field</strong> (first name is enough). Many email tools start a new form with an email box only. Without a name, the name boxes at the checkout stay empty and your emails can't greet the buyer by name.</p>
                            <p><strong>Switch off any captcha</strong> ("I'm not a robot" box). It adds an extra step for buyers, and visitors you already know have to see the pop-up instead of going straight to the checkout.</p>
                        </div>
                        <p class="ccb-small">A form shown inside an iframe can be shown, but not filled in.</p>
                        <details>
                            <summary>The form doesn't appear in the pop-up?</summary>
                            <p><label><input type="checkbox" name="<?php echo esc_attr($field('load_with_page')); ?>" value="1" <?php checked(!empty($p['load_with_page'])); ?>> Load the form's code as the page loads</label></p>
                            <p class="ccb-small" style="margin-top:4px">Off keeps your page fast: the form loads just after the page. Turn this on only if the form doesn't appear.</p>
                        </details>
                    </section>

                    <?php
                    $attach = (string) $p['attach_url'];
                    $attach_key = function ($u) { $h = strtolower((string) wp_parse_url((string) $u, PHP_URL_HOST)); return $h . '/' . trim((string) wp_parse_url((string) $u, PHP_URL_PATH), '/'); };
                    $choices = [];
                    foreach (CPCCB_Admin_Screens::found_checkout_links(25) as $f) {
                        $choices[$f['url']] = preg_replace('#^https://#', '', $f['url']) . ' (found on ' . (int) $f['pages'] . ' ' . ((int) $f['pages'] === 1 ? 'page' : 'pages') . ')';
                    }
                    $home_host = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
                    foreach ($products as $prod) {
                        $u = (string) ($prod['url'] ?? '');
                        if ($u === '' || strtolower((string) wp_parse_url($u, PHP_URL_HOST)) === $home_host) continue;
                        $dup = false;
                        foreach (array_keys($choices) as $c) { if ($attach_key($c) === $attach_key($u)) { $dup = true; break; } }
                        if (!$dup) $choices[$u] = preg_replace('#^https?://#', '', $u) . ' (saved product)';
                    }
                    // WooCommerce: every Add to basket button, or one product's.
                    $woo_choices = [];
                    $woo_all = 0;
                    if ($woo) {
                        $woo_all = class_exists('CPCCB_Woo_Stats') ? (int) CPCCB_Woo_Stats::opts()['woo_popup'] : 0;
                        $woo_choices['woo:all'] = 'WooCommerce: every Add to basket button';
                        $woo_ids = get_posts(['post_type' => 'product', 'post_status' => 'publish', 'numberposts' => 200, 'orderby' => 'title', 'order' => 'ASC', 'fields' => 'ids']);
                        foreach ($woo_ids as $wid) {
                            $woo_choices['woo:' . (int) $wid] = 'WooCommerce: Add to basket for ' . wp_strip_all_tags(get_the_title((int) $wid));
                        }
                    }
                    $choice = '';
                    if ((string) $p['attach_woo'] !== '') {
                        $choice = 'woo:' . (string) $p['attach_woo'];
                    } elseif ($id && $woo_all === (int) $id) {
                        $choice = 'woo:all';
                    } elseif ($attach !== '') {
                        $choice = 'other';
                        foreach (array_keys($choices) as $c) { if ($attach_key($c) === $attach_key($attach)) { $choice = $c; break; } }
                    } elseif (!$id && count($choices) === 1 && !$woo_choices) {
                        $choice = (string) array_key_first($choices);
                    } elseif (!$id && !$choices && $woo && !$woo_all) {
                        $choice = 'woo:all';
                    }
                    ?>
                    <section class="ccb-panel">
                        <h2><span class="ccb-num-badge" aria-hidden="true">2</span>Which Buy buttons open it</h2>
                        <p style="margin:0"><?php echo $woo ? 'Pick the Add to basket buttons, or the ThriveCart product page your Buy buttons link to.' : 'Pick the ThriveCart product page your Buy buttons link to.'; ?> They then open this pop-up first, and your buttons stay as they are.</p>
                        <label class="ccb-label" for="ccb-attach">Show this pop-up when someone clicks a link to</label>
                        <select id="ccb-attach" class="ccb-input" style="max-width:none;width:100%" name="<?php echo esc_attr($field('attach_choice')); ?>">
                            <option value="" <?php selected($choice, ''); ?>>No page: only buttons I link to this pop-up</option>
                            <?php foreach ($woo_choices as $u => $label) : ?>
                                <option value="<?php echo esc_attr($u); ?>" <?php selected($choice, $u); ?>><?php echo esc_html($label); ?></option>
                            <?php endforeach; ?>
                            <?php foreach ($choices as $u => $label) : ?>
                                <option value="<?php echo esc_attr($u); ?>" <?php selected($choice, $u); ?>><?php echo esc_html($label); ?></option>
                            <?php endforeach; ?>
                            <option value="other" <?php selected($choice, 'other'); ?>>A different address</option>
                        </select>
                        <div id="ccb-attach-other" style="margin-top:8px"<?php echo $choice === 'other' ? '' : ' hidden'; ?>>
                            <label class="ccb-label" for="ccb-attach-url" style="margin-top:0">ThriveCart product page</label>
                            <input type="url" id="ccb-attach-url" class="ccb-input" name="<?php echo esc_attr($field('attach_other')); ?>" value="<?php echo esc_attr($choice === 'other' ? $attach : ''); ?>" placeholder="https://yourname.thrivecart.com/your-product/">
                        </div>
                        <p class="ccb-small" id="ccb-dest-note"<?php echo ($choice === '' || strpos($choice, 'woo:') === 0) ? ' hidden' : ''; ?>>After they sign up, the buyer goes to the page they clicked, filled in. No redirect to set in your email tool. Visitors you already know go straight there.</p>
                        <p class="ccb-small" id="ccb-woo-note"<?php echo strpos($choice, 'woo:') === 0 ? '' : ' hidden'; ?>>After they sign up, the product goes into their basket as usual, and the checkout is filled in. No redirect to set in your email tool. Visitors you already know go straight to their basket.<?php echo self::IS_PRO ? ' A product picked on its own pop-up uses that one instead.' : ''; ?></p>
                        <div id="ccb-dest"<?php echo $choice === '' ? '' : ' hidden'; ?>>
                            <?php if ($products) : ?>
                                <label class="ccb-label" for="ccb-product">After they sign up, the buyer goes to</label>
                                <select id="ccb-product" class="ccb-input" name="<?php echo esc_attr($field('product_id')); ?>">
                                    <?php foreach ($products as $pid => $prod) : ?>
                                        <option value="<?php echo (int) $pid; ?>" <?php selected((int) $p['product_id'], (int) $pid); ?>><?php echo esc_html($prod['name'] . ' (' . preg_replace('#^https?://#', '', home_url('/cpccb/' . $pid)) . ')'); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            <?php else : ?>
                                <p class="ccb-small">Pick a page above. Or, to use the link in step 3 only, add a product on the <a href="<?php echo esc_url(admin_url('admin.php?page=cart-conversion-boost#links')); ?>">Settings page</a> so the pop-up knows where to send buyers.</p>
                            <?php endif; ?>
                        </div>
                        <script>
                        (function () {
                            var sel = document.getElementById('ccb-attach');
                            if (!sel) return;
                            var other = document.getElementById('ccb-attach-other'), dest = document.getElementById('ccb-dest'), note = document.getElementById('ccb-dest-note'), wnote = document.getElementById('ccb-woo-note');
                            function show() {
                                var v = sel.value, w = v.indexOf('woo:') === 0;
                                other.hidden = v !== 'other';
                                dest.hidden = v !== '';
                                note.hidden = v === '' || w;
                                wnote.hidden = !w;
                            }
                            sel.addEventListener('change', show);
                        })();
                        </script>
                        <details>
                            <summary>Using BirdSend, AWeber or GetResponse?</summary>
                            <p>BirdSend: set its Post-Submit redirect to this product's CCB URL, so BirdSend can show its captcha if it asks for one. AWeber forms are sent as normal too, so AWeber can show its captcha if it asks for one; Cart Conversion Boost sets their redirect for you. GetResponse forms work as they come: paste in both parts of GetResponse's code (the Web Connect snippet and the form code).</p>
                        </details>
                    </section>

                    <section class="ccb-panel">
                        <?php $attached = (string) $p['attach_url'] !== '' || strpos($choice, 'woo:') === 0; ?>
                        <h2><span class="ccb-num-badge" aria-hidden="true">3</span><?php echo $attached ? 'Other buttons (optional)' : 'Put it on your Buy button'; ?></h2>
                        <?php if ($id) :
                            $link = '#ccb-popup-' . (int) $id;
                            $code = '[ccb_buy_button popup="' . (int) $id . '" text="Buy Now"]'; ?>
                            <p style="margin:0"><?php
                                if (strpos($choice, 'woo:') === 0) {
                                    echo 'Nothing to change: those Add to basket buttons already open this pop-up. To open it from any other button too, use this link or shortcode, in any page builder.';
                                } elseif ((string) $p['attach_url'] !== '') {
                                    echo 'Nothing to change: links to ' . esc_html(preg_replace('#^https?://#', '', (string) $p['attach_url'])) . ' already open this pop-up. To open it from any other button too, use this link or shortcode, in any page builder.';
                                } else {
                                    echo 'Use this as the link of any Buy button, in any page builder.' . ($woo ? ' For Add to basket buttons, pick them in step 2 instead.' : '');
                                }
                            ?></p>
                            <div class="ccb-pop-use-row" style="margin-top:12px">
                                <code><?php echo esc_html($link); ?></code><button type="button" class="ccb-btn-2" data-ccb-copy="<?php echo esc_attr($link); ?>">Copy link</button>
                                <code><?php echo esc_html($code); ?></code><button type="button" class="ccb-btn-2" data-ccb-copy="<?php echo esc_attr($code); ?>">Copy shortcode</button>
                            </div>
                            <p class="ccb-small">Add style="plain" to the shortcode to use your theme's button style, or class="..." for your own.</p>
                        <?php else : ?>
                            <p style="margin:0">Save the pop-up and its link and shortcode appear here.</p>
                        <?php endif; ?>
                    </section>

                    <section class="ccb-panel">
                        <h2>How it looks</h2>
                        <p style="margin:0">Start from a ready-made look, then change any part. The preview updates as you go.</p>
                        <fieldset class="ccb-cards">
                            <legend class="ccb-sr">Ready-made look</legend>
                            <label class="ccb-card"><input type="radio" name="<?php echo esc_attr($field('look')); ?>" value="order" class="ccb-look" <?php checked($p['look'], 'order'); ?>><span><strong>Order step</strong><small>Step cue, progress bar, headline</small></span></label>
                            <label class="ccb-card"><input type="radio" name="<?php echo esc_attr($field('look')); ?>" value="simple" class="ccb-look" <?php checked($p['look'], 'simple'); ?>><span><strong>Simple</strong><small>Headline and form</small></span></label>
                            <label class="ccb-card"><input type="radio" name="<?php echo esc_attr($field('look')); ?>" value="form" class="ccb-look" <?php checked($p['look'], 'form'); ?>><span><strong>Form only</strong></span></label>
                        </fieldset>
                        <div style="display:flex;justify-content:space-between;align-items:flex-end;gap:12px;margin-top:16px">
                            <label class="ccb-label" for="ccb-headline" style="margin:0">Headline</label>
                            <label class="ccb-small" style="margin:0"><input type="checkbox" data-ccb-live="headline_on" name="<?php echo esc_attr($field('headline_on')); ?>" value="1" <?php checked(!empty($p['headline_on'])); ?>> Show</label>
                        </div>
                        <input type="text" id="ccb-headline" class="ccb-input" style="max-width:none" data-ccb-live="headline" name="<?php echo esc_attr($field('headline')); ?>" value="<?php echo esc_attr($p['headline']); ?>">
                        <p class="ccb-small" style="margin-top:6px">Make it feel like the first step of the order, not a newsletter sign-up.</p>
                        <details class="ccb-more">
                            <summary>More: lines of text, colours, size, corners, close button</summary>
                            <table class="form-table" role="presentation"><tbody>
                            <tr><th scope="row">Step cue and progress bar</th>
                                <td><label><input type="checkbox" data-ccb-live="step_on" name="<?php echo esc_attr($field('step_on')); ?>" value="1" <?php checked(!empty($p['step_on'])); ?>> Show</label>
                                    <input type="text" aria-label="Step cue text" data-ccb-live="step_text" name="<?php echo esc_attr($field('step_text')); ?>" value="<?php echo esc_attr($p['step_text']); ?>" style="width:160px">
                                    <input type="text" aria-label="Progress bar colour" class="ccb-color" data-ccb-live="bar_color" name="<?php echo esc_attr($field('bar_color')); ?>" value="<?php echo esc_attr($p['bar_color']); ?>"></td></tr>
                            <tr><th scope="row">Line under the headline</th>
                                <td><label><input type="checkbox" data-ccb-live="subline_on" name="<?php echo esc_attr($field('subline_on')); ?>" value="1" <?php checked(!empty($p['subline_on'])); ?>> Show</label><br>
                                    <input type="text" aria-label="Line under the headline" class="large-text" data-ccb-live="subline" name="<?php echo esc_attr($field('subline')); ?>" value="<?php echo esc_attr($p['subline']); ?>"></td></tr>
                            <tr><th scope="row">Line under the form</th>
                                <td><label><input type="checkbox" data-ccb-live="note_on" name="<?php echo esc_attr($field('note_on')); ?>" value="1" <?php checked(!empty($p['note_on'])); ?>> Show</label><br>
                                    <input type="text" aria-label="Line under the form" class="large-text" data-ccb-live="note" name="<?php echo esc_attr($field('note')); ?>" value="<?php echo esc_attr($p['note']); ?>"></td></tr>
                            <tr><th scope="row"><label for="ccb-width">Width</label></th>
                                <td><input type="number" id="ccb-width" min="300" max="900" step="10" data-ccb-live="width" name="<?php echo esc_attr($field('width')); ?>" value="<?php echo (int) $p['width']; ?>" style="width:90px"> px <span class="description">(full width on phones)</span></td></tr>
                            <tr><th scope="row">Background</th>
                                <td><input type="text" aria-label="Background colour" class="ccb-color" data-ccb-live="bg" name="<?php echo esc_attr($field('bg')); ?>" value="<?php echo esc_attr($p['bg']); ?>"></td></tr>
                            <tr><th scope="row"><label for="ccb-radius">Corners</label></th>
                                <td><input type="number" id="ccb-radius" min="0" max="40" data-ccb-live="radius" name="<?php echo esc_attr($field('radius')); ?>" value="<?php echo (int) $p['radius']; ?>" style="width:90px"> px</td></tr>
                            <tr><th scope="row"><label for="ccb-dim">Page behind</label></th>
                                <td><input type="range" id="ccb-dim" min="0" max="90" data-ccb-live="dim" name="<?php echo esc_attr($field('dim')); ?>" value="<?php echo (int) $p['dim']; ?>"> <span id="ccb-dim-val"><?php echo (int) $p['dim']; ?></span>% darker</td></tr>
                            <tr><th scope="row">Close button</th>
                                <td><label><input type="checkbox" data-ccb-live="close_on" name="<?php echo esc_attr($field('close_on')); ?>" value="1" <?php checked(!empty($p['close_on'])); ?>> Show</label>
                                    <select aria-label="Close button colour" data-ccb-live="close_style" name="<?php echo esc_attr($field('close_style')); ?>">
                                        <option value="dark" <?php selected($p['close_style'], 'dark'); ?>>Dark</option>
                                        <option value="light" <?php selected($p['close_style'], 'light'); ?>>Light</option>
                                    </select></td></tr>
                            <tr><th scope="row"><label for="ccb-class">Extra CSS class</label></th>
                                <td><input type="text" id="ccb-class" name="<?php echo esc_attr($field('css_class')); ?>" value="<?php echo esc_attr($p['css_class']); ?>" class="regular-text">
                                    <p class="description">Optional, for your own CSS.</p></td></tr>
                            </tbody></table>
                        </details>
                    </section>

                    <div class="ccb-save"><?php submit_button($id ? 'Save pop-up' : 'Save and preview', 'primary', 'submit', false); ?></div>
                </div>
                <aside class="ccb-edit-side" aria-label="Preview">
                    <div class="ccb-k" style="margin-bottom:6px">Preview</div>
                    <?php if ($preview) : ?>
                        <iframe id="ccb-preview" title="Pop-up preview" src="<?php echo esc_url($preview); ?>"></iframe>
                        <p class="ccb-small">The look updates as you change it. Save to see changes to the form code.</p>
                    <?php else : ?>
                        <div class="ccb-panel"><p style="margin:0">Save the pop-up to see a preview with your form inside.</p></div>
                    <?php endif; ?>
                </aside>
            </div>
        </form>
        <script>
        jQuery(function ($) {
            var looks = {
                order: {step_on: true, headline_on: true, note_on: true},
                simple: {step_on: false, headline_on: true, note_on: false},
                form: {step_on: false, headline_on: false, note_on: false, subline_on: false}
            };
            function frameDoc() {
                var f = document.getElementById('ccb-preview');
                try { return f && f.contentDocument; } catch (e) { return null; }
            }
            function val(el) { return el.type === 'checkbox' ? el.checked : el.value; }
            function live() {
                var dv = document.getElementById('ccb-dim-val'), dim = document.querySelector('[data-ccb-live="dim"]');
                if (dv && dim) dv.textContent = dim.value;
                var d = frameDoc();
                var pop = d && d.querySelector('.ccb-pop');
                if (!pop) return;
                var get = function (k) { var el = document.querySelector('[data-ccb-live="' + k + '"]'); return el ? val(el) : null; };
                pop.style.setProperty('--ccb-w', (parseInt(get('width'), 10) || 540) + 'px');
                pop.style.setProperty('--ccb-bg', get('bg') || '#ffffff');
                pop.style.setProperty('--ccb-r', (parseInt(get('radius'), 10) || 0) + 'px');
                pop.style.setProperty('--ccb-dim', ((parseInt(get('dim'), 10) || 0) / 100).toFixed(2));
                pop.style.setProperty('--ccb-bar', get('bar_color') || '#5C57F2');
                var show = function (sel, on) { pop.querySelectorAll(sel).forEach(function (e) { if (on) e.removeAttribute('hidden'); else e.setAttribute('hidden', ''); }); };
                show('.ccb-pop__step, .ccb-pop__bar', get('step_on'));
                show('.ccb-pop__headline', get('headline_on'));
                show('.ccb-pop__sub', get('subline_on'));
                show('.ccb-pop__note', get('note_on'));
                show('.ccb-pop__close', get('close_on'));
                var t = function (sel, k) { var e = pop.querySelector(sel); if (e) e.textContent = get(k); };
                t('.ccb-pop__step', 'step_text'); t('.ccb-pop__headline', 'headline'); t('.ccb-pop__sub', 'subline'); t('.ccb-pop__note', 'note');
                var c = pop.querySelector('.ccb-pop__close');
                if (c) c.className = 'ccb-pop__close ccb-pop__close--' + (get('close_style') === 'light' ? 'light' : 'dark');
            }
            function warn() {
                var code = $('#ccb-code').val() || '', box = $('#ccb-code-warn'), msg = '';
                if (/<iframe/i.test(code) && !/<form/i.test(code)) {
                    msg = 'This form is shown in an iframe, so Cart Conversion Boost can\'t fill it in or use silent opt-in. It will still open in the pop-up.';
                    if (/sibforms|sendinblue|brevo/i.test(code)) msg += ' In Brevo, choose the "HTML" embed option instead.';
                    if (/typeform|jotform|docs\.google/i.test(code)) msg += ' Forms from this tool always use an iframe.';
                }
                if (/hsforms|hs-scripts|hbspt/i.test(code)) msg = (msg ? msg + ' ' : '') + 'HubSpot: only forms built in HubSpot\'s legacy form editor, set as raw HTML, can be filled in. Forms from HubSpot\'s new editor use an iframe.';
                box.toggle(!!msg).find('p').text(msg);
            }
            $('.ccb-look').on('change', function () {
                var l = looks[this.value] || {};
                Object.keys(l).forEach(function (k) { $('[data-ccb-live="' + k + '"]').prop('checked', l[k]); });
                live();
            });
            $(document).on('input change', '[data-ccb-live]', live);
            $('#ccb-code').on('input', warn);
            $('#ccb-preview').on('load', live);
            if ($.fn.wpColorPicker) $('.ccb-color').wpColorPicker({change: function () { setTimeout(live, 0); }, clear: live});
            warn();
            live();
        });
        </script>
        <?php
    }

    public function handle_save(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('Not allowed');
        }
        check_admin_referer('cpccb_popup_save');
        $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every field is sanitised one by one below, each for its own type.
        $in = isset($_POST['popup']) && is_array($_POST['popup']) ? wp_unslash($_POST['popup']) : [];
        $d = $this->data();

        if ($id === 0 && !self::IS_PRO && count($d['items']) >= 1) {
            wp_safe_redirect($this->admin_url_for(['cpccb_msg' => 'limit']));
            exit;
        }

        $code = (string) ($in['code'] ?? '');
        $msg = 'saved';
        if (!current_user_can('unfiltered_html')) {
            $clean = wp_kses_post($code);
            if ($clean !== $code) {
                $msg = 'stripped';
            }
            $code = $clean;
        }
        $hex = function ($v, $fallback) { $c = sanitize_hex_color((string) $v); return $c ?: $fallback; };
        $look = in_array(($in['look'] ?? ''), ['order', 'simple', 'form'], true) ? $in['look'] : 'order';

        $p = [
            'name' => sanitize_text_field($in['name'] ?? ''),
            'code' => $code,
            'product_id' => (int) ($in['product_id'] ?? 0),
            'load_with_page' => !empty($in['load_with_page']),
            'look' => $look,
            'width' => max(300, min(900, (int) ($in['width'] ?? 540))),
            'bg' => $hex($in['bg'] ?? '', '#ffffff'),
            'radius' => max(0, min(40, (int) ($in['radius'] ?? 14))),
            'dim' => max(0, min(90, (int) ($in['dim'] ?? 60))),
            'close_on' => !empty($in['close_on']),
            'close_style' => (($in['close_style'] ?? '') === 'light') ? 'light' : 'dark',
            'step_on' => !empty($in['step_on']),
            'step_text' => sanitize_text_field($in['step_text'] ?? ''),
            'bar_color' => $hex($in['bar_color'] ?? '', '#5C57F2'),
            'headline_on' => !empty($in['headline_on']),
            'headline' => sanitize_text_field($in['headline'] ?? ''),
            'subline_on' => !empty($in['subline_on']),
            'subline' => sanitize_text_field($in['subline'] ?? ''),
            'note_on' => !empty($in['note_on']),
            'note' => sanitize_text_field($in['note'] ?? ''),
            'css_class' => sanitize_text_field($in['css_class'] ?? ''),
            'attach_url' => self::clean_attach($in),
            'attach_woo' => self::clean_attach_woo($in),
        ];
        if (self::needs_page_load($code)) {
            $p['load_with_page'] = true;
        }

        if ($id === 0 || !isset($d['items'][$id])) {
            $id = $d['next_id'];
            $d['next_id'] = $id + 1; // numbers are permanent and never handed out twice
        }
        // One pop-up per product: picking a product here takes it from any other pop-up.
        if ($p['attach_woo'] !== '') {
            foreach ($d['items'] as $other => $op) {
                if ((int) $other !== $id && is_array($op) && (string) ($op['attach_woo'] ?? '') === $p['attach_woo']) {
                    $d['items'][$other]['attach_woo'] = '';
                }
            }
        }
        $d['items'][$id] = $p;
        update_option(self::OPTION, $d, false);
        if (class_exists('CPCCB_Woo_Stats') && isset($in['attach_choice'])) {
            CPCCB_Woo_Stats::set_all_popup($id, trim((string) $in['attach_choice']) === 'woo:all');
        }

        wp_safe_redirect($this->admin_url_for(['edit' => $id, 'cpccb_msg' => $msg]));
        exit;
    }

    /** The checkout page a pop-up opens on: a picked address, or one typed in. Web addresses only, not this site. */
    private static function clean_attach(array $in): string
    {
        $choice = trim((string) ($in['attach_choice'] ?? ''));
        if (strpos($choice, 'woo:') === 0) {
            return '';
        }
        $url = $choice === 'other' ? trim((string) ($in['attach_other'] ?? '')) : $choice;
        if ($url === '') {
            return '';
        }
        if (!preg_match('#^https?://#i', $url)) {
            $url = 'https://' . $url;
        }
        $url = esc_url_raw($url, ['http', 'https']);
        $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
        if ($host === '' || $host === strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST))) {
            return '';
        }
        return $url;
    }

    /** The WooCommerce product a pop-up opens on ("woo:123"), as its number; "" for none. */
    private static function clean_attach_woo(array $in): string
    {
        $choice = trim((string) ($in['attach_choice'] ?? ''));
        if (!preg_match('/^woo:(\d+)$/', $choice, $m) || !class_exists('WooCommerce')) {
            return '';
        }
        return get_post_type((int) $m[1]) === 'product' ? (string) (int) $m[1] : '';
    }

    /** host/path of an address, the way pop-ups match links (no query, no trailing slash). */
    public static function attach_key(string $url): string
    {
        return strtolower((string) wp_parse_url($url, PHP_URL_HOST)) . '/' . trim((string) wp_parse_url($url, PHP_URL_PATH), '/');
    }

    public function handle_delete(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('Not allowed');
        }
        $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        check_admin_referer('cpccb_popup_delete_' . $id);
        $d = $this->data();
        unset($d['items'][$id]);
        update_option(self::OPTION, $d, false);
        wp_safe_redirect($this->admin_url_for(['cpccb_msg' => 'deleted']));
        exit;
    }

    /** The preview shown beside the edit screen: the pop-up, open, with the real form inside. */
    public function maybe_preview(): void
    {
        if (!isset($_GET['ccb_popup_preview'])) {
            return;
        }
        $id = (int) $_GET['ccb_popup_preview'];
        $nonce = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';
        if (!current_user_can('manage_options') || !wp_verify_nonce($nonce, 'cpccb_popup_preview_' . $id)) {
            return;
        }
        $all = $this->all();
        if (!isset($all[$id])) {
            return;
        }
        $p = $all[$id];
        $p['load_with_page'] = true;
        nocache_headers();
        // phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- admin-only preview (capability and nonce checked above) of the pop-up's own markup, which render() and css() build from escaped values. The form code is the site owner's own, as saved.
        echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Pop-up preview</title>'
            . '<style>body{margin:0;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;background:#F4F7F7;min-height:100vh}</style>'
            . $this->css() . '</head><body>'
            . $this->render($id, $p, true)
            . '</body></html>';
        // phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
        exit;
    }
}
