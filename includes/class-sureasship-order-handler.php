<?php
/**
 * SureAsShip Order Handler
 *
 * Handles shipment booking and order integration
 *
 * @package SureAsShip_WooCommerce
 */

defined('ABSPATH') || exit;

class SureAsShip_Order_Handler {

    /**
     * Background booking gives up after this many attempts.
     */
    private const MAX_AUTO_BOOK_ATTEMPTS = 3;

    /**
     * Option holding auto-bookings that gave up, shown as an admin notice until the
     * order is booked: order_id => ['message' => string, 'time' => int].
     */
    public const AUTO_BOOK_FAILURES_OPTION = 'sureasship_auto_book_failures';

    /**
     * Order meta holding the CBSA export declaration (CERS proof of report) number the
     * merchant entered for this order, normalized.
     */
    public const EXPORT_DECLARATION_META = '_sureasship_export_declaration_number';

    /**
     * The API field that names a missing or malformed export declaration number.
     */
    public const EXPORT_DECLARATION_FIELD = 'customs.export_declaration_number';

    /**
     * Order meta holding the carrier pickup window the carrier agreed to for this
     * booking: ['date' => 'Y-m-d', 'ready_time' => 'H:i', 'close_time' => 'H:i'].
     */
    public const PICKUP_WINDOW_META = '_sureasship_pickup_window';

    /**
     * The booking's warnings (booking_warnings()), as shown on the order screen.
     */
    public const BOOKING_WARNINGS_META = '_sureasship_booking_warnings';

    /**
     * How the booking's charge was paid when account credit paid some or all of it:
     * ['credit_cents' => int, 'card_cents' => int], in the charged currency. Absent
     * when no credit was spent.
     */
    public const CREDIT_PAYMENT_META = '_sureasship_credit_payment';

    /**
     * Destinations that never need a Canadian export declaration (goods for the US,
     * and Puerto Rico / US Virgin Islands the same way). Only decides whether the
     * order screen offers the field; the API decides whether a booking needs it.
     */
    private const EXPORT_DECLARATION_EXEMPT = ['CA', 'US', 'PR', 'VI'];

    /**
     * Canadian postal code first letter => province. X (NT and NU) is deliberately
     * absent: it cannot be told apart from the code alone. Mirrors the server's
     * Geo::provinceFromPostal.
     */
    private const CA_POSTAL_PROVINCES = [
        'A' => 'NL', 'B' => 'NS', 'C' => 'PE', 'E' => 'NB',
        'G' => 'QC', 'H' => 'QC', 'J' => 'QC',
        'K' => 'ON', 'L' => 'ON', 'M' => 'ON', 'N' => 'ON', 'P' => 'ON',
        'R' => 'MB', 'S' => 'SK', 'T' => 'AB', 'V' => 'BC', 'Y' => 'YT',
    ];

    /**
     * API client
     */
    private $api;

    /**
     * Constructor
     */
    public function __construct(SureAsShip_API $api) {
        $this->api = $api;
    }

    // ------------------------------------------------------------------
    // Order state
    // ------------------------------------------------------------------

    /**
     * Shipments recorded on the order, including the pre-1.8 single-shipment meta.
     *
     * @return array<int, array<string, mixed>>
     */
    public function get_shipments(WC_Order $order): array {
        $shipments = $order->get_meta('_sureasship_shipments');
        if (is_array($shipments) && !empty($shipments)) {
            return array_values(array_filter($shipments, static fn($s) => is_array($s) && !empty($s['shipment_id'])));
        }

        $legacy_id = (string) $order->get_meta('_sureasship_shipment_id');
        if ($legacy_id !== '' && $legacy_id !== 'multi') {
            return [[
                'shipment_id' => $legacy_id,
                'tracking_number' => (string) $order->get_meta('_sureasship_tracking_number'),
                'tracking_url' => (string) $order->get_meta('_sureasship_tracking_url'),
                'package_index' => 1,
            ]];
        }

        return [];
    }

    // ------------------------------------------------------------------
    // Tracking status
    // ------------------------------------------------------------------

    /** How long the order screen reuses a tracking answer. "Refresh tracking" skips it. */
    private const TRACKING_CACHE_SECONDS = 5 * MINUTE_IN_SECONDS;

    /** A failed read is retried sooner, but not on every page view of an outage. */
    private const TRACKING_ERROR_CACHE_SECONDS = MINUTE_IN_SECONDS;

    /**
     * Whether the API can follow this shipment: it has a tracking number and its service
     * issues tracking (Canada Post Small Packet does not, and books with no number).
     */
    public static function is_trackable(array $shipment): bool {
        return (string) ($shipment['tracking_number'] ?? '') !== '' && ($shipment['tracked'] ?? true) !== false;
    }

    /**
     * The status pill and scans for one shipment. The pill is the server's
     * display_status (the rule every surface shows); it is never rebuilt here from the
     * tracking status. An untracked shipment shows its booking status and no scans.
     *
     * Read by shipment id (GET /shipments/{id}), never by tracking number: numbers are
     * not unique within an account (the Canada Post sandbox gives every shipment
     * 123456789012), and a lookup by number answered with a voided shipment's
     * "Cancelled" for the booking that replaced it (cleanroom, 2026-09-28).
     *
     * @return array{key: string, label: string, tracked: bool, events: array<int, array{description: string, location: string, timestamp: string}>, error: string}
     */
    public function get_tracking_view(array $shipment): array {
        $cache_key = $this->tracking_cache_key($shipment);
        $cached = get_transient($cache_key);
        if (is_array($cached) && isset($cached['key'], $cached['label'])) {
            return $cached;
        }

        $response = $this->api->get_shipment((string) ($shipment['shipment_id'] ?? ''), 10);
        if (is_wp_error($response)) {
            $view = self::tracking_error_view($response, self::is_trackable($shipment));
        } else {
            $details = $response['shipment'] ?? $response['data']['shipment'] ?? null;
            $details = is_array($details) ? $details : [];
            $view = self::tracking_view_from($details, (bool) ($details['tracked'] ?? self::is_trackable($shipment)));
        }

        set_transient($cache_key, $view, $view['error'] === '' ? self::TRACKING_CACHE_SECONDS : self::TRACKING_ERROR_CACHE_SECONDS);
        return $view;
    }

    /**
     * Ask the carrier now (the web's "Refresh tracking"), by shipment id, and keep the
     * tracking it answers with for the order screen.
     *
     * @return array{message: string, refreshed: bool, new_events: int, view: array}|WP_Error
     */
    public function refresh_tracking(array $shipment) {
        if (!self::is_trackable($shipment)) {
            return new WP_Error('not_trackable', __('This shipment has no tracking to refresh.', 'sure-as-ship-for-woocommerce'));
        }

        $response = $this->api->refresh_tracking((string) ($shipment['shipment_id'] ?? ''));
        if (is_wp_error($response)) {
            return $response;
        }

        $tracking = $response['tracking'] ?? null;
        if (is_array($tracking)) {
            $view = self::tracking_view_from(['display_status' => $tracking['display_status'] ?? null, 'tracking_events' => $tracking['events'] ?? []], true);
            set_transient($this->tracking_cache_key($shipment), $view, self::TRACKING_CACHE_SECONDS);
        } else {
            delete_transient($this->tracking_cache_key($shipment));
            $view = $this->get_tracking_view($shipment);
        }

        $message = (string) ($response['message'] ?? '');
        return [
            // The server's own sentence, the same one the web shows.
            'message' => $message !== '' ? $message : __('Tracking refreshed.', 'sure-as-ship-for-woocommerce'),
            'refreshed' => (bool) ($response['refreshed'] ?? false),
            'new_events' => (int) ($response['new_events'] ?? 0),
            'view' => $view,
        ];
    }

    private function tracking_cache_key(array $shipment): string {
        return 'sureasship_trk_' . md5($this->api->key_fingerprint() . '|' . (string) ($shipment['shipment_id'] ?? ''));
    }

    /**
     * Normalize a GET /shipments/{id} shipment (display_status, tracking_events) for display.
     */
    private static function tracking_view_from(array $body, bool $tracked): array {
        $display = is_array($body['display_status'] ?? null) ? $body['display_status'] : [];
        $key = sanitize_key((string) ($display['key'] ?? ''));
        $label = trim((string) ($display['label'] ?? ''));
        if ($key === '' || $label === '') {
            // Only an API older than 2026-09-27 answers without one; the shipment is booked.
            $key = 'booked';
            $label = __('Booked', 'sure-as-ship-for-woocommerce');
        }

        $events = [];
        foreach ((is_array($body['tracking_events'] ?? null) ? $body['tracking_events'] : []) as $event) {
            if (!is_array($event)) {
                continue;
            }
            $events[] = [
                'description' => (string) ($event['description'] ?? ''),
                'location' => (string) ($event['location'] ?? ''),
                'timestamp' => (string) ($event['timestamp'] ?? ''),
            ];
        }

        return ['key' => $key, 'label' => $label, 'tracked' => $tracked, 'events' => $events, 'error' => ''];
    }

