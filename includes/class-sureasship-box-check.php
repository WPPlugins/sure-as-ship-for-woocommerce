<?php
/**
 * Products that fit none of the ticked boxes (Blaine, shipment 257, 2026-11-23).
 *
 * Under "Pack into my boxes", a product that fits none of the merchant's ticked boxes
 * ships at its own size and weight, with no box weight, and the carrier bills what it
 * measures. That used to happen silently. Now the merchant is told:
 *
 * - on the settings page: every product that ships is checked against the ticked boxes
 *   (by hand, and by itself after a save that changes the boxes or the packing settings),
 *   and the ones that fit none are listed;
 * - when a product is saved: that product is checked in the background;
 * - on every WooCommerce screen where it can be acted on: a notice while any are listed;
 * - in the Book dialog, and in an order note and the Sure As Ship box after booking: from
 *   the packages Sure As Ship packed (box_id, unboxed_reason, item_ref).
 *
 * Whether a product fits is always Sure As Ship's answer (POST /packing/check, the same
 * rule its packer uses at checkout and at booking). The plugin keeps no copy of the rule.
 *
 * @package SureAsShip_WooCommerce
 */

defined('ABSPATH') || exit;

class SureAsShip_Box_Check {

    /** The last check's answers (not autoloaded). */
    public const OPTION = 'sureasship_box_check';

    /** Set when a save changed the boxes or packing settings: the settings page checks again by itself. */
    public const DUE_OPTION = 'sureasship_box_check_due';

    /** Products saved since, waiting for the background check. */
    public const QUEUE_OPTION = 'sureasship_box_check_queue';

    /** The background check of saved products (Action Scheduler). */
    public const PRODUCT_HOOK = 'sureasship_box_check_products';

    /** Units per request: the most the endpoint takes. */
    public const PAGE_SIZE = 200;

    /** At most this many products are listed. */
    private const LIST_LIMIT = 100;

    /** The settings that change what a product is packed as. */
    private const PACKING_SETTINGS = ['packing_method', 'boxes', 'default_weight', 'default_dimensions'];

    /** Where the notice can be acted on: the products, the orders, the settings and Plugins. */
    private const NOTICE_SCREENS = ['plugins', 'woocommerce_page_wc-settings', 'woocommerce_page_wc-orders', 'edit-shop_order', 'shop_order', 'edit-product', 'product'];

    public function __construct() {
        add_action('wp_ajax_sureasship_check_boxes', [$this, 'ajax_check']);
        add_action(self::PRODUCT_HOOK, [$this, 'run_queued']);
        foreach (['woocommerce_new_product', 'woocommerce_update_product', 'woocommerce_new_product_variation', 'woocommerce_update_product_variation'] as $hook) {
            add_action($hook, [$this, 'queue_product'], 10, 1);
        }
        if (is_admin()) {
            add_action('admin_notices', [$this, 'admin_notice']);
        }
    }

    // ------------------------------------------------------------------
    // When to check
    // ------------------------------------------------------------------

    /** The store-wide settings. */
    private static function settings(): array {
        $settings = get_option('woocommerce_sureasship_settings', []);
        return is_array($settings) ? $settings : [];
    }

    /** Whether "Pack into my boxes" is the packing method. */
    public static function packs_into_boxes(?array $settings = null): bool {
        return (($settings ?? self::settings())['packing_method'] ?? 'single_box') === 'box_packing';
    }

