<?php
/**
 * Send all products to Sure As Ship (Jeff's "Export All"): sends every product's customs
 * answers straight to Sure As Ship's product catalog, with no file to download or upload
 * (POST /products/customs, 200 at a time), and shows what each one still needs.
 *
 * Why: Sure As Ship records a product's CUSMA claim with Zonos (Canada Post parcels to the
 * U.S.) on its catalog item, which used to exist only after the product's first booking.
 * Sending the catalog ahead lets the claim be set up before the first parcel, and the
 * answers tell the merchant which products are missing an HS code, a country, or a U.S.
 * customs answer. Each product is described by the same function as its order lines
 * (SureAsShip_API::product_customs_fields), with only its own answers: the store-wide
 * defaults would hide the very gaps this is meant to show.
 *
 * Since 2026-11-26 (hub plan catalogue-shipping-facts.md) each product also carries what it
 * ships as (its own weight, size and boxes, as checkout packs it), and each send names the store
 * and carries its packing method and ticked boxes once, so a shipment booked on the Sure As Ship
 * website is packed as the store packs it. Jeff's rule: one source per fact, the store; its next
 * send replaces what it sent before. What Sure As Ship says a product lacks to be packed is
 * listed apart from the customs answers.
 *
 * The last send's answers are kept in an option, so the list survives a trip to a
 * product's edit page; "Send these again" sends only the products on it.
 *
 * @package SureAsShip_WooCommerce
 */

defined('ABSPATH') || exit;

class SureAsShip_Catalog_Export {

    /** The last export's answers (not autoloaded). */
    public const OPTION = 'sureasship_catalog_export';

    /** Products per request: the most the endpoint takes. */
    public const PAGE_SIZE = 200;

    /** Products to send again in the background, and the job that sends them (queue_products). */
    public const QUEUE_OPTION = 'sureasship_catalog_queue';
    public const PRODUCT_HOOK = 'sureasship_catalog_send_products';

    /** At most this many products are listed on the settings page; all are checked again. */
    private const LIST_LIMIT = 100;

    /** Every product the products list shows under "All" (not trash, not auto-draft). */
    private const STATUSES = ['publish', 'private', 'draft', 'pending', 'future'];

    /** Never shipped themselves: a variable product ships as its variations. */
    private const SKIPPED_TYPES = ['variable', 'grouped', 'external'];

    public function __construct() {
        add_action('wp_ajax_sureasship_export_products', [$this, 'ajax_export']);
        add_action(self::PRODUCT_HOOK, [$this, 'run_queued']);
    }

    /**
     * One page of the store's product and variation ids, oldest first, so a product
     * added during an export lands on a later page rather than shifting the pages.
     *
     * @return array{ids: int[], total: int, pages: int}
     */
    public static function page_ids(int $page): array {
        $query = new WP_Query([
            'post_type'      => ['product', 'product_variation'],
            'post_status'    => self::STATUSES,
            'posts_per_page' => self::PAGE_SIZE,
            'paged'          => max(1, $page),
            'orderby'        => 'ID',
            'order'          => 'ASC',
            'fields'         => 'ids',
        ]);
        return [
            'ids'   => array_map('intval', $query->posts),
            'total' => (int) $query->found_posts,
            'pages' => (int) $query->max_num_pages,
        ];
    }

    /**
     * Whether a product is one an order line can ship: not a variable, grouped or
     * external product, not virtual, and not a variation of a deleted product.
     *
     * @param WC_Product|null|false $product
     */
    public static function exportable($product): bool {
        if (!$product instanceof WC_Product || in_array($product->get_type(), self::SKIPPED_TYPES, true)) {
            return false;
        }
        if ($product->is_type('variation')) {
            $parent_status = $product->get_parent_id() ? get_post_status($product->get_parent_id()) : false;
            if (!$parent_status || in_array($parent_status, ['trash', 'auto-draft'], true)) {
                return false;
            }
        }
        return $product->needs_shipping();
    }

    /** The id the endpoint echoes back: woo-<product id>, or woo-v<variation id>. */
    public static function external_id(WC_Product $product): string {
        return ($product->is_type('variation') ? 'woo-v' : 'woo-') . $product->get_id();
    }