    /**
     * What the order screen shows when tracking could not be read: the booking status
     * the order already records, and why there is nothing newer.
     */
    private static function tracking_error_view(WP_Error $error, bool $tracked): array {
        return [
            'key' => 'booked',
            'label' => __('Booked', 'sure-as-ship-for-woocommerce'),
            'tracked' => $tracked,
            'events' => [],
            /* translators: %s: error message */
            'error' => sprintf(__('Tracking could not be loaded: %s', 'sure-as-ship-for-woocommerce'), $error->get_error_message()),
        ];
    }

    /**
     * Check if order uses SureAsShip shipping
     */
    public function order_uses_sureasship(WC_Order $order): bool {
        foreach ($order->get_shipping_methods() as $method) {
            if ($method->get_method_id() === 'sureasship') {
                return true;
            }
        }
        return false;
    }

    /**
     * Rate the customer chose at checkout, or null (another method, or the fallback
     * rate shown while the API was unreachable).
     */
    public function get_order_rate_data(WC_Order $order): ?array {
        foreach ($order->get_shipping_methods() as $method) {
            if ($method->get_method_id() === 'sureasship') {
                $rate_data = SureAsShip_Shipping_Method::get_item_rate_data($method);
                if ($rate_data) {
                    return $rate_data;
                }
            }
        }
        return null;
    }

    // ------------------------------------------------------------------
    // Auto-booking
    // ------------------------------------------------------------------

    /**
     * Whether this order should be booked automatically at its current status.
     */
    public function should_auto_book(WC_Order $order): bool {
        if (!$this->api->is_configured() || !empty($this->get_shipments($order))) {
            return false;
        }

        $settings = get_option('woocommerce_sureasship_settings', []);
        $auto_book = $settings['auto_book'] ?? 'no';
        if (!in_array($auto_book, ['processing', 'completed'], true) || $order->get_status() !== $auto_book) {
            return false;
        }

        return $this->order_uses_sureasship($order);
    }

    /**
     * Book in the background, retrying transient failures. The API replays an
     * already-booked shipment for the same order reference, so a retry after a
     * timeout never books or charges twice.
     */
    public function run_auto_book(WC_Order $order): void {
        if (!$this->should_auto_book($order)) {
            return;
        }

        if (!$this->get_order_rate_data($order)) {
            $order->add_order_note(__('Sure As Ship auto-booking skipped: this order was placed at the fallback rate because Sure As Ship could not quote it. Use "Book with Sure As Ship" on the order screen to choose a service.', 'sure-as-ship-for-woocommerce'));
            return;
        }

        $result = $this->book_shipment($order);
        if (!is_wp_error($result)) {
            $order->delete_meta_data('_sureasship_auto_book_attempts');
            $order->save();
            return;
        }
        // Another request booked it first: nothing failed.
        if ($result->get_error_code() === 'already_booked') {
            return;
        }

        $attempts = (int) $order->get_meta('_sureasship_auto_book_attempts') + 1;
        $data = $result->get_error_data();
        $status = is_array($data) ? (int) ($data['status'] ?? 0) : 0;
        $retryable = $result->get_error_code() === 'booking_in_progress'
            || $status === 0 || $status === 409 || $status >= 500;

        if ($retryable && $attempts < self::MAX_AUTO_BOOK_ATTEMPTS && function_exists('as_schedule_single_action')) {
            $order->update_meta_data('_sureasship_auto_book_attempts', (string) $attempts);
            $order->save();
            as_schedule_single_action(
                time() + 5 * MINUTE_IN_SECONDS,
                SureAsShip_WooCommerce::AUTO_BOOK_HOOK,
                ['order_id' => (int) $order->get_id()],
                'sureasship'
            );
            return;
        }

        $order->delete_meta_data('_sureasship_auto_book_attempts');
        $order->save();
        $order->add_order_note(sprintf(
            /* translators: %s: error message */
            __('Sure As Ship auto-booking failed: %s', 'sure-as-ship-for-woocommerce'),
            $result->get_error_message()
        ));
        self::record_auto_book_failure($order, $result->get_error_message());
    }

    /**
     * Remember an auto-booking that gave up so every store manager sees it as an
     * admin notice, not only whoever happens to open the order. Kept to the 20 most
     * recent.
     */
    private static function record_auto_book_failure(WC_Order $order, string $message): void {
        $failures = get_option(self::AUTO_BOOK_FAILURES_OPTION, []);
        $failures = is_array($failures) ? $failures : [];
        unset($failures[$order->get_id()]);
        $failures[$order->get_id()] = ['message' => $message, 'time' => time()];
        update_option(self::AUTO_BOOK_FAILURES_OPTION, array_slice($failures, -20, null, true), false);
    }

    /**
     * Drop an order's auto-booking failure notice (it has now been booked).
     */
    private static function clear_auto_book_failure(WC_Order $order): void {
        $failures = get_option(self::AUTO_BOOK_FAILURES_OPTION, []);
        if (is_array($failures) && isset($failures[$order->get_id()])) {
            unset($failures[$order->get_id()]);
            update_option(self::AUTO_BOOK_FAILURES_OPTION, $failures, false);
        }
    }

    // ------------------------------------------------------------------
    // Booking
    // ------------------------------------------------------------------

    /**
     * Book the service the customer chose at checkout.
     *
     * @param WC_Order $order The order to book
     * @param string $origin_id Optional origin location ID
     * @return array|WP_Error
     */
    public function book_shipment(WC_Order $order, string $origin_id = '') {
        $rate_data = $this->get_order_rate_data($order);
        if (!$rate_data) {
            return new WP_Error('no_rate_data', __('This order has no Sure As Ship service selected at checkout. Use "Book with Sure As Ship" to choose one.', 'sure-as-ship-for-woocommerce'));
        }

        return $this->book_with_lock($order, $rate_data, $origin_id);
    }

    /**
     * Book shipment with a service chosen on the order screen.
     *
     * @return array|WP_Error
     */
    public function book_with_service(WC_Order $order, string $courier_code, string $service_code, string $origin_id = '', string $service_name = '') {
        $rate_data = [
            'courier_code' => $courier_code,
            'courier_name' => $this->get_carrier_display_name($courier_code),
            'service_code' => $service_code,
            'service_name' => $service_name !== '' ? $service_name : $service_code,
        ];

        return $this->book_with_lock($order, $rate_data, $origin_id);
    }

    /**
     * Take the per-order lock, book, and always release the lock.
     *
     * @return array|WP_Error
     */
    private function book_with_lock(WC_Order $order, array $rate_data, string $origin_id) {
        if (!empty($this->get_shipments($order))) {
            return new WP_Error('already_booked', __('Shipment already booked for this order.', 'sure-as-ship-for-woocommerce'));
        }

        if (!$this->acquire_lock($order)) {
            return new WP_Error('booking_in_progress', __('Shipment booking is already in progress for this order.', 'sure-as-ship-for-woocommerce'));
        }

        try {
            // Re-read under the lock: another request may have just finished booking.
            $fresh = wc_get_order($order->get_id());
            if ($fresh instanceof WC_Order && !empty($this->get_shipments($fresh))) {
                return new WP_Error('already_booked', __('Shipment already booked for this order.', 'sure-as-ship-for-woocommerce'));
            }
            return $this->finalize_booking($order, $rate_data, $origin_id);
        } finally {
            $this->release_lock($order);
        }
    }

    /**
     * Atomic per-order lock. add_option() is a single INSERT that fails when the row
     * exists, so two simultaneous requests cannot both take it. A lock older than two
     * minutes is treated as abandoned.
     */
    private function acquire_lock(WC_Order $order): bool {
        $key = 'sureasship_lock_' . $order->get_id();
        if (add_option($key, time(), '', false)) {
            return true;
        }
        $taken_at = (int) get_option($key, 0);
        if ($taken_at < time() - 2 * MINUTE_IN_SECONDS) {
            update_option($key, time(), false);
            return true;
        }
        return false;
    }

