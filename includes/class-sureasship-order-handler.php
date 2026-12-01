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
     * 409 refusals that are final (hub RefusalStatus, 2026-10-30): the label exists at the
     * carrier but is unpaid or unconfirmed, and asking again with the same reference only
     * gets the same answer. Support settles them, so they are never retried. LABEL_UNCERTAIN
     * (hub UncertainLabelHold, 2026-11-03): the carrier did not answer, so a label may exist,
     * and the order is held until Sure As Ship has checked with the carrier. Another 409
     * (CREATE_IN_PROGRESS, RETURN_IN_PROGRESS) is a request still running, and is retried.
     */
    private const FINAL_CONFLICT_CODES = ['PAYMENT_INCOMPLETE', 'PAYMENT_INDETERMINATE', 'CREATE_INCOMPLETE', 'LABEL_UNCERTAIN'];

    /** The money fields of the API's void answer that the cancel sentence reads. */
    private const VOID_CREDIT_FIELDS = [
        'credit_issued_cents', 'credit_restored_cents', 'card_fee_withheld_cents', 'adjustments_kept_cents',
        'pickup_credited_cents', 'already_credited_cents', 'pickup_fee_kept_cents', 'statement_kept_cents',
    ];

    /** create's refusal of a carrier that can't insure the order's value (details.carrier names it). */
    public const INSURANCE_OVER_LIMIT = 'INSURANCE_OVER_LIMIT';

    /**
     * What auto-book says when create refused the carrier for the value: the hub's sentence for
     * it (details.refusal, the limit and the value) and a remedy for an order nobody is looking
     * at (the Shopify app's auto-book says "Book it from the Shipments page ..."). Without
     * details.refusal, the hub's message as is. '' for any other error.
     */
    public static function insurance_over_limit_note(WP_Error $error): string {
        $data = $error->get_error_data();
        $response = is_array($data) && is_array($data['response'] ?? null) ? $data['response'] : [];
        if (($response['code'] ?? '') !== self::INSURANCE_OVER_LIMIT) {
            return '';
        }
        $refusal = is_array($response['details'] ?? null) && is_string($response['details']['refusal'] ?? null) ? trim($response['details']['refusal']) : '';
        if ($refusal !== '') {
            return $refusal . ' ' . __('Book it from the order screen without insurance, or with another carrier.', 'sure-as-ship-for-woocommerce');
        }
        return is_string($response['error'] ?? null) ? trim($response['error']) : '';
    }

    /** Shipping methods the customer collects from the store: never booked with a carrier. */
    public const PICKUP_METHOD_IDS = ['local_pickup', 'pickup_location'];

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
     * 'yes' when the order's shipment was booked with a test API key (a sandbox label), so
     * its tracking number is kept from the shopper; 'no' on a live key. Absent on orders
     * booked before 2.0.20.
     */
    public const TEST_KEY_META = '_sureasship_test_key';

    /**
     * Whether the order's shipment was booked on a test key, so its tracking number must
     * never reach the shopper (emails, the My Account order page).
     */
    public static function booked_on_test_key(WC_Order $order): bool {
        return $order->get_meta(self::TEST_KEY_META) === 'yes';
    }

    /**
     * The order note saying whether the Order shipped email went to the customer.
     *
     * @param string       $outcome SureAsShip_Email_Order_Shipped::trigger_for()'s answer, or 'missing'
     * @param list<string> $numbers Every parcel's tracking number
     */
    public static function shipped_email_note(string $outcome, array $numbers): string {
        $count = count($numbers);
        $tracking = SureAsShip_Parcel_Tracking::sentence($numbers);
        return match ($outcome) {
            /* translators: %s: tracking number, or "A and B" */
            'sent' => sprintf(_n('Order shipped email sent to the customer with tracking number %s.', 'Order shipped email sent to the customer with tracking numbers %s.', $count, 'sure-as-ship-for-woocommerce'), $tracking),
            /* translators: %s: tracking number, or "A and B" */
            'disabled' => sprintf(_n('The customer was not emailed tracking number %s: the "Order shipped (Sure As Ship)" email is turned off under WooCommerce > Settings > Emails.', 'The customer was not emailed tracking numbers %s: the "Order shipped (Sure As Ship)" email is turned off under WooCommerce > Settings > Emails.', $count, 'sure-as-ship-for-woocommerce'), $tracking),
            /* translators: %s: tracking number, or "A and B" */
            'no_recipient' => sprintf(_n('The customer was not emailed tracking number %s: the order has no billing email address.', 'The customer was not emailed tracking numbers %s: the order has no billing email address.', $count, 'sure-as-ship-for-woocommerce'), $tracking),
            /* translators: %s: tracking number, or "A and B" */
            default => sprintf(_n('The Order shipped email with tracking number %s could not be sent. Check that your site can send email.', 'The Order shipped email with tracking numbers %s could not be sent. Check that your site can send email.', $count, 'sure-as-ship-for-woocommerce'), $tracking),
        };
    }

    /**
     * The booking's warnings (booking_warnings()), as shown on the order screen.
     */
    public const BOOKING_WARNINGS_META = '_sureasship_booking_warnings';

    /**
     * The carrier pickup fee inside the booking's charge, tax included, in cents. Absent when
     * there was none, and on orders booked before 2.0.32.
     */
    public const PICKUP_FEE_META = '_sureasship_pickup_fee_cents';

    /** Whose carrier account the order was booked on ('SAS', 'BYOC' or ''). Absent before 2.0.32. */
    public const RATE_SOURCE_META = '_sureasship_rate_source';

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
    // Tracking numbers
    // ------------------------------------------------------------------

    /** How many parcels the order's shipment has. */
    private function package_count(WC_Order $order): int {
        $shipments = $this->get_shipments($order);
        return count($shipments) > 1 ? count($shipments) : max(1, (int) ($shipments[0]['package_count'] ?? 1));
    }

    /**
     * Every parcel's tracking number, the shipment's own first (SureAsShip_Parcel_Tracking).
     *
     * An order booked before 2.0.32 stored the first number alone. With several parcels, the
     * rest are read once from the shipment and kept on the order; after a read that failed,
     * not again for an hour, so an outage never holds up the customer's order page.
     *
     * @param array|null $view get_tracking_view()'s answer for the shipment, when already read
     * @return list<string> Empty when there is no number
     */
    public function tracking_numbers(WC_Order $order, ?array $view = null): array {
        $stored = SureAsShip_Parcel_Tracking::clean($order->get_meta(SureAsShip_Parcel_Tracking::META));
        if ($stored !== []) {
            return $stored;
        }

        $own = trim((string) $order->get_meta('_sureasship_tracking_number'));
        $shipments = $this->get_shipments($order);
        if (count($shipments) > 1) {
            // Booked by 1.7 or earlier: a shipment per package, whose numbers are joined in $own.
            $each = SureAsShip_Parcel_Tracking::clean(array_column($shipments, 'tracking_number'));
            return $each !== [] ? $each : SureAsShip_Parcel_Tracking::clean([$own]);
        }

        $shipment = $shipments[0] ?? [];
        if ($own === '' || $this->package_count($order) < 2 || !self::is_trackable($shipment)) {
            return SureAsShip_Parcel_Tracking::clean([$own]);
        }

        $asked = 'sureasship_numbers_asked_' . md5((string) $shipment['shipment_id']);
        if ($view === null && $this->api->is_configured() && !get_transient($asked)) {
            set_transient($asked, 1, HOUR_IN_SECONDS);
            $view = $this->get_tracking_view($shipment);
        }
        $numbers = SureAsShip_Parcel_Tracking::clean($view['numbers'] ?? []);
        if ($numbers === []) {
            return [$own];
        }
        $order->update_meta_data(SureAsShip_Parcel_Tracking::META, $numbers);
        $order->save_meta_data();
        return $numbers;
    }

    /**
     * The order's tracking numbers, each with the carrier's page and which parcel it is.
     *
     * @param array|null $view get_tracking_view()'s answer for the shipment, when already read
     * @return list<array{number: string, url: string, label: string}>
     */
    public function tracking_parcels(WC_Order $order, ?array $view = null): array {
        $carrier = (string) $order->get_meta('_sureasship_carrier_code') ?: (string) $order->get_meta('_sureasship_carrier_name');
        return SureAsShip_Parcel_Tracking::parcels($this->tracking_numbers($order, $view), $carrier, $this->package_count($order));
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
     * The same answer carries what to do with a cross-border shipment's commercial invoice
     * (customs_documents_note) and any CUSMA claim the invoice made (cusma_claim.message),
     * both in the hub's words; '' when there is nothing to say.
     *
     * And every parcel's tracking number (tracking_numbers), null when the answer had none.
     *
     * @return array{key: string, label: string, tracked: bool, events: array<int, array{description: string, location: string, timestamp: string}>, error: string, customs_note: string, cusma_message: string, numbers: list<string>|null}
     */
    public function get_tracking_view(array $shipment): array {
        $cache_key = $this->tracking_cache_key($shipment);
        $cached = get_transient($cache_key);
        // A view kept by a version before 2.0.32 has no numbers, so it is read again.
        if (is_array($cached) && isset($cached['key'], $cached['label']) && array_key_exists('numbers', $cached)) {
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
        $previous = get_transient($this->tracking_cache_key($shipment));
        if (is_array($tracking) && is_array($previous) && ($previous['error'] ?? '') === '' && isset($previous['customs_note'])) {
            $view = self::tracking_view_from(['display_status' => $tracking['display_status'] ?? null, 'tracking_events' => $tracking['events'] ?? []], true);
            // The refresh answer carries tracking only: the invoice note and CUSMA claim stay as last read.
            $view['customs_note'] = (string) $previous['customs_note'];
            $view['cusma_message'] = (string) ($previous['cusma_message'] ?? '');
            $view['numbers'] = $previous['numbers'] ?? null;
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

        $cusma = is_array($body['cusma_claim'] ?? null) ? $body['cusma_claim'] : [];
        return [
            'key' => $key,
            'label' => $label,
            'tracked' => $tracked,
            'events' => $events,
            'error' => '',
            'customs_note' => trim((string) ($body['customs_documents_note'] ?? '')),
            'cusma_message' => trim((string) ($cusma['message'] ?? '')),
            'numbers' => is_array($body['tracking_numbers'] ?? null) ? SureAsShip_Parcel_Tracking::clean($body['tracking_numbers']) : null,
        ];
    }

    /**
     * What the order screen shows when tracking could not be read: the booking status
     * the order already records, and why there is nothing newer.
     */
    private static function tracking_error_view(WP_Error $error, bool $tracked): array {
        // Booked with the other kind of key (test or live): the API's sentence says which, and
        // to switch back, so it is shown as is.
        $as_is = SureAsShip_API::environment_mismatch_message($error);
        return [
            'key' => 'booked',
            'label' => __('Booked', 'sure-as-ship-for-woocommerce'),
            'tracked' => $tracked,
            'events' => [],
            /* translators: %s: error message */
            'error' => $as_is !== '' ? $as_is : sprintf(__('Tracking could not be loaded: %s', 'sure-as-ship-for-woocommerce'), $error->get_error_message()),
            'customs_note' => '',
            'cusma_message' => '',
            'numbers' => null,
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

    /**
     * The checkout quote whose breakdown the order screen shows, or null: none kept, or the
     * order was booked with another service, on another account or in another currency than
     * the customer's, so its lines are not this charge's.
     */
    public function quote_with_breakdown(WC_Order $order): ?array {
        $rate = $this->get_order_rate_data($order);
        if ($rate === null || !is_array($rate['breakdown'] ?? null) || $rate['breakdown'] === []) {
            return null;
        }
        if ($this->get_shipments($order) === []) {
            return $rate;
        }
        $carrier = strtolower((string) $order->get_meta('_sureasship_carrier_code'));
        $service = (string) $order->get_meta('_sureasship_service_code');
        $source = (string) $order->get_meta(self::RATE_SOURCE_META);
        $currency = strtoupper((string) $order->get_meta('_sureasship_charged_currency'));
        $quoted_source = SureAsShip_API::rate_source($rate);
        $quoted_currency = strtoupper((string) ($rate['currency'] ?? ''));
        $same = ($carrier === '' || $carrier === strtolower((string) ($rate['courier_code'] ?? '')))
            && ($service === '' || $service === (string) ($rate['service_code'] ?? ''))
            && ($source === '' || $quoted_source === '' || $source === $quoted_source)
            && ($currency === '' || $quoted_currency === '' || $currency === $quoted_currency);
        return $same ? $rate : null;
    }

    /**
     * What a price is made of, line by line, in cents: the quote's carrier lines and tax, the
     * prepaid duty and the carrier's customs charge by their own names (never as our fees),
     * and what is left of the quote as Sure As Ship fees. Once booked, also the carrier pickup
     * fee (never in a quote) and any change from the quote, so the lines add up to the charge.
     *
     * @param array    $rate          The checkout quote (quote_with_breakdown)
     * @param int|null $charged_cents What was charged, once booked
     * @param int      $pickup_cents  The carrier pickup fee inside that charge
     * @return list<array{0: string, 1: int, 2: string}> Label, cents and CSS class
     */
    public static function breakdown_rows(array $rate, ?int $charged_cents, int $pickup_cents): array {
        $breakdown = is_array($rate['breakdown'] ?? null) ? $rate['breakdown'] : [];
        $rows = [];
        $total = 0;
        $add = static function (string $label, int $cents, string $class = '') use (&$rows, &$total): void {
            if ($cents !== 0) {
                $rows[] = [$label, $cents, $class];
                $total += $cents;
            }
        };

        $add(__('Base Rate', 'sure-as-ship-for-woocommerce'), (int) ($breakdown['base_rate'] ?? 0));
        $add(__('Fuel Surcharge', 'sure-as-ship-for-woocommerce'), (int) ($breakdown['fuel_surcharge'] ?? 0));
        foreach (['adjustments' => '', 'discounts' => 'discount', 'accessorials' => ''] as $group => $class) {
            foreach ((array) ($breakdown[$group] ?? []) as $line) {
                if (is_array($line)) {
                    $add((string) ($line['name'] ?? ''), (int) ($line['amount'] ?? 0), $class);
                }
            }
        }
        $add(__('GST', 'sure-as-ship-for-woocommerce'), (int) ($breakdown['gst'] ?? 0), 'tax');
        $add(__('PST', 'sure-as-ship-for-woocommerce'), (int) ($breakdown['pst'] ?? 0), 'tax');
        $add(__('HST', 'sure-as-ship-for-woocommerce'), (int) ($breakdown['hst'] ?? 0), 'tax');

        $duty_cents = max(0, (int) round((float) ($rate['duty'] ?? 0) * 100));
        $brokerage_cents = min($duty_cents, max(0, (int) (is_array($rate['duty_breakdown'] ?? null) ? ($rate['duty_breakdown']['brokerage_cents'] ?? 0) : 0)));
        $add(SureAsShip_Shipping_Method::duty_line_name($rate), $duty_cents - $brokerage_cents);
        $brokerage_label = trim((string) ($rate['brokerage_label'] ?? ''));
        $add($brokerage_label !== '' ? $brokerage_label : __('Customs brokerage', 'sure-as-ship-for-woocommerce'), $brokerage_cents);

        $quoted_cents = isset($rate['price']) ? (int) round((float) $rate['price'] * 100) : ($charged_cents !== null ? $charged_cents - $pickup_cents : $total);
        if ($quoted_cents > $total) {
            $add(__('Sure As Ship fees (incl. tax)', 'sure-as-ship-for-woocommerce'), $quoted_cents - $total);
        }
        if ($charged_cents !== null) {
            $add(__('Carrier pickup fee (incl. tax)', 'sure-as-ship-for-woocommerce'), $pickup_cents);
            $add(__('Change since the checkout quote', 'sure-as-ship-for-woocommerce'), $charged_cents - $total);
        }
        return $rows;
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

        if ($this->get_order_rate_data($order) !== null) {
            return true;
        }
        $rule = $this->own_rate_rule($order);
        // The fallback rate whose rule is "leave it for me" is still taken up: run_auto_book
        // notes on the order why it waits, as before 2.0.30.
        return $rule === SureAsShip_Shipping_Method::OWN_RATE_AUTO
            || ($rule === SureAsShip_Shipping_Method::OWN_RATE_MANUAL && ($this->own_rate($order)['key'] ?? '') === 'fallback');
    }

    /**
     * The order's own rate, the one it was placed at that names no Sure As Ship service: one
     * of the store's methods (free shipping, flat rate) or our fallback rate. Its key in Your
     * Own Shipping Rates ('instance:<id>', 'fallback', else 'other') and its name as the
     * customer saw it. Null when the order is at one of our rates, has no shipping line, or
     * is for local pickup, which is never booked (booking_refusal).
     *
     * @return array{key: string, name: string}|null
     */
    public function own_rate(WC_Order $order): ?array {
        $methods = $order->get_shipping_methods();
        if (empty($methods) || $this->get_order_rate_data($order) !== null || $this->is_pickup_order($order)) {
            return null;
        }
        $rules = SureAsShip_Shipping_Method::own_rate_rules();
        $strictness = [SureAsShip_Shipping_Method::OWN_RATE_AUTO => 0, SureAsShip_Shipping_Method::OWN_RATE_MANUAL => 1, SureAsShip_Shipping_Method::OWN_RATE_NEVER => 2];
        $own = null;
        // An order with two shipping lines follows the stricter of their choices.
        foreach ($methods as $method) {
            if ($method->get_method_id() === 'sureasship') {
                $key = 'fallback';
            } else {
                $instance = 'instance:' . (int) $method->get_instance_id();
                $key = isset($rules[$instance]) ? $instance : 'other';
            }
            if ($own === null || $strictness[$rules[$key]] > $strictness[$rules[$own['key']]]) {
                $own = ['key' => $key, 'name' => (string) $method->get_name()];
            }
        }
        return $own;
    }

    /** What the merchant chose for the order's own rate ('auto', 'manual' or 'never'), or null (own_rate). */
    public function own_rate_rule(WC_Order $order): ?string {
        $own = $this->own_rate($order);
        return $own === null ? null : SureAsShip_Shipping_Method::own_rate_rules()[$own['key']];
    }

    /** Whether the customer chose to collect the order (local pickup). */
    public function is_pickup_order(WC_Order $order): bool {
        foreach ($order->get_shipping_methods() as $method) {
            if (in_array($method->get_method_id(), self::PICKUP_METHOD_IDS, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Why this order can't be booked with a carrier, in a sentence the order screen shows in
     * place of its Book button; '' when it can. Every booking asks it (book_with_lock), so a
     * page left open from before is refused too. The Shopify app refuses the same orders in
     * the same words (hub 2026-11-28).
     */
    public function booking_refusal(WC_Order $order): string {
        if ($order->has_status('cancelled')) {
            return __('This order was cancelled, so it can’t be booked.', 'sure-as-ship-for-woocommerce');
        }
        if ($this->is_pickup_order($order)) {
            return __('The customer chose local pickup for this order, so it isn’t shipped with a carrier.', 'sure-as-ship-for-woocommerce');
        }
        $own = $this->own_rate($order);
        if ($own !== null && SureAsShip_Shipping_Method::own_rate_rules()[$own['key']] === SureAsShip_Shipping_Method::OWN_RATE_NEVER) {
            return sprintf(
                /* translators: %s: the order's shipping rate, as the customer saw it */
                __('You chose not to ship orders at “%s” with a carrier. To book this one, change it under Your Own Shipping Rates in the Sure As Ship settings.', 'sure-as-ship-for-woocommerce'),
                $own['name']
            );
        }
        return '';
    }

    /**
     * A price the merchant is charged, as "pre-tax + tax" ("$79.39 + $3.83 tax") when it
     * carries tax, else the whole price. The checkout quoted the shopper the price before
     * tax (the store adds its own tax), so this shows the same figure beside the tax that
     * makes up the charge (Jeff 2026-11-03, "We need consistent pricing"; the Shopify app's
     * Book dialog reads the same, hub bbd302d37). The tax is the API's own tax_cents, never
     * what is left over: on a line with prepaid duty the charge also carries the card
     * processing fee on the duty, which is not tax.
     */
    public static function price_with_tax_text(int $price_cents, int $tax_cents, string $currency): string {
        if ($tax_cents <= 0 || $tax_cents >= $price_cents) {
            return SureAsShip_API::format_money_text($price_cents, $currency);
        }
        return sprintf(
            /* translators: 1: price before tax, 2: tax. Example: "$79.39 + $3.83 tax" */
            __('%1$s + %2$s tax', 'sure-as-ship-for-woocommerce'),
            SureAsShip_API::format_money_text($price_cents - $tax_cents, $currency),
            SureAsShip_API::format_money_text($tax_cents, $currency)
        );
    }

    /**
     * The Book dialog's words for what sets a service apart: the customer picked it, it is the
     * cheapest with tracking, or it has none (the Shopify app's shipments.php notes). '' for neither.
     */
    private static function about_text(bool $picked, bool $cheapest, bool $tracked): string {
        $about = [];
        if ($picked) {
            $about[] = __('The customer’s choice.', 'sure-as-ship-for-woocommerce');
        }
        if ($cheapest) {
            $about[] = __('Cheapest tracked.', 'sure-as-ship-for-woocommerce');
        }
        if (!$tracked) {
            $about[] = __('No tracking.', 'sure-as-ship-for-woocommerce');
        }
        return implode(' ', $about);
    }

    /**
     * The Book dialog's words for a rate's duty, as the Shopify app's dialog says them (hub
     * shipments.php dutyNote): the duty and taxes inside the price, and apart from them the
     * carrier's own customs entry charge. The duty is named as the checkout's duty line names
     * it, so a parcel to the EU never reads as U.S. duty. The carrier's charge is named by the
     * API's brokerage_label when it sends one (the invoice's words). A duty that could not be
     * estimated is not in the price: booking estimates it again, and POST /shipments answers
     * 409 PRICE_CHANGED, booking nothing, if the price has gone up. One that could not for want
     * of an HS code would be refused again (HS_CODE_REQUIRED), so the words say what to add.
     * '' when neither applies.
     *
     * @param array  $rate     One rate as POST /rates answers it
     * @param string $currency The currency of its price
     */
    public static function duty_text(array $rate, string $currency): string {
        $status = (string) ($rate['duty_status'] ?? '');
        if ($status === 'unavailable' && ($rate['duty_unavailable_reason'] ?? '') === 'hs_code_required') {
            return __('The duty couldn’t be estimated for this service, so it isn’t in this price. Add an HS code to each product that has none, then book.', 'sure-as-ship-for-woocommerce');
        }
        if ($status === 'unavailable') {
            return __('The duty couldn’t be estimated for this service, so it isn’t in this price. Booking tries again, and asks you first if the price goes up.', 'sure-as-ship-for-woocommerce');
        }
        $duty_cents = (int) ($rate['duty_cents'] ?? 0);
        if ($status !== 'included' || $duty_cents <= 0) {
            return '';
        }
        $parts = SureAsShip_API::duty_breakdown($rate);
        $brokerage_cents = $parts['brokerage_cents'] ?? 0;
        $duty_text = $duty_cents > $brokerage_cents
            /* translators: 1: an amount, 2: the duty's name. Example: "$33.65 US duties & taxes" */
            ? sprintf(__('%1$s %2$s', 'sure-as-ship-for-woocommerce'), SureAsShip_API::format_money_text($duty_cents - $brokerage_cents, $currency), SureAsShip_Shipping_Method::duty_line_name($rate))
            : '';
        if ($brokerage_cents <= 0) {
            /* translators: %s: an amount and its name. Example: "$33.65 US duties & taxes" */
            return sprintf(__('Includes %s', 'sure-as-ship-for-woocommerce'), $duty_text);
        }
        $label = is_string($rate['brokerage_label'] ?? null) ? trim($rate['brokerage_label']) : '';
        $brokerage_text = sprintf(
            /* translators: 1: an amount, 2: the charge's name. Example: "$34.19 UPS customs brokerage" */
            __('%1$s %2$s', 'sure-as-ship-for-woocommerce'),
            SureAsShip_API::format_money_text($brokerage_cents, $currency),
            $label !== '' ? $label : __('customs brokerage', 'sure-as-ship-for-woocommerce')
        );
        if ($duty_text === '') {
            /* translators: %s: an amount and its name. Example: "$34.19 UPS customs brokerage" */
            return sprintf(__('Includes %s', 'sure-as-ship-for-woocommerce'), $brokerage_text);
        }
        /* translators: 1 and 2: an amount and its name. Example: "Includes $33.65 US duties & taxes and $34.19 UPS customs brokerage" */
        return sprintf(__('Includes %1$s and %2$s', 'sure-as-ship-for-woocommerce'), $duty_text, $brokerage_text);
    }

    /**
     * The Book dialog's words for the Service fee inside a rate's price (hub 2026-12-01, the
     * Shopify app's dialog says the same; the order screen's breakdown lists it by itself).
     * '' when there is none, or from an API that does not say.
     *
     * @param array  $rate     One rate as POST /rates answers it
     * @param string $currency The currency of its price
     */
    public static function service_fee_text(array $rate, string $currency): string {
        $cents = is_numeric($rate['service_fee_cents'] ?? null) ? (int) $rate['service_fee_cents'] : 0;
        return $cents > 0
            /* translators: %s: an amount. Example: "Includes $11.10 service fee" */
            ? sprintf(__('Includes %s service fee', 'sure-as-ship-for-woocommerce'), SureAsShip_API::format_money_text($cents, $currency))
            : '';
    }

    /**
     * The Book dialog's key for a rate: carrier, service and source ('SAS', 'BYOC' or '').
     */
    public static function rate_key(string $courier_code, string $service_code, string $rate_source): string {
        return strtolower($courier_code) . ':' . $service_code . ':' . $rate_source;
    }

    /**
     * Whose account a line is on, in the website's words (rating results' Source column,
     * as the Shopify app's Book dialog says it). Shown only when both are listed.
     */
    public static function rate_source_text(string $rate_source): string {
        return $rate_source === 'BYOC'
            ? __('BYOC: you pay the courier directly, we charge a platform fee', 'sure-as-ship-for-woocommerce')
            : __('SAS: Sure As Ship bills everything', 'sure-as-ship-for-woocommerce');
    }

    /**
     * The rate that is the service the customer picked at checkout, or null. Same carrier
     * and service, on the source the order saved. An order that saved none (placed before
     * 2.0.20) was booked on the merchant's own line where there is one, so that line is
     * matched first and ours only when it is the only one (the hub's customerChoice rule).
     *
     * @param array<int, array<string, mixed>> $rates get_quote_for_order() rates
     * @param array<string, mixed> $chosen The order's saved checkout rate
     * @return array<string, mixed>|null
     */
    public static function customer_choice(array $rates, array $chosen): ?array {
        $source = SureAsShip_API::rate_source($chosen);
        $match = null;
        foreach ($rates as $rate) {
            if (strtolower((string) ($chosen['courier_code'] ?? '')) !== $rate['courier_code']
                || (string) ($chosen['service_code'] ?? '') !== $rate['service_code']) {
                continue;
            }
            if ($source !== '' ? $rate['rate_source'] === $source : ($match === null || $rate['rate_source'] === 'BYOC')) {
                $match = $rate;
            }
        }
        return $match;
    }

    /**
     * The cheapest service that can be booked with nobody looking: it must come with a
     * tracking number (the customer's email and the order screen need one; Canada Post
     * Small Packet has none), have the customer's phone when the carrier needs it, and
     * have its U.S. duty known. Ties go to the faster service, then to the merchant's own
     * carrier account (BYOC), the line it was booked on before both were offered. The
     * Shopify app picks the same way (hub ShopifyOrderRates::cheapest).
     *
     * @param array<int, array<string, mixed>> $rates get_quote_for_order() rates
     * @return array<string, mixed>|null
     */
    public static function cheapest_tracked_rate(array $rates, bool $has_phone): ?array {
        $best = null;
        foreach ($rates as $rate) {
            if (empty($rate['tracked'])
                || (!empty($rate['recipient_phone_required']) && !$has_phone)
                || ($rate['duty_status'] ?? '') === 'unavailable') {
                continue;
            }
            $cents = (int) ($rate['price_cents'] ?? 0);
            $days = isset($rate['transit_days']) && is_numeric($rate['transit_days']) ? (int) $rate['transit_days'] : PHP_INT_MAX;
            $own_wins = ($rate['rate_source'] ?? '') === 'BYOC' && ($best['rate']['rate_source'] ?? '') !== 'BYOC';
            if ($best === null || $cents < $best['cents'] || ($cents === $best['cents'] && $days < $best['days'])
                || ($cents === $best['cents'] && $days === $best['days'] && $own_wins)) {
                $best = ['rate' => $rate, 'cents' => $cents, 'days' => $days];
            }
        }
        return $best['rate'] ?? null;
    }

    /**
     * Whether the customer's missing phone number is all that stops auto-book: no tracked
     * service it offers can be booked, and one could be with the phone. Only on a parcel to
     * another country, where carriers need it (the hub's RecipientPhonePolicy); a domestic
     * order keeps the general sentence. The Shopify app asks the same (hub
     * ShopifyOrderRates::onlyPhoneMissing, 2026-11-28, order #1063 to New York).
     *
     * @param array<int, array<string, mixed>> $rates The offered rates (offered_rates)
     */
    public static function only_phone_missing(array $rates, bool $has_phone, bool $across_border): bool {
        return $across_border && !$has_phone
            && self::cheapest_tracked_rate($rates, false) === null
            && self::cheapest_tracked_rate($rates, true) !== null;
    }

    /**
     * What auto-book says when only the customer's phone number is missing. The store's own
     * phone is never put in its place (Jeff, 2026-11-28).
     */
    public static function no_phone_refusal(): string {
        return __('This order has no customer phone number, and carriers need one to ship a parcel to another country. Add it to the order’s shipping address, then book the order with “Book with Sure As Ship” on the order screen.', 'sure-as-ship-for-woocommerce');
    }

    /** Whether the order ships to another country than the ship-from auto-book quotes from. */
    private function ships_across_border(WC_Order $order): bool {
        $to = strtoupper($order->get_shipping_country() !== '' ? $order->get_shipping_country() : $order->get_billing_country());
        return $to !== '' && $to !== strtoupper((string) $this->build_from_address('')['country']);
    }

    /**
     * The Sure As Ship method whose settings checkout used for this order, so the order
     * screen quotes the same carriers and skips the same hidden services: the zone method
     * the shopper's rate came from, else the one in the zone that serves the shipping
     * address, else the store-wide settings alone (a zone with no Sure As Ship method).
     */
    private function checkout_method_for(WC_Order $order): SureAsShip_Shipping_Method {
        foreach ($order->get_shipping_methods() as $item) {
            if ($item->get_method_id() === 'sureasship' && (int) $item->get_instance_id() > 0) {
                $method = WC_Shipping_Zones::get_shipping_method((int) $item->get_instance_id());
                if ($method instanceof SureAsShip_Shipping_Method) {
                    return $method;
                }
            }
        }

        $shipping = $order->get_shipping_country() !== '';
        $method = SureAsShip_Shipping_Method::for_destination([
            'country' => $shipping ? $order->get_shipping_country() : $order->get_billing_country(),
            'state' => $shipping ? $order->get_shipping_state() : $order->get_billing_state(),
            'postcode' => $shipping ? $order->get_shipping_postcode() : $order->get_billing_postcode(),
            'city' => $shipping ? $order->get_shipping_city() : $order->get_billing_city(),
        ]);
        return $method ?? new SureAsShip_Shipping_Method();
    }

    /**
     * The rates checkout would have offered for this order: without the services the
     * merchant hid there (store-wide, or in the order's zone). Auto-book and the Book
     * dialog's first choice pick from these; the dialog still lists every rate.
     *
     * @param array<int, array<string, mixed>> $rates get_quote_for_order() rates
     * @return array<int, array<string, mixed>>
     */
    private function offered_rates(WC_Order $order, array $rates): array {
        $method = $this->checkout_method_for($order);
        return array_values(array_filter($rates, static fn($rate) => !$method->hides_service($rate)));
    }

    /**
     * The phone number a booking sends for the customer (shipping, else billing).
     */
    private static function recipient_phone(WC_Order $order): string {
        return $order->get_shipping_phone() !== '' ? $order->get_shipping_phone() : $order->get_billing_phone();
    }

    /**
     * Auto-book an order placed at another rate with the cheapest tracked service.
     *
     * @return array|WP_Error
     */
    private function book_cheapest_tracked(WC_Order $order) {
        $quote = $this->get_quote_for_order($order);
        if (is_wp_error($quote)) {
            // Nothing will change by asking again for these; carriers that answered with
            // no rates, or an API that did not answer, may.
            if (in_array($quote->get_error_code(), ['no_packages', 'us_ddp_unavailable'], true)) {
                return new WP_Error($quote->get_error_code(), $quote->get_error_message(), ['status' => 422]);
            }
            return $quote;
        }

        $offered = $this->offered_rates($order, $quote['rates']);
        $rate = self::cheapest_tracked_rate($offered, self::recipient_phone($order) !== '');
        if ($rate === null && self::only_phone_missing($offered, self::recipient_phone($order) !== '', $this->ships_across_border($order))) {
            return new WP_Error('recipient_phone_missing', self::no_phone_refusal(), ['status' => 422]);
        }
        if ($rate === null) {
            return new WP_Error(
                'no_tracked_service',
                __('No tracked service could be booked for this order. Use "Book with Sure As Ship" on the order screen to choose a service.', 'sure-as-ship-for-woocommerce'),
                ['status' => 422]
            );
        }

        $result = $this->book_with_service($order, (string) $rate['courier_code'], (string) $rate['service_code'], '', (string) $rate['service_name'], null, (string) ($rate['rate_source'] ?? ''));
        if (!is_wp_error($result)) {
            $titles = array_map(static fn($method) => $method->get_name(), array_values($order->get_shipping_methods()));
            $order->add_order_note(sprintf(
                /* translators: 1: carrier, 2: service, 3: price as quoted, 4: the order's shipping method name */
                __('Sure As Ship auto-booked the cheapest tracked service, %1$s %2$s (quoted %3$s), because this order was placed at "%4$s", not a Sure As Ship rate.', 'sure-as-ship-for-woocommerce'),
                (string) $rate['courier_name'],
                (string) $rate['service_name'],
                (string) $rate['price_text'],
                implode(', ', $titles)
            ));
        }
        return $result;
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

        $books_choice = (bool) $this->get_order_rate_data($order);
        if (!$books_choice && $this->own_rate_rule($order) !== SureAsShip_Shipping_Method::OWN_RATE_AUTO) {
            // Only the fallback rate set to "Leave it for me to book" gets here (should_auto_book).
            $order->add_order_note(__('Sure As Ship auto-booking skipped: this order was placed at the fallback rate because Sure As Ship could not quote it. Use "Book with Sure As Ship" on the order screen to choose a service.', 'sure-as-ship-for-woocommerce'));
            return;
        }
        // A product with no weight or no size would be booked at the Default Weight or
        // Dimensions: a label bought for a guessed parcel, which the carrier re-measures and
        // bills (2026-11-24, the hub's parity check; the Shopify app refuses the same). Never
        // retried: nothing changes until the merchant adds them and books by hand.
        $guessed = $this->guessed_products($order);
        if ($guessed !== []) {
            $result = new WP_Error('product_details_missing', SureAsShip_Box_Check::refusal_sentence($guessed), ['status' => 422]);
        } elseif ($books_choice) {
            $result = $this->book_shipment($order);
        } else {
            $result = $this->book_cheapest_tracked($order);
        }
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
            || SureAsShip_API::is_temporary_failure($status) || ($status === 409 && !self::is_final_conflict($result));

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
        $insured_over = self::insurance_over_limit_note($result);
        $said = $insured_over !== '' ? $insured_over : $result->get_error_message();
        $order->add_order_note(self::is_final_conflict($result) ? self::final_conflict_note($result) : sprintf(
            /* translators: %s: error message */
            __('Sure As Ship auto-booking failed: %s', 'sure-as-ship-for-woocommerce'),
            $said
        ));
        self::record_auto_book_failure($order, $said, (string) $result->get_error_code());
    }

    /**
     * What the notice says now about an auto-booking that gave up. One refused for a missing
     * weight or size is read again, since the products may have been filled in: what is still
     * missing, or that nothing is and the order can be booked. It stays listed until it is
     * booked, as nothing else on the store says it is waiting.
     *
     * @param array<string,mixed> $failure
     */
    public function current_failure_message(WC_Order $order, array $failure): string {
        $message = (string) ($failure['message'] ?? '');
        if (($failure['code'] ?? '') !== 'product_details_missing') {
            return $message;
        }
        $guessed = $this->guessed_products($order);
        return $guessed !== []
            ? SureAsShip_Box_Check::refusal_sentence($guessed)
            : __('It had a product with no weight or size. Every product in it has both now: open the order and book it.', 'sure-as-ship-for-woocommerce');
    }

    /**
     * Remember an auto-booking that gave up so every store manager sees it as an
     * admin notice, not only whoever happens to open the order. Kept to the 20 most
     * recent.
     */
    private static function record_auto_book_failure(WC_Order $order, string $message, string $code): void {
        $failures = get_option(self::AUTO_BOOK_FAILURES_OPTION, []);
        $failures = is_array($failures) ? $failures : [];
        unset($failures[$order->get_id()]);
        $failures[$order->get_id()] = ['message' => $message, 'time' => time(), 'code' => $code];
        update_option(self::AUTO_BOOK_FAILURES_OPTION, array_slice($failures, -20, null, true), false);
    }

    /**
     * Option holding orders cancelled while their label was still booked, shown as an admin
     * notice until the label is voided or the order is no longer cancelled: order_id => time.
     */
    public const CANCELLED_LABELS_OPTION = 'sureasship_cancelled_labels';

    /**
     * An order cancelled after its label was booked (Relaxacare run-through, 2026-11-28: the
     * label stayed booked with no sign). Said on the order and in a notice; nothing is voided,
     * as the parcel may already be with the carrier (Jeff: note, warning and notice, no email).
     */
    public function note_cancelled(WC_Order $order): void {
        $shipments = $this->get_shipments($order);
        if ($shipments === []) {
            return;
        }
        $tracking = implode(', ', $this->tracking_numbers($order));
        $order->add_order_note(sprintf(
            /* translators: %s: the label's tracking number or numbers, or "no tracking number yet" */
            __('This order was cancelled after Sure As Ship booked its shipping label (%s). The label is still active: nothing has been voided. If the parcel hasn’t been handed to the carrier, choose Void in the Sure As Ship box on this order to cancel the label. If it has already shipped, there is nothing to do here.', 'sure-as-ship-for-woocommerce'),
            $tracking !== '' ? $tracking : __('no tracking number yet', 'sure-as-ship-for-woocommerce')
        ));
        $cancelled = get_option(self::CANCELLED_LABELS_OPTION, []);
        $cancelled = is_array($cancelled) ? $cancelled : [];
        unset($cancelled[$order->get_id()]);
        $cancelled[$order->get_id()] = time();
        update_option(self::CANCELLED_LABELS_OPTION, array_slice($cancelled, -20, null, true), false);
    }

    /** Drop an order from the cancelled-label notice (its label was voided). */
    private static function clear_cancelled_label(WC_Order $order): void {
        $cancelled = get_option(self::CANCELLED_LABELS_OPTION, []);
        if (is_array($cancelled) && isset($cancelled[$order->get_id()])) {
            unset($cancelled[$order->get_id()]);
            update_option(self::CANCELLED_LABELS_OPTION, $cancelled, false);
        }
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
     * @param int|null $expected_price_cents The price the dialog showed (/rates price_cents):
     *        never charged above it. Null (auto-book's own pick) books at today's price.
     * @param string $rate_source The chosen line's rate_source ('SAS' or 'BYOC'); '' books
     *        the line the account books by default (its own Canada Post account, if any).
     * @param array $entered What the dialog typed (read_entered); [] nothing
     * @param bool $save_facts Save what was typed on the products once it is booked
     * @param string $packed_key The quote's (packed_key); '' when nobody was shown prices
     * @return array|WP_Error
     */
    public function book_with_service(WC_Order $order, string $courier_code, string $service_code, string $origin_id = '', string $service_name = '', ?int $expected_price_cents = null, string $rate_source = '', ?bool $insure = null, ?bool $signature = null, array $entered = [], bool $save_facts = false, string $packed_key = '') {
        $rate_data = [
            'courier_code' => $courier_code,
            'courier_name' => $this->get_carrier_display_name($courier_code),
            'service_code' => $service_code,
            'service_name' => $service_name !== '' ? $service_name : $service_code,
            'rate_source' => SureAsShip_API::rate_source(['rate_source' => $rate_source]),
            // The Book dialog's "For this shipment" boxes; null uses the store's settings.
            'insure' => $insure,
            'signature' => $signature,
            'entered' => $entered,
            'save_facts' => $save_facts,
            'packed_key' => $packed_key,
        ];
        if ($expected_price_cents !== null) {
            $rate_data['expected_price_cents'] = $expected_price_cents;
        }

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
        // Cancelled, local pickup, or at a rate the merchant never ships with a carrier.
        $refusal = $this->booking_refusal($order);
        if ($refusal !== '') {
            return new WP_Error('not_bookable', $refusal, ['status' => 422]);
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
    private function build_accessorial_options(?bool $signature = null): array {
        $s = get_option('woocommerce_sureasship_settings', []);
        $options = [
            // The Book dialog's "Signature required" box, else the store's setting.
            'signature_required' => $signature ?? $this->signature_by_default(),
        ];
        if (($s['accessorial_saturday'] ?? 'no') === 'yes') { $options['saturday_delivery'] = true; }
        if (($s['accessorial_hold'] ?? 'no') === 'yes')     { $options['hold_for_pickup'] = true; }
        return $options;
    }

    /** The store's "Require signature on delivery for every shipment". */
    private function signature_by_default(): bool {
        $s = get_option('woocommerce_sureasship_settings', []);
        return is_array($s) && ($s['accessorial_signature'] ?? 'no') === 'yes';
    }

    /**
     * What the dialog says of an order whose packed parcels are over the carriers' limits, with
     * Sure As Ship's reason in the merchant's words ("packages[0].weight_lb exceeds the 150 lb
     * maximum" becomes "Parcel 1: the weight exceeds the 150 lb maximum").
     */
    private static function too_large_sentence(WP_Error $error): string {
        $data = $error->get_error_data();
        $said = is_array($data) && is_string($data['message'] ?? null) ? trim($data['message']) : '';
        $said = (string) preg_replace('/^Invalid request:\s*/', '', $said);
        $measures = [
            'weight_lb' => __('the weight', 'sure-as-ship-for-woocommerce'),
            'length_in' => __('the length', 'sure-as-ship-for-woocommerce'),
            'width_in'  => __('the width', 'sure-as-ship-for-woocommerce'),
            'height_in' => __('the height', 'sure-as-ship-for-woocommerce'),
        ];
        $said = (string) preg_replace_callback('/packages\[(\d+)\]\.(weight_lb|length_in|width_in|height_in)/', static fn(array $m): string => sprintf(
            /* translators: 1: which parcel, 2: the measure, e.g. "the weight", before "exceeds the 150 lb maximum" */
            __('Parcel %1$d: %2$s', 'sure-as-ship-for-woocommerce'),
            (int) $m[1] + 1,
            $measures[$m[2]]
        ), $said);
        return implode(' ', array_filter([
            __('This order is too large or heavy to ship as packed.', 'sure-as-ship-for-woocommerce'),
            $said !== '' ? self::as_sentence($said) : '',
            __('If you packed it differently, enter the parcels yourself.', 'sure-as-ship-for-woocommerce'),
        ]));
    }

    /**
     * The weights, sizes and boxes a quote was asked with, as a key the dialog sends back: a
     * product that gains, loses or changes one between the prices and Book is not booked on
     * prices for something else, even when the price would not go up.
     *
     * @param array<int, array<string,mixed>> $items
     */
    private static function packed_key(array $items): string {
        return md5((string) wp_json_encode(array_map(static fn(array $unit): array => array_diff_key($unit, ['declared_value_cents' => 1]), $items)));
    }

    /**
     * What the Book dialog's "For this shipment" shows: "Insure for $X" (the order's value,
     * in the store's currency) ticked when this quote insured it, "Signature required" as
     * asked, and each carrier left out for the value in Sure As Ship's words
     * (insurance_refusals), followed by what to do. No insurance box when the order's value
     * can't be insured (nothing of value, or not in CAD or USD).
     *
     * @return array{insure_offered: bool, insure_checked: bool, insure_text: string, signature_checked: bool, refusals: list<string>}
     */
    private function for_this_shipment(array $lines, ?float $to_base, bool $insured, bool $signature, array $response, bool $several_parcels = false): array {
        $value = SureAsShip_API::insured_value($lines, $to_base, true);
        $refusals = [];
        foreach ((array) ($response['insurance_refusals'] ?? []) as $refusal) {
            $message = is_array($refusal) ? trim((string) ($refusal['message'] ?? '')) : '';
            if ($insured && $message !== '') {
                $refusals[] = $message . ' ' . __('Book it without insurance, or choose another carrier.', 'sure-as-ship-for-woocommerce');
            }
        }
        // Insurance was asked for on several typed parcels: Sure As Ship's own words for why not.
        if ($several_parcels) {
            $message = is_array($response['insurance'] ?? null) ? trim((string) ($response['insurance']['message'] ?? '')) : '';
            $refusals[] = $message !== '' ? $message : __('Insurance needs one parcel: with several typed parcels, we can’t tell which items are in each.', 'sure-as-ship-for-woocommerce');
        }
        return [
            'insure_offered' => $value !== null,
            'insure_checked' => $insured,
            'insure_blocked' => $several_parcels,
            'insure_text' => $value !== null
                /* translators: %s: the order's value, e.g. "$3,499.99" */
                ? sprintf(__('Insure for %s', 'sure-as-ship-for-woocommerce'), SureAsShip_API::format_money_text($value['total_cents'], $value['currency']))
                : '',
            'signature_checked' => $signature,
            'refusals' => $refusals,
        ];
    }

    /**
     * Build the carrier-pickup request from plugin settings, or null when the booked
     * line's carrier is not ticked under Carriers for Pickup (none ticked: no pickups).
     * The API schedules the stop and bills any pickup fee to the merchant (reported as
     * pickup_fee_cents on the booking).
     *
     * The pickup day counts from the ORDER, not from booking: the API takes the day the
     * order ships with its handling time (the checkout estimate's own rule) from
     * order_placed_at, and a day already past becomes the earliest pickup day. So an
     * order booked by hand after packing is collected when its shoppers were told, not
     * the handling time again after booking.
     */
    private function build_pickup_request(array $from, WC_Order $order, string $carrier): ?array {
        if (!in_array(strtolower($carrier), SureAsShip_Shipping_Method::pickup_carriers(), true)) {
            return null;
        }
        $s = get_option('woocommerce_sureasship_settings', []);
        $pickup = [
            'enabled' => true,
            'address' => $from,
            // The handling time is the pickup's delay too (Jeff 2026-11-16, "one setting").
            'delay_business_days' => SureAsShip_Shipping_Method::handling_days(),
            'ready_time' => $s['pickup_ready_time'] ?? '09:00',
            'close_time' => $s['pickup_close_time'] ?? '17:00',
        ];
        $placed = $order->get_date_created();
        if ($placed !== null) {
            $pickup['order_placed_at'] = $placed->format('c');
        }
        return $pickup;
    }

    /**
     * Shippable order lines still to ship (refunded quantities removed).
     *
     * A line whose product was deleted since is one of them, with no product ('deleted'): it
     * was left out without a word, so a label was bought for the rest of the order (2026-11-30,
     * the hub's parity check). WooCommerce keeps nothing on the line that says it ships, so it
     * counts only on an order that ships something: one with a shipping method, or another line
     * that ships. A line that never had a product (a custom one) is still left out.
     *
     * @return array<int,array{data: ?WC_Product, quantity: int, item: WC_Order_Item_Product, deleted: bool}>
     */
    private function build_order_item_list(WC_Order $order): array {
        $list = [];
        foreach ($order->get_items() as $item_id => $item) {
            if (!$item instanceof WC_Order_Item_Product) {
                continue;
            }
            $product = $item->get_product();
            $deleted = !$product && array_filter(SureAsShip_Item_Facts::stored_product_ids((int) $item_id)) !== [];
            if (!$deleted && (!$product || !$product->needs_shipping())) {
                continue;
            }
            $qty = (int) $item->get_quantity() - absint($order->get_qty_refunded_for_item($item_id));
            if ($qty > 0) {
                $list[] = ['data' => $deleted ? null : $product, 'quantity' => $qty, 'item' => $item, 'deleted' => $deleted];
            }
        }
        $ships = $order->get_shipping_methods() !== [] || array_filter($list, static fn($line) => !$line['deleted']) !== [];
        return $ships ? $list : [];
    }

    /** Whether the order has anything to ship (the order screen's box and Book button). */
    public function ships_anything(WC_Order $order): bool {
        return $this->build_order_item_list($order) !== [];
    }

    /**
     * What the Book dialog sent: the facts typed for products with none, and the typed parcels,
     * checked against the order. Nothing typed for a page from before 2.0.31.
     *
     * @return array{facts: array<string, array<string, float>>, parcels: list<array{weight: float, length: float, width: float, height: float}>}|WP_Error
     */
    public function read_entered(WC_Order $order, string $facts_json, string $parcels_json) {
        $facts = SureAsShip_Item_Facts::read_facts($facts_json, SureAsShip_Item_Facts::to_fill($this->build_order_item_list($order)));
        if (is_wp_error($facts)) {
            return $facts;
        }
        $parcels = SureAsShip_Item_Facts::read_parcels($parcels_json);
        return is_wp_error($parcels) ? $parcels : ['facts' => $facts, 'parcels' => $parcels];
    }

    /**
     * The order's lines with what was typed for each.
     *
     * @param array<int,array<string,mixed>> $lines
     * @param array<string, array<string, float>> $facts
     * @return array<int,array<string,mixed>>
     */
    private static function with_typed(array $lines, array $facts): array {
        foreach ($lines as $i => $line) {
            $lines[$i]['typed'] = $facts[SureAsShip_Item_Facts::key($line)] ?? [];
        }
        return $lines;
    }

    /**
     * The products in this order whose parcel would be a guess: no weight, or no size
     * (SureAsShip_API::missing_facts), or deleted since, one entry per product, in order.
     *
     * @return list<array{key: string, name: string, weight: bool, size: bool, sides: list<string>, known: array<string,float>, deleted: bool, product: ?WC_Product}>
     */
    public function guessed_products(WC_Order $order): array {
        return SureAsShip_Item_Facts::to_fill($this->build_order_item_list($order));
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
        $phone = self::recipient_phone($order);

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
        // The price went up after the dialog showed it: the API's own sentence says the new
        // price, the old one, and that nothing was booked or charged.
        if (self::is_price_changed($error) && is_string($response['error'] ?? null) && $response['error'] !== '') {
            return $response['error'];
        }
        // Booked at the carrier but unpaid or unconfirmed: the API's own sentence says what
        // happened and to contact support, so it is shown as-is (never "could not book").
        if (self::is_final_conflict($error) && is_string($response['error'] ?? null) && $response['error'] !== '') {
            return $response['error'];
        }
        $raw = is_string($response['error'] ?? null) ? $response['error'] : '';
        $status = (int) (is_array($data) ? ($data['status'] ?? 0) : 0);
        // A billing refusal (402: a prepaid card on file, no card, a card kept for statements,
        // a declined payment). Nothing was booked, and the API's sentence says what to fix and where.
        if ($status === 402 && $raw !== '') {
            /* translators: %s: the reason Sure As Ship gave */
            return sprintf(__('Sure As Ship could not book this shipment. %s', 'sure-as-ship-for-woocommerce'), self::as_sentence($raw));
        }
        if ($status !== 422 || $raw === '') {
            return $error->get_error_message();
        }

        $field = self::error_field($error);
        $code = is_string($response['code'] ?? null) ? $response['code'] : '';
        // Insured for more than the carrier covers (hub 2026-11-29): its sentence says the limit,
        // the value and what to do, and nothing was booked or charged. Shown as is.
        // So are the two refusals of typed parcels (hub 2026-11-30): insurance on several, and
        // customs weights that come to more than the parcels.
        if (in_array($code, [self::INSURANCE_OVER_LIMIT, 'INSURANCE_NEEDS_ONE_PARCEL', 'CUSTOMS_WEIGHT_OVER_PARCEL'], true)) {
            return $raw;
        }

        $text = (string) preg_replace('/^Invalid request:\s*/', '', $raw);
        $text = (string) preg_replace_callback(
            '/\b(from|to)\.([a-z_]+)(:| is required)/',
            static function (array $m): string {
                $side = $m[1] === 'to' ? __('Delivery address', 'sure-as-ship-for-woocommerce') : __('Ship-from address', 'sure-as-ship-for-woocommerce');
                return $side . ' ' . str_replace('_', ' ', $m[2]) . $m[3];
            },
            $text
        );
        $text = self::as_sentence($text);

        if ($code === 'HS_CODE_REQUIRED' || $code === 'HS_CODE_INVALID') {
            // The API's "default HS code in your Sure As Ship settings" could mean the website's
            // Company settings; in WooCommerce, the plugin's default is the one sent on every line.
            // A code no carrier takes (HS_CODE_INVALID: not 6, 8 or 10 digits) is fixed in the
            // same two places. Its field is commodities.N.harmonized_code, which must not read as
            // the product-name advice below.
            /* translators: %s: the reason Sure As Ship gave */
            $format = __('Sure As Ship could not book this shipment. %s In WooCommerce, the HS code is "Harmonized Code (HS)" on each product\'s Shipping tab, and the default is "Default Harmonized Code (HS)" in WooCommerce > Settings > Shipping > Sure As Ship.', 'sure-as-ship-for-woocommerce');
        } elseif ($code === 'EU_PRODUCT_IDS_REQUIRED') {
            // Canada Post to the EU (from 2026-11-01): the API names the items by number, in
            // the order of the order's lines, and says what each lacks. Its field is
            // "commodities", which must not read as the product-name advice below.
            /* translators: %s: the reason Sure As Ship gave */
            $format = __('Sure As Ship could not book this shipment. %s In WooCommerce, the part or model number is "Manufacturer part or model number" on each product\'s Shipping tab, and the SKU and the barcode ("GTIN, UPC, EAN, or ISBN") are on its Inventory tab, or a variation\'s own panel on the Variations tab.', 'sure-as-ship-for-woocommerce');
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

    /** The text with no trailing space, ending in a full stop unless it already ends a sentence. */
    private static function as_sentence(string $text): string {
        $text = rtrim($text);
        return preg_match('/[.!?]$/u', $text) ? $text : $text . '.';
    }

    /**
     * Build the create() payload: ONE shipment carrying the whole cart. The cart goes
     * as items + packing config and the SERVER packs it (the same code as the quote,
     * and as Shopify), so the booking packs identically to what was quoted.
     */
    private function build_shipment_data(WC_Order $order, array $rate_data, string $origin_id = ''): array {
        $from = $this->build_from_address($origin_id);
        $to = $this->build_to_address($order);

        $carrier = (string) ($rate_data['courier_code'] ?? 'canadapost');
        // What the Book dialog typed: facts on the lines, or the parcels themselves.
        $parcels = SureAsShip_Item_Facts::api_parcels((array) ($rate_data['entered']['parcels'] ?? []));
        $lines = self::with_typed($this->build_order_item_list($order), (array) ($rate_data['entered']['facts'] ?? []));
        // Several typed parcels are never insured: which products are in which is not known,
        // and the API refuses it (INSURANCE_NEEDS_ONE_PARCEL).
        $insure = count($parcels) > 1 ? false : ($rate_data['insure'] ?? null);
        $insurance = $this->api->insurance_request($lines, SureAsShip_API::order_to_base_factor($order), $insure, $parcels !== []);

        $shipment_data = [
            // E-Commerce API create() contract: 'carrier' + 'service' (the customer's
            // checkout selection). The API does NOT alias courier_code/service_code.
            'carrier' => $carrier,
            'service' => $rate_data['service_code'] ?? '',
            'from' => $from,
            'to' => $to,
            'items' => $insurance['items'],
            'packing' => $this->api->build_packing_config(),
            // Global shipping options come from plugin settings and apply to every
            // booking; a carrier pickup only to a ticked carrier's. Residential is
            // classified by the API from the delivery address, so it is not sent here. The
            // Book dialog's "For this shipment" boxes, when it sent them, replace insurance
            // and signature for this booking.
            'options' => $this->build_accessorial_options($rate_data['signature'] ?? null) + $insurance['options'],
            'pickup' => $this->build_pickup_request($from, $order, $carrier),
            'reference' => $this->order_reference($order),
        ] + $insurance['fields'] + ($parcels !== [] ? ['parcels' => $parcels] : []);
        // Whose account the chosen line is on ('SAS' ours, 'BYOC' the merchant's own): the
        // API prices, charges and books that one. None (an order placed before 2.0.20, or an
        // older API) books the account's default line, as before.
        $rate_source = SureAsShip_API::rate_source($rate_data);
        if ($rate_source !== '') {
            $shipment_data['rate_source'] = $rate_source;
        }
        // The price the order screen showed for this service: the API refuses with 409
        // PRICE_CHANGED, writing nothing, if the charge has gone up since (hub 2d09fecf).
        if (isset($rate_data['expected_price_cents'])) {
            $shipment_data['expected_price_cents'] = (int) $rate_data['expected_price_cents'];
        }

        // Cross-border: attach commodity declarations + customs attestation.
        $from_country = strtoupper((string) $from['country']);
        $to_country = strtoupper((string) $to['country']);
        if ($from_country !== '' && $to_country !== '' && $from_country !== $to_country) {
            $shipment_data += $this->build_customs($order, $from_country, $lines);
        }

        return $shipment_data;
    }

    /**
     * Commodities, attestation and customs defaults for a cross-border shipment.
     * Each order line becomes one commodity; HS code and country of manufacture come
     * from the product (or its parent, for variations), then the plugin defaults.
     *
     * @param array<int,array<string,mixed>> $lines The order's lines, with what was typed
     */
    private function build_customs(WC_Order $order, string $from_country, array $lines): array {
        $settings = get_option('woocommerce_sureasship_settings', []);

        // An order paid in another currency through WooPayments Multi-Currency is restated
        // in the base currency at the rate it was paid at: Sure As Ship states a declaration
        // in CAD or USD only, and refuses any other.
        $to_base = SureAsShip_API::order_to_base_factor($order);

        $commodities = [];
        foreach ($lines as $entry) {
            /** @var WC_Order_Item_Product $item */
            $item = $entry['item'];
            // Unit value: the price paid per unit (the API falls back to the product price).
            $unit_value = (int) $item->get_quantity() > 0 ? ((float) $item->get_subtotal() / (int) $item->get_quantity()) : 0.0;
            $unit_value = SureAsShip_API::to_base_amount($unit_value, $to_base ?? 1.0);
            $commodities[] = $entry['data'] instanceof WC_Product
                ? $this->api->build_commodity($entry['data'], $entry['quantity'], $unit_value, $from_country, (array) ($entry['typed'] ?? []))
                : $this->api->build_deleted_commodity($entry, $unit_value, $from_country);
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

        // Say which currency the commodity values are in (the base currency once restated,
        // else the order's), or the API reads them as the account's billing currency.
        $customs = [
            'currency' => $to_base !== null ? SureAsShip_API::base_currency() : strtoupper((string) $order->get_currency()),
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
     * packages book in a single create() call and are charged once. The shipment has
     * one tracking number and one label per parcel (SureAsShip_Parcel_Tracking; the API
     * joins the labels in one file); the per-piece dimensions are kept only for display.
     *
     * @return array|WP_Error
     */
    private function finalize_booking(WC_Order $order, array $rate_data, string $origin_id = '') {
        $carrier_name = $rate_data['courier_name'] ?? $this->get_carrier_display_name((string) ($rate_data['courier_code'] ?? ''));
        $service_name = $rate_data['service_name'] ?? '';

        // Nothing is booked on a guess (Jeff, 2026-11-30): every product's weight and size is
        // known, its own or typed in the dialog, or the parcels were typed.
        $entered = (array) ($rate_data['entered'] ?? []);
        $to_fill = $this->guessed_products($order);
        $parcels = SureAsShip_Item_Facts::api_parcels((array) ($entered['parcels'] ?? []));
        $missing = $parcels === [] ? SureAsShip_Item_Facts::still_missing($to_fill, (array) ($entered['facts'] ?? [])) : [];
        if ($missing !== []) {
            return new WP_Error('product_details_missing', SureAsShip_Box_Check::missing_sentence($missing), ['status' => 422]);
        }

        $shipment_data = $this->build_shipment_data($order, $rate_data, $origin_id);

        if (empty($shipment_data['items'])) {
            return new WP_Error('no_packages', __('No shippable items for this order.', 'sure-as-ship-for-woocommerce'));
        }
        $packed_key = (string) ($rate_data['packed_key'] ?? '');
        if ($packed_key !== '' && $packed_key !== self::packed_key($shipment_data['items'])) {
            return new WP_Error('facts_changed', __('A weight or size of this order’s items changed after these prices were shown, so nothing was booked. Check the parcels and the price, then book again.', 'sure-as-ship-for-woocommerce'), ['status' => 422]);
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
                // Typed in the Book dialog, not packed by Sure As Ship.
                'typed' => is_array($package) && !empty($package['typed']),
                // One of a product's own boxes: "“Sauna”, box 1 of 2", else ''.
                'own_box' => is_array($package) ? SureAsShip_Box_Check::own_box_label($package) : '',
            ];
        }
        $package_count = max(1, count($packed));
        $carrier_key = (string) ($rate_data['courier_code'] ?? $carrier_name);
        $tracking_url = SureAsShip_Parcel_Tracking::link($carrier_key, $tracking_number);
        // Every parcel's number; what is known of them when the answer did not say them all.
        $booked_numbers = SureAsShip_Parcel_Tracking::from_booking($response);
        $numbers = $booked_numbers ?? SureAsShip_Parcel_Tracking::clean([$tracking_number]);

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
        $order->update_meta_data(self::RATE_SOURCE_META, SureAsShip_API::rate_source($rate_data));
        $order->update_meta_data('_sureasship_booked_at', wc_format_datetime(new WC_DateTime()));
        $order->update_meta_data('_sureasship_package_count', (string) $package_count);
        $order->update_meta_data('_sureasship_shipment_id', $shipment_id);
        $order->update_meta_data('_sureasship_tracking_number', $tracking_number);
        $order->update_meta_data('_sureasship_tracking_url', $tracking_url);
        if ($booked_numbers !== null && $booked_numbers !== []) {
            $order->update_meta_data(SureAsShip_Parcel_Tracking::META, $booked_numbers);
        } else {
            $order->delete_meta_data(SureAsShip_Parcel_Tracking::META);
        }
        // Booked on a test key: a sandbox label whose number tracks nothing, so the shopper
        // is never sent it (hub R4-G100-1: the Shopify app emailed one to a real shopper).
        $test_key = $this->api->is_test_key();
        $order->update_meta_data(self::TEST_KEY_META, $test_key ? 'yes' : 'no');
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
            // The GST/HST inside that charge (hub 0648ee539), so the order screen can show it as
            // "pre-tax + tax". An API without it leaves none, never an earlier booking's.
            if (is_numeric($response['tax_cents'] ?? null)) {
                $order->update_meta_data('_sureasship_charged_tax_cents', (string) max(0, (int) $response['tax_cents']));
            } else {
                $order->delete_meta_data('_sureasship_charged_tax_cents');
            }
        }
        $pickup_fee_cents = max(0, (int) ($response['pickup_fee_cents'] ?? 0)) + max(0, (int) ($response['pickup_fee_tax_cents'] ?? 0));
        if ($pickup_fee_cents > 0) {
            $order->update_meta_data(self::PICKUP_FEE_META, (string) $pickup_fee_cents);
        } else {
            $order->delete_meta_data(self::PICKUP_FEE_META);
        }
        $credit_payment = self::credit_payment_from_response($response);
        if ($credit_payment !== null) {
            $order->update_meta_data(self::CREDIT_PAYMENT_META, $credit_payment);
        } else {
            $order->delete_meta_data(self::CREDIT_PAYMENT_META);
        }
        // What Sure As Ship says about this booking (e.g. US_REGULATED_GOODS), shown on
        // the order screen until the shipment is voided. Never a reason to refuse.
        // A parcel that went at a product's own size because it fits none of the ticked
        // boxes is said too, so a merchant learns it from the booking, not the carrier's bill
        // (an order note, below, like every booking warning).
        $packing_warnings = SureAsShip_Box_Check::unboxed_lines($packed);
        $warnings = array_merge(
            self::booking_warnings($response, $shipment_data['commodities'] ?? []),
            $packing_warnings,
            self::replay_warnings($response, $parcels, $packed)
        );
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
                /* translators: 1: package count, 2: carrier, 3: service, 4: tracking number, or "A and B" */
                _n(
                    'Shipment booked via Sure As Ship (%1$d package). Carrier: %2$s, Service: %3$s, Tracking: %4$s',
                    'Shipment booked via Sure As Ship (%1$d packages in one shipment). Carrier: %2$s, Service: %3$s, Tracking: %4$s',
                    $package_count,
                    'sure-as-ship-for-woocommerce'
                ),
                $package_count,
                $carrier_name,
                $service_name,
                $numbers !== [] ? SureAsShip_Parcel_Tracking::sentence($numbers) : '-'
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
            $pickup_cents = $pickup_fee_cents;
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

        // The customer's tracking email is the "Order shipped" email (2.0.22; before, a
        // customer note), switched on or off under WooCommerce > Settings > Emails. The
        // order notes say whether it went, so a merchant never has to guess.
        if ($numbers !== []) {
            $shipped_email = SureAsShip_WooCommerce::shipped_email();
            if ($test_key) {
                if ($shipped_email !== null && $shipped_email->is_enabled()) {
                    $order->add_order_note(_n(
                        'Booked with a test API key, so the customer was not sent this sandbox tracking number. It tracks nothing. Book with your live key to ship this order.',
                        'Booked with a test API key, so the customer was not sent these sandbox tracking numbers. They track nothing. Book with your live key to ship this order.',
                        count($numbers),
                        'sure-as-ship-for-woocommerce'
                    ));
                }
            } else {
                $outcome = $shipped_email !== null
                    ? $shipped_email->trigger_for($order, $tracking_url, SureAsShip_Parcel_Tracking::parcels($numbers, $carrier_key, $package_count))
                    : 'missing';
                $order->add_order_note(self::shipped_email_note($outcome, $numbers));
            }
        }

        foreach ($warnings as $warning) {
            $order->add_order_note($warning);
        }

        // The store insures such an order, but several typed parcels can't be.
        if (count($parcels) > 1 && ($rate_data['insure'] ?? null) !== false
            && SureAsShip_API::insured_value(self::with_typed($this->build_order_item_list($order), (array) ($entered['facts'] ?? [])), SureAsShip_API::order_to_base_factor($order), $rate_data['insure'] ?? null) !== null) {
            $order->add_order_note(__('Booked without insurance. Insurance needs one parcel: with several typed parcels, Sure As Ship can’t tell which items are in each.', 'sure-as-ship-for-woocommerce'));
        }

        // What was typed, kept with the products: the order is booked whatever happens here.
        if (!empty($rate_data['save_facts'])) {
            $kept = SureAsShip_Item_Facts::save($to_fill, (array) ($entered['facts'] ?? []));
            if ($kept['saved'] !== []) {
                $order->add_order_note(sprintf(
                    /* translators: %s: product names */
                    __('The weight and size entered in the Book dialog were saved on: %s.', 'sure-as-ship-for-woocommerce'),
                    '“' . implode('”, “', $kept['saved']) . '”'
                ));
                SureAsShip_Catalog_Export::queue_products($kept['ids']);
            }
            if ($kept['failed'] !== []) {
                $unsaved = sprintf(
                    /* translators: %s: product names */
                    __('The weight and size entered in the Book dialog could not be saved on: %s. Add them on the product’s Shipping tab.', 'sure-as-ship-for-woocommerce'),
                    '“' . implode('”, “', $kept['failed']) . '”'
                );
                $order->add_order_note($unsaved);
                $warnings[] = $unsaved;
            }
        }

        // What to do with the commercial invoice (hub CustomsInvoiceGuidance), as the hub words
        // it: FedEx without customs attestation needs paper, and when the booking claimed CUSMA
        // that paper is the invoice FedEx generated, which carries the claim. Null when there
        // is nothing to say (domestic, Canada Post, Purolator).
        $customs_note = trim((string) ($response['customs_documents_note'] ?? ''));
        if ($customs_note !== '') {
            $order->add_order_note($customs_note);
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
     * What a booking says when the parcels it booked are not the ones asked for: Sure As Ship had
     * already booked this order (a first try that timed out) and answered with that shipment, or
     * it booked other parcels than the ones typed. Each is named, so the merchant knows what the
     * label says.
     *
     * @param list<array{weight_lb: float, length_in: float, width_in: float, height_in: float}> $parcels The typed parcels, [] for none
     * @param array<int, mixed> $packed The answer's packages
     * @return list<string>
     */
    private static function replay_warnings(array $response, array $parcels, array $packed): array {
        $replayed = !empty($response['replayed']);
        $same = $parcels === [] || SureAsShip_Item_Facts::booked_as_typed($parcels, $packed);
        if ($packed === [] || (!$replayed && $same)) {
            return [];
        }
        $booked = implode('; ', SureAsShip_Box_Check::parcel_lines($packed));
        if ($replayed) {
            /* translators: %s: the parcels that were booked, e.g. "Parcel 1: 12 × 8 × 6 in, 2 lb" */
            return [sprintf(__('Sure As Ship had already booked this order, so nothing new was booked. The label is for: %s. If that is not what you are shipping, void this shipment and book it again.', 'sure-as-ship-for-woocommerce'), $booked)];
        }
        /* translators: %s: the parcels that were booked, e.g. "Parcel 1: 12 × 8 × 6 in, 2 lb" */
        return [sprintf(__('Sure As Ship did not book the parcels you entered. The label is for: %s. If that is not what you are shipping, void this shipment and book it again.', 'sure-as-ship-for-woocommerce'), $booked)];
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
            $credit = array_fill_keys(self::VOID_CREDIT_FIELDS, 0);
            $credit_currency = '';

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
                    foreach (self::VOID_CREDIT_FIELDS as $field) {
                        $credit[$field] += max(0, (int) ($response[$field] ?? 0));
                    }
                    if ($credit_currency === '' && !empty($response['currency'])) {
                        $credit_currency = strtoupper((string) $response['currency']);
                    }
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
                self::clear_cancelled_label($order);
                foreach (['_sureasship_shipments', '_sureasship_shipment_id', '_sureasship_tracking_number', SureAsShip_Parcel_Tracking::META, '_sureasship_label_url', '_sureasship_tracking_url', '_sureasship_booked_at', '_sureasship_package_count', '_sureasship_charged_cents', '_sureasship_charged_tax_cents', '_sureasship_charged_currency', '_sureasship_customs_docs', '_sureasship_international', self::PICKUP_WINDOW_META, self::BOOKING_WARNINGS_META, self::CREDIT_PAYMENT_META, self::TEST_KEY_META, self::PICKUP_FEE_META, self::RATE_SOURCE_META] as $key) {
                    $order->delete_meta_data($key);
                }
            } else {
                $order->update_meta_data('_sureasship_shipments', $remaining);
                $order->update_meta_data('_sureasship_shipment_id', (string) $remaining[0]['shipment_id']);
            }
            $order->save();

            // What the cancel put back on the account, and why it is short of the charge.
            $credit_sentence = self::credit_sentence($credit, $credit_currency);
            $order->add_order_note(
                ($voided_count === 1
                    ? __('Shipment voided via Sure As Ship.', 'sure-as-ship-for-woocommerce')
                    /* translators: %d: number of shipments voided */
                    : sprintf(__('%d shipments voided via Sure As Ship.', 'sure-as-ship-for-woocommerce'), $voided_count))
                . $credit_sentence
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
                'credit_sentence' => $credit_sentence,
            ];
        } finally {
            $this->release_lock($order);
        }
    }

    /**
     * Whether the API refused a booking because its price went up since it was shown
     * (409 PRICE_CHANGED; nothing was booked or charged).
     */
    public static function is_price_changed(WP_Error $error): bool {
        $data = $error->get_error_data();
        return is_array($data) && ($data['code'] ?? '') === 'PRICE_CHANGED';
    }

    /**
     * Whether the API refused with a final 409 (FINAL_CONFLICT_CODES): booked at the carrier,
     * not paid or not confirmed, or maybe booked, and only Sure As Ship can settle it.
     */
    public static function is_final_conflict(WP_Error $error): bool {
        $data = $error->get_error_data();
        return is_array($data) && (int) ($data['status'] ?? 0) === 409
            && in_array((string) ($data['code'] ?? ''), self::FINAL_CONFLICT_CODES, true);
    }

    /**
     * The order note for a final 409: the API's sentence as-is (the label is booked, so never
     * "booking failed"), and the Sure As Ship shipment number, for support, when it gave one.
     */
    public static function final_conflict_note(WP_Error $error): string {
        $data = $error->get_error_data();
        $response = is_array($data) && is_array($data['response'] ?? null) ? $data['response'] : [];
        $details = is_array($response['details'] ?? null) ? $response['details'] : [];
        $shipment_id = is_scalar($details['shipment_id'] ?? null) ? trim((string) $details['shipment_id']) : '';
        /* translators: %s: what Sure As Ship said happened, word for word */
        $note = sprintf(__('Sure As Ship: %s', 'sure-as-ship-for-woocommerce'), $error->get_error_message());
        if ($shipment_id !== '') {
            /* translators: %s: Sure As Ship shipment number */
            $note .= ' ' . sprintf(__('Sure As Ship shipment: %s.', 'sure-as-ship-for-woocommerce'), $shipment_id);
        }
        return $note;
    }

    /**
     * The sentence a cancel adds about money put back on the account, in the hub's words
     * (ShipmentVoidService::creditSentence, which the web and the Shopify app show): a new
     * cancellation credit and why it is short of the charge, and account credit that had
     * paid for the shipment. Leading space and closing full stop, or '' when neither.
     *
     * @param array<string, int> $cents The void answer's VOID_CREDIT_FIELDS (summed over packages)
     * @param string $currency The account's billing currency (credits are minted in it)
     */
    public static function credit_sentence(array $cents, string $currency): string {
        $money = static fn(int $amount) => SureAsShip_API::format_money_text($amount, $currency);
        $issued = (int) ($cents['credit_issued_cents'] ?? 0);
        $restored = (int) ($cents['credit_restored_cents'] ?? 0);
        $statement_kept = (int) ($cents['statement_kept_cents'] ?? 0);

        $parts = [];
        if ($issued <= 0 && $statement_kept > 0) {
            /* translators: %s: amount its weekly statement paid */
            $parts[] = sprintf(__('No credit issued: the %s its weekly statement paid for it was already given back (refunded to your card or credited)', 'sure-as-ship-for-woocommerce'), $money($statement_kept));
        }
        if ($issued > 0) {
            $why = [];
            $reasons = [
                /* translators: %s: amount */
                'card_fee_withheld_cents' => __('card processing fee of %s not refunded', 'sure-as-ship-for-woocommerce'),
                /* translators: %s: amount */
                'adjustments_kept_cents' => __('%s of courier adjustments for earlier shipments stays paid', 'sure-as-ship-for-woocommerce'),
                /* translators: %s: amount */
                'pickup_credited_cents' => __('%s already credited for its cancelled pickup', 'sure-as-ship-for-woocommerce'),
                /* translators: %s: amount */
                'already_credited_cents' => __('%s already credited for this shipment', 'sure-as-ship-for-woocommerce'),
                /* translators: %s: amount */
                'pickup_fee_kept_cents' => __('pickup fee of %s kept while the pickup stays booked', 'sure-as-ship-for-woocommerce'),
                /* translators: %s: amount */
                'statement_kept_cents' => __('%s of what its weekly statement paid was already given back (refunded to your card or credited)', 'sure-as-ship-for-woocommerce'),
            ];
            foreach ($reasons as $field => $words) {
                $amount = (int) ($cents[$field] ?? 0);
                if ($amount > 0) {
                    $why[] = sprintf($words, $money($amount));
                }
            }
            /* translators: %s: credit amount */
            $parts[] = sprintf(__('%s credit issued', 'sure-as-ship-for-woocommerce'), $money($issued))
                . ($why !== [] ? ' (' . implode('; ', $why) . ')' : '');
        }
        if ($restored > 0) {
            /* translators: %s: amount of account credit given back */
            $parts[] = sprintf(__('%s previously-used credit restored', 'sure-as-ship-for-woocommerce'), $money($restored));
        }
        return $parts === [] ? '' : ' ' . implode(' ' . __('and', 'sure-as-ship-for-woocommerce') . ' ', $parts) . '.';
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
     * With a product's weight or size unknown and no parcels typed, no prices: the answer says
     * what to enter (needs_facts) and Sure As Ship is not asked, so no price is ever shown for
     * a guessed parcel.
     *
     * @param array $entered What the dialog typed (read_entered); [] nothing
     * @return array|WP_Error
     */
    public function get_quote_for_order(WC_Order $order, string $origin_id = '', ?bool $insure = null, ?bool $signature = null, array $entered = []) {
        // Raw items + packing config — the server packs (same code as checkout + the
        // booking), so this re-quote matches both. Insured as the Book dialog's box says, else
        // as the store chose (SureAsShip_API::insurance_request), as the booking will be.
        $lines = $this->build_order_item_list($order);
        if ($lines === []) {
            return new WP_Error('no_packages', __('No shippable items in order.', 'sure-as-ship-for-woocommerce'));
        }
        $facts = (array) ($entered['facts'] ?? []);
        $parcels = SureAsShip_Item_Facts::api_parcels((array) ($entered['parcels'] ?? []));
        $to_fill = SureAsShip_Item_Facts::to_fill($lines);
        $lines = self::with_typed($lines, $facts);
        $fields = SureAsShip_Item_Facts::fields($to_fill);
        $units = (int) array_sum(array_column($lines, 'quantity'));
        $missing = $parcels === [] ? SureAsShip_Item_Facts::still_missing($to_fill, $facts) : [];
        if ($missing !== []) {
            return [
                'needs_facts' => true,
                'needs_text' => SureAsShip_Box_Check::missing_sentence($missing),
                'items_to_fill' => $fields,
                'rates' => [],
                'selected_key' => '',
                'packing_warnings' => [],
                'parcels' => [],
                'for_this_shipment' => null,
                /* translators: %d: number of items */
                'package_summary' => sprintf(_n('%d item', '%d items', $units, 'sure-as-ship-for-woocommerce'), $units),
            ];
        }

        $to_base = SureAsShip_API::order_to_base_factor($order);
        $insurance = $this->api->insurance_request($lines, $to_base, $insure, $parcels !== []);
        $items = $insurance['items'];

        $from = $this->build_from_address($origin_id);
        $to = $this->build_to_address($order);

        // Company, residential and the delivery street MUST match what the booking
        // sends, or the re-quote and the charge classify the addresses differently
        // (UPS prices on its own reading of the street).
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
            ] + SureAsShip_API::street_fields($to),
            'items' => $items,
            'packing' => $this->api->build_packing_config(),
            'options' => $this->build_accessorial_options($signature) + $insurance['options'],
            // Both lines when the account has its own Canada Post account (as at checkout).
            'rate_sources' => true,
        ] + $insurance['fields'] + ($parcels !== [] ? ['parcels' => $parcels] : []);

        // Same carriers as checkout: the dialog offered services from carriers the
        // merchant had switched off (2026-09-13 QA). A zone can choose its own, so they
        // are the carriers of the zone the order was quoted in (a shopper's FedEx pick in
        // a zone that alone has FedEx must still be listed and bookable).
        $carriers = $this->checkout_method_for($order)->get_enabled_carriers();
        if (!empty($carriers)) {
            $request_data['carriers'] = $carriers;
        }

        // Cross-border: the order's customs lines, so the quote includes the prepaid US
        // duties the booking will charge (without them the dialog under-stated the price).
        if (strtoupper((string) $from['country']) !== strtoupper((string) ($to['country'] ?: 'CA'))) {
            $customs = $this->build_customs($order, strtoupper((string) $from['country']), $lines);
            if (!empty($customs['commodities'])) {
                $request_data['commodities'] = $customs['commodities'];
                $request_data['customs'] = ['currency' => $customs['customs']['currency']];
            }
        }

        $response = $this->api->request('POST', '/rates', $request_data);

        // The order as packed is over every carrier's limits: the merchant may have packed it
        // otherwise, so the dialog still takes the parcels.
        if (is_wp_error($response) && $parcels === []
            && (SureAsShip_Shipping_Method::is_over_carrier_limits($response) || strpos(self::error_field($response), 'packages.') === 0)) {
            return new WP_Error('parcels_too_large', self::too_large_sentence($response), $response->get_error_data());
        }

        if (is_wp_error($response)) {
            // A refusal Sure As Ship wrote for the merchant is shown as it is, as the Shopify app's
            // dialog shows it, without "Sure As Ship API error (422):" in front.
            $data = $response->get_error_data();
            $said = is_array($data) && is_string($data['message'] ?? null) ? trim($data['message']) : '';
            return $said !== '' && in_array((int) ($data['status'] ?? 0), [402, 403, 422], true)
                ? new WP_Error($response->get_error_code(), $said, $data)
                : $response;
        }

        $rates = is_array($response['rates'] ?? null) ? $response['rates'] : [];

        // A Sure As Ship that does not know typed parcels packs the order itself: its prices are
        // for other parcels, so none are shown and nothing can be booked from them.
        if ($parcels !== []) {
            $taken = array_filter((array) ($response['packages'] ?? []), static fn($package) => is_array($package) && !empty($package['typed']));
            if (count($taken) !== count($parcels)) {
                return new WP_Error('parcels_not_used', __('Sure As Ship didn’t use the parcels you entered, so it can’t price them. Nothing was booked. Please try again later.', 'sure-as-ship-for-woocommerce'));
            }
        }

        if (empty($rates)) {
            return new WP_Error('no_rates', __('No shipping rates available for this destination.', 'sure-as-ship-for-woocommerce'));
        }
        SureAsShip_API::remember_account_currency($rates);

        // As at checkout: a service whose U.S. duty cannot be prepaid would only be refused.
        $rates = array_filter($rates, static fn($rate) => !SureAsShip_Shipping_Method::is_us_ddp_unavailable((array) $rate));
        if (empty($rates)) {
            return new WP_Error('us_ddp_unavailable', __('U.S. duties cannot be prepaid on this order: an item falls under a U.S. anti-dumping or countervailing duty order, or an import quota. U.S. customs requires a formal entry for these goods, so they cannot go by Canada Post or with duties prepaid. Ship it by FedEx, Purolator or UPS with duties paid by the recipient (who pays duties and taxes is set in your Sure As Ship company settings), or leave the item out.', 'sure-as-ship-for-woocommerce'));
        }

        $formatted_rates = [];
        foreach ($rates as $rate) {
            $carrier_code = strtolower((string) ($rate['carrier'] ?? 'canadapost'));
            $price_cents = (int) ($rate['price_cents'] ?? 0);
            $price = $price_cents / 100;
            // The tax in that price, as the API states it (0 from older APIs).
            $tax_cents = is_numeric($rate['tax_cents'] ?? null) ? max(0, (int) $rate['tax_cents']) : 0;
            // What the merchant pays, in the account's billing currency — which can
            // differ from the store's (this screen has no checkout currency guard).
            $currency = strtoupper((string) ($rate['currency'] ?? ''));

            $rate_source = SureAsShip_API::rate_source((array) $rate);
            $formatted_rates[] = [
                // Carrier, service and source: our line and the merchant's own can share a service.
                'key' => self::rate_key($carrier_code, (string) ($rate['service'] ?? ''), $rate_source),
                'courier_code' => $carrier_code,
                'courier_name' => (string) ($rate['carrier_name'] ?? $this->get_carrier_display_name($carrier_code)),
                'service_code' => (string) ($rate['service'] ?? ''),
                'service_name' => (string) ($rate['name'] ?? ''),
                'rate_source' => $rate_source,
                'source_text' => '',
                'price' => $price,
                // Plain text: the admin script inserts it with .text(), never as HTML.
                'currency' => $currency,
                'price_text' => self::price_with_tax_text($price_cents, $tax_cents, $currency),
                'delivery_text' => SureAsShip_Shipping_Method::delivery_estimate_label($rate),
                // What auto-book and the dialog's preselection read.
                'price_cents' => $price_cents,
                'tracked' => ($rate['tracked'] ?? true) !== false,
                'recipient_phone_required' => !empty($rate['recipient_phone_required']),
                // Said beside the service, in the Shopify app's Book dialog words (hub
                // ShopifyOrderRates::NEEDS_PHONE_REASON): booking it would be refused.
                'phone_text' => !empty($rate['recipient_phone_required']) && self::recipient_phone($order) === ''
                    ? __('Needs the customer’s phone number, and this order has none.', 'sure-as-ship-for-woocommerce')
                    : '',
                'duty_status' => (string) ($rate['duty_status'] ?? ''),
                // What duty is inside the price, or that none could be estimated.
                'duty_text' => self::duty_text((array) $rate, $currency),
                'service_fee_text' => self::service_fee_text((array) $rate, $currency),
                'transit_days' => isset($rate['transit_days']) && is_numeric($rate['transit_days']) ? (int) $rate['transit_days'] : null,
            ];
        }

        usort($formatted_rates, static function ($a, $b) {
            return $a['price'] <=> $b['price'];
        });

        // The dialog opens on the service the customer picked at checkout, else the one
        // auto-book would take (as the Shopify app's Book dialog does).
        // Our line and the merchant's own both listed: say whose account each is on, in the
        // website's words, as the Shopify app's Book dialog does.
        $sources = array_column($formatted_rates, 'rate_source');
        if (in_array('SAS', $sources, true) && in_array('BYOC', $sources, true)) {
            foreach ($formatted_rates as &$rate) {
                $rate['source_text'] = self::rate_source_text($rate['rate_source']);
            }
            unset($rate);
        }

        $chosen = $this->get_order_rate_data($order);
        $picked = $chosen ? self::customer_choice($formatted_rates, $chosen) : null;
        $cheapest = self::cheapest_tracked_rate($this->offered_rates($order, $formatted_rates), self::recipient_phone($order) !== '');
        $selected = $picked ?? $cheapest;
        // What sets a service apart, in the Shopify app's Book dialog words.
        foreach ($formatted_rates as &$rate) {
            $rate['about_text'] = self::about_text($rate['key'] === ($picked['key'] ?? null), $rate['key'] === ($cheapest['key'] ?? null), $rate['tracked']);
        }
        unset($rate);

        // What the parcels Sure As Ship rated weigh (the items' weights for one that does not say
        // them): a product in its own boxes weighs what its boxes do, not its own weight.
        $total_weight = (float) array_sum(array_map(static fn($pkg) => is_array($pkg) ? (float) ($pkg['weight_lb'] ?? 0) : 0.0, (array) ($response['packages'] ?? [])));
        if ($total_weight <= 0) {
            $total_weight = (float) array_sum(array_map(static fn($pkg) => (float) ($pkg['weight_lb'] ?? 0), $items));
        }

        // The server packs items into boxes; this summary reports the item (unit)
        // count + total weight, and `parcels` the parcels Sure As Ship packed for the quote.
        return [
            'needs_facts' => false,
            'items_to_fill' => $fields,
            // What these prices are for: a weight or size that changes before Book is refused.
            'packed_key' => self::packed_key($items),
            'rates' => $formatted_rates,
            'selected_key' => $selected ? $selected['key'] : '',
            // A product that fits none of the ticked boxes (from the packages Sure As Ship
            // rated), or typed parcels that can't hold what is in them, said before anything
            // is booked. Plain text, inserted with .text().
            'packing_warnings' => array_merge(SureAsShip_Item_Facts::parcel_warnings($lines, $parcels), SureAsShip_Box_Check::unboxed_lines($response['packages'] ?? [])),
            // The same parcels in the store's units, to start from when they are corrected.
            'parcel_values' => SureAsShip_Box_Check::parcel_values($response['packages'] ?? []),
            // The parcels as they would be booked, one line each: the box, its size and weight.
            'parcels' => SureAsShip_Box_Check::parcel_lines($response['packages'] ?? []),
            // "For this shipment": the two boxes, as this quote was asked (the store's settings
            // until the merchant changes them), and why a carrier is left out for the value.
            'for_this_shipment' => $this->for_this_shipment($lines, $to_base, $insurance['insured'] !== null && count($parcels) < 2, $signature ?? $this->signature_by_default(), $response, count($parcels) > 1 && $insurance['insured'] !== null),
            'package_summary' => sprintf(
                /* translators: 1: number of items, 2: total weight in pounds */
                _n('%1$d item, %2$.2f lb', '%1$d items, %2$.2f lb', $units, 'sure-as-ship-for-woocommerce'),
                $units,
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
            return self::describe_return_error($response);
        }

        $return_data = is_array($response['return'] ?? null) ? $response['return'] : [];

        if (empty($return_data['id'])) {
            return new WP_Error('return_failed', __('Failed to create return label.', 'sure-as-ship-for-woocommerce'));
        }

        $this->store_return($order, $shipment_id, 'label', $return_data);

        $order->add_order_note(sprintf(
            /* translators: 1: RMA number, 2: tracking number, or "A and B" */
            __('Return label created via Sure As Ship. RMA: %1$s, Tracking: %2$s', 'sure-as-ship-for-woocommerce'),
            $return_data['rma_number'] ?? '-',
            SureAsShip_Parcel_Tracking::sentence(self::return_numbers($return_data)) ?: '-'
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
            return self::describe_return_error($response);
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
     * A refused return in the merchant's words. Every refusal (4xx) carries a sentence the
     * API wrote for the merchant: a billing refusal (402, such as a prepaid card on file), a
     * shipment that is not booked (422 NOT_BOOKED), a lane a test key cannot book, the
     * new-account limit (hub 2026-10-30). A final 409 (booked, not paid or not confirmed)
     * is shown as-is, since the return does exist, and so is a shipment booked with the
     * other kind of key (ENVIRONMENT_MISMATCH), whose sentence says which key to use.
     */
    private static function describe_return_error(WP_Error $error, ?string $format = null): WP_Error {
        $data = $error->get_error_data();
        $said = is_array($data) && is_string($data['message'] ?? null) ? $data['message'] : '';
        $status = (int) (is_array($data) ? ($data['status'] ?? 0) : 0);
        if ($said === '' || $status < 400 || $status >= 500) {
            return $error;
        }
        if (self::is_final_conflict($error) || SureAsShip_API::environment_mismatch_message($error) !== '') {
            return new WP_Error('return_failed', $said, $data);
        }
        /* translators: %s: the reason Sure As Ship gave */
        $format = $format ?? __('Sure As Ship could not create this return. %s', 'sure-as-ship-for-woocommerce');
        return new WP_Error('return_failed', sprintf($format, self::as_sentence($said)), $data);
    }

    /** The order's returns, as stored by store_return(). @return array<int, array<string, mixed>> */
    public function get_returns(WC_Order $order): array {
        $returns = $order->get_meta('_sureasship_returns');
        return is_array($returns) ? array_values(array_filter($returns, 'is_array')) : [];
    }

    /**
     * Void a return (the Shopify app's "Cancel this return"): its label or QR code stops
     * working, and Sure As Ship says what money comes back. One voided elsewhere since (on
     * the website) is marked voided here too.
     *
     * @return array{message: string, carrier_unconfirmed: bool}|WP_Error
     */
    public function void_return(WC_Order $order, string $return_id) {
        $known = array_filter($this->get_returns($order), static fn($r) => (string) ($r['return_id'] ?? '') === $return_id);
        if ($return_id === '' || $known === []) {
            return new WP_Error('return_not_found', __('Return not found for this order.', 'sure-as-ship-for-woocommerce'));
        }
        $rma = trim((string) (reset($known)['rma_number'] ?? '')) ?: $return_id;
        if (!$this->acquire_lock($order)) {
            return new WP_Error('void_in_progress', __('Another request is already changing this shipment. Reload the page.', 'sure-as-ship-for-woocommerce'));
        }

        try {
            $response = $this->api->void_return($return_id);
            if (is_wp_error($response)) {
                $data = $response->get_error_data();
                if (is_array($data) && ($data['code'] ?? '') === 'INVALID_STATUS' && $this->return_is_voided($return_id)) {
                    $this->mark_return_voided($order, $return_id);
                    /* translators: %s: the return's RMA number */
                    return ['message' => sprintf(__('Return %s was already voided.', 'sure-as-ship-for-woocommerce'), $rma), 'carrier_unconfirmed' => false];
                }
                return self::describe_return_error(
                    $response,
                    /* translators: %s: the reason Sure As Ship gave */
                    __('Sure As Ship could not void this return. %s', 'sure-as-ship-for-woocommerce')
                );
            }

            $this->mark_return_voided($order, $return_id);
            $credit = array_fill_keys(self::VOID_CREDIT_FIELDS, 0);
            foreach (self::VOID_CREDIT_FIELDS as $field) {
                $credit[$field] = max(0, (int) ($response[$field] ?? 0));
            }
            $credit_sentence = self::credit_sentence($credit, strtoupper((string) ($response['currency'] ?? '')));
            // The carrier has not confirmed: the label may still be live, said in the API's words.
            $unconfirmed = self::void_unconfirmed($response);
            $warning = $unconfirmed
                ? (trim((string) ($response['message'] ?? '')) ?: __("Cancelled in Sure As Ship, but the carrier hasn't confirmed the cancellation, so the label may still be live. Don't use it.", 'sure-as-ship-for-woocommerce'))
                : '';
            /* translators: %s: the return's RMA number */
            $message = sprintf(__('Return %s voided via Sure As Ship.', 'sure-as-ship-for-woocommerce'), $rma) . $credit_sentence;
            $order->add_order_note($message);
            if ($warning !== '') {
                $order->add_order_note($warning);
            }
            return ['message' => $warning !== '' ? $warning . $credit_sentence : $message, 'carrier_unconfirmed' => $unconfirmed];
        } finally {
            $this->release_lock($order);
        }
    }

    /** Whether Sure As Ship already has a return as voided. */
    private function return_is_voided(string $return_id): bool {
        $response = $this->api->get_return($return_id);
        $return = !is_wp_error($response) && is_array($response['return'] ?? null) ? $response['return'] : [];
        return ($return['status'] ?? '') === 'voided';
    }

    private function mark_return_voided(WC_Order $order, string $return_id): void {
        $returns = $this->get_returns($order);
        foreach ($returns as &$return) {
            if ((string) ($return['return_id'] ?? '') === $return_id) {
                $return['status'] = 'voided';
            }
        }
        unset($return);
        $order->update_meta_data('_sureasship_returns', $returns);
        $order->save();
    }

    /**
     * A return's tracking numbers, its own first: a return of several parcels has one each.
     * The API's list, else the one number it always sent (a return made before 2.0.32 too).
     *
     * @param array $return The API's return, or the order's record of one
     * @return list<string>
     */
    public static function return_numbers(array $return): array {
        return SureAsShip_Parcel_Tracking::clean($return['tracking_numbers'] ?? []) ?: SureAsShip_Parcel_Tracking::clean([$return['tracking_number'] ?? '']);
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
            'tracking_numbers' => self::return_numbers($return_data),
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
