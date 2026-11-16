<?php
/**
 * Plugin Name: Sure As Ship for WooCommerce
 * Plugin URI: https://sureasship.com/woocommerce
 * Description: Live Canada Post, FedEx, UPS, and Purolator rates at checkout, plus label booking, tracking, and returns from the order screen. Requires a Sure As Ship account.
 * Version: 2.0.23
 * Author: Sure As Ship
 * Author URI: https://sureasship.com
 * Text Domain: sure-as-ship-for-woocommerce
 * Requires at least: 6.5
 * Requires PHP: 8.0
 * Requires Plugins: woocommerce
 * WC requires at least: 9.0
 * WC tested up to: 11.2
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

defined('ABSPATH') || exit;

// A store that installed the pre-2.0 zip has the same plugin under the old
// "sureasship-woocommerce" folder. WordPress loads plugins alphabetically, so this
// copy loads first; if it declared its classes, the old copy would then fatal the
// whole site redeclaring them. So while the old copy is active this one stands
// down, and activating this one switches the old one off (settings are shared).
$sureasship_legacy_plugin = 'sureasship-woocommerce/sureasship-woocommerce.php';
if (class_exists('SureAsShip_WooCommerce', false)
    || in_array($sureasship_legacy_plugin, (array) get_option('active_plugins', []), true)
    || (is_multisite() && isset(((array) get_site_option('active_sitewide_plugins', []))[$sureasship_legacy_plugin]))
) {
    register_activation_hook(__FILE__, static function () use ($sureasship_legacy_plugin) {
        deactivate_plugins($sureasship_legacy_plugin, true);
    });
    add_action('admin_notices', static function () {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!current_user_can('activate_plugins') || !$screen || $screen->id !== 'plugins') {
            return;
        }
        echo '<div class="notice notice-warning"><p>' .
            esc_html__('An older copy of Sure As Ship for WooCommerce (folder "sureasship-woocommerce") is active, so this copy is paused. Deactivate and delete the older copy; your settings carry over.', 'sure-as-ship-for-woocommerce') .
            '</p></div>';
    });
    return;
}
unset($sureasship_legacy_plugin);

// Plugin constants
define('SUREASSHIP_VERSION', '2.0.23');
define('SUREASSHIP_PLUGIN_FILE', __FILE__);
define('SUREASSHIP_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('SUREASSHIP_PLUGIN_URL', plugin_dir_url(__FILE__));

require_once SUREASSHIP_PLUGIN_DIR . 'includes/class-sureasship-plugin.php';

SureAsShip();