    private function release_lock(WC_Order $order): void {
        delete_option('sureasship_lock_' . $order->get_id());
    }

    /**
     * Order reference sent to the API. The API replays an existing booking with the
     * same reference, so it must identify THIS store's order: a staging copy of the
     * site, or a second store on the same account, has a different home URL and so a
     * different reference.
     */
    private function order_reference(WC_Order $order): string {
        return 'WC-' . $order->get_id() . '-' . substr(md5((string) home_url()), 0, 6);
    }

    /**
     * Global accessorial options (signature/Saturday/hold) sent with every booking
     * and re-quote, so the quote matches the charge.
     */
    private function build_accessorial_options(): array {
        $s = get_option('woocommerce_sureasship_settings', []);
        $options = [
            'signature_required' => (($s['accessorial_signature'] ?? 'no') === 'yes'),
        ];
        if (($s['accessorial_saturday'] ?? 'no') === 'yes') { $options['saturday_delivery'] = true; }
        if (($s['accessorial_hold'] ?? 'no') === 'yes')     { $options['hold_for_pickup'] = true; }
        return $options;
    }

    /**
     * Build the global carrier-pickup request from plugin settings, or null when
     * pickup is off. Sent for every carrier; the API schedules the stop and bills any
     * pickup fee to the merchant (reported as pickup_fee_cents on the booking).
     */
    private function build_pickup_request(array $from): ?array {
        $s = get_option('woocommerce_sureasship_settings', []);
        if (($s['pickup_enabled'] ?? 'no') !== 'yes') {
            return null;
        }
        return [
            'enabled' => true,
            'address' => $from,
            'delay_business_days' => max(0, (int) ($s['pickup_delay_days'] ?? 1)),
            'ready_time' => $s['pickup_ready_time'] ?? '09:00',
            'close_time' => $s['pickup_close_time'] ?? '17:00',
        ];
    }

    /**
     * Shippable order lines still to ship (refunded quantities removed).
     *
     * @return array<int,array{data: WC_Product, quantity: int, item: WC_Order_Item_Product}>
     */
    private function build_order_item_list(WC_Order $order): array {
        $list = [];
        foreach ($order->get_items() as $item_id => $item) {
            if (!$item instanceof WC_Order_Item_Product) {
                continue;
            }
            $product = $item->get_product();
            if (!$product || !$product->needs_shipping()) {
                continue;
            }
            $qty = (int) $item->get_quantity() - absint($order->get_qty_refunded_for_item($item_id));
            if ($qty > 0) {
                $list[] = ['data' => $product, 'quantity' => $qty, 'item' => $item];
            }
        }
        return $list;
    }

    /**
     * Ship-from address for a booking or re-quote.
     */
    private function build_from_address(string $origin_id): array {
        $origin = $this->get_origin_for_booking($origin_id);

        $address = [
            'name' => ($origin['name'] ?? '') ?: get_bloginfo('name'),
            'company' => $origin['company'] ?? '',
            'address1' => $origin['address1'] ?? '',
            'address2' => $origin['address2'] ?? '',
            'city' => $origin['city'] ?? '',
            'province' => $origin['province'] ?? '',
            'postal' => $this->normalize_postal((string) ($origin['postal'] ?? '')),
            // A configured origin with no country means CA — never the WP store's base
            // country, which the origin-country policy could reject.
            'country' => ($origin['country'] ?? '') ?: 'CA',
            'phone' => $origin['phone'] ?? '',
            'email' => get_option('admin_email'),
            // Origin residential drives the carrier residential pickup surcharge.
            'residential' => !empty($origin['residential']),
        ];
        $address['province'] = self::resolve_ca_province((string) $address['country'], (string) $address['postal'], (string) $address['province']);

        return $address;
    }

    /**
     * Delivery address. Rates were quoted to the shipping address, so it is used
     * whenever the order has one; billing is used only for an order with no shipping
     * address at all. A missing name falls back to the billing name, then the company.
     */
    private function build_to_address(WC_Order $order): array {
        $use_shipping = $order->get_shipping_address_1() !== '' || $order->get_shipping_postcode() !== '';
        $type = $use_shipping ? 'shipping' : 'billing';
        $get = static fn(string $field): string => (string) $order->{"get_{$type}_{$field}"}();

        $name = trim($get('first_name') . ' ' . $get('last_name'));
        if ($name === '') {
            $name = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
        }
        $company = $get('company');
        $phone = $order->get_shipping_phone() !== '' ? $order->get_shipping_phone() : $order->get_billing_phone();

        $address = [
            'name' => $name !== '' ? $name : $company,
            'company' => $company,
            'address1' => $get('address_1'),
            'address2' => $get('address_2'),
            'city' => $get('city'),
            'province' => $get('state'),
            'postal' => $this->normalize_postal($get('postcode')),
            'country' => $get('country'),
            'phone' => $phone,
            'email' => $order->get_billing_email(),
        ];
        $address['province'] = self::resolve_ca_province((string) $address['country'], (string) $address['postal'], (string) $address['province']);

        return $address;
    }

    /**
     * The province to send for an address. For Canada the postal code decides: a
     * province that is blank or contradicts it is replaced by the postal code's
     * province, because UPS, FedEx and Purolator reject the pair and the API
     * refuses to create the shipment. X postal codes (NT or NU) and every other
     * country keep the given value. Same rule as the server's Geo::resolveCaProvince.
     */
    public static function resolve_ca_province(string $country, string $postal, string $province): string {
        $province = strtoupper(trim($province));
        if (strtoupper(trim($country)) !== 'CA') {
            return $province;
        }
        $first = strtoupper(substr((string) preg_replace('/[^A-Za-z0-9]/', '', $postal), 0, 1));

        return self::CA_POSTAL_PROVINCES[$first] ?? $province;
    }

    /**
     * Order notes for each address whose province was corrected from its postal
     * code, comparing what the order/settings hold with what was sent.
     *
     * @return string[]
     */
    private function province_correction_notes(WC_Order $order, array $shipment_data, string $origin_id): array {
        $use_shipping = $order->get_shipping_address_1() !== '' || $order->get_shipping_postcode() !== '';
        $origin = $this->get_origin_for_booking($origin_id);
        $given = [
            'to' => strtoupper(trim($use_shipping ? $order->get_shipping_state() : $order->get_billing_state())),
            'from' => strtoupper(trim((string) ($origin['province'] ?? ''))),
        ];
        $labels = [
            'to' => __('delivery address', 'sure-as-ship-for-woocommerce'),
            'from' => __('ship-from address', 'sure-as-ship-for-woocommerce'),
        ];

        $notes = [];
        foreach ($given as $side => $original) {
            $sent = (string) ($shipment_data[$side]['province'] ?? '');
            if ($sent === $original) {
                continue;
            }
            $notes[] = sprintf(
                /* translators: 1: "delivery address" or "ship-from address", 2: province as entered (or "blank"), 3: province sent, 4: postal code */
                __('Sure As Ship: the %1$s province was booked as %3$s instead of %2$s to match postal code %4$s (carriers reject a province that contradicts the postal code). The address saved on the order was not changed.', 'sure-as-ship-for-woocommerce'),
                $labels[$side],
                $original !== '' ? $original : __('blank', 'sure-as-ship-for-woocommerce'),
                $sent,
                (string) ($shipment_data[$side]['postal'] ?? '')
            );
        }

        return $notes;
    }

    /**
     * Whether the order screen should offer the export declaration number field: a
     * delivery outside Canada and the US. The API decides whether the booking needs
     * one (Canadian origin, value CAD 2,000 or more); the plugin does not repeat that
     * rule, it only keeps the field out of the way on orders that can never need it.
     */
    public static function may_need_export_declaration(WC_Order $order): bool {
        $country = strtoupper(trim($order->get_shipping_country() ?: $order->get_billing_country()));
        return $country !== '' && !in_array($country, self::EXPORT_DECLARATION_EXEMPT, true);
    }

    /**
     * An export declaration number as the API expects it: upper case, no spaces or
     * dashes (the same normalization as the server's ExportDeclarationPolicy).
     */
    public static function normalize_export_declaration(string $number): string {
        return strtoupper((string) preg_replace('/[\s\-]+/', '', $number));
    }

    /**
     * Save (or clear, when blank) the export declaration number for an order.
     */
    public function set_export_declaration_number(WC_Order $order, string $number): void {
        $number = self::normalize_export_declaration($number);
        if ($number === (string) $order->get_meta(self::EXPORT_DECLARATION_META)) {
            return;
        }
        if ($number === '') {
            $order->delete_meta_data(self::EXPORT_DECLARATION_META);
        } else {
            $order->update_meta_data(self::EXPORT_DECLARATION_META, $number);
        }
        $order->save();
    }

