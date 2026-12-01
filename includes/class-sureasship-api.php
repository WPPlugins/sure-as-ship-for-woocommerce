<?php
/**
 * SureAsShip API Client
 *
 * Handles all communication with the SureAsShip E-Commerce API
 * Uses API key authentication (Bearer token)
 *
 * @package SureAsShip_WooCommerce
 */

defined('ABSPATH') || exit;

class SureAsShip_API {

    /**
     * Production API URL (hardcoded - end users always use production)
     */
    private const PRODUCTION_API_URL = 'https://sureasship.com/api/ecommerce/v1';

    /**
     * Option holding the account's billing currency, as last reported by a rate
     * response. Booking and return responses do not carry one, and the billing
     * currency is fixed per account, so amounts on the order screen use this.
     */
    public const ACCOUNT_CURRENCY_OPTION = 'sureasship_account_currency';

    /** Product meta: the manufacturer's part or model number EU customs asks for (Shipping tab). */
    public const PART_NUMBER_META = '_sureasship_part_number';

    /** The longest part number Sure As Ship keeps (manufacturer_part_number). */
    public const PART_NUMBER_MAX = 64;

    /**
     * Product meta: the boxes a product always ships in, its own (2026-11-24, Relaxacare's
     * sauna, 315 lb in 2 boxes). A list of ['length','width','height','weight'] in the store's
     * units, as the product's own weight and size are. Each unit sold ships as exactly these
     * parcels, never packed into the store's boxes or with other items (store API
     * items[].own_boxes). A variation with none of its own takes its parent's.
     */
    public const OWN_BOXES_META = '_sureasship_own_boxes';

    /** The most boxes a product may ship in (the store API's limit). */
    public const OWN_BOXES_MAX = 10;

    /**
     * The API's code for a shipment booked with the other kind of key: a test key reading or
     * changing a live shipment, or a live key a test one (403). Its sentence says which key
     * booked it and what to do, so it is always shown as is (Jeff, 2026-10-31).
     */
    public const ENVIRONMENT_MISMATCH = 'ENVIRONMENT_MISMATCH';

    /**
     * Why the API withholds a label, QR code or customs document (hub ShipmentAccess::
     * labelWithheld, review 5): a suspended or paused account (403 ACCOUNT_SUSPENDED, the
     * website's sentence), a cancelled shipment or return (410 LABEL_VOIDED), or one booked
     * and not paid for (409 PAYMENT_INCOMPLETE). Each sentence says what happened and what
     * to do, so a download shows it as is, never only the HTTP status.
     */
    private const DOCUMENT_WITHHELD = [self::ENVIRONMENT_MISMATCH, 'ACCOUNT_SUSPENDED', 'LABEL_VOIDED', 'PAYMENT_INCOMPLETE'];

    /**
     * API base URL (E-Commerce API)
     */
    private $api_url;

    /**
     * API key (sas_live_xxx or sas_test_xxx)
     */
    private $api_key;

    /**
     * Test mode
     */
    private $test_mode;

    /**
     * Constructor
     */
    public function __construct() {
        $this->load_settings();
    }

    /**
     * Load settings from WooCommerce
     */
    private function load_settings() {
        $settings = get_option('woocommerce_sureasship_settings', []);

        // API URL is hardcoded for production use
        // Developers can override via filter: add_filter('sureasship_api_url', fn() => 'http://sureasship.test/api/ecommerce/v1');
        $this->api_url = apply_filters('sureasship_api_url', self::PRODUCTION_API_URL);
        $this->api_key = $settings['api_key'] ?? '';
        $this->test_mode = ($settings['test_mode'] ?? 'no') === 'yes';
    }

    /**
     * Use a different API key for this client (e.g. to test a key the merchant has
     * typed but not saved yet).
     */
    public function set_api_key(string $api_key): void {
        $this->api_key = trim($api_key);
    }

    /**
     * Whether a string is a well-formed Sure As Ship API key.
     */
    public static function is_valid_key_format(string $api_key): bool {
        return (bool) preg_match('/^sas_(live|test)_[a-f0-9]{32}$/', $api_key);
    }

    /**
     * Whether a failed call's HTTP status means "try again later" rather than a refusal:
     * no answer (0), a server error (5xx), or 429 RATE_LIMIT_EXCEEDED (a key's per-minute
     * budget, or an IP that sent too many wrong keys; either clears within the minute).
     */
    public static function is_temporary_failure(int $status): bool {
        return $status === 0 || $status === 429 || $status >= 500;
    }

    /**
     * Whether the configured key is a test (sandbox) key.
     */
    public function is_test_key(): bool {
        return strpos($this->api_key, 'sas_test_') === 0;
    }

    /**
     * Short fingerprint of the configured key, for cache keys (never the key itself).
     */
    public function key_fingerprint(): string {
        return substr(md5($this->api_key), 0, 10);
    }

    /**
     * Check if API is configured
     */
    public function is_configured(): bool {
        // API key must start with sas_live_ or sas_test_
        return self::is_valid_key_format($this->api_key);
    }

    /**
     * Make API request
     *
     * @param string $method HTTP method
     * @param string $endpoint API endpoint
     * @param array $data Request data
     * @param int $timeout Seconds before giving up. Checkout rating passes a short
     *                     one so a slow API never stalls the shopper's checkout.
     * @return array|WP_Error
     */
    public function request(string $method, string $endpoint, array $data = [], int $timeout = 30) {
        $url = $this->api_url . $endpoint;

        // Production Apache on sureasship.com enforces OWASP CRS rule 911100
        // (REQUEST-METHOD-ENFORCEMENT), which blocks every HTTP method that
        // is not GET, HEAD, POST, or OPTIONS. A bare PUT, PATCH, or DELETE
        // gets rewritten to the public 404 page before it ever reaches the
        // API's PHP handler, so any merchant that triggers void_return (or
        // any future PUT/PATCH call) would see a cryptic "Unknown API error"
        // even though the plugin and API are both correct.
        //
        // The fix is to tunnel the original method through a POST with an
        // X-HTTP-Method-Override header. The /api/ecommerce/v1 entrypoint
        // already unpacks that header back into $_SERVER['REQUEST_METHOD']
        // before routing, so the API controllers still see a normal DELETE
        // and nothing above this layer needs to change.
        $wireMethod = $method;
        $overrideHeader = null;
        if (in_array($method, ['PUT', 'PATCH', 'DELETE'], true)) {
            $wireMethod    = 'POST';
            $overrideHeader = $method;
        }

        $args = [
            'method' => $wireMethod,
            'timeout' => $timeout,
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'Authorization' => 'Bearer ' . $this->api_key,
                'User-Agent' => 'SureAsShip-WooCommerce/' . SUREASSHIP_VERSION,
            ],
        ];

        if ($overrideHeader !== null) {
            $args['headers']['X-HTTP-Method-Override'] = $overrideHeader;
        }