    /**
     * One product in the endpoint's shape. A question the product has not answered goes
     * as null, which keeps what Sure As Ship already has. What the product ships as goes too
     * (weight_lb, length_in, width_in, height_in, own_boxes; SureAsShip_API::shipping_facts): the
     * values checkout packs it from, never the Default Weight or Default Dimensions, with null for
     * what it does not have. Those five are always sent, since Sure As Ship replaces all five on
     * each send (2026-11-26: one source per fact, the store). Three things differ from an order
     * line on purpose: the store-wide defaults are never sent (an HS code or country the
     * product lacks goes as null, so Sure As Ship can say it is missing); the barcode is
     * sent even when its check digit is wrong, so Sure As Ship can say so (an order line
     * drops it); and the product link only when it is https, the only kind Sure As Ship
     * stores.
     */
    public static function entry(SureAsShip_API $api, WC_Product $product): array {
        $fields = $api->product_customs_fields($product, '', false);
        $url = (string) ($fields['product_url'] ?? '');
        $barcode = SureAsShip_API::product_barcode($product);
        $country = (string) $fields['country_of_manufacture'];
        return [
            'external_id'              => self::external_id($product),
            'sku'                      => $fields['sku'],
            'name'                     => $fields['description'],
            'hs_code'                  => $fields['harmonized_code'],
            'country_of_origin'        => $country !== '' ? $country : null,
            'cusma_qualifies'          => $fields['cusma_qualifies'] ?? null,
            'metals'                   => $fields['metals'] ?? null,
            'regulated'                => $fields['regulated'] ?? null,
            'manufacturer_part_number' => $fields['manufacturer_part_number'] ?? null,
            'barcode'                  => $barcode !== '' ? $barcode : null,
            'product_url'              => stripos($url, 'https://') === 0 ? $url : null,
        ] + SureAsShip_API::shipping_facts($product);
    }

    /** The last export's answers, or an empty state. */
    public static function state(): array {
        $state = get_option(self::OPTION, []);
        return (is_array($state) ? $state : []) + self::empty_state();
    }

    private static function empty_state(): array {
        return [
            'run'               => '',
            'started_at'        => 0,
            'checked_at'        => 0,
            'complete'          => false,
            'products'          => [], // external_id => ['status' => ok|gaps|error, 'cusma' => cusma_status]
            'problems'          => [], // external_id => ['name', 'sku', 'status', 'gaps' => string[], 'error' => ?string]
            'certifier_missing' => false,
            'certifier_message' => null,
            'error'             => null,
            // What Sure As Ship says each product still needs to be packed (its weight or size),
            // kept apart from the customs answers: external_id => ['name', 'sku', 'gaps' => string[]].
            'shipping_problems' => [],
            // The answer to the store's packing (its method and ticked boxes), once sent:
            // ['mode' => ?string, 'boxes_saved' => int, 'skipped' => string[], 'saved' => bool].
            'packing'           => null,
        ];
    }

    /**
     * Fold one answer into the state: each product's status replaces its last one, and a
     * product now ok leaves the list.
     *
     * @param array<int,array<string,mixed>> $sent
     */
    public static function merge(array $state, array $sent, array $response): array {
        $answers = [];
        foreach ((array) ($response['results'] ?? []) as $result) {
            if (is_array($result) && isset($result['external_id'])) {
                $answers[(string) $result['external_id']] = $result;
            }
        }
        foreach ($sent as $entry) {
            $id = (string) $entry['external_id'];
            $result = $answers[$id] ?? null;
            $status = is_array($result) && in_array($result['status'] ?? '', ['ok', 'gaps', 'error'], true) ? (string) $result['status'] : 'error';
            $state['products'][$id] = ['status' => $status, 'cusma' => (string) ($result['cusma_status'] ?? 'not_claimed')];
            $state = self::merge_shipping($state, $id, $entry, $result);
            if ($status === 'ok') {
                unset($state['problems'][$id]);
                continue;
            }
            $gaps = [];
            foreach ((array) ($result['gaps'] ?? []) as $gap) {
                $message = is_array($gap) ? trim((string) ($gap['message'] ?? '')) : '';
                if ($message !== '') {
                    $gaps[] = $message;
                }
            }
            $error = null;
            if ($status === 'error') {
                $error = is_array($result) && is_array($result['error'] ?? null) && trim((string) ($result['error']['message'] ?? '')) !== ''
                    ? trim((string) $result['error']['message'])
                    : __('Sure As Ship did not answer for this product. Send it again.', 'sure-as-ship-for-woocommerce');
            }
            $state['problems'][$id] = [
                'name'   => (string) $entry['name'],
                'sku'    => (string) ($result['sku'] ?? $entry['sku']),
                'status' => $status,
                'gaps'   => $gaps,
                'error'  => $error,
            ];
        }
        $state['certifier_missing'] = !empty($response['certifier_missing']);
        $message = trim((string) ($response['certifier_message'] ?? ''));
        $state['certifier_message'] = $message !== '' ? $message : null;
        return $state;
    }