    /**
     * The API field a refused request names (details.field), or '' when it names none.
     */
    public static function error_field(WP_Error $error): string {
        $data = $error->get_error_data();
        $response = is_array($data) && is_array($data['response'] ?? null) ? $data['response'] : [];
        $details = is_array($response['details'] ?? null) ? $response['details'] : [];
        return is_string($details['field'] ?? null) ? $details['field'] : '';
    }

    /**
     * A booking error in the merchant's words, with the step that fixes it.
     *
     * A 422 carries a machine-readable code and, when one input is at fault,
     * details.field; the advice follows those rather than the prose. Older address
     * refusals name no field but read "Invalid request: to.province: <sentence>";
     * that becomes "Delivery address province: <sentence>".
     */
    public static function describe_booking_error(WP_Error $error): string {
        $data = $error->get_error_data();
        $response = is_array($data) && is_array($data['response'] ?? null) ? $data['response'] : [];
        $raw = is_string($response['error'] ?? null) ? $response['error'] : '';
        if ((int) (is_array($data) ? ($data['status'] ?? 0) : 0) !== 422 || $raw === '') {
            return $error->get_error_message();
        }

        $field = self::error_field($error);
        $code = is_string($response['code'] ?? null) ? $response['code'] : '';

        $text = (string) preg_replace('/^Invalid request:\s*/', '', $raw);
        $text = (string) preg_replace_callback(
            '/\b(from|to)\.([a-z_]+)(:| is required)/',
            static function (array $m): string {
                $side = $m[1] === 'to' ? __('Delivery address', 'sure-as-ship-for-woocommerce') : __('Ship-from address', 'sure-as-ship-for-woocommerce');
                return $side . ' ' . str_replace('_', ' ', $m[2]) . $m[3];
            },
            $text
        );
        $text = rtrim($text);
        if (!preg_match('/[.!?]$/u', $text)) {
            $text .= '.';
        }

        if ($code === 'HS_CODE_REQUIRED') {
            // The API's "default HS code in your Sure As Ship settings" could mean the website's
            // Company settings; in WooCommerce, the plugin's default is the one sent on every line.
            /* translators: %s: the reason Sure As Ship gave */
            $format = __('Sure As Ship could not book this shipment. %s In WooCommerce, the HS code is "Harmonized Code (HS)" on each product\'s Shipping tab, and the default is "Default Harmonized Code (HS)" in WooCommerce > Settings > Shipping > Sure As Ship.', 'sure-as-ship-for-woocommerce');
        } elseif ($field === self::EXPORT_DECLARATION_FIELD) {
            /* translators: %s: the reason Sure As Ship gave */
            $format = __('Sure As Ship could not book this shipment. %s Enter the number in "Export declaration number" on this order and book again.', 'sure-as-ship-for-woocommerce');
        } elseif (strpos($field, 'commodities') === 0) {
            /* translators: %s: the reason Sure As Ship gave */
            $format = __('Sure As Ship could not book this shipment. %s The customs description is the product name: change it to say plainly what the item is, then book again.', 'sure-as-ship-for-woocommerce');
        } elseif ($field === 'customs.currency') {
            /* translators: %s: the reason Sure As Ship gave */
            $format = __('Sure As Ship could not book this shipment. %s', 'sure-as-ship-for-woocommerce');
        } elseif ($code === 'BYOC_CREDENTIALS_UNAVAILABLE') {
            /* translators: %s: the reason Sure As Ship gave */
            $format = __('Sure As Ship could not book this shipment. %s Check the carrier account connected to your Sure As Ship account, then book again.', 'sure-as-ship-for-woocommerce');
        } elseif (preg_match('/^(from|to)\./', $field) || ($field === '' && preg_match('/\b(from|to)\.[a-z_]+/', $raw))) {
            /* translators: %s: the reason Sure As Ship gave */
            $format = __('Sure As Ship could not book this shipment. %s Correct the address and book again.', 'sure-as-ship-for-woocommerce');
        } else {
            /* translators: %s: the reason Sure As Ship gave */
            $format = __('Sure As Ship could not book this shipment. %s', 'sure-as-ship-for-woocommerce');
        }

        return sprintf($format, $text);
    }

    /**
     * Build the create() payload: ONE shipment carrying the whole cart. The cart goes
     * as items + packing config and the SERVER packs it (the same code as the quote,
     * and as Shopify), so the booking packs identically to what was quoted.
     */
    private function build_shipment_data(WC_Order $order, array $rate_data, string $origin_id = ''): array {
        $from = $this->build_from_address($origin_id);
        $to = $this->build_to_address($order);

        $shipment_data = [
            // E-Commerce API create() contract: 'carrier' + 'service' (the customer's
            // checkout selection). The API does NOT alias courier_code/service_code.
            'carrier' => $rate_data['courier_code'] ?? 'canadapost',
            'service' => $rate_data['service_code'] ?? '',
            'from' => $from,
            'to' => $to,
            'items' => $this->api->build_items($this->build_order_item_list($order)),
            'packing' => $this->api->build_packing_config(),
            // Global shipping options + carrier pickup come from plugin settings and
            // apply to every booking. Residential is classified by the API from the
            // delivery address, so it is not sent here.
            'options' => $this->build_accessorial_options(),
            'pickup' => $this->build_pickup_request($from),
            'reference' => $this->order_reference($order),
        ];

        // Cross-border: attach commodity declarations + customs attestation.
        $from_country = strtoupper((string) $from['country']);
        $to_country = strtoupper((string) $to['country']);
        if ($from_country !== '' && $to_country !== '' && $from_country !== $to_country) {
            $shipment_data += $this->build_customs($order, $from_country);
        }

        return $shipment_data;
    }

    /**
     * Commodities, attestation and customs defaults for a cross-border shipment.
     * Each order line becomes one commodity; HS code and country of manufacture come
     * from the product (or its parent, for variations), then the plugin defaults.
     */
    private function build_customs(WC_Order $order, string $from_country): array {
        $settings = get_option('woocommerce_sureasship_settings', []);

        $commodities = [];
        foreach ($this->build_order_item_list($order) as $entry) {
            /** @var WC_Order_Item_Product $item */
            $item = $entry['item'];
            // Unit value: the price paid per unit (the API falls back to the product price).
            $unit_value = (int) $item->get_quantity() > 0 ? ((float) $item->get_subtotal() / (int) $item->get_quantity()) : 0.0;
            $commodities[] = $this->api->build_commodity($entry['data'], $entry['quantity'], $unit_value, $from_country);
        }

        $customs_data = [];
        if (!empty($commodities)) {
            $customs_data['commodities'] = $commodities;
        }

        // The merchant's standing attestation (settings checkbox) enables electronic
        // trade documents; without it the shipment goes with basic customs only.
        if (($settings['customs_auto_attest'] ?? 'no') === 'yes') {
            $customs_data['customs_attestation'] = true;
        }

        // Commodity values are in the order's currency; say so, or the API reads them
        // as the account's billing currency.
        $customs = [
            'currency' => strtoupper((string) ($order->get_currency() ?: get_woocommerce_currency())),
        ];
        $export_declaration = (string) $order->get_meta(self::EXPORT_DECLARATION_META);
        if ($export_declaration !== '') {
            $customs['export_declaration_number'] = $export_declaration;
        }
        if (!empty($settings['customs_default_purpose'])) {
            $customs['purpose'] = strtoupper((string) $settings['customs_default_purpose']);
        }
        if (!empty($settings['customs_default_terms_of_sale'])) {
            $customs['terms_of_sale'] = strtoupper((string) $settings['customs_default_terms_of_sale']);
        }
        $customs_data['customs'] = $customs;

        return $customs_data;
    }

