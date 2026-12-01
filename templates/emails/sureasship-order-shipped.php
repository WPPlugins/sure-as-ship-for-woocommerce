<?php
/**
 * Order shipped email (HTML), sent when Sure As Ship books the order's shipment.
 *
 * Override it by copying it to yourtheme/woocommerce/emails/sureasship-order-shipped.php.
 * The subject, heading, message and additional content are set under WooCommerce >
 * Settings > Emails > Order shipped (Sure As Ship), with no template change.
 *
 * @package SureAsShip
 * @version 2.0.32
 *
 * @var WC_Order $order
 * @var string   $email_heading
 * @var string   $message          The merchant's message, placeholders filled in.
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

do_action('woocommerce_email_header', $email_heading, $email); ?>

<p>
<?php
if ($order->get_billing_first_name() !== '') {
    /* translators: %s: customer first name */
    printf(esc_html__('Hi %s,', 'sure-as-ship-for-woocommerce'), esc_html($order->get_billing_first_name()));
} else {
    esc_html_e('Hi,', 'sure-as-ship-for-woocommerce');
}
?>
</p>

<?php echo wp_kses_post(wpautop(wptexturize($message))); ?>

<?php if ($tracking_url !== '' && count($parcels) > 1) : ?>
<p>
<?php
/* translators: %s: carrier name, e.g. Canada Post */
printf(esc_html__('Track your parcels with %s:', 'sure-as-ship-for-woocommerce'), esc_html($carrier));
?>
</p>
<ul>
<?php foreach ($parcels as $parcel) : ?>
<li><?php echo wp_kses_post(SureAsShip_Parcel_Tracking::html($parcel)); ?></li>
<?php endforeach; ?>
</ul>
<?php elseif ($tracking_url !== '') : ?>
<p><a href="<?php echo esc_url($tracking_url); ?>">
<?php
/* translators: %s: carrier name, e.g. Canada Post */
printf(esc_html__('Track your parcel with %s', 'sure-as-ship-for-woocommerce'), esc_html($carrier));
?>
</a></p>
<?php endif; ?>

<?php
do_action('woocommerce_email_order_details', $order, $sent_to_admin, $plain_text, $email);
do_action('woocommerce_email_order_meta', $order, $sent_to_admin, $plain_text, $email);
do_action('woocommerce_email_customer_details', $order, $sent_to_admin, $plain_text, $email);

if ($additional_content) {
    echo wp_kses_post(wpautop(wptexturize($additional_content)));
}

do_action('woocommerce_email_footer', $email);
