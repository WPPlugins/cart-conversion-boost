<?php
/*
 * Plugin Name: Cart Conversion Boost
 * Description: Create a bridge between your opt-in forms (Thrive Themes, Elementor, Kit, Flodesk and more) & ThriveCart or WooCommerce. Pre-fill your payment page with name and email address. Convert more sales.
 * Author: Cart Conversion Boost
 * Author URI: https://cartconversionboost.com/about/
 * Plugin URI: https://cartconversionboost.com
 * Version: 0.0.23
 * WC requires at least: 8.3
 * WC tested up to: 11.3
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * Requires PHP: 8.0
 */

if (!defined('ABSPATH')) {
    exit;
}


register_activation_hook(__FILE__, function () {
    include_once(ABSPATH . 'wp-admin/includes/plugin.php');

    // Check if free plugin class already exists
    if (class_exists('CPCCB_Pro_Settings')) {

        deactivate_plugins(plugin_basename(__FILE__));

        wp_die(
            '⚠️ Cart Conversion Boost Pro plugin is currently active. Please deactivate the PRO version before activating the Free version.',
            'Plugin Activation Error',
            ['back_link' => false, 'link_url' => esc_url(admin_url('plugins.php')), 'link_text' => 'Go to Plugins Page']
        );
    }
});


const CPCCB_REDIRECTOR_FILE = __FILE__;
const CPCCB_REDIRECTOR_PATH = __DIR__;
define('CPCCB_REDIRECTOR_URL', plugin_dir_url(CPCCB_REDIRECTOR_FILE));

require_once CPCCB_REDIRECTOR_PATH . '/includes/class-cpccb-identity.php';
require_once CPCCB_REDIRECTOR_PATH . '/includes/class-cpccb-settings.php';
require_once CPCCB_REDIRECTOR_PATH . '/includes/class-cpccb-admin-ui.php';
require_once CPCCB_REDIRECTOR_PATH . '/includes/class-cpccb-url-handler.php';
require_once CPCCB_REDIRECTOR_PATH . '/includes/class-cpccb-popups.php';
require_once CPCCB_REDIRECTOR_PATH . '/includes/class-cpccb-greeting.php';
require_once CPCCB_REDIRECTOR_PATH . '/includes/class-cpccb-admin-screens.php';
require_once CPCCB_REDIRECTOR_PATH . '/includes/class-cpccb-woo-stats.php';


new CPCCB_Settings();
new CPCCB_Admin_UI();
new CPCCB_URL_Handler();
new CPCCB_Popups(new CPCCB_Settings());
new CPCCB_Greeting();
new CPCCB_Woo_Stats(new CPCCB_Settings());
CPCCB_Admin_Screens::init();