    /**
     * Book the whole order as ONE multi-piece shipment and record it on the order.
     *
     * The customer is quoted a single multi-piece shipment at checkout, so all
     * packages book in a single create() call and are charged once. The carrier
     * returns one tracking number + one (multi-page) label for the shipment; the
     * per-piece dimensions are kept only for display.
     *
     * @return array|WP_Error
     */
    private function finalize_booking(WC_Order $order, array $rate_data, string $origin_id = '') {
        $carrier_name = $rate_data['courier_name'] ?? $this->get_carrier_display_name((string) ($rate_data['courier_code'] ?? ''));
        $service_name = $rate_data['service_name'] ?? '';

        $shipment_data = $this->build_shipment_data($order, $rate_data, $origin_id);

        if (empty($shipment_data['items'])) {
            return new WP_Error('no_packages', __('No shippable items for this order.', 'sure-as-ship-for-woocommerce'));
        }

        $response = $this->api->book_shipment($shipment_data);

        if (is_wp_error($response)) {
            return new WP_Error('booking_failed', self::describe_booking_error($response), $response->get_error_data());
        }

        $shipment_id = (string) ($response['shipment_id'] ?? $response['id'] ?? '');
        $tracking_number = (string) ($response['tracking_number'] ?? '');

        // Never mark an order booked without a shipment to show for it.
        if ($shipment_id === '') {
            return new WP_Error('booking_failed', __('Sure As Ship did not confirm the booking. Check your Sure As Ship account before trying again.', 'sure-as-ship-for-woocommerce'), ['status' => 0]);
        }

        $qr_code_url = (string) ($response['qr_code']['url'] ?? '');

        // Per-piece breakdown for the order screen, from the SERVER's packed result.
        $packed = is_array($response['packages'] ?? null) ? $response['packages'] : [];
        $piece_breakdown = [];
        foreach ($packed as $index => $package) {
            $piece_breakdown[] = [
                'package_index' => $index + 1,
                'dimensions' => sprintf('%.1f×%.1f×%.1f in', (float) ($package['length_in'] ?? 0), (float) ($package['width_in'] ?? 0), (float) ($package['height_in'] ?? 0)),
                'weight' => sprintf('%.2f lb', (float) ($package['weight_lb'] ?? 0)),
                'box_name' => $package['box_name'] ?? null,
            ];
        }
        $package_count = max(1, count($packed));
        $tracking_url = $this->get_tracking_url((string) ($rate_data['courier_code'] ?? $carrier_name), $tracking_number);

        $shipments = [[
            'shipment_id'     => $shipment_id,
            'tracking_number' => $tracking_number,
            // False for a service with no tracking (Canada Post Small Packet).
            'tracked'         => (bool) ($response['tracked'] ?? true),
            'qr_code_url'     => $qr_code_url,
            'tracking_url'    => $tracking_url,
            'package_index'   => 1,
            'package_count'   => $package_count,
            'packages'        => $piece_breakdown,
        ]];

        $order->update_meta_data('_sureasship_shipments', $shipments);
        $order->update_meta_data('_sureasship_carrier_name', $carrier_name);
        $order->update_meta_data('_sureasship_carrier_code', $rate_data['courier_code'] ?? '');
        $order->update_meta_data('_sureasship_service_name', $service_name);
        $order->update_meta_data('_sureasship_service_code', $rate_data['service_code'] ?? '');
        $order->update_meta_data('_sureasship_booked_at', wc_format_datetime(new WC_DateTime()));
        $order->update_meta_data('_sureasship_package_count', (string) $package_count);
        $order->update_meta_data('_sureasship_shipment_id', $shipment_id);
        $order->update_meta_data('_sureasship_tracking_number', $tracking_number);
        $order->update_meta_data('_sureasship_tracking_url', $tracking_url);
        $order->update_meta_data('_sureasship_international', strtoupper((string) $shipment_data['from']['country']) !== strtoupper((string) $shipment_data['to']['country']) ? 'yes' : 'no');
        // The pickup window the CARRIER agreed to (fitted to its own hours, so it can be
        // narrower than the one in the settings). Null when no pickup was scheduled.
        $pickup_window = self::pickup_window_from_response($response);
        if ($pickup_window !== null) {
            $order->update_meta_data(self::PICKUP_WINDOW_META, $pickup_window);
        } else {
            $order->delete_meta_data(self::PICKUP_WINDOW_META);
        }
        // The currency the account is billed in: what the response says, else what the
        // quote said, else the one last reported. Never the store currency by default.
        $charged_currency = strtoupper((string) ($response['currency'] ?? '')) ?: strtoupper((string) ($rate_data['currency'] ?? '')) ?: SureAsShip_API::account_currency();
        if (isset($response['price_cents'])) {
            $order->update_meta_data('_sureasship_charged_cents', (string) (int) $response['price_cents']);
            $order->update_meta_data('_sureasship_charged_currency', $charged_currency);
        }
        $credit_payment = self::credit_payment_from_response($response);
        if ($credit_payment !== null) {
            $order->update_meta_data(self::CREDIT_PAYMENT_META, $credit_payment);
        } else {
            $order->delete_meta_data(self::CREDIT_PAYMENT_META);
        }
        // What Sure As Ship says about this booking (e.g. US_REGULATED_GOODS), shown on
        // the order screen until the shipment is voided. Never a reason to refuse.
        $warnings = self::booking_warnings($response, $shipment_data['commodities'] ?? []);
        if ($warnings !== []) {
            $order->update_meta_data(self::BOOKING_WARNINGS_META, $warnings);
        } else {
            $order->delete_meta_data(self::BOOKING_WARNINGS_META);
        }
        $order->delete_meta_data('_sureasship_label_url');
        $order->delete_meta_data('_sureasship_customs_docs');
        $order->save();
        self::clear_auto_book_failure($order);

        foreach ($this->province_correction_notes($order, $shipment_data, $origin_id) as $note) {
            $order->add_order_note($note);
        }

        $order->add_order_note(
            sprintf(
                /* translators: 1: package count, 2: carrier, 3: service, 4: tracking number */
                _n(
                    'Shipment booked via Sure As Ship (%1$d package). Carrier: %2$s, Service: %3$s, Tracking: %4$s',
                    'Shipment booked via Sure As Ship (%1$d packages in one shipment). Carrier: %2$s, Service: %3$s, Tracking: %4$s',
                    $package_count,
                    'sure-as-ship-for-woocommerce'
                ),
                $package_count,
                $carrier_name,
                $service_name,
                $tracking_number !== '' ? $tracking_number : '-'
            )
        );

        if ($credit_payment !== null) {
            $order->add_order_note(self::describe_credit_payment($credit_payment, isset($response['price_cents']) ? (int) $response['price_cents'] : null, $charged_currency));
        }

        // Charged more than the checkout quote: tell the merchant rather than bill
        // silently, naming the carrier pickup fee when that is part of the charge.
        // The pickup fee is the merchant's, never quoted to the shopper, and billed on
        // the first booking of the day for each carrier and origin (0 on the rest).
        $quoted_currency = strtoupper((string) ($rate_data['currency'] ?? ''));
        $quoted_cents = isset($rate_data['price']) ? (int) round((float) $rate_data['price'] * 100) : null;
        if (isset($response['price_cents']) && $quoted_cents !== null
            && ($quoted_currency === '' || $quoted_currency === $charged_currency)
            && (int) $response['price_cents'] > $quoted_cents + 1) {
            $charged_cents = (int) $response['price_cents'];
            $pickup_cents = (int) ($response['pickup_fee_cents'] ?? 0) + (int) ($response['pickup_fee_tax_cents'] ?? 0);
            if ($pickup_cents > 0 && $charged_cents - $pickup_cents <= $quoted_cents + 1) {
                $note = sprintf(
                    /* translators: 1: amount charged, 2: carrier pickup fee including tax, 3: carrier name, 4: amount quoted at checkout */
                    __('Sure As Ship charged %1$s for this shipment, including a %2$s carrier pickup fee (%3$s charges it once per pickup stop, on the first %3$s booking for that pickup date from this address; shoppers are never quoted it). The checkout quote was %4$s.', 'sure-as-ship-for-woocommerce'),
                    SureAsShip_API::format_money_text($charged_cents, $charged_currency),
                    SureAsShip_API::format_money_text($pickup_cents, $charged_currency),
                    $carrier_name,
                    SureAsShip_API::format_money_text($quoted_cents, $charged_currency)
                );
            } elseif ($pickup_cents > 0) {
                $note = sprintf(
                    /* translators: 1: amount charged, 2: carrier pickup fee including tax, 3: amount quoted at checkout */
                    __('Sure As Ship charged %1$s for this shipment, including a %2$s carrier pickup fee; the checkout quote was %3$s.', 'sure-as-ship-for-woocommerce'),
                    SureAsShip_API::format_money_text($charged_cents, $charged_currency),
                    SureAsShip_API::format_money_text($pickup_cents, $charged_currency),
                    SureAsShip_API::format_money_text($quoted_cents, $charged_currency)
                );
            } else {
                $note = sprintf(
                    /* translators: 1: amount charged, 2: amount quoted at checkout */
                    __('Sure As Ship charged %1$s for this shipment; the checkout quote was %2$s.', 'sure-as-ship-for-woocommerce'),
                    SureAsShip_API::format_money_text($charged_cents, $charged_currency),
                    SureAsShip_API::format_money_text($quoted_cents, $charged_currency)
                );
            }
            $order->add_order_note($note);
        }

        if ($pickup_window !== null) {
            $order->add_order_note(sprintf(
                /* translators: 1: pickup date and time window, e.g. "September 21, 2026, 12:00–16:00", 2: carrier name */
                __('Carrier pickup for this shipment: %1$s (the window %2$s agreed to; every %2$s shipment from this address for that pickup date is collected on the same visit, and each carrier makes its own visit).', 'sure-as-ship-for-woocommerce'),
                self::describe_pickup_window($pickup_window),
                $carrier_name
            ));
        }

        $settings = get_option('woocommerce_sureasship_settings', []);
        if ($tracking_number !== '' && ($settings['notify_customer'] ?? 'yes') === 'yes') {
            $order->add_order_note(
                $tracking_url !== ''
                    /* translators: 1: carrier name, 2: tracking number, 3: tracking URL */
                    ? sprintf(__('Your order has shipped with %1$s. Tracking number: %2$s. Track it here: %3$s', 'sure-as-ship-for-woocommerce'), $carrier_name, $tracking_number, $tracking_url)
                    /* translators: 1: carrier name, 2: tracking number */
                    : sprintf(__('Your order has shipped with %1$s. Tracking number: %2$s.', 'sure-as-ship-for-woocommerce'), $carrier_name, $tracking_number),
                1
            );
        }

        foreach ($warnings as $warning) {
            $order->add_order_note($warning);
        }

        return [
            'shipments'        => $shipments,
            'package_count'    => $package_count,
            'shipment_id'      => $shipment_id,
            'tracking_number'  => $tracking_number,
            'warnings'         => $warnings,
        ];
    }

