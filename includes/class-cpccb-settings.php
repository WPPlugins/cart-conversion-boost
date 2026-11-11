<?php

if (!defined('ABSPATH')) {
    exit;
}

class CPCCB_Settings
{

    private string $option_key = 'cpccb_redirector_settings';

    public function __construct()
    {
        add_action('init', [$this, 'maybe_initialize_settings']);
    }

    /**
     * Default settings
     */
    public function get_defaults(): array
    {
        return [
                'enabled'            => true,
                'tve_inject_enabled' => true,
                'tve_inject_mode'    => 'session', // 'url' = URL Mode, 'session' = Sitewide Identity Persistence
                'optin_prefill_enabled' => true, // pre-fill Thrive and Kit opt-in forms for known visitors
                'silent_optin_enabled' => true, // known visitor: skip the Buy-button lightbox, submit it unseen
                'silent_optin_message' => 'One moment - taking you to your order...',
                'popup_enabled'      => false, // "Buy" Button Pop-ups (off until the seller ticks it)
                'next_product_id'    => 0, // next permanent link number to hand out
                'products'           => [] // each: ['name' => '', 'url' => '', 'uuid' => '']
        ];
    }

    /**
     * Ensure settings exist in DB
     */
    public function maybe_initialize_settings(): void
    {
        $saved = get_option($this->option_key);
        if ($saved === false) {
            add_option($this->option_key, $this->get_defaults());
            return;
        }
        // Settings saved by a version without permanent link numbers: store the
        // numbers now (each product keeps the number it already had).
        if (is_array($saved) && !array_key_exists('next_product_id', $saved)) {
            update_option($this->option_key, $this->get_settings());
        }
    }

    /**
     * Get all settings (merged with defaults).
     * Every product also gets its permanent link number ("id") here.
     */
    public function get_settings(): array
    {
        $saved = get_option($this->option_key, []);
        if (!is_array($saved)) {
            $saved = [];
        }
        // Settings saved before permanent link numbers existed have no "next_product_id".
        $legacy = !array_key_exists('next_product_id', $saved);
        $settings = wp_parse_args($saved, $this->get_defaults());
        return self::with_product_ids($settings, $legacy);
    }

    /**
     * Permanent link numbers.
     *
     * Each product has an "id" that is used in its Cart Conversion Boost URL
     * (/cpccb/{id}). Once a number has been given to a product it never changes,
     * and the number of a removed product is never given to another product.
     *
     * Older versions used the product's position in the list as the number, so
     * for settings saved by those versions ($legacy) each product keeps the
     * number it already had: its position.
     */
    public static function with_product_ids(array $settings, bool $legacy = false): array
    {
        $products = (isset($settings['products']) && is_array($settings['products'])) ? array_values($settings['products']) : [];
        $used = [];

        foreach ($products as $i => $product) {
            if (!is_array($product)) {
                $products[$i] = $product = ['name' => '', 'url' => '', 'uuid' => ''];
            }
            if (isset($product['id']) && is_numeric($product['id']) && (int) $product['id'] >= 0 && !isset($used[(int) $product['id']])) {
                $products[$i]['id'] = (int) $product['id'];
                $used[(int) $product['id']] = true;
            } else {
                unset($products[$i]['id']);
            }
        }

        if ($legacy) {
            foreach ($products as $i => $product) {
                if (!isset($product['id']) && !isset($used[$i])) {
                    $products[$i]['id'] = $i;
                    $used[$i] = true;
                }
            }
        }

        $next = max((int) ($settings['next_product_id'] ?? 0), empty($used) ? 0 : max(array_keys($used)) + 1);

        foreach ($products as $i => $product) {
            if (!isset($product['id'])) {
                $products[$i]['id'] = $next;
                $next++;
            }
        }

        $settings['products'] = $products;
        $settings['next_product_id'] = $next;

        return $settings;
    }

    /**
     * Update all settings
     */
    public function update_settings($settings): bool
    {
        return update_option($this->option_key, $settings);
    }

    /**
     * Get enabled status
     */
    public function is_enabled(): bool
    {
        $settings = $this->get_settings();
        return !empty($settings['enabled']);
    }

    /**
     * Get all products
     */
    public function get_products()
    {
        $settings = $this->get_settings();
        return $settings['products'];
    }

    /**
     * The free version works with one product: the first one in the list.
     * (A site that has used Cart Conversion Boost Pro may have more saved. They
     * are kept, with their link numbers, but only the first one is pre-filled.)
     *
     * @return array|null The active product, or null when none is saved.
     */
    public function get_active_product(): ?array
    {
        $products = $this->get_products();
        $first = is_array($products) ? reset($products) : false;
        return (is_array($first) && !empty($first['url'])) ? $first : null;
    }

    /**
     * Add a product
     */
    public function add_product($name, $url): bool
    {
        $settings = $this->get_settings();

        $settings['products'][] = [
                'name' => sanitize_text_field($name),
                'url' => esc_url_raw($url),
                'uuid' => $this->generate_uuid(),
                'id' => (int) $settings['next_product_id'], // permanent link number
        ];
        $settings['next_product_id'] = (int) $settings['next_product_id'] + 1;

        return $this->update_settings($settings);
    }

    /**
     * Remove product by UUID
     */
    public function remove_product($uuid): bool
    {
        $settings = $this->get_settings();

        // The other products keep their link numbers; the removed number is not used again.
        $settings['products'] = array_values(array_filter($settings['products'], function ($product) use ($uuid) {
            return $product['uuid'] !== $uuid;
        }));

        return $this->update_settings($settings);
    }

    /**
     * Generate unique ID
     */
    private function generate_uuid(): string
    {
        return wp_generate_uuid4();
    }

}