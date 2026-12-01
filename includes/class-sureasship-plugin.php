<?php
/**
 * Plugin bootstrap: hooks, order screen, and AJAX handlers.
 *
 * Kept out of the main plugin file so that file can stand down before any class
 * or function is declared (PHP declares top-level symbols when a file compiles).
 *
 * @package SureAsShip_WooCommerce
 */

defined('ABSPATH') || exit;

/**
 * Main plugin class
 */
final class SureAsShip_WooCommerce {

    /**
     * Action Scheduler hook that books an order in the background.
     */
    public const AUTO_BOOK_HOOK = 'sureasship_auto_book_order';

    /**
     * The only admin screens that show Sure As Ship notices: Plugins, WooCommerce
     * Settings, and the order list/edit screens (HPOS and legacy).
     */
    private const NOTICE_SCREENS = ['plugins', 'woocommerce_page_wc-settings', 'woocommerce_page_wc-orders', 'edit-shop_order', 'shop_order'];

    /**
     * User meta set when a store manager dismisses the setup reminder.
     */
    public const SETUP_NOTICE_DISMISSED_META = 'sureasship_setup_notice_dismissed';

    /**
     * Single instance
     */
    private static $instance = null;

    /**
     * API client instance
     */
    public $api = null;

    /**
     * Get single instance
     */
    public static function instance() {
        if (is_null(self::$instance)) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Constructor
     */
    private function __construct() {
        $this->init_hooks();
    }

    /**
     * Initialize hooks
     */
    private function init_hooks() {
        // Check WooCommerce dependency
        add_action('plugins_loaded', [$this, 'init']);

        // Declare compatibility with HPOS and the Cart/Checkout blocks. Rates come
        // from a standard shipping method, so block checkout needs nothing extra.
        add_action('before_woocommerce_init', static function () {
            if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
                \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', SUREASSHIP_PLUGIN_FILE, true);
                \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', SUREASSHIP_PLUGIN_FILE, true);
            }
        });
    }

    /**
     * Initialize plugin after WooCommerce loads
     */
    public function init() {
        // Check if WooCommerce is active
        if (!class_exists('WooCommerce')) {
            add_action('admin_notices', [$this, 'woocommerce_missing_notice']);
            return;
        }

        // Load dependencies
        $this->load_dependencies();

        // Initialize API client
        $this->api = new SureAsShip_API();

        $this->maybe_upgrade_settings();

        // Register shipping method
        add_filter('woocommerce_shipping_methods', [$this, 'register_shipping_method']);

        // Prepaid duty as its own untaxed line beside shipping, kept on the order.
        add_action('woocommerce_cart_calculate_fees', ['SureAsShip_Shipping_Method', 'add_duty_fees']);
        add_action('woocommerce_checkout_create_order_fee_item', ['SureAsShip_Shipping_Method', 'tag_duty_fee_item'], 10, 4);

        // Admin hooks
        if (is_admin()) {
            add_action('admin_enqueue_scripts', [$this, 'admin_scripts']);
            add_filter('plugin_action_links_' . plugin_basename(SUREASSHIP_PLUGIN_FILE), [$this, 'plugin_action_links']);
            add_action('admin_notices', [$this, 'admin_notices']);
            add_action('admin_init', [$this, 'dismiss_setup_notice']);
        }

        // Order processing hooks: queue the booking; never book inside the
        // customer's checkout or a payment gateway's webhook request.
        add_action('woocommerce_order_status_processing', [$this, 'maybe_queue_auto_book'], 10, 1);
        add_action('woocommerce_order_status_completed', [$this, 'maybe_queue_auto_book'], 10, 1);
        add_action(self::AUTO_BOOK_HOOK, [$this, 'run_auto_book'], 10, 1);
        // An order cancelled after its label was booked: say so (nothing is voided).
        add_action('woocommerce_order_status_cancelled', [$this, 'order_cancelled'], 10, 2);

        // Per-product customs fields (HS code, country of manufacture, and the
        // U.S. customs answers). Fields appear under the Shipping tab of the
        // product edit screen. All are optional — a blank HS code or country
        // falls back to shipping-method-level defaults.
        add_action('woocommerce_product_options_shipping', [$this, 'render_product_customs_fields']);
        add_action('woocommerce_admin_process_product_object', [$this, 'save_product_customs_fields']);

        // "Ships in its own boxes": under the product's and each variation's dimensions.
        add_action('woocommerce_product_options_dimensions', [$this, 'render_product_own_boxes']);
        add_action('woocommerce_admin_process_product_object', [$this, 'save_product_own_boxes']);
        add_action('woocommerce_variation_options_dimensions', [$this, 'render_variation_own_boxes'], 10, 3);
        add_action('woocommerce_admin_process_variation_object', [$this, 'save_variation_own_boxes'], 10, 2);

        // The customer's "Order shipped" email (WooCommerce > Settings > Emails), sent at
        // booking; and the tracking number in the Processing/Completed emails.
        add_filter('woocommerce_email_classes', [$this, 'register_emails']);
        add_filter('woocommerce_email_preview_placeholders', [$this, 'shipped_email_preview_placeholders'], 10, 2);
        add_filter('woocommerce_prepare_email_for_preview', [$this, 'prepare_shipped_email_preview']);
        add_action('woocommerce_email_after_order_table', [$this, 'add_tracking_to_email'], 10, 4);

        // Add tracking info to order details
        add_action('woocommerce_order_details_after_order_table', [$this, 'add_tracking_to_order_details']);

        // Admin order meta box
        add_action('add_meta_boxes', [$this, 'add_order_meta_box']);

        // AJAX handlers (logged-in store staff only)
        add_action('wp_ajax_sureasship_book_shipment', [$this, 'ajax_book_shipment']);
        add_action('wp_ajax_sureasship_void_shipment', [$this, 'ajax_void_shipment']);
        add_action('wp_ajax_sureasship_refresh_tracking', [$this, 'ajax_refresh_tracking']);
        add_action('wp_ajax_sureasship_test_connection', [$this, 'ajax_test_connection']);
        add_action('wp_ajax_sureasship_get_quote', [$this, 'ajax_get_quote']);
        add_action('wp_ajax_sureasship_book_with_service', [$this, 'ajax_book_with_service']);
        add_action('wp_ajax_sureasship_compare_origin_rates', [$this, 'ajax_compare_origin_rates']);
        add_action('wp_ajax_sureasship_create_return_label', [$this, 'ajax_create_return_label']);
        add_action('wp_ajax_sureasship_create_return_qr', [$this, 'ajax_create_return_qr']);
        add_action('wp_ajax_sureasship_void_return', [$this, 'ajax_void_return']);
        add_action('wp_ajax_sureasship_download', [$this, 'ajax_download']);

        // Send all products to the Sure As Ship product catalog (settings page).
        new SureAsShip_Catalog_Export();

        // Products that fit none of the ticked boxes: the settings page's check, the check
        // when a product is saved, and the notice while any are listed.
        new SureAsShip_Box_Check();
    }

    /**
     * Load plugin dependencies
     */
    private function load_dependencies() {
        require_once SUREASSHIP_PLUGIN_DIR . 'includes/class-sureasship-box-packer.php';
        require_once SUREASSHIP_PLUGIN_DIR . 'includes/class-sureasship-api.php';
        require_once SUREASSHIP_PLUGIN_DIR . 'includes/class-sureasship-item-facts.php';
        require_once SUREASSHIP_PLUGIN_DIR . 'includes/class-sureasship-parcel-tracking.php';
        require_once SUREASSHIP_PLUGIN_DIR . 'includes/class-sureasship-shipping-method.php';
        require_once SUREASSHIP_PLUGIN_DIR . 'includes/class-sureasship-order-handler.php';
        require_once SUREASSHIP_PLUGIN_DIR . 'includes/class-sureasship-catalog-export.php';
        require_once SUREASSHIP_PLUGIN_DIR . 'includes/class-sureasship-box-check.php';
    }

    /** The version whose settings changes have been applied to this store. */
    public const SETTINGS_VERSION_OPTION = 'sureasship_settings_version';

    /**
     * Carry a store's settings forward once per release that changes their meaning, so an
     * update never changes what the store's shoppers see or are sent.
     *
     * 2.0.22: "Rate Display" (all / cheapest / cheapest per carrier) became "Which options
     * should shoppers see?" (rate_choice), with "cheapest only" as the cheapest options and
     * a maximum of 1. And the tracking email became its own "Order shipped" email: a store
     * that had "Tracking Email" off gets that email switched off, as its customers were
     * sent no tracking email before.
     *
     * 2.0.23: "Pickup Delay" became the store's Handling Time (Jeff 2026-11-16, "one
     * setting"): a store with pickups on keeps its delay as its handling time, so its
     * pickup day never moves; one with pickups off starts at 0 (handling_days_from).
     *
     * 2.0.26: boxes are kept to 4 decimals (they were 2), so a box's weights convert back
     * exactly: a 1 kg Max Weight was kept as 2.2 lb, under a 1 kg product's 2.205 lb, which
     * the new warning would call too heavy. Each box is kept as saving the settings page
     * again would keep it (SureAsShip_Shipping_Method::boxes_as_resaved), so the merchant
     * need do nothing.
     *
     * 2.0.27: automatic booking refuses an order with a product that has no weight or no
     * size, and the box check lists those products in every packing method. The settings
     * page runs the check by itself on its next visit, so the merchant sees the list before
     * an order is refused.
     *
     * 2.0.29: the one "Enable Pickup" switch became "Carriers for Pickup", a box for each
     * carrier (Blaine, 2026-11-28). A store with pickups on gets all four ticked, so every
     * shipment is still picked up; one with pickups off gets none. The switch is then
     * dropped, so the boxes are the only answer. This runs after the handling time is
     * carried over, which reads the switch.
     *
     * 2.0.30: the one "Orders at Your Own Rates" box became Your Own Shipping Rates, a choice
     * for each rate (Relaxacare run-through, 2026-11-28). On is "book it automatically" for
     * every rate, off is "leave it for me to book", so nothing booked changes; the box is
     * then dropped. "When a product in the cart has no weight" starts a new store on "hide",
     * but a store that had settings keeps quoting the Default Weight, as its checkout did.
     */
    private function maybe_upgrade_settings(): void {
        $done = (string) get_option(self::SETTINGS_VERSION_OPTION, '0');
        if (version_compare($done, '2.0.30', '>=')) {
            return;
        }
        $settings = get_option('woocommerce_sureasship_settings');
        if (is_array($settings)) {
            $changed = false;
            if (!isset($settings['rate_choice'])) {
                $carried = SureAsShip_Shipping_Method::rate_choice_from($settings);
                $settings['rate_choice'] = $carried['choice'];
                $settings['max_rates'] = (string) $carried['max'];
                $changed = true;
            }
            if (version_compare($done, '2.0.22', '<')) {
                // The email's class loads only with WooCommerce's mailer, so its option name is spelled out.
                $shipped_key = 'woocommerce_sureasship_order_shipped_settings';
                if (($settings['notify_customer'] ?? 'yes') === 'no' && get_option($shipped_key) === false) {
                    update_option($shipped_key, ['enabled' => 'no']);
                }
            }
            if (!array_key_exists('handling_days', $settings)) {
                $settings['handling_days'] = (string) SureAsShip_Shipping_Method::handling_days_from($settings);
                $changed = true;
            }
            if (version_compare($done, '2.0.26', '<') && is_array($settings['boxes'] ?? null) && $settings['boxes'] !== []) {
                $settings['boxes'] = SureAsShip_Shipping_Method::boxes_as_resaved($settings['boxes']);
                $changed = true;
            }
            if (!array_key_exists('pickup_carriers', $settings) || array_key_exists('pickup_enabled', $settings)) {
                $settings['pickup_carriers'] = SureAsShip_Shipping_Method::pickup_carriers_from($settings);
                unset($settings['pickup_enabled']);
                $changed = true;
            }
            if (!array_key_exists('own_rate_rules', $settings) || array_key_exists('auto_book_other_rates', $settings)) {
                $settings['own_rate_rules'] = SureAsShip_Shipping_Method::own_rate_rules_from($settings);
                unset($settings['auto_book_other_rates']);
                $changed = true;
            }
            if (!array_key_exists('no_weight_rates', $settings)) {
                $settings['no_weight_rates'] = 'default_weight';
                $changed = true;
            }
            if ($changed) {
                update_option('woocommerce_sureasship_settings', $settings, true);
            }
            // The product check runs again by itself: since 2.0.30 it lists products no carrier takes.
            update_option(SureAsShip_Box_Check::DUE_OPTION, 1, false);
        }
        update_option(self::SETTINGS_VERSION_OPTION, SUREASSHIP_VERSION, true);
    }

    /**
     * @param array<string, WC_Email> $emails
     * @return array<string, WC_Email>
     */
    public function register_emails($emails) {
        if (!class_exists('SureAsShip_Email_Order_Shipped')) {
            require_once SUREASSHIP_PLUGIN_DIR . 'includes/class-sureasship-email-order-shipped.php';
        }
        $emails['SureAsShip_Email_Order_Shipped'] = new SureAsShip_Email_Order_Shipped();
        return $emails;
    }

    /** The Order shipped email, as WooCommerce's mailer holds it, or null. */
    public static function shipped_email(): ?SureAsShip_Email_Order_Shipped {
        $emails = WC()->mailer()->get_emails();
        $email = $emails['SureAsShip_Email_Order_Shipped'] ?? null;
        return $email instanceof SureAsShip_Email_Order_Shipped ? $email : null;
    }

    /**
     * WooCommerce's email preview uses a made-up order with no shipment: show a made-up
     * carrier and tracking number in the Order shipped email's placeholders.
     *
     * @param array<string, string> $placeholders
     * @return array<string, string>
     */
    public function shipped_email_preview_placeholders($placeholders, $email_type) {
        if ($email_type !== 'SureAsShip_Email_Order_Shipped' || !is_array($placeholders)) {
            return $placeholders;
        }
        return array_merge($placeholders, [
            '{carrier}' => __('Canada Post', 'sure-as-ship-for-woocommerce'),
            '{service}' => __('Expedited Parcel', 'sure-as-ship-for-woocommerce'),
            '{tracking_number}' => '1234567890123456',
        ]);
    }

    /** @param WC_Email $email */
    public function prepare_shipped_email_preview($email) {
        if ($email instanceof SureAsShip_Email_Order_Shipped) {
            $email->tracking_url = 'https://www.canadapost-postescanada.ca/track-reperage/en#/search?searchFor=1234567890123456';
        }
        return $email;
    }

    /**
     * Register shipping method with WooCommerce
     */
    public function register_shipping_method($methods) {
        $methods['sureasship'] = 'SureAsShip_Shipping_Method';
        return $methods;
    }

