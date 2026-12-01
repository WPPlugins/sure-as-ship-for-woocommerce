<?php
/**
 * Order shipped email (plain text), sent when Sure As Ship books the order's shipment.
 *
 * Override it by copying it to yourtheme/woocommerce/emails/plain/sureasship-order-shipped.php.
 *
 * @package SureAsShip
 * @version 2.0.32
 *
 * @var WC_Order $order
 * @var string   $email_heading
 * @var string   $message
 * @var string   $carrier
 * @var string   $tracking_number  Every parcel's number: "A", or "A and B".
 * @var string   $tracking_url     The carrier's tracking page for the first, or ''.
 * @var array    $parcels          Each parcel's number, url and label ("Parcel 1 of 2").
 * @var string   $additional_content
 * @var bool     $sent_to_admin
 * @var bool     $plain_text
 * @var WC_Email $email
 */

defined('ABSPATH') || exit;

echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n";
echo esc_html(wp_strip_all_tags($email_heading));
echo "\n=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";

if ($order->get_billing_first_name() !== '') {
    /* translators: %s: customer first name */
    echo sprintf(esc_html__('Hi %s,', 'sure-as-ship-for-woocommerce'), esc_html($order->get_billing_first_name())) . "\n\n";
} else {
    echo esc_html__('Hi,', 'sure-as-ship-for-woocommerce') . "\n\n";
}

echo esc_html(wp_strip_all_tags(wptexturize($message))) . "\n\n";

if ($tracking_url !== '' && count($parcels) > 1) {
    /* translators: %s: carrier name, e.g. Canada Post */
    echo sprintf(esc_html__('Track your parcels with %s:', 'sure-as-ship-for-woocommerce'), esc_html($carrier)) . "\n\n";
    foreach ($parcels as $parcel) {
        echo esc_html(SureAsShip_Parcel_Tracking::text($parcel)) . "\n" . esc_url_raw($parcel['url']) . "\n\n";
    }
} elseif ($tracking_url !== '') {
    /* translators: %s: carrier name, e.g. Canada Post */
    echo sprintf(esc_html__('Track your parcel with %s:', 'sure-as-ship-for-woocommerce'), esc_html($carrier)) . "\n";
    echo esc_url_raw($tracking_url) . "\n\n";
}

echo "----------------------------------------\n\n";

do_action('woocommerce_email_order_details', $order, $sent_to_admin, $plain_text, $email);
do_action('woocommerce_email_order_meta', $order, $sent_to_admin, $plain_text, $email);
do_action('woocommerce_email_customer_details', $order, $sent_to_admin, $plain_text, $email);

echo "\n----------------------------------------\n\n";

if ($additional_content) {
    echo esc_html(wp_strip_all_tags(wptexturize($additional_content)));
    echo "\n\n----------------------------------------\n\n";
}

echo wp_kses_post(apply_filters('woocommerce_email_footer_text', get_option('woocommerce_email_footer_text')));