    /**
     * The booking's warnings[], one line per distinct message, followed by the products
     * it is about (from commodity_index). The message is shown as Sure As Ship wrote it,
     * whatever its code. A missing or malformed list means no warnings (APIs before
     * 2026-10-09 send none).
     *
     * @param array $response    The create response
     * @param array $commodities The commodities[] that were sent
     * @return list<string>
     */
    public static function booking_warnings(array $response, array $commodities): array {
        $products = [];
        foreach (is_array($response['warnings'] ?? null) ? $response['warnings'] : [] as $warning) {
            $message = is_array($warning) ? trim((string) ($warning['message'] ?? '')) : '';
            if ($message === '') {
                continue;
            }
            $products[$message] = $products[$message] ?? [];
            $index = $warning['commodity_index'] ?? null;
            $name = is_int($index) ? (string) ($commodities[$index]['description'] ?? '') : '';
            if ($name !== '' && !in_array($name, $products[$message], true)) {
                $products[$message][] = $name;
            }
        }
        $lines = [];
        foreach ($products as $message => $names) {
            $lines[] = $names !== [] ? $message . ' (' . implode(', ', $names) . ')' : $message;
        }
        return $lines;
    }

    /**
     * How a create response says the charge was paid, when account credit (from a void
     * or a refund) paid some or all of it; null when none was spent. Both fields are 0
     * for an account billed on its statement, and absent from APIs before 2026-10-11.
     *
     * @return array{credit_cents: int, card_cents: int}|null
     */
    public static function credit_payment_from_response(array $response): ?array {
        $credit_cents = (int) ($response['credit_applied_cents'] ?? 0);
        if ($credit_cents <= 0) {
            return null;
        }
        return ['credit_cents' => $credit_cents, 'card_cents' => max(0, (int) ($response['card_charged_cents'] ?? 0))];
    }

    /**
     * The order note for a booking that account credit paid some or all of.
     *
     * @param array    $credit_payment credit_payment_from_response()
     * @param int|null $price_cents    The shipment's whole cost (price_cents), if known
     */
    public static function describe_credit_payment(array $credit_payment, ?int $price_cents, string $currency): string {
        $credit_cents = (int) ($credit_payment['credit_cents'] ?? 0);
        $card_cents = (int) ($credit_payment['card_cents'] ?? 0);
        if ($card_cents === 0) {
            return sprintf(
                /* translators: %s: amount paid from account credit */
                __('Your Sure As Ship account credit paid this shipment in full (%s); your card was not charged.', 'sure-as-ship-for-woocommerce'),
                SureAsShip_API::format_money_text($credit_cents, $currency)
            );
        }
        if ($price_cents !== null) {
            return sprintf(
                /* translators: 1: amount paid from account credit, 2: the shipment's whole cost, 3: amount charged to the card */
                __('Your Sure As Ship account credit paid %1$s of this shipment\'s %2$s; your card was charged %3$s.', 'sure-as-ship-for-woocommerce'),
                SureAsShip_API::format_money_text($credit_cents, $currency),
                SureAsShip_API::format_money_text($price_cents, $currency),
                SureAsShip_API::format_money_text($card_cents, $currency)
            );
        }
        return sprintf(
            /* translators: 1: amount paid from account credit, 2: amount charged to the card */
            __('Your Sure As Ship account credit paid %1$s of this shipment; your card was charged %2$s.', 'sure-as-ship-for-woocommerce'),
            SureAsShip_API::format_money_text($credit_cents, $currency),
            SureAsShip_API::format_money_text($card_cents, $currency)
        );
    }