    /**
     * Fold one product's shipping answer into the state: Sure As Ship's words for what it still
     * needs to be packed (shipping_gaps), as-is. A hub from before 2026-11-26 answers no
     * shipping_gaps, and then nothing is said about the product's weight or size.
     *
     * @param array<string,mixed>      $entry  What was sent
     * @param array<string,mixed>|null $result Its answer
     */
    private static function merge_shipping(array $state, string $id, array $entry, ?array $result): array {
        if (!is_array($result) || !array_key_exists('shipping_gaps', $result)) {
            unset($state['shipping_problems'][$id]);
            return $state;
        }
        $gaps = [];
        foreach ((array) $result['shipping_gaps'] as $gap) {
            $message = is_array($gap) ? trim((string) ($gap['message'] ?? '')) : '';
            if ($message !== '' && !in_array($message, $gaps, true)) {
                $gaps[] = $message;
            }
        }
        if ($gaps === []) {
            unset($state['shipping_problems'][$id]);
        } else {
            $state['shipping_problems'][$id] = [
                'name' => (string) $entry['name'],
                'sku'  => (string) ($result['sku'] ?? $entry['sku']),
                'gaps' => $gaps,
            ];
        }
        return $state;
    }

    /**
     * What Sure As Ship did with the store's packing (its method and ticked boxes): how many
     * boxes it saved, and each box it did not, named as on the settings page with its words.
     *
     * @param array<string,mixed> $sent     The packing object sent (build_packing_config)
     * @param mixed               $answer   The answer's `packing`
     */
    public static function packing_state($sent, $answer): array {
        $answer = is_array($answer) ? $answer : [];
        $boxes = array_values((array) ($sent['custom_boxes'] ?? []));
        $skipped = [];
        foreach ((array) ($answer['boxes_skipped'] ?? []) as $skip) {
            $message = is_array($skip) ? trim((string) ($skip['message'] ?? '')) : '';
            if ($message === '') {
                continue;
            }
            $index = is_numeric($skip['index'] ?? null) ? (int) $skip['index'] : -1;
            $name = trim((string) ($boxes[$index]['name'] ?? ''));
            $skipped[] = $name !== ''
                /* translators: 1: the box's name, 2: what Sure As Ship says is wrong with it */
                ? sprintf(__('“%1$s” was not saved: %2$s', 'sure-as-ship-for-woocommerce'), $name, $message)
                /* translators: %s: what Sure As Ship says is wrong with the box */
                : sprintf(__('A box was not saved: %s', 'sure-as-ship-for-woocommerce'), $message);
        }
        return [
            'answered'    => $answer !== [],
            'mode'        => is_string($answer['mode'] ?? null) ? $answer['mode'] : null,
            'boxes_saved' => max(0, (int) ($answer['boxes_saved'] ?? 0)),
            'skipped'     => $skipped,
            'saved'       => !empty($answer['saved']),
        ];
    }

    /** Forget a product that is gone or no longer ships (Check again found it so). */
    private static function forget(array $state, int $product_id): array {
        foreach (['woo-' . $product_id, 'woo-v' . $product_id] as $id) {
            unset($state['products'][$id], $state['problems'][$id], $state['shipping_problems'][$id]);
        }
        return $state;
    }

