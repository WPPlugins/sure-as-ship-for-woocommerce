<?php
/**
 * The customer's "Order shipped" email, sent when Sure As Ship books the order's shipment.
 *
 * Before 2.0.22 the tracking number went out as a WooCommerce customer note, whose subject
 * and heading ("A note has been added to your order") never said the order had shipped,
 * and whose wording could not be changed without changing every other customer note
 * (Blaine, 2026-11-15). This is its own email under WooCommerce > Settings > Emails, so a
 * merchant can switch it off or change its subject, heading and message there, and a theme
 * can override its template like any WooCommerce email. It replaces the customer note:
 * the customer still gets one email per booking.
 *
 * @package SureAsShip
 */

defined('ABSPATH') || exit;

class SureAsShip_Email_Order_Shipped extends WC_Email {

    public const ID = 'sureasship_order_shipped';

    /** The carrier's tracking page for this booking, or '' when there is none. */
    public string $tracking_url = '';

    /**
     * Every parcel's tracking number (SureAsShip_Parcel_Tracking::parcels); more than one only
     * for a shipment of several parcels.
     *
     * @var list<array{number: string, url: string, label: string}>
     */
    public array $parcels = [];

    public function __construct() {
        $this->id = self::ID;
        $this->customer_email = true;
        $this->title = __('Order shipped (Sure As Ship)', 'sure-as-ship-for-woocommerce');
        // WooCommerce 9.8+ groups its emails; an older one has no such property.
        if (property_exists($this, 'email_group')) {
            $this->email_group = 'order-updates';
        }
        $this->template_base = SUREASSHIP_PLUGIN_DIR . 'templates/';
        $this->template_html = 'emails/sureasship-order-shipped.php';
        $this->template_plain = 'emails/plain/sureasship-order-shipped.php';
        $this->placeholders = [
            '{order_date}' => '',
            '{order_number}' => '',
            '{carrier}' => '',
            '{service}' => '',
            '{tracking_number}' => '',
        ];

        parent::__construct();

        $this->description = __('Sent to the customer when Sure As Ship books their shipment, with the carrier and tracking number.', 'sure-as-ship-for-woocommerce');
    }

    public function get_default_subject() {
        return __('Your {site_title} order has shipped', 'sure-as-ship-for-woocommerce');
    }

    public function get_default_heading() {
        return __('Your order is on its way', 'sure-as-ship-for-woocommerce');
    }

    public function get_default_message(): string {
        return __('Your order {order_number} has shipped with {carrier}. Your tracking number is {tracking_number}.', 'sure-as-ship-for-woocommerce');
    }

    /** The default message for a shipment of several parcels, {tracking_number} being "A and B". */
    private function get_default_message_several(): string {
        return __('Your order {order_number} has shipped with {carrier}. Your tracking numbers are {tracking_number}.', 'sure-as-ship-for-woocommerce');
    }

    public function get_default_additional_content() {
        return __('Thanks for shopping with us.', 'sure-as-ship-for-woocommerce');
    }

    /** The email's main text, as the merchant wrote it, with the placeholders filled in. */
    public function get_message(): string {
        $message = trim((string) $this->get_option('message', ''));
        if ($message === '') {
            $message = count($this->parcels) > 1 ? $this->get_default_message_several() : $this->get_default_message();
        }
        return $this->format_string($message);
    }

    /**
     * WooCommerce's fields (on/off, subject, heading, additional content, email type),
     * with the message after the heading.
     */
    public function init_form_fields() {
        parent::init_form_fields();
        $placeholders = '<code>' . implode('</code>, <code>', array_merge(['{site_title}'], array_keys($this->placeholders))) . '</code>';
        $fields = [];
        foreach ($this->form_fields as $key => $field) {
            $fields[$key] = $field;
            if ($key === 'heading') {
                $fields['message'] = [
                    'title' => __('Message', 'sure-as-ship-for-woocommerce'),
                    'type' => 'textarea',
                    'css' => 'width:400px; height: 75px;',
                    'placeholder' => $this->get_default_message(),
                    /* translators: %s: list of placeholders, e.g. {carrier} */
                    'description' => sprintf(__('The main text of the email, above a link to the carrier\'s tracking page and the order details. Leave blank for the default. Available placeholders: %s', 'sure-as-ship-for-woocommerce'), $placeholders),
                    'default' => '',
                    'desc_tip' => false,
                ];
            }
        }
        $this->form_fields = $fields;
    }

    /**
     * Send the email for a booked order. Returns why it was not sent, or 'sent'.
     *
     * @param list<array{number: string, url: string, label: string}> $parcels Every parcel's number
     * @return 'sent'|'disabled'|'no_recipient'|'failed'
     */
    public function trigger_for(WC_Order $order, string $tracking_url, array $parcels = []): string {
        $this->setup_locale();
        $this->object = $order;
        $this->recipient = (string) $order->get_billing_email();
        $this->tracking_url = $tracking_url;
        $this->parcels = $parcels;
        $this->placeholders['{order_date}'] = wc_format_datetime($order->get_date_created());
        $this->placeholders['{order_number}'] = $order->get_order_number();
        $this->placeholders['{carrier}'] = (string) $order->get_meta('_sureasship_carrier_name');
        $this->placeholders['{service}'] = (string) $order->get_meta('_sureasship_service_name');
        $this->placeholders['{tracking_number}'] = count($parcels) > 1
            ? SureAsShip_Parcel_Tracking::sentence(array_column($parcels, 'number'))
            : (string) $order->get_meta('_sureasship_tracking_number');

        if (!$this->is_enabled()) {
            $outcome = 'disabled';
        } elseif (!$this->get_recipient()) {
            $outcome = 'no_recipient';
        } else {
            $outcome = $this->send($this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments()) ? 'sent' : 'failed';
        }

        $this->restore_locale();
        return $outcome;
    }

    /** @return array<string, mixed> */
    private function template_args(bool $plain_text): array {
        return [
            'order' => $this->object,
            'email_heading' => $this->get_heading(),
            'message' => $this->get_message(),
            'carrier' => $this->placeholders['{carrier}'],
            'tracking_number' => $this->placeholders['{tracking_number}'],
            'tracking_url' => $this->tracking_url,
            'parcels' => $this->parcels,
            'additional_content' => $this->get_additional_content(),
            'sent_to_admin' => false,
            'plain_text' => $plain_text,
            'email' => $this,
        ];
    }

    public function get_content_html() {
        return wc_get_template_html($this->template_html, $this->template_args(false), '', $this->template_base);
    }

    public function get_content_plain() {
        return wc_get_template_html($this->template_plain, $this->template_args(true), '', $this->template_base);
    }
}
