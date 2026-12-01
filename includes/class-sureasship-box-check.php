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
 * The same check lists, in every packing method, the products with no weight or no size
 * (2026-11-24, the hub's parity check after the Shopify run-through for Relaxacare): they
 * are quoted at the Default Weight or Default Dimensions, and automatic booking refuses an
 * order with one, so the merchant hears of them before an order does. That needs no request:
 * SureAsShip_API::missing_facts() reads the product.
 *
 * And, in every packing method, the products no carrier takes as a parcel (over 150 lb or
 * 108 in; the Shopify app's Products page names those over 150 lb): the over_limit sentence of
 * POST /packing/check, when Sure As Ship sends it (hub, 2026-11-30).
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
     * answers no longer hold, so they are dropped and the page checks every product again as
     * soon as it reloads (against the boxes under "Pack into my boxes" with a box ticked, and
     * for a missing weight or size whatever the packing method).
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
        update_option(self::DUE_OPTION, 1, false);
    }

    /** Whether a check asks Sure As Ship about the boxes: "Pack into my boxes" with a box ticked. */
    public static function checks_boxes(?array $settings = null): bool {
        $settings = $settings ?? self::settings();
        return self::packs_into_boxes($settings) && self::has_ticked_box($settings);
    }

    /** The check button's words, which the messages that point to it repeat. */
    public static function button_label(?array $settings = null): string {
        return self::checks_boxes($settings)
            ? __('Check products against my boxes', 'sure-as-ship-for-woocommerce')
            : __('Check products for a missing weight or size', 'sure-as-ship-for-woocommerce');
    }

    /**
     * A product was saved (its size or weight may have changed): check it in the background,
     * with every other product saved meanwhile, 200 to a request. With an API key; against
     * the boxes only under "Pack into my boxes" with a box ticked.
     *
     * @param int $product_id
     */
    public function queue_product($product_id): void {
        $product_id = (int) $product_id;
        if ($product_id <= 0 || !function_exists('as_enqueue_async_action') || !function_exists('as_next_scheduled_action')) {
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
        if (!$api instanceof SureAsShip_API || !$api->is_configured()) {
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
            'boxes'      => false, // whether the last full check asked about the ticked boxes
            'problems'   => [], // ref => ['product_id', 'reason']
            'guessed'    => [], // ref => ['product_id', 'weight', 'size']: no weight or no size
            'over_limit' => [], // ref => ['product_id', 'why']: no carrier takes it as a parcel
            'error'      => null,
        ];
    }

    private static function save(array $state): void {
        update_option(self::OPTION, $state, false);
    }

    /**
     * Check these products and fold the answers in: one with no weight or no size joins that
     * list, one with both leaves it; under "Pack into my boxes" with a box ticked, one that
     * fits leaves the box list and one that fits no ticked box joins it; one that no longer
     * ships is forgotten. On a failed request the state carries the error and the box list
     * is unchanged.
     *
     * @param int[] $ids
     */
    private static function check_ids(SureAsShip_API $api, array $state, array $ids): array {
        $units = [];
        foreach ($ids as $id) {
            $product = wc_get_product($id);
            if (!SureAsShip_Catalog_Export::exportable($product)) {
                unset($state['problems']['woo-' . $id], $state['problems']['woo-v' . $id], $state['guessed']['woo-' . $id], $state['guessed']['woo-v' . $id], $state['over_limit']['woo-' . $id], $state['over_limit']['woo-v' . $id]);
                continue;
            }
            $ref = SureAsShip_API::packing_ref($product);
            $missing = SureAsShip_API::missing_facts($product);
            if ($missing['weight'] || $missing['size']) {
                $state['guessed'][$ref] = ['product_id' => $product->get_id()] + $missing;
            } else {
                unset($state['guessed'][$ref]);
            }
            $units[] = $api->packing_unit($product);
        }
        $state['last_units'] = 0;
        $boxes = self::checks_boxes();
        $response = $units !== [] ? $api->check_packing($units) : [];
        if ($units === [] || (!$boxes && is_wp_error($response))) {
            // With no box to check, what is over a carrier's limit is all that was asked: kept
            // as the last check found it.
            $state['last_units'] = count($units);
            $state['error'] = null;
            return $state;
        }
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
            $why = is_array($result) && is_string($result['over_limit'] ?? null) ? trim($result['over_limit']) : '';
            if ($why !== '') {
                $over = SureAsShip_API::product_for_ref($ref);
                $state['over_limit'][$ref] = ['product_id' => $over ? $over->get_id() : 0, 'why' => $why];
            } elseif (is_array($result)) {
                unset($state['over_limit'][$ref]);
            }
            if (!$boxes || !is_array($result) || !array_key_exists('fits', $result)) {
                continue; // Not asked, or not answered: keep what the last check said.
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
        $state = self::state();
        if ($page === 1) {
            delete_option(self::DUE_OPTION);
            delete_option(self::QUEUE_OPTION);
            $state = ['run' => str_replace('-', '', wp_generate_uuid4()), 'started_at' => time(), 'boxes' => self::checks_boxes()] + self::empty_state();
        } elseif ($run === '' || $run !== $state['run']) {
            wp_send_json_error(['message' => sprintf(
                /* translators: %s: the check button's words */
                __('Another check started in the meantime. Choose %s to start again.', 'sure-as-ship-for-woocommerce'),
                self::button_label()
            )]);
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

    /**
     * The listed products that still exist and ship, leaving out one that now ships in its
     * own boxes (read again now: a variation takes its parent's, which a check of the
     * variation alone would not see until the next check).
     */
    private static function listed(array $state): array {
        $listed = [];
        foreach ((array) $state['problems'] as $ref => $problem) {
            $product = SureAsShip_API::product_for_ref((string) $ref);
            // One no carrier takes is listed as that, not also as fitting no box.
            if ($product && SureAsShip_Catalog_Export::exportable($product) && SureAsShip_API::own_boxes($product) === [] && !isset($state['over_limit'][$ref])) {
                $listed[(string) $ref] = ['product' => $product, 'reason' => (string) ($problem['reason'] ?? '')];
            }
        }
        return $listed;
    }

    /**
     * The listed products with no weight or no size that still exist, ship and still miss
     * one (read again now, so a product fixed since leaves the list at once).
     *
     * @return array<string, array{product: WC_Product, weight: bool, size: bool}>
     */
    private static function listed_guessed(array $state): array {
        $listed = [];
        foreach ((array) ($state['guessed'] ?? []) as $ref => $unused) {
            $product = SureAsShip_API::product_for_ref((string) $ref);
            if (!$product || !SureAsShip_Catalog_Export::exportable($product)) {
                continue;
            }
            $missing = SureAsShip_API::missing_facts($product);
            if ($missing['weight'] || $missing['size']) {
                $listed[(string) $ref] = ['product' => $product] + $missing;
            }
        }
        return $listed;
    }

    /**
     * The listed products no carrier takes as a parcel that still exist and ship, in Sure As
     * Ship's words (a product corrected since is checked again as it is saved).
     *
     * @return array<string, array{product: WC_Product, why: string}>
     */
    private static function listed_over_limit(array $state): array {
        $listed = [];
        foreach ((array) ($state['over_limit'] ?? []) as $ref => $found) {
            $product = SureAsShip_API::product_for_ref((string) $ref);
            if ($product && SureAsShip_Catalog_Export::exportable($product)) {
                $listed[(string) $ref] = ['product' => $product, 'why' => (string) ($found['why'] ?? '')];
            }
        }
        return $listed;
    }

    /** One sentence for the status line when a check finishes. */
    public static function summary_text(array $state): string {
        $over = count(self::listed_over_limit($state));
        $text = self::boxes_and_facts_text($state, $over > 0);
        if ($over > 0) {
            $text .= ' ' . sprintf(
                /* translators: %d: of the products checked, those no carrier takes */
                _n('%d is over what any carrier takes.', '%d are over what any carrier takes.', $over, 'sure-as-ship-for-woocommerce'),
                $over
            );
        }
        return $text;
    }

    /** The summary's boxes, weights and sizes. With more to say ($more), a clean check is only its count. */
    private static function boxes_and_facts_text(array $state, bool $more): string {
        $guessed = count(self::listed_guessed($state));
        if (empty($state['boxes'])) {
            if ($guessed === 0 && $more) {
                return self::checked_text((int) $state['checked']);
            }
            if ($guessed === 0) {
                return sprintf(
                    /* translators: %d: products checked */
                    _n('%d product checked: it has a weight and a size.', '%d products checked: every one has a weight and a size.', (int) $state['checked'], 'sure-as-ship-for-woocommerce'),
                    (int) $state['checked']
                );
            }
            return self::checked_text((int) $state['checked']) . ' ' . sprintf(
                /* translators: %d: of the products checked, those with no weight or no size */
                _n('%d has no weight or no size.', '%d have no weight or no size.', $guessed, 'sure-as-ship-for-woocommerce'),
                $guessed
            );
        }

        $count = count(self::listed($state));
        if ($count === 0) {
            $text = sprintf(
                /* translators: %d: products checked */
                _n('%d product checked: it fits one of your ticked boxes.', '%d products checked: every one fits one of your ticked boxes.', (int) $state['checked'], 'sure-as-ship-for-woocommerce'),
                (int) $state['checked']
            );
        } else {
            // Each count picks its own plural ("50 products checked: 1 fits none ...").
            $text = self::checked_text((int) $state['checked']) . ' ' . sprintf(
                /* translators: %d: of the products checked, those that fit no ticked box */
                _n('%d fits none of your ticked boxes.', '%d fit none of your ticked boxes.', $count, 'sure-as-ship-for-woocommerce'),
                $count
            );
        }
        if ($guessed > 0) {
            $text .= ' ' . sprintf(
                /* translators: %d: products with no weight or no size */
                _n('%d has no weight or no size.', '%d have no weight or no size.', $guessed, 'sure-as-ship-for-woocommerce'),
                $guessed
            );
        }
        return $text;
    }

    /** "50 products checked:", the start of the summary when some are listed. */
    private static function checked_text(int $checked): string {
        /* translators: %d: products checked */
        return sprintf(_n('%d product checked:', '%d products checked:', $checked, 'sure-as-ship-for-woocommerce'), $checked);
    }

    /** Under Box Sizes: the button, a status line, and the last check's answers. */
    public static function panel_html(): string {
        $settings = self::settings();
        $api = SureAsShip()->api;
        $auto = (bool) get_option(self::DUE_OPTION, false) && $api instanceof SureAsShip_API && $api->is_configured();
        ob_start();
        ?>
        <div class="sureasship-box-check" id="sureasship-box-check" data-auto="<?php echo $auto ? '1' : '0'; ?>">
            <?php if (self::packs_into_boxes($settings) && !self::has_ticked_box($settings)): ?>
                <div class="notice notice-warning inline"><p><?php esc_html_e('Pack into my boxes is chosen, but no box is ticked, so every order is packed as one parcel, its items stacked, with no box weight. Tick the boxes you ship in, then save.', 'sure-as-ship-for-woocommerce'); ?></p></div>
            <?php endif; ?>
            <button type="button" class="button button-secondary sureasship-check-boxes"><?php echo esc_html(self::button_label($settings)); ?></button>
            <?php if (self::checks_boxes($settings)): ?>
                <p class="description"><?php esc_html_e('Checks every product that ships against your ticked boxes, as last saved, and lists any that fit none of them: those ship at their own size and weight, with no box weight. It also lists any product with no weight or no size, and any that no carrier takes. It runs by itself after you save a change to your boxes or packing settings, and whenever a product is saved.', 'sure-as-ship-for-woocommerce'); ?></p>
            <?php else: ?>
                <p class="description"><?php esc_html_e('Checks every product that ships and lists any with no weight or no size: checkout can only price those at your Default Weight or Default Dimensions, or not at all, and nothing is booked until they are known. It also lists any product that no carrier takes. It runs by itself after you save a change to your packing settings, and whenever a product is saved.', 'sure-as-ship-for-woocommerce'); ?></p>
            <?php endif; ?>
            <p class="sureasship-box-check-status" role="status" aria-live="polite"></p>
            <div class="sureasship-box-check-results"><?php echo self::results_html(self::state()); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in results_html(). ?></div>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    /** The last check's answers, escaped. Empty before any check. */
    public static function results_html(array $state): string {
        $listed = self::listed($state);
        $guessed = self::listed_guessed($state);
        $over = self::listed_over_limit($state);
        if (empty($state['checked_at']) && $listed === [] && $guessed === [] && $over === []) {
            return '';
        }
        $label = self::button_label();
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
                /* translators: 1: the error Sure As Ship or the connection gave, 2: the check button's words */
                __('The check stopped: %1$s Choose %2$s to try again.', 'sure-as-ship-for-woocommerce'),
                rtrim((string) $state['error'], '.') . '.',
                $label
            )) . '</p></div>';
        } elseif (!empty($state['started_at']) && empty($state['complete'])) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html(sprintf(
                /* translators: %s: the check button's words */
                __('The last check did not finish, so some products were not checked. Choose %s to check them all.', 'sure-as-ship-for-woocommerce'),
                $label
            )) . '</p></div>';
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

        if ($guessed !== []) {
            echo '<h4>' . esc_html(sprintf(
                /* translators: %d: number of products */
                _n('%d product has no weight or no size', '%d products have no weight or no size', count($guessed), 'sure-as-ship-for-woocommerce'),
                count($guessed)
            )) . '</h4>';
            echo '<p>' . esc_html__('Checkout can only price one at your Default Weight or Default Dimensions, which may be too low or too high, or show no Sure As Ship rate, whichever you chose. Automatic booking does not book an order with one, and the Book dialog asks for what is missing. Add the weight and size on the product\'s Shipping tab.', 'sure-as-ship-for-woocommerce') . '</p>';
            echo '<ul class="sureasship-box-check-guessed">';
            foreach (array_slice($guessed, 0, self::LIST_LIMIT, true) as $item) {
                echo '<li>' . self::guessed_html($item['product'], $item['weight'], $item['size']) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in guessed_html().
            }
            echo '</ul>';
            if (count($guessed) > self::LIST_LIMIT) {
                echo '<p>' . esc_html(sprintf(
                    /* translators: 1: products listed, 2: products with no weight or no size */
                    __('Showing the first %1$d of %2$d.', 'sure-as-ship-for-woocommerce'),
                    self::LIST_LIMIT,
                    count($guessed)
                )) . '</p>';
            }
        }

        if ($over !== []) {
            echo '<h4>' . esc_html(sprintf(
                /* translators: %d: number of products */
                _n('%d product is over what any carrier takes', '%d products are over what any carrier takes', count($over), 'sure-as-ship-for-woocommerce'),
                count($over)
            )) . '</h4>';
            echo '<p>' . esc_html__('No carrier takes a parcel this heavy or this long, so a cart with one gets no Sure As Ship rates, only your fallback rate if it\'s on. Check the weight and size on the product\'s Shipping tab.', 'sure-as-ship-for-woocommerce') . '</p>';
            echo '<ul class="sureasship-box-check-over-limit">';
            foreach (array_slice($over, 0, self::LIST_LIMIT, true) as $item) {
                /* translators: 1: product name, 2: why no carrier takes it, in Sure As Ship's words */
                echo '<li>' . sprintf(esc_html__('%1$s: %2$s', 'sure-as-ship-for-woocommerce'), self::name_html($item['product']), esc_html($item['why'])) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in name_html().
            }
            echo '</ul>';
            if (count($over) > self::LIST_LIMIT) {
                echo '<p>' . esc_html(sprintf(
                    /* translators: 1: products listed, 2: products no carrier takes */
                    __('Showing the first %1$d of %2$d.', 'sure-as-ship-for-woocommerce'),
                    self::LIST_LIMIT,
                    count($over)
                )) . '</p>';
            }
        }

        return (string) ob_get_clean();
    }

    /** A listed product's name, linked to where it is edited, and its SKU. Escaped. */
    private static function name_html(WC_Product $product): string {
        // A variation is edited on its parent's page (the Variations tab).
        $edit_id = $product->get_parent_id() ?: $product->get_id();
        $name = '<a href="' . esc_url(admin_url('post.php?post=' . $edit_id . '&action=edit')) . '">' . esc_html(wp_strip_all_tags($product->get_name())) . '</a>';
        if ($product->get_sku() !== '') {
            /* translators: %s: product SKU */
            $name .= ' <span class="sureasship-box-check-sku">' . esc_html(sprintf(__('(SKU %s)', 'sure-as-ship-for-woocommerce'), $product->get_sku())) . '</span>';
        }
        return $name;
    }

    /** One listed product: its name (linked to where it is edited) and SKU, why, and its size and weight. */
    private static function product_html(WC_Product $product, string $reason): string {
        return self::list_sentence($reason, self::name_html($product), self::product_size_text($product));
    }

    /** One product with no weight or no size: what it is missing, and the half it has, as entered. */
    private static function guessed_html(WC_Product $product, bool $no_weight, bool $no_size): string {
        $name = self::name_html($product);
        if ($no_weight && $no_size) {
            /* translators: %s: product name */
            return sprintf(esc_html__('%s has no weight and no size.', 'sure-as-ship-for-woocommerce'), $name);
        }
        if ($no_weight) {
            $size = implode(' × ', array_map(static fn($d) => self::number((float) $d, 2), [$product->get_length(), $product->get_width(), $product->get_height()])) . ' ' . SureAsShip_Box_Packer::get_dimension_unit();
            /* translators: 1: product name, 2: its size as entered, e.g. 60 × 40 × 20 cm */
            return sprintf(esc_html__('%1$s has no weight: %2$s.', 'sure-as-ship-for-woocommerce'), $name, esc_html($size));
        }
        $weight = self::number((float) $product->get_weight(), 3) . ' ' . SureAsShip_Box_Packer::get_weight_unit();
        /* translators: 1: product name, 2: its weight as entered, e.g. 3 kg */
        return sprintf(esc_html__('%1$s has no size: %2$s.', 'sure-as-ship-for-woocommerce'), $name, esc_html($weight));
    }

    // ------------------------------------------------------------------
    // A guessed parcel, and the parcels as they would be booked (2026-11-24)
    // ------------------------------------------------------------------

    /**
     * Why automatic booking did not book an order: a product in it has no weight or no size,
     * so its parcel would be a guess (Jeff, 2026-11-24, through the hub: "Wording is fine"), or
     * was deleted since the order was placed. The Shopify app says the same with its own places
     * (missingFactsRefusal). Plain text.
     *
     * @param list<array{name: string, weight: bool, size: bool, deleted: bool}> $guessed SureAsShip_Order_Handler::guessed_products()
     */
    public static function refusal_sentence(array $guessed): string {
        $fixable = array_values(array_filter($guessed, static fn($entry) => empty($entry['deleted'])));
        // Only deleted products: nothing to add anywhere, so the order is booked by hand.
        if ($fixable === []) {
            $names = '“' . implode('”, “', array_column($guessed, 'name')) . '”';
            return sprintf(
                /* translators: %s: product names */
                _n('Automatic booking would have to guess the parcel: %s is no longer a product in your store, so its weight and size aren’t known. Book the order with Book with Sure As Ship, which asks for them.', 'Automatic booking would have to guess the parcel: %s are no longer products in your store, so their weights and sizes aren’t known. Book the order with Book with Sure As Ship, which asks for them.', count($guessed), 'sure-as-ship-for-woocommerce'),
                $names
            );
        }
        $first = $fixable[0];
        $more = count($guessed) - 1;
        if ($more > 0) {
            $fix = __('where you can enter them, or add them first on each product’s Shipping tab', 'sure-as-ship-for-woocommerce');
        } elseif ($first['weight'] && $first['size']) {
            $fix = __('where you can enter the weight and size, or add them first on the product’s Shipping tab', 'sure-as-ship-for-woocommerce');
        } elseif ($first['weight']) {
            $fix = __('where you can enter the weight, or add it first on the product’s Shipping tab', 'sure-as-ship-for-woocommerce');
        } else {
            $fix = __('where you can enter the size, or add it first on the product’s Shipping tab', 'sure-as-ship-for-woocommerce');
        }
        /* translators: 1: which product misses what, 2: where to add it */
        return sprintf(__('Automatic booking would have to guess the parcel: %1$s. Book the order with Book with Sure As Ship, %2$s.', 'sure-as-ship-for-woocommerce'), self::missing_what($first, $more), $fix);
    }

    /**
     * What the Book dialog says in place of prices, and why a booking by hand is refused: what is
     * still missing once what was typed is counted.
     *
     * @param list<array{name: string, weight: bool, size: bool}> $missing SureAsShip_Item_Facts::still_missing()
     */
    public static function missing_sentence(array $missing): string {
        $first = $missing[0];
        $what = self::missing_what($first, count($missing) - 1);
        if ($first['weight'] && $first['size']) {
            /* translators: %s: which product misses what, e.g. “Mug” has no weight or size */
            return sprintf(__('%s. Enter the weight and size, or the parcels you packed.', 'sure-as-ship-for-woocommerce'), $what);
        }
        return $first['weight']
            /* translators: %s: which product misses what, e.g. “Mug” has no weight */
            ? sprintf(__('%s. Enter the weight, or the parcels you packed.', 'sure-as-ship-for-woocommerce'), $what)
            /* translators: %s: which product misses what, e.g. “Mug” has no size */
            : sprintf(__('%s. Enter the size, or the parcels you packed.', 'sure-as-ship-for-woocommerce'), $what);
    }

    /** "“Mug” has no weight or size, and 2 more products are missing one too", with no full stop. */
    private static function missing_what(array $first, int $more): string {
        if ($first['weight'] && $first['size']) {
            /* translators: %s: product name */
            $what = sprintf(__('“%s” has no weight or size', 'sure-as-ship-for-woocommerce'), $first['name']);
        } elseif ($first['weight']) {
            /* translators: %s: product name */
            $what = sprintf(__('“%s” has no weight', 'sure-as-ship-for-woocommerce'), $first['name']);
        } else {
            /* translators: %s: product name */
            $what = sprintf(__('“%s” has no size', 'sure-as-ship-for-woocommerce'), $first['name']);
        }
        if ($more > 0) {
            $what .= sprintf(
                /* translators: %d: how many other products in the order miss a weight or a size */
                _n(', and %d more product is missing one too', ', and %d more products are missing one too', $more, 'sure-as-ship-for-woocommerce'),
                $more
            );
        }
        return $what;
    }

    /**
     * The parcels as Sure As Ship packed them for the quote, one line each, for the Book
     * dialog's "Ships as": the box (or "No box"), its size and its weight with the box's
     * Empty Weight, in inches and pounds as booked ("Mailer box: 7.9 × 5.9 × 4.7 in, 2.76 lb").
     * Empty from a Sure As Ship that does not send `packages` on /rates. Plain text.
     *
     * @param mixed $packages The /rates answer's packages
     * @return string[]
     */
    public static function parcel_lines($packages): array {
        $lines = [];
        foreach (is_array($packages) ? $packages : [] as $package) {
            if (!is_array($package)) {
                continue;
            }
            $box = trim(wp_strip_all_tags((string) ($package['box_name'] ?? '')));
            $own = self::own_box_label($package);
            if (!empty($package['typed'])) {
                /* translators: %d: which of the parcels the merchant entered */
                $label = sprintf(__('Parcel %d', 'sure-as-ship-for-woocommerce'), count($lines) + 1);
            } elseif ($own !== '') {
                $label = $own;
            } elseif ($box === '') {
                $label = __('No box', 'sure-as-ship-for-woocommerce');
            } elseif (preg_match('/\bbox\b/iu', $box)) {
                $label = $box; // "Medium Box", not "Medium Box box"
            } else {
                /* translators: %s: the merchant's name for a box, e.g. Mailer */
                $label = sprintf(__('%s box', 'sure-as-ship-for-woocommerce'), $box);
            }
            $lines[] = sprintf(
                /* translators: 1: the box, e.g. Mailer box, 2: its size, e.g. 12 × 9 × 6 in, 3: its weight, e.g. 0.9 lb */
                __('%1$s: %2$s, %3$s', 'sure-as-ship-for-woocommerce'),
                $label,
                self::size_in((float) ($package['length_in'] ?? 0), (float) ($package['width_in'] ?? 0), (float) ($package['height_in'] ?? 0)),
                self::number((float) ($package['weight_lb'] ?? 0), 2) . ' lb'
            );
        }
        return $lines;
    }

    /**
     * The same parcels as numbers in the store's units, to start from when the merchant corrects
     * them in the Book dialog. Rounded up at two decimals, so starting from one never makes the
     * parcel smaller.
     *
     * @param mixed $packages The /rates answer's packages
     * @return list<array{weight: string, length: string, width: string, height: string}>
     */
    public static function parcel_values($packages): array {
        $up = static fn(float $value): string => (string) (ceil(round($value * 100, 4)) / 100);
        $out = [];
        foreach (is_array($packages) ? $packages : [] as $package) {
            if (is_array($package)) {
                $out[] = [
                    'weight' => $up(SureAsShip_Box_Packer::from_pounds((float) ($package['weight_lb'] ?? 0))),
                    'length' => $up(SureAsShip_Box_Packer::from_inches((float) ($package['length_in'] ?? 0))),
                    'width'  => $up(SureAsShip_Box_Packer::from_inches((float) ($package['width_in'] ?? 0))),
                    'height' => $up(SureAsShip_Box_Packer::from_inches((float) ($package['height_in'] ?? 0))),
                ];
            }
        }
        return $out;
    }

    /**
     * A parcel that is one of a product's own boxes (Ships in its own boxes), named as a
     * merchant reads it: "“Sauna”, box 1 of 2". '' for any other parcel, and from a Sure As
     * Ship that does not say (no piece and pieces).
     *
     * @param array<string,mixed> $package A packed parcel from /rates or create
     */
    public static function own_box_label(array $package): string {
        if (!empty($package['typed'])) {
            return '';
        }
        $piece = $package['piece'] ?? null;
        $pieces = $package['pieces'] ?? null;
        if (!is_numeric($piece) || !is_numeric($pieces) || (int) $piece < 1 || (int) $pieces < 1) {
            return '';
        }
        $product = SureAsShip_API::product_for_ref($package['item_ref'] ?? null);
        $name = $product ? wp_strip_all_tags($product->get_name()) : __('A product', 'sure-as-ship-for-woocommerce');
        /* translators: 1: the product's name, 2: which of its boxes, 3: how many boxes it ships in */
        return sprintf(__('“%1$s”, box %2$d of %3$d', 'sure-as-ship-for-woocommerce'), $name, (int) $piece, (int) $pieces);
    }

    /** A size in inches as a merchant reads it: "12 × 8 × 6 in". */
    private static function size_in(float $length, float $width, float $height): string {
        return implode(' × ', array_map(static fn($d) => self::number($d, 2), [$length, $width, $height])) . ' in';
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
            // One of a product's own boxes: shipped as it was set, not because it fit no box.
            if (self::own_box_label($package) !== '') {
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

    /**
     * While any product fits no ticked box under "Pack into my boxes", and while any product has
     * no weight or no size: say so, with a link to the list. The second was said only while
     * automatic booking was on, so a store that books by hand saw it nowhere but the settings
     * page and the Book dialog (MUMU, 700 products with neither, 2026-11-30).
     */
    public function admin_notice(): void {
        if (!current_user_can('manage_woocommerce')) {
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
        $state = self::state();
        $link = sprintf(
            ' <a href="%s">%s</a>',
            esc_url(admin_url('admin.php?page=wc-settings&tab=shipping&section=sureasship#sureasship-box-check')),
            esc_html__('See which', 'sure-as-ship-for-woocommerce')
        );
        $count = self::packs_into_boxes() ? count(self::listed($state)) : 0;
        if ($count > 0) {
            printf(
                '<div class="notice notice-warning"><p>%s%s</p></div>',
                esc_html(sprintf(
                    /* translators: %d: number of products */
                    _n('Sure As Ship: %d product fits none of your ticked boxes, so it ships at its own size and weight, with no box weight.', 'Sure As Ship: %d products fit none of your ticked boxes, so they ship at their own size and weight, with no box weight.', $count, 'sure-as-ship-for-woocommerce'),
                    $count
                )),
                $link // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
            );
        }
        $auto_book = in_array((string) (self::settings()['auto_book'] ?? 'no'), ['processing', 'completed'], true);
        $guessed = count(self::listed_guessed($state));
        if ($guessed > 0) {
            $format = $auto_book
                /* translators: %d: number of products */
                ? _n('Sure As Ship: %d product has no weight or no size, so automatic booking does not book an order with it.', 'Sure As Ship: %d products have no weight or no size, so automatic booking does not book an order with one of them.', $guessed, 'sure-as-ship-for-woocommerce')
                /* translators: %d: number of products */
                : _n('Sure As Ship: %d product has no weight or no size, so checkout can’t price its real parcel, and the Book dialog asks for them before it books.', 'Sure As Ship: %d products have no weight or no size, so checkout can’t price their real parcels, and the Book dialog asks for them before it books.', $guessed, 'sure-as-ship-for-woocommerce');
            printf(
                '<div class="notice notice-warning"><p>%s%s</p></div>',
                esc_html(sprintf($format, $guessed)),
                $link // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
            );
        }
    }
}
