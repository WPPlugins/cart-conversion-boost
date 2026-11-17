<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Name greeting (added in 0.0.19).
 *
 * [ccb_first_name default="friend"]      a span the front-end script fills with the known visitor's first name.
 * [ccb_known]...[/ccb_known]             shown only to visitors Cart Conversion Boost already knows.
 * [ccb_unknown]...[/ccb_unknown]         shown only to new visitors.
 * The classes ccb-first-name, ccb-known and ccb-unknown do the same on any element.
 *
 * The visitor's name is never read here in PHP (it lives only in the visitor's browser),
 * so this works on cached pages: PHP prints the defaults and the front-end script swaps
 * in the name. A tiny stylesheet in the page head hides known-only blocks until the
 * script says the visitor is known, so new visitors never see them flash.
 */
class CPCCB_Greeting
{
    /** Tags a [ccb_known] / [ccb_unknown] block may use. */
    const TAGS = ['div', 'span', 'p', 'section'];

    public function __construct()
    {
        add_action('init', [$this, 'register_shortcodes']);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_style']);
    }

    public function register_shortcodes(): void
    {
        add_shortcode('ccb_first_name', [$this, 'first_name']);
        add_shortcode('ccb_known', [$this, 'known']);
        add_shortcode('ccb_unknown', [$this, 'unknown']);
    }

    /**
     * Printed on every front-end page (about 150 bytes, plus a 250-byte head script), even if the plugin is switched off,
     * so a known-only block is never shown to the wrong visitor.
     */
    public function enqueue_style(): void
    {
        if (is_admin()) {
            return;
        }
        wp_register_style('cpccb-greeting', false, [], '0.0.19');
        wp_enqueue_style('cpccb-greeting');
        wp_add_inline_style('cpccb-greeting', self::css());
        // Some page builders strip every stylesheet a plugin adds on their own landing pages
        // (Thrive Architect landing pages do) but keep scripts. This tiny head script adds the
        // same two rules before the page is drawn when the stylesheet above is missing.
        wp_register_script('cpccb-greeting', false, [], '0.0.19', false);
        wp_enqueue_script('cpccb-greeting');
        wp_add_inline_script('cpccb-greeting', '(function(){if(document.getElementById("cpccb-greeting-inline-css")){return;}var s=document.createElement("style");s.id="cpccb-greeting-head-css";s.textContent=' . wp_json_encode(self::css()) . ';(document.head||document.documentElement).appendChild(s);})();');
    }

    public static function css(): string
    {
        return 'html:not(.ccb-visitor-known) .ccb-known{display:none!important}'
            . 'html.ccb-visitor-known .ccb-unknown{display:none!important}';
    }

    public function first_name($atts): string
    {
        $atts = shortcode_atts(['default' => __('friend', 'cart-conversion-boost')], $atts, 'ccb_first_name');
        return '<span class="ccb-first-name">' . esc_html((string) $atts['default']) . '</span>';
    }

    public function known($atts, $content = null): string
    {
        return $this->block('ccb-known', $atts, $content, 'ccb_known');
    }

    public function unknown($atts, $content = null): string
    {
        return $this->block('ccb-unknown', $atts, $content, 'ccb_unknown');
    }

    private function block(string $class, $atts, $content, string $shortcode): string
    {
        $atts = shortcode_atts(['tag' => 'div'], $atts, $shortcode);
        $tag = strtolower((string) $atts['tag']);
        if (!in_array($tag, self::TAGS, true)) {
            $tag = 'div';
        }
        // The block's own content is the site owner's post content: it is run through the
        // other shortcodes (so [ccb_first_name] and form shortcodes work inside) as normal.
        $inner = self::tidy_autop((string) $content, $tag);
        $inner = do_shortcode($inner);
        return '<' . $tag . ' class="' . esc_attr($class) . '">' . $inner . '</' . $tag . '>';
    }

    /**
     * The block editor's Shortcode block (and the classic editor) add paragraph tags around
     * the shortcode's lines before shortcodes run, which leaves a stray <br />, </p> or <p>
     * at the edges of the content. Remove those and balance what is left.
     */
    private static function tidy_autop(string $inner, string $tag): string
    {
        $inner = (string) preg_replace('#^(?:\s|<br\s*/?>|</p>)+#i', '', $inner);
        $inner = (string) preg_replace('#(?:\s|<br\s*/?>|<p>)+$#i', '', $inner);
        if ($tag === 'span' || $tag === 'p') {
            // Inline use: no paragraphs inside.
            $inner = (string) preg_replace('#</p>\s*<p>#i', '<br>', $inner);
            return (string) preg_replace('#</?p>#i', '', $inner);
        }
        if (stripos($inner, '</p>') !== false && !preg_match('#^<p[\s>]#i', $inner)) {
            $inner = '<p>' . $inner;
        }
        if (preg_match('#<p[\s>]#i', $inner) && !preg_match('#</p>$#i', $inner)) {
            $inner .= '</p>';
        }
        return $inner;
    }

    /**
     * The "Name greeting" help box on the settings page.
     */
    public static function render_help(): void
    {
        $examples = [
            '[ccb_first_name default="friend"]',
            'Hi [ccb_first_name default="friend"], your checkout is ready.',
            '<span class="ccb-first-name">friend</span>',
            '[ccb_known]Welcome back! Your details are saved, so checkout takes seconds.[/ccb_known]',
            '[ccb_unknown]Join the list and get the free guide.[/ccb_unknown]',
            'Hi [ccb_first_name][ccb_known tag="span"], good to see you again[/ccb_known]!',
        ];
        ?>
        <div id="cpccb-name-greeting" style="margin: 24px 0; padding: 14px 16px; background: #fff; border: 1px solid #ccd0d4; border-left: 4px solid #0073aa; max-width: 760px; font-size: 13.5px; line-height: 1.6;">
            <h2 style="margin-top:0;"><?php echo esc_html__('Name greeting', 'cart-conversion-boost'); ?></h2>
            <p style="margin-top:0;"><?php echo esc_html__('Greet a visitor by first name on any page once Cart Conversion Boost knows them (after they sign up, or when they arrive from one of your emails). New visitors see the default word instead. With Sitewide Identity Persistence on, the greeting follows them to every page of their visit. Works on cached pages. No setting to switch on.', 'cart-conversion-boost'); ?></p>
            <p><strong><?php echo esc_html__('Copy and paste:', 'cart-conversion-boost'); ?></strong></p>
            <?php foreach ($examples as $ex): ?>
                <p style="margin:6px 0; display:flex; gap:8px; align-items:center;">
                    <input type="text" readonly value="<?php echo esc_attr($ex); ?>" style="flex:1; font-family: monospace; font-size: 12.5px;" onclick="this.select();">
                    <button type="button" class="button cpccb-greet-copy" data-copy="<?php echo esc_attr($ex); ?>"><?php echo esc_html__('Copy', 'cart-conversion-boost'); ?></button>
                </p>
            <?php endforeach; ?>
            <p style="margin-bottom:0;">
                <?php echo esc_html__('Page builder without shortcodes (Thrive Architect text, Elementor headings): add the CSS class ccb-first-name to a text element whose text is just the default word, for example "friend" (Elementor: Advanced > CSS Classes). Or type the span example above into the text in HTML mode. The classes ccb-known and ccb-unknown show or hide any element or section in the same way. Add tag="span" to [ccb_known] or [ccb_unknown] to use them inside a sentence. The name can take a moment to appear after the page loads.', 'cart-conversion-boost'); ?>
            </p>
        </div>
        <?php
    }
}