    /**
     * Whether the current admin screen is a WooCommerce order edit screen (HPOS or posts).
     */
    private function is_order_screen(): bool {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen) {
            return false;
        }
        return $screen->id === $this->order_screen_id() || $screen->post_type === 'shop_order';
    }

    /**
     * Screen id of the order edit page for the active order storage.
     */
    private function order_screen_id(): string {
        return \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()
            ? wc_get_page_screen_id('shop-order')
            : 'shop_order';
    }

    /**
     * Admin scripts and styles
     */
    public function admin_scripts($hook) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen detection.
        $section = isset($_GET['section']) ? sanitize_key(wp_unslash($_GET['section'])) : '';
        $is_settings = ($hook === 'woocommerce_page_wc-settings');

        // The product editor needs only the regulated-goods notice and "Ships in its own boxes".
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ($screen && $screen->base === 'post' && $screen->post_type === 'product') {
            wp_enqueue_style(
                'sureasship-product',
                SUREASSHIP_PLUGIN_URL . 'assets/css/product.css',
                [],
                SUREASSHIP_VERSION
            );
            wp_enqueue_script(
                'sureasship-product',
                SUREASSHIP_PLUGIN_URL . 'assets/js/product.js',
                [],
                SUREASSHIP_VERSION,
                true
            );
            return;
        }

        if (!$is_settings && !$this->is_order_screen()) {
            return;
        }

        wp_enqueue_style(
            'sureasship-admin',
            SUREASSHIP_PLUGIN_URL . 'assets/css/admin.css',
            [],
            SUREASSHIP_VERSION
        );

        wp_enqueue_script(
            'sureasship-admin',
            SUREASSHIP_PLUGIN_URL . 'assets/js/admin.js',
            ['jquery'],
            SUREASSHIP_VERSION,
            true
        );

        wp_localize_script('sureasship-admin', 'sureasship', [
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('sureasship_nonce'),
            'is_settings' => $is_settings && $section === 'sureasship',
            'i18n' => [
                'booking' => __('Booking shipment...', 'sure-as-ship-for-woocommerce'),
                'voiding' => __('Voiding shipment...', 'sure-as-ship-for-woocommerce'),
                'getting_quote' => __('Getting rates...', 'sure-as-ship-for-woocommerce'),
                'creating' => __('Creating...', 'sure-as-ship-for-woocommerce'),
                'testing' => __('Testing...', 'sure-as-ship-for-woocommerce'),
                'test_connection' => __('Test Connection', 'sure-as-ship-for-woocommerce'),
                'book_shipment' => __('Book Shipment', 'sure-as-ship-for-woocommerce'),
                'prices_updated' => __('Prices updated.', 'sure-as-ship-for-woocommerce'),
                /* translators: 1: carrier and service, 2: its price */
                'selected_price' => __('%1$s is %2$s.', 'sure-as-ship-for-woocommerce'),
                'nothing_booked' => __('Nothing was booked: check the price, then choose Book Shipment.', 'sure-as-ship-for-woocommerce'),
                /* translators: %s: carrier and service */
                'service_gone' => __('%s is no longer offered for this order. Choose a service.', 'sure-as-ship-for-woocommerce'),
                'get_prices' => __('Get prices', 'sure-as-ship-for-woocommerce'),
                'update_prices' => __('Update prices', 'sure-as-ship-for-woocommerce'),
                /* translators: 1: which parcel was removed, 2: how many are left */
                'parcel_removed_one' => __('Parcel %1$d removed. %2$d parcel.', 'sure-as-ship-for-woocommerce'),
                /* translators: 1: which parcel was removed, 2: how many are left */
                'parcel_removed' => __('Parcel %1$d removed. %2$d parcels.', 'sure-as-ship-for-woocommerce'),
                /* translators: %d: services */
                'services_one' => __('%d service can be booked.', 'sure-as-ship-for-woocommerce'),
                /* translators: %d: services */
                'services' => __('%d services can be booked.', 'sure-as-ship-for-woocommerce'),
                /* translators: %d: which parcel */
                'parcel_number' => __('Parcel %d', 'sure-as-ship-for-woocommerce'),
                /* translators: %d: which parcel */
                'remove_parcel' => __('Remove parcel %d', 'sure-as-ship-for-woocommerce'),
                'parcel_fields' => [
                    ['name' => 'weight', 'label' => SureAsShip_Item_Facts::weight_label()],
                    ['name' => 'length', 'label' => SureAsShip_Item_Facts::side_label('length')],
                    ['name' => 'width', 'label' => SureAsShip_Item_Facts::side_label('width')],
                    ['name' => 'height', 'label' => SureAsShip_Item_Facts::side_label('height')],
                ],
                'max_parcels' => SureAsShip_Item_Facts::MAX_PARCELS,
                'book_with_sas' => __('Book with Sure As Ship', 'sure-as-ship-for-woocommerce'),
                'void_shipment' => __('Void Shipment', 'sure-as-ship-for-woocommerce'),
                'voiding_return' => __('Voiding return...', 'sure-as-ship-for-woocommerce'),
                'void_return' => __('Void Return', 'sure-as-ship-for-woocommerce'),
                'refresh_tracking' => __('Refresh tracking', 'sure-as-ship-for-woocommerce'),
                'refreshing_tracking' => __('Refreshing tracking...', 'sure-as-ship-for-woocommerce'),
                'create_return_label' => __('Create Return Label', 'sure-as-ship-for-woocommerce'),
                'create_return_qr' => __('Create Return QR', 'sure-as-ship-for-woocommerce'),
                'no_rates' => __('No shipping rates available.', 'sure-as-ship-for-woocommerce'),
                'error' => __('An error occurred. Please try again.', 'sure-as-ship-for-woocommerce'),
                'confirm_void' => __('Void this shipment? The label can no longer be used.', 'sure-as-ship-for-woocommerce'),
                'confirm_return' => __('Create a return label for this order? It is billed to your Sure As Ship account now, when it is created (a test key is never charged).', 'sure-as-ship-for-woocommerce'),
                /* translators: %s: box name */
                'confirm_delete_box' => __('Delete "%s"?', 'sure-as-ship-for-woocommerce'),
                'this_box' => __('this box', 'sure-as-ship-for-woocommerce'),
                /* translators: %s: location name */
                'confirm_delete_location' => __('Delete "%s"?', 'sure-as-ship-for-woocommerce'),
                'this_location' => __('this location', 'sure-as-ship-for-woocommerce'),
                'need_one_location' => __('You must have at least one shipping origin location.', 'sure-as-ship-for-woocommerce'),
                'cannot_delete_default' => __('Cannot delete the default location. Set another location as default first.', 'sure-as-ship-for-woocommerce'),
                'location' => __('Location', 'sure-as-ship-for-woocommerce'),
                'default' => __('Default', 'sure-as-ship-for-woocommerce'),
                'boxes_added' => __('Carrier box sizes were added, unticked. Tick the boxes you actually use, then save.', 'sure-as-ship-for-woocommerce'),
                'show' => __('Show', 'sure-as-ship-for-woocommerce'),
                'hide' => __('Hide', 'sure-as-ship-for-woocommerce'),
                'show_key' => __('Show API key', 'sure-as-ship-for-woocommerce'),
                'origin_warning' => __('Shipping rates may differ from checkout. You will be asked to confirm before booking.', 'sure-as-ship-for-woocommerce'),
                'origin_changed_simple' => __('The ship-from location has changed, so the rate may differ from checkout. Book anyway?', 'sure-as-ship-for-woocommerce'),
                /* translators: 1: previous location name, 2: new location name */
                'origin_changed' => __('Ship-from location changed from "%1$s" to "%2$s".', 'sure-as-ship-for-woocommerce'),
                /* translators: 1: rate from the default location, 2: rate from the selected location */
                'rate_changed' => __('Rate from the default location: %1$s. Rate from the selected location: %2$s.', 'sure-as-ship-for-woocommerce'),
                'rate_same' => __('The rate is the same from both locations.', 'sure-as-ship-for-woocommerce'),
                /* translators: %s: location name */
                'proceed_from' => __('Book from "%s"?', 'sure-as-ship-for-woocommerce'),
                /* translators: %d: number of business days */
                'business_days' => __('%d business days', 'sure-as-ship-for-woocommerce'),
                'business_day' => __('1 business day', 'sure-as-ship-for-woocommerce'),
                'exporting' => __('Sending products to Sure As Ship...', 'sure-as-ship-for-woocommerce'),
                'checking_boxes' => __('Checking your products...', 'sure-as-ship-for-woocommerce'),
                /* translators: 1: products checked so far, 2: products and variations in all */
                'box_check_progress' => __('Checked %1$d of %2$d products and variations...', 'sure-as-ship-for-woocommerce'),
                /* translators: 1: products and variations sent so far, 2: products and variations in the store */
                'export_progress' => __('Sent %1$d of %2$d products and variations...', 'sure-as-ship-for-woocommerce'),
                /* translators: 1: products sent so far, 2: products being sent */
                'recheck_progress' => __('Sent %1$d of %2$d products...', 'sure-as-ship-for-woocommerce'),
            ],
        ]);
    }

    /**
     * Plugin action links
     */
    public function plugin_action_links($links) {
        $settings_link = sprintf(
            '<a href="%s">%s</a>',
            esc_url(admin_url('admin.php?page=wc-settings&tab=shipping&section=sureasship')),
            esc_html__('Settings', 'sure-as-ship-for-woocommerce')
        );
        array_unshift($links, $settings_link);
        return $links;
    }

    /**
     * WooCommerce missing notice
     */
    public function woocommerce_missing_notice() {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!current_user_can('activate_plugins') || !$screen || $screen->id !== 'plugins') {
            return;
        }
        ?>
        <div class="notice notice-error">
            <p><?php esc_html_e('Sure As Ship for WooCommerce requires WooCommerce to be installed and active.', 'sure-as-ship-for-woocommerce'); ?></p>
        </div>
        <?php
    }

    /**
     * Remember that this user dismissed the setup reminder.
     */
    public function dismiss_setup_notice() {
        if (!isset($_GET['sureasship_dismiss_setup']) || !current_user_can('manage_woocommerce')) {
            return;
        }
        check_admin_referer('sureasship_dismiss_setup');
        update_user_meta(get_current_user_id(), self::SETUP_NOTICE_DISMISSED_META, 1);
        wp_safe_redirect(remove_query_arg(['sureasship_dismiss_setup', '_wpnonce']));
        exit;
    }

    /**
     * Setup and configuration notices, shown only to store managers and only on
     * the screens listed in NOTICE_SCREENS.
     */
    /**
     * What to do when the store and the account use different currencies. The merchant
     * can fix either side: a Sure As Ship account's billing currency can be switched in
     * its Company settings until its first shipment, so "contact us" is only the last step.
     */
    private static function currency_mismatch_text(string $store, string $account): string {
        return sprintf(
            /* translators: 1: store currency code, 2: Sure As Ship account billing currency code */
            __('Sure As Ship rates are hidden at checkout: your store sells in %1$s but your Sure As Ship account is billed in %2$s. Set your store currency to %2$s, or switch your Sure As Ship billing currency to %1$s in Company settings. You can switch it yourself until your first shipment; after that, contact Sure As Ship.', 'sure-as-ship-for-woocommerce'),
            $store,
            $account
        );
    }

    public function admin_notices() {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }
        // Guideline 11: only the screens where the notice is actionable — Plugins,
        // WooCommerce Settings and the order screens — never the whole dashboard.
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $screen_id = $screen ? (string) $screen->id : '';
        if (!in_array($screen_id, self::NOTICE_SCREENS, true)) {
            return;
        }

        $this->auto_book_failure_notice();
        $this->cancelled_label_notice();

        $settings_url = admin_url('admin.php?page=wc-settings&tab=shipping&section=sureasship');

        // A fresh client: on the request that saves the key, $this->api still holds
        // the key from before the save.
        if (!(new SureAsShip_API())->is_configured()) {
            // The setup reminder: Plugins and WooCommerce Settings only, not on the
            // Sure As Ship settings page itself, and dismissible for good.
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen check
            $on_own_settings = isset($_GET['section']) && sanitize_key(wp_unslash($_GET['section'])) === 'sureasship';
            if (in_array($screen_id, ['plugins', 'woocommerce_page_wc-settings'], true)
                && !$on_own_settings
                && !get_user_meta(get_current_user_id(), self::SETUP_NOTICE_DISMISSED_META, true)
            ) {
                printf(
                    '<div class="notice notice-info"><p>%s <a href="%s">%s</a> | <a href="%s">%s</a></p></div>',
                    esc_html__('Sure As Ship for WooCommerce is almost ready: add your API key to show live rates at checkout.', 'sure-as-ship-for-woocommerce'),
                    esc_url($settings_url),
                    esc_html__('Open Sure As Ship settings', 'sure-as-ship-for-woocommerce'),
                    esc_url(wp_nonce_url(add_query_arg('sureasship_dismiss_setup', '1'), 'sureasship_dismiss_setup')),
                    esc_html__('Dismiss this notice', 'sure-as-ship-for-woocommerce')
                );
            }
            return;
        }

        $this->phone_at_checkout_notice();
        $this->outside_canada_notice();

        $mismatch = get_option(SureAsShip_Shipping_Method::CURRENCY_MISMATCH_OPTION);
        if (is_array($mismatch) && !empty($mismatch['store']) && !empty($mismatch['account'])) {
            printf(
                '<div class="notice notice-error"><p>%s <a href="%s" target="_blank" rel="noopener noreferrer">%s</a></p></div>',
                esc_html(self::currency_mismatch_text((string) $mismatch['store'], (string) $mismatch['account'])),
                esc_url($this->api->dashboard_url('/user/company')),
                esc_html__('Open Company settings in Sure As Ship', 'sure-as-ship-for-woocommerce')
            );
        }

        $blocked = get_option(SureAsShip_Shipping_Method::ACCOUNT_BLOCKED_OPTION);
        if (is_array($blocked) && !empty($blocked['code'])) {
            // A suspended account shows the API's own words when it sent them: for a suspension over
            // overdue invoices they say paying in full restores it, which a fixed line could not know.
            $reason = $blocked['code'] === 'BYOC_NOT_CONFIGURED'
                ? __('your account is on the BYOC-only plan and has no carrier account set up.', 'sure-as-ship-for-woocommerce')
                : (!empty($blocked['message']) && is_string($blocked['message'])
                    ? $blocked['message']
                    : __('your account is suspended. Please contact Sure As Ship support.', 'sure-as-ship-for-woocommerce'));
            printf(
                '<div class="notice notice-error"><p>%s</p></div>',
                esc_html(sprintf(
                    /* translators: %s: why Sure As Ship will not quote, e.g. "your account is suspended." */
                    __('Sure As Ship rates are not shown at checkout: %s Customers see your fallback rate instead (if it is enabled in Sure As Ship settings), and those orders are not booked automatically.', 'sure-as-ship-for-woocommerce'),
                    $reason
                ))
            );
        }

        $hs_required = get_option(SureAsShip_Shipping_Method::HS_CODE_REQUIRED_OPTION);
        if (is_array($hs_required)) {
            $links = [];
            foreach ((array) ($hs_required['products'] ?? []) as $product_id => $name) {
                $links[] = sprintf('<a href="%s">%s</a>', esc_url(admin_url('post.php?post=' . (int) $product_id . '&action=edit')), esc_html((string) $name));
            }
            printf(
                '<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p>%s</div>',
                esc_html__('Sure As Ship could not estimate prepaid duties at checkout because a product has no HS tariff code, so orders to the U.S., and Canada Post orders to the EU, are quoted without duties and cannot be booked until it has one. Add a Harmonized Code (HS) on each product\'s Shipping tab, or set a Default Harmonized Code (HS) in Sure As Ship settings.', 'sure-as-ship-for-woocommerce'),
                esc_url($settings_url),
                esc_html__('Open Sure As Ship settings', 'sure-as-ship-for-woocommerce'),
                $links
                    ? '<p>' . esc_html__('Products with no HS code:', 'sure-as-ship-for-woocommerce') . ' ' . wp_kses_post(implode(', ', $links)) . '</p>'
                    : ''
            );
        }

        $ddp_unavailable = get_option(SureAsShip_Shipping_Method::US_DDP_UNAVAILABLE_OPTION);
        if (is_array($ddp_unavailable) && (int) ($ddp_unavailable['time'] ?? 0) < time() - SureAsShip_Shipping_Method::US_DDP_NOTICE_DAYS * DAY_IN_SECONDS) {
            delete_option(SureAsShip_Shipping_Method::US_DDP_UNAVAILABLE_OPTION);
        } elseif (is_array($ddp_unavailable)) {
            $links = [];
            foreach ((array) ($ddp_unavailable['products'] ?? []) as $product_id => $name) {
                $links[] = sprintf('<a href="%s">%s</a>', esc_url(admin_url('post.php?post=' . (int) $product_id . '&action=edit')), esc_html((string) $name));
            }
            printf(
                '<div class="notice notice-warning"><p>%s <a href="%s" target="_blank" rel="noopener noreferrer">%s</a></p>%s</div>',
                esc_html(sprintf(
                    /* translators: %d: number of days the notice stays */
                    __('Sure As Ship left U.S. rates with prepaid duty out of checkout for a cart: an item in it falls under a U.S. anti-dumping or countervailing duty order, or an import quota. U.S. customs requires a formal entry for these goods, so the duty cannot be prepaid and Canada Post cannot carry them. FedEx, Purolator and UPS rates are still offered for such a cart when the recipient pays the duties, which is set in your Sure As Ship company settings; otherwise, leave the item out of U.S. orders. This notice goes away %d days after the last such cart.', 'sure-as-ship-for-woocommerce'),
                    SureAsShip_Shipping_Method::US_DDP_NOTICE_DAYS
                )),
                esc_url($this->api->dashboard_url('/user/company')),
                esc_html__('Open Company settings in Sure As Ship', 'sure-as-ship-for-woocommerce'),
                $links
                    ? '<p>' . esc_html__('Products in that cart:', 'sure-as-ship-for-woocommerce') . ' ' . wp_kses_post(implode(', ', $links)) . '</p>'
                    : ''
            );
        }
    }

    /**
     * Orders whose background booking gave up, with the reason and a link to each.
     * An entry disappears when the order is booked; one whose order is gone, or that
     * is older than 14 days, is pruned here.
     */
    /**
     * WooCommerce's checkout phone field: 'required', 'optional' or 'hidden', by WooCommerce's
     * own rule (the block and classic checkouts share it; optional unless changed for the block).
     */
    public static function checkout_phone_field(): string {
        $utils = '\\Automattic\\WooCommerce\\Blocks\\Utils\\CartCheckoutUtils';
        if (class_exists($utils)) {
            return (string) $utils::get_phone_field_visibility();
        }
        return (string) get_option('woocommerce_checkout_phone_field', 'required');
    }

    /**
     * On the Sure As Ship settings page, for a store whose Sure As Ship rates reach another
     * country while its checkout does not require a phone number: carriers need one across a
     * border, and an order without it can't be booked (the Shopify app's dashboard tip, hub
     * 2026-11-28, order #1063). WooCommerce says which, so the tip shows only when it applies.
     */
    private function phone_at_checkout_notice(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen check
        $section = isset($_GET['section']) ? sanitize_key(wp_unslash($_GET['section'])) : '';
        if ($section !== 'sureasship' || self::checkout_phone_field() === 'required') {
            return;
        }
        $origin = strtoupper((string) (SureAsShip_Shipping_Method::get_default_origin()['country'] ?? '')) ?: 'CA';
        if (!SureAsShip_Shipping_Method::quotes_outside($origin)) {
            return;
        }
        printf(
            '<div class="notice notice-info" id="sureasship-phone-at-checkout"><p><strong>%s</strong></p><p>%s</p></div>',
            esc_html__('Ask for the customer’s phone number at checkout', 'sure-as-ship-for-woocommerce'),
            esc_html__('Carriers need the customer’s phone number to ship a parcel to another country, and your checkout doesn’t require it. An order without one can’t be booked until you add it. To require it, edit your Checkout page, select the Checkout block, and under Address Fields set Phone to Required. With the classic checkout, it is under Appearance, Customize, WooCommerce, Checkout: set Phone field to Required.', 'sure-as-ship-for-woocommerce')
        );
    }

    /**
     * Whether this store's Sure As Ship rates are offered to shoppers outside Canada, from a
     * ship-from in Canada (the account's switch is about parcels leaving Canada).
     */
    private static function sells_outside_canada(): bool {
        $origin = strtoupper((string) (SureAsShip_Shipping_Method::get_default_origin()['country'] ?? '')) ?: 'CA';
        return $origin === 'CA' && SureAsShip_Shipping_Method::quotes_outside('CA');
    }

    /**
     * On the Sure As Ship settings page, for a store whose Sure As Ship rates reach another
     * country while its account can't ship outside Canada: shoppers there see no rates, and
     * nothing else says why (the Shopify app's dashboard says it, hub 2026-11-28, item 4).
     */
    private function outside_canada_notice(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen check
        $section = isset($_GET['section']) ? sanitize_key(wp_unslash($_GET['section'])) : '';
        if ($section !== 'sureasship' || !$this->api instanceof SureAsShip_API || !self::sells_outside_canada()) {
            return;
        }
        $message = $this->api->outside_canada_message();
        if ($message === '') {
            return;
        }
        printf(
            '<div class="notice notice-warning" id="sureasship-outside-canada"><p><strong>%s</strong></p><p>%s %s</p></div>',
            esc_html__('Your account can’t ship outside Canada yet', 'sure-as-ship-for-woocommerce'),
            esc_html($message),
            esc_html__('Until then, shoppers outside Canada see no Sure As Ship rates at checkout, and their orders can’t be booked.', 'sure-as-ship-for-woocommerce')
        );
    }

    /**
     * Orders cancelled while their label is still booked (SureAsShip_Order_Handler::note_cancelled),
     * until the label is voided, the order is no longer cancelled, or 14 days have passed.
     */
    private function cancelled_label_notice(): void {
        $cancelled = get_option(SureAsShip_Order_Handler::CANCELLED_LABELS_OPTION, []);
        if (!is_array($cancelled) || empty($cancelled)) {
            return;
        }
        $handler = new SureAsShip_Order_Handler($this->api);
        $items = [];
        $kept = [];
        foreach ($cancelled as $order_id => $time) {
            $order = wc_get_order((int) $order_id);
            if (!$order instanceof WC_Order || !$order->has_status('cancelled') || (int) $time < time() - 14 * DAY_IN_SECONDS) {
                continue;
            }
            $shipments = $handler->get_shipments($order);
            if ($shipments === []) {
                continue;
            }
            $kept[$order_id] = $time;
            $tracking = implode(', ', $handler->tracking_numbers($order));
            $items[] = sprintf(
                '<li><a href="%s">%s</a>%s</li>',
                esc_url($order->get_edit_order_url()),
                /* translators: %s: order number */
                esc_html(sprintf(__('Order #%s', 'sure-as-ship-for-woocommerce'), $order->get_order_number())),
                $tracking !== '' ? esc_html(' (' . $tracking . ')') : ''
            );
        }
        if (count($kept) !== count($cancelled)) {
            update_option(SureAsShip_Order_Handler::CANCELLED_LABELS_OPTION, $kept, false);
        }
        if (empty($items)) {
            return;
        }
        printf(
            '<div class="notice notice-warning"><p>%s</p><ul>%s</ul></div>',
            esc_html__('These orders were cancelled after Sure As Ship booked their labels. The labels are still active: nothing has been voided. If a parcel hasn’t been handed to the carrier, open its order and choose Void to cancel the label.', 'sure-as-ship-for-woocommerce'),
            wp_kses_post(implode('', $items))
        );
    }

    private function auto_book_failure_notice(): void {
        $failures = get_option(SureAsShip_Order_Handler::AUTO_BOOK_FAILURES_OPTION, []);
        if (!is_array($failures) || empty($failures)) {
            return;
        }

        $handler = new SureAsShip_Order_Handler($this->api);
        $items = [];
        $kept = [];
        foreach ($failures as $order_id => $failure) {
            $order = wc_get_order((int) $order_id);
            if (!$order instanceof WC_Order || !is_array($failure) || (int) ($failure['time'] ?? 0) < time() - 14 * DAY_IN_SECONDS) {
                continue;
            }
            $kept[$order_id] = $failure;
            // Cancelled since, or at a rate no longer shipped with a carrier: nothing to fix or book.
            if ($handler->booking_refusal($order) !== '') {
                continue;
            }
            $items[] = sprintf(
                '<li><a href="%s">%s</a>: %s</li>',
                esc_url($order->get_edit_order_url()),
                /* translators: %s: order number */
                esc_html(sprintf(__('Order #%s', 'sure-as-ship-for-woocommerce'), $order->get_order_number())),
                esc_html($handler->current_failure_message($order, $failure))
            );
        }

        if (count($kept) !== count($failures)) {
            update_option(SureAsShip_Order_Handler::AUTO_BOOK_FAILURES_OPTION, $kept, false);
        }
        if (empty($items)) {
            return;
        }

        printf(
            '<div class="notice notice-error"><p>%s</p><ul>%s</ul></div>',
            esc_html__('Sure As Ship could not book these orders automatically. Open each order to fix it and book it:', 'sure-as-ship-for-woocommerce'),
            wp_kses_post(implode('', $items))
        );
    }

    /**
     * Record a refused manual booking on the order, so the reason stays after the
     * alert is closed. Only refusals (4xx) are noted: a timeout, outage or rate limit (429)
     * is retried on the spot and would only clutter the notes. A 409 is noted only when it is final
     * (booked at the carrier, unpaid or unconfirmed: support must settle it); a price
     * change is shown in the dialog, which offers the new price.
     */
    private function note_manual_booking_failure(WC_Order $order, WP_Error $error): void {
        $data = $error->get_error_data();
        $status = is_array($data) ? (int) ($data['status'] ?? 0) : 0;
        if ($error->get_error_code() !== 'booking_failed' || $status < 400 || SureAsShip_API::is_temporary_failure($status)
            || ($status === 409 && !SureAsShip_Order_Handler::is_final_conflict($error))) {
            return;
        }
        if (SureAsShip_Order_Handler::is_final_conflict($error)) {
            $order->add_order_note(SureAsShip_Order_Handler::final_conflict_note($error));
            return;
        }
        $order->add_order_note(sprintf(
            /* translators: %s: error message */
            __('Sure As Ship booking failed: %s', 'sure-as-ship-for-woocommerce'),
            $error->get_error_message()
        ));
    }

    /**
     * Queue a background booking when an order reaches the auto-book status.
     *
     * @param int $order_id
     */
    public function maybe_queue_auto_book($order_id) {
        $order = wc_get_order($order_id);
        if (!$order instanceof WC_Order) {
            return;
        }

        $handler = new SureAsShip_Order_Handler($this->api);
        if (!$handler->should_auto_book($order)) {
            return;
        }

        $args = ['order_id' => (int) $order->get_id()];
        if (function_exists('as_enqueue_async_action') && function_exists('as_next_scheduled_action')) {
            if (as_next_scheduled_action(self::AUTO_BOOK_HOOK, $args, 'sureasship') === false) {
                as_enqueue_async_action(self::AUTO_BOOK_HOOK, $args, 'sureasship');
            }
            return;
        }

        // Action Scheduler ships with WooCommerce; this is only a safety net.
        $handler->run_auto_book($order);
    }

    /**
     * Action Scheduler callback: book the order.
     *
     * @param int $order_id
     */
    public function run_auto_book($order_id) {
        $order = wc_get_order((int) $order_id);
        if (!$order instanceof WC_Order) {
            return;
        }
        $handler = new SureAsShip_Order_Handler($this->api);
        $handler->run_auto_book($order);
    }

    /**
     * An order cancelled after its label was booked: an order note and a notice
     * (SureAsShip_Order_Handler::note_cancelled). Nothing is voided.
     *
     * @param int $order_id
     * @param WC_Order|null $order
     */
    public function order_cancelled($order_id, $order = null) {
        $order = $order instanceof WC_Order ? $order : wc_get_order((int) $order_id);
        if ($order instanceof WC_Order) {
            (new SureAsShip_Order_Handler($this->api))->note_cancelled($order);
        }
    }

    /**
     * Add tracking info to order emails
     */
    public function add_tracking_to_email($order, $sent_to_admin, $plain_text, $email = null) {
        if (!$order instanceof WC_Order || !is_object($email) || empty($email->id)) {
            return;
        }

        // Only show on certain emails
        if (!in_array($email->id, ['customer_completed_order', 'customer_processing_order'], true)) {
            return;
        }

        // "Tracking Email" off means no tracking emails, including this block in the
        // Processing/Completed emails (it used to be added regardless — 2026-09-13 QA).
        $settings = get_option('woocommerce_sureasship_settings', []);
        if (is_array($settings) && ($settings['notify_customer'] ?? 'yes') === 'no') {
            return;
        }

        $tracking_number = (string) $order->get_meta('_sureasship_tracking_number');
        $carrier = (string) $order->get_meta('_sureasship_carrier_name');
        $tracking_url = (string) $order->get_meta('_sureasship_tracking_url');

        // A test key's sandbox number tracks nothing: never in the shopper's email.
        if ($tracking_number === '' || SureAsShip_Order_Handler::booked_on_test_key($order)) {
            return;
        }

        // Several parcels: every number, each with its own link.
        $parcels = (new SureAsShip_Order_Handler($this->api))->tracking_parcels($order);
        if (count($parcels) > 1) {
            if ($plain_text) {
                echo "\n\n" . esc_html__('Tracking Information', 'sure-as-ship-for-woocommerce') . "\n" . esc_html($carrier) . "\n";
                foreach ($parcels as $parcel) {
                    echo esc_html(SureAsShip_Parcel_Tracking::text($parcel)) . "\n" . ($parcel['url'] !== '' ? esc_url_raw($parcel['url']) . "\n" : '');
                }
                return;
            }
            echo '<h2>' . esc_html__('Tracking Information', 'sure-as-ship-for-woocommerce') . '</h2>';
            echo '<p><strong>' . esc_html($carrier) . ':</strong></p><ul>';
            foreach ($parcels as $parcel) {
                echo '<li>' . wp_kses_post(SureAsShip_Parcel_Tracking::html($parcel)) . '</li>';
            }
            echo '</ul>';
            return;
        }

        if ($plain_text) {
            echo "\n\n" . esc_html__('Tracking Information', 'sure-as-ship-for-woocommerce') . "\n";
            echo esc_html($carrier . ': ' . $tracking_number) . "\n";
            if ($tracking_url !== '') {
                echo esc_url_raw($tracking_url) . "\n";
            }
            return;
        }

        echo '<h2>' . esc_html__('Tracking Information', 'sure-as-ship-for-woocommerce') . '</h2>';
        echo '<p><strong>' . esc_html($carrier) . ':</strong> ';
        if ($tracking_url !== '') {
            echo '<a href="' . esc_url($tracking_url) . '">' . esc_html($tracking_number) . '</a>';
        } else {
            echo esc_html($tracking_number);
        }
        echo '</p>';
    }

    /**
     * Add tracking to order details page
     */
    public function add_tracking_to_order_details($order) {
        if (!$order instanceof WC_Order) {
            return;
        }

        $tracking_number = (string) $order->get_meta('_sureasship_tracking_number');
        $carrier = (string) $order->get_meta('_sureasship_carrier_name');
        $tracking_url = (string) $order->get_meta('_sureasship_tracking_url');

        // Nor on the shopper's order page.
        if ($tracking_number === '' || SureAsShip_Order_Handler::booked_on_test_key($order)) {
            return;
        }
        $parcels = (new SureAsShip_Order_Handler($this->api))->tracking_parcels($order);

        echo '<h2>' . esc_html__('Shipment Tracking', 'sure-as-ship-for-woocommerce') . '</h2>';
        echo '<table class="woocommerce-table shop_table"><tbody>';
        echo '<tr><th>' . esc_html__('Carrier', 'sure-as-ship-for-woocommerce') . '</th><td>' . esc_html($carrier) . '</td></tr>';
        echo '<tr><th>' . (count($parcels) > 1 ? esc_html__('Tracking Numbers', 'sure-as-ship-for-woocommerce') : esc_html__('Tracking Number', 'sure-as-ship-for-woocommerce')) . '</th><td>';
        if (count($parcels) > 1) {
            // Several parcels: every number, each with its own link.
            echo wp_kses_post(implode('<br>', array_map(static fn(array $p): string => SureAsShip_Parcel_Tracking::html($p, ' target="_blank" rel="noopener noreferrer"'), $parcels)));
        } elseif ($tracking_url !== '') {
            echo '<a href="' . esc_url($tracking_url) . '" target="_blank" rel="noopener noreferrer">' . esc_html($tracking_number) . '</a>';
        } else {
            echo esc_html($tracking_number);
        }
        echo '</td></tr>';
        echo '</tbody></table>';
    }

    /**
     * Render HS code + country-of-manufacture fields on the product
     * Shipping tab. Saved as product meta and read by the order handler
     * when building commodities for international shipments.
     */
    public function render_product_customs_fields(): void {
        echo '<div class="options_group">';
        echo '<p class="form-field sureasship-product-customs-heading"><strong>' .
             esc_html__('Sure As Ship — International Customs', 'sure-as-ship-for-woocommerce') .
             '</strong></p>';

        woocommerce_wp_text_input([
            'id'          => '_sureasship_hs_code',
            'label'       => __('Harmonized Code (HS)', 'sure-as-ship-for-woocommerce'),
            'placeholder' => '6109.10.00',
            'desc_tip'    => true,
            'description' => __('HS / harmonized tariff code for this product. Used on the customs invoice for international shipments. Falls back to the shipping-method default when blank.', 'sure-as-ship-for-woocommerce'),
        ]);

        woocommerce_wp_text_input([
            'id'          => '_sureasship_country_of_manufacture',
            'label'       => __('Country of Manufacture (ISO 2-letter)', 'sure-as-ship-for-woocommerce'),
            'placeholder' => 'US',
            'desc_tip'    => true,
            'custom_attributes' => ['maxlength' => '2'],
            'description' => __('Two-letter ISO country code where this product is manufactured (e.g. US, CN, MX). Falls back to the shipping-method default when blank.', 'sure-as-ship-for-woocommerce'),
        ]);

        // EU product identifiers (from 2026-11-01): the part number here; the barcode is
        // WooCommerce's own GTIN field on the Inventory tab (SureAsShip_API::eu_product_ids).
        woocommerce_wp_text_input([
            'id'          => SureAsShip_API::PART_NUMBER_META,
            'label'       => __('Manufacturer part or model number', 'sure-as-ship-for-woocommerce'),
            'desc_tip'    => true,
            'custom_attributes' => ['maxlength' => (string) SureAsShip_API::PART_NUMBER_MAX],
            'description' => __('EU customs asks for it on parcels to the EU. If you make the product yourself, use your own model number. When blank, the product\'s SKU is sent instead. The barcode sent is the product\'s GTIN, UPC, EAN, or ISBN on the Inventory tab (a variation\'s own, on the Variations tab), when it has one.', 'sure-as-ship-for-woocommerce'),
        ]);

        echo '</div>';

        $this->render_product_us_customs_fields();
    }

    /**
     * Agency-reviewed categories U.S. customs screens a postal parcel for, keyed by the
     * code the API takes in `regulated`.
     *
     * @return array<string,string>
     */
    private function us_regulated_labels(): array {
        return [
            'food'        => __('Food or drink', 'sure-as-ship-for-woocommerce'),
            'cosmetics'   => __('Cosmetics or skin care', 'sure-as-ship-for-woocommerce'),
            'supplements' => __('Supplements', 'sure-as-ship-for-woocommerce'),
            'medicine'    => __('Medicine', 'sure-as-ship-for-woocommerce'),
            'pet'         => __('Pet products', 'sure-as-ship-for-woocommerce'),
            'children'    => __('A children\'s product (12 and under)', 'sure-as-ship-for-woocommerce'),
            'wood_plant'  => __('Wood or plant products (including wooden frames)', 'sure-as-ship-for-woocommerce'),
            'animal'      => __('Animal materials (leather, feathers, shells)', 'sure-as-ship-for-woocommerce'),
        ];
    }

    /**
     * The regulated-goods notice as the product editor shows it. assets/js/product.js
     * builds the same markup when a category is ticked.
     */
    private static function regulated_notice_html(string $notice): string {
        return '<p class="notice notice-warning inline sureasship-regulated-warning">' . esc_html($notice) . '</p>';
    }

    /**
     * Product details U.S. customs asks of a parcel from 2026-10-22: steel and aluminum
     * with their origins (Section 232), the agency screen, and the CUSMA claim. Sent on
     * each customs line by SureAsShip_API::build_commodity. A question left unanswered
     * has no meta, so the line leaves its key out; "none" is stored as an empty list.
     */
    private function render_product_us_customs_fields(): void {
        global $product_object;
        $product = $product_object instanceof WC_Product ? $product_object : wc_get_product((int) get_the_ID());
        if (!$product instanceof WC_Product) {
            return;
        }

        $metals = $product->get_meta('_sureasship_metals');
        $metals_none = $product->meta_exists('_sureasship_metals') && $metals === [];
        $metal = [];
        foreach (is_array($metals) ? $metals : [] as $entry) {
            if (is_array($entry) && isset($entry['material']) && !isset($metal[$entry['material']])) {
                $metal[$entry['material']] = $entry;
            }
        }
        $regulated = $product->get_meta('_sureasship_regulated');
        $regulated_none = $product->meta_exists('_sureasship_regulated') && $regulated === [];
        $regulated = is_array($regulated) ? $regulated : [];

        echo '<div class="options_group">';
        echo '<p class="form-field sureasship-product-customs-heading"><strong>' .
             esc_html__('Sure As Ship — U.S. Customs', 'sure-as-ship-for-woocommerce') .
             '</strong><br>' .
             esc_html__('U.S. customs asks these of every parcel to the U.S. Answer what you know; a question left blank is not sent.', 'sure-as-ship-for-woocommerce') .
             '</p>';

        // Section 232: an aluminum or steel entry exists when any of its fields is filled.
        // No placeholder: a grey "CA" in an empty origin field reads as an answer, and a
        // missing origin is charged the highest rate.
        $country_input = static function (string $id, string $label, string $description, string $value): void {
            woocommerce_wp_text_input([
                'id'                => $id,
                'label'             => $label,
                'value'             => $value,
                'desc_tip'          => true,
                'custom_attributes' => ['maxlength' => '2'],
                'description'       => $description,
            ]);
        };
        $percent_input = static function (string $id, string $label, string $value): void {
            woocommerce_wp_text_input([
                'id'                => $id,
                'label'             => $label,
                'value'             => $value,
                'type'              => 'number',
                'desc_tip'          => true,
                'custom_attributes' => ['min' => '0.01', 'max' => '100', 'step' => '0.01'],
                'description'       => __('Your best estimate of how much of the product, by value, is this metal. Required: U.S. customs cannot use the answer without it.', 'sure-as-ship-for-woocommerce'),
            ]);
        };

        $al = $metal['aluminum'] ?? [];
        $percent_input('_sureasship_aluminum_percent', __('Aluminum: percent of product', 'sure-as-ship-for-woocommerce'), isset($al['percent']) ? (string) $al['percent'] : '');
        $country_input('_sureasship_aluminum_smelt_country', __('Aluminum: country of smelt (ISO 2-letter)', 'sure-as-ship-for-woocommerce'), __('Where the aluminum was smelted. Without it, the U.S. charges the highest Section 232 rate.', 'sure-as-ship-for-woocommerce'), (string) ($al['smelt_country'] ?? ''));
        $country_input('_sureasship_aluminum_smelt_country_secondary', __('Aluminum: second country of smelt (optional)', 'sure-as-ship-for-woocommerce'), __('Only if the aluminum was smelted in two countries.', 'sure-as-ship-for-woocommerce'), (string) ($al['smelt_country_secondary'] ?? ''));
        $country_input('_sureasship_aluminum_cast_country', __('Aluminum: country of cast (ISO 2-letter)', 'sure-as-ship-for-woocommerce'), __('Where the aluminum was cast. Without it, the U.S. charges the highest Section 232 rate.', 'sure-as-ship-for-woocommerce'), (string) ($al['cast_country'] ?? ''));

        $st = $metal['steel'] ?? [];
        $percent_input('_sureasship_steel_percent', __('Steel: percent of product', 'sure-as-ship-for-woocommerce'), isset($st['percent']) ? (string) $st['percent'] : '');
        $country_input('_sureasship_steel_melt_pour_country', __('Steel: country of melt and pour (ISO 2-letter)', 'sure-as-ship-for-woocommerce'), __('Where the steel was melted and poured. Without it, the U.S. charges the highest Section 232 rate.', 'sure-as-ship-for-woocommerce'), (string) ($st['melt_pour_country'] ?? ''));

        woocommerce_wp_checkbox([
            'id'          => '_sureasship_metals_none',
            'label'       => __('No steel or aluminum', 'sure-as-ship-for-woocommerce'),
            'value'       => $metals_none ? 'yes' : 'no',
            'description' => __('Tick if the product contains neither metal.', 'sure-as-ship-for-woocommerce'),
        ]);

        // The agency screen: one grouped question, with "none of these" as its own answer.
        // While a category is ticked, the notice says customs may hold the parcel; it never
        // blocks booking. assets/js/product.js keeps it in step with the boxes.
        $regulated_notice = __('US customs may ask for more information about this product, and the parcel can be held until it is given.', 'sure-as-ship-for-woocommerce');
        echo '<fieldset class="form-field _sureasship_regulated_field" aria-describedby="sureasship-regulated-notice"><legend>' .
             esc_html__('Is this product any of these?', 'sure-as-ship-for-woocommerce') .
             '</legend><ul class="wc-radios">';
        foreach ($this->us_regulated_labels() as $code => $label) {
            echo '<li><label><input type="checkbox" name="_sureasship_regulated[]" value="' . esc_attr($code) . '"' .
                 checked(in_array($code, $regulated, true), true, false) . '> ' . esc_html($label) . '</label></li>';
        }
        echo '<li><label><input type="checkbox" name="_sureasship_regulated[]" value="none"' .
             checked($regulated_none, true, false) . '> ' . esc_html__('None of these', 'sure-as-ship-for-woocommerce') . '</label></li>';
        echo '</ul><div id="sureasship-regulated-notice" role="status" style="clear:both" data-notice="' . esc_attr($regulated_notice) . '">';
        if ($regulated !== []) {
            echo self::regulated_notice_html($regulated_notice); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in regulated_notice_html().
        }
        echo '</div></fieldset>';

        $cusma = (string) $product->get_meta('_sureasship_cusma');
        woocommerce_wp_select([
            'id'          => '_sureasship_cusma',
            'label'       => __('Made in Canada and qualifies under CUSMA', 'sure-as-ship-for-woocommerce'),
            'value'       => in_array($cusma, ['yes', 'no'], true) ? $cusma : '',
            'options'     => [
                ''    => __('Not answered', 'sure-as-ship-for-woocommerce'),
                'yes' => __('Yes', 'sure-as-ship-for-woocommerce'),
                'no'  => __('No', 'sure-as-ship-for-woocommerce'),
            ],
            'desc_tip'    => true,
            'description' => __('A CUSMA (USMCA) claim can lower U.S. duty.', 'sure-as-ship-for-woocommerce'),
        ]);

        echo '</div>';
    }

    /**
     * Persist the per-product customs fields on save.
     *
     * Runs on woocommerce_admin_process_product_object, after WooCommerce has
     * verified the product edit nonce and the user's capability.
     *
     * @param WC_Product $product
     */
    public function save_product_customs_fields($product): void {
        if (!$product instanceof WC_Product) {
            return;
        }
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verified the product save.
        $hs = isset($_POST['_sureasship_hs_code'])
            ? sanitize_text_field(wp_unslash($_POST['_sureasship_hs_code']))
            : '';
        $com = isset($_POST['_sureasship_country_of_manufacture'])
            ? strtoupper(sanitize_text_field(wp_unslash($_POST['_sureasship_country_of_manufacture'])))
            : '';
        $part = isset($_POST[SureAsShip_API::PART_NUMBER_META])
            ? SureAsShip_API::clean_part_number(sanitize_text_field(wp_unslash($_POST[SureAsShip_API::PART_NUMBER_META])))
            : null;
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        // HS codes are digits with optional dots; anything else is dropped.
        $hs = preg_match('/^[0-9][0-9.]{3,13}$/', $hs) ? $hs : '';
        $com = preg_match('/^[A-Z]{2}$/', $com) ? $com : '';

        $product->update_meta_data('_sureasship_hs_code', $hs);
        $product->update_meta_data('_sureasship_country_of_manufacture', $com);
        // Only when the form had the field: a save without it (quick edit, another form)
        // keeps the part number. A blank field removes it.
        if ($part === '') {
            $product->delete_meta_data(SureAsShip_API::PART_NUMBER_META);
        } elseif ($part !== null) {
            $product->update_meta_data(SureAsShip_API::PART_NUMBER_META, $part);
        }

        $this->save_product_us_customs_fields($product);
    }

    /**
     * Persist the U.S. customs answers (see render_product_us_customs_fields). Nothing
     * filled or ticked removes the meta ("not answered"); "none" stores an empty list.
     * A filled field outweighs a contradicting "none".
     *
     * @param WC_Product $product
     */
    private function save_product_us_customs_fields(WC_Product $product): void {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verified the product save.
        $text = static function (string $key): string {
            return isset($_POST[$key]) ? trim(sanitize_text_field(wp_unslash($_POST[$key]))) : '';
        };
        $regulated_raw = isset($_POST['_sureasship_regulated']) && is_array($_POST['_sureasship_regulated'])
            ? array_map('sanitize_key', wp_unslash($_POST['_sureasship_regulated']))
            : [];
        $metals_none = !empty($_POST['_sureasship_metals_none']);
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        $country = static function (string $raw): ?string {
            $cc = strtoupper($raw);
            return preg_match('/^[A-Z]{2}$/', $cc) ? $cc : null;
        };
        $percent = static function (string $raw): ?float {
            if (!is_numeric($raw)) {
                return null;
            }
            $p = round((float) $raw, 2);
            return ($p > 0 && $p <= 100) ? $p : null;
        };

        $shapes = [
            'aluminum' => ['smelt_country', 'smelt_country_secondary', 'cast_country'],
            'steel'    => ['melt_pour_country'],
        ];
        $metals = [];
        $gaps = [];
        foreach ($shapes as $material => $country_fields) {
            $raw_percent = $text("_sureasship_{$material}_percent");
            $filled = $raw_percent !== '';
            $entry = ['material' => $material];
            if ($percent($raw_percent) !== null) {
                $entry['percent'] = $percent($raw_percent);
            }
            foreach ($country_fields as $field) {
                $raw = $text("_sureasship_{$material}_{$field}");
                $filled = $filled || $raw !== '';
                if ($country($raw) !== null) {
                    $entry[$field] = $country($raw);
                }
            }
            if (!$filled) {
                continue;
            }
            $metals[] = $entry;
            $name = $material === 'steel' ? __('Steel', 'sure-as-ship-for-woocommerce') : __('Aluminum', 'sure-as-ship-for-woocommerce');
            if (!isset($entry['percent'])) {
                $gaps[] = $name . ': ' . __('percent of product (between 0.01 and 100)', 'sure-as-ship-for-woocommerce');
            }
            foreach (['smelt_country' => __('country of smelt', 'sure-as-ship-for-woocommerce'), 'cast_country' => __('country of cast', 'sure-as-ship-for-woocommerce'), 'melt_pour_country' => __('country of melt and pour', 'sure-as-ship-for-woocommerce')] as $field => $words) {
                if (in_array($field, $country_fields, true) && !isset($entry[$field])) {
                    $gaps[] = $name . ': ' . $words;
                }
            }
        }
        if ($metals !== []) {
            $product->update_meta_data('_sureasship_metals', $metals);
        } elseif ($metals_none) {
            $product->update_meta_data('_sureasship_metals', []);
        } else {
            $product->delete_meta_data('_sureasship_metals');
        }
        if ($gaps !== [] && class_exists('WC_Admin_Meta_Boxes')) {
            WC_Admin_Meta_Boxes::add_error(sprintf(
                /* translators: %s: the missing answers, e.g. "Aluminum: country of cast" */
                __('Sure As Ship: U.S. customs needs more about this product\'s metal: %s. An entry without a percent cannot be used, and a missing country means the highest Section 232 rate.', 'sure-as-ship-for-woocommerce'),
                implode('; ', $gaps)
            ));
        }

        $regulated = array_values(array_intersect(array_keys($this->us_regulated_labels()), $regulated_raw));
        if ($regulated !== []) {
            $product->update_meta_data('_sureasship_regulated', $regulated);
        } elseif (in_array('none', $regulated_raw, true)) {
            $product->update_meta_data('_sureasship_regulated', []);
        } else {
            $product->delete_meta_data('_sureasship_regulated');
        }

        $cusma = $text('_sureasship_cusma');
        if (in_array($cusma, ['yes', 'no'], true)) {
            $product->update_meta_data('_sureasship_cusma', $cusma);
        } else {
            $product->delete_meta_data('_sureasship_cusma');
        }
    }

    /** "Ships in its own boxes" on the product's Shipping tab, under its dimensions. */
    public function render_product_own_boxes(): void {
        global $product_object;
        $product = $product_object instanceof WC_Product ? $product_object : wc_get_product((int) get_the_ID());
        $saved = $product instanceof WC_Product ? (array) $product->get_meta(SureAsShip_API::OWN_BOXES_META) : [];
        echo '<fieldset class="form-field sureasship-own-boxes">';
        echo self::own_boxes_inner_html(
            'sureasship_own_boxes',
            'sureasship-own-boxes',
            $saved,
            __('Only for a product that always ships in its own box or boxes, such as one boxed by its maker. Enter each box as it ships: its size, and its weight with the product inside. Each one sold then ships as these boxes, never packed into your boxes or with other items. Leave it empty to pack the product as usual.', 'sure-as-ship-for-woocommerce')
        ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in own_boxes_inner_html().
        echo '</fieldset>';
    }

    /**
     * "Ships in its own boxes" on a variation, under its dimensions.
     *
     * @param int $loop
     * @param array $variation_data
     * @param WP_Post $variation
     */
    public function render_variation_own_boxes($loop, $variation_data, $variation): void {
        $product = wc_get_product($variation instanceof WP_Post ? $variation->ID : 0);
        $saved = $product instanceof WC_Product ? (array) $product->get_meta(SureAsShip_API::OWN_BOXES_META) : [];
        $loop = (int) $loop;
        echo '<fieldset class="form-row form-row-full sureasship-own-boxes">';
        echo self::own_boxes_inner_html(
            'sureasship_own_boxes_variation[' . $loop . ']',
            'sureasship-own-boxes-' . $loop,
            $saved,
            __('Only for a variation that always ships in its own box or boxes. Enter each box as it ships: its size, and its weight with the product inside. Each one sold then ships as these boxes, never packed into your boxes or with other items. Leave it empty to use the boxes on the product\'s Shipping tab, if it has any.', 'sure-as-ship-for-woocommerce')
        ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in own_boxes_inner_html().
        echo '</fieldset>';
    }

    /**
     * The list's legend, description, table and buttons: the saved boxes, then blank rows up
     * to OWN_BOXES_MAX, all but the first blank one hidden until "Add a box" shows it
     * (assets/js/product.js). Every input is named for a screen reader ("Box 2 length (cm)").
     *
     * @param array<int,mixed> $saved The stored boxes, in the store's units
     */
    private static function own_boxes_inner_html(string $name, string $id, array $saved, string $description): string {
        $dim = SureAsShip_Box_Packer::get_dimension_unit();
        $weight = SureAsShip_Box_Packer::get_weight_unit();
        $rows = array_values(array_filter($saved, 'is_array'));
        $columns = [
            /* translators: %s: the store's dimension unit, e.g. cm */
            'length' => [sprintf(__('Length (%s)', 'sure-as-ship-for-woocommerce'), $dim), __('Box %1$d length (%2$s)', 'sure-as-ship-for-woocommerce'), $dim],
            /* translators: %s: the store's dimension unit, e.g. cm */
            'width'  => [sprintf(__('Width (%s)', 'sure-as-ship-for-woocommerce'), $dim), __('Box %1$d width (%2$s)', 'sure-as-ship-for-woocommerce'), $dim],
            /* translators: %s: the store's dimension unit, e.g. cm */
            'height' => [sprintf(__('Height (%s)', 'sure-as-ship-for-woocommerce'), $dim), __('Box %1$d height (%2$s)', 'sure-as-ship-for-woocommerce'), $dim],
            /* translators: %s: the store's weight unit, e.g. kg */
            'weight' => [sprintf(__('Weight (%s)', 'sure-as-ship-for-woocommerce'), $weight), __('Box %1$d weight (%2$s)', 'sure-as-ship-for-woocommerce'), $weight],
        ];
        $html = '<legend id="' . esc_attr($id) . '-legend">' . esc_html__('Ships in its own boxes', 'sure-as-ship-for-woocommerce') . '</legend>';
        $html .= '<p class="description sureasship-own-boxes-description" id="' . esc_attr($id) . '-description">' . esc_html($description) . ' '
            /* translators: %d: the most boxes a product may ship in */
            . esc_html(sprintf(__('Up to %d boxes.', 'sure-as-ship-for-woocommerce'), SureAsShip_API::OWN_BOXES_MAX)) . '</p>';
        $html .= '<table class="sureasship-own-boxes-table" aria-labelledby="' . esc_attr($id) . '-legend" aria-describedby="' . esc_attr($id) . '-description"><thead><tr>';
        $html .= '<th scope="col">' . esc_html__('Box', 'sure-as-ship-for-woocommerce') . '</th>';
        foreach ($columns as [$heading]) {
            $html .= '<th scope="col">' . esc_html($heading) . '</th>';
        }
        $html .= '<td></td></tr></thead><tbody>';
        $shown = count($rows) + 1;
        for ($i = 0; $i < SureAsShip_API::OWN_BOXES_MAX; $i++) {
            $row = $rows[$i] ?? [];
            $html .= '<tr class="sureasship-own-box"' . ($i >= $shown ? ' hidden' : '') . '>';
            /* translators: %d: the box's number in the list */
            $html .= '<th scope="row">' . esc_html(sprintf(__('Box %d', 'sure-as-ship-for-woocommerce'), $i + 1)) . '</th>';
            foreach ($columns as $key => [, $label, $unit]) {
                $value = isset($row[$key]) && is_numeric($row[$key]) ? wc_format_localized_decimal((string) (float) $row[$key]) : '';
                $html .= '<td><input type="text" inputmode="decimal" class="wc_input_decimal" size="6"'
                    . ' name="' . esc_attr($name . '[' . $i . '][' . $key . ']') . '"'
                    . ' value="' . esc_attr($value) . '"'
                    /* translators: 1: the box's number in the list, 2: the unit, e.g. cm */
                    . ' aria-label="' . esc_attr(sprintf($label, $i + 1, $unit)) . '"></td>';
            }
            $html .= '<td><button type="button" class="button sureasship-own-box-remove">'
                /* translators: %d: the box's number in the list */
                . esc_html(sprintf(__('Remove box %d', 'sure-as-ship-for-woocommerce'), $i + 1)) . '</button></td>';
            $html .= '</tr>';
        }
        $html .= '</tbody></table>';
        $html .= '<p class="sureasship-own-boxes-actions"><button type="button" class="button sureasship-own-box-add"' . ($shown >= SureAsShip_API::OWN_BOXES_MAX ? ' hidden' : '') . '>'
            . esc_html__('Add a box', 'sure-as-ship-for-woocommerce') . '</button></p>';
        return $html;
    }

    /**
     * Keep the product's boxes from its edit form. Runs on
     * woocommerce_admin_process_product_object, after WooCommerce has verified the nonce
     * and the user's capability.
     *
     * @param WC_Product $product
     */
    public function save_product_own_boxes($product): void {
        if (!$product instanceof WC_Product) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- WooCommerce verified the product save; each value is parsed as a number in store_own_boxes().
        $posted = isset($_POST['sureasship_own_boxes']) ? wp_unslash($_POST['sureasship_own_boxes']) : null;
        self::store_own_boxes($product, $posted);
    }

    /**
     * Keep a variation's boxes. Runs on woocommerce_admin_process_variation_object, inside
     * WooCommerce's variation save, which has checked the nonce and the user's capability.
     *
     * @param WC_Product_Variation $variation
     * @param int $i The variation's place in the form
     */
    public function save_variation_own_boxes($variation, $i): void {
        if (!$variation instanceof WC_Product) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- WooCommerce verified the variation save; each value is parsed as a number in store_own_boxes().
        $all = isset($_POST['sureasship_own_boxes_variation']) && is_array($_POST['sureasship_own_boxes_variation']) ? wp_unslash($_POST['sureasship_own_boxes_variation']) : null;
        self::store_own_boxes($variation, is_array($all) ? ($all[(int) $i] ?? []) : null);
    }

    /**
     * Store the boxes a form sent: the complete rows Sure As Ship would take, in order, at most
     * OWN_BOXES_MAX; an empty list removes them. A form without the list (quick edit, another
     * form) changes nothing. A row with something typed that Sure As Ship would refuse is not
     * kept, and the save says which and why (SureAsShip_API::own_box_problem).
     *
     * @param mixed $posted
     */
    private static function store_own_boxes(WC_Product $product, $posted): void {
        if ($posted === null) {
            return;
        }
        $kept = [];
        $name = wp_strip_all_tags($product->get_name());
        foreach (is_array($posted) ? array_values($posted) : [] as $n => $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $row = [];
            foreach (['length', 'width', 'height', 'weight'] as $key) {
                $text = trim(sanitize_text_field((string) ($raw[$key] ?? '')));
                $row[$key] = $text === '' ? '' : wc_format_decimal($text);
            }
            if (implode('', $row) === '') {
                continue; // a blank row
            }
            $problem = SureAsShip_API::own_box_problem($row);
            if ($problem !== '') {
                WC_Admin_Meta_Boxes::add_error(esc_html(sprintf(
                    $problem === 'too_small'
                        /* translators: 1: the box's number in the list, 2: the product's name */
                        ? __('Sure As Ship: box %1$d under Ships in its own boxes for “%2$s” was not saved: a size or weight is too small to send.', 'sure-as-ship-for-woocommerce')
                        /* translators: 1: the box's number in the list, 2: the product's name */
                        : __('Sure As Ship: box %1$d under Ships in its own boxes for “%2$s” was not saved: it needs a length, width, height and weight, each above 0.', 'sure-as-ship-for-woocommerce'),
                    $n + 1,
                    $name
                )));
                continue;
            }
            if (count($kept) === SureAsShip_API::OWN_BOXES_MAX) {
                WC_Admin_Meta_Boxes::add_error(esc_html(sprintf(
                    /* translators: 1: the most boxes a product may ship in, 2: the product's name */
                    __('Sure As Ship: only the first %1$d boxes under Ships in its own boxes for “%2$s” were saved.', 'sure-as-ship-for-woocommerce'),
                    SureAsShip_API::OWN_BOXES_MAX,
                    $name
                )));
                break;
            }
            $kept[] = array_map('floatval', $row);
        }
        if ($kept === []) {
            $product->delete_meta_data(SureAsShip_API::OWN_BOXES_META);
        } else {
            $product->update_meta_data(SureAsShip_API::OWN_BOXES_META, $kept);
        }
    }

    /**
     * Add meta box to order page
     */
    public function add_order_meta_box() {
        add_meta_box(
            'sureasship_shipment',
            __('Sure As Ship', 'sure-as-ship-for-woocommerce'),
            [$this, 'render_order_meta_box'],
            $this->order_screen_id(),
            'side',
            'high'
        );
    }

    /**
     * Admin URL that streams a shipment document through the plugin (the API needs
     * the store's key, which a browser tab cannot send).
     *
     * @param int $order_id
     * @param string $doc label|qr|return_label|return_qr|customs
     * @param string $ref Shipment id, return id, or "shipmentId:docId" for customs.
     */
    public static function download_url(int $order_id, string $doc, string $ref): string {
        return add_query_arg(
            [
                'action' => 'sureasship_download',
                'order_id' => $order_id,
                'doc' => $doc,
                'ref' => $ref,
                '_wpnonce' => wp_create_nonce('sureasship_download_' . $order_id),
            ],
            admin_url('admin-ajax.php')
        );
    }

    /**
     * A shipment's status pill: the server's display_status label, coloured by its key.
     * Booked when the store has no API key to ask with.
     *
     * @param array|null $view From SureAsShip_Order_Handler::get_tracking_view().
     */
    private function render_status_pill(?array $view, int $index): void {
        $key = $view['key'] ?? 'booked';
        $label = $view['label'] ?? __('Booked', 'sure-as-ship-for-woocommerce');
        printf(
            '<span class="sureasship-status status-%1$s" data-shipment-index="%2$d">%3$s</span>',
            esc_attr(sanitize_html_class($key)),
            $index,
            esc_html($label)
        );
    }

    /**
     * The scans under a shipment (newest first), or why there are none. Escaped here;
     * the refresh reply sends the same markup.
     *
     * @param array $view From SureAsShip_Order_Handler::get_tracking_view().
     */
    private function tracking_events_html(array $shipment, array $view): string {
        $events = is_array($view['events'] ?? null) ? $view['events'] : [];
        $html = '';

        if ($view['error'] !== '') {
            $html .= '<p class="sureasship-tracking-error">' . esc_html($view['error']) . '</p>';
        } elseif (empty($view['tracked'])) {
            return '<p class="sureasship-no-tracking">' . esc_html__('This service has no tracking.', 'sure-as-ship-for-woocommerce') . '</p>';
        } elseif (!SureAsShip_Order_Handler::is_trackable($shipment)) {
            return $html;
        } elseif (empty($events)) {
            $html .= '<p class="sureasship-no-scans">' . esc_html__('No scans from the carrier yet.', 'sure-as-ship-for-woocommerce') . '</p>';
        }

        if (empty($events)) {
            return $html;
        }

        $format = get_option('date_format') . ' ' . get_option('time_format');
        $html .= '<details class="sureasship-scans" open><summary>'
            /* translators: %d: number of carrier scans */
            . esc_html(sprintf(_n('Tracking history (%d scan)', 'Tracking history (%d scans)', count($events), 'sure-as-ship-for-woocommerce'), count($events)))
            . '</summary><ol class="sureasship-scan-list">';
        foreach ($events as $event) {
            $time = strtotime((string) $event['timestamp']);
            $html .= '<li class="sureasship-scan">'
                . '<span class="sureasship-scan-description">' . esc_html((string) $event['description']) . '</span>';
            if ((string) $event['location'] !== '') {
                $html .= ' <span class="sureasship-scan-location">' . esc_html((string) $event['location']) . '</span>';
            }
            if ($time !== false) {
                $html .= ' <time class="sureasship-scan-time" datetime="' . esc_attr(gmdate('c', $time)) . '">' . esc_html((string) wp_date($format, $time)) . '</time>';
            }
            $html .= '</li>';
        }
        return $html . '</ol></details>';
    }

    /**
     * Render order meta box
     */
    public function render_order_meta_box($post_or_order) {
        $order = $post_or_order instanceof WP_Post ? wc_get_order($post_or_order->ID) : $post_or_order;

        if (!$order instanceof WC_Order) {
            return;
        }

        $handler = new SureAsShip_Order_Handler($this->api);
        $order_id = (int) $order->get_id();

        $shipments = $handler->get_shipments($order);
        $carrier = (string) $order->get_meta('_sureasship_carrier_name');
        $service = (string) $order->get_meta('_sureasship_service_name');
        $booked_at = (string) $order->get_meta('_sureasship_booked_at');
        $charged_cents = $order->get_meta('_sureasship_charged_cents');
        $is_booked = !empty($shipments);

        $used_sureasship = $handler->order_uses_sureasship($order);
        $rate_data = $handler->get_order_rate_data($order);
        // Amounts here are what the Sure As Ship account pays, in its billing currency.
        $account_currency = (string) $order->get_meta('_sureasship_charged_currency') ?: strtoupper((string) ($rate_data['currency'] ?? ''));

        // Whether the order has anything to ship: a product that ships, or one deleted since the
        // order was placed (which no longer says). As booked, refunded lines left out.
        $needs_shipping = $handler->ships_anything($order);
        // A product with no weight or size: the one-click button opens the dialog, which asks.
        $facts_missing = !$is_booked && $needs_shipping && $handler->guessed_products($order) !== [];

        // Where each shipment is, as the server says (display_status), one per shipment.
        $tracking_views = $is_booked && $this->api->is_configured()
            ? array_map([$handler, 'get_tracking_view'], $shipments)
            : [];
        // A booking is ONE multi-piece shipment (a tracking number per parcel, every label
        // in one file). Orders booked by 1.7.x and earlier may carry several shipment entries;
        // those render one row each, with their own status.
        $is_legacy_multi = count($shipments) > 1;
        // Every parcel's number of a shipment of several; each legacy row has its own.
        $tracking_parcels = $is_booked && !$is_legacy_multi ? $handler->tracking_parcels($order, $tracking_views[0] ?? null) : [];

        ?>
        <div class="sureasship-meta-box">
            <?php if ($is_booked): ?>
                <div class="sureasship-shipment-info">
                    <?php if (!$is_legacy_multi): ?>
                        <p><strong><?php esc_html_e('Status:', 'sure-as-ship-for-woocommerce'); ?></strong>
                            <?php $this->render_status_pill($tracking_views[0] ?? null, 0); ?>
                        </p>
                    <?php endif; ?>
                    <p><strong><?php esc_html_e('Carrier:', 'sure-as-ship-for-woocommerce'); ?></strong> <?php echo esc_html($carrier); ?></p>
                    <p><strong><?php esc_html_e('Service:', 'sure-as-ship-for-woocommerce'); ?></strong> <?php echo esc_html($service); ?></p>
                    <?php if ($booked_at !== ''): ?>
                        <p><strong><?php esc_html_e('Booked:', 'sure-as-ship-for-woocommerce'); ?></strong> <?php echo esc_html($booked_at); ?></p>
                    <?php endif; ?>
                    <?php $pickup_window = $order->get_meta(SureAsShip_Order_Handler::PICKUP_WINDOW_META); ?>
                    <?php if (is_array($pickup_window) && !empty($pickup_window['date'])): ?>
                        <p><strong><?php esc_html_e('Carrier pickup:', 'sure-as-ship-for-woocommerce'); ?></strong> <?php echo esc_html(SureAsShip_Order_Handler::describe_pickup_window($pickup_window)); ?></p>
                    <?php endif; ?>
                    <?php if ($order->has_status('cancelled')): ?>
                        <p class="sureasship-booking-warning sureasship-cancelled-warning"><?php esc_html_e('Order cancelled. Void the label if the parcel hasn’t shipped.', 'sure-as-ship-for-woocommerce'); ?></p>
                    <?php endif; ?>
                    <?php $booking_warnings = $order->get_meta(SureAsShip_Order_Handler::BOOKING_WARNINGS_META); ?>
                    <?php foreach (is_array($booking_warnings) ? $booking_warnings : [] as $booking_warning): ?>
                        <p class="sureasship-booking-warning"><?php echo esc_html((string) $booking_warning); ?></p>
                    <?php endforeach; ?>
                    <?php if ($charged_cents !== '' && $charged_cents !== null): ?>
                        <?php $charged_tax = $order->get_meta('_sureasship_charged_tax_cents'); ?>
                        <p><strong><?php esc_html_e('Shipment cost:', 'sure-as-ship-for-woocommerce'); ?></strong> <?php
                            // "Pre-tax + tax" when the API said the tax in the charge, as the Book dialog shows it.
                            echo is_numeric($charged_tax)
                                ? esc_html(SureAsShip_Order_Handler::price_with_tax_text((int) $charged_cents, (int) $charged_tax, $account_currency))
                                : wp_kses_post(SureAsShip_API::format_money((int) $charged_cents, $account_currency)); ?></p>
                    <?php endif; ?>
                    <?php $credit_payment = $order->get_meta(SureAsShip_Order_Handler::CREDIT_PAYMENT_META); ?>
                    <?php if (is_array($credit_payment) && (int) ($credit_payment['credit_cents'] ?? 0) > 0): ?>
                        <p><strong><?php esc_html_e('Account credit applied:', 'sure-as-ship-for-woocommerce'); ?></strong> <?php echo wp_kses_post(SureAsShip_API::format_money(-(int) $credit_payment['credit_cents'], $account_currency)); ?></p>
                        <p><strong><?php esc_html_e('Paid by card:', 'sure-as-ship-for-woocommerce'); ?></strong> <?php echo wp_kses_post(SureAsShip_API::format_money((int) ($credit_payment['card_cents'] ?? 0), $account_currency)); ?></p>
                    <?php endif; ?>

                    <?php
                    $quote = $handler->quote_with_breakdown($order);
                    if ($quote !== null) {
                        $this->render_breakdown_toggle(SureAsShip_Order_Handler::breakdown_rows(
                            $quote,
                            ($charged_cents !== '' && $charged_cents !== null) ? (int) $charged_cents : null,
                            (int) $order->get_meta(SureAsShip_Order_Handler::PICKUP_FEE_META)
                        ), $account_currency);
                    }

                    $primary = $shipments[0];
                    $pieces = (!empty($primary['packages']) && is_array($primary['packages'])) ? $primary['packages'] : [];
                    $piece_count = $is_legacy_multi
                        ? count($shipments)
                        : (int) ($primary['package_count'] ?? (count($pieces) ?: 1));
                    ?>
                    <?php if ($piece_count > 1): ?>
                        <p><strong><?php esc_html_e('Packages:', 'sure-as-ship-for-woocommerce'); ?></strong>
                            <?php echo esc_html((string) $piece_count); ?>
                            <?php if (!$is_legacy_multi): ?><span class="sureasship-one-shipment"><?php esc_html_e('(one shipment)', 'sure-as-ship-for-woocommerce'); ?></span><?php endif; ?>
                        </p>
                    <?php endif; ?>

                    <div class="sureasship-packages-list">
                        <?php foreach ($shipments as $index => $shipment): ?>
                            <?php $shipment_id = (string) ($shipment['shipment_id'] ?? ''); ?>
                            <div class="sureasship-package-item">
                                <?php if ($is_legacy_multi): ?>
                                    <div class="sureasship-package-header">
                                        <?php /* translators: %d: package number */ ?>
                                        <strong><?php echo esc_html(sprintf(__('Package %d', 'sure-as-ship-for-woocommerce'), (int) ($shipment['package_index'] ?? ($index + 1)))); ?></strong>
                                        <?php $this->render_status_pill($tracking_views[$index] ?? null, (int) $index); ?>
                                    </div>
                                <?php endif; ?>
                                <div class="sureasship-tracking-info">
                                    <?php if (count($tracking_parcels) > 1): ?>
                                        <strong><?php esc_html_e('Tracking numbers:', 'sure-as-ship-for-woocommerce'); ?></strong>
                                        <ul class="sureasship-tracking-list" role="list">
                                            <?php foreach ($tracking_parcels as $tracking_parcel): ?>
                                                <li><?php echo wp_kses_post(SureAsShip_Parcel_Tracking::html($tracking_parcel, ' target="_blank" rel="noopener noreferrer" class="sureasship-tracking-link"')); ?></li>
                                            <?php endforeach; ?>
                                        </ul>
                                    <?php elseif (!empty($shipment['tracking_url'])): ?>
                                        <a href="<?php echo esc_url($shipment['tracking_url']); ?>" target="_blank" rel="noopener noreferrer" class="sureasship-tracking-link"><?php echo esc_html((string) ($shipment['tracking_number'] ?? '')); ?></a>
                                    <?php else: ?>
                                        <span><?php echo esc_html((string) ($shipment['tracking_number'] ?? '')); ?></span>
                                    <?php endif; ?>
                                </div>
                                <?php if ($shipment_id !== ''): ?>
                                    <div class="sureasship-package-actions">
                                        <a href="<?php echo esc_url(self::download_url($order_id, 'label', $shipment_id)); ?>" class="button button-small sureasship-download-label" target="_blank" rel="noopener noreferrer"><?php echo $piece_count > 1 && !$is_legacy_multi ? esc_html__('Labels', 'sure-as-ship-for-woocommerce') : esc_html__('Label', 'sure-as-ship-for-woocommerce'); ?></a>
                                        <?php if (!empty($shipment['qr_code_url'])): ?>
                                            <a href="<?php echo esc_url(self::download_url($order_id, 'qr', $shipment_id)); ?>" class="button button-small sureasship-qr-code" target="_blank" rel="noopener noreferrer" title="<?php esc_attr_e('Show at a Canada Post outlet to print the label', 'sure-as-ship-for-woocommerce'); ?>"><?php esc_html_e('QR code', 'sure-as-ship-for-woocommerce'); ?></a>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                                <?php if (!$is_legacy_multi && $piece_count > 1 && !empty($pieces)): ?>
                                    <div class="sureasship-piece-breakdown">
                                        <?php foreach ($pieces as $piece): ?>
                                            <div class="sureasship-package-details">
                                                <?php /* translators: %d: box number */ ?>
                                                <strong><?php echo esc_html(sprintf(__('Box %d', 'sure-as-ship-for-woocommerce'), (int) ($piece['package_index'] ?? 0))); ?></strong>
                                                <?php if (!empty($piece['own_box'])): ?><span class="sureasship-box-name">(<?php echo esc_html((string) $piece['own_box']); ?>)</span><?php elseif (!empty($piece['box_name'])): ?><span class="sureasship-box-name">(<?php echo esc_html((string) $piece['box_name']); ?>)</span><?php endif; ?>
                                                <?php if (!empty($piece['dimensions'])): ?><span class="sureasship-dims"><?php echo esc_html((string) $piece['dimensions']); ?></span><?php endif; ?>
                                                <?php if (!empty($piece['weight'])): ?><span class="sureasship-weight"><?php echo esc_html((string) $piece['weight']); ?></span><?php endif; ?>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                                <?php if (isset($tracking_views[$index])): ?>
                                    <div class="sureasship-tracking">
                                        <div class="sureasship-tracking-events" data-shipment-index="<?php echo esc_attr((string) $index); ?>">
                                            <?php echo $this->tracking_events_html($shipment, $tracking_views[$index]); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is built. ?>
                                        </div>
                                        <?php if (SureAsShip_Order_Handler::is_trackable($shipment) && !empty($tracking_views[$index]['tracked'])): ?>
                                            <button type="button" class="button button-small sureasship-refresh-tracking" data-order-id="<?php echo esc_attr((string) $order_id); ?>" data-shipment-index="<?php echo esc_attr((string) $index); ?>">
                                                <?php esc_html_e('Refresh tracking', 'sure-as-ship-for-woocommerce'); ?>
                                            </button>
                                            <p class="sureasship-tracking-message" role="status"></p>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <?php
                    // ─── Customs documents (international shipments only) ─────────
                    // With what to do with the commercial invoice and any CUSMA claim it made, in
                    // the hub's words (GET /shipments/{id}); shown before any document exists too,
                    // since a FedEx booking without attestation may need the merchant's own paper.
                    $customs_docs = $handler->get_customs_documents($order);
                    $customs_notes = array_values(array_unique(array_filter(array_map(static fn($v) => (string) ($v['customs_note'] ?? ''), $tracking_views))));
                    $cusma_messages = array_values(array_unique(array_filter(array_map(static fn($v) => (string) ($v['cusma_message'] ?? ''), $tracking_views))));
                    if (!empty($customs_docs) || $customs_notes !== [] || $cusma_messages !== []):
                    ?>
                    <div class="sureasship-customs-docs">
                        <p class="sureasship-customs-docs-title"><strong><?php esc_html_e('Customs Documents', 'sure-as-ship-for-woocommerce'); ?></strong></p>
                        <?php foreach ($customs_notes as $customs_note): ?>
                            <p class="sureasship-customs-note"><?php echo esc_html($customs_note); ?></p>
                        <?php endforeach; ?>
                        <?php foreach ($cusma_messages as $cusma_message): ?>
                            <p class="sureasship-cusma-claim"><?php echo esc_html($cusma_message); ?></p>
                        <?php endforeach; ?>
                        <?php foreach ($customs_docs as $doc): ?>
                            <?php
                            $size_b = (int) ($doc['byte_size'] ?? 0);
                            $size_str = $size_b >= 1024 ? size_format($size_b, 1) : $size_b . ' B';
                            ?>
                            <p class="sureasship-customs-doc">
                                <a href="<?php echo esc_url(self::download_url($order_id, 'customs', $doc['shipment_id'] . ':' . $doc['id'])); ?>" target="_blank" rel="noopener noreferrer">
                                    <?php echo esc_html((string) ($doc['document_label'] ?? $doc['document_type'] ?? __('Document', 'sure-as-ship-for-woocommerce'))); ?>
                                    <small>(<?php echo esc_html($size_str); ?>)</small>
                                </a>
                            </p>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>

                    <div class="sureasship-actions">
                        <button type="button" class="button sureasship-void-shipment" data-order-id="<?php echo esc_attr((string) $order_id); ?>">
                            <?php esc_html_e('Void Shipment', 'sure-as-ship-for-woocommerce'); ?>
                        </button>
                    </div>

                    <?php $this->render_returns($order, $handler, (string) ($shipments[0]['shipment_id'] ?? '')); ?>
                </div>
            <?php elseif (!$needs_shipping): ?>
                <p class="sureasship-not-used">
                    <?php esc_html_e('This order contains no shippable items.', 'sure-as-ship-for-woocommerce'); ?>
                </p>
            <?php elseif (($refusal = $handler->booking_refusal($order)) !== ''): ?>
                <!-- Cancelled, local pickup, or at a rate the merchant never ships with a carrier -->
                <div class="sureasship-book-section">
                    <p><strong><?php esc_html_e('Status:', 'sure-as-ship-for-woocommerce'); ?></strong>
                        <span class="sureasship-status pending"><?php esc_html_e('Not Booked', 'sure-as-ship-for-woocommerce'); ?></span>
                    </p>
                    <p class="sureasship-not-bookable"><?php echo esc_html($refusal); ?></p>
                </div>
            <?php elseif (!$this->api || !$this->api->is_configured()): ?>
                <p class="sureasship-not-used">
                    <?php esc_html_e('Add your Sure As Ship API key in the shipping settings to book this order.', 'sure-as-ship-for-woocommerce'); ?>
                </p>
            <?php elseif ($used_sureasship && $rate_data): ?>
                <div class="sureasship-book-section">
                    <p><strong><?php esc_html_e('Status:', 'sure-as-ship-for-woocommerce'); ?></strong>
                        <span class="sureasship-status pending"><?php esc_html_e('Not Booked', 'sure-as-ship-for-woocommerce'); ?></span>
                    </p>
                    <p><strong><?php esc_html_e('Selected:', 'sure-as-ship-for-woocommerce'); ?></strong>
                        <?php echo esc_html(trim((string) ($rate_data['courier_name'] ?? '') . ' - ' . (string) ($rate_data['service_name'] ?? ''), ' -')); ?>
                    </p>

                    <?php
                    $quote = $handler->quote_with_breakdown($order);
                    if ($quote !== null) {
                        $this->render_breakdown_toggle(SureAsShip_Order_Handler::breakdown_rows($quote, null, 0), $account_currency);
                    }
                    ?>

                    <?php $this->render_origin_selector(); ?>
                    <?php $this->render_export_declaration_field($order); ?>

                    <?php if ($facts_missing): ?>
                        <p class="sureasship-info"><?php esc_html_e('A product in this order has no weight or size. Book Shipment asks for it first.', 'sure-as-ship-for-woocommerce'); ?></p>
                    <?php endif; ?>
                    <button type="button" class="button button-primary <?php echo $facts_missing ? 'sureasship-get-quote' : 'sureasship-book-shipment'; ?>" data-order-id="<?php echo esc_attr((string) $order_id); ?>">
                        <?php esc_html_e('Book Shipment', 'sure-as-ship-for-woocommerce'); ?>
                    </button>
                    <button type="button" class="button-link sureasship-get-quote" data-order-id="<?php echo esc_attr((string) $order_id); ?>">
                        <?php esc_html_e('Choose a different service', 'sure-as-ship-for-woocommerce'); ?>
                    </button>
                </div>
            <?php else: ?>
                <!-- Order used another method (or the fallback rate): quote and pick a service -->
                <div class="sureasship-book-section">
                    <p><strong><?php esc_html_e('Status:', 'sure-as-ship-for-woocommerce'); ?></strong>
                        <span class="sureasship-status pending"><?php esc_html_e('Not Booked', 'sure-as-ship-for-woocommerce'); ?></span>
                    </p>
                    <p class="sureasship-info">
                        <?php esc_html_e('Get live rates for this order and book a label.', 'sure-as-ship-for-woocommerce'); ?>
                    </p>

                    <?php $this->render_origin_selector(); ?>
                    <?php $this->render_export_declaration_field($order); ?>

                    <button type="button" class="button button-primary sureasship-get-quote" data-order-id="<?php echo esc_attr((string) $order_id); ?>">
                        <?php esc_html_e('Book with Sure As Ship', 'sure-as-ship-for-woocommerce'); ?>
                    </button>
                </div>
            <?php endif; ?>
            <?php
            // A voided shipment's return outlives it: its label, its customer link and Void Return stay here.
            if (!$is_booked) {
                $this->render_returns($order, $handler, '');
            }
            ?>
        </div>

        <!-- Quote dialog (hidden by default) -->
        <div id="sureasship-quote-modal" class="sureasship-modal sureasship-hidden" role="dialog" aria-modal="true" aria-labelledby="sureasship-quote-title">
            <div class="sureasship-modal-content">
                <div class="sureasship-modal-header">
                    <h2 id="sureasship-quote-title"><?php esc_html_e('Book Shipment', 'sure-as-ship-for-woocommerce'); ?></h2>
                    <button type="button" class="sureasship-modal-close" aria-label="<?php esc_attr_e('Close', 'sure-as-ship-for-woocommerce'); ?>">&times;</button>
                </div>
                <div class="sureasship-modal-body">
                    <?php // Outside what is hidden while prices load, so a screen reader hears both. ?>
                    <p class="sureasship-dialog-status" role="status" aria-live="polite"></p>
                    <div class="sureasship-dialog-error" role="alert"></div>
                    <div class="sureasship-loading-state" role="status">
                        <span class="sureasship-spinner" aria-hidden="true"></span>
                        <p><?php esc_html_e('Getting shipping rates...', 'sure-as-ship-for-woocommerce'); ?></p>
                    </div>
                    <div class="sureasship-quote-result sureasship-hidden">
                        <div class="sureasship-package-info">
                            <h4><?php esc_html_e('Package Details', 'sure-as-ship-for-woocommerce'); ?></h4>
                            <p class="sureasship-package-summary"></p>
                            <?php // The parcels as they would be booked (2026-11-24): the box, its size and weight. ?>
                            <div class="sureasship-parcels sureasship-hidden">
                                <p class="sureasship-parcels-heading" id="sureasship-parcels-heading"><?php esc_html_e('Ships as', 'sure-as-ship-for-woocommerce'); ?></p>
                                <ul class="sureasship-parcels-list" aria-labelledby="sureasship-parcels-heading"></ul>
                            </div>
                            <div id="sureasship-packing-warnings" class="sureasship-packing-warnings notice notice-warning inline sureasship-hidden"></div>
                        </div>
                        <?php // What each parcel is: the products' own weights and sizes, with the missing ones asked for, or the parcels as packed, typed. Drawn by the script (2026-11-30). ?>
                        <fieldset class="sureasship-ships-as">
                            <legend><?php esc_html_e('How this order ships', 'sure-as-ship-for-woocommerce'); ?></legend>
                            <label><input type="radio" name="sureasship_ships_as" value="products" checked> <?php esc_html_e('Use each product’s weight and size', 'sure-as-ship-for-woocommerce'); ?></label><br>
                            <label><input type="radio" name="sureasship_ships_as" value="parcels"> <?php esc_html_e('Enter the parcels I packed', 'sure-as-ship-for-woocommerce'); ?></label>
                            <div class="sureasship-facts sureasship-hidden">
                                <p class="description" id="sureasship-facts-help"><?php esc_html_e('Enter the weight and size of one of each item, packed to ship.', 'sure-as-ship-for-woocommerce'); ?></p>
                                <div class="sureasship-facts-list"></div>
                                <label class="sureasship-save-facts-label"><input type="checkbox" class="sureasship-save-facts" checked> <?php esc_html_e('When I book, save these with the products for next time (shoppers see a product’s weight and size on its page)', 'sure-as-ship-for-woocommerce'); ?></label>
                            </div>
                            <div class="sureasship-typed-parcels sureasship-hidden">
                                <p class="description"><?php esc_html_e('Enter the weight and size of each parcel, packed to ship. Together they hold the whole order. They are used for this order only.', 'sure-as-ship-for-woocommerce'); ?></p>
                                <div class="sureasship-typed-parcels-list"></div>
                                <button type="button" class="button sureasship-add-parcel"><?php esc_html_e('Add a parcel', 'sure-as-ship-for-woocommerce'); ?></button>
                            </div>
                            <button type="button" class="button sureasship-update-prices sureasship-hidden"><?php esc_html_e('Get prices', 'sure-as-ship-for-woocommerce'); ?></button>
                        </fieldset>

                        <fieldset class="sureasship-for-shipment sureasship-hidden">
                            <legend><?php esc_html_e('For this shipment', 'sure-as-ship-for-woocommerce'); ?></legend>
                            <label class="sureasship-insure-label"><input type="checkbox" class="sureasship-insure"> <span class="sureasship-insure-text"></span></label><br>
                            <label><input type="checkbox" class="sureasship-signature"> <?php esc_html_e('Signature required', 'sure-as-ship-for-woocommerce'); ?></label>
                            <div id="sureasship-insurance-refusals" class="sureasship-insurance-refusals notice notice-warning inline sureasship-hidden"></div>
                        </fieldset>
                        <fieldset class="sureasship-rates-list">
                            <legend><?php esc_html_e('Select Shipping Service (prices are what you pay, including tax)', 'sure-as-ship-for-woocommerce'); ?></legend>
                            <div class="sureasship-rates"></div>
                        </fieldset>
                    </div>
                    <div class="sureasship-error-state sureasship-hidden" role="alert">
                        <p class="sureasship-error-message"></p>
                    </div>
                </div>
                <div class="sureasship-modal-footer">
                    <button type="button" class="button sureasship-modal-cancel"><?php esc_html_e('Cancel', 'sure-as-ship-for-woocommerce'); ?></button>
                    <button type="button" class="button button-primary sureasship-confirm-booking" disabled><?php esc_html_e('Book Shipment', 'sure-as-ship-for-woocommerce'); ?></button>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * "View price breakdown" toggle with its hidden table.
     *
     * @param list<array{0: string, 1: int, 2: string}> $rows SureAsShip_Order_Handler::breakdown_rows()
     */
    private function render_breakdown_toggle(array $rows, string $currency = ''): void {
        ?>
        <div class="sureasship-breakdown-section">
            <button type="button" class="button-link sureasship-toggle-breakdown" aria-expanded="false">
                <?php esc_html_e('View Price Breakdown', 'sure-as-ship-for-woocommerce'); ?>
                <span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
            </button>
            <div class="sureasship-breakdown-details sureasship-hidden">
                <?php $this->render_price_breakdown($rows, $currency); ?>
            </div>
        </div>
        <?php
    }

    /**
     * Render origin location selector for booking
     */
    private function render_origin_selector() {
        $locations = SureAsShip_Shipping_Method::get_origin_locations();

        // Only show selector if there are multiple locations
        if (count($locations) <= 1) {
            return;
        }

        $default = SureAsShip_Shipping_Method::get_default_origin();
        ?>
        <div class="sureasship-origin-selector">
            <label for="sureasship_origin_id">
                <strong><?php esc_html_e('Ship From:', 'sure-as-ship-for-woocommerce'); ?></strong>
            </label>
            <select id="sureasship_origin_id" class="sureasship-origin-select" data-default-origin="<?php echo esc_attr((string) ($default['id'] ?? '')); ?>">
                <?php foreach ($locations as $location): ?>
                    <?php
                    $display = ($location['name'] ?? '') ?: (($location['company'] ?? '') ?: ($location['city'] ?? ''));
                    if (!empty($location['city']) && !empty($location['name'])) {
                        $display .= ' (' . $location['city'] . ')';
                    }
                    ?>
                    <option value="<?php echo esc_attr((string) $location['id']); ?>" <?php selected(!empty($location['is_default'])); ?>>
                        <?php echo esc_html($display); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php
    }

    /**
     * CBSA export declaration number field, for orders delivered outside Canada and
     * the US. Sent with the booking; the API says when one is required.
     */
    private function render_export_declaration_field(WC_Order $order): void {
        $saved = (string) $order->get_meta(SureAsShip_Order_Handler::EXPORT_DECLARATION_META);
        if ($saved === '' && !SureAsShip_Order_Handler::may_need_export_declaration($order)) {
            return;
        }
        ?>
        <div class="sureasship-export-declaration">
            <label for="sureasship_export_declaration_number">
                <strong><?php esc_html_e('Export declaration number', 'sure-as-ship-for-woocommerce'); ?></strong>
            </label>
            <input type="text" id="sureasship_export_declaration_number" class="widefat" autocomplete="off" spellcheck="false"
                   value="<?php echo esc_attr($saved); ?>"
                   aria-describedby="sureasship_export_declaration_help" />
            <p id="sureasship_export_declaration_help" class="description">
                <?php esc_html_e('Needed when goods worth CAD 2,000 or more leave Canada for a country other than the US. File the export in the CBSA Canadian Export Reporting System (CERS) and enter the proof of report number, or your Summary Reporting number. Leave blank if not needed.', 'sure-as-ship-for-woocommerce'); ?>
            </p>
        </div>
        <?php
    }

    /**
     * Render price breakdown table
     *
     * @param list<array{0: string, 1: int, 2: string}> $rows SureAsShip_Order_Handler::breakdown_rows()
     * @param string $currency The account's billing currency ('' = last known).
     */
    private function render_price_breakdown(array $rows, string $currency = ''): void {
        $total = array_sum(array_column($rows, 1));
        ?>
        <table class="sureasship-breakdown-table">
            <tbody>
                <?php foreach ($rows as [$label, $cents, $class]): ?>
                    <tr class="<?php echo esc_attr($class); ?>">
                        <td><?php echo esc_html($label); ?></td>
                        <td class="amount"><?php echo wp_kses_post(SureAsShip_API::format_money($cents, $currency)); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
            <tfoot>
                <tr class="total">
                    <td><strong><?php esc_html_e('Total', 'sure-as-ship-for-woocommerce'); ?></strong></td>
                    <td class="amount"><strong><?php echo wp_kses_post(SureAsShip_API::format_money($total, $currency)); ?></strong></td>
                </tr>
            </tfoot>
        </table>
        <?php
    }

    /**
     * Common AJAX guard: nonce, capability, and the order.
     */
    private function ajax_order_or_die(string $capability = 'edit_shop_orders'): WC_Order {
        check_ajax_referer('sureasship_nonce', 'nonce');

        if (!current_user_can($capability)) {
            wp_send_json_error(['message' => __('Permission denied.', 'sure-as-ship-for-woocommerce')], 403);
        }

        $order_id = isset($_POST['order_id']) ? absint(wp_unslash($_POST['order_id'])) : 0;
        $order = wc_get_order($order_id);

        if (!$order instanceof WC_Order) {
            wp_send_json_error(['message' => __('Order not found.', 'sure-as-ship-for-woocommerce')], 404);
        }

        return $order;
    }

    /**
     * Read a text field from the current AJAX POST (nonce already checked).
     */
    private function post_text(string $key, string $default = ''): string {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- callers run ajax_order_or_die() first.
        return isset($_POST[$key]) ? sanitize_text_field(wp_unslash($_POST[$key])) : $default;
    }

    /** A Book dialog box as posted: '1' ticked, '0' unticked, absent (null) the store's setting. */
    private function post_flag(string $key): ?bool {
        $value = $this->post_text($key, '');
        return $value === '' ? null : $value === '1';
    }

    /**
     * AJAX: Book shipment
     */
    public function ajax_book_shipment() {
        $order = $this->ajax_order_or_die();

        $handler = new SureAsShip_Order_Handler($this->api);
        $this->save_posted_export_declaration($handler, $order);
        $result = $handler->book_shipment($order, $this->post_text('origin_id'));

        if (is_wp_error($result)) {
            $this->note_manual_booking_failure($order, $result);
            wp_send_json_error(['message' => $result->get_error_message(), 'code' => $result->get_error_code(), 'field' => SureAsShip_Order_Handler::error_field($result)]);
        }

        wp_send_json_success([
            'message' => __('Shipment booked successfully!', 'sure-as-ship-for-woocommerce'),
            'tracking_number' => $result['tracking_number'],
            'warnings' => $result['warnings'] ?? [],
        ]);
    }

    /**
     * What the Book dialog typed (weights and sizes, or parcels), checked against the order;
     * answers the request itself when one is wrong, saying which, so the dialog shows it there.
     *
     * @return array{facts: array<string, array<string, float>>, parcels: list<array{weight: float, length: float, width: float, height: float}>}
     */
    private function posted_entered_or_die(SureAsShip_Order_Handler $handler, WC_Order $order): array {
        // JSON, read and checked field by field in SureAsShip_Item_Facts: only numbers come of it.
        // phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked in ajax_order_or_die().
        $facts = isset($_POST['item_facts']) && is_string($_POST['item_facts']) ? wp_unslash($_POST['item_facts']) : '';
        $parcels = isset($_POST['parcels']) && is_string($_POST['parcels']) ? wp_unslash($_POST['parcels']) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $entered = $handler->read_entered($order, $facts, $parcels);
        if (is_wp_error($entered)) {
            $data = (array) $entered->get_error_data();
            wp_send_json_error([
                'message' => $entered->get_error_message(),
                'code' => $entered->get_error_code(),
                'item' => (string) ($data['item'] ?? ''),
                'field' => (string) ($data['field'] ?? ''),
            ]);
        }
        return $entered;
    }

    /**
     * Store the export declaration number sent with a booking request, when the
     * order screen showed the field (an absent key leaves the saved number alone).
     */
    private function save_posted_export_declaration(SureAsShip_Order_Handler $handler, WC_Order $order): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in ajax_order_or_die().
        if (isset($_POST['export_declaration_number'])) {
            $handler->set_export_declaration_number($order, $this->post_text('export_declaration_number'));
        }
    }

    /**
     * AJAX: Void shipment
     */
    public function ajax_void_shipment() {
        $order = $this->ajax_order_or_die();

        $handler = new SureAsShip_Order_Handler($this->api);
        $result = $handler->void_shipment($order);

        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()]);
        }

        // The carrier did not confirm, or would not cancel the pickup: pass the API's warning
        // on, never "voided successfully".
        $credit_sentence = (string) ($result['credit_sentence'] ?? '');
        if (!empty($result['warnings'])) {
            wp_send_json_success([
                'message' => implode("\n", $result['warnings']) . $credit_sentence,
                'carrier_unconfirmed' => !empty($result['carrier_unconfirmed']),
                'pickup_still_scheduled' => !empty($result['pickup_still_scheduled']),
            ]);
        }

        wp_send_json_success([
            'message' => __('Shipment voided successfully.', 'sure-as-ship-for-woocommerce') . $credit_sentence,
            'carrier_unconfirmed' => false,
            'pickup_still_scheduled' => false,
        ]);
    }

    /**
     * AJAX: Refresh tracking — ask the carrier now, as the web's button does, and answer
     * with the server's message, the new pill and the scans.
     */
    public function ajax_refresh_tracking() {
        $order = $this->ajax_order_or_die();

        $handler = new SureAsShip_Order_Handler($this->api);
        $shipments = $handler->get_shipments($order);
        $index = absint($this->post_text('shipment_index', '0'));
        if (!isset($shipments[$index])) {
            wp_send_json_error(['message' => __('Shipment not found on this order.', 'sure-as-ship-for-woocommerce')], 404);
        }

        $result = $handler->refresh_tracking($shipments[$index]);
        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()]);
        }

        wp_send_json_success([
            'message' => $result['message'],
            'refreshed' => $result['refreshed'],
            'new_events' => $result['new_events'],
            'display_status' => ['key' => $result['view']['key'], 'label' => $result['view']['label']],
            'events_html' => $this->tracking_events_html($shipments[$index], $result['view']),
        ]);
    }

    /**
     * AJAX: Test API connection with the key currently in the settings field.
     */
    public function ajax_test_connection() {
        check_ajax_referer('sureasship_nonce', 'nonce');

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => __('Permission denied.', 'sure-as-ship-for-woocommerce')], 403);
        }

        $api = new SureAsShip_API();
        $typed_key = trim($this->post_text('api_key'));
        if ($typed_key !== '') {
            if (!SureAsShip_API::is_valid_key_format($typed_key)) {
                wp_send_json_error(['message' => __('That is not a valid Sure As Ship API key. Keys start with sas_live_ or sas_test_ followed by 32 characters.', 'sure-as-ship-for-woocommerce')]);
            }
            $api->set_api_key($typed_key);
        }

        $result = $api->test_connection_and_get_profile();

        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()]);
        }

        $profile = is_array($result['profile'] ?? null) ? $result['profile'] : [];
        $profile_data = is_array($profile['profile'] ?? null) ? $profile['profile'] : [];

        $message = !empty($profile_data['company_name'])
            /* translators: 1: Sure As Ship company name, 2: "test" or "live" */
            ? sprintf(__('Connected to %1$s (%2$s key).', 'sure-as-ship-for-woocommerce'), $profile_data['company_name'], ($profile_data['environment'] ?? '') === 'test' ? __('test', 'sure-as-ship-for-woocommerce') : __('live', 'sure-as-ship-for-woocommerce'))
            : __('Connection successful!', 'sure-as-ship-for-woocommerce');

        $response = ['message' => $message, 'warnings' => []];

        // Setup required (e.g. live key without a payment method)
        if (!empty($profile['setup_required']) && is_array($profile['setup_required'])) {
            $response['warnings'][] = [
                'message' => (string) ($profile['setup_required']['message'] ?? __('Setup is required before you can create live shipments.', 'sure-as-ship-for-woocommerce')),
                'url' => esc_url_raw((string) ($profile['setup_required']['url'] ?? $api->dashboard_url('/user/billing/auto-pay'))),
                'link_text' => __('Fix this in Sure As Ship', 'sure-as-ship-for-woocommerce'),
            ];
        }

        // Why booking is refused when billing is not the reason (a suspended or paused account,
        // the new-account limit, a franchise with no card, BYOC with no carrier): the hub's own
        // sentence, the one a booking would be refused with. Without it, a store that could not
        // book was told only that it was connected.
        $blocked_message = is_string($profile_data['create_blocked_message'] ?? null) ? trim($profile_data['create_blocked_message']) : '';
        if ($blocked_message !== '') {
            $response['warnings'][] = ['message' => $blocked_message, 'url' => '', 'link_text' => ''];
        }

        // Shoppers outside Canada would see no rates, and their orders could not be booked.
        $outside_canada = $api->remember_outside_canada($profile_data);
        if ($outside_canada !== '' && self::sells_outside_canada()) {
            $response['warnings'][] = ['message' => $outside_canada, 'url' => '', 'link_text' => ''];
        }

        // Say at connect time what checkout would otherwise only show as "no shipping
        // options": rates in one currency are never shown in a store selling in another.
        $account_currency = strtoupper((string) ($profile_data['billing_currency'] ?? ''));
        $store_currency = SureAsShip_API::base_currency();
        if ($account_currency !== '' && $account_currency !== $store_currency) {
            update_option(SureAsShip_Shipping_Method::CURRENCY_MISMATCH_OPTION, ['store' => $store_currency, 'account' => $account_currency], false);
            $response['warnings'][] = [
                'message' => self::currency_mismatch_text($store_currency, $account_currency),
                'url' => esc_url_raw($api->dashboard_url('/user/company')),
                'link_text' => __('Open Company settings in Sure As Ship', 'sure-as-ship-for-woocommerce'),
            ];
        } elseif ($account_currency !== '') {
            delete_option(SureAsShip_Shipping_Method::CURRENCY_MISMATCH_OPTION);
        }

        wp_send_json_success($response);
    }

    /**
     * AJAX: Get quote for an order (for flat rate / free shipping orders)
     */
    public function ajax_get_quote() {
        $order = $this->ajax_order_or_die();

        $handler = new SureAsShip_Order_Handler($this->api);

        if (!empty($handler->get_shipments($order))) {
            wp_send_json_error(['message' => __('Shipment already booked for this order.', 'sure-as-ship-for-woocommerce')]);
        }

        $entered = $this->posted_entered_or_die($handler, $order);
        // "For this shipment": insurance and signature as the dialog's boxes say, once changed.
        $result = $handler->get_quote_for_order($order, $this->post_text('origin_id'), $this->post_flag('insure'), $this->post_flag('signature'), $entered);

        if (is_wp_error($result)) {
            wp_send_json_error([
                'message' => $result->get_error_message(),
                'code' => $result->get_error_code(),
                // Sure As Ship names a typed parcel it refuses: parcels.N.length_in and so on.
                'field' => SureAsShip_Order_Handler::error_field($result),
            ]);
        }

        wp_send_json_success($result);
    }

    /**
     * AJAX: Book shipment with selected service (for flat rate / free shipping orders)
     */
    public function ajax_book_with_service() {
        $order = $this->ajax_order_or_die();

        $service_code = $this->post_text('service_code');
        $courier_code = sanitize_key($this->post_text('courier_code'));

        if ($service_code === '' || $courier_code === '') {
            wp_send_json_error(['message' => __('Please select a shipping service.', 'sure-as-ship-for-woocommerce')]);
        }

        $handler = new SureAsShip_Order_Handler($this->api);
        $this->save_posted_export_declaration($handler, $order);
        // The price the dialog showed, so the API never charges more than that.
        $expected = $this->post_text('expected_price_cents');
        $expected_price_cents = ctype_digit($expected) ? (int) $expected : null;
        // Whose account the chosen line is on ('SAS' or 'BYOC'); anything else is sent as none.
        $entered = $this->posted_entered_or_die($handler, $order);
        $result = $handler->book_with_service($order, $courier_code, $service_code, $this->post_text('origin_id'), $this->post_text('service_name'), $expected_price_cents, $this->post_text('rate_source'), $this->post_flag('insure'), $this->post_flag('signature'), $entered, $this->post_flag('save_facts') === true, $this->post_text('packed_key'));

        if (is_wp_error($result)) {
            $this->note_manual_booking_failure($order, $result);
            wp_send_json_error([
                'message' => $result->get_error_message(),
                'field' => SureAsShip_Order_Handler::error_field($result),
                // The dialog reloads its prices so Book takes the new one, and what it asks for
                // when a weight or size went missing after it opened.
                'code' => SureAsShip_Order_Handler::is_price_changed($result) ? 'PRICE_CHANGED'
                    : (in_array($result->get_error_code(), ['product_details_missing', 'facts_changed'], true) ? (string) $result->get_error_code() : ''),
            ]);
        }

        wp_send_json_success([
            'message' => __('Shipment booked successfully!', 'sure-as-ship-for-woocommerce'),
            'tracking_number' => $result['tracking_number'],
            'warnings' => $result['warnings'] ?? [],
        ]);
    }

    /**
     * AJAX: Compare rates between the default origin and the selected one.
     */
    public function ajax_compare_origin_rates() {
        $order = $this->ajax_order_or_die();

        $new_origin_id = $this->post_text('new_origin_id');
        $default_origin_id = $this->post_text('default_origin_id');

        $new_origin = SureAsShip_Shipping_Method::get_origin_by_id($new_origin_id);
        $default_origin = SureAsShip_Shipping_Method::get_origin_by_id($default_origin_id);

        if (!$new_origin || !$default_origin) {
            wp_send_json_error(['message' => __('Origin location not found.', 'sure-as-ship-for-woocommerce')]);
        }

        $handler = new SureAsShip_Order_Handler($this->api);
        $rate_data = $handler->get_order_rate_data($order);
        $checkout_service = $rate_data['service_code'] ?? null;

        $response = [
            'default_origin_name' => ($default_origin['name'] ?? '') ?: (($default_origin['city'] ?? '') ?: __('Default', 'sure-as-ship-for-woocommerce')),
            'new_origin_name' => ($new_origin['name'] ?? '') ?: (($new_origin['city'] ?? '') ?: __('Selected', 'sure-as-ship-for-woocommerce')),
            'rate_changed' => false,
        ];

        if ($checkout_service) {
            $default_quote = $handler->get_quote_for_order($order, $default_origin_id);
            $new_quote = $handler->get_quote_for_order($order, $new_origin_id);

            // The same service on the same account (our line or the merchant's own) as the
            // customer chose, matched as the Book dialog matches it.
            $find = static function ($quote) use ($rate_data) {
                if (is_wp_error($quote) || !is_array($rate_data)) {
                    return null;
                }
                return SureAsShip_Order_Handler::customer_choice((array) ($quote['rates'] ?? []), $rate_data);
            };

            $default_rate = $find($default_quote);
            $new_rate = $find($new_quote);

            if ($default_rate && $new_rate) {
                $response['default_rate'] = $default_rate['price_text'];
                $response['new_rate'] = $new_rate['price_text'];
                $response['rate_changed'] = abs((float) $default_rate['price'] - (float) $new_rate['price']) >= 0.01;
            } else {
                $response['rate_changed'] = true;
                $response['unknown'] = true;
            }
        }

        wp_send_json_success($response);
    }

    /**
     * The order's returns, each with its documents and, until it is voided, Void Return; and
     * the buttons that make one for a booked shipment. Nothing when there is neither.
     *
     * @param string $shipment_id The booked shipment to make a return for, or ''
     */
    private function render_returns(WC_Order $order, SureAsShip_Order_Handler $handler, string $shipment_id): void {
        $order_id = (int) $order->get_id();
        $returns = $handler->get_returns($order);
        if ($returns === [] && $shipment_id === '') {
            return;
        }
        ?>
        <div class="sureasship-returns-section">
            <strong class="sureasship-returns-title"><?php esc_html_e('Returns', 'sure-as-ship-for-woocommerce'); ?></strong>

            <?php if ($returns !== []): ?>
                <div class="sureasship-returns-list">
                    <?php foreach ($returns as $return): ?>
                        <?php
                        $return_id = (string) ($return['return_id'] ?? '');
                        $rma = (string) ($return['rma_number'] ?? '');
                        $is_qr = ($return['type'] ?? 'label') === 'qr';
                        $is_voided = ($return['status'] ?? '') === 'voided';
                        ?>
                        <div class="sureasship-return-item">
                            <div>
                                <strong><?php echo esc_html($rma); ?></strong>
                                <span class="sureasship-return-type"><?php echo esc_html($is_qr ? __('QR code', 'sure-as-ship-for-woocommerce') : __('Label', 'sure-as-ship-for-woocommerce')); ?></span>
                                <?php if ($is_voided): ?>
                                    <span class="sureasship-return-voided"><?php esc_html_e('Voided', 'sure-as-ship-for-woocommerce'); ?></span>
                                <?php endif; ?>
                            </div>
                            <?php $return_numbers = SureAsShip_Order_Handler::return_numbers($return); ?>
                            <?php if ($return_numbers !== []): ?>
                                <div class="sureasship-return-tracking">
                                    <?php esc_html_e('Tracking:', 'sure-as-ship-for-woocommerce'); ?>
                                    <?php echo esc_html(SureAsShip_Parcel_Tracking::sentence($return_numbers)); ?>
                                </div>
                            <?php endif; ?>
                            <?php if ($return_id !== '' && !$is_voided): ?>
                                <div class="sureasship-return-actions">
                                    <?php if (!empty($return['label_url'])): ?>
                                        <a href="<?php echo esc_url(self::download_url($order_id, 'return_label', $return_id)); ?>" class="button button-small" target="_blank" rel="noopener noreferrer">
                                            <?php echo count($return_numbers) > 1 ? esc_html__('Labels', 'sure-as-ship-for-woocommerce') : esc_html__('Label', 'sure-as-ship-for-woocommerce'); ?>
                                        </a>
                                    <?php endif; ?>
                                    <?php if (!empty($return['qr_url'])): ?>
                                        <a href="<?php echo esc_url(self::download_url($order_id, 'return_qr', $return_id)); ?>" class="button button-small" target="_blank" rel="noopener noreferrer">
                                            <?php esc_html_e('QR code', 'sure-as-ship-for-woocommerce'); ?>
                                        </a>
                                    <?php endif; ?>
                                    <?php if (!empty($return['public_url'])): ?>
                                        <a href="<?php echo esc_url((string) $return['public_url']); ?>" class="button button-small" target="_blank" rel="noopener noreferrer">
                                            <?php esc_html_e('Customer link', 'sure-as-ship-for-woocommerce'); ?>
                                        </a>
                                    <?php endif; ?>
                                    <?php
                                    $question = $is_qr
                                        /* translators: %s: the return's RMA number */
                                        ? __('Void return %s? Its QR code stops working, so your customer can no longer use it.', 'sure-as-ship-for-woocommerce')
                                        /* translators: %s: the return's RMA number */
                                        : __('Void return %s? Its label stops working, so your customer can no longer use it.', 'sure-as-ship-for-woocommerce');
                                    ?>
                                    <button type="button" class="button button-small sureasship-void-return" data-order-id="<?php echo esc_attr((string) $order_id); ?>" data-return-id="<?php echo esc_attr($return_id); ?>" data-confirm="<?php echo esc_attr(sprintf($question, $rma !== '' ? $rma : $return_id)); ?>" aria-label="<?php /* translators: %s: the return's RMA number */ echo esc_attr(sprintf(__('Void Return %s', 'sure-as-ship-for-woocommerce'), $rma)); ?>">
                                        <?php esc_html_e('Void Return', 'sure-as-ship-for-woocommerce'); ?>
                                    </button>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if ($shipment_id !== ''): ?>
                <button type="button" class="button sureasship-create-return-label" data-order-id="<?php echo esc_attr((string) $order_id); ?>" data-shipment-id="<?php echo esc_attr($shipment_id); ?>">
                    <?php esc_html_e('Create Return Label', 'sure-as-ship-for-woocommerce'); ?>
                </button>
                <?php // Canada Post only, and not on a test key: the API refuses sandbox QR returns. ?>
                <?php if (($order->get_meta('_sureasship_carrier_code') ?: 'canadapost') === 'canadapost' && !$this->api->is_test_key()): ?>
                    <button type="button" class="button sureasship-create-return-qr" data-order-id="<?php echo esc_attr((string) $order_id); ?>" data-shipment-id="<?php echo esc_attr($shipment_id); ?>">
                        <?php esc_html_e('Create Return QR', 'sure-as-ship-for-woocommerce'); ?>
                    </button>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * AJAX: Void a return
     */
    public function ajax_void_return() {
        $order = $this->ajax_order_or_die();

        $handler = new SureAsShip_Order_Handler($this->api);
        $result = $handler->void_return($order, $this->post_text('return_id'));

        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()]);
        }
        wp_send_json_success($result);
    }

    /**
     * AJAX: Create return label
     */
    public function ajax_create_return_label() {
        $order = $this->ajax_order_or_die();

        $shipment_id = $this->post_text('shipment_id');
        if ($shipment_id === '') {
            wp_send_json_error(['message' => __('Shipment ID required.', 'sure-as-ship-for-woocommerce')]);
        }

        $handler = new SureAsShip_Order_Handler($this->api);
        $result = $handler->create_return_label($order, $shipment_id);

        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()]);
        }

        wp_send_json_success([
            'message' => __('Return label created successfully.', 'sure-as-ship-for-woocommerce'),
        ]);
    }

    /**
     * AJAX: Create return QR code
     */
    public function ajax_create_return_qr() {
        $order = $this->ajax_order_or_die();

        $shipment_id = $this->post_text('shipment_id');
        if ($shipment_id === '') {
            wp_send_json_error(['message' => __('Shipment ID required.', 'sure-as-ship-for-woocommerce')]);
        }

        $handler = new SureAsShip_Order_Handler($this->api);
        $result = $handler->create_return_qr($order, $shipment_id);

        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()]);
        }

        wp_send_json_success([
            'message' => __('Return QR code created successfully.', 'sure-as-ship-for-woocommerce'),
        ]);
    }

    /**
     * AJAX (GET): stream a label, QR code, return label or customs document that
     * belongs to the order, fetched from the API with the store's key.
     */
    public function ajax_download() {
        $order_id = isset($_GET['order_id']) ? absint(wp_unslash($_GET['order_id'])) : 0;
        check_admin_referer('sureasship_download_' . $order_id);

        if (!current_user_can('edit_shop_orders')) {
            wp_die(esc_html__('Permission denied.', 'sure-as-ship-for-woocommerce'), '', ['response' => 403]);
        }

        $order = wc_get_order($order_id);
        if (!$order instanceof WC_Order) {
            wp_die(esc_html__('Order not found.', 'sure-as-ship-for-woocommerce'), '', ['response' => 404]);
        }

        $doc = isset($_GET['doc']) ? sanitize_key(wp_unslash($_GET['doc'])) : '';
        $ref = isset($_GET['ref']) ? sanitize_text_field(wp_unslash($_GET['ref'])) : '';

        $handler = new SureAsShip_Order_Handler($this->api);
        $endpoint = $handler->document_endpoint($order, $doc, $ref);
        if ($endpoint === null) {
            wp_die(esc_html__('That document does not belong to this order.', 'sure-as-ship-for-woocommerce'), '', ['response' => 404]);
        }

        $file = $this->api->download($endpoint);
        if (is_wp_error($file)) {
            // The hub's suspended-account sentence has a line break in it: kept, as Test Connection keeps it.
            wp_die(nl2br(esc_html($file->get_error_message())), '', ['response' => 502]);
        }

        $type = strtolower(trim(explode(';', $file['content_type'])[0]));
        $extensions = [
            'application/pdf' => 'pdf',
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'image/gif' => 'gif',
            // Several parcels' labels that could not be joined in one PDF.
            'application/zip' => 'zip',
        ];
        if (!isset($extensions[$type])) {
            wp_die(esc_html__('The document is not available yet. Please try again shortly.', 'sure-as-ship-for-woocommerce'), '', ['response' => 502]);
        }

        $filename = sanitize_file_name(sprintf('order-%d-%s-%s.%s', $order_id, $doc, $ref, $extensions[$type]));

        nocache_headers();
        header('Content-Type: ' . $type);
        header('Content-Disposition: ' . ($type === 'application/zip' ? 'attachment' : 'inline') . '; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($file['body']));
        header('X-Content-Type-Options: nosniff');
        echo $file['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary PDF/image/ZIP body with a whitelisted content type.
        exit;
    }
}

/**
 * Main instance
 */
function SureAsShip() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid -- public accessor kept for existing integrations.
    return SureAsShip_WooCommerce::instance();
}