    /**
     * The agreed pickup window from a create response (pickup_window), normalized to
     * H:i times, or null when the response has none or it is malformed.
     *
     * @return array{date: string, ready_time: string, close_time: string}|null
     */
    public static function pickup_window_from_response(array $response): ?array {
        $window = $response['pickup_window'] ?? null;
        if (!is_array($window)) {
            return null;
        }
        $date = (string) ($window['date'] ?? '');
        $ready = substr((string) ($window['ready_time'] ?? ''), 0, 5);
        $close = substr((string) ($window['close_time'] ?? ''), 0, 5);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^\d{2}:\d{2}$/', $ready) || !preg_match('/^\d{2}:\d{2}$/', $close)) {
            return null;
        }
        return ['date' => $date, 'ready_time' => $ready, 'close_time' => $close];
    }

    /**
     * A stored pickup window for display: "September 21, 2026, 12:00–16:00" (the date
     * in the site's date format).
     */
    public static function describe_pickup_window(array $window): string {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($window['date'] ?? ''), wp_timezone());
        $date_text = $date instanceof DateTimeImmutable
            ? wp_date((string) get_option('date_format', 'F j, Y'), $date->getTimestamp() + 12 * HOUR_IN_SECONDS)
            : (string) ($window['date'] ?? '');
        return sprintf('%s, %s–%s', $date_text, (string) ($window['ready_time'] ?? ''), (string) ($window['close_time'] ?? ''));
    }

    /**
     * Void all shipments for an order. Only the shipments that were actually voided
     * are removed; any that failed stay on the order.
     *
     * @return array|WP_Error
     */
    public function void_shipment(WC_Order $order) {
        $shipments = $this->get_shipments($order);

        if (empty($shipments)) {
            return new WP_Error('no_shipment', __('No shipment found for this order.', 'sure-as-ship-for-woocommerce'));
        }

        if (!$this->acquire_lock($order)) {
            return new WP_Error('void_in_progress', __('Another request is already changing this shipment. Reload the page.', 'sure-as-ship-for-woocommerce'));
        }

        try {
            $remaining = [];
            $voided_count = 0;
            $errors = [];
            $warnings = [];
            $carrier_unconfirmed = false;
            $pickup_still_scheduled = false;

            foreach ($shipments as $index => $shipment) {
                $response = $this->api->void_shipment((string) $shipment['shipment_id']);

                if (is_wp_error($response)) {
                    $remaining[] = $shipment;
                    $errors[] = sprintf(
                        /* translators: 1: package number, 2: error message */
                        __('Package %1$d: %2$s', 'sure-as-ship-for-woocommerce'),
                        (int) ($shipment['package_index'] ?? $index + 1),
                        $response->get_error_message()
                    );
                } else {
                    $voided_count++;
                    $unconfirmed = self::void_unconfirmed($response);
                    // The label voided (or not), but the carrier refused to cancel the pickup:
                    // it is still scheduled and a driver may come. A warning even on a clean void.
                    $pickup_still = !empty($response['pickup_still_scheduled']);
                    $carrier_unconfirmed = $carrier_unconfirmed || $unconfirmed;
                    $pickup_still_scheduled = $pickup_still_scheduled || $pickup_still;
                    if ($unconfirmed || $pickup_still) {
                        $message = trim((string) ($response['message'] ?? ''));
                        if ($message === '') {
                            $fallback = [];
                            if ($unconfirmed) {
                                $fallback[] = __("Cancelled in Sure As Ship, but the carrier hasn't confirmed the cancellation, so the label may still be live. Don't use it.", 'sure-as-ship-for-woocommerce');
                            }
                            if ($pickup_still) {
                                $fallback[] = __("The carrier would not cancel this shipment's pickup. It is still scheduled, so the driver may still come.", 'sure-as-ship-for-woocommerce');
                            }
                            $message = implode(' ', $fallback);
                        }
                        $warnings[] = count($shipments) > 1
                            /* translators: 1: package number, 2: the API's warning */
                            ? sprintf(__('Package %1$d: %2$s', 'sure-as-ship-for-woocommerce'), (int) ($shipment['package_index'] ?? $index + 1), $message)
                            : $message;
                    }
                }
            }

            if ($voided_count === 0) {
                return new WP_Error('void_failed', implode("\n", $errors));
            }

            if (empty($remaining)) {
                foreach (['_sureasship_shipments', '_sureasship_shipment_id', '_sureasship_tracking_number', '_sureasship_label_url', '_sureasship_tracking_url', '_sureasship_booked_at', '_sureasship_package_count', '_sureasship_charged_cents', '_sureasship_charged_currency', '_sureasship_customs_docs', '_sureasship_international', self::PICKUP_WINDOW_META, self::BOOKING_WARNINGS_META, self::CREDIT_PAYMENT_META] as $key) {
                    $order->delete_meta_data($key);
                }
            } else {
                $order->update_meta_data('_sureasship_shipments', $remaining);
                $order->update_meta_data('_sureasship_shipment_id', (string) $remaining[0]['shipment_id']);
            }
            $order->save();

            $order->add_order_note(
                $voided_count === 1
                    ? __('Shipment voided via Sure As Ship.', 'sure-as-ship-for-woocommerce')
                    /* translators: %d: number of shipments voided */
                    : sprintf(__('%d shipments voided via Sure As Ship.', 'sure-as-ship-for-woocommerce'), $voided_count)
            );

            if (!empty($errors)) {
                $order->add_order_note(sprintf(
                    /* translators: %s: errors for packages that could not be voided */
                    __('Some packages failed to void and are still booked: %s', 'sure-as-ship-for-woocommerce'),
                    implode('; ', $errors)
                ));
            }

            // The carrier did not confirm (the label may still be live) or would not cancel the
            // pickup (a driver may come): say so on the order, in the API's words, and to
            // whoever clicked Void.
            foreach ($warnings as $warning) {
                $order->add_order_note($warning);
            }

            return [
                'success' => true,
                'voided_count' => $voided_count,
                'warnings' => $warnings,
                'carrier_unconfirmed' => $carrier_unconfirmed,
                'pickup_still_scheduled' => $pickup_still_scheduled,
            ];
        } finally {
            $this->release_lock($order);
        }
    }

    /**
     * Whether a successful void reply says the carrier has not confirmed the cancellation
     * (the label may still be live). `carrier_unconfirmed` is the signal; an API older
     * than 2026-09-27 sends only voided_with_carrier, where false means the same, and a
     * reply with neither (e.g. "already voided") is confirmed.
     */
    public static function void_unconfirmed(array $response): bool {
        if (array_key_exists('carrier_unconfirmed', $response)) {
            return (bool) $response['carrier_unconfirmed'];
        }
        return array_key_exists('voided_with_carrier', $response) && $response['voided_with_carrier'] === false;
    }

    // ------------------------------------------------------------------
    // Quotes
    // ------------------------------------------------------------------

    /**
     * Live quote for an order, for booking a service from the order screen.
     *
     * @return array|WP_Error
     */
    public function get_quote_for_order(WC_Order $order, string $origin_id = '') {
        // Raw items + packing config — the server packs (same code as checkout + the
        // booking), so this re-quote matches both.
        $items = $this->api->build_items($this->build_order_item_list($order));

        if (empty($items)) {
            return new WP_Error('no_packages', __('No shippable items in order.', 'sure-as-ship-for-woocommerce'));
        }

        $from = $this->build_from_address($origin_id);
        $to = $this->build_to_address($order);

        // Company + residential MUST match what the booking sends, or the re-quote and
        // the charge classify the addresses differently.
        $request_data = [
            'from' => [
                'postal' => $from['postal'],
                'province' => $from['province'],
                'country' => $from['country'],
                'company' => $from['company'],
                'residential' => $from['residential'],
            ],
            'to' => [
                'postal' => $to['postal'],
                'city' => $to['city'],
                'province' => $to['province'],
                'country' => $to['country'] ?: 'CA',
                'company' => $to['company'],
            ],
            'items' => $items,
            'packing' => $this->api->build_packing_config(),
            'options' => $this->build_accessorial_options(),
        ];

        // Same carriers as checkout: the dialog offered services from carriers the
        // merchant had switched off (2026-09-13 QA).
        $settings = get_option('woocommerce_sureasship_settings', []);
        $carriers = is_array($settings) ? array_values(array_filter((array) ($settings['carriers'] ?? []))) : [];
        if (!empty($carriers)) {
            $request_data['carriers'] = $carriers;
        }

        // Cross-border: the order's customs lines, so the quote includes the prepaid US
        // duties the booking will charge (without them the dialog under-stated the price).
        if (strtoupper((string) $from['country']) !== strtoupper((string) ($to['country'] ?: 'CA'))) {
            $customs = $this->build_customs($order, strtoupper((string) $from['country']));
            if (!empty($customs['commodities'])) {
                $request_data['commodities'] = $customs['commodities'];
                $request_data['customs'] = ['currency' => $customs['customs']['currency']];
            }
        }

        $response = $this->api->request('POST', '/rates', $request_data);

        if (is_wp_error($response)) {
            return $response;
        }

        $rates = is_array($response['rates'] ?? null) ? $response['rates'] : [];

        if (empty($rates)) {
            return new WP_Error('no_rates', __('No shipping rates available for this destination.', 'sure-as-ship-for-woocommerce'));
        }
        SureAsShip_API::remember_account_currency($rates);

        $formatted_rates = [];
        foreach ($rates as $rate) {
            $carrier_code = strtolower((string) ($rate['carrier'] ?? 'canadapost'));
            $price_cents = (int) ($rate['price_cents'] ?? 0);
            $price = $price_cents / 100;
            // What the merchant pays, in the account's billing currency — which can
            // differ from the store's (this screen has no checkout currency guard).
            $currency = strtoupper((string) ($rate['currency'] ?? ''));

            $formatted_rates[] = [
                'courier_code' => $carrier_code,
                'courier_name' => (string) ($rate['carrier_name'] ?? $this->get_carrier_display_name($carrier_code)),
                'service_code' => (string) ($rate['service'] ?? ''),
                'service_name' => (string) ($rate['name'] ?? ''),
                'price' => $price,
                // Plain text: the admin script inserts it with .text(), never as HTML.
                'currency' => $currency,
                'price_text' => SureAsShip_API::format_money_text($price_cents, $currency),
                'delivery_text' => SureAsShip_Shipping_Method::delivery_estimate_label($rate),
            ];
        }

        usort($formatted_rates, static function ($a, $b) {
            return $a['price'] <=> $b['price'];
        });

        $total_weight = 0.0;
        foreach ($items as $pkg) {
            $total_weight += (float) ($pkg['weight_lb'] ?? 0);
        }

        // The server packs items into boxes; this summary reports the item (unit)
        // count + total weight — the box count is known only after booking.
        return [
            'rates' => $formatted_rates,
            'package_summary' => sprintf(
                /* translators: 1: number of items, 2: total weight in pounds */
                _n('%1$d item, %2$.2f lb', '%1$d items, %2$.2f lb', count($items), 'sure-as-ship-for-woocommerce'),
                count($items),
                $total_weight
            ),
        ];
    }

    // ------------------------------------------------------------------
    // Documents
    // ------------------------------------------------------------------

    /**
     * API endpoint for a document, or null when the reference does not belong to
     * this order (the download proxy must never fetch another order's documents).
     *
     * @param string $doc label|qr|return_label|return_qr|customs
     */
    public function document_endpoint(WC_Order $order, string $doc, string $ref): ?string {
        $shipment_ids = array_map(static fn($s) => (string) $s['shipment_id'], $this->get_shipments($order));
        $returns = $order->get_meta('_sureasship_returns');
        $return_ids = is_array($returns) ? array_filter(array_map(static fn($r) => (string) ($r['return_id'] ?? ''), $returns)) : [];

        switch ($doc) {
            case 'label':
                return in_array($ref, $shipment_ids, true) ? '/shipments/' . rawurlencode($ref) . '/label' : null;
            case 'qr':
                return in_array($ref, $shipment_ids, true) ? '/shipments/' . rawurlencode($ref) . '/qr-code' : null;
            case 'return_label':
                return in_array($ref, $return_ids, true) ? '/returns/' . rawurlencode($ref) . '/label' : null;
            case 'return_qr':
                return in_array($ref, $return_ids, true) ? '/returns/' . rawurlencode($ref) . '/qr' : null;
            case 'customs':
                $parts = explode(':', $ref, 2);
                if (count($parts) !== 2 || !in_array($parts[0], $shipment_ids, true) || !ctype_digit($parts[1])) {
                    return null;
                }
                return '/shipments/' . rawurlencode($parts[0]) . '/customs-documents/' . $parts[1];
        }

        return null;
    }

    /**
     * Customs documents for an international order. The list is cached on the order
     * once documents exist; while none exist yet the API is asked at most every ten
     * minutes, so the order screen never waits on the API on every view.
     *
     * @return array<int, array<string, mixed>> Each with shipment_id added.
     */
    public function get_customs_documents(WC_Order $order): array {
        if ($order->get_meta('_sureasship_international') === 'no') {
            return [];
        }

        $cached = $order->get_meta('_sureasship_customs_docs');
        if (is_array($cached) && !empty($cached)) {
            return $cached;
        }

        $shipments = $this->get_shipments($order);
        if (empty($shipments) || !$this->api->is_configured()) {
            return [];
        }

        $recheck_key = 'sureasship_customs_checked_' . $order->get_id();
        if (get_transient($recheck_key)) {
            return [];
        }
        set_transient($recheck_key, 1, 10 * MINUTE_IN_SECONDS);

        $docs = [];
        foreach ($shipments as $shipment) {
            $resp = $this->api->get_customs_documents((string) $shipment['shipment_id']);
            if (is_wp_error($resp)) {
                continue;
            }
            foreach ((array) ($resp['documents'] ?? []) as $doc) {
                if (is_array($doc) && isset($doc['id'])) {
                    $doc['shipment_id'] = (string) $shipment['shipment_id'];
                    $docs[] = $doc;
                }
            }
        }

        if (!empty($docs)) {
            $order->update_meta_data('_sureasship_customs_docs', $docs);
            $order->save();
        }

        return $docs;
    }

    // ------------------------------------------------------------------
    // Returns
    // ------------------------------------------------------------------

    /**
     * Whether a shipment id belongs to this order.
     */
    private function order_has_shipment(WC_Order $order, string $shipment_id): bool {
        foreach ($this->get_shipments($order) as $shipment) {
            if ((string) $shipment['shipment_id'] === $shipment_id) {
                return true;
            }
        }
        return false;
    }

    /**
     * Create a return label for a shipment
     *
     * @return array|WP_Error Return data or error
     */
    public function create_return_label(WC_Order $order, string $shipment_id, ?string $service_code = null) {
        if (!$this->order_has_shipment($order, $shipment_id)) {
            return new WP_Error('shipment_not_found', __('Shipment not found for this order.', 'sure-as-ship-for-woocommerce'));
        }

        $response = $this->api->create_return_label($shipment_id, $service_code);

        if (is_wp_error($response)) {
            return $response;
        }

        $return_data = is_array($response['return'] ?? null) ? $response['return'] : [];

        if (empty($return_data['id'])) {
            return new WP_Error('return_failed', __('Failed to create return label.', 'sure-as-ship-for-woocommerce'));
        }

        $this->store_return($order, $shipment_id, 'label', $return_data);

        $order->add_order_note(sprintf(
            /* translators: 1: RMA number, 2: tracking number */
            __('Return label created via Sure As Ship. RMA: %1$s, Tracking: %2$s', 'sure-as-ship-for-woocommerce'),
            $return_data['rma_number'] ?? '-',
            $return_data['tracking_number'] ?? '-'
        ));

        return $return_data;
    }

    /**
     * Create a return QR code for printerless returns
     *
     * @return array|WP_Error Return data or error
     */
    public function create_return_qr(WC_Order $order, string $shipment_id) {
        if (!$this->order_has_shipment($order, $shipment_id)) {
            return new WP_Error('shipment_not_found', __('Shipment not found for this order.', 'sure-as-ship-for-woocommerce'));
        }

        $response = $this->api->create_return_qr($shipment_id);

        if (is_wp_error($response)) {
            return $response;
        }

        $return_data = is_array($response['return'] ?? null) ? $response['return'] : [];

        if (empty($return_data['id'])) {
            return new WP_Error('return_failed', __('Failed to create return QR code.', 'sure-as-ship-for-woocommerce'));
        }

        $this->store_return($order, $shipment_id, 'qr', $return_data);

        $order->add_order_note(sprintf(
            /* translators: 1: RMA number, 2: expiry date */
            __('Return QR code created via Sure As Ship. RMA: %1$s, Expires: %2$s', 'sure-as-ship-for-woocommerce'),
            $return_data['rma_number'] ?? '-',
            $return_data['expires_at'] ?? '-'
        ));

        return $return_data;
    }

    /**
     * Record a created return on the order.
     */
    private function store_return(WC_Order $order, string $shipment_id, string $type, array $return_data): void {
        $returns = $order->get_meta('_sureasship_returns');
        $returns = is_array($returns) ? $returns : [];
        $returns[] = [
            'return_id' => (string) $return_data['id'],
            'shipment_id' => $shipment_id,
            'type' => (string) ($return_data['type'] ?? $type),
            'rma_number' => (string) ($return_data['rma_number'] ?? ''),
            'tracking_number' => (string) ($return_data['tracking_number'] ?? ''),
            // Presence flags only: documents are fetched through the download proxy.
            'label_url' => !empty($return_data['label_url']) ? 'yes' : '',
            'qr_url' => !empty($return_data['qr_url']) ? 'yes' : '',
            'public_url' => (string) ($return_data['public_url'] ?? ''),
            'expires_at' => (string) ($return_data['expires_at'] ?? ''),
            'cost_cents' => (int) ($return_data['cost_cents'] ?? 0),
            // Returns are billed in the account's currency; the response does not say which.
            'currency' => strtoupper((string) ($return_data['currency'] ?? '')) ?: SureAsShip_API::account_currency(),
            'created_at' => wc_format_datetime(new WC_DateTime()),
        ];
        $order->update_meta_data('_sureasship_returns', $returns);
        $order->save();
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Public tracking page for a carrier.
     *
     * @param string $carrier Carrier code or display name.
     */
    private function get_tracking_url(string $carrier, string $tracking_number): string {
        if ($tracking_number === '') {
            return '';
        }
        $number = rawurlencode($tracking_number);

        $urls = [
            'canadapost' => 'https://www.canadapost-postescanada.ca/track-reperage/en#/search?searchFor=' . $number,
            'ups' => 'https://www.ups.com/track?tracknum=' . $number,
            'fedex' => 'https://www.fedex.com/fedextrack/?trknbr=' . $number,
            'purolator' => 'https://www.purolator.com/en/shipping/tracker?pin=' . $number,
        ];

        $key = str_replace(' ', '', strtolower($carrier));
        return $urls[$key] ?? '';
    }

    /**
     * Get display name for a carrier code
     */
    private function get_carrier_display_name(string $carrier_code): string {
        return match(strtolower($carrier_code)) {
            'canadapost' => 'Canada Post',
            'fedex' => 'FedEx',
            'ups' => 'UPS',
            'purolator' => 'Purolator',
            default => ucfirst($carrier_code),
        };
    }

    /**
     * Origin location for booking: the chosen one, else the default.
     */
    private function get_origin_for_booking(string $origin_id = ''): array {
        if ($origin_id !== '') {
            $origin = SureAsShip_Shipping_Method::get_origin_by_id($origin_id);
            if ($origin) {
                return $origin;
            }
        }

        return SureAsShip_Shipping_Method::get_default_origin();
    }

    /**
     * Normalize postal code
     */
    private function normalize_postal(string $postal): string {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $postal));
    }
}
