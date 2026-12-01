<?php
/**
 * Uninstall cleanup.
 *
 * Removes the plugin's settings and cached data. Order meta (tracking numbers,
 * shipment IDs, return records) is deliberately kept: it is part of the store's
 * order history and stays meaningful after the plugin is gone.
 *
 * A pre-2.0 copy under the old folder name shares these options, so nothing is
 * removed while that copy is still installed.
 *
 * @package SureAsShip_WooCommerce
 */

defined('WP_UNINSTALL_PLUGIN') || exit;

if (file_exists(WP_PLUGIN_DIR . '/sureasship-woocommerce/sureasship-woocommerce.php')) {
    return;
}

global $wpdb;

delete_option('woocommerce_sureasship_settings');
delete_option('sureasship_version');
delete_option('sureasship_currency_mismatch');
delete_option('sureasship_auto_book_failures');
delete_metadata('user', 0, 'sureasship_setup_notice_dismissed', '', true);

// Per-shipping-zone instance settings: woocommerce_sureasship_{instance_id}_settings.
$sureasship_options = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    $wpdb->prepare(
        "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
        $wpdb->esc_like('woocommerce_sureasship_') . '%' . $wpdb->esc_like('_settings')
    )
);
foreach ($sureasship_options as $sureasship_option) {
    delete_option($sureasship_option);
}

// Cached rates, booking locks and customs-document checks.
$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    $wpdb->prepare(
        "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
        $wpdb->esc_like('_transient_sureasship_') . '%',
        $wpdb->esc_like('_transient_timeout_sureasship_') . '%',
        $wpdb->esc_like('sureasship_lock_') . '%'
    )
);

// Anything else this plugin has ever stored as a sureasship_* option. The four named
// deletes above are a hand-maintained list, and a hand-maintained list is only as good as
// whoever last remembered it: sureasship_account_currency, added in 2.0.6, was missed and
// survived uninstall (caught by the cleanroom's "no option matching %sureasship% remains"
// assertion, 2026-09-18). This sweep catches that one and every option added after it.
// The underscore is escaped — unescaped it is a single-character wildcard in LIKE.
// Order meta is _sureasship_* on POSTMETA, not options, so order history is untouched.
$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    $wpdb->prepare(
        "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
        $wpdb->esc_like('sureasship_') . '%'
    )
);

// Queued background bookings.
if (function_exists('as_unschedule_all_actions')) {
    as_unschedule_all_actions('sureasship_auto_book_order');
    as_unschedule_all_actions('sureasship_catalog_send_products');
}