    /** Whether any box is ticked. */
    public static function has_ticked_box(?array $settings = null): bool {
        foreach ((array) (($settings ?? self::settings())['boxes'] ?? []) as $box) {
            if (is_array($box) && !empty($box['enabled'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * After the settings page saves: when the boxes or a packing setting changed, the last
     * answers no longer hold, so they are dropped, and under "Pack into my boxes" with a box
     * ticked the page checks every product again as soon as it reloads.
     */
    public static function after_settings_save(array $before, array $after): void {
        $changed = false;
        foreach (self::PACKING_SETTINGS as $key) {
            if (wp_json_encode($before[$key] ?? null) !== wp_json_encode($after[$key] ?? null)) {
                $changed = true;
                break;
            }
        }
        if (!$changed) {
            return;
        }
        delete_option(self::OPTION);
        delete_option(self::QUEUE_OPTION);
        if (self::packs_into_boxes($after) && self::has_ticked_box($after)) {
            update_option(self::DUE_OPTION, 1, false);
        } else {
            delete_option(self::DUE_OPTION);
        }
    }

    /**
     * A product was saved (its size or weight may have changed): check it in the background,
     * with every other product saved meanwhile, 200 to a request. Only under "Pack into my
     * boxes" with a box ticked, and with an API key.
     *
     * @param int $product_id
     */
    public function queue_product($product_id): void {
        $product_id = (int) $product_id;
        if ($product_id <= 0 || !self::packs_into_boxes() || !self::has_ticked_box()
            || !function_exists('as_enqueue_async_action') || !function_exists('as_next_scheduled_action')) {
            return;
        }
        $api = SureAsShip()->api;
        if (!$api instanceof SureAsShip_API || !$api->is_configured()) {
            return;
        }
        $queue = array_map('intval', (array) get_option(self::QUEUE_OPTION, []));
        if (!in_array($product_id, $queue, true)) {
            $queue[] = $product_id;
            update_option(self::QUEUE_OPTION, $queue, false);
        }
        if (!as_next_scheduled_action(self::PRODUCT_HOOK, [], 'sureasship')) {
            as_enqueue_async_action(self::PRODUCT_HOOK, [], 'sureasship');
        }
    }

    /** The background check: up to 200 queued products, then the next 200 in a job of its own. */
    public function run_queued(): void {
        $queue = array_values(array_unique(array_map('intval', (array) get_option(self::QUEUE_OPTION, []))));
        if ($queue === []) {
            return;
        }
        $api = SureAsShip()->api;
        if (!self::packs_into_boxes() || !self::has_ticked_box() || !$api instanceof SureAsShip_API || !$api->is_configured()) {
            delete_option(self::QUEUE_OPTION);
            return;
        }

        // A variable product ships as its variations, which take its size and weight when
        // they have none of their own: check those.
        $ids = [];
        foreach ($queue as $id) {
            $product = wc_get_product($id);
            $ids = array_merge($ids, $product instanceof WC_Product && $product->is_type('variable') ? array_map('intval', $product->get_children()) : [$id]);
        }
        $ids = array_values(array_unique($ids));
        $batch = array_slice($ids, 0, self::PAGE_SIZE);
        $rest = array_slice($ids, self::PAGE_SIZE);

        $state = self::check_ids($api, self::state(), $batch);
        if (empty($state['error'])) {
            self::save($state);
        }
        // Left queued when Sure As Ship could not answer, so the next save tries again.
        if ($rest !== [] || !empty($state['error'])) {
            update_option(self::QUEUE_OPTION, !empty($state['error']) ? $ids : $rest, false);
            if ($rest !== [] && empty($state['error']) && function_exists('as_enqueue_async_action')) {
                as_enqueue_async_action(self::PRODUCT_HOOK, [], 'sureasship');
            }
        } else {
            delete_option(self::QUEUE_OPTION);
        }
    }

    // ------------------------------------------------------------------
    // The check
    // ------------------------------------------------------------------

    /** The last check's answers, or an empty state. */
    public static function state(): array {
        $state = get_option(self::OPTION, []);
        return (is_array($state) ? $state : []) + self::empty_state();
    }

    private static function empty_state(): array {
        return [
            'run'        => '',
            'started_at' => 0,
            'checked_at' => 0,
            'complete'   => false,
            'checked'    => 0, // products checked by the last full check
            'last_units' => 0,
            'problems'   => [], // ref => ['product_id', 'reason']
            'error'      => null,
        ];
    }

    private static function save(array $state): void {
        update_option(self::OPTION, $state, false);
    }

    /**
     * Check these products and fold the answers in: one that fits leaves the list, one that
     * fits no ticked box joins it, one that no longer ships is forgotten. On a failed request
     * the state carries the error and nothing else changes.
     *
     * @param int[] $ids
     */
    private static function check_ids(SureAsShip_API $api, array $state, array $ids): array {
        $units = [];
        foreach ($ids as $id) {
            $product = wc_get_product($id);
            if (!SureAsShip_Catalog_Export::exportable($product)) {
                unset($state['problems']['woo-' . $id], $state['problems']['woo-v' . $id]);
                continue;
            }
            $units[] = $api->packing_unit($product);
        }
        $state['last_units'] = 0;
        if ($units === []) {
            $state['error'] = null;
            return $state;
        }

        $response = $api->check_packing($units);
        if (is_wp_error($response)) {
            $data = $response->get_error_data();
            $state['error'] = is_array($data) && trim((string) ($data['message'] ?? '')) !== '' ? trim((string) $data['message']) : $response->get_error_message();
            return $state;
        }

        $answers = [];
        foreach ((array) ($response['results'] ?? []) as $result) {
            if (is_array($result) && isset($result['ref'])) {
                $answers[(string) $result['ref']] = $result;
            }
        }
        foreach ($units as $unit) {
            $ref = $unit['ref'];
            $result = $answers[$ref] ?? null;
            if (!is_array($result) || !array_key_exists('fits', $result)) {
                continue; // Not answered: keep what the last check said.
            }
            if ($result['fits'] === true) {
                unset($state['problems'][$ref]);
                continue;
            }
            $product = SureAsShip_API::product_for_ref($ref);
            $state['problems'][$ref] = [
                'product_id' => $product ? $product->get_id() : 0,
                'reason'     => is_string($result['reason'] ?? null) ? $result['reason'] : '',
            ];
        }
        $state['last_units'] = count($units);
        $state['error'] = null;
        return $state;
    }

    /**
     * AJAX: one page of the whole catalog (page 1 starts a new check, later pages carry its
     * `run`), checked against the boxes ticked as last saved.
     */
    public function ajax_check(): void {
        check_ajax_referer('sureasship_nonce', 'nonce');
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => __('Permission denied.', 'sure-as-ship-for-woocommerce')], 403);
        }
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
        $page = isset($_POST['page']) ? max(1, absint(wp_unslash($_POST['page']))) : 1;
        $run = isset($_POST['run']) ? sanitize_key(wp_unslash($_POST['run'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        $api = SureAsShip()->api;
        if (!$api instanceof SureAsShip_API || !$api->is_configured()) {
            wp_send_json_error(['message' => __('Enter your Sure As Ship API key and save the settings first.', 'sure-as-ship-for-woocommerce')]);
        }
        if (!self::has_ticked_box()) {
            wp_send_json_error(['message' => __('No box is ticked. Tick the boxes you ship in under Box Sizes, save, then check again.', 'sure-as-ship-for-woocommerce')]);
        }

        $state = self::state();
        if ($page === 1) {
            delete_option(self::DUE_OPTION);
            delete_option(self::QUEUE_OPTION);
            $state = ['run' => str_replace('-', '', wp_generate_uuid4()), 'started_at' => time()] + self::empty_state();
        } elseif ($run === '' || $run !== $state['run']) {
            wp_send_json_error(['message' => __('Another check started in the meantime. Choose Check products against my boxes to start again.', 'sure-as-ship-for-woocommerce')]);
        }

        $chunk = SureAsShip_Catalog_Export::page_ids($page);
        $next_page = $page < $chunk['pages'] ? $page + 1 : 0;
        $state = self::check_ids($api, $state, $chunk['ids']);
        if (!empty($state['error'])) {
            $state['complete'] = false;
            self::save($state);
            wp_send_json_error(['message' => $state['error'], 'html' => self::results_html($state)]);
        }
        $state['checked'] = (int) $state['checked'] + (int) ($state['last_units'] ?? 0);
        $state['checked_at'] = time();
        if ($next_page === 0) {
            $state['complete'] = true;
        }
        self::save($state);

        wp_send_json_success([
            'run'       => $state['run'],
            'next_page' => $next_page,
            'checked'   => min($page * SureAsShip_Catalog_Export::PAGE_SIZE, $chunk['total']),
            'total'     => $chunk['total'],
            'summary'   => $next_page === 0 ? self::summary_text($state) : '',
            'html'      => $next_page === 0 ? self::results_html($state) : '',
        ]);
    }

    // ------------------------------------------------------------------
    // What the merchant is told
    // ------------------------------------------------------------------

    /**
     * One order line for a product that fits no ticked box (Jeff, 2026-11-23: one sentence per
     * product, naming the reason, the size and the weight). Plain text.
     *
     * @param string $reason too_large | too_heavy | anything else (Sure As Ship's unboxed_reason)
     */
    public static function unboxed_sentence(string $reason, string $name, string $size, string $weight): string {
        switch ($reason) {
            case 'too_large':
                /* translators: 1: product name, 2: its size, e.g. 60 × 40 × 20 cm, 3: its weight, e.g. 3 kg */
                $text = __('%1$s is bigger than every ticked box, so it ships at its own size, %2$s, and weight, %3$s, with no box weight. Add and tick a box it fits under Box Sizes in the Sure As Ship settings, or correct its size.', 'sure-as-ship-for-woocommerce');
                break;
            case 'too_heavy':
                /* translators: 1: product name, 2: its size, e.g. 60 × 40 × 20 cm, 3: its weight, e.g. 3 kg */
                $text = __('%1$s fits a ticked box by size but is too heavy for it once the box\'s Empty Weight is added, so it ships at its own size, %2$s, and weight, %3$s, with no box weight. Add and tick a box it fits under Box Sizes in the Sure As Ship settings, or correct its size.', 'sure-as-ship-for-woocommerce');
                break;
            default:
                /* translators: 1: product name, 2: its size, e.g. 60 × 40 × 20 cm, 3: its weight, e.g. 3 kg */
                $text = __('%1$s fits none of your ticked boxes, so it ships at its own size, %2$s, and weight, %3$s, with no box weight. Add and tick a box it fits under Box Sizes in the Sure As Ship settings, or correct its size.', 'sure-as-ship-for-woocommerce');
        }
        return sprintf($text, $name, $size, $weight);
    }

    /**
     * The settings page's line for a listed product, with the same reasons: its name (HTML,
     * already escaped) and its size and weight as entered.
     */
    private static function list_sentence(string $reason, string $name_html, string $details): string {
        switch ($reason) {
            case 'too_large':
                /* translators: 1: product name, 2: its size and weight as entered */
                $text = __('%1$s is bigger than every ticked box: %2$s.', 'sure-as-ship-for-woocommerce');
                break;
            case 'too_heavy':
                /* translators: 1: product name, 2: its size and weight as entered */
                $text = __('%1$s fits a ticked box by size but is too heavy for it once the box\'s Empty Weight is added: %2$s.', 'sure-as-ship-for-woocommerce');
                break;
            default:
                /* translators: 1: product name, 2: its size and weight as entered */
                $text = __('%1$s fits none of your ticked boxes: %2$s.', 'sure-as-ship-for-woocommerce');
        }
        return sprintf(esc_html($text), $name_html, esc_html($details));
    }

    /** The listed products that still exist and ship. */
    private static function listed(array $state): array {
        $listed = [];
        foreach ((array) $state['problems'] as $ref => $problem) {
            $product = SureAsShip_API::product_for_ref((string) $ref);
            if ($product && SureAsShip_Catalog_Export::exportable($product)) {
                $listed[(string) $ref] = ['product' => $product, 'reason' => (string) ($problem['reason'] ?? '')];
            }
        }
        return $listed;
    }

    /** One sentence for the status line when a check finishes. */
    public static function summary_text(array $state): string {
        $count = count(self::listed($state));
        if ($count === 0) {
            return sprintf(
                /* translators: %d: products checked */
                _n('%d product checked: it fits one of your ticked boxes.', '%d products checked: every one fits one of your ticked boxes.', (int) $state['checked'], 'sure-as-ship-for-woocommerce'),
                (int) $state['checked']
            );
        }
        return sprintf(
            /* translators: 1: products checked, 2: of them, products that fit no ticked box */
            _n('%1$d product checked: %2$d fits none of your ticked boxes.', '%1$d products checked: %2$d fit none of your ticked boxes.', $count, 'sure-as-ship-for-woocommerce'),
            (int) $state['checked'],
            $count
        );
    }

    /** Under Box Sizes: the button, a status line, and the last check's answers. */
    public static function panel_html(): string {
        $settings = self::settings();
        $auto = (bool) get_option(self::DUE_OPTION, false) && self::packs_into_boxes($settings) && self::has_ticked_box($settings);
        ob_start();
        ?>
        <div class="sureasship-box-check" id="sureasship-box-check" data-auto="<?php echo $auto ? '1' : '0'; ?>">
            <?php if (self::packs_into_boxes($settings) && !self::has_ticked_box($settings)): ?>
                <div class="notice notice-warning inline"><p><?php esc_html_e('Pack into my boxes is chosen, but no box is ticked, so every order is packed as one parcel, its items stacked, with no box weight. Tick the boxes you ship in, then save.', 'sure-as-ship-for-woocommerce'); ?></p></div>
            <?php endif; ?>
            <button type="button" class="button button-secondary sureasship-check-boxes"><?php esc_html_e('Check products against my boxes', 'sure-as-ship-for-woocommerce'); ?></button>
            <p class="description"><?php esc_html_e('Checks every product that ships against your ticked boxes, as last saved, and lists any that fit none of them: those ship at their own size and weight, with no box weight. It also runs by itself after you save a change to your boxes or packing settings, and whenever a product is saved.', 'sure-as-ship-for-woocommerce'); ?></p>
            <p class="sureasship-box-check-status" role="status" aria-live="polite"></p>
            <div class="sureasship-box-check-results"><?php echo self::results_html(self::state()); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in results_html(). ?></div>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    /** The last check's answers, escaped. Empty before any check. */
    public static function results_html(array $state): string {
        $listed = self::listed($state);
        if (empty($state['checked_at']) && $listed === []) {
            return '';
        }
        ob_start();

        if (!empty($state['checked_at'])) {
            echo '<h4 class="sureasship-box-check-heading" tabindex="-1">';
            echo esc_html(sprintf(
                /* translators: %s: date and time products were last checked */
                __('Last checked %s', 'sure-as-ship-for-woocommerce'),
                wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $state['checked_at'])
            ));
            echo '</h4>';
        }
        if (!empty($state['started_at'])) {
            echo '<p>' . esc_html(self::summary_text($state)) . '</p>';
        }

        if (!empty($state['error'])) {
            echo '<div class="notice notice-error inline"><p>' . esc_html(sprintf(
                /* translators: %s: the error Sure As Ship or the connection gave */
                __('The check stopped: %s Choose Check products against my boxes to try again.', 'sure-as-ship-for-woocommerce'),
                rtrim((string) $state['error'], '.') . '.'
            )) . '</p></div>';
        } elseif (!empty($state['started_at']) && empty($state['complete'])) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html__('The last check did not finish, so some products were not checked. Choose Check products against my boxes to check them all.', 'sure-as-ship-for-woocommerce') . '</p></div>';
        }

        if ($listed !== []) {
            echo '<h4>' . esc_html(sprintf(
                /* translators: %d: number of products */
                _n('%d product fits none of your ticked boxes', '%d products fit none of your ticked boxes', count($listed), 'sure-as-ship-for-woocommerce'),
                count($listed)
            )) . '</h4>';
            echo '<p>' . esc_html__('Each ships at its own size and weight, with no box weight, and the carrier bills what it measures. Add and tick a box it fits, or correct its size or weight on its page.', 'sure-as-ship-for-woocommerce') . '</p>';
            echo '<ul class="sureasship-box-check-problems">';
            foreach (array_slice($listed, 0, self::LIST_LIMIT, true) as $item) {
                echo '<li>' . self::product_html($item['product'], $item['reason']) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in product_html().
            }
            echo '</ul>';
            if (count($listed) > self::LIST_LIMIT) {
                echo '<p>' . esc_html(sprintf(
                    /* translators: 1: products listed, 2: products that fit no ticked box */
                    __('Showing the first %1$d of %2$d.', 'sure-as-ship-for-woocommerce'),
                    self::LIST_LIMIT,
                    count($listed)
                )) . '</p>';
            }
        }

        return (string) ob_get_clean();
    }

    /** One listed product: its name (linked to where it is edited) and SKU, why, and its size and weight. */
    private static function product_html(WC_Product $product, string $reason): string {
        // A variation is edited on its parent's page (the Variations tab).
        $edit_id = $product->get_parent_id() ?: $product->get_id();
        $name = '<a href="' . esc_url(admin_url('post.php?post=' . $edit_id . '&action=edit')) . '">' . esc_html(wp_strip_all_tags($product->get_name())) . '</a>';
        if ($product->get_sku() !== '') {
            /* translators: %s: product SKU */
            $name .= ' <span class="sureasship-box-check-sku">' . esc_html(sprintf(__('(SKU %s)', 'sure-as-ship-for-woocommerce'), $product->get_sku())) . '</span>';
        }
        return self::list_sentence($reason, $name, self::product_size_text($product));
    }

    /** The product's size and weight as the merchant entered them, in the store's units. */
    private static function product_size_text(WC_Product $product): string {
        $dims = [(float) $product->get_length(), (float) $product->get_width(), (float) $product->get_height()];
        $size = min($dims) > 0 ? implode(' × ', array_map(static fn($d) => self::number($d, 2), $dims)) . ' ' . SureAsShip_Box_Packer::get_dimension_unit() : '';
        $weight = (float) $product->get_weight() > 0 ? self::number((float) $product->get_weight(), 3) . ' ' . SureAsShip_Box_Packer::get_weight_unit() : '';
        if ($size !== '' && $weight !== '') {
            return $size . ', ' . $weight;
        }
        if ($size === '' && $weight === '') {
            return __('no size or weight set, so the Default Dimensions and Default Weight', 'sure-as-ship-for-woocommerce');
        }
        return $size === ''
            /* translators: %s: the product's weight, e.g. 3 kg */
            ? sprintf(__('%s, no size set, so the Default Dimensions', 'sure-as-ship-for-woocommerce'), $weight)
            /* translators: %s: the product's size, e.g. 60 × 40 × 20 cm */
            : sprintf(__('%s, no weight set, so the Default Weight', 'sure-as-ship-for-woocommerce'), $size);
    }

    /**
     * What an order's packed parcels say about boxes, for the Book dialog, the order note
     * and the Sure As Ship box: a parcel that went at a product's own size because it fits
     * no ticked box, and "Pack into my boxes" with no box ticked. Empty from a Sure As Ship
     * that does not say (before box_id), and for the other packing methods.
     *
     * @param mixed $packages The create or /rates answer's packages
     * @return string[]
     */
    public static function unboxed_lines($packages): array {
        $lines = [];
        foreach (is_array($packages) ? $packages : [] as $package) {
            if (!is_array($package)) {
                continue;
            }
            $reason = is_string($package['unboxed_reason'] ?? null) ? $package['unboxed_reason'] : '';
            if ($reason === 'no_boxes') {
                $lines[] = __('Pack into my boxes is chosen, but no box is ticked, so this order is packed as one parcel, its items stacked, with no box weight. Tick the boxes you ship in under Box Sizes in the Sure As Ship settings.', 'sure-as-ship-for-woocommerce');
                continue;
            }
            if ($reason === '' && !is_string($package['item_ref'] ?? null)) {
                continue;
            }
            $product = SureAsShip_API::product_for_ref($package['item_ref'] ?? null);
            $name = $product ? wp_strip_all_tags($product->get_name()) : __('A product', 'sure-as-ship-for-woocommerce');
            // The size and weight as the merchant entered them on the product (Sure As Ship gets
            // them rounded to 0.1 in, so a 10 cm side came back as 9.9 cm); the parcel's own,
            // converted back, when the product has none (the defaults) or is gone.
            $dim_unit = SureAsShip_Box_Packer::get_dimension_unit();
            $dims = $product ? [(float) $product->get_length(), (float) $product->get_width(), (float) $product->get_height()] : [0.0];
            $size = (min($dims) > 0
                ? implode(' × ', array_map(static fn($d) => self::number($d, 2), $dims))
                : implode(' × ', array_map(
                    static fn($key) => self::number(SureAsShip_Box_Packer::from_inches((float) ($package[$key] ?? 0)), 1),
                    ['length_in', 'width_in', 'height_in']
                ))) . ' ' . $dim_unit;
            $own_weight = $product ? (float) $product->get_weight() : 0.0;
            $weight = ($own_weight > 0 ? self::number($own_weight, 3) : self::number(SureAsShip_Box_Packer::from_pounds((float) ($package['weight_lb'] ?? 0)), 2))
                . ' ' . SureAsShip_Box_Packer::get_weight_unit();
            $lines[] = self::unboxed_sentence($reason, $name, $size, $weight);
        }
        return array_values(array_unique($lines));
    }

    /** A size or weight to at most $decimals places, without trailing zeros, in the store's decimal separator. */
    private static function number(float $value, int $decimals): string {
        $text = number_format($value, $decimals, '.', '');
        if (strpos($text, '.') !== false) {
            $text = rtrim(rtrim($text, '0'), '.');
        }
        return wc_format_localized_decimal($text);
    }

    /** While any product fits no ticked box under "Pack into my boxes": say so, with a link to the list. */
    public function admin_notice(): void {
        if (!current_user_can('manage_woocommerce') || !self::packs_into_boxes()) {
            return;
        }
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || !in_array((string) $screen->id, self::NOTICE_SCREENS, true)) {
            return;
        }
        // The settings page lists them under Box Sizes itself.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen check
        if (isset($_GET['section']) && sanitize_key(wp_unslash($_GET['section'])) === 'sureasship') {
            return;
        }
        $count = count(self::listed(self::state()));
        if ($count === 0) {
            return;
        }
        printf(
            '<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
            esc_html(sprintf(
                /* translators: %d: number of products */
                _n('Sure As Ship: %d product fits none of your ticked boxes, so it ships at its own size and weight, with no box weight.', 'Sure As Ship: %d products fit none of your ticked boxes, so they ship at their own size and weight, with no box weight.', $count, 'sure-as-ship-for-woocommerce'),
                $count
            )),
            esc_url(admin_url('admin.php?page=wc-settings&tab=shipping&section=sureasship#sureasship-box-check')),
            esc_html__('See which', 'sure-as-ship-for-woocommerce')
        );
    }
}