    /**
     * AJAX: one step of an export. mode "all" sends page `page` of the whole catalog (page 1
     * starts a new export, later pages carry its `run`); mode "ids" sends up to 200 of the
     * listed products again.
     */
    public function ajax_export(): void {
        check_ajax_referer('sureasship_nonce', 'nonce');
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => __('Permission denied.', 'sure-as-ship-for-woocommerce')], 403);
        }
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
        $mode = isset($_POST['mode']) && sanitize_key(wp_unslash($_POST['mode'])) === 'ids' ? 'ids' : 'all';
        $page = isset($_POST['page']) ? max(1, absint(wp_unslash($_POST['page']))) : 1;
        $run = isset($_POST['run']) ? sanitize_key(wp_unslash($_POST['run'])) : '';
        $posted_ids = isset($_POST['ids']) ? array_map('absint', (array) wp_unslash($_POST['ids'])) : [];
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        $api = SureAsShip()->api;
        if (!$api instanceof SureAsShip_API || !$api->is_configured()) {
            wp_send_json_error(['message' => __('Enter your Sure As Ship API key and save the settings first.', 'sure-as-ship-for-woocommerce')]);
        }

        $state = self::state();
        $total = 0;
        $next_page = 0;
        if ($mode === 'all') {
            if ($page === 1) {
                $state = ['run' => str_replace('-', '', wp_generate_uuid4()), 'started_at' => time()] + self::empty_state();
            } elseif ($run === '' || $run !== $state['run']) {
                wp_send_json_error(['message' => __('Another send started in the meantime. Choose Send all products to Sure As Ship to start again.', 'sure-as-ship-for-woocommerce')]);
            }
            $chunk = self::page_ids($page);
            $ids = $chunk['ids'];
            $total = $chunk['total'];
            $next_page = $page < $chunk['pages'] ? $page + 1 : 0;
        } else {
            $ids = array_slice(array_values(array_filter(array_unique($posted_ids))), 0, self::PAGE_SIZE);
        }

        $entries = [];
        foreach ($ids as $id) {
            $product = wc_get_product($id);
            if (!self::exportable($product)) {
                $state = self::forget($state, $id);
                continue;
            }
            $entries[] = self::entry($api, $product);
        }

        if ($entries !== []) {
            // The store's packing goes once per send, with its first request that carries products
            // (and with each "Send these again"): it replaces the boxes this store sent before.
            $with_packing = $mode === 'ids' || empty($state['packing']);
            $response = $api->export_customs_products($entries, $with_packing);
            if (is_wp_error($response)) {
                $data = $response->get_error_data();
                $state['error'] = is_array($data) && trim((string) ($data['message'] ?? '')) !== '' ? trim((string) $data['message']) : $response->get_error_message();
                $state['complete'] = false;
                self::save($state);
                wp_send_json_error(['message' => $state['error'], 'html' => self::results_html($state)]);
            }
            $state = self::merge($state, $entries, $response);
            if ($with_packing) {
                $state['packing'] = self::packing_state($api->build_packing_config(), $response['packing'] ?? null);
            }
        }

        $state['error'] = null;
        $state['checked_at'] = time();
        if ($mode === 'all' && $next_page === 0) {
            $state['complete'] = true;
        }
        self::save($state);

        $done = $mode === 'ids' || $next_page === 0;
        wp_send_json_success([
            'run'       => $state['run'],
            'next_page' => $next_page,
            'checked'   => $mode === 'all' ? min($page * self::PAGE_SIZE, $total) : count($ids),
            'total'     => $total,
            'summary'   => $done ? self::summary_text($state) : '',
            'html'      => $done ? self::results_html($state) : '',
        ]);
    }

    private static function save(array $state): void {
        update_option(self::OPTION, $state, false);
    }

    /**
     * Products whose weight or size was saved from the Book dialog: send those again in the
     * background, so Sure As Ship's catalogue does not stay behind until the next Send all
     * (Jeff, 2026-11-30). Only on a store that has sent its products before: one that never did
     * has no copy there to keep up.
     *
     * @param list<int> $ids
     */
    public static function queue_products(array $ids): void {
        if ($ids === [] || empty(self::state()['started_at']) || !function_exists('as_enqueue_async_action') || !function_exists('as_next_scheduled_action')) {
            return;
        }
        $queue = array_values(array_unique(array_merge(array_map('intval', (array) get_option(self::QUEUE_OPTION, [])), array_map('intval', $ids))));
        update_option(self::QUEUE_OPTION, $queue, false);
        if (!as_next_scheduled_action(self::PRODUCT_HOOK, [], 'sureasship')) {
            as_enqueue_async_action(self::PRODUCT_HOOK, [], 'sureasship');
        }
    }

    /**
     * The background send: up to 200 queued products, without the store's packing (that goes
     * with a send the merchant asks for). Not sent when Sure As Ship does not answer: kept for
     * the next save or Send all.
     */
    public function run_queued(): void {
        $queue = array_values(array_unique(array_filter(array_map('intval', (array) get_option(self::QUEUE_OPTION, [])))));
        $api = SureAsShip()->api;
        if ($queue === [] || !$api instanceof SureAsShip_API || !$api->is_configured()) {
            delete_option(self::QUEUE_OPTION);
            return;
        }
        $entries = [];
        $batch = array_slice($queue, 0, self::PAGE_SIZE);
        foreach ($batch as $id) {
            $product = wc_get_product($id);
            if (self::exportable($product)) {
                $entries[] = self::entry($api, $product);
            }
        }
        if ($entries !== []) {
            $response = $api->export_customs_products($entries);
            if (is_wp_error($response)) {
                return;
            }
            self::save(self::merge(self::state(), $entries, $response));
        }
        $rest = array_slice($queue, self::PAGE_SIZE);
        if ($rest === []) {
            delete_option(self::QUEUE_OPTION);
            return;
        }
        update_option(self::QUEUE_OPTION, $rest, false);
        if (function_exists('as_enqueue_async_action')) {
            as_enqueue_async_action(self::PRODUCT_HOOK, [], 'sureasship');
        }
    }

    /** @return array{ok: int, gaps: int, error: int, waiting: int, recorded: int} */
    private static function counts(array $state): array {
        $counts = ['ok' => 0, 'gaps' => 0, 'error' => 0, 'waiting' => 0, 'recorded' => 0];
        foreach ($state['products'] as $product) {
            $status = (string) ($product['status'] ?? '');
            if (isset($counts[$status])) {
                $counts[$status]++;
            }
            $cusma = (string) ($product['cusma'] ?? '');
            if ($cusma === 'waiting_for_zonos') {
                $counts['waiting']++;
            } elseif ($cusma === 'recorded') {
                $counts['recorded']++;
            }
        }
        return $counts;
    }

    /** One sentence for the status line when an export or a check finishes. */
    public static function summary_text(array $state): string {
        $c = self::counts($state);
        $sent = $c['ok'] + $c['gaps'] + $c['error'];
        if ($c['error'] > 0) {
            return sprintf(
                /* translators: 1: products sent, 2: of them, saved with nothing missing, 3: saved but needing answers, 4: not saved */
                _n('%1$d product sent: %2$d complete, %3$d need answers, %4$d not saved.', '%1$d products sent: %2$d complete, %3$d need answers, %4$d not saved.', $sent, 'sure-as-ship-for-woocommerce'),
                $sent,
                $c['ok'],
                $c['gaps'],
                $c['error']
            );
        }
        return sprintf(
            /* translators: 1: products sent, 2: of them, saved with nothing missing, 3: saved but needing answers */
            _n('%1$d product sent: %2$d complete, %3$d need answers.', '%1$d products sent: %2$d complete, %3$d need answers.', $sent, 'sure-as-ship-for-woocommerce'),
            $sent,
            $c['ok'],
            $c['gaps']
        );
    }

    /** The settings field: the button, a status line, and the last export's answers. */
    public static function panel_html(string $labelled_by): string {
        ob_start();
        ?>
        <div class="sureasship-catalog-export" role="group" aria-labelledby="<?php echo esc_attr($labelled_by); ?>">
            <button type="button" class="button button-secondary sureasship-export-products"><?php esc_html_e('Send all products to Sure As Ship', 'sure-as-ship-for-woocommerce'); ?></button>
            <p class="description"><?php esc_html_e('Sends every product\'s customs answers, weight, size and own boxes straight to your Sure As Ship product catalog, with your packing method and ticked boxes, so a CUSMA claim can be set up before its first parcel to the U.S. and a shipment booked on the Sure As Ship website is packed as your checkout packs it. Only each product\'s own answers and measurements are sent, never the defaults, and Sure As Ship answers with anything a product still needs.', 'sure-as-ship-for-woocommerce'); ?></p>
            <p class="sureasship-export-status" role="status" aria-live="polite"></p>
            <div class="sureasship-export-results"><?php echo self::results_html(self::state()); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in results_html(). ?></div>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    /** The last export's answers, escaped. Empty before the first export. */
    public static function results_html(array $state): string {
        if (empty($state['started_at'])) {
            return '';
        }
        $c = self::counts($state);
        ob_start();

        echo '<h4 class="sureasship-export-heading" tabindex="-1">';
        echo esc_html(sprintf(
            /* translators: %s: date and time products were last sent */
            __('Last sent %s', 'sure-as-ship-for-woocommerce'),
            wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) ($state['checked_at'] ?: $state['started_at']))
        ));
        echo '</h4>';
        echo '<p>' . esc_html(self::summary_text($state)) . '</p>';

        if (!empty($state['error'])) {
            echo '<div class="notice notice-error inline"><p>' . esc_html(sprintf(
                /* translators: %s: the error Sure As Ship or the connection gave */
                __('Sending stopped: %s Products sent before it stopped are counted above. Choose Send all products to Sure As Ship to try again.', 'sure-as-ship-for-woocommerce'),
                rtrim((string) $state['error'], '.') . '.'
            )) . '</p></div>';
        } elseif (empty($state['complete'])) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html__('The last send did not finish, so some products were not sent. Choose Send all products to Sure As Ship to send them all.', 'sure-as-ship-for-woocommerce') . '</p></div>';
        }

        if ($c['waiting'] > 0 || $c['recorded'] > 0) {
            echo '<p>' . esc_html(sprintf(
                /* translators: 1: products whose CUSMA claim Sure As Ship has yet to record with Zonos, 2: products already recorded */
                __('CUSMA: %1$d waiting for Sure As Ship to record the claim, %2$d recorded.', 'sure-as-ship-for-woocommerce'),
                $c['waiting'],
                $c['recorded']
            )) . '</p>';
        }

        if (!empty($state['certifier_missing']) && !empty($state['certifier_message'])) {
            $api = SureAsShip()->api;
            echo '<div class="notice notice-warning inline"><p>' . esc_html((string) $state['certifier_message']);
            if ($api instanceof SureAsShip_API) {
                echo ' <a href="' . esc_url($api->dashboard_url('/user/company/certifier')) . '" target="_blank" rel="noopener noreferrer">' .
                     esc_html__('Add your CUSMA certifier in Sure As Ship', 'sure-as-ship-for-woocommerce') . '</a>';
            }
            echo '</p></div>';
        }

        $packing = is_array($state['packing'] ?? null) ? $state['packing'] : null;
        if ($packing !== null && !empty($packing['answered'])) {
            if (empty($packing['saved'])) {
                echo '<div class="notice notice-warning inline"><p>' . esc_html__('Your packing method and boxes could not be saved on Sure As Ship. Choose Send all products to Sure As Ship to try again.', 'sure-as-ship-for-woocommerce') . '</p></div>';
            } else {
                $saved = (int) ($packing['boxes_saved'] ?? 0);
                echo '<p>' . esc_html(sprintf(
                    /* translators: %d: number of ticked boxes Sure As Ship saved */
                    _n('Packing sent: your packing method and %d ticked box.', 'Packing sent: your packing method and %d ticked boxes.', $saved, 'sure-as-ship-for-woocommerce'),
                    $saved
                )) . '</p>';
            }
            $skipped = array_filter((array) ($packing['skipped'] ?? []), 'is_string');
            if ($skipped !== []) {
                echo '<ul class="sureasship-export-boxes-skipped">';
                foreach ($skipped as $line) {
                    echo '<li>' . esc_html($line) . '</li>';
                }
                echo '</ul>';
            }
        }

        $problems = (array) $state['problems'];
        if ($problems !== []) {
            echo '<h4>' . esc_html(sprintf(
                /* translators: %d: number of products */
                _n('%d product needs answers', '%d products need answers', count($problems), 'sure-as-ship-for-woocommerce'),
                count($problems)
            )) . '</h4>';
            echo '<p>' . esc_html__('Answer them on each product\'s page, then choose Send these again.', 'sure-as-ship-for-woocommerce') . '</p>';
            echo self::problems_list_html($problems, 'sureasship-export-problems'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in problems_list_html().
        }

        // What each product still needs to be packed, kept apart from the customs answers.
        $shipping = (array) ($state['shipping_problems'] ?? []);
        if ($shipping !== []) {
            echo '<h4>' . esc_html(sprintf(
                /* translators: %d: number of products */
                _n('%d product needs a weight or size', '%d products need a weight or size', count($shipping), 'sure-as-ship-for-woocommerce'),
                count($shipping)
            )) . '</h4>';
            echo '<p>' . esc_html__('Sure As Ship packs a shipment booked on its website from each product\'s weight and size, as your checkout does. Add them on each product\'s Shipping tab, then choose Send these again.', 'sure-as-ship-for-woocommerce') . '</p>';
            echo self::problems_list_html($shipping, 'sureasship-export-shipping-problems'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in problems_list_html().
        }

        if ($problems !== [] || $shipping !== []) {
            $product_ids = array_values(array_unique(array_map(static fn($external_id) => (int) preg_replace('/^woo-v?/', '', (string) $external_id), array_merge(array_keys($problems), array_keys($shipping)))));
            echo '<button type="button" class="button button-secondary sureasship-export-recheck" data-ids="' . esc_attr(implode(',', $product_ids)) . '">' .
                 esc_html__('Send these again', 'sure-as-ship-for-woocommerce') . '</button>';
        }

        return (string) ob_get_clean();
    }

    /** A list of products that need something, the first LIST_LIMIT of them, escaped. */
    private static function problems_list_html(array $problems, string $class): string {
        $html = '<ul class="' . esc_attr($class) . '">';
        foreach (array_slice($problems, 0, self::LIST_LIMIT, true) as $id => $problem) {
            $html .= '<li>' . self::problem_html((string) $id, (array) $problem) . '</li>';
        }
        $html .= '</ul>';
        if (count($problems) > self::LIST_LIMIT) {
            $html .= '<p>' . esc_html(sprintf(
                /* translators: 1: products listed, 2: products that need attention */
                __('Showing the first %1$d of %2$d. Send these again sends all %2$d.', 'sure-as-ship-for-woocommerce'),
                self::LIST_LIMIT,
                count($problems)
            )) . '</p>';
        }
        return $html;
    }

    /** One listed product: its name (linked to where it is edited), SKU and what it needs. */
    private static function problem_html(string $external_id, array $problem): string {
        $product_id = (int) preg_replace('/^woo-v?/', '', $external_id);
        // A variation is edited on its parent's page (the Variations tab).
        $product = wc_get_product($product_id);
        $edit_id = $product instanceof WC_Product && $product->get_parent_id() ? $product->get_parent_id() : $product_id;
        $name = (string) ($problem['name'] ?? '');

        $html = $product instanceof WC_Product
            ? '<a href="' . esc_url(admin_url('post.php?post=' . $edit_id . '&action=edit')) . '">' . esc_html($name) . '</a>'
            : esc_html($name);
        $sku = (string) ($problem['sku'] ?? '');
        if ($sku !== '') {
            /* translators: %s: product SKU */
            $html .= ' <span class="sureasship-export-sku">' . esc_html(sprintf(__('(SKU %s)', 'sure-as-ship-for-woocommerce'), $sku)) . '</span>';
        }
        if (($problem['status'] ?? '') === 'error') {
            $html .= ' <strong>' . esc_html__('Not saved:', 'sure-as-ship-for-woocommerce') . '</strong> ' . esc_html((string) ($problem['error'] ?? ''));
        }
        $gaps = array_filter((array) ($problem['gaps'] ?? []), 'is_string');
        if ($gaps !== []) {
            $html .= '<ul>';
            foreach ($gaps as $gap) {
                $html .= '<li>' . esc_html($gap) . '</li>';
            }
            $html .= '</ul>';
        }
        return $html;
    }
}