        // Add body for POST/PUT/PATCH. We key off the original $method so
        // that tunneled PUT/PATCH requests still send their JSON payload,
        // and we include DELETE too because the API treats a tunneled
        // DELETE the same as a bare DELETE - no body is needed today, but
        // future DELETE endpoints might take one.
        if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE']) && !empty($data)) {
            $args['body'] = wp_json_encode($data);
        }

        // Add query params for GET
        if ($method === 'GET' && !empty($data)) {
            $url = add_query_arg($data, $url);
        }

        // Log request in test mode (addresses, names, phones and emails redacted)
        if ($this->test_mode) {
            $this->log('API Request', [
                'method' => $method,
                'url' => $url,
                'data' => self::redact($data),
            ]);
        }

        // Make request
        $response = wp_remote_request($url, $args);

        if (is_wp_error($response)) {
            $this->log('API Error', $response->get_error_message(), 'error');
            return $response;
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $decoded = json_decode($body, true);

        // Log response in test mode
        if ($this->test_mode) {
            $this->log('API Response', [
                'status' => $status_code,
                'body' => is_array($decoded) ? self::redact($decoded) : substr((string) $body, 0, 500),
            ]);
        }

        // Handle errors
        if ($status_code >= 400) {
            [$error_message, $error_code] = self::error_parts($decoded);
            $error_message = $error_message !== null ? self::name_refs($error_message) : __('Unknown API error', 'sure-as-ship-for-woocommerce');

            return new WP_Error(
                'api_error',
                $error_code === self::ENVIRONMENT_MISMATCH
                    ? $error_message
                    /* translators: 1: HTTP status code, 2: error message from the Sure As Ship API */
                    : sprintf(__('Sure As Ship API error (%1$d): %2$s', 'sure-as-ship-for-woocommerce'), $status_code, $error_message),
                // 'message' is the API's own words, without our prefix, for text shown to the merchant as-is.
                ['status' => $status_code, 'response' => $decoded, 'code' => $error_code, 'message' => $error_message]
            );
        }

        // A 2xx that is not JSON is never a real API answer — typically a firewall or
        // proxy page. Treating it as success would record a booking that never happened.
        if (!is_array($decoded)) {
            $this->log('API Error', 'Non-JSON response (HTTP ' . $status_code . ')', 'error');
            return new WP_Error(
                'api_invalid_response',
                __('The Sure As Ship API returned an unexpected response. Please try again.', 'sure-as-ship-for-woocommerce'),
                ['status' => $status_code]
            );
        }

        return $decoded;
    }

    /**
     * Fetch a binary document (label PDF, QR image, customs document) with the API
     * key. Browsers cannot send the key, so the admin downloads through the plugin.
     *
     * @param string $endpoint Path under the API base, or an absolute URL on the API host.
     * @return array{body: string, content_type: string}|WP_Error
     */
    public function download(string $endpoint) {
        if (!$this->is_configured()) {
            return new WP_Error('not_configured', __('API key not configured.', 'sure-as-ship-for-woocommerce'));
        }

        $url = $this->resolve_api_url($endpoint);
        if ($url === null) {
            return new WP_Error('bad_url', __('Invalid document address.', 'sure-as-ship-for-woocommerce'));
        }

        $response = wp_remote_get($url, [
            'timeout' => 30,
            'headers' => [
                'Authorization' => 'Bearer ' . $this->api_key,
                'User-Agent' => 'SureAsShip-WooCommerce/' . SUREASSHIP_VERSION,
            ],
        ]);

        if (is_wp_error($response)) {
            return $response;
        }

        $status = wp_remote_retrieve_response_code($response);
        if ($status !== 200) {
            // A refusal is JSON. A shipment booked with the other kind of key, or a document
            // withheld (account suspended, label voided, booking unpaid), says so in words the
            // merchant can act on; anything else keeps the status.
            [$said, $code] = self::error_parts(json_decode((string) wp_remote_retrieve_body($response), true));
            if (in_array($code, self::DOCUMENT_WITHHELD, true) && $said !== null && trim($said) !== '') {
                return new WP_Error('api_error', $said, ['status' => $status, 'code' => $code, 'message' => $said]);
            }
            return new WP_Error(
                'download_failed',
                /* translators: %d: HTTP status code */
                sprintf(__('Could not download the document (HTTP %d).', 'sure-as-ship-for-woocommerce'), $status)
            );
        }

        return [
            'body' => (string) wp_remote_retrieve_body($response),
            'content_type' => (string) wp_remote_retrieve_header($response, 'content-type'),
        ];
    }

    /**
     * An API sentence with each product it names by our ref ("“woo-1003”", "“woo-v12”") named
     * as the merchant knows it ("“Hot Tub”"). Sure As Ship names an item by the ref it was
     * sent, as in a parcel over a carrier's limit: "packages[0].weight_lb exceeds the 150 lb
     * maximum (“woo-1003”, box 1 of 1)". A ref whose product is gone stays as it was.
     */
    public static function name_refs(string $message): string {
        return (string) preg_replace_callback('/“(woo-v?\d+)”/u', static function (array $m): string {
            $product = self::product_for_ref($m[1]);
            return $product ? '“' . wp_strip_all_tags($product->get_name()) . '”' : $m[0];
        }, $message);
    }

    /**
     * The words and code of an API refusal: {"error": "...", "code": "..."}, or the older
     * {"error": {"message": "...", "code": "..."}}, or a bare "message".
     *
     * @param mixed $decoded The decoded JSON body
     * @return array{0: ?string, 1: string} The message (null when there is none) and the code
     */
    private static function error_parts($decoded): array {
        $error = is_array($decoded) ? ($decoded['error'] ?? null) : null;
        $message = is_array($error) ? ($error['message'] ?? null) : $error;
        $message = $message ?? (is_array($decoded) ? ($decoded['message'] ?? null) : null);
        $code = (is_array($error) ? ($error['code'] ?? null) : null) ?? (is_array($decoded) ? ($decoded['code'] ?? null) : null) ?? 'API_ERROR';
        return [is_scalar($message) ? (string) $message : null, is_scalar($code) ? (string) $code : 'API_ERROR'];
    }

    /**
     * The API's sentence when it refused a shipment booked with the other kind of key
     * (ENVIRONMENT_MISMATCH), for showing as is; '' for any other error.
     */
    public static function environment_mismatch_message(WP_Error $error): string {
        $data = $error->get_error_data();
        if (!is_array($data) || ($data['code'] ?? '') !== self::ENVIRONMENT_MISMATCH) {
            return '';
        }
        return trim(is_string($data['message'] ?? null) ? $data['message'] : '');
    }

    /**
     * Turn an API-relative path ("/shipments/1/label"), a site-relative API path
     * ("/api/ecommerce/v1/returns/1/label") or an absolute API URL into a full URL,
     * refusing anything that is not on the API host (the key is attached to it).
     */
    private function resolve_api_url(string $endpoint): ?string {
        $base = untrailingslashit($this->api_url);
        $base_parts = wp_parse_url($base);
        if (empty($base_parts['host'])) {
            return null;
        }
        $origin = ($base_parts['scheme'] ?? 'https') . '://' . $base_parts['host'] . (isset($base_parts['port']) ? ':' . $base_parts['port'] : '');
        $base_path = $base_parts['path'] ?? '';

        if (preg_match('#^https?://#i', $endpoint)) {
            $parts = wp_parse_url($endpoint);
            if (($parts['host'] ?? '') !== $base_parts['host']) {
                return null;
            }
            return $endpoint;
        }
        if ($base_path !== '' && strpos($endpoint, $base_path . '/') === 0) {
            return $origin . $endpoint;
        }
        return $base . '/' . ltrim($endpoint, '/');
    }

    /**
     * Replace personal data in a payload before it is written to the WooCommerce log.
     */
    private static function redact($data) {
        if (!is_array($data)) {
            return $data;
        }
        $sensitive = ['name', 'company', 'address1', 'address2', 'phone', 'email', 'first_name', 'last_name'];
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::redact($value);
            } elseif (in_array((string) $key, $sensitive, true) && $value !== '' && $value !== null) {
                $data[$key] = '[redacted]';
            }
        }
        return $data;
    }

    /**
     * Remember the billing currency a rate response reported (first rate that has one).
     *
     * @param array $rates Raw rate lines from the API.
     */
    public static function remember_account_currency(array $rates): void {
        foreach ($rates as $rate) {
            $currency = is_array($rate) ? strtoupper(trim((string) ($rate['currency'] ?? ''))) : '';
            if ($currency !== '') {
                if (get_option(self::ACCOUNT_CURRENCY_OPTION) !== $currency) {
                    update_option(self::ACCOUNT_CURRENCY_OPTION, $currency, false);
                }
                return;
            }
        }
    }

    /**
     * A page on the Sure As Ship website that serves this API (the dashboard), e.g.
     * "/user/company". Follows the sureasship_api_url filter, so a test store links to
     * the test site.
     */
    public function dashboard_url(string $path): string {
        $parts = wp_parse_url($this->api_url);
        $origin = empty($parts['host'])
            ? 'https://sureasship.com'
            : ($parts['scheme'] ?? 'https') . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        return $origin . '/' . ltrim($path, '/');
    }

    /**
     * The account's billing currency as last reported, or '' when none has been seen.
     */
    public static function account_currency(): string {
        return strtoupper((string) get_option(self::ACCOUNT_CURRENCY_OPTION, ''));
    }

    /**
     * A /rates line's rate_source: 'SAS' or 'BYOC', exactly as the API spells them, or ''
     * when it says neither (an older API). Create takes only those two words back.
     */
    public static function rate_source(array $rate): string {
        $source = $rate['rate_source'] ?? '';
        return is_string($source) && in_array($source, ['SAS', 'BYOC'], true) ? $source : '';
    }

    /**
     * The parts of a rate's included duty, in cents: duties_cents, taxes_cents, fees_cents
     * and brokerage_cents (the carrier's own customs entry charge: UPS Standard's customs
     * brokerage or FedEx Ground's clearance entry fee, which the faster UPS and FedEx
     * services already carry in their price). Null when the API sent none, or when a part
     * is not a whole number of cents or the four do not add up to duty_cents: the whole
     * duty is then treated as duty.
     *
     * @param array $rate One rate as POST /rates answers it
     * @return array<string, int>|null
     */
    public static function duty_breakdown(array $rate): ?array {
        $parts = $rate['duty_breakdown'] ?? null;
        if (!is_array($parts)) {
            return null;
        }
        $breakdown = [];
        foreach (['duties_cents', 'taxes_cents', 'fees_cents', 'brokerage_cents'] as $key) {
            $cents = $parts[$key] ?? null;
            if (!is_int($cents) || $cents < 0) {
                return null;
            }
            $breakdown[$key] = $cents;
        }
        return array_sum($breakdown) === (int) ($rate['duty_cents'] ?? -1) ? $breakdown : null;
    }

    /**
     * The store's base currency (WooCommerce > Settings > General): what product prices and
     * every shipping method's cost are entered in. A currency switcher such as WooPayments
     * Multi-Currency changes get_woocommerce_currency() for a shopper who picks another
     * currency and converts prices and shipping costs from this one.
     */
    public static function base_currency(): string {
        $base = strtoupper(trim((string) get_option('woocommerce_currency', '')));
        return $base !== '' ? $base : strtoupper((string) get_woocommerce_currency());
    }

    /**
     * What one unit of the currency the shopper sees is worth in the base currency: 1.0
     * when they see the base currency, the inverse of WooPayments Multi-Currency's rate for
     * the currency they picked, or null when another switcher shows a currency whose rate
     * is not known here.
     */
    public static function shopper_to_base_factor(): ?float {
        $shown = strtoupper((string) get_woocommerce_currency());
        $base = self::base_currency();
        if ($shown === $base) {
            return 1.0;
        }
        if (!function_exists('WC_Payments_Multi_Currency')) {
            return null;
        }
        // An older WooPayments without these methods throws an Error, caught below.
        try {
            if (!\WCPay\MultiCurrency\MultiCurrency::is_enabled()) {
                return null;
            }
            $multi_currency = WC_Payments_Multi_Currency();
            $selected = $multi_currency->get_selected_currency();
            $rate = (float) $selected->get_rate();
            if ($rate > 0 && strtoupper((string) $selected->get_code()) === $shown
                && strtoupper((string) $multi_currency->get_default_currency()->get_code()) === $base) {
                return 1 / $rate;
            }
        } catch (\Throwable $e) {
            return null;
        }
        return null;
    }

    /**
     * The same for an order: 1.0 when it was paid in the base currency, the inverse of
     * the exchange rate WooPayments Multi-Currency recorded on it when the shopper paid in
     * another, or null when the order's currency and its rate are not known here.
     *
     * @param WC_Order $order
     */
    public static function order_to_base_factor($order): ?float {
        $paid = strtoupper((string) $order->get_currency());
        $base = self::base_currency();
        if ($paid === '' || $paid === $base) {
            return 1.0;
        }
        $rate = (float) $order->get_meta('_wcpay_multi_currency_order_exchange_rate');
        $rated_from = strtoupper((string) $order->get_meta('_wcpay_multi_currency_order_default_currency'));
        return ($rate > 0 && $rated_from === $base) ? 1 / $rate : null;
    }

    /**
     * An amount restated into the base currency, rounded UP to the cent as Sure As Ship
     * restates customs values: a declaration a cent light is under-valued.
     */
    public static function to_base_amount(float $amount, float $factor): float {
        if ($factor === 1.0) {
            return $amount;
        }
        return ceil(round($amount * $factor * 100, 6)) / 100;
    }

    /**
     * Format an amount the Sure As Ship account is billed, in the currency it is
     * billed in (never assumed to be the store currency). HTML, as wc_price().
     *
     * @param string $currency ISO code; '' falls back to the remembered account
     *                         currency, then the store currency.
     */
    public static function format_money(int $cents, string $currency = ''): string {
        $currency = strtoupper(trim($currency)) ?: self::account_currency();
        return $currency !== ''
            ? wc_price($cents / 100, ['currency' => $currency])
            : wc_price($cents / 100);
    }

    /**
     * format_money() as plain text, for order notes and the admin script.
     */
    public static function format_money_text(int $cents, string $currency = ''): string {
        return html_entity_decode(wp_strip_all_tags(self::format_money($cents, $currency)), ENT_QUOTES, 'UTF-8');
    }

    /**
     * Test API connection
     */
    public function test_connection() {
        if (!$this->is_configured()) {
            return new WP_Error('not_configured', __('API key not configured. Please enter a valid API key (sas_live_xxx or sas_test_xxx).', 'sure-as-ship-for-woocommerce'));
        }

        // Hit the root endpoint which returns API info
        $response = $this->request('GET', '');

        if (is_wp_error($response)) {
            return $response;
        }

        if (!empty($response['success']) && !empty($response['api'])) {
            return ['success' => true, 'message' => __('Connection successful!', 'sure-as-ship-for-woocommerce')];
        }

        return new WP_Error('connection_failed', __('Failed to connect to SureAsShip API.', 'sure-as-ship-for-woocommerce'));
    }

    /**
     * Get merchant profile from API
     * Used to auto-populate origin address on first connection
     *
     * @return array|WP_Error Profile data or error
     */
    public function get_profile() {
        if (!$this->is_configured()) {
            return new WP_Error('not_configured', __('API key not configured.', 'sure-as-ship-for-woocommerce'));
        }

        $response = $this->request('GET', '/profile');

        if (is_wp_error($response)) {
            return $response;
        }

        return $response;
    }

    /**
     * Sure As Ship's sentence for an account that can't ship outside Canada, or '' when it can
     * or the API doesn't say (GET /profile: ships_outside_canada false, outside_canada_message).
     *
     * @param array<string, mixed> $profile The answer's "profile" object
     */
    public static function outside_canada_message_from(array $profile): string {
        if (($profile['ships_outside_canada'] ?? null) !== false) {
            return '';
        }
        return is_string($profile['outside_canada_message'] ?? null) ? trim($profile['outside_canada_message']) : '';
    }

    /**
     * Keep what a /profile answer says about shipping outside Canada for an hour, and return it.
     *
     * @param array<string, mixed> $profile The answer's "profile" object
     */
    public function remember_outside_canada(array $profile): string {
        $message = self::outside_canada_message_from($profile);
        set_transient('sureasship_outside_canada_' . $this->key_fingerprint(), ['message' => $message], HOUR_IN_SECONDS);
        return $message;
    }

    /**
     * Whether this account can't ship outside Canada, in Sure As Ship's words ('' when it can):
     * asked at most once an hour, for the settings page. An API that doesn't answer says
     * nothing, and is not asked again for five minutes.
     */
    public function outside_canada_message(): string {
        if (!$this->is_configured()) {
            return '';
        }
        $kept = get_transient('sureasship_outside_canada_' . $this->key_fingerprint());
        if (is_array($kept) && is_string($kept['message'] ?? null)) {
            return $kept['message'];
        }
        $response = $this->request('GET', '/profile', [], 5);
        if (is_wp_error($response)) {
            set_transient('sureasship_outside_canada_' . $this->key_fingerprint(), ['message' => ''], 5 * MINUTE_IN_SECONDS);
            return '';
        }
        return $this->remember_outside_canada(is_array($response['profile'] ?? null) ? $response['profile'] : []);
    }

    /**
     * Every service the account can be quoted, from GET /services (hub
     * CarrierServiceCatalog), for the lists of services a merchant can hide. Kept for 12
     * hours once it loads; a failure is not kept, so the next page load asks again.
     *
     * WooCommerce draws every zone method's settings on each checkout quote too
     * (WC_Shipping_Zone::get_shipping_methods sets settings_html), so only a caller
     * that shows the list to the merchant passes $fetch; any other gets the kept list
     * or 'not_loaded', and checkout never waits on this call.
     *
     * @return array<int, array{carrier: string, carrier_name: string, service_code: string, name: string, tracked: bool, lanes: string[]}>|WP_Error
     */
    public function get_services(bool $fetch = true) {
        if (!$this->is_configured()) {
            return new WP_Error('not_configured', __('API key not configured.', 'sure-as-ship-for-woocommerce'));
        }

        $cache_key = 'sureasship_services_' . $this->key_fingerprint();
        $cached = get_transient($cache_key);
        if (is_array($cached) && $cached !== []) {
            return $cached;
        }
        if (!$fetch) {
            return new WP_Error('not_loaded', __('The service list has not been loaded.', 'sure-as-ship-for-woocommerce'));
        }

        $response = $this->request('GET', '/services', [], 10);
        if (is_wp_error($response)) {
            return $response;
        }

        $services = [];
        foreach ((array) ($response['services'] ?? []) as $service) {
            if (!is_array($service)) {
                continue;
            }
            $carrier = strtolower(trim((string) ($service['carrier'] ?? '')));
            $code = trim((string) ($service['service_code'] ?? ''));
            if ($carrier === '' || $code === '') {
                continue;
            }
            $name = trim((string) ($service['name'] ?? ''));
            $carrier_name = trim((string) ($service['carrier_name'] ?? ''));
            $services[] = [
                'carrier' => $carrier,
                'carrier_name' => $carrier_name !== '' ? $carrier_name : $this->get_carrier_display_name($carrier),
                'service_code' => $code,
                'name' => $name !== '' ? $name : $code,
                'tracked' => ($service['tracked'] ?? true) !== false,
                // Where it goes from Canada: domestic, us, international (hub LanePolicy).
                'lanes' => array_values(array_intersect(['domestic', 'us', 'international'], array_map('strval', (array) ($service['lanes'] ?? [])))),
            ];
        }
        if ($services === []) {
            return new WP_Error('no_services', __('Sure As Ship sent no services', 'sure-as-ship-for-woocommerce'));
        }

        set_transient($cache_key, $services, 12 * HOUR_IN_SECONDS);
        return $services;
    }

    /**
     * Test connection and fetch profile data
     * Returns profile data if available, otherwise just connection status
     *
     * @return array|WP_Error
     */
    public function test_connection_and_get_profile() {
        $connection = $this->test_connection();

        if (is_wp_error($connection)) {
            return $connection;
        }

        // Try to fetch profile (gracefully handle if endpoint doesn't exist)
        $profile = $this->get_profile();

        if (is_wp_error($profile)) {
            // Profile endpoint may not exist yet - that's OK, just return connection success
            return [
                'success' => true,
                'message' => $connection['message'],
                'profile' => null,
            ];
        }

        return [
            'success' => true,
            'message' => $connection['message'],
            'profile' => $profile,
        ];
    }

    /**
     * Get shipping rates
     *
     * @param array $package WooCommerce cart package
     * @param array $from_address Sender address
     * @param array $carriers Optional array of carrier codes to request
     * @return array|WP_Error
     */
    /**
     * Global accessorial options (signature/Saturday/hold-for-pickup) from plugin
     * settings, sent with the rate request so surcharges are priced into checkout.
     */
    private function build_rate_options(): array {
        $s = get_option('woocommerce_sureasship_settings', []);
        $options = [];
        if (($s['accessorial_signature'] ?? 'no') === 'yes') { $options['signature_required'] = true; }
        if (($s['accessorial_saturday'] ?? 'no') === 'yes')  { $options['saturday_delivery'] = true; }
        if (($s['accessorial_hold'] ?? 'no') === 'yes')      { $options['hold_for_pickup'] = true; }
        return $options;
    }

    public function get_rates(array $package, array $from_address, array $carriers = []) {
        // Build destination address
        $to_address = [
            'name' => trim(($package['destination']['first_name'] ?? '') . ' ' . ($package['destination']['last_name'] ?? '')),
            'company' => $package['destination']['company'] ?? '',
            'address1' => $package['destination']['address_1'] ?? $package['destination']['address'] ?? '',
            'address2' => $package['destination']['address_2'] ?? '',
            'city' => $package['destination']['city'] ?? '',
            'province' => $package['destination']['state'] ?? '',
            'postal' => $this->normalize_postal($package['destination']['postcode'] ?? ''),
            'country' => $package['destination']['country'] ?? 'CA',
        ];

        // Send raw cart items + packing config; the server (CartPacker) packs them —
        // the SAME code Shopify uses — so Woo and Shopify can't pack/quote differently.
        // Insured as the store chose: each unit's value, and the coverage priced in.
        $insurance = $this->insurance_request((array) $package['contents'], self::shopper_to_base_factor());
        $items = $insurance['items'];

        if (empty($items)) {
            return new WP_Error('no_items', __('No shippable items in cart.', 'sure-as-ship-for-woocommerce'));
        }

        // Build rate request matching E-Commerce API format
        $request_data = [
            'from' => [
                'postal' => $this->normalize_postal($from_address['postal'] ?? ''),
                'province' => $from_address['province'] ?? '',
                'country' => $from_address['country'] ?? 'CA',
                // Origin residential drives the carrier residential PICKUP surcharge.
                'residential' => !empty($from_address['residential']),
            ],
            'to' => [
                'postal' => $this->normalize_postal($to_address['postal']),
                'city' => $to_address['city'],
                'province' => $to_address['province'],
                'country' => $to_address['country'],
                'company' => $to_address['company'],
            ] + self::street_fields($to_address), // lets UPS classify the address and price on it
            'items' => $items,
            'packing' => $this->build_packing_config(),
            // Global accessorial options from plugin settings, priced into the quote.
            'options' => $this->build_rate_options() + $insurance['options'],
            // Every line, each told apart by rate_source: a store with its own Canada Post
            // account also gets ours, as the website shows both (hub R4-G065-6).
            'rate_sources' => true,
        ] + $insurance['fields'];
        // The store's handling time: the hub dates each delivery from the day the parcel
        // ships, that many business days on. Sent only when set, so 0 asks what it always did.
        $handling = SureAsShip_Shipping_Method::handling_days();
        if ($handling > 0) {
            $request_data['handling_days'] = $handling;
        }

        // Cross-border: the cart's customs lines, so the API can quote the prepaid duties
        // the booking will charge (US, and Canada Post to the EU) and fold them into the price.
        $from_country = strtoupper((string) ($from_address['country'] ?? 'CA'));
        $to_country = strtoupper((string) $to_address['country']);
        if ($from_country !== $to_country) {
            // The cart's values are in the currency the shopper sees, which a currency
            // switcher may have converted from the base currency. They are sent in the base
            // currency when its rate is known (Sure As Ship states a declaration in CAD or
            // USD only), and the currency is named either way, or the API reads them as the
            // account's billing currency and quotes duty on the wrong amount.
            $to_base = self::shopper_to_base_factor();
            $request_data['commodities'] = $this->build_cart_commodities($package['contents'], $from_country, $to_base ?? 1.0);
            $request_data['customs'] = ['currency' => $to_base !== null ? self::base_currency() : strtoupper(get_woocommerce_currency())];
        }

        // Add carriers filter if specified
        if (!empty($carriers)) {
            $request_data['carriers'] = $carriers;
        }

        // Short timeout: this runs inside the shopper's cart/checkout request.
        $response = $this->request('POST', '/rates', $request_data, 12);

        if (is_wp_error($response)) {
            return $response;
        }

        // E-Commerce API returns rates in response['rates']
        $rate_data = $response['rates'] ?? [];

        if (empty($rate_data)) {
            return [];
        }
        self::remember_account_currency($rate_data);
        // The hub echoes the handling_days it dated the deliveries with; an older hub
        // ignores it and dates them from today, so its dates are not shown (the label
        // counts the handling time into the transit days instead).
        $handling_in_dates = $handling > 0 && is_numeric($response['handling_days'] ?? null) && (int) $response['handling_days'] === $handling;

        // Normalize rates to internal format
        $rates = [];
        foreach ($rate_data as $rate) {
            // Commercial price (what merchant pays via SureAsShip)
            $commercial_price = ($rate['price_cents'] ?? 0) / 100;
            // Retail price (counter rate - what to show customers)
            $retail_price = ($rate['retail_price_cents'] ?? $rate['price_cents'] ?? 0) / 100;
            // What the shopper is charged is BEFORE tax: WooCommerce adds the store's own
            // tax on the shipping line, so the tax-inclusive amounts above would tax it
            // twice. Older API versions lack these fields; fall back to the old amounts.
            $price_before_tax = ($rate['price_before_tax_cents'] ?? $rate['price_cents'] ?? 0) / 100;
            $retail_price_before_tax = ($rate['retail_price_before_tax_cents'] ?? $rate['retail_price_cents'] ?? $rate['price_cents'] ?? 0) / 100;

            // Get carrier name from API response or generate from code
            $carrier_code = strtolower((string) ($rate['carrier'] ?? 'canadapost'));
            $carrier_name = $rate['carrier_name'] ?? $this->get_carrier_display_name($carrier_code);

            $rates[] = [
                'courier_code' => $carrier_code,
                'courier_name' => $carrier_name,
                'service_code' => $rate['service'] ?? '',
                'service_name' => $rate['name'] ?? '',
                // Whose carrier account the line is on: 'SAS' (ours) or 'BYOC' (the
                // merchant's own); '' from an API that does not say. Sent back on create.
                'rate_source' => self::rate_source($rate),
                'price' => $commercial_price,           // Commercial (merchant cost)
                'retail_price' => $retail_price,        // Retail (customer display)
                'price_before_tax' => $price_before_tax,
                'retail_price_before_tax' => $retail_price_before_tax,
                // Prepaid US duties already inside the prices above ('included'), or none.
                'duty' => ((int) ($rate['duty_cents'] ?? 0)) / 100,
                'duty_status' => (string) ($rate['duty_status'] ?? ''),
                // Why an 'unavailable' duty could not be estimated, when the merchant can fix
                // it: 'hs_code_required' (a product with no HS code). '' otherwise, or from older APIs.
                'duty_unavailable_reason' => is_string($rate['duty_unavailable_reason'] ?? null) ? $rate['duty_unavailable_reason'] : '',
                // The words for an included duty: "US duties & taxes (prepaid)" or "EU duties
                // & VAT (prepaid)" (Canada Post to the EU, from 2026-11-04). '' from older APIs,
                // which only ever prepaid U.S. duty.
                'duty_label' => is_string($rate['duty_label'] ?? null) ? trim($rate['duty_label']) : '',
                // What an included duty is made of, in cents (duties, taxes, fees and the
                // carrier's brokerage), or null: none included, an older API, or parts that
                // do not add up to duty_cents. Checkout keeps the brokerage with shipping.
                'duty_breakdown' => self::duty_breakdown($rate),
                // The invoice's words for the carrier's customs charge inside the duty, or ''.
                'brokerage_label' => is_string($rate['brokerage_label'] ?? null) ? trim($rate['brokerage_label']) : '',
                // Billing currency of the account. Older API versions omit it; the
                // shipping method treats a missing currency as "unknown", not CAD.
                'currency' => isset($rate['currency']) ? strtoupper((string) $rate['currency']) : '',
                // False for a service with no tracking number (Canada Post Small Packet; hub
                // ServiceTracking). A rate that does not say is tracked, as in the Book dialog.
                'tracked' => ($rate['tracked'] ?? true) !== false,
                'transit_days' => $rate['transit_days'] ?? null,
                // Carrier's real (cutoff/timezone/holiday-aware) delivery + ship dates,
                // when the API surfaced them, so the checkout label shows the actual
                // date instead of a locally-fabricated one. Null => show the day count.
                'estimated_delivery_date' => $rate['estimated_delivery_date'] ?? null,
                'ship_date' => $rate['ship_date'] ?? null,
                // The handling time asked for, and whether the dates above already count it
                // (SureAsShip_Shipping_Method::delivery_estimate_label).
                'handling_days' => $handling,
                'handling_in_dates' => $handling_in_dates,
                // Merchant-facing cost breakdown (cents), shown on the order screen.
                'breakdown' => is_array($rate['breakdown'] ?? null) ? $rate['breakdown'] : null,
            ];
        }

        return $rates;
    }

    /**
     * Build the raw cart items (one entry per unit) for the server-side packer.
     *
     * Accepts WooCommerce cart contents OR an order-derived list of the same shape
     * (each entry ['data' => WC_Product, 'quantity' => int]), so both the rate path
     * and the booking path share it. Weights/dimensions are converted from the store's
     * units to the pounds/inches the API expects; the SERVER (CartPacker) packs.
     *
     * @param array $contents Each ['data' => WC_Product, 'quantity' => int]; an order line may
     *        also carry 'typed' (the Book dialog's facts, SureAsShip_Item_Facts) and, when its
     *        product was deleted, 'deleted' with no product.
     * @param bool $known_only Beside typed parcels: what a product has and what was typed, with
     *        nothing in place of what is missing (Sure As Ship does not pack these items).
     * @return array<int,array<string,mixed>> packing_unit() entries, one per unit
     */
    public function build_items(array $contents, ?float $value_to_base = null, bool $known_only = false): array {
        $items = [];
        foreach ($contents as $item) {
            $product = $item['data'] ?? null;
            $deleted = !$product && !empty($item['deleted']);
            if (!$deleted && (!$product || !$product->needs_shipping())) {
                continue;
            }
            $quantity = max(1, (int) ($item['quantity'] ?? 1));
            $typed = is_array($item['typed'] ?? null) ? $item['typed'] : [];
            $unit = $deleted ? $this->deleted_unit($item, $typed, $known_only) : $this->packing_unit($product, $typed, $known_only);
            // Insured (insurance_request): each unit says what it is worth, and Sure As Ship
            // insures each parcel for what is packed in it.
            if ($value_to_base !== null) {
                $unit['declared_value_cents'] = self::unit_value_cents($item, $value_to_base);
            }
            for ($i = 0; $i < $quantity; $i++) {
                $items[] = $unit;
            }
        }
        return $items;
    }

    /**
     * What one unit of a cart line (line_subtotal) or order line (its item's subtotal) is
     * worth, in the base currency as cents: its price before tax and discounts, as its customs
     * line states it, restated at $to_base. A line sold for $0 counts at the product's regular
     * price (the Shopify app counts it at its price in Shopify, hub 2026-11-29).
     */
    public static function unit_value_cents(array $line, float $to_base): int {
        $item = $line['item'] ?? null;
        if ($item instanceof WC_Order_Item_Product) {
            $unit = (float) $item->get_subtotal() / max(1, (int) $item->get_quantity());
        } else {
            $unit = isset($line['line_subtotal']) ? (float) $line['line_subtotal'] / max(1, (int) ($line['quantity'] ?? 1)) : 0.0;
        }
        $value = self::to_base_amount($unit, $to_base);
        if ($value <= 0 && ($line['data'] ?? null) instanceof WC_Product) {
            $value = (float) $line['data']->get_regular_price();
        }
        return max(0, (int) round($value * 100));
    }

    /** The currencies Sure As Ship states an insured value in (declared_value_currency). */
    public const INSURED_CURRENCIES = ['CAD', 'USD'];

    /**
     * Whether these lines are insured, and for what: null when not (the store's choice, the
     * Book dialog's box unticked, nothing of value, or a value that can't be stated in CAD or
     * USD), else their total value in the base currency as cents. $insure is the Book dialog's
     * box; null asks the store's setting (SureAsShip_Shipping_Method::insurance_choice).
     *
     * @return array{total_cents: int, currency: string}|null
     */
    public static function insured_value(array $lines, ?float $to_base, ?bool $insure = null): ?array {
        $currency = self::base_currency();
        if ($to_base === null || !in_array($currency, self::INSURED_CURRENCIES, true)) {
            return null;
        }
        $total = 0;
        foreach ($lines as $line) {
            $product = $line['data'] ?? null;
            if ($product instanceof WC_Product ? $product->needs_shipping() : !empty($line['deleted'])) {
                $total += self::unit_value_cents($line, $to_base) * max(1, (int) ($line['quantity'] ?? 1));
            }
        }
        $choice = SureAsShip_Shipping_Method::insurance_choice();
        $wanted = $insure ?? ($choice['mode'] === 'every' || ($choice['mode'] === 'over' && $total > $choice['over_cents']));
        return $wanted && $total > 0 ? ['total_cents' => $total, 'currency' => $currency] : null;
    }

    /**
     * The insurance part of a /rates or create request for these lines (insured_value): the
     * items with each unit's value, options.insure and the value's currency, or the items as
     * before when nothing is insured. One rule for checkout, the Book dialog and booking, so
     * the quote is the charge.
     *
     * @return array{items: array, options: array<string, bool>, fields: array<string, string>, insured: array{total_cents: int, currency: string}|null}
     */
    public function insurance_request(array $lines, ?float $to_base, ?bool $insure = null, bool $known_only = false): array {
        $insured = self::insured_value($lines, $to_base, $insure);
        return [
            'items' => $this->build_items($lines, $insured !== null ? $to_base : null, $known_only),
            'options' => $insured !== null ? ['insure' => true] : [],
            'fields' => $insured !== null ? ['declared_value_currency' => $insured['currency']] : [],
            'insured' => $insured,
        ];
    }

    /**
     * What a product is missing for its parcel to be known rather than guessed (2026-11-24,
     * the hub's parity check after the Shopify run-through for Relaxacare, 85% of whose
     * variants weigh 0): no weight, so the Default Weight is used; no size (any of length,
     * width and height missing, since dimensions are all-or-nothing), so the Default
     * Dimensions are. A variation with none of its own takes its parent's, as WooCommerce
     * reads it. The one rule for auto-booking, the Book dialog and the box check.
     *
     * A product that ships in its own boxes is missing nothing, whatever its own weight and
     * size: its parcels are those boxes, so nothing is guessed.
     *
     * @param WC_Product $product
     * @return array{weight: bool, size: bool} true where it is missing
     */
    public static function missing_facts($product): array {
        if (self::own_boxes($product) !== []) {
            return ['weight' => false, 'size' => false];
        }
        return self::own_facts_missing($product);
    }

    /** Whether the product's own weight and size are missing, boxes aside (packing_unit's defaults). */
    private static function own_facts_missing($product): array {
        $dims = [floatval($product->get_length()), floatval($product->get_width()), floatval($product->get_height())];
        return [
            'weight' => floatval($product->get_weight()) <= 0,
            'size'   => min($dims) <= 0,
        ];
    }

    /**
     * The boxes a product ships in, in the store's units: a variation's own, else its
     * parent's. Only boxes Sure As Ship would take (own_box_problem); at most OWN_BOXES_MAX.
     *
     * @param WC_Product $product
     * @return list<array{length: float, width: float, height: float, weight: float}>
     */
    public static function own_boxes($product): array {
        $boxes = self::stored_own_boxes($product);
        if ($boxes === [] && $product->is_type('variation')) {
            $parent = wc_get_product($product->get_parent_id());
            if ($parent instanceof WC_Product) {
                $boxes = self::stored_own_boxes($parent);
            }
        }
        return $boxes;
    }

    /** @return list<array{length: float, width: float, height: float, weight: float}> */
    private static function stored_own_boxes(WC_Product $product): array {
        $boxes = [];
        foreach ((array) $product->get_meta(self::OWN_BOXES_META) as $row) {
            if (is_array($row) && self::own_box_problem($row) === '') {
                $boxes[] = [
                    'length' => (float) $row['length'],
                    'width'  => (float) $row['width'],
                    'height' => (float) $row['height'],
                    'weight' => (float) $row['weight'],
                ];
            }
        }
        return array_slice($boxes, 0, self::OWN_BOXES_MAX);
    }

    /**
     * What is wrong with one of a product's boxes, in the store's units: '' when Sure As Ship
     * would take it; 'missing' when a length, width, height or weight is blank, not a number
     * or not above 0; 'too_small' when one rounds to 0 as sent (0.1 in, 0.001 lb), which the
     * API refuses. Checked when the product is saved and again before sending, so a bad box
     * never reaches /rates, whose 422 would leave the shopper with no rates at all.
     *
     * @param array<string,mixed> $row
     */
    public static function own_box_problem(array $row): string {
        foreach (['length', 'width', 'height', 'weight'] as $key) {
            $value = $row[$key] ?? null;
            if (!is_numeric($value) || (float) $value <= 0 || !is_finite((float) $value)) {
                return 'missing';
            }
        }
        foreach (['length', 'width', 'height'] as $key) {
            if (self::convert_dimension((float) $row[$key], 'in') <= 0) {
                return 'too_small';
            }
        }
        return self::convert_weight((float) $row['weight'], 'lb') <= 0 ? 'too_small' : '';
    }

    /**
     * A product's boxes as the store API takes them (items[].own_boxes), in inches and
     * pounds, converted and rounded as the product's own size and weight are.
     *
     * @param WC_Product $product
     * @return list<array{length_in: float, width_in: float, height_in: float, weight_lb: float}>
     */
    public static function own_box_parcels($product): array {
        return array_map(static fn(array $box) => [
            'length_in' => self::convert_dimension($box['length'], 'in'),
            'width_in'  => self::convert_dimension($box['width'], 'in'),
            'height_in' => self::convert_dimension($box['height'], 'in'),
            'weight_lb' => self::convert_weight($box['weight'], 'lb'),
        ], self::own_boxes($product));
    }

    /**
     * One unit of a product as the server-side packer reads it: weight in pounds and
     * dimensions in inches (the product's own, else the defaults), and a `ref` naming the
     * product. Sure As Ship echoes the ref on a parcel that went at the product's own size
     * because it fits none of the ticked boxes, so the plugin can say which product it was.
     * The box check (SureAsShip_Box_Check) sends the same unit, so it checks exactly what
     * an order sends. A product that ships in its own boxes also carries them (own_boxes):
     * Sure As Ship then ships the unit as exactly those parcels and does not pack its own
     * weight and size, which are still sent as before.
     *
     * What was typed for it in the Book dialog stands in for what the product does not have.
     * Beside typed parcels ($known_only) nothing else does: what is still missing is left out,
     * so a default is never sent as a fact.
     *
     * @param WC_Product $product
     * @param array<string,float> $typed SureAsShip_Item_Facts facts, in the store's units
     * @return array{ref: string, sku: string, weight_lb?: float, length_in?: float, width_in?: float, height_in?: float, own_boxes?: list<array{length_in: float, width_in: float, height_in: float, weight_lb: float}>}
     */
    public function packing_unit($product, array $typed = [], bool $known_only = false): array {
        $own = self::line_measures($product, $typed);
        $boxes = self::own_box_parcels($product);
        $named = [
            'ref' => self::packing_ref($product),
            // The catalogue key the customs lines use, so Sure As Ship can record which products
            // each booked package holds (shipment_packages.meta.contents, 2026-11-26). Packing ignores it.
            'sku' => self::catalog_key($product),
        ];
        $boxed = $boxes !== [] ? ['own_boxes' => $boxes] : [];
        if ($known_only) {
            return $named + self::known_measures($own) + $boxed;
        }
        return $named + $this->with_defaults($own) + $boxed;
    }

    /**
     * One unit of a deleted product's line, under the order line's own ref: what was typed for
     * it, and beside typed parcels only that.
     *
     * @param array<string,mixed> $line
     * @param array<string,float> $typed
     * @return array<string,mixed>
     */
    private function deleted_unit(array $line, array $typed, bool $known_only): array {
        $measures = self::line_measures(null, $typed);
        $named = ['ref' => SureAsShip_Item_Facts::deleted_ref($line), 'sku' => self::deleted_key($line)];
        return $named + ($known_only ? self::known_measures($measures) : $this->with_defaults($measures));
    }

    /** The catalogue key a deleted product would have had with no SKU; its SKU is gone with it. */
    private static function deleted_key(array $line): string {
        $item = $line['item'] ?? null;
        if (!$item instanceof WC_Order_Item_Product) {
            return '';
        }
        [$product_id, $variation_id] = SureAsShip_Item_Facts::stored_product_ids($item->get_id());
        return $variation_id > 0 ? 'woo-v' . $variation_id : 'woo-' . $product_id;
    }

    /** Only the measures that are known. */
    private static function known_measures(array $measures): array {
        return array_filter($measures, static fn($value) => $value !== null);
    }

    /**
     * Measures with the Default Weight and Default Dimensions in place of what is missing.
     *
     * @param array{weight_lb: ?float, length_in: ?float, width_in: ?float, height_in: ?float} $own
     * @return array{weight_lb: float, length_in: float, width_in: float, height_in: float}
     */
    private function with_defaults(array $own): array {
        [$default_dims, $default_weight_lb] = $this->get_defaults_in_inches_pounds();
        // Dimensions are all-or-nothing, like the Shopify connector: a product with only some
        // dimensions set uses the default box, never a mix of the two (own_measures).
        $dims = $own['length_in'] !== null
            ? ['length' => $own['length_in'], 'width' => (float) $own['width_in'], 'height' => (float) $own['height_in']]
            : $default_dims;

        return [
            // Floor every packed unit's weight at 0.1 lb, matching the Shopify
            // connector (RatesController/WebhooksController: max($weightLb, 0.1)).
            'weight_lb' => max($own['weight_lb'] ?? $default_weight_lb, 0.1),
            'length_in' => $dims['length'],
            'width_in'  => $dims['width'],
            'height_in' => $dims['height'],
        ];
    }

    /**
     * A product's own weight in pounds and size in inches, exactly as packing_unit() sends them
     * (converted, rounded, the weight floored at 0.1 lb), with null where the product has none, which
     * is where packing_unit() puts in the Default Weight or Default Dimensions. A size is all three
     * sides or none. A variation with none of its own has its parent's, as WooCommerce reads it.
     *
     * @param WC_Product $product
     * @return array{weight_lb: ?float, length_in: ?float, width_in: ?float, height_in: ?float}
     */
    public static function own_measures($product): array {
        return self::line_measures($product);
    }

    /**
     * own_measures() with what was typed in the Book dialog for each measure the product does
     * not have, one by one (a product with a length and a width takes a typed height). No
     * product: a deleted product's line, which has only what was typed.
     *
     * @param WC_Product|null $product
     * @param array<string,float> $typed weight, length, width, height in the store's units
     * @return array{weight_lb: ?float, length_in: ?float, width_in: ?float, height_in: ?float}
     */
    public static function line_measures($product, array $typed = []): array {
        $value = static function (string $name) use ($product, $typed): float {
            $own = $product ? floatval($product->{"get_$name"}()) : 0.0;
            return $own > 0 ? $own : (float) ($typed[$name] ?? 0);
        };
        $weight = $value('weight');
        $dims = [$value('length'), $value('width'), $value('height')];
        $sized = min($dims) > 0;
        return [
            'weight_lb' => $weight > 0 ? max(self::convert_weight($weight, 'lb'), 0.1) : null,
            'length_in' => $sized ? self::convert_dimension($dims[0], 'in') : null,
            'width_in'  => $sized ? self::convert_dimension($dims[1], 'in') : null,
            'height_in' => $sized ? self::convert_dimension($dims[2], 'in') : null,
        ];
    }

    /**
     * What a product ships as, for Sure As Ship's product catalogue (POST /products/customs,
     * "Send all products", 2026-11-26): its own weight and size and the boxes it ships in, the
     * very values checkout packs it from (own_measures, own_box_parcels), never the Default Weight
     * or Default Dimensions. Every key is always there, null when unknown: Sure As Ship replaces all
     * five on each send, so a weight taken off in WooCommerce is taken off there too.
     *
     * @param WC_Product $product
     * @return array{weight_lb: ?float, length_in: ?float, width_in: ?float, height_in: ?float, own_boxes: ?list<array{length_in: float, width_in: float, height_in: float, weight_lb: float}>}
     */
    public static function shipping_facts($product): array {
        $boxes = self::own_box_parcels($product);
        return self::own_measures($product) + ['own_boxes' => $boxes !== [] ? $boxes : null];
    }

    /**
     * The key Sure As Ship's product catalogue knows a product by, on its customs lines, its cart
     * items and "Send all products": the SKU (a variation without one has its parent's, as
     * WooCommerce reads it), else woo-<id> or woo-v<variation id>, prefixed so it cannot match a real
     * numeric SKU. The API keeps each product's U.S. customs answers by it, as Shopify's shopify-v<id>.
     *
     * @param WC_Product $product
     */
    public static function catalog_key($product): string {
        $sku = trim((string) $product->get_sku());
        if ($sku === '') {
            $sku = ($product->is_type('variation') ? 'woo-v' : 'woo-') . $product->get_id();
        }
        return mb_substr($sku, 0, 128);
    }

    /** A unit's ref: woo-<product id>, or woo-v<variation id>, as the customs catalog names it. */
    public static function packing_ref($product): string {
        return ($product->is_type('variation') ? 'woo-v' : 'woo-') . $product->get_id();
    }

    /** The product a ref names, or null when it is not one of ours or is gone. */
    public static function product_for_ref($ref): ?WC_Product {
        if (!is_string($ref) || !preg_match('/^woo-v?(\d+)$/', $ref, $m)) {
            return null;
        }
        $product = wc_get_product((int) $m[1]);
        return $product instanceof WC_Product ? $product : null;
    }

    /**
     * Ask Sure As Ship which of the ticked boxes each unit fits (POST /packing/check,
     * 1 to 200 units), by the same rule the packer uses at checkout and at booking. The
     * plugin keeps no copy of that rule, so the two can never disagree.
     *
     * @param array<int,array<string,mixed>> $units packing_unit() entries
     * @return array|WP_Error
     */
    public function check_packing(array $units) {
        if (!$this->is_configured()) {
            return new WP_Error('not_configured', __('Enter your Sure As Ship API key and save the settings first.', 'sure-as-ship-for-woocommerce'));
        }
        return $this->request('POST', '/packing/check', ['items' => array_values($units), 'packing' => $this->build_packing_config()], 30);
    }

    /**
     * One customs commodity for a product. Shared by the booking (order lines) and the
     * checkout quote (cart lines), so the US duty the shopper is quoted is estimated on
     * the same goods the shipment later declares.
     *
     * HS code and country of manufacture come from the product (or its parent, for
     * variations), then the plugin defaults. Every line also carries the product's sku and
     * product_url, plus whichever U.S. customs answers it has (us_customs_answers).
     *
     * A product with no weight anywhere has no weight_lb: Sure As Ship gives it its share of
     * what the parcels weigh (2026-11-30; it was declared at half a pound, which could come to
     * more than its parcel).
     *
     * @param WC_Product $product
     * @param float $unit_value Price paid per unit; <= 0 falls back to the product price.
     * @param array<string,float> $typed The Book dialog's facts for it, in the store's units
     */
    public function build_commodity($product, int $quantity, float $unit_value, string $from_country, array $typed = []): array {
        // Customs rejects or holds a $0 commodity, so clamp to a $1 minimum.
        if ($unit_value <= 0) {
            $unit_value = (float) $product->get_price();
        }
        if ($unit_value <= 0) {
            $unit_value = 1.00;
        }

        // Per-unit weight in pounds: the product's own; else, for one that ships in its own
        // boxes, the boxes' weights added up (the hub's rule too, 2026-11-24); else what was
        // typed for it in the Book dialog; else none.
        $weight_lb = SureAsShip_Box_Packer::to_pounds((float) $product->get_weight());
        if ($weight_lb <= 0) {
            $weight_lb = array_sum(array_map(static fn(array $box) => SureAsShip_Box_Packer::to_pounds($box['weight']), self::own_boxes($product)));
        }
        if ($weight_lb <= 0) {
            $weight_lb = SureAsShip_Box_Packer::to_pounds((float) ($typed['weight'] ?? 0));
        }

        $fields = $this->product_customs_fields($product, $from_country);
        return [
            'description' => $fields['description'],
            'harmonized_code' => $fields['harmonized_code'],
            'country_of_manufacture' => $fields['country_of_manufacture'],
            'quantity' => $quantity,
            'unit_value_cents' => (int) round($unit_value * 100),
        ] + ($weight_lb > 0 ? ['weight_lb' => max(0.001, round($weight_lb, 3))] : []) + $fields;
    }

    /**
     * The customs line of a deleted product: the name the order gave it, the plugin's default
     * HS code and country, and its typed weight, if any. Its own answers went with it.
     *
     * @param array<string,mixed> $line
     */
    public function build_deleted_commodity(array $line, float $unit_value, string $from_country): array {
        $settings = get_option('woocommerce_sureasship_settings', []);
        $hs = trim((string) ($settings['customs_default_hs_code'] ?? ''));
        $country = strtoupper(trim((string) ($settings['customs_default_country_of_manufacture'] ?? '')));
        $weight_lb = SureAsShip_Box_Packer::to_pounds((float) (((array) ($line['typed'] ?? []))['weight'] ?? 0));
        return [
            'description' => SureAsShip_Item_Facts::name($line),
            'harmonized_code' => $hs !== '' ? $hs : null,
            'country_of_manufacture' => $country === '' || $country === 'OTHER' ? strtoupper($from_country) : $country,
            'quantity' => max(1, (int) ($line['quantity'] ?? 1)),
            'unit_value_cents' => (int) round(($unit_value > 0 ? $unit_value : 1.0) * 100),
            'sku' => self::deleted_key($line),
        ] + ($weight_lb > 0 ? ['weight_lb' => max(0.001, round($weight_lb, 3))] : []);
    }

    /**
     * What every customs line says about a product, whatever the quantity or price: its
     * name, HS code and country of manufacture (the product's, else its parent's, else the
     * plugin defaults), its SKU, product_url, EU identifiers and U.S. customs answers.
     * Order lines and checkout quotes describe a product with this. "Send all products"
     * (SureAsShip_Catalog_Export) uses it too, without the defaults ($with_defaults false):
     * the catalog gets only the product's own answers, so Sure As Ship can say what each one
     * is missing (hub 5a, 2026-10-30). A booking still sends the defaults, and the hub fills a
     * blank catalog HS code from the line when the product ships.
     *
     * @param WC_Product $product
     * @return array{description: string, harmonized_code: ?string, country_of_manufacture: string, sku: string, product_url?: string, manufacturer_part_number?: string, barcode?: string, metals?: array, regulated?: array, cusma_qualifies?: bool}
     */
    public function product_customs_fields($product, string $from_country, bool $with_defaults = true): array {
        $settings = $with_defaults ? get_option('woocommerce_sureasship_settings', []) : [];
        $default_hs_code = (string) ($settings['customs_default_hs_code'] ?? '');
        $default_description = (string) ($settings['customs_default_description'] ?? '');
        // An unset select is '' and "set per product" is 'OTHER': both mean "no
        // shipment-level default", so fall back to the origin country rather than
        // sending an empty country of manufacture (a customs hold).
        $raw_default_mfr = strtoupper(trim((string) ($settings['customs_default_country_of_manufacture'] ?? '')));
        $default_country_of_mfr = !$with_defaults ? '' : (($raw_default_mfr === '' || $raw_default_mfr === 'OTHER') ? strtoupper($from_country) : $raw_default_mfr);

        $parent = $product->get_parent_id() ? wc_get_product($product->get_parent_id()) : null;

        $hs = trim((string) $product->get_meta('_sureasship_hs_code'));
        if ($hs === '' && $parent) {
            $hs = trim((string) $parent->get_meta('_sureasship_hs_code'));
        }
        $mfr = strtoupper(trim((string) $product->get_meta('_sureasship_country_of_manufacture')));
        if ($mfr === '' && $parent) {
            $mfr = strtoupper(trim((string) $parent->get_meta('_sureasship_country_of_manufacture')));
        }

        $url = (string) $product->get_permalink();

        return [
            'description' => $product->get_name() ?: ($with_defaults ? ($default_description ?: 'Merchandise') : ''),
            'harmonized_code' => $hs !== '' ? $hs : ($default_hs_code !== '' ? $default_hs_code : null),
            'country_of_manufacture' => $mfr !== '' ? $mfr : $default_country_of_mfr,
            'sku' => self::catalog_key($product),
        ] + (preg_match('#^https?://#i', $url) ? ['product_url' => $url] : [])
          + $this->eu_product_ids($product, $parent)
          + $this->us_customs_answers($product, $parent);
    }

    /**
     * Send products to Sure As Ship's product catalog ("Send all products"): 1 to 200 per call.
     * Each answer says whether the product is stored and what it still needs. With $with_packing,
     * the call also names the store (`store`) and carries its packing, the very object /rates gets
     * (`packing`: the packing method and the ticked boxes), which replaces the boxes this store sent
     * before (2026-11-26).
     *
     * @param array<int,array<string,mixed>> $products The POST /products/customs shape
     * @return array|WP_Error
     */
    public function export_customs_products(array $products, bool $with_packing = false) {
        if (!$this->is_configured()) {
            return new WP_Error('not_configured', __('Enter your Sure As Ship API key and save the settings first.', 'sure-as-ship-for-woocommerce'));
        }
        $body = ['products' => array_values($products), 'store' => ['platform' => 'woocommerce', 'name' => home_url()]];
        if ($with_packing) {
            $body['packing'] = $this->build_packing_config();
        }
        return $this->request('POST', '/products/customs', $body, 60);
    }

    /**
     * The EU's product identifiers for a customs line (from 2026-11-01, on Canada Post
     * parcels to the EU countries whose duty is prepaid): the manufacturer's part or model
     * number (product meta, else the parent's) and the barcode (WooCommerce's own GTIN,
     * UPC, EAN or ISBN field, WC 9.2+). Each key is left out when blank. A barcode that is
     * not a real one is left out too, since Sure As Ship would refuse the booking for it
     * (422 EU_PRODUCT_IDS_REQUIRED); the SKU on every line already identifies the item.
     *
     * @param WC_Product $product
     * @param WC_Product|null|false $parent
     * @return array{manufacturer_part_number?: string, barcode?: string}
     */
    private function eu_product_ids($product, $parent): array {
        $ids = [];
        $part = self::clean_part_number((string) $product->get_meta(self::PART_NUMBER_META));
        if ($part === '' && $parent) {
            $part = self::clean_part_number((string) $parent->get_meta(self::PART_NUMBER_META));
        }
        if ($part !== '') {
            $ids['manufacturer_part_number'] = $part;
        }
        // The product's own barcode only: a variation's parent's is a different item's.
        $barcode = self::barcode_digits(self::product_barcode($product));
        if ($barcode !== '' && self::is_valid_barcode($barcode)) {
            $ids['barcode'] = $barcode;
        }
        return $ids;
    }

    /**
     * The barcode typed in WooCommerce's GTIN, UPC, EAN or ISBN field (WooCommerce 9.2+;
     * older versions have no such field), trimmed, as typed.
     *
     * @param WC_Product $product
     */
    public static function product_barcode($product): string {
        return method_exists($product, 'get_global_unique_id') ? trim((string) $product->get_global_unique_id()) : '';
    }

    /** A part or model number as Sure As Ship stores it: trimmed, single-spaced, at most 64 characters. */
    public static function clean_part_number(string $raw): string {
        $part = trim((string) preg_replace('/\s+/u', ' ', $raw));
        return mb_substr($part, 0, self::PART_NUMBER_MAX);
    }

    /** A barcode with its spaces and dashes removed, as Sure As Ship reads it. */
    public static function barcode_digits(string $raw): string {
        return (string) preg_replace('/[\s\-]+/', '', $raw);
    }

    /**
     * Whether a barcode is a real GTIN: 8, 12, 13 or 14 digits (EAN-8, UPC-A, EAN-13 or
     * ISBN-13, GTIN-14) whose last digit is the check digit. The same test as Sure As Ship's
     * (hub App\Support\EuProductIds::barcodeIsValid).
     */
    public static function is_valid_barcode(string $digits): bool {
        if (!preg_match('/^\d+$/', $digits) || !in_array(strlen($digits), [8, 12, 13, 14], true)) {
            return false;
        }
        $sum = 0;
        $weight = 3;
        for ($i = strlen($digits) - 2; $i >= 0; $i--) {
            $sum += (int) $digits[$i] * $weight;
            $weight = $weight === 3 ? 1 : 3;
        }
        return (10 - ($sum % 10)) % 10 === (int) substr($digits, -1);
    }

    /**
     * The product's U.S. customs answers (metals, regulated, cusma_qualifies), from the
     * product or else its parent. A question with no meta is not answered and its key is
     * left out, so the API keeps what it already has; "none" goes as an empty list.
     *
     * @param WC_Product $product
     * @param WC_Product|null|false $parent
     */
    private function us_customs_answers($product, $parent): array {
        $answers = [];
        foreach (['metals' => '_sureasship_metals', 'regulated' => '_sureasship_regulated', 'cusma_qualifies' => '_sureasship_cusma'] as $key => $meta) {
            $source = $product->meta_exists($meta) ? $product : ($parent && $parent->meta_exists($meta) ? $parent : null);
            if (!$source) {
                continue;
            }
            $value = $source->get_meta($meta);
            if ($key === 'cusma_qualifies') {
                if ($value === 'yes' || $value === 'no') {
                    $answers[$key] = $value === 'yes';
                }
            } elseif (is_array($value)) {
                $answers[$key] = array_values($value);
            }
        }
        return $answers;
    }

    /**
     * Customs commodities for a WooCommerce cart package's contents.
     *
     * @param array $contents WC_Cart package contents
     * @param float $to_base  shopper_to_base_factor(): restates the cart's values in the base currency
     */
    public function build_cart_commodities(array $contents, string $from_country, float $to_base = 1.0): array {
        $commodities = [];
        foreach ($contents as $item) {
            $product = $item['data'] ?? null;
            if (!$product || !$product->needs_shipping()) {
                continue;
            }
            $quantity = max(1, (int) ($item['quantity'] ?? 1));
            $unit_value = isset($item['line_subtotal']) ? (float) $item['line_subtotal'] / $quantity : 0.0;
            $commodities[] = $this->build_commodity($product, $quantity, self::to_base_amount($unit_value, $to_base), $from_country);
        }
        return $commodities;
    }

    /**
     * Build the packing config the server (CartPacker) uses: mode + the merchant's
     * configured boxes (already stored in inches/pounds) + defaults. Box-packing is
     * optional — without configured boxes the server falls back to single_box (R6).
     * Each box carries its id, name, max_weight (the most the packed box may weigh, the
     * box included; 0 = no limit) and empty_weight (the empty box with its packing
     * material, added to each parcel packed in it; 0 or missing = none).
     *
     * @return array{mode: string, custom_boxes: array, default_dims: array, default_weight: float}
     */
    public function build_packing_config(): array {
        $settings = get_option('woocommerce_sureasship_settings', []);
        [$default_dims, $default_weight_lb] = $this->get_defaults_in_inches_pounds();
        $boxes = [];
        foreach ((array) ($settings['boxes'] ?? []) as $box) {
            // Only boxes the merchant has switched on are packed into.
            if (!is_array($box) || empty($box['enabled'])) {
                continue;
            }
            // Already inches/pounds. Rounded as packing_unit() rounds a product (0.1 in, 0.001 lb),
            // so a product the same size as a box fits it: a 20 cm product went as 7.9 in and a
            // 20 cm box as 7.87 in, and fit nothing.
            $boxes[] = [
                'length' => round((float) ($box['length'] ?? 0), 1),
                'width' => round((float) ($box['width'] ?? 0), 1),
                'height' => round((float) ($box['height'] ?? 0), 1),
                'max_weight' => round((float) ($box['max_weight'] ?? 0), 3),
                'empty_weight' => round((float) ($box['empty_weight'] ?? 0), 3),
            ] + $box;
        }

        return [
            'mode' => $settings['packing_method'] ?? 'single_box',
            'custom_boxes' => $boxes,
            'default_dims' => $default_dims,
            'default_weight' => $default_weight_lb,
        ];
    }

    /**
     * Default package dimensions (inches) and weight (pounds) for products that
     * have none. Stored in inches and pounds regardless of the store's units, the
     * same as the Shopify connector, so an unconfigured product quotes the same
     * 12x8x6 in, 0.5 lb box on both.
     *
     * @return array{0: array{length: float, width: float, height: float}, 1: float}
     */
    public function get_defaults_in_inches_pounds(): array {
        $settings = get_option('woocommerce_sureasship_settings', []);
        $parts = array_map('floatval', explode('x', strtolower(str_replace(' ', '', (string) ($settings['default_dimensions'] ?? '12x8x6')))));
        $dims = (count($parts) === 3 && min($parts) > 0)
            ? ['length' => $parts[0], 'width' => $parts[1], 'height' => $parts[2]]
            : ['length' => 12.0, 'width' => 8.0, 'height' => 6.0];
        $weight = floatval($settings['default_weight'] ?? 0.5);
        return [$dims, $weight > 0 ? $weight : 0.5];
    }

    /**
     * Get display name for a carrier code
     *
     * @param string $carrier_code Carrier code
     * @return string Display name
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
     * Book a shipment
     *
     * @param array $shipment_data Shipment details
     * @return array|WP_Error
     */
    public function book_shipment(array $shipment_data) {
        return $this->request('POST', '/shipments', $shipment_data);
    }

    /**
     * Void a shipment
     *
     * @param string $shipment_id Shipment ID
     * @return array|WP_Error
     */
    public function void_shipment(string $shipment_id) {
        return $this->request('POST', "/shipments/{$shipment_id}/void");
    }

    /**
     * Get shipment details
     *
     * @param string $shipment_id Shipment ID
     * @param int $timeout Seconds; the order screen passes a short one.
     * @return array|WP_Error
     */
    public function get_shipment(string $shipment_id, int $timeout = 30) {
        return $this->request('GET', "/shipments/{$shipment_id}", [], $timeout);
    }

    /**
     * Track a shipment
     *
     * @param string $tracking_number Tracking number
     * @return array|WP_Error
     */
    public function track_shipment(string $tracking_number) {
        return $this->request('GET', "/tracking/{$tracking_number}");
    }

    /**
     * Ask the carrier for tracking now, as the web's "Refresh tracking" button does:
     * { refreshed, new_events, message, tracking }. Keyed by shipment id, not tracking
     * number (numbers repeat). 429 after 10 per shipment per 10 minutes.
     *
     * @param string $shipment_id Shipment ID
     * @return array|WP_Error
     */
    public function refresh_tracking(string $shipment_id) {
        return $this->request('POST', '/shipments/' . rawurlencode($shipment_id) . '/tracking/refresh');
    }

    /**
     * Get the list of customs documents attached to an international shipment.
     * Returns metadata + download URLs. Empty array if the shipment is domestic
     * or didn't have ETD enabled (carrier didn't auto-generate any).
     *
     * @param string $shipment_id Shipment ID
     * @return array|WP_Error
     */
    public function get_customs_documents(string $shipment_id) {
        return $this->request('GET', "/shipments/{$shipment_id}/customs-documents");
    }

    /**
     * Download a specific customs document as base64. Returns the PDF inline
     * (rather than streaming) because WP HTTP API normalises responses to
     * arrays. WooCommerce can re-encode for the admin to download.
     *
     * @param string $shipment_id Shipment ID
     * @param int    $doc_id      Customs document ID (from get_customs_documents)
     * @return array|WP_Error
     */
    public function get_customs_document(string $shipment_id, int $doc_id) {
        return $this->request('GET', "/shipments/{$shipment_id}/customs-documents/{$doc_id}?format=base64");
    }

    /**
     * Create a return label for a shipment
     *
     * @param string $shipment_id Shipment ID
     * @param string|null $service_code Optional service code override
     * @return array|WP_Error Return data or error
     */
    public function create_return_label(string $shipment_id, ?string $service_code = null) {
        $data = [];
        if ($service_code) {
            $data['service_code'] = $service_code;
        }
        return $this->request('POST', "/shipments/{$shipment_id}/return-label", $data);
    }

    /**
     * Create a return QR code for printerless returns
     *
     * @param string $shipment_id Shipment ID
     * @return array|WP_Error Return data or error
     */
    public function create_return_qr(string $shipment_id) {
        return $this->request('POST', "/shipments/{$shipment_id}/return-qr");
    }

    /**
     * Get return details
     *
     * @param string $return_id Return ID
     * @return array|WP_Error Return data or error
     */
    public function get_return(string $return_id) {
        return $this->request('GET', "/returns/{$return_id}");
    }

    /**
     * Get returns for a shipment
     *
     * @param string $shipment_id Shipment ID
     * @return array|WP_Error List of returns or error
     */
    public function get_returns_for_shipment(string $shipment_id) {
        return $this->request('GET', "/shipments/{$shipment_id}/returns");
    }

    /**
     * Void a return
     *
     * @param string $return_id Return ID
     * @return array|WP_Error
     */
    public function void_return(string $return_id) {
        return $this->request('DELETE', "/returns/{$return_id}");
    }

    /**
     * Get return label PDF URL
     *
     * @param string $return_id Return ID
     * @return string URL to download label
     */
    public function get_return_label_url(string $return_id): string {
        return $this->api_url . "/returns/{$return_id}/label";
    }

    /**
     * Get return QR code image URL
     *
     * @param string $return_id Return ID
     * @return string URL to download QR code
     */
    public function get_return_qr_url(string $return_id): string {
        return $this->api_url . "/returns/{$return_id}/qr";
    }

    /**
     * The street lines of an address for a rate request: address1 and address2 when
     * set, nothing when blank (the cart page's shipping calculator asks for no street).
     *
     * Given the street, the carrier (UPS) classifies the address as residential or
     * commercial itself and prices on its own answer, which is the one it bills.
     * Without it the quote rests on the API's residential default, so a business
     * address was quoted the residential price (UPS invoice 0000001G1245416).
     *
     * @return array{address1?: string, address2?: string}
     */
    public static function street_fields(array $address): array {
        return array_filter([
            'address1' => trim((string) ($address['address1'] ?? '')),
            'address2' => trim((string) ($address['address2'] ?? '')),
        ], static fn(string $line): bool => $line !== '');
    }

    /**
     * Normalize postal code
     */
    private function normalize_postal(string $postal): string {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $postal));
    }

    /**
     * Convert weight to target unit
     */
    private static function convert_weight(float $weight, string $to_unit = 'lb'): float {
        $wc_unit = get_option('woocommerce_weight_unit', 'kg');

        // Convert to kg first
        // The exact factors, the ones the box table converts with (SureAsShip_Box_Packer), so
        // a product and a box of the same weight in the store's units weigh the same.
        $kg = match($wc_unit) {
            'kg' => $weight,
            'g' => $weight / 1000,
            'lbs', 'lb' => $weight * 0.45359237,
            'oz' => $weight * 0.45359237 / 16,
            default => $weight,
        };

        // Convert to target
        return match($to_unit) {
            'kg' => round($kg, 3),
            'lb', 'lbs' => round($kg / 0.45359237, 3),
            default => round($kg, 3),
        };
    }

    /**
     * Convert dimension to target unit
     */
    private static function convert_dimension(float $dim, string $to_unit = 'in'): float {
        $wc_unit = get_option('woocommerce_dimension_unit', 'cm');

        // Convert to cm first
        $cm = match($wc_unit) {
            'cm' => $dim,
            'm' => $dim * 100,
            'mm' => $dim / 10,
            'in' => $dim * 2.54,
            'yd' => $dim * 91.44,
            default => $dim,
        };

        // Convert to target
        return match($to_unit) {
            'cm' => round($cm, 1),
            'in' => round($cm / 2.54, 1),
            default => round($cm, 1),
        };
    }

    /**
     * Log message
     */
    private function log(string $title, $data = null, string $level = 'info') {
        if (!class_exists('WC_Logger')) {
            return;
        }

        $logger = wc_get_logger();
        $context = ['source' => 'sureasship'];

        $message = $title;
        if ($data !== null) {
            $message .= ': ' . (is_array($data) || is_object($data) ? wp_json_encode($data) : $data);
        }

        $logger->log($level, $message, $context);
    }
}
