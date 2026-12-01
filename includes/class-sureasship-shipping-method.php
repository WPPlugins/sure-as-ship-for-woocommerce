<?php
/**
 * SureAsShip Shipping Method
 *
 * WooCommerce shipping method that fetches rates from SureAsShip API
 *
 * @package SureAsShip_WooCommerce
 */

defined('ABSPATH') || exit;

class SureAsShip_Shipping_Method extends WC_Shipping_Method {

    /**
     * Rate meta key. The leading underscore keeps it out of the public Store API
     * cart response and out of customer-facing order displays: it carries the
     * merchant's own cost.
     */
    public const RATE_META_KEY = '_sureasship_rate_data';

    /**
     * Pre-2.0 orders stored the rate under this key.
     */
    public const LEGACY_RATE_META_KEY = 'sureasship_rate_data';

    /**
     * Option recording a store-currency / account-currency mismatch seen at checkout.
     */
    public const CURRENCY_MISMATCH_OPTION = 'sureasship_currency_mismatch';

    /**
     * Option recording that the API refused to quote for the account itself
     * (suspended, or BYOC-only with no carrier account), for the admin notice.
     */
    public const ACCOUNT_BLOCKED_OPTION = 'sureasship_account_blocked';

    /**
     * Option recording that a quote with prepaid duty (U.S., or Canada Post to the EU)
     * could not estimate it because a product has no HS code (the API's
     * duty_unavailable_reason 'hs_code_required'), for the
     * admin notice: ['products' => [product_id => name], 'time' => int].
     */
    public const HS_CODE_REQUIRED_OPTION = 'sureasship_hs_code_required';

    /**
     * Option recording that a U.S. quote had rates whose duty cannot be prepaid (the
     * API's duty_unavailable_reason 'us_ddp_unavailable': an item under a U.S.
     * anti-dumping or countervailing duty order, or an import quota), for the admin
     * notice: ['products' => [product_id => name], 'time' => int]. Nothing later proves
     * the item was dealt with, so the notice ages out after US_DDP_NOTICE_DAYS.
     */
    public const US_DDP_UNAVAILABLE_OPTION = 'sureasship_us_ddp_unavailable';

    /** Days the U.S. duty notice shows after the last such quote (the Shopify app's 14). */
    public const US_DDP_NOTICE_DAYS = 14;

    /** Cart fee id prefix of the prepaid duty line (add_duty_fees). */
    public const DUTY_FEE_ID_PREFIX = 'sureasship-duty-';

    /** Hidden meta on the order's duty line: ['base_amount' => float, 'base_currency' => string]. */
    public const DUTY_FEE_META_KEY = '_sureasship_duty';

    /**
     * API error codes that refuse the account, not the cart.
     */
    private const ACCOUNT_BLOCKED_CODES = ['ACCOUNT_SUSPENDED', 'BYOC_NOT_CONFIGURED'];

    /** The EU countries whose Canada Post parcels Zonos prepays, and from when (the API's EuPostalDdp). */
    private const EU_POSTAL_DDP_COUNTRIES = ['AT', 'BE', 'CY', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'IT', 'LU', 'MT', 'NL', 'PT', 'SE', 'SK'];
    private const EU_POSTAL_DDP_START = '2026-11-04';

    /** "Which options should shoppers see?" (rate_choice); the Shopify app stores the same keys. */
    public const RATE_CHOICE_CHEAPEST = 'cheapest_any';
    public const RATE_CHOICE_RANGE = 'carrier_range';
    public const RATE_CHOICE_ONE_PER_CARRIER = 'one_per_carrier';
    public const RATE_CHOICE_FASTEST = 'cheapest_fastest';
    /** Blaine, 2026-11-16: each carrier's own number of cheapest and of fastest options. */
    public const RATE_CHOICE_PER_CARRIER = 'per_carrier';
    /**
     * The choices, in the order the settings page lists them. Code that needs only the keys
     * reads this, not rate_choices(): the one-time settings upgrade runs at plugins_loaded,
     * and building the translated labels there loaded the text domain before init (WordPress
     * 6.7+ logs that as "triggered too early").
     */
    public const RATE_CHOICES = [
        self::RATE_CHOICE_CHEAPEST,
        self::RATE_CHOICE_RANGE,
        self::RATE_CHOICE_ONE_PER_CARRIER,
        self::RATE_CHOICE_FASTEST,
        self::RATE_CHOICE_PER_CARRIER,
    ];

    /** The carriers a store or a zone can quote, by code, in the order the pages list them; carrier_options() names them. */
    public const CARRIERS = ['canadapost', 'fedex', 'ups', 'purolator'];

    /** The example's maximums run 0 to this, the most max_rates allows. */
    private const RATE_EXAMPLE_MAX = 20;

    /** The most cheapest, or fastest, options one carrier can be set to show. */
    public const CARRIER_COUNT_MAX = 5;

    /** The most handling time (business days) the setting takes; the hub's /rates takes the same. */
    public const HANDLING_DAYS_MAX = 10;

    /**
     * API client
     */
    private $api;

    /**
     * Constructor
     */
    public function __construct($instance_id = 0) {
        $this->id = 'sureasship';
        $this->instance_id = absint($instance_id);
        $this->method_title = __('Sure As Ship', 'sure-as-ship-for-woocommerce');
        $this->method_description = __('Live Canada Post, FedEx, UPS, and Purolator rates from your Sure As Ship account.', 'sure-as-ship-for-woocommerce');
        $this->supports = [
            // "settings" is the store-wide page (API key, origins, boxes, booking).
            // Without it WooCommerce hides that page and there is nowhere to enter a key.
            'settings',
            'shipping-zones',
            'instance-settings',
            'instance-settings-modal',
        ];

        $this->init();
    }

    /**
     * Initialize settings
     */
    public function init() {
        $this->init_form_fields();
        $this->init_settings();

        // Define user set variables
        $this->title = $this->get_option('title', $this->method_title);
        $this->enabled = $this->get_option('enabled', 'yes');
        $this->tax_status = $this->get_option('tax_status', 'taxable');

        // API client
        $this->api = SureAsShip()->api;

        // Save hook for the store-wide settings page. Registered once, however many
        // instances WooCommerce constructs during a request.
        if (!has_action('woocommerce_update_options_shipping_' . $this->id)) {
            add_action('woocommerce_update_options_shipping_' . $this->id, [$this, 'process_admin_options']);
        }
    }

    /**
     * Define settings fields
     */
    public function init_form_fields() {
        $settings_url = admin_url('admin.php?page=wc-settings&tab=shipping&section=sureasship');

        $this->instance_form_fields = [
            'title' => [
                'title' => __('Method Title', 'sure-as-ship-for-woocommerce'),
                'type' => 'text',
                'description' => sprintf(
                    /* translators: %s: URL of the Sure As Ship store-wide settings page */
                    __('Title shown to customers at checkout. API key, origins, carriers and booking are set on the <a href="%s">Sure As Ship settings page</a>. The fields below narrow the carriers and services for this zone.', 'sure-as-ship-for-woocommerce'),
                    esc_url($settings_url)
                ),
                'default' => __('Shipping', 'sure-as-ship-for-woocommerce'),
            ],
            'tax_status' => [
                'title' => __('Tax Status', 'sure-as-ship-for-woocommerce'),
                'type' => 'select',
                'class' => 'wc-enhanced-select',
                'default' => 'taxable',
                'options' => [
                    'taxable' => __('Taxable', 'sure-as-ship-for-woocommerce'),
                    'none' => __('None', 'sure-as-ship-for-woocommerce'),
                ],
            ],
            // A zone's own carriers and services (Blaine, 2026-11-14: Canada Post only to the
            // US and the EU, more carriers in Canada). The keys differ from the store-wide
            // ones on purpose: WooCommerce's get_option() reads an instance key first, so a
            // zone field named "carriers" would hide the store-wide setting from this method.
            'zone_inherits' => [
                'title' => '',
                'type' => 'zone_inherits',
            ],
            'zone_carriers' => [
                'title' => __('Carriers in This Zone', 'sure-as-ship-for-woocommerce'),
                'type' => 'carrier_checkboxes',
                'default' => [],
                'description' => __('Tick none to use the carriers on the Sure As Ship settings page.', 'sure-as-ship-for-woocommerce'),
            ],
            'zone_hide_untracked' => [
                'title' => __('Hide Services With No Tracking', 'sure-as-ship-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __('In this zone, never offer a service that has no tracking number', 'sure-as-ship-for-woocommerce'),
                'default' => 'no',
                'description' => __('Adds to the setting on the Sure As Ship settings page.', 'sure-as-ship-for-woocommerce'),
            ],
            'zone_hidden_services' => [
                'title' => __('Services in This Zone', 'sure-as-ship-for-woocommerce'),
                'type' => 'service_multiselect',
                'zone' => true,
                'default' => [],
                'description' => __("Untick a service to hide it in this zone. Services hidden on the Sure As Ship settings page are hidden here too. A service is greyed out while a choice above, or this zone's regions, already rule it out; your own tick for it comes back when that changes.", 'sure-as-ship-for-woocommerce'),
            ],
            // A zone's own "Which options should shoppers see?" and maximum (Jeff, 2026-11-15:
            // ship it in 2.0.22, not later). Blank uses the settings page's.
            'zone_rate_choice' => [
                'title' => __('Which options should shoppers see in this zone?', 'sure-as-ship-for-woocommerce'),
                'type' => 'rate_choice',
                'zone' => true,
                'default' => '',
            ],
            'zone_carrier_counts' => [
                'title' => __('Options per Carrier in This Zone', 'sure-as-ship-for-woocommerce'),
                'type' => 'carrier_counts',
                'zone' => true,
                'default' => [],
            ],
            'zone_max_rates' => [
                'title' => __('Maximum Options to Show in This Zone', 'sure-as-ship-for-woocommerce'),
                'type' => 'number',
                'default' => '',
                'description' => __("Leave blank to use the settings page's maximum. 0 means no limit. Not used with \"Choose for each carrier\".", 'sure-as-ship-for-woocommerce'),
                'custom_attributes' => [
                    'min' => '0',
                    'max' => '20',
                ],
            ],
            // Blaine, 2026-11-16: Regular Parcel at the same price as Expedited Parcel, 4 days slower.
            'zone_hide_slower' => [
                'title' => __('Hide Slower Options', 'sure-as-ship-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __('In this zone, hide an option when a faster one from the same carrier costs the same or less', 'sure-as-ship-for-woocommerce'),
                'default' => 'no',
                'description' => __('Adds to the setting on the Sure As Ship settings page.', 'sure-as-ship-for-woocommerce'),
            ],
            'zone_rate_example' => [
                'title' => __('Example with made-up prices', 'sure-as-ship-for-woocommerce'),
                'type' => 'rate_example',
                'zone' => true,
            ],
        ];

        $this->form_fields = [
            'enabled' => [
                'title' => __('Enable/Disable', 'sure-as-ship-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __('Enable Sure As Ship Shipping', 'sure-as-ship-for-woocommerce'),
                'default' => 'yes',
            ],
            'api_settings' => [
                'title' => __('API Configuration', 'sure-as-ship-for-woocommerce'),
                'type' => 'title',
                'description' => sprintf(
                    /* translators: %s: URL of the Sure As Ship API keys page */
                    __('Enter your Sure As Ship API key (<a href="%s" target="_blank" rel="noopener noreferrer">get one here</a>), save, then add "Sure As Ship" to a shipping zone under WooCommerce &rarr; Settings &rarr; Shipping.', 'sure-as-ship-for-woocommerce'),
                    'https://sureasship.com/user/api-keys'
                ),
            ],
            'api_key' => [
                'title' => __('API Key', 'sure-as-ship-for-woocommerce'),
                'type' => 'password',
                'description' => __('Your Sure As Ship API key (starts with sas_live_ or sas_test_). A test key books sandbox labels that are never charged.', 'sure-as-ship-for-woocommerce'),
                'default' => '',
                'placeholder' => 'sas_live_…',
                'desc_tip' => true,
                'custom_attributes' => ['autocomplete' => 'off'],
            ],
            'test_connection' => [
                'title' => __('Test Connection', 'sure-as-ship-for-woocommerce'),
                'type' => 'button',
                'class' => 'button-secondary sureasship-test-connection',
                'description' => __('Checks the key in the field above against your Sure As Ship account.', 'sure-as-ship-for-woocommerce'),
            ],
            'test_mode' => [
                'title' => __('Debug Logging', 'sure-as-ship-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __('Log API requests and responses', 'sure-as-ship-for-woocommerce'),
                'default' => 'no',
                'description' => __('Writes each API request to WooCommerce &rarr; Status &rarr; Logs (source "sureasship") with names, addresses, phone numbers and emails removed. Test or live mode is set by your API key, not by this box.', 'sure-as-ship-for-woocommerce'),
            ],
            'origin_settings' => [
                'title' => __('Shipping Origin Locations', 'sure-as-ship-for-woocommerce'),
                'type' => 'title',
                'description' => __('Configure one or more shipping origin locations. Multiple locations allow you to select where each order ships from at booking time.', 'sure-as-ship-for-woocommerce'),
            ],
            'origin_locations' => [
                'title' => __('Origin Locations', 'sure-as-ship-for-woocommerce'),
                'type' => 'origin_locations',
                'description' => __('Checkout rates are quoted from the default location.', 'sure-as-ship-for-woocommerce'),
            ],
            // Blaine, 2026-11-15: the same choices on this page and in each zone were
            // confusing. This page holds the defaults; the overview names the zones that
            // add their own, and each zone's settings say what they take from here.
            'service_settings' => [
                'title' => __('Carriers and Services: Defaults for Every Zone', 'sure-as-ship-for-woocommerce'),
                'type' => 'title',
                'description' => __('These apply in every shipping zone. A zone can also use its own carriers and hide more services: go to WooCommerce &rarr; Settings &rarr; Shipping, edit the zone, then edit Sure As Ship in it.', 'sure-as-ship-for-woocommerce'),
            ],
            'zone_overview' => [
                'title' => __('Zones With Their Own Choices', 'sure-as-ship-for-woocommerce'),
                'type' => 'zone_overview',
            ],
            'carriers' => [
                'title' => __('Enabled Carriers', 'sure-as-ship-for-woocommerce'),
                'type' => 'carrier_checkboxes',
                'default' => ['canadapost'],
                'description' => __('Carriers to quote at checkout. Tick none to quote every carrier on your account.', 'sure-as-ship-for-woocommerce'),
            ],
            'hide_untracked' => [
                'title' => __('Hide Services With No Tracking', 'sure-as-ship-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __('Never offer a service that has no tracking number', 'sure-as-ship-for-woocommerce'),
                'default' => 'no',
                'description' => __("Canada Post's Small Packet services (USA Air, International Air and International Surface) come with no tracking number.", 'sure-as-ship-for-woocommerce'),
            ],
            'hidden_services' => [
                'title' => __('Services to Offer', 'sure-as-ship-for-woocommerce'),
                'type' => 'service_multiselect',
                'default' => [],
                'description' => __("Untick a service to never offer it at checkout. A service is greyed out while a choice above already rules it out; your own tick for it comes back when that changes. Auto-book's cheapest tracked service skips unticked services too; the order screen's Book dialog still lists every service.", 'sure-as-ship-for-woocommerce'),
            ],
            'rate_settings' => [
                'title' => __('Rate Display Settings', 'sure-as-ship-for-woocommerce'),
                'type' => 'title',
            ],
            // Which options shoppers see (Blaine, 2026-11-15: with Canada Post, Purolator and
            // UPS on, a maximum of 5 cut by price alone never reached UPS). Replaces the
            // 2.0.21 "Rate Display" select; maybe_upgrade_settings() carries a store's old
            // choice over. The Shopify app offers the same three, in the same words.
            'rate_choice' => [
                'title' => __('Which options should shoppers see?', 'sure-as-ship-for-woocommerce'),
                'type' => 'rate_choice',
                'default' => self::RATE_CHOICE_CHEAPEST,
            ],
            // "Choose for each carrier" (Blaine, 2026-11-16): the total is what these add up
            // to, so the maximum below is not used with it (Jeff: "I don't want them getting
            // confused"); the page's script hides whichever of the two does not apply.
            'carrier_counts' => [
                'title' => __('Options per Carrier', 'sure-as-ship-for-woocommerce'),
                'type' => 'carrier_counts',
                'default' => [],
            ],
            'max_rates' => [
                'title' => __('Maximum Options to Show', 'sure-as-ship-for-woocommerce'),
                'type' => 'number',
                'default' => '5',
                'description' => __('The most options a shopper sees at checkout. 0 means no limit. Not used with "Choose for each carrier".', 'sure-as-ship-for-woocommerce'),
                'custom_attributes' => [
                    'min' => '0',
                    'max' => '20',
                ],
            ],
            // Blaine, 2026-11-16: Regular Parcel at the same price as Expedited Parcel, 4 days
            // slower. Off by default, so no store's checkout changes until it is ticked.
            'hide_slower' => [
                'title' => __('Hide Slower Options', 'sure-as-ship-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __('Hide an option when a faster one from the same carrier costs the same or less', 'sure-as-ship-for-woocommerce'),
                'default' => 'no',
                'description' => __('For example, Canada Post Regular Parcel is hidden when Expedited Parcel costs the same and arrives sooner. Options from different carriers are never compared, and an option with no delivery time is never hidden.', 'sure-as-ship-for-woocommerce'),
            ],
            'rate_example' => [
                'title' => __('Example with made-up prices', 'sure-as-ship-for-woocommerce'),
                'type' => 'rate_example',
            ],
            'pass_savings' => [
                'title' => __('Customer Pricing', 'sure-as-ship-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __('Pass the discount on to customers', 'sure-as-ship-for-woocommerce'),
                'default' => 'yes',
                'description' => __('When enabled (default), customers see your discounted commercial rate at checkout. When disabled, customers see the full retail rate and you keep the difference between retail and your discounted cost as margin. Either way, you are billed the discounted commercial rate.', 'sure-as-ship-for-woocommerce'),
                'desc_tip' => true,
            ],
            'show_delivery_time' => [
                'title' => __('Show Delivery Time', 'sure-as-ship-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __('Display estimated delivery time with rates', 'sure-as-ship-for-woocommerce'),
                'default' => 'yes',
            ],
            // Blaine 2026-11-15 (Easyship had it): the days to pack and drop off. Sent as
            // /rates handling_days, so the hub dates each carrier's delivery from the day
            // the parcel ships (holidays and weekends skipped). The Book dialog and
            // auto-book quote a parcel that is ready now. Jeff 2026-11-16, "one setting":
            // it is also the carrier pickup's delay (the 2.0.22 "Pickup Delay", folded in
            // by maybe_upgrade_settings), as the Shopify app's is.
            'handling_days' => [
                'title' => __('Handling Time (business days)', 'sure-as-ship-for-woocommerce'),
                'type' => 'number',
                'default' => '0',
                // WooCommerce draws a default of '0' as an empty box (get_field_default).
                'placeholder' => '0',
                'custom_attributes' => ['min' => '0', 'max' => (string) self::HANDLING_DAYS_MAX, 'step' => '1'],
                'description' => __('Business days you need to pack an order and get it to the carrier. They are added to every delivery estimate shoppers see at checkout, and a carrier pickup (see Carrier Pickup) is booked for the day the order is ready. Weekends and holidays are skipped. 0 adds no time.', 'sure-as-ship-for-woocommerce'),
            ],
            'show_carrier_logo' => [
                'title' => __('Show Carrier Name', 'sure-as-ship-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __('Include carrier name in rate label', 'sure-as-ship-for-woocommerce'),
                'default' => 'yes',
            ],
            'handling_fee_percent' => [
                'title' => __('Markup (%)', 'sure-as-ship-for-woocommerce'),
                'type' => 'decimal',
                'default' => '0',
                'description' => __('Percentage added to each rate, before the flat handling fee.', 'sure-as-ship-for-woocommerce'),
                'desc_tip' => true,
            ],
            'handling_fee' => [
                'title' => __('Handling Fee', 'sure-as-ship-for-woocommerce'),
                'type' => 'price',
                'default' => '0',
                'description' => __('Flat amount added to each rate, after the markup.', 'sure-as-ship-for-woocommerce'),
                'desc_tip' => true,
            ],
            'packing_settings' => [
                'title' => __('Packing Settings', 'sure-as-ship-for-woocommerce'),
                'type' => 'title',
            ],
            'packing_method' => [
                'title' => __('Packing Method', 'sure-as-ship-for-woocommerce'),
                'type' => 'select',
                // Boxing is an optional extra; default to single_box so it stays opt-in
                // and matches the Shopify default (cross-surface parity). The labels say
                // what each choice does: "Pack all items in one box" picked no box at all,
                // which a merchant read as packing into one of theirs (Blaine, shipment 257,
                // 2026-11-23: a Canada Post size correction).
                'default' => 'single_box',
                'options' => [
                    'single_box' => __('No box: one parcel, items stacked', 'sure-as-ship-for-woocommerce'),
                    'per_item' => __('No box: each item is its own parcel', 'sure-as-ship-for-woocommerce'),
                    'box_packing' => __('Pack into my boxes', 'sure-as-ship-for-woocommerce'),
                ],
                'description' => implode(' ', [
                    __('No box, one parcel: every item goes in one parcel, sized as the items stacked (the longest length, the widest width, the heights added up) and weighing what the items weigh. No box size or box weight is added. A stack over 48 inches or 150 pounds ships as more than one parcel, whole items only. Items stack on the height typed, so type the shortest side as the height.', 'sure-as-ship-for-woocommerce'),
                    __('No box, each item its own parcel: each item ships at its own size and weight. Use this if your products ship in their own boxes.', 'sure-as-ship-for-woocommerce'),
                    __('Pack into my boxes: items go into the smallest of your ticked boxes below that they fit. Each parcel is that box\'s size and weighs the items plus the box\'s empty weight. An item that fits none of your ticked boxes ships at its own size, and you are warned.', 'sure-as-ship-for-woocommerce'),
                ]),
            ],
            // Key "boxes" (type box_sizes) so WooCommerce stores the validated list
            // exactly where the packer reads it.
            'boxes' => [
                'title' => __('Box Sizes', 'sure-as-ship-for-woocommerce'),
                'type' => 'box_sizes',
                'description' => __('Boxes you actually ship in, used by Pack into my boxes. Only ticked boxes are used. "Add carrier box sizes" lists common carrier boxes, unticked, for you to choose from.', 'sure-as-ship-for-woocommerce'),
            ],
            'default_weight' => [
                'title' => __('Default Weight (lb)', 'sure-as-ship-for-woocommerce'),
                'type' => 'decimal',
                'default' => '0.5',
                'description' => __('What checkout prices a product at when it has no weight, in pounds, if you choose that below. It can be too low or too high. No order is booked at it: automatic booking skips an order with such a product, and the Book dialog asks for the weight.', 'sure-as-ship-for-woocommerce'),
                'desc_tip' => true,
            ],
            // 2.0.30 (Relaxacare run-through, 2026-11-28): a $3,499.99 chair with no weight was
            // quoted as a 0.5 lb parcel. New stores start on "hide"; a store that had settings
            // before keeps quoting the Default Weight (the settings upgrade), as the Shopify app does.
            'no_weight_rates' => [
                'title' => __('When a product in the cart has no weight', 'sure-as-ship-for-woocommerce'),
                'type' => 'select',
                'default' => 'hide',
                'options' => [
                    'hide' => __('Don’t show Sure As Ship rates. Your fallback rate shows, if it’s on.', 'sure-as-ship-for-woocommerce'),
                    'default_weight' => __('Quote it at the Default Weight.', 'sure-as-ship-for-woocommerce'),
                ],
                'description' => __('At the Default Weight, a heavier product is priced too low and a lighter one too high. A product that ships in its own boxes is never affected.', 'sure-as-ship-for-woocommerce'),
            ],
            'default_dimensions' => [
                'title' => __('Default Dimensions (in)', 'sure-as-ship-for-woocommerce'),
                'type' => 'text',
                // Same 12x8x6 in fallback as the Shopify connector, so an unconfigured
                // product quotes the same box on both surfaces.
                'default' => '12x8x6',
                'description' => __('Length x width x height in inches: what checkout prices a product at when it is missing any of them, if you choose that below. It can be too low or too high. No order is booked at it: automatic booking skips an order with such a product, and the Book dialog asks for the size. Example: 12x8x6', 'sure-as-ship-for-woocommerce'),
                'desc_tip' => true,
            ],
            // 2.0.31 (Jeff, 2026-11-30): the same choice for a missing size, as the Shopify app's
            // no_size_rates. Every store, new or not, keeps quoting the Default Dimensions: most
            // stores have few sizes, and hiding would leave them no Sure As Ship rates at all.
            'no_size_rates' => [
                'title' => __('When a product in the cart has no size', 'sure-as-ship-for-woocommerce'),
                'type' => 'select',
                'default' => 'default_size',
                'options' => [
                    'default_size' => __('Quote it at the Default Dimensions.', 'sure-as-ship-for-woocommerce'),
                    'hide' => __('Don’t show Sure As Ship rates. Your fallback rate shows, if it’s on.', 'sure-as-ship-for-woocommerce'),
                ],
                'description' => __('At the Default Dimensions, a larger product is priced too low and a smaller one too high. A product that ships in its own boxes is never affected.', 'sure-as-ship-for-woocommerce'),
            ],
            'booking_settings' => [
                'title' => __('Booking Settings', 'sure-as-ship-for-woocommerce'),
                'type' => 'title',
            ],
            'auto_book' => [
                'title' => __('Auto-Book Shipments', 'sure-as-ship-for-woocommerce'),
                'type' => 'select',
                'default' => 'no',
                'options' => [
                    'no' => __('Manual booking only', 'sure-as-ship-for-woocommerce'),
                    'processing' => __('Book when order is Processing', 'sure-as-ship-for-woocommerce'),
                    'completed' => __('Book when order is Completed', 'sure-as-ship-for-woocommerce'),
                ],
                'description' => __('Books the service the customer chose at checkout, in the background, when the order reaches this status. With a live key each booking is charged to your Sure As Ship account. An order at one of your own rates is booked as you choose under Your Own Shipping Rates. An order with a product that has no weight or no size is not booked: an order note and a notice say which product, so you can add them and book it yourself.', 'sure-as-ship-for-woocommerce'),
            ],
            // 2.0.30: one choice for each of the store's own rates, replacing the one "Orders at
            // Your Own Rates" box (Relaxacare run-through, 2026-11-28: a flat rate named White Glove
            // was booked with a carrier; Jeff: "Choice per rate", as the Shopify app has).
            'own_rate_rules' => [
                'title' => __('Your Own Shipping Rates', 'sure-as-ship-for-woocommerce'),
                'type' => 'own_rate_rules',
                'default' => ['other' => 'manual', 'fallback' => 'manual'],
                'keep_unless_shown' => true,
                'description' => __('For each of your own shipping rates, like free shipping, a flat rate or white glove delivery, choose what happens to an order where the customer picked it. “Book it automatically” books the cheapest tracked service when auto-booking is on, and charges it to your Sure As Ship account. “Leave it for me to book” leaves the order for you to book from the order screen. “Don’t ship these with a carrier” is for deliveries you make yourself: the order is never booked. Orders for local pickup are never booked with a carrier.', 'sure-as-ship-for-woocommerce'),
            ],
            // Before 2.0.22 this also sent the tracking email (as a customer note). That email
            // is now "Order shipped (Sure As Ship)", switched on or off with WooCommerce's
            // other emails, so this box is only the tracking number in the order emails.
            'notify_customer' => [
                'title' => __('Tracking in Order Emails', 'sure-as-ship-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __("Add the tracking number to the customer's Completed order email", 'sure-as-ship-for-woocommerce'),
                'default' => 'yes',
                'description' => sprintf(
                    /* translators: %s: URL of the Order shipped email's settings */
                    __('Also added to the Processing order email when the shipment is booked before that email goes out. The email sent when a shipment is booked is <a href="%s">Order shipped (Sure As Ship)</a> under WooCommerce &rarr; Settings &rarr; Emails, where you can turn it off or change its subject, heading and message.', 'sure-as-ship-for-woocommerce'),
                    esc_url(admin_url('admin.php?page=wc-settings&tab=email&section=sureasship_email_order_shipped'))
                ),
            ],

            // ─── Global Shipping Options ────────────────────────────────────
            'shipping_options_title' => [
                'title' => __('Shipping Options', 'sure-as-ship-for-woocommerce'),
                'type'  => 'title',
                'description' => __('These apply to every shipment booked from this store (not per-order) and are priced into the rates shown at checkout. When you book an order from its order screen with “Book with Sure As Ship” or “Choose a different service”, you can change its insurance and signature for that shipment. For a one-off shipment that needs other options, book it in your Sure As Ship account at sureasship.com.', 'sure-as-ship-for-woocommerce'),
            ],
            'accessorial_signature' => [
                'title' => __('Require Signature', 'sure-as-ship-for-woocommerce'),
                'type'  => 'checkbox',
                'label' => __('Require signature on delivery for every shipment', 'sure-as-ship-for-woocommerce'),
                'default' => 'no',
            ],
            // 2.0.30 (the hub's Relaxacare round 3, 2026-11-29, Shopify parity): the coverage is
            // priced into checkout, each parcel insured for what is packed in it (the hub splits
            // it, items[].declared_value_cents with options.insure).
            'insurance' => [
                'title' => __('Insurance', 'sure-as-ship-for-woocommerce'),
                'type' => 'select',
                'default' => 'none',
                'options' => [
                    'none' => __('Don’t add insurance.', 'sure-as-ship-for-woocommerce'),
                    'every' => __('Insure every shipment for the value of what’s in it.', 'sure-as-ship-for-woocommerce'),
                    'over' => __('Insure shipments worth more than an amount.', 'sure-as-ship-for-woocommerce'),
                ],
                'description' => __('A shipment’s value is the price of the items in it; an item sold for $0 counts at its regular price in WooCommerce. The insurance is added to the rates shown at checkout. Canada Post insures a parcel for up to $5,000, Purolator a shipment for up to $5,000, and FedEx and UPS a parcel for up to $50,000; a carrier is not offered for a shipment worth more than it insures.', 'sure-as-ship-for-woocommerce'),
            ],
            'insurance_over' => [
                'title' => __('Insure shipments worth more than ($)', 'sure-as-ship-for-woocommerce'),
                'type' => 'text',
                'default' => '',
                'description' => __('In your store’s currency. A shipment worth this much or less is not insured.', 'sure-as-ship-for-woocommerce'),
            ],
            'accessorial_saturday' => [
                'title' => __('Saturday Delivery', 'sure-as-ship-for-woocommerce'),
                'type'  => 'checkbox',
                'label' => __('Request Saturday delivery (FedEx/UPS only)', 'sure-as-ship-for-woocommerce'),
                'default' => 'no',
            ],
            'accessorial_hold' => [
                'title' => __('Hold for Pickup', 'sure-as-ship-for-woocommerce'),
                'type'  => 'checkbox',
                'label' => __('Hold at a carrier location for pickup (where supported)', 'sure-as-ship-for-woocommerce'),
                'default' => 'no',
            ],

            // ─── Carrier Pickup ─────────────────────────────────────────────
            'pickup_section_title' => [
                'title' => __('Carrier Pickup', 'sure-as-ship-for-woocommerce'),
                'type'  => 'title',
                'description' => __('Tick the carriers that should collect your orders from your ship-from address. A shipment with a carrier you leave unticked is not picked up: you drop it off. Some carriers charge for a pickup: the fee is billed to your Sure As Ship account once per carrier per day from each address (each carrier makes its own stop), never to your customers, and each order note names it. Canada Post Priority, Purolator, and FedEx or UPS pickups from a business address are free. The pickup is booked for the day your Handling Time (under Rate Display Settings) says the order is ready, counted from when it was placed, so an order you book later is still collected that day, or on the next pickup day once it has passed.', 'sure-as-ship-for-woocommerce'),
            ],
            // Which carriers collect (Blaine, 2026-11-28: Purolator to collect, not every
            // carrier). It was one "Enable Pickup" switch for all four until 2.0.29; the
            // settings upgrade ticks all four for a store that had it on (pickup_carriers_from).
            'pickup_carriers' => [
                'title' => __('Carriers for Pickup', 'sure-as-ship-for-woocommerce'),
                'type'  => 'carrier_checkboxes',
                'default' => [],
                // A settings page left open across the update to 2.0.29 has no boxes to
                // send: saving it keeps the ticked carriers instead of unticking them all.
                'keep_unless_shown' => true,
            ],
            'pickup_ready_time' => [
                'title' => __('Pickup Ready Time', 'sure-as-ship-for-woocommerce'),
                'type'  => 'time',
                'default' => '09:00',
                'description' => __('Earliest time the courier may collect, 24-hour HH:MM. Each carrier has its own collection hours and your window is fitted to them, so the pickup may be booked for a narrower time than you enter. Canada Post, for example, collects between 12:00 and 16:00. The window the carrier agreed to is shown on each order once it is booked.', 'sure-as-ship-for-woocommerce'),
            ],
            'pickup_close_time' => [
                'title' => __('Pickup Close Time', 'sure-as-ship-for-woocommerce'),
                'type'  => 'time',
                'default' => '17:00',
                'description' => __('Latest time the courier may collect, 24-hour HH:MM. The carrier may book a narrower window than this (see Pickup Ready Time).', 'sure-as-ship-for-woocommerce'),
            ],

            'fallback_settings' => [
                'title' => __('Fallback Settings', 'sure-as-ship-for-woocommerce'),
                'type' => 'title',
                'description' => __('Shown when Sure As Ship has no rate to show: it cannot be reached, it cannot quote for your account (suspended, or BYOC-only with no carrier account set up), no carrier offers a service for the cart and address, or a parcel is over every carrier’s size or weight limit. Also shown for a product with no weight, if you chose that above. You book these orders yourself, or as you choose under Your Own Shipping Rates.', 'sure-as-ship-for-woocommerce'),
            ],
            'fallback_enabled' => [
                'title' => __('Enable Fallback', 'sure-as-ship-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __('Show a flat rate when Sure As Ship has no rate to show', 'sure-as-ship-for-woocommerce'),
                'default' => 'yes',
            ],
            'fallback_cost' => [
                'title' => __('Fallback Cost', 'sure-as-ship-for-woocommerce'),
                'type' => 'price',
                'default' => '15.00',
                'description' => __('Flat rate to show if Sure As Ship cannot quote. Orders placed at this rate are booked from the order screen with "Book with Sure As Ship".', 'sure-as-ship-for-woocommerce'),
            ],
            'fallback_label' => [
                'title' => __('Fallback Label', 'sure-as-ship-for-woocommerce'),
                'type' => 'text',
                'default' => __('Standard Shipping', 'sure-as-ship-for-woocommerce'),
            ],

            // ─── International / Customs (FedEx ETD) ────────────────────────
            'customs_section_title' => [
                'title' => __('International Shipping (Customs Defaults)', 'sure-as-ship-for-woocommerce'),
                'type'  => 'title',
                'description' => __('Defaults used when an order ships across a border. Each order line item becomes one commodity on the customs invoice. Per-product HS code and country of manufacture are set on each product\'s Shipping tab.', 'sure-as-ship-for-woocommerce'),
            ],
            'customs_default_description' => [
                'title' => __('Default Customs Description', 'sure-as-ship-for-woocommerce'),
                'type'  => 'text',
                'default' => '',
                'description' => __('e.g. "Apparel" or "Cotton t-shirts". Used when a product has no specific description.', 'sure-as-ship-for-woocommerce'),
            ],
            'customs_default_hs_code' => [
                'title' => __('Default Harmonized Code (HS)', 'sure-as-ship-for-woocommerce'),
                'type'  => 'text',
                'default' => '',
                'description' => __('Fallback HS code for products that do not have one set. Format: 6109.10.00', 'sure-as-ship-for-woocommerce'),
            ],
            'customs_default_country_of_manufacture' => [
                'title' => __('Default Country of Manufacture', 'sure-as-ship-for-woocommerce'),
                'type'  => 'select',
                'default' => '',
                'options' => [
                    ''   => __('-- Same as origin --', 'sure-as-ship-for-woocommerce'),
                    'US' => 'US',
                    'CA' => 'CA',
                    'MX' => 'MX',
                    'CN' => 'CN',
                    'OTHER' => __('Other (set per product)', 'sure-as-ship-for-woocommerce'),
                ],
                'description' => __('Two-letter ISO country code where goods are manufactured.', 'sure-as-ship-for-woocommerce'),
            ],
            'customs_default_purpose' => [
                'title' => __('Default Shipment Purpose', 'sure-as-ship-for-woocommerce'),
                'type'  => 'select',
                'default' => 'SOLD',
                'options' => [
                    'SOLD'              => __('Sold (commercial sale)', 'sure-as-ship-for-woocommerce'),
                    'SAMPLE'            => __('Sample', 'sure-as-ship-for-woocommerce'),
                    'GIFT'              => __('Gift', 'sure-as-ship-for-woocommerce'),
                    'REPAIR_AND_RETURN' => __('Repair and return', 'sure-as-ship-for-woocommerce'),
                    'NOT_SOLD'          => __('Not sold (other)', 'sure-as-ship-for-woocommerce'),
                ],
            ],
            'customs_default_terms_of_sale' => [
                'title' => __('Default Incoterm', 'sure-as-ship-for-woocommerce'),
                'type'  => 'select',
                // Sends no term, so the company's own default applies (hub CustomsTermsOfSale).
                // DAP was the default, and it overrode the company's term on every booking.
                'default' => '',
                'description' => __('Who pays the duties decides the term. Sure As Ship books DDP wherever the duties are prepaid (Canada Post to the U.S. always, Canada Post to 16 EU countries up to each country\'s value limit from November 4, 2026, other carriers when your Sure As Ship company settings prepay them) and a recipient-pays term otherwise. A term chosen here is used only where it agrees with who pays.', 'sure-as-ship-for-woocommerce'),
                'options' => [
                    '' => __('Use my Sure As Ship company setting', 'sure-as-ship-for-woocommerce'),
                    'DDP' => __('DDP — Delivered Duty Paid', 'sure-as-ship-for-woocommerce'),
                    'DAP' => __('DAP — Delivered at Place', 'sure-as-ship-for-woocommerce'),
                    'EXW' => __('EXW — Ex Works', 'sure-as-ship-for-woocommerce'),
                    'FCA' => __('FCA — Free Carrier', 'sure-as-ship-for-woocommerce'),
                    'CIP' => __('CIP — Carriage and Insurance Paid', 'sure-as-ship-for-woocommerce'),
                    'CPT' => __('CPT — Carriage Paid To', 'sure-as-ship-for-woocommerce'),
                ],
            ],
            'customs_auto_attest' => [
                'title' => __('Automatic Customs Attestation', 'sure-as-ship-for-woocommerce'),
                'type'  => 'checkbox',
                'label' => __('I certify that customs information for international orders is accurate', 'sure-as-ship-for-woocommerce'),
                'default' => 'no',
                'description' => __('When enabled, each booked international shipment attests that its customs declaration is accurate, and FedEx generates and transmits the commercial invoice electronically. You remain the shipper of record and are responsible for the accuracy of customs information.', 'sure-as-ship-for-woocommerce')
                    // The website's attestation says the same on a UPS or FedEx line from Canada to the US (hub review.php, CusmaClaim::isLane).
                    . ' ' . __('On a UPS or FedEx parcel from Canada to the US, if you answered Yes to CUSMA for a product, the commercial invoice will state that it qualifies under CUSMA, with you as the certifier.', 'sure-as-ship-for-woocommerce'),
            ],
            // The merchant's choice when a rate's prepaid duty could not be estimated (Zonos slow or
            // down, or an item with no HS code): the hub's duty_status 'unavailable'. Offering it is
            // the default; the duty is charged when the order is booked. The Shopify app has the
            // same choice in the same words (hub ShopifyDutyRatePolicy, review 3 T-11, Jeff 2026-11-02).
            'duty_unavailable_rates' => [
                'title' => __('If duties can\'t be estimated at checkout', 'sure-as-ship-for-woocommerce'),
                'type'  => 'select',
                'default' => 'show',
                'options' => [
                    'show' => __('Show the rate anyway. You pay the duty when the order is booked.', 'sure-as-ship-for-woocommerce'),
                    'hide' => __('Hide rates that include duties.', 'sure-as-ship-for-woocommerce'),
                ],
            ],
            'customs_catalog_export' => [
                'title' => __('Product Catalog', 'sure-as-ship-for-woocommerce'),
                'type'  => 'catalog_export',
            ],
        ];
    }

    /**
     * The three choices, in the words the settings page and the Shopify app show.
     *
     * @return array<string, array{label: string, hint: string}>
     */
    private static function rate_choices(): array {
        $choices = [];
        foreach (self::RATE_CHOICES as $choice) {
            $choices[$choice] = match ($choice) {
                self::RATE_CHOICE_CHEAPEST => [
                    'label' => __('The cheapest options, from any carrier', 'sure-as-ship-for-woocommerce'),
                    'hint' => __('Every service, cheapest first.', 'sure-as-ship-for-woocommerce'),
                ],
                self::RATE_CHOICE_RANGE => [
                    'label' => __('A range of carriers', 'sure-as-ship-for-woocommerce'),
                    'hint' => __("Each carrier's cheapest option first, then the next cheapest from any carrier.", 'sure-as-ship-for-woocommerce'),
                ],
                self::RATE_CHOICE_ONE_PER_CARRIER => [
                    'label' => __('One per carrier', 'sure-as-ship-for-woocommerce'),
                    'hint' => __("Only each carrier's cheapest option.", 'sure-as-ship-for-woocommerce'),
                ],
                self::RATE_CHOICE_FASTEST => [
                    'label' => __('The cheapest and the fastest', 'sure-as-ship-for-woocommerce'),
                    'hint' => __('The cheapest option, and the one that arrives soonest. Just one when the cheapest is also the fastest.', 'sure-as-ship-for-woocommerce'),
                ],
                self::RATE_CHOICE_PER_CARRIER => [
                    'label' => __('Choose for each carrier', 'sure-as-ship-for-woocommerce'),
                    'hint' => __("How many of each carrier's cheapest options and of its fastest options, set under Options per Carrier.", 'sure-as-ship-for-woocommerce'),
                ],
            };
        }
        return $choices;
    }

    /**
     * Each carrier's cheapest and fastest counts: the saved numbers, 0 to CARRIER_COUNT_MAX,
     * and where one is blank or missing, $fallback's (a zone falls back to the settings
     * page's), else 1 cheapest and 0 fastest, which is one per carrier.
     *
     * @param mixed $saved
     * @param array<string, array{cheapest: int, fastest: int}>|null $fallback
     * @return array<string, array{cheapest: int, fastest: int}>
     */
    public static function carrier_counts_from($saved, ?array $fallback = null): array {
        $saved = is_array($saved) ? $saved : [];
        $counts = [];
        foreach (self::CARRIERS as $carrier) {
            foreach (['cheapest' => 1, 'fastest' => 0] as $kind => $default) {
                $value = $saved[$carrier][$kind] ?? '';
                $counts[$carrier][$kind] = is_numeric($value)
                    ? min(self::CARRIER_COUNT_MAX, max(0, (int) $value))
                    : ($fallback[$carrier][$kind] ?? $default);
            }
        }
        return $counts;
    }

    /**
     * The counts in words, for the carriers given (none = every carrier): "Canada Post: 1
     * cheapest and 1 fastest, UPS: 1 cheapest", or "none" when every count is 0.
     *
     * @param array<string, array{cheapest: int, fastest: int}> $counts
     * @param string[] $carriers
     */
    private static function describe_carrier_counts(array $counts, array $carriers): string {
        $parts = [];
        foreach (self::carrier_options() as $carrier => $name) {
            if ($carriers !== [] && !in_array($carrier, $carriers, true)) {
                continue;
            }
            $kinds = [];
            if (($counts[$carrier]['cheapest'] ?? 0) > 0) {
                /* translators: %d: how many of a carrier's cheapest options */
                $kinds[] = sprintf(__('%d cheapest', 'sure-as-ship-for-woocommerce'), $counts[$carrier]['cheapest']);
            }
            if (($counts[$carrier]['fastest'] ?? 0) > 0) {
                /* translators: %d: how many of a carrier's fastest options */
                $kinds[] = sprintf(__('%d fastest', 'sure-as-ship-for-woocommerce'), $counts[$carrier]['fastest']);
            }
            if ($kinds !== []) {
                $parts[] = $name . ': ' . implode(' ' . __('and', 'sure-as-ship-for-woocommerce') . ' ', $kinds);
            }
        }
        return $parts === [] ? __('none', 'sure-as-ship-for-woocommerce') : implode(', ', $parts);
    }

    /**
     * The choice and maximum a store's settings mean. A store not yet carried over from
     * 2.0.21's "Rate Display" reads as SureAsShip_WooCommerce::maybe_upgrade_settings()
     * carries it: "cheapest only" is the cheapest options with a maximum of 1, "cheapest
     * per carrier" is one per carrier, and "all" the cheapest options.
     *
     * @param array<string, mixed> $settings
     * @return array{choice: string, max: int, counts: array<string, array{cheapest: int, fastest: int}>}
     */
    public static function rate_choice_from(array $settings): array {
        $max = max(0, (int) ($settings['max_rates'] ?? 5));
        $counts = self::carrier_counts_from($settings['carrier_counts'] ?? []);
        $choice = (string) ($settings['rate_choice'] ?? '');
        if (in_array($choice, self::RATE_CHOICES, true)) {
            return ['choice' => $choice, 'max' => $max, 'counts' => $counts];
        }
        $legacy = (string) ($settings['rate_display'] ?? 'all');
        if ($legacy === 'cheapest_per_carrier') {
            return ['choice' => self::RATE_CHOICE_ONE_PER_CARRIER, 'max' => $max, 'counts' => $counts];
        }
        return ['choice' => self::RATE_CHOICE_CHEAPEST, 'max' => $legacy === 'cheapest' ? 1 : $max, 'counts' => $counts];
    }

    /**
     * The choice, maximum and per-carrier counts this method uses: the settings page's, with
     * a zone's own choice, maximum or count in their place where the zone sets one.
     *
     * @return array{choice: string, max: int, counts: array<string, array{cheapest: int, fastest: int}>}
     */
    public function rate_choice_in_effect(): array {
        $in_effect = self::rate_choice_from(is_array($this->settings) ? $this->settings : []);
        if ($this->instance_id) {
            $choice = (string) $this->get_instance_option('zone_rate_choice', '');
            if (in_array($choice, self::RATE_CHOICES, true)) {
                $in_effect['choice'] = $choice;
            }
            $max = $this->get_instance_option('zone_max_rates', '');
            if (is_numeric($max)) {
                $in_effect['max'] = max(0, (int) $max);
            }
            $in_effect['counts'] = self::carrier_counts_from($this->get_instance_option('zone_carrier_counts', []), $in_effect['counts']);
        }
        return $in_effect;
    }

    /** Whether this zone sets any per-carrier count of its own. */
    private function zone_sets_counts(): bool {
        foreach ((array) $this->get_instance_option('zone_carrier_counts', []) as $kinds) {
            foreach ((array) $kinds as $value) {
                if (is_numeric($value)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * A choice and maximum in words: "A range of carriers, at most 4" ("no limit" for 0),
     * or lowercased to sit inside a sentence. "Choose for each carrier" names its counts
     * for the carriers given instead (none = every carrier), as it has no maximum.
     *
     * @param array{choice: string, max: int, counts?: array<string, array{cheapest: int, fastest: int}>} $rate_choice
     * @param string[] $carriers
     */
    private static function describe_rate_choice(array $rate_choice, bool $in_sentence, array $carriers = []): string {
        $label = self::rate_choices()[$rate_choice['choice']]['label'] ?? '';
        $label = $in_sentence ? lcfirst($label) : $label;
        if ($rate_choice['choice'] === self::RATE_CHOICE_PER_CARRIER) {
            return $label . ' (' . self::describe_carrier_counts($rate_choice['counts'] ?? self::carrier_counts_from([]), $carriers) . ')';
        }
        $max = $rate_choice['max'] > 0
            /* translators: %d: the most options a shopper sees */
            ? sprintf(__('at most %d', 'sure-as-ship-for-woocommerce'), $rate_choice['max'])
            : __('no limit', 'sure-as-ship-for-woocommerce');
        return $label . ', ' . $max;
    }

    /**
     * The options a shopper sees: the rates (already sorted by the price the shopper sees,
     * cheapest first, ties in the order the API sent them) filtered to the ones the choice
     * picks, still in that order.
     *
     * - cheapest options: the first $max.
     * - a range of carriers: each carrier's first rate, in price order; then, while there is
     *   room, the next cheapest of the rest. When there are $max carriers or more, the $max
     *   cheapest carriers' first rates.
     * - one per carrier: each carrier's first rate, then the first $max of those.
     * - the cheapest and the fastest: the first rate, and the rate with the fewest
     *   transit_days (a rate with none is never the fastest; a tie goes to the cheaper),
     *   one rate when they are the same; then the first $max of those.
     *
     * - choose for each carrier: each carrier's first $counts[carrier]['cheapest'] rates, and
     *   its $counts[carrier]['fastest'] rates with the fewest transit_days (a rate with none
     *   is never one of them; a tie goes to the cheaper), a rate that is both shown once.
     *   $max is not used: the total is what the counts add up to. A carrier missing from
     *   $counts shows its cheapest rate alone.
     *
     * $max 0 is no limit. A carrier is its courier_code, so a store's own-account line
     * counts toward its carrier.
     *
     * @param array<int, array<string, mixed>> $sorted
     * @param array<string, array{cheapest: int, fastest: int}> $counts
     * @return array<int, array<string, mixed>>
     */
    public static function select_rates(array $sorted, string $choice, int $max, array $counts = []): array {
        $sorted = array_values($sorted);
        if ($choice === self::RATE_CHOICE_PER_CARRIER) {
            $by_carrier = [];
            foreach ($sorted as $index => $rate) {
                $by_carrier[strtolower((string) ($rate['courier_code'] ?? ''))][] = $index;
            }
            $picked = [];
            foreach ($by_carrier as $carrier => $indexes) {
                $want = $counts[$carrier] ?? ['cheapest' => 1, 'fastest' => 0];
                $picked = array_merge($picked, array_slice($indexes, 0, max(0, (int) $want['cheapest'])));
                $timed = array_values(array_filter($indexes, static function (int $index) use ($sorted) {
                    $days = $sorted[$index]['transit_days'] ?? null;
                    return is_numeric($days) && (int) $days > 0;
                }));
                // Fewest days first; the indexes are in price order, so a tie keeps the cheaper.
                usort($timed, static fn(int $a, int $b) => [(int) $sorted[$a]['transit_days'], $a] <=> [(int) $sorted[$b]['transit_days'], $b]);
                $picked = array_merge($picked, array_slice($timed, 0, max(0, (int) $want['fastest'])));
            }
            $picked = array_values(array_unique($picked));
            sort($picked);
            return array_map(static fn(int $index) => $sorted[$index], $picked);
        }
        $firsts = [];
        foreach ($sorted as $index => $rate) {
            $carrier = strtolower((string) ($rate['courier_code'] ?? ''));
            if (!isset($firsts[$carrier])) {
                $firsts[$carrier] = $index;
            }
        }
        $firsts = array_values($firsts);
        $room = $max > 0 ? $max : PHP_INT_MAX;

        if ($choice === self::RATE_CHOICE_ONE_PER_CARRIER) {
            $picked = array_slice($firsts, 0, min($room, count($firsts)));
        } elseif ($choice === self::RATE_CHOICE_FASTEST) {
            $picked = $sorted === [] ? [] : [0];
            $fastest = null;
            foreach ($sorted as $index => $rate) {
                $days = $rate['transit_days'] ?? null;
                if (is_numeric($days) && (int) $days > 0 && ($fastest === null || (int) $days < $fastest[1])) {
                    $fastest = [$index, (int) $days];
                }
            }
            if ($fastest !== null && $fastest[0] !== 0) {
                $picked[] = $fastest[0];
            }
            $picked = array_slice($picked, 0, min($room, count($picked)));
        } elseif ($choice === self::RATE_CHOICE_RANGE) {
            $picked = array_slice($firsts, 0, min($room, count($firsts)));
            foreach (array_keys($sorted) as $index) {
                if (count($picked) >= $room) {
                    break;
                }
                if (!in_array($index, $picked, true)) {
                    $picked[] = $index;
                }
            }
            sort($picked);
        } else {
            $picked = array_slice(array_keys($sorted), 0, min($room, count($sorted)));
        }

        return array_map(static fn(int $index) => $sorted[$index], $picked);
    }

    /**
     * "Hide Slower Options": the rates without any that another rate from the same carrier
     * beats, costing the same or less ($price_key, the price compared) and with fewer
     * transit_days. A rate with no transit days (none, or 0) is never hidden and never hides
     * another; equal days hide nothing. Order is kept. Checkout runs it before the choice
     * and the maximum, so a hidden rate never takes up a place.
     *
     * @param array<int, array<string, mixed>> $rates
     * @return array<int, array<string, mixed>>
     */
    public static function drop_slower(array $rates, string $price_key): array {
        $rates = array_values($rates);
        $days = static function (array $rate): ?int {
            $value = $rate['transit_days'] ?? null;
            return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
        };
        $kept = [];
        foreach ($rates as $index => $rate) {
            $slow = $days($rate);
            $carrier = strtolower((string) ($rate['courier_code'] ?? ''));
            $beaten = false;
            if ($slow !== null) {
                foreach ($rates as $other_index => $other) {
                    $fast = $days($other);
                    if ($other_index !== $index && $fast !== null && $fast < $slow
                        && strtolower((string) ($other['courier_code'] ?? '')) === $carrier
                        && (float) ($other[$price_key] ?? INF) <= (float) ($rate[$price_key] ?? 0)) {
                        $beaten = true;
                        break;
                    }
                }
            }
            if (!$beaten) {
                $kept[] = $rate;
            }
        }
        return $kept;
    }

    /** Whether this method hides slower options: on the settings page, or in this zone. */
    public function hides_slower(): bool {
        return $this->get_option('hide_slower', 'no') === 'yes'
            || ($this->instance_id && $this->get_instance_option('zone_hide_slower', 'no') === 'yes');
    }

    /**
     * The made-up rates the settings page's example uses (no API call, so it always shows).
     * Expedited Parcel costs what Regular Parcel does and arrives 4 days sooner (Blaine's
     * case), so "Hide Slower Options" visibly hides Regular Parcel.
     *
     * @return array<int, array{courier_code: string, label: string, price: float, transit_days: int}>
     */
    private static function example_rates(): array {
        $rate = static fn(string $code, string $label, float $price, int $days) => ['courier_code' => $code, 'label' => $label, 'price' => $price, 'transit_days' => $days];
        return [
            $rate('canadapost', __('Canada Post Regular Parcel', 'sure-as-ship-for-woocommerce'), 11.20, 7),
            $rate('canadapost', __('Canada Post Expedited Parcel', 'sure-as-ship-for-woocommerce'), 11.20, 3),
            $rate('purolator', __('Purolator Ground', 'sure-as-ship-for-woocommerce'), 13.40, 3),
            $rate('canadapost', __('Canada Post Xpresspost', 'sure-as-ship-for-woocommerce'), 16.80, 2),
            $rate('purolator', __('Purolator Express', 'sure-as-ship-for-woocommerce'), 19.90, 1),
            $rate('ups', __('UPS Standard', 'sure-as-ship-for-woocommerce'), 21.50, 3),
            $rate('ups', __('UPS Express Saver', 'sure-as-ship-for-woocommerce'), 27.30, 1),
        ];
    }

    /**
     * The positions in example_rates() that checkout's own rules show: "Hide Slower Options"
     * first when $hide_slower, then the choice.
     *
     * @param array<string, array{cheapest: int, fastest: int}> $counts
     * @return int[]
     */
    private static function example_positions(bool $hide_slower, string $choice, int $max, array $counts): array {
        $rates = self::example_rates();
        foreach ($rates as $index => &$rate) {
            $rate['position'] = $index;
        }
        unset($rate);
        if ($hide_slower) {
            $rates = self::drop_slower($rates, 'price');
        }
        return array_map(static fn($rate) => (int) $rate['position'], self::select_rates($rates, $choice, $max, $counts));
    }

    /**
     * Which example rates the page shows, worked out by checkout's own rules, so the page's
     * script only looks the answer up and has no copy of them. Under "off" and "on" ("Hide
     * Slower Options"): each choice at each maximum from 0 to 20; and for "Choose for each
     * carrier", what each carrier shows at each cheapest and fastest count (the script
     * shows the carriers' answers together, as select_rates() does).
     *
     * @return array<string, array<string, array<int|string, mixed>>> off|on => choice => max => positions,
     *         and off|on => per_carrier => carrier => cheapest => fastest => positions
     */
    public static function rate_example_table(): array {
        $none = array_fill_keys(self::CARRIERS, ['cheapest' => 0, 'fastest' => 0]);
        $carriers = array_values(array_unique(array_map(static fn($rate) => $rate['courier_code'], self::example_rates())));
        $table = [];
        foreach (['off' => false, 'on' => true] as $state => $hide_slower) {
            foreach (self::RATE_CHOICES as $choice) {
                if ($choice === self::RATE_CHOICE_PER_CARRIER) {
                    continue;
                }
                for ($max = 0; $max <= self::RATE_EXAMPLE_MAX; $max++) {
                    $table[$state][$choice][$max] = self::example_positions($hide_slower, $choice, $max, []);
                }
            }
            foreach ($carriers as $carrier) {
                for ($cheapest = 0; $cheapest <= self::CARRIER_COUNT_MAX; $cheapest++) {
                    for ($fastest = 0; $fastest <= self::CARRIER_COUNT_MAX; $fastest++) {
                        $counts = [$carrier => ['cheapest' => $cheapest, 'fastest' => $fastest]] + $none;
                        $table[$state][self::RATE_CHOICE_PER_CARRIER][$carrier][$cheapest][$fastest] = self::example_positions($hide_slower, self::RATE_CHOICE_PER_CARRIER, 0, $counts);
                    }
                }
            }
        }
        return $table;
    }

    /**
     * One example option as text: "Canada Post Regular Parcel $11.20 (7 days)", in the
     * store's currency format (wc_price's entities decoded, as the line is escaped once
     * when shown).
     *
     * @param array{label: string, price: float, transit_days: int} $rate
     */
    private static function example_line(array $rate): string {
        return $rate['label'] . ' ' . html_entity_decode(wp_strip_all_tags(wc_price($rate['price'])), ENT_QUOTES, 'UTF-8')
            /* translators: %d: delivery days in the settings page's made-up example */
            . ' (' . sprintf(_n('%d day', '%d days', $rate['transit_days'], 'sure-as-ship-for-woocommerce'), $rate['transit_days']) . ')';
    }

    /** The example's words for one choice and maximum, as the page first shows it. */
    private static function rate_example_text(array $shown): string {
        $rates = self::example_rates();
        $seen = [];
        $hidden = [];
        foreach ($rates as $index => $rate) {
            if (in_array($index, $shown, true)) {
                $seen[] = self::example_line($rate);
            } else {
                $hidden[] = self::example_line($rate);
            }
        }
        /* translators: 1: number of options shown, 2: number of example options */
        $text = sprintf(__('Shoppers would see %1$d of these %2$d options:', 'sure-as-ship-for-woocommerce'), count($seen), count($rates)) . ' ' . implode(', ', $seen) . '.';
        if ($hidden !== []) {
            $text .= ' ' . __('Not shown:', 'sure-as-ship-for-woocommerce') . ' ' . implode(', ', $hidden) . '.';
        }
        return $text;
    }

    /**
     * "Which options should shoppers see?": one radio button per choice, each with its hint,
     * in a fieldset named by the question.
     */
    public function generate_rate_choice_html($key, $data) {
        $field_key = $this->get_field_key($key);
        $choices = self::rate_choices();
        if (!empty($data['zone'])) {
            $current = (string) $this->get_instance_option($key, '');
            $current = isset($choices[$current]) ? $current : '';
            $choices = ['' => [
                'label' => __('Use the choice on the Sure As Ship settings page', 'sure-as-ship-for-woocommerce'),
                /* translators: %s: the settings page's choice and maximum, e.g. "A range of carriers, at most 4" */
                'hint' => sprintf(__('Now: %s', 'sure-as-ship-for-woocommerce'), self::describe_rate_choice(self::rate_choice_from(is_array($this->settings) ? $this->settings : []), false, self::saved_carriers($this->settings))),
            ]] + $choices;
        } else {
            $current = self::rate_choice_from($this->settings)['choice'];
        }
        ob_start();
        ?>
        <tr valign="top">
            <th scope="row" class="titledesc"><span id="<?php echo esc_attr($field_key); ?>_legend"><?php echo esc_html((string) $data['title']); ?></span></th>
            <td class="forminp">
                <fieldset class="sureasship-rate-choice" aria-labelledby="<?php echo esc_attr($field_key); ?>_legend">
                    <?php foreach ($choices as $value => $choice) : $id = $field_key . '_' . ($value === '' ? 'settings_page' : $value); ?>
                        <p>
                            <label for="<?php echo esc_attr($id); ?>">
                                <input type="radio" name="<?php echo esc_attr($field_key); ?>" id="<?php echo esc_attr($id); ?>" value="<?php echo esc_attr($value); ?>" aria-describedby="<?php echo esc_attr($id); ?>_hint" <?php checked($current, $value); ?>>
                                <?php echo esc_html($choice['label']); ?>
                            </label>
                            <span class="description sureasship-rate-choice-hint" id="<?php echo esc_attr($id); ?>_hint"><?php echo esc_html($choice['hint']); ?></span>
                        </p>
                    <?php endforeach; ?>
                </fieldset>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /** One of the choices; anything else is the cheapest options (in a zone, the settings page's). */
    public function validate_rate_choice_field($key, $value) {
        $value = is_string($value) ? sanitize_key($value) : '';
        if (in_array($value, self::RATE_CHOICES, true)) {
            return $value;
        }
        return $key === 'zone_rate_choice' ? '' : self::RATE_CHOICE_CHEAPEST;
    }

    /** Handling time: a whole number of business days, 0 to HANDLING_DAYS_MAX. */
    public function validate_handling_days_field($key, $value) {
        return (string) self::clamp_handling_days($value);
    }

    /** @param mixed $value */
    private static function clamp_handling_days($value): int {
        return is_numeric($value) ? min(self::HANDLING_DAYS_MAX, max(0, (int) $value)) : 0;
    }

    /**
     * The store's handling time, in business days (the settings page's; a zone has none of
     * its own). What checkout's /rates sends as handling_days and a booking's pickup as
     * delay_business_days.
     */
    public static function handling_days(): int {
        $s = get_option('woocommerce_sureasship_settings', []);
        return self::handling_days_from(is_array($s) ? $s : []);
    }

    /**
     * Settings saved before handling time existed carry the 2.0.22 "Pickup Delay" instead:
     * with pickups on, that delay (default 1) is the store's handling time, so its pickup
     * day never moves; with pickups off it was never used, and the handling time is 0.
     *
     * @param array<string, mixed> $settings
     */
    public static function handling_days_from(array $settings): int {
        if (array_key_exists('handling_days', $settings)) {
            return self::clamp_handling_days($settings['handling_days']);
        }
        if (self::pickup_carriers_from($settings) !== []) {
            return self::clamp_handling_days($settings['pickup_delay_days'] ?? 1);
        }
        return 0;
    }

    /**
     * The carriers that collect the store's shipments (Carriers for Pickup), store-wide; a
     * zone has none of its own. A booking on any other carrier asks for no pickup.
     *
     * @return string[]
     */
    public static function pickup_carriers(): array {
        $s = get_option('woocommerce_sureasship_settings', []);
        return self::pickup_carriers_from(is_array($s) ? $s : []);
    }

    /**
     * Settings saved before 2.0.29 carry the one "Enable Pickup" switch instead: on was
     * a pickup with every carrier, so it is all four; off (or never set) is none.
     *
     * @param array<string, mixed> $settings
     * @return string[]
     */
    public static function pickup_carriers_from(array $settings): array {
        if (array_key_exists('pickup_carriers', $settings)) {
            $codes = is_array($settings['pickup_carriers']) ? array_map('strval', $settings['pickup_carriers']) : [];
            return array_values(array_intersect(self::CARRIERS, $codes));
        }
        return ($settings['pickup_enabled'] ?? 'no') === 'yes' ? self::CARRIERS : [];
    }

    /**
     * Whether an enabled Sure As Ship method serves a shipping zone that reaches another country
     * than $origin: the zone for locations no other zone covers, or a zone with another country,
     * a state of another country, or a continent in it.
     */
    public static function quotes_outside(string $origin): bool {
        if (!class_exists('WC_Shipping_Zones')) {
            return false;
        }
        $serves = static function (array $methods): bool {
            foreach ($methods as $method) {
                if ($method instanceof WC_Shipping_Method && $method->id === 'sureasship' && $method->is_enabled()) {
                    return true;
                }
            }
            return false;
        };
        if ($serves((new WC_Shipping_Zone(0))->get_shipping_methods())) {
            return true;
        }
        foreach (WC_Shipping_Zones::get_zones() as $zone) {
            if (!$serves((array) ($zone['shipping_methods'] ?? []))) {
                continue;
            }
            foreach ((array) ($zone['zone_locations'] ?? []) as $location) {
                $type = is_object($location) ? (string) $location->type : '';
                $code = is_object($location) ? strtoupper((string) $location->code) : '';
                if ($type === 'continent' || ($type === 'country' && $code !== $origin)
                    || ($type === 'state' && strtok($code, ':') !== $origin)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * The store's insurance choice: 'none', 'every' or 'over', and for 'over' the amount (in
     * the store's base currency, as cents) a shipment must be worth more than.
     *
     * @return array{mode: string, over_cents: int}
     */
    public static function insurance_choice(): array {
        $settings = get_option('woocommerce_sureasship_settings', []);
        $settings = is_array($settings) ? $settings : [];
        // Absent in a store set up before 2.0.30 until its settings are saved.
        $mode = is_string($settings['insurance'] ?? null) && in_array($settings['insurance'], ['none', 'every', 'over'], true) ? $settings['insurance'] : 'none';
        $over = self::insurance_over_problem((string) ($settings['insurance_over'] ?? '')) === '' ? (int) round((float) $settings['insurance_over'] * 100) : 0;
        if ($mode === 'over' && $over <= 0) {
            $mode = 'none';
        }
        return ['mode' => $mode, 'over_cents' => $mode === 'over' ? $over : 0];
    }

    /** Why an "Insure shipments worth more than" amount can't be saved, in the Shopify app's words; '' when it can. */
    public static function insurance_over_problem(string $raw): string {
        $raw = trim($raw);
        if ($raw === '') {
            return __('Enter the amount a shipment must be worth more than to be insured.', 'sure-as-ship-for-woocommerce');
        }
        if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/', $raw)) {
            return __('Insure shipments worth more than must be an amount in dollars, like 500 or 1500.00.', 'sure-as-ship-for-woocommerce');
        }
        $cents = (int) round((float) $raw * 100);
        if ($cents < 1 || $cents > 10000000) {
            return __('Insure shipments worth more than must be between $0.01 and $100,000.00.', 'sure-as-ship-for-woocommerce');
        }
        return '';
    }

    /**
     * The insurance choice as posted. One the page does not offer, or "worth more than" with
     * an amount that can't be saved, keeps what was saved, and the page says why.
     */
    public function validate_insurance_field($key, $value) {
        $value = sanitize_key((string) $value);
        $saved = (string) $this->get_option($key, 'none');
        if (!in_array($value, ['none', 'every', 'over'], true)) {
            WC_Admin_Settings::add_error(__('Insurance is not one of the choices on the page.', 'sure-as-ship-for-woocommerce'));
            return $saved;
        }
        if ($value === 'over') {
            $post = $this->get_post_data();
            $problem = self::insurance_over_problem(sanitize_text_field(wp_unslash((string) ($post[$this->get_field_key('insurance_over')] ?? ''))));
            if ($problem !== '') {
                WC_Admin_Settings::add_error($problem);
                return $saved;
            }
        }
        return $value;
    }

    /** The amount as posted, when it can be saved; else the saved one (validate_insurance_field says why). */
    public function validate_insurance_over_field($key, $value) {
        $value = sanitize_text_field(wp_unslash((string) $value));
        if (trim($value) === '' || self::insurance_over_problem($value) === '') {
            return trim($value);
        }
        return (string) $this->get_option($key, '');
    }

    /** What may happen to an order at one of the store's own rates (Your Own Shipping Rates). */
    public const OWN_RATE_AUTO = 'auto';
    public const OWN_RATE_MANUAL = 'manual';
    public const OWN_RATE_NEVER = 'never';
    /** The choices' keys, for code that runs before init (the settings upgrade), where no label may be translated. */
    public const OWN_RATE_KEYS = [self::OWN_RATE_AUTO, self::OWN_RATE_MANUAL, self::OWN_RATE_NEVER];

    /** @return array<string, string> choice => words, in the Shopify app's words */
    public static function own_rate_choices(): array {
        return [
            self::OWN_RATE_AUTO => __('Book it automatically with the cheapest tracked service', 'sure-as-ship-for-woocommerce'),
            self::OWN_RATE_MANUAL => __('Leave it for me to book', 'sure-as-ship-for-woocommerce'),
            self::OWN_RATE_NEVER => __('Don’t ship these with a carrier', 'sure-as-ship-for-woocommerce'),
        ];
    }

    /**
     * The store's choice for each of its own rates: 'other' (any rate not listed, such as one
     * added later), 'fallback' (our fallback rate) and 'instance:<id>' (a shipping method in a
     * zone), each 'auto', 'manual' or 'never'. A store saved before 2.0.30 had one box for all
     * of them, "Also auto-book orders placed at your own shipping rates ... or at the fallback
     * rate": on is 'auto' for every rate, off is 'manual', so nothing it books changes.
     *
     * @param array<string, mixed> $settings The store-wide settings
     * @return array<string, string>
     */
    public static function own_rate_rules_from(array $settings): array {
        $legacy = ($settings['auto_book_other_rates'] ?? 'no') === 'yes' ? self::OWN_RATE_AUTO : self::OWN_RATE_MANUAL;
        $saved = is_array($settings['own_rate_rules'] ?? null) ? $settings['own_rate_rules'] : null;
        // The keys, not own_rate_choices(): the upgrade calls this at plugins_loaded, and a label translated
        // there logs WordPress's "triggered too early" notice (TD1).
        $choices = self::OWN_RATE_KEYS;
        $rules = [];
        foreach ((array) $saved as $key => $choice) {
            $key = (string) $key;
            if (self::is_own_rate_key($key) && in_array($choice, $choices, true)) {
                $rules[$key] = (string) $choice;
            }
        }
        $rules['other'] = $rules['other'] ?? ($saved === null ? $legacy : self::OWN_RATE_MANUAL);
        $rules['fallback'] = $rules['fallback'] ?? ($saved === null ? $legacy : $rules['other']);
        return $rules;
    }

    /** The store's saved choices (own_rate_rules_from). */
    public static function own_rate_rules(): array {
        $settings = get_option('woocommerce_sureasship_settings', []);
        return self::own_rate_rules_from(is_array($settings) ? $settings : []);
    }

    private static function is_own_rate_key(string $key): bool {
        return $key === 'other' || $key === 'fallback' || (bool) preg_match('/^instance:[1-9][0-9]*$/', $key);
    }

    /**
     * The store's own rates, one row per shipping method in a zone that is neither Sure As
     * Ship nor local pickup (which is never booked), named as the customer sees it at
     * checkout, with its zone: 'instance:<id>' => ['name' => ..., 'zone' => ...].
     *
     * @return array<string, array{name: string, zone: string}>
     */
    public static function own_rate_rows(): array {
        if (!class_exists('WC_Shipping_Zones')) {
            return [];
        }
        $zones = [];
        foreach (WC_Shipping_Zones::get_zones() as $zone) {
            $zones[] = [(string) ($zone['zone_name'] ?? ''), (array) ($zone['shipping_methods'] ?? [])];
        }
        $rest = new WC_Shipping_Zone(0);
        $zones[] = [$rest->get_zone_name(), $rest->get_shipping_methods()];

        $rows = [];
        foreach ($zones as [$zone_name, $methods]) {
            foreach ($methods as $method) {
                if (!$method instanceof WC_Shipping_Method || $method->id === 'sureasship'
                    || in_array($method->id, SureAsShip_Order_Handler::PICKUP_METHOD_IDS, true) || (int) $method->instance_id <= 0) {
                    continue;
                }
                $rows['instance:' . (int) $method->instance_id] = [
                    'name' => trim(wp_strip_all_tags((string) $method->get_title())) ?: (string) $method->get_method_title(),
                    'zone' => $zone_name,
                ];
            }
        }
        return $rows;
    }

    /**
     * Your Own Shipping Rates: a choice for each of the store's own rates, its fallback rate,
     * and any other rate. A page drawn before 2.0.30 had none of these rows, so saving it keeps
     * the saved choices (validate_own_rate_rules_field).
     */
    public function generate_own_rate_rules_html($key, $data) {
        $field_key = $this->get_field_key($key);
        $rules = self::own_rate_rules_from(is_array($this->settings) ? $this->settings : []);
        $choices = self::own_rate_choices();
        $rows = [];
        foreach (self::own_rate_rows() as $row_key => $row) {
            $rows[$row_key] = [
                /* translators: 1: a shipping rate's name, 2: its shipping zone */
                'label' => sprintf(__('“%1$s” (%2$s)', 'sure-as-ship-for-woocommerce'), $row['name'], $row['zone']),
                'help' => '',
            ];
        }
        $rows['fallback'] = [
            /* translators: %s: the fallback rate's name */
            'label' => sprintf(__('Your fallback rate, “%s”', 'sure-as-ship-for-woocommerce'), (string) $this->get_option('fallback_label', __('Standard Shipping', 'sure-as-ship-for-woocommerce'))),
            'help' => '',
        ];
        $rows['other'] = [
            'label' => __('Any other rate of yours', 'sure-as-ship-for-woocommerce'),
            'help' => __('A rate that isn’t listed here, such as one you add to a shipping zone later.', 'sure-as-ship-for-woocommerce'),
        ];
        ob_start();
        ?>
        <tr valign="top">
            <th scope="row" class="titledesc"><span id="<?php echo esc_attr($field_key); ?>_legend"><?php echo esc_html((string) $data['title']); ?></span></th>
            <td class="forminp">
                <fieldset class="sureasship-own-rates" aria-labelledby="<?php echo esc_attr($field_key); ?>_legend" aria-describedby="<?php echo esc_attr($field_key); ?>_description">
                    <p class="description" id="<?php echo esc_attr($field_key); ?>_description"><?php echo esc_html((string) ($data['description'] ?? '')); ?></p>
                    <?php foreach ($rows as $row_key => $row) : $id = $field_key . '_' . sanitize_html_class(str_replace(':', '_', $row_key)); ?>
                        <p class="sureasship-own-rate">
                            <label for="<?php echo esc_attr($id); ?>"><?php echo esc_html($row['label']); ?></label><br>
                            <select id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($field_key); ?>[<?php echo esc_attr($row_key); ?>]"<?php if ($row['help'] !== '') : ?> aria-describedby="<?php echo esc_attr($id); ?>_help"<?php endif; ?>>
                                <?php foreach ($choices as $choice => $words) : ?>
                                    <option value="<?php echo esc_attr($choice); ?>" <?php selected($rules[$row_key] ?? $rules['other'], $choice); ?>><?php echo esc_html($words); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?php if ($row['help'] !== '') : ?><br><span class="description" id="<?php echo esc_attr($id); ?>_help"><?php echo esc_html($row['help']); ?></span><?php endif; ?>
                        </p>
                    <?php endforeach; ?>
                    <input type="hidden" name="<?php echo esc_attr($field_key); ?>_shown" value="1">
                </fieldset>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /**
     * The choices as sent: known keys and choices only, with 'other' and 'fallback' always
     * there. A page that did not draw the rows (one from before 2.0.30) keeps what is saved.
     *
     * @return array<string, string>
     */
    public function validate_own_rate_rules_field($key, $value) {
        $post = $this->get_post_data();
        if (empty($post[$this->get_field_key($key) . '_shown'])) {
            return self::own_rate_rules_from(is_array($this->settings) ? $this->settings : []);
        }
        return self::own_rate_rules_from(['own_rate_rules' => is_array($value) ? wp_unslash($value) : []]);
    }

    /** A zone's maximum: blank (the settings page's), or 0 to 20. */
    public function validate_zone_max_rates_field($key, $value) {
        $value = is_scalar($value) ? trim((string) $value) : '';
        return $value === '' || !is_numeric($value) ? '' : (string) min(self::RATE_EXAMPLE_MAX, max(0, (int) $value));
    }

    /**
     * The worked example under the choice and the maximum: what shoppers would see from
     * seven made-up rates. The page's script redraws it as either changes (a polite live
     * region, so a screen reader hears the new answer).
     */
    public function generate_rate_example_html($key, $data) {
        $field_key = $this->get_field_key($key);
        $zone = !empty($data['zone']);
        $current = $zone ? $this->rate_choice_in_effect() : self::rate_choice_from($this->settings);
        $defaults = self::rate_choice_from(is_array($this->settings) ? $this->settings : []);
        $store_hides_slower = (($this->settings['hide_slower'] ?? 'no') === 'yes');
        $hide_slower = $zone ? $this->hides_slower() : $store_hides_slower;
        $table = self::rate_example_table();
        $shown = self::example_positions($hide_slower, $current['choice'], min($current['max'], self::RATE_EXAMPLE_MAX), $current['counts']);
        $words = [
            'lines' => array_map(static fn(array $rate) => self::example_line($rate), self::example_rates()),
            /* translators: 1: number of options shown, 2: number of example options */
            'seen' => __('Shoppers would see %1$d of these %2$d options:', 'sure-as-ship-for-woocommerce'),
            'hidden' => __('Not shown:', 'sure-as-ship-for-woocommerce'),
        ];
        ob_start();
        ?>
        <tr valign="top">
            <th scope="row" class="titledesc"><span id="<?php echo esc_attr($field_key); ?>_label"><?php echo esc_html((string) $data['title']); ?></span></th>
            <td class="forminp">
                <p class="sureasship-rate-example" id="<?php echo esc_attr($field_key); ?>" role="status" aria-live="polite" aria-labelledby="<?php echo esc_attr($field_key); ?>_label"
                   data-table="<?php echo esc_attr((string) wp_json_encode($table)); ?>"
                   data-words="<?php echo esc_attr((string) wp_json_encode($words)); ?>"
                   data-choice-name="<?php echo esc_attr($this->get_field_key($zone ? 'zone_rate_choice' : 'rate_choice')); ?>"
                   data-max-id="<?php echo esc_attr($this->get_field_key($zone ? 'zone_max_rates' : 'max_rates')); ?>"
                   data-default-choice="<?php echo esc_attr($zone ? $defaults['choice'] : ''); ?>"
                   data-default-max="<?php echo esc_attr($zone ? (string) $defaults['max'] : ''); ?>"
                   data-counts-key="<?php echo esc_attr($this->get_field_key($zone ? 'zone_carrier_counts' : 'carrier_counts')); ?>"
                   data-default-counts="<?php echo esc_attr((string) wp_json_encode($zone ? $defaults['counts'] : new stdClass())); ?>"
                   data-hide-id="<?php echo esc_attr($this->get_field_key($zone ? 'zone_hide_slower' : 'hide_slower')); ?>"
                   data-default-hide="<?php echo esc_attr($zone && $store_hides_slower ? '1' : ''); ?>"><?php echo esc_html(self::rate_example_text($shown)); ?></p>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /** The example has no value to save. */
    public function validate_rate_example_field($key, $value) {
        return '';
    }

    /**
     * The settings page's ticked carriers (none = every carrier on the account).
     *
     * @param mixed $settings
     * @return string[]
     */
    private static function saved_carriers($settings): array {
        $carriers = is_array($settings) ? ($settings['carriers'] ?? ['canadapost']) : ['canadapost'];
        return is_array($carriers) ? array_values(array_filter(array_map('strval', $carriers))) : [];
    }

    /**
     * Options per Carrier: for each carrier, a group named by the carrier with "Cheapest
     * options" and "Fastest options", 0 to CARRIER_COUNT_MAX. Used with "Choose for each
     * carrier"; the page's script shows it only then. In a zone a blank box is the settings
     * page's number, shown as its placeholder. The inputs have flat names (no nested
     * brackets), which WooCommerce's zone popup posts as they are.
     */
    public function generate_carrier_counts_html($key, $data) {
        $field_key = $this->get_field_key($key);
        $zone = !empty($data['zone']);
        $store = self::carrier_counts_from(is_array($this->settings) ? ($this->settings['carrier_counts'] ?? []) : []);
        $saved = $zone ? (array) $this->get_instance_option($key, []) : $store;
        $kinds = [
            'cheapest' => __('Cheapest options', 'sure-as-ship-for-woocommerce'),
            'fastest' => __('Fastest options', 'sure-as-ship-for-woocommerce'),
        ];
        $description = __("Used with \"Choose for each carrier\": how many of each carrier's cheapest options, and of its fastest (the fewest delivery days), shoppers see, in price order. An option that is both is shown once, and 0 shows none. \"Maximum Options to Show\" is not used: shoppers see up to what these add up to.", 'sure-as-ship-for-woocommerce');
        if ($zone) {
            $description .= ' ' . __("Leave a box blank to use the settings page's number.", 'sure-as-ship-for-woocommerce');
        }
        ob_start();
        ?>
        <tr valign="top" class="sureasship-carrier-counts-row">
            <th scope="row" class="titledesc"><span id="<?php echo esc_attr($field_key); ?>_legend"><?php echo esc_html((string) $data['title']); ?></span></th>
            <td class="forminp">
                <fieldset class="sureasship-carrier-counts" aria-labelledby="<?php echo esc_attr($field_key); ?>_legend" aria-describedby="<?php echo esc_attr($field_key); ?>_description">
                    <?php foreach (self::carrier_options() as $carrier => $name) : ?>
                        <fieldset class="sureasship-carrier-count">
                            <legend><?php echo esc_html($name); ?></legend>
                            <?php foreach ($kinds as $kind => $label) :
                                $id = $field_key . '_' . $carrier . '_' . $kind;
                                $value = $saved[$carrier][$kind] ?? '';
                                $value = is_numeric($value) ? (string) min(self::CARRIER_COUNT_MAX, max(0, (int) $value)) : ''; ?>
                                <label for="<?php echo esc_attr($id); ?>"><?php echo esc_html($label); ?></label>
                                <input type="number" class="small-text" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($id); ?>" min="0" max="<?php echo esc_attr((string) self::CARRIER_COUNT_MAX); ?>" step="1" value="<?php echo esc_attr($value); ?>"<?php if ($zone) : ?> placeholder="<?php echo esc_attr((string) $store[$carrier][$kind]); ?>"<?php endif; ?>>
                            <?php endforeach; ?>
                        </fieldset>
                    <?php endforeach; ?>
                    <p class="description" id="<?php echo esc_attr($field_key); ?>_description"><?php echo esc_html($description); ?></p>
                </fieldset>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /**
     * Each carrier's two numbers from their flat inputs, 0 to CARRIER_COUNT_MAX; on the
     * settings page a blank or missing one is the default (1 cheapest, 0 fastest), in a zone
     * blank (the settings page's). A post without these inputs keeps what is saved.
     */
    public function validate_carrier_counts_field($key, $value) {
        $post = $this->get_post_data();
        $field_key = $this->get_field_key($key);
        $zone = $key === 'zone_carrier_counts';
        $posted = false;
        $counts = [];
        foreach (self::CARRIERS as $carrier) {
            foreach (['cheapest' => '1', 'fastest' => '0'] as $kind => $default) {
                $name = $field_key . '_' . $carrier . '_' . $kind;
                $raw = isset($post[$name]) && is_scalar($post[$name]) ? trim((string) wp_unslash($post[$name])) : null;
                $posted = $posted || $raw !== null;
                $counts[$carrier][$kind] = $raw !== null && is_numeric($raw)
                    ? (string) min(self::CARRIER_COUNT_MAX, max(0, (int) $raw))
                    : ($zone ? '' : $default);
            }
        }
        if (!$posted) {
            return $zone ? $this->get_instance_option($key, []) : $this->get_option($key, []);
        }
        return $counts;
    }

    /**
     * The Send all products to Sure As Ship panel (SureAsShip_Catalog_Export). Nothing in it is saved
     * with the settings.
     */
    public function generate_catalog_export_html($key, $data) {
        $label_id = $this->get_field_key($key) . '_label';
        ob_start();
        ?>
        <tr valign="top">
            <th scope="row" class="titledesc"><span id="<?php echo esc_attr($label_id); ?>"><?php echo esc_html((string) ($data['title'] ?? '')); ?></span></th>
            <td class="forminp"><?php echo SureAsShip_Catalog_Export::panel_html($label_id); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in panel_html(). ?></td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /** The panel has no value to save. */
    public function validate_catalog_export_field($key, $value) {
        return '';
    }

    /**
     * The carriers a store or a zone can quote.
     *
     * @return array<string, string>
     */
    private static function carrier_options(): array {
        $names = [];
        foreach (self::CARRIERS as $carrier) {
            $names[$carrier] = match ($carrier) {
                'canadapost' => __('Canada Post', 'sure-as-ship-for-woocommerce'),
                'fedex' => __('FedEx', 'sure-as-ship-for-woocommerce'),
                'ups' => __('UPS', 'sure-as-ship-for-woocommerce'),
                'purolator' => __('Purolator', 'sure-as-ship-for-woocommerce'),
            };
        }
        return $names;
    }

    /**
     * The services a store or zone offers, as checkboxes grouped by carrier, from the hub's
     * service list (GET /services): ticked is offered, unticked is hidden, and what is saved
     * is the list of hidden services (as in 2.0.21, so nothing is carried over). A saved
     * service the list no longer has stays listed, so it can still be ticked again; when the
     * list cannot be loaded, the saved choices are shown with the reason.
     *
     * Checkboxes, not a multiselect: WooCommerce's zone popup never turns a multiselect into
     * its search box, so the popup showed a plain list where a click without Command or Ctrl
     * dropped every earlier choice (Blaine, 2026-11-15). Each carrier has Tick all and Untick
     * all buttons. In a zone, a service hidden on the settings page is shown unticked and
     * locked, with the reason.
     *
     * The page script also greys out, unticked and with the reason, a service a choice above
     * already rules out: its carrier is not quoted, it has no tracking and those are hidden,
     * or (in a zone) it does not go to the zone's regions (Blaine, 2026-11-17). The merchant's
     * own tick is kept and posted while it is greyed out, so it comes back when the choice
     * changes; checkout itself never reads it while the choice rules the service out.
     *
     * WooCommerce also draws these settings whenever it loads a zone's methods: on every
     * checkout quote, and on the order screen when the Book dialog finds the order's zone
     * (see SureAsShip_API::get_services). So only a store manager on a shipping settings
     * screen makes the call; anywhere else the kept list, or the saved choices alone, are
     * drawn, and nobody waits on it.
     */
    public function generate_service_multiselect_html($key, $data) {
        $field_key = $this->get_field_key($key);
        $saved = array_fill_keys(self::service_keys($this->get_option($key, [])), true);
        $in_zone = !empty($data['zone']);
        $store_hidden = $in_zone ? array_fill_keys(self::service_keys($this->settings['hidden_services'] ?? []), true) : [];
        $services = $this->api->get_services(self::on_shipping_settings_screen());
        $note = '';
        if (is_wp_error($services) && $services->get_error_code() === 'not_loaded') {
            $services = [];
        } elseif (is_wp_error($services)) {
            $note = $services->get_error_code() === 'not_configured'
                ? __('Save your API key to see the service list.', 'sure-as-ship-for-woocommerce')
                /* translators: %s: why the service list could not be loaded */
                : sprintf(__('The service list could not be loaded: %s. Your saved choices are kept.', 'sure-as-ship-for-woocommerce'), rtrim($services->get_error_message(), '. '));
            $services = [];
        }

        $lane_words = [
            'domestic' => __('Canada', 'sure-as-ship-for-woocommerce'),
            'us' => __('US', 'sure-as-ship-for-woocommerce'),
            'international' => __('International', 'sure-as-ship-for-woocommerce'),
        ];
        $groups = [];
        $listed = [];
        // What the page script needs to grey out a service a choice above already rules out
        // (Blaine, 2026-11-17): its carrier, whether it is tracked, and where it goes.
        $facts = [];
        foreach ($services as $service) {
            $parts = [];
            foreach ($service['lanes'] as $lane) {
                $parts[] = $lane_words[$lane];
            }
            if (!$service['tracked']) {
                $parts[] = __('no tracking', 'sure-as-ship-for-woocommerce');
            }
            $label = $service['name'] . ($parts !== [] ? ' (' . implode(', ', $parts) . ')' : '');
            $service_key = self::service_key($service['carrier'], $service['service_code']);
            $groups[$service['carrier_name']][$service_key] = $label;
            $listed[$service_key] = true;
            $facts[$service_key] = ['carrier' => $service['carrier'], 'tracked' => $service['tracked'], 'lanes' => $service['lanes']];
        }
        // With the list loaded, a saved service missing from it is one the carriers no longer
        // offer; without the list, every saved choice is shown as it was saved. Only its
        // carrier is known, from its key.
        $unlisted = $listed !== []
            ? __('Not in the current service list', 'sure-as-ship-for-woocommerce')
            : __('Saved choices', 'sure-as-ship-for-woocommerce');
        foreach (array_keys($saved) as $service_key) {
            if (!isset($listed[$service_key])) {
                $groups[$unlisted][$service_key] = $service_key;
                $facts[$service_key] = ['carrier' => strtok((string) $service_key, ':'), 'tracked' => true, 'lanes' => []];
            }
        }

        // The choices above this list that rule a service out: the carriers (in a zone, its
        // own, or the settings page's when it ticks none; none ticked on the settings page is
        // every carrier), "Hide Services With No Tracking" (in a zone, its own or the settings
        // page's), and in a zone, where its regions are. A zone's own carriers replace the
        // settings page's, and this page's list still applies in that zone, so here a carrier
        // any zone quotes itself is never ruled out (the hub's Shopify session, 2026-11-17).
        $store_carriers = array_values(array_map('strval', (array) ($this->settings['carriers'] ?? ['canadapost'])));
        $lock = [
            'carriers-field' => $this->get_field_key($in_zone ? 'zone_carriers' : 'carriers') . '[]',
            'default-carriers' => wp_json_encode($in_zone ? $store_carriers : []),
            'zone-carriers' => wp_json_encode($in_zone ? [] : self::zones_own_carriers()),
            'untracked-id' => $this->get_field_key($in_zone ? 'zone_hide_untracked' : 'hide_untracked'),
            'default-untracked' => $in_zone && ($this->settings['hide_untracked'] ?? 'no') === 'yes' ? '1' : '0',
            'zone-lanes' => wp_json_encode($in_zone ? $this->zone_lanes() : null),
            'carrier-names' => wp_json_encode(self::carrier_options()),
            'lock-words' => wp_json_encode([
                /* translators: %s: carrier name */
                'carrier' => $in_zone ? __('(not offered: %s is not ticked under Carriers in This Zone)', 'sure-as-ship-for-woocommerce') : __("(not offered: %s is not ticked under Enabled Carriers or in any zone's own carriers)", 'sure-as-ship-for-woocommerce'),
                /* translators: %s: carrier name */
                'carrier_store' => __('(not offered: %s is not an enabled carrier on the Sure As Ship settings page)', 'sure-as-ship-for-woocommerce'),
                'lane' => __("(not offered: it doesn't go to this zone's regions)", 'sure-as-ship-for-woocommerce'),
                'untracked' => __('(not offered: it has no tracking number)', 'sure-as-ship-for-woocommerce'),
            ]),
        ];

        $description = trim((string) ($data['description'] ?? '') . ' ' . $note);
        ob_start();
        ?>
        <tr valign="top">
            <th scope="row" class="titledesc"><span id="<?php echo esc_attr($field_key); ?>_legend"><?php echo esc_html((string) $data['title']); ?></span></th>
            <td class="forminp">
                <div class="sureasship-services" role="group" aria-labelledby="<?php echo esc_attr($field_key); ?>_legend" aria-describedby="<?php echo esc_attr($field_key); ?>_description"<?php foreach ($lock as $attr => $value) { echo ' data-' . esc_attr($attr) . '="' . esc_attr((string) $value) . '"'; } ?>>
                    <p class="description" id="<?php echo esc_attr($field_key); ?>_description"><?php echo wp_kses_post($description); ?></p>
                    <?php $n = 0; foreach ($groups as $carrier_name => $options) : $group_id = $field_key . '_group_' . $n++; ?>
                        <fieldset class="sureasship-service-group">
                            <legend id="<?php echo esc_attr($group_id); ?>"><?php echo esc_html((string) $carrier_name); ?></legend>
                            <p class="sureasship-service-group-actions">
                                <?php /* translators: %s: carrier name */ ?>
                                <button type="button" class="button-link sureasship-services-tick" data-tick="1" aria-label="<?php echo esc_attr(sprintf(__('Tick all %s services', 'sure-as-ship-for-woocommerce'), $carrier_name)); ?>"><?php esc_html_e('Tick all', 'sure-as-ship-for-woocommerce'); ?></button>
                                <?php /* translators: %s: carrier name */ ?>
                                <button type="button" class="button-link sureasship-services-tick" data-tick="0" aria-label="<?php echo esc_attr(sprintf(__('Untick all %s services', 'sure-as-ship-for-woocommerce'), $carrier_name)); ?>"><?php esc_html_e('Untick all', 'sure-as-ship-for-woocommerce'); ?></button>
                            </p>
                            <ul class="sureasship-service-list">
                                <?php foreach ($options as $service_key => $label) : $id = $field_key . '_' . sanitize_html_class(str_replace(':', '_', (string) $service_key)); ?>
                                    <li>
                                        <?php if (isset($store_hidden[$service_key])) : ?>
                                            <?php if (isset($saved[$service_key])) : ?>
                                                <input type="hidden" name="<?php echo esc_attr($field_key); ?>_listed[]" value="<?php echo esc_attr((string) $service_key); ?>">
                                            <?php endif; ?>
                                            <label for="<?php echo esc_attr($id); ?>">
                                                <input type="checkbox" id="<?php echo esc_attr($id); ?>" disabled>
                                                <?php echo esc_html($label); ?>
                                                <span class="description"><?php esc_html_e('(hidden on the Sure As Ship settings page)', 'sure-as-ship-for-woocommerce'); ?></span>
                                            </label>
                                        <?php else : ?>
                                            <input type="hidden" name="<?php echo esc_attr($field_key); ?>_listed[]" value="<?php echo esc_attr((string) $service_key); ?>">
                                            <label for="<?php echo esc_attr($id); ?>">
                                                <input type="checkbox" class="sureasship-service-offer" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($field_key); ?>_offered[]" value="<?php echo esc_attr((string) $service_key); ?>" data-carrier="<?php echo esc_attr((string) ($facts[$service_key]['carrier'] ?? '')); ?>" data-tracked="<?php echo !empty($facts[$service_key]['tracked']) ? '1' : '0'; ?>" data-lanes="<?php echo esc_attr(implode(' ', (array) ($facts[$service_key]['lanes'] ?? []))); ?>" <?php checked(!isset($saved[$service_key])); ?>>
                                                <?php echo esc_html($label); ?>
                                                <span class="description sureasship-service-why"></span>
                                            </label>
                                        <?php endif; ?>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        </fieldset>
                    <?php endforeach; ?>
                </div>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /**
     * Every carrier a zone quotes as its own ("Carriers in This Zone"), across the enabled
     * Sure As Ship methods of every zone, "Locations not covered" included. Asked only by the
     * settings page's service list, in the admin.
     *
     * @return list<string>
     */
    private static function zones_own_carriers(): array {
        if (!is_admin() || !class_exists('WC_Shipping_Zones')) {
            return [];
        }
        $zones = WC_Shipping_Zones::get_zones();
        $rest = new WC_Shipping_Zone(0);
        $zones[] = ['shipping_methods' => $rest->get_shipping_methods()];
        $carriers = [];
        foreach ($zones as $zone) {
            foreach ((array) ($zone['shipping_methods'] ?? []) as $method) {
                if ($method instanceof self && $method->is_enabled()) {
                    foreach ((array) $method->get_instance_option('zone_carriers', []) as $code) {
                        $carriers[(string) $code] = true;
                    }
                }
            }
        }
        return array_values(array_intersect(self::CARRIERS, array_keys($carriers)));
    }

    /**
     * Where this method's zone ships, as the service list's lanes from Canada: domestic
     * (Canada), us, international (anywhere else), read from the zone's saved regions. A
     * state counts as its country and a continent as all of its countries. Null means
     * anywhere, so no service is ruled out by region: outside a zone, "Locations not covered
     * by your other zones", a zone of postcodes alone, an origin outside Canada (the lanes
     * are read from Canada), and anyone but a store manager in the admin (WooCommerce also
     * draws these settings on checkout quotes, which need no zone lookup).
     *
     * @return list<string>|null
     */
    private function zone_lanes(): ?array {
        if (!$this->instance_id || !is_admin() || !current_user_can('manage_woocommerce') || !class_exists('WC_Shipping_Zones')) {
            return null;
        }
        $origin = 'CA';
        foreach (self::get_origin_locations() as $location) {
            if (!empty($location['is_default'])) {
                $origin = strtoupper((string) ($location['country'] ?? 'CA'));
            }
        }
        if ($origin !== 'CA') {
            return null;
        }
        $zone = WC_Shipping_Zones::get_zone_by('instance_id', $this->instance_id);
        if (!$zone || !$zone->get_id()) {
            return null;
        }
        $continents = WC()->countries->get_continents();
        $countries = [];
        foreach ($zone->get_zone_locations() as $location) {
            $code = (string) $location->code;
            if ($location->type === 'country') {
                $countries[] = $code;
            } elseif ($location->type === 'state') {
                $countries[] = strtok($code, ':');
            } elseif ($location->type === 'continent') {
                $countries = array_merge($countries, (array) ($continents[$code]['countries'] ?? []));
            }
        }
        if ($countries === []) {
            return null;
        }
        $lanes = [];
        foreach (array_unique($countries) as $country) {
            $lanes[$country === 'CA' ? 'domestic' : ($country === 'US' ? 'us' : 'international')] = true;
        }
        return array_values(array_intersect(['domestic', 'us', 'international'], array_keys($lanes)));
    }

    /**
     * Carriers as checkboxes (store-wide "Enabled Carriers" and a zone's "Carriers in This
     * Zone"), for the same reason as the services: the zone popup draws a multiselect as a
     * plain list. Saved as the list of carrier codes, as the multiselect was.
     */
    public function generate_carrier_checkboxes_html($key, $data) {
        $field_key = $this->get_field_key($key);
        $saved = array_map('strval', (array) $this->get_option($key, []));
        $description = (string) ($data['description'] ?? '');
        ob_start();
        ?>
        <tr valign="top">
            <th scope="row" class="titledesc"><span id="<?php echo esc_attr($field_key); ?>_legend"><?php echo esc_html((string) $data['title']); ?></span></th>
            <td class="forminp">
                <fieldset class="sureasship-carriers" aria-labelledby="<?php echo esc_attr($field_key); ?>_legend"<?php if ($description !== '') : ?> aria-describedby="<?php echo esc_attr($field_key); ?>_description"<?php endif; ?>>
                    <?php foreach (self::carrier_options() as $code => $name) : $id = $field_key . '_' . $code; ?>
                        <label for="<?php echo esc_attr($id); ?>">
                            <input type="checkbox" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($field_key); ?>[]" value="<?php echo esc_attr($code); ?>" <?php checked(in_array($code, $saved, true)); ?>>
                            <?php echo esc_html($name); ?>
                        </label><br>
                    <?php endforeach; ?>
                    <?php if ($description !== '') : ?>
                        <p class="description" id="<?php echo esc_attr($field_key); ?>_description"><?php echo wp_kses_post($description); ?></p>
                    <?php endif; ?>
                    <?php if (!empty($data['keep_unless_shown'])) : ?>
                        <input type="hidden" name="<?php echo esc_attr($field_key); ?>_shown" value="1">
                    <?php endif; ?>
                </fieldset>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /**
     * The ticked carriers, known codes only. A field that keeps its carriers unless shown
     * (Carriers for Pickup) keeps what is saved when the page sent did not have its boxes,
     * as a page drawn before the update would not.
     */
    public function validate_carrier_checkboxes_field($key, $value) {
        if (!empty($this->get_form_fields()[$key]['keep_unless_shown'])) {
            $post = $this->get_post_data();
            if (empty($post[$this->get_field_key($key) . '_shown'])) {
                $kept = $this->get_option($key, []);
                $value = is_array($kept) ? $kept : [];
            }
        }
        $codes = is_array($value) ? array_map(static fn($v) => sanitize_key((string) $v), $value) : [];
        return array_values(array_intersect(self::CARRIERS, $codes));
    }

    /**
     * What a zone takes from the settings page, said at the top of the zone's settings: the
     * carriers, and what is hidden. Read from the saved settings alone, as WooCommerce draws
     * this on every checkout quote.
     */
    public function generate_zone_inherits_html($key, $data) {
        $settings = is_array($this->settings) ? $this->settings : [];
        $names = self::carrier_options();
        $carriers = array_values(array_intersect_key($names, array_flip(array_map('strval', (array) ($settings['carriers'] ?? ['canadapost'])))));
        $parts = [
            $carriers !== []
                /* translators: %s: list of carrier names */
                ? sprintf(__('carriers %s', 'sure-as-ship-for-woocommerce'), implode(', ', $carriers))
                : __('every carrier on your account', 'sure-as-ship-for-woocommerce'),
        ];
        if (($settings['hide_untracked'] ?? 'no') === 'yes') {
            $parts[] = __('services with no tracking hidden', 'sure-as-ship-for-woocommerce');
        }
        $hidden = count(self::service_keys($settings['hidden_services'] ?? []));
        if ($hidden > 0) {
            /* translators: %d: number of services hidden on the settings page */
            $parts[] = sprintf(_n('%d service hidden', '%d services hidden', $hidden, 'sure-as-ship-for-woocommerce'), $hidden);
        }
        /* translators: %s: the settings page's choice and maximum, e.g. "a range of carriers, at most 4" */
        $parts[] = sprintf(__('options: %s', 'sure-as-ship-for-woocommerce'), self::describe_rate_choice(self::rate_choice_from($settings), true, self::saved_carriers($settings)));
        if (($settings['hide_slower'] ?? 'no') === 'yes') {
            $parts[] = __('slower options hidden', 'sure-as-ship-for-woocommerce');
        }
        $settings_url = admin_url('admin.php?page=wc-settings&tab=shipping&section=sureasship');
        $text = sprintf(
            /* translators: 1: URL of the settings page, 2: what the settings page sets, e.g. "carriers Canada Post, UPS; 2 services hidden" */
            __('This zone uses the <a href="%1$s">Sure As Ship settings page</a>: %2$s. Below, it can use its own carriers, hide more services and choose its own options. Leave them as they are to use the settings page alone.', 'sure-as-ship-for-woocommerce'),
            esc_url($settings_url),
            esc_html(implode('; ', $parts))
        );
        return '<tr valign="top"><td colspan="2" class="forminp sureasship-zone-inherits"><p>' . wp_kses_post($text) . '</p></td></tr>';
    }

    /** The line has no value to save. */
    public function validate_zone_inherits_field($key, $value) {
        return '';
    }

    /**
     * On the settings page, which zones have choices of their own, each linked to its zone,
     * so a merchant sees where the defaults are not the whole story.
     */
    public function generate_zone_overview_html($key, $data) {
        $lines = [];
        $zones = WC_Shipping_Zones::get_zones();
        $rest = new WC_Shipping_Zone(0);
        $zones[] = ['id' => 0, 'zone_name' => $rest->get_zone_name(), 'shipping_methods' => $rest->get_shipping_methods()];
        foreach ($zones as $zone) {
            $zone_id = (int) ($zone['id'] ?? $zone['zone_id'] ?? 0);
            foreach ((array) ($zone['shipping_methods'] ?? []) as $method) {
                if (!$method instanceof self || !$method->is_enabled()) {
                    continue;
                }
                $parts = [];
                $carriers = array_values(array_intersect_key(self::carrier_options(), array_flip(array_map('strval', (array) $method->get_instance_option('zone_carriers', [])))));
                if ($carriers !== []) {
                    /* translators: %s: list of carrier names */
                    $parts[] = sprintf(__('its own carriers: %s', 'sure-as-ship-for-woocommerce'), implode(', ', $carriers));
                }
                if ($method->get_instance_option('zone_hide_untracked', 'no') === 'yes') {
                    $parts[] = __('services with no tracking hidden', 'sure-as-ship-for-woocommerce');
                }
                $hidden = count(self::service_keys($method->get_instance_option('zone_hidden_services', [])));
                if ($hidden > 0) {
                    /* translators: %d: number of services the zone hides */
                    $parts[] = sprintf(_n('%d more service hidden', '%d more services hidden', $hidden, 'sure-as-ship-for-woocommerce'), $hidden);
                }
                $in_effect = $method->rate_choice_in_effect();
                if ((string) $method->get_instance_option('zone_rate_choice', '') !== '' || is_numeric($method->get_instance_option('zone_max_rates', ''))
                    || ($in_effect['choice'] === self::RATE_CHOICE_PER_CARRIER && $method->zone_sets_counts())) {
                    /* translators: %s: the zone's choice and maximum, e.g. "one per carrier, at most 3" */
                    $parts[] = sprintf(__('its own options: %s', 'sure-as-ship-for-woocommerce'), self::describe_rate_choice($in_effect, true, $method->get_enabled_carriers()));
                }
                if ($method->get_instance_option('zone_hide_slower', 'no') === 'yes') {
                    $parts[] = __('slower options hidden', 'sure-as-ship-for-woocommerce');
                }
                if ($parts !== []) {
                    $url = admin_url('admin.php?page=wc-settings&tab=shipping&zone_id=' . $zone_id);
                    $lines[] = '<li><a href="' . esc_url($url) . '">' . esc_html((string) ($zone['zone_name'] ?? '')) . '</a>: ' . esc_html(implode('; ', $parts)) . '</li>';
                }
            }
        }
        $intro = $lines === []
            ? esc_html__('No shipping zone has its own carriers, hidden services or options, so these apply everywhere.', 'sure-as-ship-for-woocommerce')
            : esc_html__('These zones have their own choices as well:', 'sure-as-ship-for-woocommerce');
        return '<tr valign="top"><th scope="row" class="titledesc">' . esc_html((string) ($data['title'] ?? '')) . '</th><td class="forminp sureasship-zone-overview"><p>' . $intro . '</p>' . ($lines !== [] ? '<ul>' . implode('', $lines) . '</ul>' : '') . '</td></tr>';
    }

    /** The overview has no value to save. */
    public function validate_zone_overview_field($key, $value) {
        return '';
    }

    /**
     * Whether a store manager is looking at WooCommerce's shipping settings: the Sure As
     * Ship page, a zone's methods, or a zone method's settings being saved (WooCommerce
     * draws them again in its answer).
     */
    private static function on_shipping_settings_screen(): bool {
        if (!is_admin() || !current_user_can('manage_woocommerce')) {
            return false;
        }
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read only, to decide whether to load a list.
        if (wp_doing_ajax()) {
            return isset($_REQUEST['action']) && sanitize_key(wp_unslash($_REQUEST['action'])) === 'woocommerce_shipping_zone_methods_save_settings';
        }
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        return $page === 'wc-settings' && $tab === 'shipping';
    }

    /**
     * Saved as the list of hidden service keys: every service drawn (the "_listed" inputs)
     * that was not ticked. A post without the drawn list (a 2.0.21 form, or a script) is a
     * list of hidden keys, as before.
     */
    public function validate_service_multiselect_field($key, $value) {
        $post = $this->get_post_data();
        $field_key = $this->get_field_key($key);
        if (isset($post[$field_key . '_listed'])) {
            $listed = self::service_keys(wc_clean(wp_unslash((array) $post[$field_key . '_listed'])));
            $offered = self::service_keys(wc_clean(wp_unslash((array) ($post[$field_key . '_offered'] ?? []))));
            return array_values(array_unique(array_diff($listed, $offered)));
        }
        return is_array($value) ? self::service_keys(wc_clean(wp_unslash($value))) : [];
    }

    /**
     * How a hidden service is saved: the carrier, lowercase, and the service code as
     * the API sends them ("canadapost:INT.SP.AIR"). The code, never the name: FedEx
     * names one service differently on each lane.
     */
    public static function service_key(string $carrier, string $service_code): string {
        return strtolower(trim($carrier)) . ':' . trim($service_code);
    }

    /**
     * A saved list of service keys, cleaned. Anything else (an empty setting is '') is none.
     *
     * @param mixed $value
     * @return string[]
     */
    private static function service_keys($value): array {
        if (!is_array($value)) {
            return [];
        }
        return array_values(array_filter(array_map(static fn($v) => trim((string) $v), $value), static fn($v) => $v !== ''));
    }

    /**
     * Whether the merchant has hidden this rate's service: it has no tracking number and
     * services with none are hidden, or its service is on a hidden list.
     *
     * @param array<string, mixed> $rate A rate with courier_code, service_code and tracked
     * @param array<string, true> $hidden Service keys (service_key) that are hidden
     */
    public static function is_hidden_service(array $rate, bool $hide_untracked, array $hidden): bool {
        if ($hide_untracked && ($rate['tracked'] ?? true) === false) {
            return true;
        }
        return isset($hidden[self::service_key((string) ($rate['courier_code'] ?? ''), (string) ($rate['service_code'] ?? ''))]);
    }

    /**
     * What this method hides: the store-wide settings, plus this zone's own when the
     * method is in a zone. A zone only ever adds to what is hidden store-wide.
     *
     * @return array{untracked: bool, services: array<string, true>}
     */
    private function get_service_filter(): array {
        $untracked = $this->get_option('hide_untracked', 'no') === 'yes';
        $hidden = self::service_keys($this->get_option('hidden_services', []));
        if ($this->instance_id) {
            $untracked = $untracked || $this->get_instance_option('zone_hide_untracked', 'no') === 'yes';
            $hidden = array_merge($hidden, self::service_keys($this->get_instance_option('zone_hidden_services', [])));
        }
        return ['untracked' => $untracked, 'services' => array_fill_keys($hidden, true)];
    }

    /**
     * Whether checkout through this method would leave this rate out (the order screen
     * asks, so auto-book never books a service the merchant hid).
     *
     * @param array<string, mixed> $rate A rate with courier_code, service_code and tracked
     */
    public function hides_service(array $rate): bool {
        $filter = $this->get_service_filter();
        return self::is_hidden_service($rate, $filter['untracked'], $filter['services']);
    }

    /**
     * The Sure As Ship method in the shipping zone that serves this address, or null when
     * that zone offers none.
     *
     * @param array{country: string, state: string, postcode: string, city?: string} $destination
     */
    public static function for_destination(array $destination): ?self {
        if (!class_exists('WC_Shipping_Zones')) {
            return null;
        }
        $zone = WC_Shipping_Zones::get_zone_matching_package(['destination' => $destination]);
        foreach ($zone->get_shipping_methods(true) as $method) {
            if ($method instanceof self) {
                return $method;
            }
        }
        return null;
    }

    /**
     * Validate the API key: trimmed, and rejected with a visible error when it is not
     * a Sure As Ship key (a bad key otherwise just makes the method vanish at checkout).
     */
    public function validate_api_key_field($key, $value) {
        $value = trim(sanitize_text_field(wp_unslash((string) $value)));
        if ($value !== '' && !SureAsShip_API::is_valid_key_format($value)) {
            WC_Admin_Settings::add_error(__('Sure As Ship: that API key is not valid. Keys start with sas_live_ or sas_test_ followed by 32 characters. The previous key was kept.', 'sure-as-ship-for-woocommerce'));
            return (string) $this->get_option('api_key', '');
        }
        return $value;
    }

    /**
     * Save the settings, then refuse a pickup window that closes before it opens.
     *
     * Carriers reject such a pickup, so every booking from the store failed with
     * "Pickup ready_time must be earlier than close_time" (2026-09-13 QA) while the
     * page had said "Your settings have been saved." Pickup is switched off so
     * bookings keep working, and the merchant is told why.
     */
    public function process_admin_options() {
        $before = empty($this->instance_id) ? get_option($this->get_option_key(), []) : null;
        $saved = parent::process_admin_options();
        if (empty($this->instance_id)) {
            $this->switch_off_backwards_pickup_window();
            SureAsShip_Box_Check::after_settings_save(is_array($before) ? $before : [], (array) get_option($this->get_option_key(), []));
        }
        return $saved;
    }

    /**
     * Turn carrier pickup off (no carrier ticked) when its close time is not after its ready time.
     */
    private function switch_off_backwards_pickup_window(): void {
        $key = $this->get_option_key();
        $settings = get_option($key, []);
        if (!is_array($settings) || self::pickup_carriers_from($settings) === []) {
            return;
        }
        $ready = (string) ($settings['pickup_ready_time'] ?? '09:00');
        $close = (string) ($settings['pickup_close_time'] ?? '17:00');
        if (strcmp($close, $ready) > 0) {
            return;
        }
        $settings['pickup_carriers'] = [];
        unset($settings['pickup_enabled']);
        update_option($key, $settings, true);
        $this->settings = $settings;
        WC_Admin_Settings::add_error(__('Sure As Ship: the pickup close time must be later than the ready time. Carrier pickup was switched off so bookings keep working. Set a valid window, then tick the Carriers for Pickup again.', 'sure-as-ship-for-woocommerce'));
    }

    /**
     * Pickup times must be HH:MM.
     */
    public function validate_time_field($key, $value) {
        $value = sanitize_text_field(wp_unslash((string) $value));
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value)) {
            return (string) ($this->form_fields[$key]['default'] ?? '');
        }
        return $value;
    }

    /**
     * Render a native time input.
     */
    public function generate_time_html($key, $data) {
        $data['type'] = 'time';
        return $this->generate_text_html($key, $data);
    }

    /**
     * Default dimensions must be three positive numbers.
     */
    public function validate_default_dimensions_field($key, $value) {
        $value = strtolower(str_replace(' ', '', sanitize_text_field(wp_unslash((string) $value))));
        $parts = explode('x', $value);
        if (count($parts) !== 3 || min(array_map('floatval', $parts)) <= 0) {
            WC_Admin_Settings::add_error(__('Sure As Ship: default dimensions must look like 12x8x6 (inches). They were reset to 12x8x6.', 'sure-as-ship-for-woocommerce'));
            return '12x8x6';
        }
        return implode('x', array_map(static fn($p) => (string) (float) $p, $parts));
    }

    /**
     * Generate button HTML
     */
    public function generate_button_html($key, $data) {
        $field_key = $this->get_field_key($key);
        $defaults = [
            'class' => 'button-secondary',
            'title' => '',
            'description' => '',
        ];
        $data = wp_parse_args($data, $defaults);

        ob_start();
        ?>
        <tr valign="top">
            <th scope="row" class="titledesc">
                <label for="<?php echo esc_attr($field_key); ?>"><?php echo wp_kses_post($data['title']); ?></label>
            </th>
            <td class="forminp">
                <button type="button" class="<?php echo esc_attr($data['class']); ?>" id="<?php echo esc_attr($field_key); ?>">
                    <?php echo esc_html($data['title']); ?>
                </button>
                <p class="description"><?php echo wp_kses_post($data['description']); ?></p>
                <span class="sureasship-connection-result" role="status" aria-live="polite"></span>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /**
     * Generate box sizes HTML
     */
    public function generate_box_sizes_html($key, $data) {
        $settings = get_option('woocommerce_sureasship_settings', []);
        // Only the merchant's own boxes. Built-in carrier sizes are never saved as
        // "configured" just by visiting the page.
        $boxes = is_array($settings['boxes'] ?? null) ? array_values($settings['boxes']) : [];

        $dim_unit = SureAsShip_Box_Packer::get_dimension_unit();
        $weight_unit = SureAsShip_Box_Packer::get_weight_unit();

        ob_start();
        ?>
        <tr valign="top">
            <th scope="row" class="titledesc">
                <?php echo wp_kses_post($data['title']); ?>
            </th>
            <td class="forminp sureasship-box-sizes-field">
                <div class="sureasship-boxes-wrapper">
                    <input type="hidden" name="woocommerce_sureasship_boxes_present" value="1" />
                    <table class="sureasship-boxes-table widefat">
                        <thead>
                            <tr>
                                <th class="check-column"><input type="checkbox" class="sureasship-check-all" aria-label="<?php esc_attr_e('Use all boxes', 'sure-as-ship-for-woocommerce'); ?>" /></th>
                                <th><?php esc_html_e('Name', 'sure-as-ship-for-woocommerce'); ?></th>
                                <?php /* translators: %s: store dimension unit, e.g. cm */ ?>
                                <th><?php echo esc_html(sprintf(__('Length (%s)', 'sure-as-ship-for-woocommerce'), $dim_unit)); ?></th>
                                <?php /* translators: %s: store dimension unit, e.g. cm */ ?>
                                <th><?php echo esc_html(sprintf(__('Width (%s)', 'sure-as-ship-for-woocommerce'), $dim_unit)); ?></th>
                                <?php /* translators: %s: store dimension unit, e.g. cm */ ?>
                                <th><?php echo esc_html(sprintf(__('Height (%s)', 'sure-as-ship-for-woocommerce'), $dim_unit)); ?></th>
                                <?php /* translators: %s: store weight unit, e.g. kg */ ?>
                                <th><?php echo esc_html(sprintf(__('Max Weight (%s)', 'sure-as-ship-for-woocommerce'), $weight_unit)); ?></th>
                                <?php /* translators: %s: store weight unit, e.g. kg */ ?>
                                <th><?php echo esc_html(sprintf(__('Empty Weight (%s)', 'sure-as-ship-for-woocommerce'), $weight_unit)); ?></th>
                                <th class="actions"><?php esc_html_e('Actions', 'sure-as-ship-for-woocommerce'); ?></th>
                            </tr>
                        </thead>
                        <tbody id="sureasship-boxes-list">
                            <?php foreach ($boxes as $index => $box): ?>
                                <?php $this->render_box_row((int) $index, (array) $box); ?>
                            <?php endforeach; ?>
                        </tbody>
                    </table>

                    <div class="sureasship-boxes-actions">
                        <button type="button" class="button sureasship-add-box">
                            <?php esc_html_e('+ Add Custom Box', 'sure-as-ship-for-woocommerce'); ?>
                        </button>
                        <button type="button" class="button sureasship-reset-boxes">
                            <?php esc_html_e('Add carrier box sizes', 'sure-as-ship-for-woocommerce'); ?>
                        </button>
                    </div>

                    <p class="description">
                        <?php echo wp_kses_post($data['description']); ?>
                    </p>
                    <p class="description">
                        <?php esc_html_e('Max Weight is the most a packed box may weigh, the box included. Leave it blank for no limit. Empty Weight is what the empty box weighs with its tape and packing material: it is added to every parcel packed in this box. Your product weights stay as they are for customs.', 'sure-as-ship-for-woocommerce'); ?>
                    </p>
                    <?php echo SureAsShip_Box_Check::panel_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in panel_html(). ?>
                </div>

                <!-- Hidden template for new box row -->
                <script type="text/template" id="sureasship-box-row-template">
                    <?php $this->render_box_row('{{INDEX}}', [
                        'id' => '',
                        'name' => '',
                        'length' => '',
                        'width' => '',
                        'height' => '',
                        'max_weight' => '',
                        'empty_weight' => '',
                        'enabled' => true,
                    ]); ?>
                </script>

                <!-- Carrier box sizes offered by "Add carrier box sizes" -->
                <script type="application/json" id="sureasship-default-boxes">
                    <?php echo wp_json_encode($this->get_default_boxes_for_display()); ?>
                </script>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /**
     * Render a single box row
     *
     * @param int|string $index Row index, or the "{{INDEX}}" template placeholder.
     * @param array $box Box stored in inches/pounds.
     */
    private function render_box_row($index, array $box) {
        $is_template = ($index === '{{INDEX}}');

        // Convert stored inches/lbs to display units. A weight of 0 is shown blank: no
        // limit for Max Weight, nothing added for Empty Weight.
        $display_weight = static function ($pounds) {
            $pounds = (float) $pounds;
            return $pounds > 0 ? round(SureAsShip_Box_Packer::from_pounds($pounds), 2) : '';
        };
        if (!$is_template && !empty($box['length'])) {
            $length = round(SureAsShip_Box_Packer::from_inches((float)$box['length']), 2);
            $width = round(SureAsShip_Box_Packer::from_inches((float)($box['width'] ?? 0)), 2);
            $height = round(SureAsShip_Box_Packer::from_inches((float)($box['height'] ?? 0)), 2);
            $max_weight = $display_weight($box['max_weight'] ?? 0);
            $empty_weight = $display_weight($box['empty_weight'] ?? 0);
        } else {
            $length = $box['length'] ?? '';
            $width = $box['width'] ?? '';
            $height = $box['height'] ?? '';
            $max_weight = $box['max_weight'] ?? '';
            $empty_weight = $box['empty_weight'] ?? '';
        }

        $enabled = isset($box['enabled']) ? (bool)$box['enabled'] : true;
        $name_prefix = 'woocommerce_sureasship_boxes[' . $index . ']';
        $number_fields = [
            'length' => [$length, __('Length', 'sure-as-ship-for-woocommerce')],
            'width' => [$width, __('Width', 'sure-as-ship-for-woocommerce')],
            'height' => [$height, __('Height', 'sure-as-ship-for-woocommerce')],
            'max_weight' => [$max_weight, __('Max weight, box included (blank for no limit)', 'sure-as-ship-for-woocommerce')],
            'empty_weight' => [$empty_weight, __('Empty weight, with packing material', 'sure-as-ship-for-woocommerce')],
        ];
        ?>
        <tr class="sureasship-box-row" data-index="<?php echo esc_attr((string) $index); ?>">
            <td class="check-column">
                <input type="checkbox"
                       name="<?php echo esc_attr($name_prefix . '[enabled]'); ?>"
                       value="1"
                       aria-label="<?php esc_attr_e('Use this box', 'sure-as-ship-for-woocommerce'); ?>"
                       <?php checked($enabled); ?> />
            </td>
            <td>
                <input type="text"
                       name="<?php echo esc_attr($name_prefix . '[name]'); ?>"
                       value="<?php echo esc_attr($box['name'] ?? ''); ?>"
                       placeholder="<?php esc_attr_e('Box name', 'sure-as-ship-for-woocommerce'); ?>"
                       aria-label="<?php esc_attr_e('Box name', 'sure-as-ship-for-woocommerce'); ?>"
                       class="regular-text" />
                <input type="hidden"
                       name="<?php echo esc_attr($name_prefix . '[id]'); ?>"
                       value="<?php echo esc_attr($box['id'] ?? ''); ?>" />
            </td>
            <?php foreach ($number_fields as $field => [$field_value, $field_label]): ?>
                <td>
                    <input type="number"
                           name="<?php echo esc_attr($name_prefix . '[' . $field . ']'); ?>"
                           value="<?php echo esc_attr((string) $field_value); ?>"
                           step="0.01"
                           min="0"
                           aria-label="<?php echo esc_attr($field_label); ?>"
                           class="small-text" />
                </td>
            <?php endforeach; ?>
            <td class="actions">
                <button type="button" class="button-link sureasship-delete-box" aria-label="<?php esc_attr_e('Delete box', 'sure-as-ship-for-woocommerce'); ?>">
                    <span class="dashicons dashicons-trash" aria-hidden="true"></span>
                </button>
            </td>
        </tr>
        <?php
    }

    /**
     * Get default boxes converted for display in current units
     */
    private function get_default_boxes_for_display(): array {
        $boxes = SureAsShip_Box_Packer::get_default_boxes();
        $display_boxes = [];

        foreach ($boxes as $box) {
            $display_boxes[] = [
                'id' => $box['id'],
                'name' => $box['name'],
                'length' => round(SureAsShip_Box_Packer::from_inches((float)$box['length']), 2),
                'width' => round(SureAsShip_Box_Packer::from_inches((float)$box['width']), 2),
                'height' => round(SureAsShip_Box_Packer::from_inches((float)$box['height']), 2),
                'max_weight' => round(SureAsShip_Box_Packer::from_pounds((float)$box['max_weight']), 2),
                // The carriers' boxes say what they hold, not what the empty box weighs.
                'empty_weight' => '',
            ];
        }

        return $display_boxes;
    }

    /**
     * Boxes as saving the settings page again keeps them: each size and weight shown in the
     * store's units to 2 decimals, as the page shows it, and kept in inches and pounds to 4
     * (2.0.26's upgrade of boxes kept to 2 decimals). Ids, names and ticks are kept as they are.
     *
     * @param array<int|string, mixed> $boxes
     * @return array<int, array<string, mixed>>
     */
    public static function boxes_as_resaved(array $boxes): array {
        $out = [];
        foreach ($boxes as $box) {
            if (!is_array($box)) {
                continue;
            }
            foreach (['length', 'width', 'height'] as $key) {
                $box[$key] = round(SureAsShip_Box_Packer::to_inches(round(SureAsShip_Box_Packer::from_inches((float) ($box[$key] ?? 0)), 2)), 4);
            }
            foreach (['max_weight', 'empty_weight'] as $key) {
                $pounds = (float) ($box[$key] ?? 0);
                $box[$key] = $pounds > 0 ? round(SureAsShip_Box_Packer::to_pounds(round(SureAsShip_Box_Packer::from_pounds($pounds), 2)), 4) : 0.0;
            }
            $out[] = $box;
        }
        return $out;
    }

    /**
     * Validate box sizes field.
     *
     * WooCommerce has already verified the settings-page nonce before calling this.
     */
    public function validate_box_sizes_field($key, $value) {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the settings nonce before saving.
        $settings = get_option('woocommerce_sureasship_settings', []);

        // The box table was not part of this form post: keep what is stored rather
        // than inventing a list.
        if (empty($_POST['woocommerce_sureasship_boxes_present'])) {
            return is_array($settings['boxes'] ?? null) ? $settings['boxes'] : [];
        }

        $boxes_raw = isset($_POST['woocommerce_sureasship_boxes']) && is_array($_POST['woocommerce_sureasship_boxes'])
            ? wp_unslash($_POST['woocommerce_sureasship_boxes']) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each field is sanitized below.
            : [];
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        $boxes = [];
        $ids = [];
        foreach ($boxes_raw as $box) {
            if (!is_array($box)) {
                continue;
            }
            $length = SureAsShip_Box_Packer::to_inches((float) ($box['length'] ?? 0));
            $width = SureAsShip_Box_Packer::to_inches((float) ($box['width'] ?? 0));
            $height = SureAsShip_Box_Packer::to_inches((float) ($box['height'] ?? 0));
            // Blank = 0: no limit for Max Weight (box included), nothing added for Empty Weight.
            $max_weight = SureAsShip_Box_Packer::to_pounds((float) ($box['max_weight'] ?? 0));
            $empty_weight = SureAsShip_Box_Packer::to_pounds((float) ($box['empty_weight'] ?? 0));

            // A box without all three dimensions cannot be packed into.
            if ($length <= 0 || $width <= 0 || $height <= 0) {
                continue;
            }

            // Every box keeps an id no other box has: Sure As Ship names the box a parcel was
            // packed in by it. New rows used to take "custom_" plus their position, so deleting
            // a box and adding another gave two boxes the same id.
            $id = sanitize_key((string) ($box['id'] ?? ''));
            while ($id === '' || isset($ids[$id])) {
                $id = 'custom_' . strtolower(wp_generate_password(8, false, false));
            }
            $ids[$id] = true;
            $name = sanitize_text_field((string) ($box['name'] ?? ''));

            // A box whose empty weight reaches its max weight holds nothing (as the Shopify
            // app's settings refuse it).
            if ($max_weight > 0 && $empty_weight >= $max_weight) {
                WC_Admin_Settings::add_error(sprintf(
                    /* translators: %s: box name */
                    __('Sure As Ship: the Empty Weight of "%s" must be less than its Max Weight, which includes the box, so its Empty Weight was not saved. Enter both again.', 'sure-as-ship-for-woocommerce'),
                    $name !== '' ? $name : __('a box', 'sure-as-ship-for-woocommerce')
                ));
                $empty_weight = 0.0;
            }

            // Kept to 4 decimals so the page shows back exactly what was typed in the store's
            // units; build_packing_config() sends them rounded as products are.
            $boxes[] = [
                'id' => $id,
                'name' => $name,
                'length' => round($length, 4),
                'width' => round($width, 4),
                'height' => round($height, 4),
                'max_weight' => round(max(0, $max_weight), 4),
                'empty_weight' => round(max(0, $empty_weight), 4),
                'enabled' => !empty($box['enabled']),
            ];
        }

        return $boxes;
    }

    /**
     * Generate origin locations HTML
     */
    public function generate_origin_locations_html($key, $data) {
        $locations = self::get_origin_locations();

        ob_start();
        ?>
        <tr valign="top">
            <th scope="row" class="titledesc">
                <?php echo wp_kses_post($data['title']); ?>
            </th>
            <td class="forminp sureasship-origin-locations-field">
                <div class="sureasship-origins-wrapper">
                    <input type="hidden" name="sureasship_origins_present" value="1" />
                    <div id="sureasship-origins-list" class="sureasship-origins-list">
                        <?php foreach (array_values($locations) as $index => $location): ?>
                            <?php $this->render_origin_location_card($index, $location); ?>
                        <?php endforeach; ?>
                    </div>

                    <div class="sureasship-origins-actions">
                        <button type="button" class="button sureasship-add-origin">
                            <?php esc_html_e('+ Add Location', 'sure-as-ship-for-woocommerce'); ?>
                        </button>
                    </div>

                    <p class="description">
                        <?php echo wp_kses_post($data['description']); ?>
                    </p>
                </div>

                <!-- Hidden template for new location card -->
                <script type="text/template" id="sureasship-origin-template">
                    <?php $this->render_origin_location_card('{{INDEX}}', [
                        'id' => '',
                        'name' => '',
                        'company' => '',
                        'address1' => '',
                        'address2' => '',
                        'city' => '',
                        'province' => '',
                        'postal' => '',
                        'country' => 'CA',
                        'phone' => '',
                        // A new location starts residential: a wrong "business" answer
                        // under-quotes the carrier's residential pickup surcharge.
                        'residential' => true,
                        'is_default' => false,
                    ]); ?>
                </script>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /**
     * Render a single origin location card
     *
     * @param int|string $index Card index, or the "{{INDEX}}" template placeholder.
     * @param array $location Stored location.
     */
    private function render_origin_location_card($index, array $location) {
        $is_template = ($index === '{{INDEX}}');
        $is_default = !$is_template && !empty($location['is_default']);
        $location_name = ($location['name'] ?? '') ?: (($location['company'] ?? '') ?: __('Location', 'sure-as-ship-for-woocommerce'));
        $prefix = 'sureasship_origins[' . $index . ']';
        $id_prefix = 'sureasship_origin_' . $index . '_';

        $countries = WC()->countries ? WC()->countries->get_countries() : ['CA' => 'Canada', 'US' => 'United States (US)'];
        $text_fields = [
            'name' => [__('Location Name', 'sure-as-ship-for-woocommerce'), __('e.g., Main Warehouse', 'sure-as-ship-for-woocommerce')],
            'company' => [__('Company', 'sure-as-ship-for-woocommerce'), ''],
            'address1' => [__('Address Line 1', 'sure-as-ship-for-woocommerce'), ''],
            'address2' => [__('Address Line 2', 'sure-as-ship-for-woocommerce'), ''],
            'city' => [__('City', 'sure-as-ship-for-woocommerce'), ''],
            'province' => [__('Province / State', 'sure-as-ship-for-woocommerce'), __('e.g., ON', 'sure-as-ship-for-woocommerce')],
            'postal' => [__('Postal / ZIP Code', 'sure-as-ship-for-woocommerce'), ''],
            'phone' => [__('Phone', 'sure-as-ship-for-woocommerce'), ''],
        ];
        ?>
        <div class="sureasship-origin-card <?php echo $is_default ? 'is-default' : ''; ?>" data-index="<?php echo esc_attr((string) $index); ?>">
            <div class="sureasship-origin-header">
                <span class="sureasship-origin-title">
                    <?php if ($is_default): ?>
                        <span class="sureasship-default-badge"><?php esc_html_e('Default', 'sure-as-ship-for-woocommerce'); ?></span>
                    <?php endif; ?>
                    <span class="sureasship-origin-name"><?php echo esc_html($location_name); ?></span>
                </span>
                <span class="sureasship-origin-actions">
                    <button type="button" class="button-link sureasship-toggle-origin" aria-expanded="<?php echo $is_template ? 'true' : 'false'; ?>" aria-label="<?php esc_attr_e('Show or hide location details', 'sure-as-ship-for-woocommerce'); ?>">
                        <span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
                    </button>
                    <?php if (!$is_default): ?>
                        <button type="button" class="button-link sureasship-delete-origin" aria-label="<?php esc_attr_e('Delete location', 'sure-as-ship-for-woocommerce'); ?>">
                            <span class="dashicons dashicons-trash" aria-hidden="true"></span>
                        </button>
                    <?php endif; ?>
                </span>
            </div>
            <div class="sureasship-origin-body<?php echo $is_template ? '' : ' sureasship-hidden'; ?>">
                <input type="hidden" name="<?php echo esc_attr($prefix . '[id]'); ?>"
                       value="<?php echo esc_attr((string) ($location['id'] ?? '')); ?>" />
                <input type="hidden" name="<?php echo esc_attr($prefix . '[is_default]'); ?>"
                       value="<?php echo $is_default ? '1' : '0'; ?>" />

                <?php foreach ($text_fields as $field => [$label, $placeholder]): ?>
                    <p class="form-field">
                        <label for="<?php echo esc_attr($id_prefix . $field); ?>"><?php echo esc_html($label); ?></label>
                        <input type="text" id="<?php echo esc_attr($id_prefix . $field); ?>"
                               name="<?php echo esc_attr($prefix . '[' . $field . ']'); ?>"
                               value="<?php echo esc_attr((string) ($location[$field] ?? '')); ?>"
                               placeholder="<?php echo esc_attr($placeholder); ?>"
                               class="<?php echo $field === 'name' ? 'sureasship-origin-name-input' : ''; ?>" />
                    </p>
                <?php endforeach; ?>
                <p class="form-field">
                    <label for="<?php echo esc_attr($id_prefix . 'country'); ?>"><?php esc_html_e('Country', 'sure-as-ship-for-woocommerce'); ?></label>
                    <select id="<?php echo esc_attr($id_prefix . 'country'); ?>" name="<?php echo esc_attr($prefix . '[country]'); ?>">
                        <?php foreach ($countries as $code => $name): ?>
                            <option value="<?php echo esc_attr($code); ?>" <?php selected(($location['country'] ?? '') ?: 'CA', $code); ?>>
                                <?php echo esc_html($name); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </p>
                <p class="form-field">
                    <label>
                        <input type="checkbox" name="<?php echo esc_attr($prefix . '[residential]'); ?>" value="1"
                               <?php checked(!empty($location['residential'])); ?> />
                        <?php esc_html_e('Residential ship-from address', 'sure-as-ship-for-woocommerce'); ?>
                    </label>
                    <span class="description"><?php esc_html_e('Check if this location is a home/residence. Carriers add a residential pickup surcharge.', 'sure-as-ship-for-woocommerce'); ?></span>
                </p>

                <?php if (!$is_default): ?>
                    <p class="form-field">
                        <label>
                            <input type="checkbox" class="sureasship-set-default-origin" value="1" />
                            <?php esc_html_e('Set as default location', 'sure-as-ship-for-woocommerce'); ?>
                        </label>
                    </p>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }

    /**
     * Initial ship-from location for a store that has not saved one yet: the legacy
     * single-location fields if present, otherwise the WooCommerce store address.
     * Residential until the merchant says otherwise, as the API assumes for an
     * address sent without the flag.
     */
    private static function default_origin_from_store(): array {
        $settings = get_option('woocommerce_sureasship_settings', []);

        // Try legacy single-location fields first
        if (!empty($settings['origin_postal']) || !empty($settings['origin_address1'])) {
            return [
                'id' => 'origin_default',
                'name' => $settings['origin_name'] ?? get_bloginfo('name'),
                'company' => $settings['origin_company'] ?? '',
                'address1' => $settings['origin_address1'] ?? '',
                'address2' => $settings['origin_address2'] ?? '',
                'city' => $settings['origin_city'] ?? '',
                'province' => $settings['origin_province'] ?? '',
                'postal' => $settings['origin_postal'] ?? '',
                'country' => ($settings['origin_country'] ?? '') ?: 'CA',
                'phone' => $settings['origin_phone'] ?? '',
                'residential' => true,
                'is_default' => true,
            ];
        }

        // Pre-fill from the WooCommerce store address. Sure As Ship ships from Canada
        // and the US only, so any other store country pre-fills as Canada.
        $base_country = WC()->countries ? WC()->countries->get_base_country() : 'CA';
        $country = in_array($base_country, ['CA', 'US'], true) ? $base_country : 'CA';

        return [
            'id' => 'origin_default',
            'name' => get_bloginfo('name'),
            'company' => '',
            'address1' => get_option('woocommerce_store_address', ''),
            'address2' => get_option('woocommerce_store_address_2', ''),
            'city' => get_option('woocommerce_store_city', ''),
            'province' => ($country === $base_country && WC()->countries) ? WC()->countries->get_base_state() : '',
            'postal' => strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) get_option('woocommerce_store_postcode', ''))),
            'country' => $country,
            'phone' => '',
            'residential' => true,
            'is_default' => true,
        ];
    }

    /**
     * Validate origin locations field.
     *
     * WooCommerce has already verified the settings-page nonce before calling this.
     */
    public function validate_origin_locations_field($key, $value) {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the settings nonce before saving.
        if (empty($_POST['sureasship_origins_present'])) {
            return self::get_origin_locations();
        }

        $origins_raw = isset($_POST['sureasship_origins']) && is_array($_POST['sureasship_origins'])
            ? wp_unslash($_POST['sureasship_origins']) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each field is sanitized below.
            : [];
        $posted_key = isset($_POST['woocommerce_sureasship_api_key'])
            ? trim(sanitize_text_field(wp_unslash($_POST['woocommerce_sureasship_api_key'])))
            : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        $locations = [];
        $default_index = null;

        foreach ($origins_raw as $origin) {
            if (!is_array($origin)) {
                continue;
            }
            $clean = [];
            foreach (['name', 'company', 'address1', 'address2', 'city', 'province', 'phone'] as $field) {
                $clean[$field] = sanitize_text_field((string) ($origin[$field] ?? ''));
            }
            $clean['province'] = strtoupper($clean['province']);
            $clean['postal'] = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) ($origin['postal'] ?? '')));
            $country = strtoupper(sanitize_text_field((string) ($origin['country'] ?? '')));
            $clean['country'] = preg_match('/^[A-Z]{2}$/', $country) ? $country : 'CA';

            // Skip empty entries
            if ($clean['postal'] === '' && $clean['address1'] === '' && $clean['name'] === '') {
                continue;
            }

            $clean['id'] = sanitize_key((string) ($origin['id'] ?? '')) ?: 'origin_' . strtolower(wp_generate_password(8, false));
            $clean['residential'] = !empty($origin['residential']);
            $clean['is_default'] = false;

            if ($default_index === null && !empty($origin['is_default'])) {
                $default_index = count($locations);
            }
            $locations[] = $clean;
        }

        // Ensure at least one location
        if (empty($locations)) {
            WC_Admin_Settings::add_error(__('Sure As Ship: at least one ship-from location is required. The previous locations were kept.', 'sure-as-ship-for-woocommerce'));
            return self::get_origin_locations();
        }

        // Exactly one default: the one the merchant marked, else the first.
        $locations[$default_index ?? 0]['is_default'] = true;

        // Origin-country policy: a US ship-from origin is only valid for a US-registered
        // Sure As Ship account (mirrors the website + the server-side API guard). Reset
        // any disallowed origin to Canada and warn the merchant up front, instead of
        // letting it silently return no rates at checkout. Best-effort: if we can't read
        // the account's allowed origins, leave them as-is (the API still enforces this).
        // Uses the key being saved in this same form, not the previously stored one.
        $api = new SureAsShip_API();
        if ($posted_key !== '' && SureAsShip_API::is_valid_key_format($posted_key)) {
            $api->set_api_key($posted_key);
        }
        $profile = $api->is_configured() ? $api->get_profile() : null;
        if (is_array($profile)) {
            $allowed = $profile['profile']['allowed_origin_countries'] ?? null;
            if (is_array($allowed) && !empty($allowed)) {
                $allowed = array_map('strtoupper', $allowed);
                $reset = [];
                foreach ($locations as &$loc) {
                    if (!in_array($loc['country'], $allowed, true)) {
                        $reset[] = $loc['name'] !== '' ? $loc['name'] : $loc['postal'];
                        $loc['country'] = 'CA';
                    }
                }
                unset($loc);
                if (!empty($reset)) {
                    WC_Admin_Settings::add_error(sprintf(
                        /* translators: %s: comma-separated origin names that were reset */
                        __('Sure As Ship: your account cannot ship from the country set on these locations, so they were reset to Canada: %s. US-origin shipping is for US-registered companies only.', 'sure-as-ship-for-woocommerce'),
                        implode(', ', $reset)
                    ));
                }
            }
        }

        // The postal code must match the origin's declared country — a foreign
        // postal stored under CA/US would pass the country policy yet fail every
        // carrier at rating, showing customers no rates with no explanation.
        $bad_postal = [];
        foreach ($locations as $loc) {
            $ok = $loc['country'] === 'US'
                ? (bool) preg_match('/^\d{5}(\d{4})?$/', $loc['postal'])
                : (bool) preg_match('/^[A-Z]\d[A-Z]\d[A-Z]\d$/', $loc['postal']);
            if (!$ok) {
                $name = $loc['name'] !== '' ? $loc['name'] : $loc['postal'];
                $bad_postal[] = sprintf('%s (%s, %s)', $name, $loc['postal'], $loc['country']);
            }
        }
        if (!empty($bad_postal)) {
            WC_Admin_Settings::add_error(sprintf(
                /* translators: %s: comma-separated origin names with invalid postal codes */
                __('Sure As Ship: these ship-from locations have a postal code that does not match their country, so no rates will appear at checkout until fixed: %s', 'sure-as-ship-for-woocommerce'),
                implode(', ', $bad_postal)
            ));
        }

        return $locations;
    }

    /**
     * Get all origin locations
     */
    public static function get_origin_locations(): array {
        $settings = get_option('woocommerce_sureasship_settings', []);
        $locations = is_array($settings['origin_locations'] ?? null) ? array_values($settings['origin_locations']) : [];

        if (empty($locations)) {
            return [self::default_origin_from_store()];
        }

        // Guarantee exactly one default, and an id on every location, for stores
        // saved by older versions.
        $has_default = false;
        foreach ($locations as $i => $location) {
            if (empty($location['id'])) {
                $locations[$i]['id'] = 'origin_' . $i;
            }
            if (!empty($location['is_default']) && !$has_default) {
                $has_default = true;
            } else {
                $locations[$i]['is_default'] = false;
            }
        }
        if (!$has_default) {
            $locations[0]['is_default'] = true;
        }

        return $locations;
    }

    /**
     * Get default origin location
     */
    public static function get_default_origin(): array {
        $locations = self::get_origin_locations();

        foreach ($locations as $location) {
            if (!empty($location['is_default'])) {
                return $location;
            }
        }

        return $locations[0] ?? [];
    }

    /**
     * Get origin by ID
     */
    public static function get_origin_by_id(string $id): ?array {
        $locations = self::get_origin_locations();

        foreach ($locations as $location) {
            if (($location['id'] ?? '') === $id) {
                return $location;
            }
        }

        return null;
    }

    /**
     * Rate data stored on an order's shipping line, from either meta key.
     *
     * @param WC_Order_Item_Shipping $item
     */
    public static function get_item_rate_data($item): ?array {
        $data = $item->get_meta(self::RATE_META_KEY);
        if (empty($data)) {
            $data = $item->get_meta(self::LEGACY_RATE_META_KEY);
        }
        return is_array($data) && !empty($data['service_code']) ? $data : null;
    }

    /**
     * Check if this method is available
     */
    public function is_available($package) {
        if (!$this->is_enabled()) {
            return false;
        }

        // The store-wide "Enable Sure As Ship Shipping" switch. WooCommerce fills
        // $this->enabled from the ZONE toggle for a zone method, so on its own this
        // setting did nothing: unticked, checkout still showed Sure As Ship rates
        // (2026-09-13 QA).
        $store_wide = get_option('woocommerce_sureasship_settings', []);
        if (is_array($store_wide) && ($store_wide['enabled'] ?? 'yes') === 'no') {
            return false;
        }

        if (!$this->api || !$this->api->is_configured()) {
            return false;
        }

        // Check destination country
        $country = $package['destination']['country'] ?? '';
        if (empty($country)) {
            return false;
        }

        // WooCommerce's own checks and its woocommerce_shipping_sureasship_is_available filter.
        return parent::is_available($package);
    }

    /**
     * Calculate shipping rates
     */
    public function calculate_shipping($package = []) {
        // Check if API is configured
        if (!$this->api || !$this->api->is_configured()) {
            return;
        }

        $destination = $package['destination'] ?? [];
        $dest_country = strtoupper((string) ($destination['country'] ?? ''));
        $dest_postcode = trim((string) ($destination['postcode'] ?? ''));

        // Canada and the US are rated by postal code: wait for one rather than quoting
        // (or showing a fallback price) for an address that is not finished yet.
        if (in_array($dest_country, ['CA', 'US'], true) && $dest_postcode === '') {
            return;
        }
        if ($dest_postcode === '' && trim((string) ($destination['city'] ?? '')) === '') {
            return;
        }

        // Get origin address
        $from_address = $this->get_origin_address();
        $from_country = strtoupper((string) ($from_address['country'] ?? 'CA'));

        // A store with no usable ship-from address is misconfigured, not offline:
        // show nothing rather than a price that cannot be booked.
        if (empty($from_address['postal'])) {
            $this->log_warning('rates.skipped', 'No ship-from postal code is configured.');
            return;
        }

        // A product with no weight would be quoted as a Default Weight parcel: unless the
        // merchant chose that, no Sure As Ship rate, and the fallback shows if it is on
        // (2.0.30, as the Shopify app's "When a product in the cart has no weight").
        $no_weight = $this->products_missing('weight', $package);
        if ($no_weight !== [] && self::no_weight_rates_choice() === 'hide') {
            $this->log_warning('rates.no_weight', sprintf('No Sure As Ship rates: no weight on %s.', implode(', ', $no_weight)));
            $this->add_fallback_rate($from_country, $dest_country);
            return;
        }
        // And with no size, when the merchant chose that (2.0.31).
        if (self::no_size_rates_choice() === 'hide') {
            $no_size = $this->products_missing('size', $package);
            if ($no_size !== []) {
                $this->log_warning('rates.no_size', sprintf('No Sure As Ship rates: no size on %s.', implode(', ', $no_size)));
                $this->add_fallback_rate($from_country, $dest_country);
                return;
            }
        }

        $cache_key = $this->get_cache_key($package);
        $cached_rates = get_transient($cache_key);

        if (is_array($cached_rates)) {
            $this->add_rates_from_api($cached_rates, $from_country, $dest_country);
            return;
        }

        // A recent outage for this same request: show the fallback without waiting
        // on the API again for every address keystroke.
        if (get_transient($cache_key . '_down')) {
            $this->add_fallback_rate($from_country, $dest_country);
            return;
        }

        $rates = $this->api->get_rates($package, $from_address, $this->get_enabled_carriers());

        if (is_wp_error($rates)) {
            $data = $rates->get_error_data();
            $status = is_array($data) ? (int) ($data['status'] ?? 0) : 0;
            $this->log_warning('rates.error', $rates->get_error_message());

            // An account the API will not quote for (suspended, or BYOC-only with no
            // carrier account) gets no Sure As Ship rate, but the merchant's own
            // fallback still shows so shoppers can check out, and the merchant is told
            // why. Held for a minute like an outage, so each keystroke does not ask again.
            $api_code = is_array($data) ? (string) ($data['code'] ?? '') : '';
            if ($status === 403 && in_array($api_code, self::ACCOUNT_BLOCKED_CODES, true)) {
                // The API's own words are kept for the notice: a suspension for overdue invoices says
                // paying in full restores it (server RatingAccess::suspendedMessage, 2026-09-29).
                // The raw message, not get_error_message(), which carries "Sure As Ship API error (403):".
                $api_message = is_array($data) && is_string($data['message'] ?? null) ? $data['message'] : '';
                update_option(self::ACCOUNT_BLOCKED_OPTION, ['code' => $api_code, 'message' => sanitize_text_field($api_message)], false);
                set_transient($cache_key . '_down', 1, MINUTE_IN_SECONDS);
                $this->add_fallback_rate($from_country, $dest_country);
                return;
            }

            // Network failures, server errors and a rate limit (429) mean "unreachable for
            // now": fallback, held for the minute. So does a parcel over every carrier's
            // size or weight limit (2.0.30, as the Shopify checkout does: the hub says so in
            // details.reason when that is all that is wrong). Any other 4xx means this
            // request is wrong (an address carriers cannot read): no rate at all.
            if ($rates->get_error_code() !== 'no_items'
                && (SureAsShip_API::is_temporary_failure($status) || self::is_over_carrier_limits($rates))) {
                set_transient($cache_key . '_down', 1, MINUTE_IN_SECONDS);
                $this->add_fallback_rate($from_country, $dest_country);
            }
            return;
        }

        // The API quoted, so the account is no longer refused.
        if (get_option(self::ACCOUNT_BLOCKED_OPTION)) {
            delete_option(self::ACCOUNT_BLOCKED_OPTION);
        }
        if ($dest_country === 'US' && $from_country !== 'US') {
            $this->note_hs_code_required($rates, $package);
            $this->note_us_ddp_unavailable($rates, $package);
        } elseif ($from_country !== $dest_country && self::quotes_prepaid_duty($rates)) {
            // Canada Post to an EU country whose duty is prepaid (from 2026-11-04): the
            // same estimate, so the same missing HS code. The API says which lanes these are.
            $this->note_hs_code_required($rates, $package);
        }

        // Cache for 15 minutes; "no carrier serves this" is a real answer too, cached
        // for 5 minutes.
        set_transient($cache_key, $rates, (empty($rates) ? 5 : 15) * MINUTE_IN_SECONDS);

        // Add rates to WooCommerce
        $this->add_rates_from_api($rates, $from_country, $dest_country);
    }

    /** The hub's reason on a /rates 422 whose only problem is a parcel no carrier takes. */
    public const OVER_CARRIER_LIMITS_REASON = 'parcel_over_carrier_limits';

    /**
     * Whether /rates refused the cart only because a parcel is over every carrier's limits
     * (150 lb, 108 in a side): its 422 then carries details.reason parcel_over_carrier_limits
     * (hub de81599b9). Never read from the message text.
     */
    public static function is_over_carrier_limits(WP_Error $error): bool {
        $data = $error->get_error_data();
        $response = is_array($data) && is_array($data['response'] ?? null) ? $data['response'] : [];
        return (int) ($data['status'] ?? 0) === 422
            && is_array($response['details'] ?? null)
            && ($response['details']['reason'] ?? '') === self::OVER_CARRIER_LIMITS_REASON;
    }

    /** "When a product in the cart has no weight": 'hide' or 'default_weight'. */
    public static function no_weight_rates_choice(): string {
        $settings = get_option('woocommerce_sureasship_settings', []);
        return is_array($settings) && ($settings['no_weight_rates'] ?? 'hide') === 'default_weight' ? 'default_weight' : 'hide';
    }

    /** "When a product in the cart has no size": 'hide' or 'default_size'. */
    public static function no_size_rates_choice(): string {
        $settings = get_option('woocommerce_sureasship_settings', []);
        return is_array($settings) && ($settings['no_size_rates'] ?? 'default_size') === 'hide' ? 'hide' : 'default_size';
    }

    /**
     * The cart's products that ship with no weight, or no size (SureAsShip_API::missing_facts, so
     * a product in its own boxes is never one), by name.
     *
     * @param string $fact 'weight' or 'size'
     * @return list<string>
     */
    private function products_missing(string $fact, array $package): array {
        $names = [];
        foreach ((array) ($package['contents'] ?? []) as $item) {
            $product = is_array($item) ? ($item['data'] ?? null) : null;
            if ($product instanceof WC_Product && $product->needs_shipping() && SureAsShip_API::missing_facts($product)[$fact]) {
                $names[] = $product->get_name();
            }
        }
        return array_values(array_unique($names));
    }

    /**
     * True when the API prepays a duty on any of these rates, or tried to: a rate whose
     * duty is included, or could not be estimated. Every rate is 'not_applicable' where
     * the recipient pays.
     */
    private static function quotes_prepaid_duty(array $rates): bool {
        foreach ($rates as $rate) {
            if (in_array($rate['duty_status'] ?? '', ['included', 'unavailable'], true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Tell the merchant when prepaid duties could not be estimated because a product has
     * no HS code, naming the cart's products that have none; forget it once such a
     * quote comes back with no duty left unestimated. An outage (unavailable, no
     * reason) says nothing either way, so it leaves the notice as it is.
     */
    private function note_hs_code_required(array $rates, array $package): void {
        $required = false;
        $unavailable = false;
        foreach ($rates as $rate) {
            $required = $required || ($rate['duty_unavailable_reason'] ?? '') === 'hs_code_required';
            $unavailable = $unavailable || ($rate['duty_status'] ?? '') === 'unavailable';
        }

        if (!$required) {
            if (!$unavailable && get_option(self::HS_CODE_REQUIRED_OPTION)) {
                delete_option(self::HS_CODE_REQUIRED_OPTION);
            }
            return;
        }

        // The same lookup as the customs line (SureAsShip_API::build_commodity): the
        // product's own HS code, then its parent's, then the default in these settings.
        $products = [];
        $settings = get_option('woocommerce_sureasship_settings', []);
        if (trim((string) (is_array($settings) ? ($settings['customs_default_hs_code'] ?? '') : '')) === '') {
            foreach ($package['contents'] ?? [] as $item) {
                $product = $item['data'] ?? null;
                if (!$product instanceof WC_Product || !$product->needs_shipping()) {
                    continue;
                }
                $parent = $product->get_parent_id() ? wc_get_product($product->get_parent_id()) : null;
                if (trim((string) $product->get_meta('_sureasship_hs_code')) !== ''
                    || ($parent && trim((string) $parent->get_meta('_sureasship_hs_code')) !== '')
                ) {
                    continue;
                }
                // The HS code field is on the parent product's Shipping tab.
                $editable = $parent ?: $product;
                $products[$editable->get_id()] = $editable->get_name();
            }
        }
        update_option(self::HS_CODE_REQUIRED_OPTION, ['products' => array_slice($products, 0, 10, true), 'time' => time()], false);
        $this->log_warning('rates.hs_code_required', 'Prepaid duties could not be estimated: a product has no HS code. Products: ' . implode(', ', $products));
    }

    /**
     * What a checkout label adds for a duty included in its price, or '' when none is:
     * "(includes US duties & taxes)", or "(includes EU duties & VAT)" for a Canada Post
     * parcel to an EU country whose duty is prepaid (from 2026-11-04). Follows the API's
     * duty_label; a rate without one (an older API, or one cached before this version)
     * can only be U.S. duty, the only kind prepaid before. A label this version does not
     * know is shown in the API's own words.
     *
     * @param array $rate A rate as SureAsShip_API::get_rates() returns it
     */
    public static function duty_included_text(array $rate): string {
        if (($rate['duty_status'] ?? '') !== 'included' || (float) ($rate['duty'] ?? 0) <= 0) {
            return '';
        }
        $label = trim((string) ($rate['duty_label'] ?? ''));
        if ($label === '' || $label === 'US duties & taxes (prepaid)') {
            return __('(includes US duties & taxes)', 'sure-as-ship-for-woocommerce');
        }
        if ($label === 'EU duties & VAT (prepaid)') {
            return __('(includes EU duties & VAT)', 'sure-as-ship-for-woocommerce');
        }
        /* translators: %s: the duty in Sure As Ship's words, e.g. "UK duties & VAT (prepaid)" */
        return sprintf(__('(includes %s)', 'sure-as-ship-for-woocommerce'), $label);
    }

    /**
     * The part of a rate's included duty that goes on the checkout's duty line, in the
     * base currency: the duties, taxes and fees. The carrier's own customs entry charge
     * (UPS Standard's customs brokerage, FedEx Ground's clearance entry fee) stays with
     * shipping, as the faster UPS and FedEx services carry it in their price, so options
     * compare like for like. Without a breakdown (an older API, or a rate cached before
     * it) the whole duty goes on the line. 0 when no duty is included.
     *
     * @param array $rate A rate as SureAsShip_API::get_rates() returns it
     */
    public static function duty_line_amount(array $rate, int $decimals): float {
        $duty = (float) ($rate['duty'] ?? 0);
        if (($rate['duty_status'] ?? '') !== 'included' || $duty <= 0) {
            return 0.0;
        }
        $parts = $rate['duty_breakdown'] ?? null;
        if (is_array($parts)) {
            $duty = ((int) $parts['duties_cents'] + (int) $parts['taxes_cents'] + (int) $parts['fees_cents']) / 100;
        }
        return max(0.0, round($duty, $decimals));
    }

    /**
     * The duty line's name: "US duties & taxes", or "EU duties & VAT" for a Canada Post
     * parcel to an EU country whose duty is prepaid. Follows the API's duty_label without
     * its "(prepaid)"; a rate without one can only be U.S. duty, and a label this version
     * does not know is shown in the API's own words.
     *
     * @param array $rate A rate as SureAsShip_API::get_rates() returns it
     */
    public static function duty_line_name(array $rate): string {
        $label = trim((string) ($rate['duty_label'] ?? ''));
        if ($label === '' || $label === 'US duties & taxes (prepaid)') {
            return __('US duties & taxes', 'sure-as-ship-for-woocommerce');
        }
        if ($label === 'EU duties & VAT (prepaid)') {
            return __('EU duties & VAT', 'sure-as-ship-for-woocommerce');
        }
        $name = trim((string) preg_replace('/\s*\(prepaid\)$/i', '', $label));
        return $name !== '' ? $name : $label;
    }

    /**
     * woocommerce_cart_calculate_fees: the prepaid duty of each chosen Sure As Ship option,
     * as its own untaxed line beside shipping, so a store that taxes shipping does not tax
     * the duty. WooCommerce works out shipping before fees, so the line follows the option
     * and the address the shopper has now, and goes when they pick one without duty. It is
     * shown in the shopper's currency: WooPayments Multi-Currency converts shipping rates
     * but not fees, so the line is converted here at the shopper's exchange rate, to the
     * cent, without the price rounding WooPayments may add to shipping (a pass-through is
     * never rounded up).
     *
     * @param WC_Cart $cart
     */
    public static function add_duty_fees($cart): void {
        if (!$cart instanceof WC_Cart || !$cart->needs_shipping()) {
            return;
        }
        $lines = [];
        foreach ((array) $cart->get_shipping_methods() as $rate) {
            if (!$rate instanceof WC_Shipping_Rate || $rate->get_method_id() !== 'sureasship') {
                continue;
            }
            $data = $rate->get_meta_data()[self::RATE_META_KEY] ?? null;
            $amount = is_array($data) ? (float) ($data['duty_line'] ?? 0) : 0.0;
            $name = is_array($data) ? trim((string) ($data['duty_line_name'] ?? '')) : '';
            if ($amount <= 0 || $name === '') {
                continue;
            }
            $shown = self::duty_line_shown($amount, $rate, (float) ($data['shipping_cost'] ?? 0));
            if ($shown === null) {
                continue;
            }
            $lines[$name]['shown'] = ($lines[$name]['shown'] ?? 0) + $shown;
            $lines[$name]['base'] = ($lines[$name]['base'] ?? 0) + $amount;
        }
        foreach ($lines as $name => $line) {
            $cart->fees_api()->add_fee([
                'id' => self::DUTY_FEE_ID_PREFIX . sanitize_title($name),
                'name' => $name,
                'amount' => $line['shown'],
                'taxable' => false,
                'tax_class' => '',
                // Kept on the order's fee line (tag_duty_fee_item) for the merchant's books.
                'sureasship_duty' => ['base_amount' => round($line['base'], 2), 'base_currency' => SureAsShip_API::base_currency()],
            ]);
        }
    }

    /**
     * A duty line's amount in the currency the shopper sees: as it is in the base currency,
     * at WooPayments Multi-Currency's rate for the shopper's currency, or, for a switcher
     * whose rate is not known here, at the rate it converted this option's shipping cost.
     * Null when it cannot be converted.
     */
    private static function duty_line_shown(float $amount, WC_Shipping_Rate $rate, float $shipping_cost): ?float {
        $to_base = SureAsShip_API::shopper_to_base_factor();
        if ($to_base === 1.0) {
            return $amount;
        }
        if ($to_base !== null && $to_base > 0) {
            return round($amount / $to_base, wc_get_price_decimals());
        }
        if ($shipping_cost > 0) {
            return round($amount * (float) $rate->get_cost() / $shipping_cost, wc_get_price_decimals());
        }
        return null;
    }

    /**
     * woocommerce_checkout_create_order_fee_item: the order's duty line keeps what it was
     * in the base currency (hidden meta), beside the amount the shopper paid.
     *
     * @param WC_Order_Item_Fee $item
     * @param string            $fee_key
     * @param object            $fee
     */
    public static function tag_duty_fee_item($item, $fee_key, $fee, $order = null): void {
        if (strpos((string) $fee_key, self::DUTY_FEE_ID_PREFIX) !== 0 || !is_object($fee) || empty($fee->sureasship_duty)) {
            return;
        }
        $item->add_meta_data(self::DUTY_FEE_META_KEY, (array) $fee->sureasship_duty, true);
    }

    /**
     * True for a rate whose U.S. duty cannot be prepaid: an item falls under a U.S.
     * anti-dumping or countervailing duty order, or an import quota. POST /shipments
     * refuses it with US_DDP_UNAVAILABLE, so it is never offered. Takes a rate as the
     * API sends it or as SureAsShip_API::get_rates() returns it (same key in both).
     */
    public static function is_us_ddp_unavailable(array $rate): bool {
        return ($rate['duty_unavailable_reason'] ?? null) === 'us_ddp_unavailable';
    }

    /**
     * Tell the merchant when U.S. rates were left out because their duty cannot be
     * prepaid, naming the cart's products: the API does not say which item is covered.
     * The newest such cart replaces an older one, and a later quote clears nothing.
     */
    private function note_us_ddp_unavailable(array $rates, array $package): void {
        $found = false;
        foreach ($rates as $rate) {
            $found = $found || self::is_us_ddp_unavailable($rate);
        }
        if (!$found) {
            return;
        }

        $products = [];
        foreach ($package['contents'] ?? [] as $item) {
            $product = $item['data'] ?? null;
            if (!$product instanceof WC_Product || !$product->needs_shipping()) {
                continue;
            }
            // Name the parent product, which is the one the merchant edits.
            $parent = $product->get_parent_id() ? wc_get_product($product->get_parent_id()) : null;
            $editable = $parent ?: $product;
            $products[$editable->get_id()] = $editable->get_name();
        }
        update_option(self::US_DDP_UNAVAILABLE_OPTION, ['products' => array_slice($products, 0, 10, true), 'time' => time()], false);
        $this->log_warning('rates.us_ddp_unavailable', 'U.S. rates with prepaid duty were not offered: an item falls under a U.S. anti-dumping or countervailing duty order, or an import quota. Products: ' . implode(', ', $products));
    }

    /**
     * Carriers this method quotes: the zone's own when it chose some, else the store-wide
     * selection. Empty means every carrier on the account.
     *
     * @return string[]
     */
    public function get_enabled_carriers(): array {
        if ($this->instance_id) {
            $zone_carriers = $this->get_instance_option('zone_carriers', []);
            $zone_carriers = is_array($zone_carriers) ? array_values(array_filter(array_map('strval', $zone_carriers))) : [];
            if ($zone_carriers !== []) {
                return $zone_carriers;
            }
        }
        $carriers = $this->get_option('carriers', []);
        return is_array($carriers) ? array_values(array_filter(array_map('strval', $carriers))) : [];
    }

    /**
     * Add rates from API response
     */
    private function add_rates_from_api(array $rates, string $from_country, string $dest_country) {
        // No carrier offers a service for this cart and address: the fallback, if it is on,
        // so the shopper can still check out (2.0.30, as the Shopify checkout does).
        if ($rates === []) {
            $this->add_fallback_rate($from_country, $dest_country);
            return;
        }
        // A rate whose U.S. duty cannot be prepaid would sell the shopper shipping that
        // can never be booked as sold. A rate whose duty the recipient pays is still offered.
        $rates = array_filter($rates, static fn($rate) => !self::is_us_ddp_unavailable((array) $rate));
        // "Hide rates that include duties": a rate whose prepaid duty could not be estimated is
        // left out, so the merchant is never charged a duty the shopper did not pay. A rate
        // whose duty the recipient pays (not_applicable), or was estimated, is still offered.
        // Read here, not when the API answers, so a change applies to rates already cached.
        if ($this->get_option('duty_unavailable_rates', 'show') === 'hide') {
            $rates = array_filter($rates, static fn($rate) => (((array) $rate)['duty_status'] ?? '') !== 'unavailable');
        }
        if (empty($rates)) {
            // Each could not be offered: the fallback, which keeps to the same duty rules.
            $this->add_fallback_rate($from_country, $dest_country);
            return;
        }

        // Never show an account billed in one currency as prices in another. Every
        // rate is checked, and a rate that does not say its currency is not shown:
        // its amount could be in either. The check is against the store's BASE
        // currency: the cost goes to WooCommerce in it, as every shipping method's
        // does, and a currency switcher (WooPayments Multi-Currency) converts it for a
        // shopper who picked another currency. Converting it here too would convert twice.
        $store_currency = SureAsShip_API::base_currency();
        $unlabelled = 0;
        foreach ($rates as $i => $rate) {
            $rate_currency = strtoupper((string) ($rate['currency'] ?? ''));
            if ($rate_currency === '') {
                unset($rates[$i]);
                $unlabelled++;
            } elseif ($rate_currency !== $store_currency) {
                update_option(self::CURRENCY_MISMATCH_OPTION, ['store' => $store_currency, 'account' => $rate_currency], false);
                $this->log_warning('rates.currency_mismatch', sprintf('Store currency %s, account currency %s; no rates shown.', $store_currency, $rate_currency));
                return;
            }
        }
        if ($unlabelled > 0) {
            $this->log_warning('rates.currency_missing', sprintf('%d rate(s) without a currency were not shown.', $unlabelled));
        }
        if (empty($rates)) {
            return;
        }
        if (get_option(self::CURRENCY_MISMATCH_OPTION)) {
            delete_option(self::CURRENCY_MISMATCH_OPTION);
        }
        $rates = array_values($rates);

        $enabled_carriers = $this->get_enabled_carriers();
        $rate_choice = $this->rate_choice_in_effect();
        $show_delivery = $this->get_option('show_delivery_time', 'yes') === 'yes';
        $show_carrier = $this->get_option('show_carrier_logo', 'yes') === 'yes';
        $handling_fee = floatval($this->get_option('handling_fee', 0));
        $handling_percent = floatval($this->get_option('handling_fee_percent', 0));

        // Customer pricing: pass the discount through (default) or keep the margin.
        // Mirrors the Shopify app's `pass_savings` flag so both surfaces behave the
        // same: ON => customer sees our discounted commercial rate; OFF => customer
        // sees full retail and the merchant keeps the retail-minus-commercial margin.
        // Either way the merchant is billed the commercial rate at booking.
        $pass_savings = ($this->get_option('pass_savings', 'yes') === 'yes');

        // Filter by enabled carriers (empty = all)
        if (!empty($enabled_carriers)) {
            $rates = array_filter($rates, static function ($rate) use ($enabled_carriers) {
                return in_array(strtolower((string) $rate['courier_code']), $enabled_carriers, true);
            });
        }

        // Services the merchant never offers: one with no tracking number when those are
        // hidden, and any on the store's or this zone's hidden list. Before "cheapest" and
        // the maximum below, so those choose among the services on offer.
        $filter = $this->get_service_filter();
        if ($filter['untracked'] || $filter['services'] !== []) {
            $offered = count($rates);
            $rates = array_filter($rates, static fn($rate) => !self::is_hidden_service((array) $rate, $filter['untracked'], $filter['services']));
            if ($offered > 0 && $rates === []) {
                $this->log_warning('rates.all_hidden', sprintf('All %d rate(s) were for hidden services, so no Sure As Ship rate was shown.', $offered));
            }
        }
        if ($rates === []) {
            // Every service quoted is one the merchant does not offer here: the fallback, as
            // the Shopify checkout gives it when its own filters leave nothing.
            $this->add_fallback_rate($from_country, $dest_country);
            return;
        }

        // A prepaid duty goes on its own untaxed line beside shipping (add_duty_fees), in
        // the currency the shopper sees. When another currency switcher shows a currency
        // whose rate is not known here, the line could not be converted: the duty then
        // stays inside the shipping price, which the switcher converts, as before 2.0.18.
        $own_duty_line = SureAsShip_API::shopper_to_base_factor() !== null;
        $decimals = wc_get_price_decimals();

        // Price each rate as the customer will see it, then sort and filter on that. The
        // all-in price (shipping and duty) is what is compared, so a cheaper-looking
        // shipping price with a larger duty never sorts ahead of a cheaper option.
        foreach ($rates as &$rate) {
            // Pre-tax: WooCommerce taxes the shipping line itself (calc_tax below).
            $base = $pass_savings
                ? ($rate['price_before_tax'] ?? $rate['price'] ?? $rate['retail_price'])
                : ($rate['retail_price_before_tax'] ?? $rate['retail_price'] ?? $rate['price']);
            // Merchant markup % first, then the flat handling fee — the same order as
            // the Shopify connector (EcommerceRatePricer::applyMerchantMarkup). Prepaid US
            // duty is a pass-through, not shipping: it is added after the markup.
            $duty = (float) ($rate['duty'] ?? 0);
            $cost = ((float) $base - $duty) * (1 + $handling_percent / 100) + $handling_fee + $duty;
            $rate['display_cost'] = round($cost, $decimals);
            $rate['duty_line'] = $own_duty_line ? self::duty_line_amount($rate, $decimals) : 0.0;
        }
        unset($rate);

        usort($rates, static function ($a, $b) {
            return $a['display_cost'] <=> $b['display_cost'];
        });

        // Our Canada Post line and the merchant's own carry the same service and name, so
        // the shopper sees one option per service: the cheaper, a tie keeping the merchant's
        // own, as the Shopify checkout does. The order keeps which one, and books it.
        $rates = self::one_line_per_service($rates);

        // "Hide Slower Options": a slower option from the same carrier at the same price or
        // more, before the choice and the maximum so it never takes up a place.
        if ($this->hides_slower()) {
            $rates = self::drop_slower($rates, 'display_cost');
        }

        // Which options the shopper sees, and how many (after the filters above, from the
        // price-sorted list, which it keeps in that order).
        $rates = self::select_rates($rates, $rate_choice['choice'], $rate_choice['max'], $rate_choice['counts']);

        foreach ($rates as $rate) {
            // Build label
            $label = (string) $rate['service_name'];
            if ($show_carrier) {
                $label = $rate['courier_name'] . ' - ' . $label;
            }
            // The duty on its own line: the option's price is shipping only, and its label
            // says the duty is added. Otherwise the price includes it and the label says so.
            $duty_line = (float) $rate['duty_line'];
            $duty_name = $duty_line > 0 ? self::duty_line_name($rate) : '';
            $shipping_cost = round($rate['display_cost'] - $duty_line, $decimals);
            if ($duty_line > 0) {
                /* translators: %s: the duty line's name, e.g. "US duties & taxes" */
                $label .= ' ' . sprintf(__('(+ %s)', 'sure-as-ship-for-woocommerce'), $duty_name);
            } elseif (!$own_duty_line) {
                $duty_words = self::duty_included_text($rate);
                if ($duty_words !== '') {
                    $label .= ' ' . $duty_words;
                }
            }
            if ($show_delivery) {
                $delivery_label = self::delivery_estimate_label($rate);
                if ($delivery_label !== '') {
                    $label .= sprintf(' (%s)', $delivery_label);
                }
            }

            $this->add_rate([
                'id' => $this->get_rate_id(strtolower($rate['courier_code'] . '_' . $rate['service_code'])),
                'label' => $label,
                'cost' => $shipping_cost,
                'calc_tax' => 'per_order',
                'meta_data' => [
                    self::RATE_META_KEY => [
                        'courier_code' => $rate['courier_code'],
                        'courier_name' => $rate['courier_name'],
                        'service_code' => $rate['service_code'],
                        'service_name' => $rate['service_name'],
                        // 'SAS', 'BYOC', or '' (an older API): booked on that line.
                        'rate_source' => $rate['rate_source'] ?? '',
                        'price' => $rate['price'],
                        'price_before_tax' => $rate['price_before_tax'] ?? $rate['price'],
                        'duty' => $rate['duty'] ?? 0,
                        'duty_status' => $rate['duty_status'] ?? '',
                        'duty_label' => $rate['duty_label'] ?? '',
                        'duty_breakdown' => $rate['duty_breakdown'] ?? null,
                        'brokerage_label' => $rate['brokerage_label'] ?? '',
                        // The duty line add_duty_fees adds for this option, in the base
                        // currency, and the shipping cost it was split from (before any
                        // currency switcher converted it).
                        'duty_line' => $duty_line,
                        'duty_line_name' => $duty_name,
                        'shipping_cost' => $shipping_cost,
                        'currency' => $rate['currency'] ?? '',
                        'breakdown' => $rate['breakdown'] ?? null,
                    ],
                ],
            ]);
        }
    }

    /**
     * One rate per carrier and service, from rates sorted cheapest first: the first seen,
     * except that a merchant's own line (BYOC) at the same price takes the place of ours.
     * Order is kept. A store without its own account has one line per service anyway.
     */
    public static function one_line_per_service(array $rates): array {
        $kept = [];
        foreach ($rates as $rate) {
            $key = strtolower((string) $rate['courier_code']) . '_' . $rate['service_code'];
            if (!isset($kept[$key])) {
                $kept[$key] = $rate;
            } elseif (($rate['rate_source'] ?? '') === 'BYOC' && ($kept[$key]['rate_source'] ?? '') !== 'BYOC'
                && (float) $rate['display_cost'] === (float) $kept[$key]['display_cost']) {
                $kept[$key] = $rate;
            }
        }
        return array_values($kept);
    }

    /**
     * Whether an order on this lane may be booked with a prepaid duty, as the API's
     * UsDutyPricing::isPrepaidDutyLane says: from outside the US to the US, or from
     * Canada to one of the EU countries whose Canada Post parcels Zonos prepays, from
     * the day that starts (Toronto time). Kept here because the fallback rate shows when
     * the API cannot be asked. A blank origin is Canada, as the API reads it.
     */
    public static function is_prepaid_duty_lane(string $from_country, string $dest_country, ?string $today = null): bool {
        $from = strtoupper(trim($from_country)) ?: 'CA';
        $to = strtoupper(trim($dest_country));
        if ($to === 'US' && $from !== 'US') {
            return true;
        }
        if ($from !== 'CA' || !in_array($to, self::EU_POSTAL_DDP_COUNTRIES, true)) {
            return false;
        }
        $today = $today ?? (new DateTimeImmutable('now', new DateTimeZone('America/Toronto')))->format('Y-m-d');
        return $today >= self::EU_POSTAL_DDP_START;
    }

    /**
     * Add the merchant's fallback rate, shown when the API cannot quote.
     *
     * "Hide rates that include duties" leaves it out where a duty would be prepaid
     * (Jeff 2026-11-03, "yes"): it carries no duty, yet the order is booked later with
     * the duty charged to the merchant. The Shopify app does the same
     * (ShopifyDutyRatePolicy::hidesFallback). A Canadian shopper still gets it.
     */
    private function add_fallback_rate(string $from_country, string $dest_country) {
        if ($this->get_option('fallback_enabled', 'yes') !== 'yes') {
            return;
        }
        if ($this->get_option('duty_unavailable_rates', 'show') === 'hide' && self::is_prepaid_duty_lane($from_country, $dest_country)) {
            return;
        }

        $this->add_rate([
            'id' => $this->get_rate_id('fallback'),
            'label' => $this->get_option('fallback_label', __('Standard Shipping', 'sure-as-ship-for-woocommerce')),
            'cost' => floatval($this->get_option('fallback_cost', 15)),
            'calc_tax' => 'per_order',
        ]);
    }

    /**
     * Get origin address (uses default origin location)
     */
    private function get_origin_address(): array {
        $origin = self::get_default_origin();

        return [
            'name' => ($origin['name'] ?? '') ?: get_bloginfo('name'),
            'company' => $origin['company'] ?? '',
            'address1' => $origin['address1'] ?? '',
            'address2' => $origin['address2'] ?? '',
            'city' => $origin['city'] ?? '',
            'province' => $origin['province'] ?? '',
            'postal' => $origin['postal'] ?? '',
            // Missing country on a configured origin means CA — never the WP store's
            // base country, which the origin-country policy would reject wholesale.
            'country' => ($origin['country'] ?? '') ?: 'CA',
            'phone' => $origin['phone'] ?? '',
            // Origin residential drives the carrier residential pickup surcharge.
            'residential' => !empty($origin['residential']),
        ];
    }

    /**
     * Human delivery estimate for a rate label.
     *
     * Prefers the carrier's REAL delivery date (estimated_delivery_date), which the
     * SureAsShip API computes with the carrier cutoff, the origin province's timezone,
     * and Canadian statutory holidays. Falls back to the plain transit-day COUNT when
     * no date is available — we never fabricate a calendar date locally.
     *
     * A checkout rate asked with a handling time (handling_days, from get_rates) counts it:
     * the date is shown only when the API said it dated the delivery from the later ship
     * day (handling_in_dates), and the day count is the transit plus the handling time. An
     * API that ignored handling_days gets the count, never a date that leaves it out.
     *
     * @param array $rate One rate row from the SureAsShip API response.
     * @return string e.g. "arrives Monday, Jan 24", "2 business days", or '' when unknown.
     */
    public static function delivery_estimate_label(array $rate): string {
        $handling = self::clamp_handling_days($rate['handling_days'] ?? 0);
        $eta = ($handling === 0 || !empty($rate['handling_in_dates'])) ? trim((string) ($rate['estimated_delivery_date'] ?? '')) : '';
        if ($eta !== '') {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', substr($eta, 0, 10), wp_timezone());
            if ($date instanceof DateTimeImmutable) {
                $today = new DateTimeImmutable('today', wp_timezone());
                $diff = (int) $today->diff($date)->days;
                // Show the weekday for near dates, bare date otherwise. Noon avoids any
                // day shift when the timestamp is formatted back in the site timezone.
                $fmt = ($diff <= 7) ? 'l, M j' : 'M j';
                /* translators: %s: localized delivery date, e.g. "Monday, Jan 24" */
                return sprintf(__('arrives %s', 'sure-as-ship-for-woocommerce'), wp_date($fmt, $date->getTimestamp() + 12 * HOUR_IN_SECONDS));
            }
        }

        $transit = (int) ($rate['transit_days'] ?? 0);
        if ($transit > 0) {
            $days = $transit + $handling;
            return sprintf(
                /* translators: %d: number of business days until delivery (in transit, plus any handling time) */
                _n('%d business day', '%d business days', $days, 'sure-as-ship-for-woocommerce'),
                $days
            );
        }

        return '';
    }

    /**
     * Cache key for a rate request.
     *
     * Varies on everything that changes the quote: the account (key fingerprint),
     * origin, destination (including the street, which UPS classifies as residential
     * or commercial and prices on, so an edited street is quoted afresh),
     * every product's weight, dimensions and line value, a cross-border cart's customs
     * lines, the store currency, and the rating settings. Value, currency and the
     * customs lines matter for a cross-border cart: the prepaid duty is quoted on them,
     * so a coupon, price or product change must not serve the old duty. Hashed so it
     * always fits the transient name limit. The shipping cache version is included
     * so WooCommerce's own "clear shipping cache" also clears these.
     */
    private function get_cache_key(array $package): string {
        $settings = get_option('woocommerce_sureasship_settings', []);
        $dest = $package['destination'] ?? [];

        $parts = [
            $this->api->key_fingerprint(),
            wp_json_encode($this->get_origin_address()),
            strtoupper((string) ($dest['postcode'] ?? '')),
            $dest['country'] ?? '',
            $dest['state'] ?? '',
            strtolower(trim((string) ($dest['city'] ?? ''))),
            strtolower(trim((string) ($dest['address_1'] ?? $dest['address'] ?? ''))),
            strtolower(trim((string) ($dest['address_2'] ?? ''))),
            (trim((string) ($dest['company'] ?? '')) !== '') ? 'biz' : 'res',
            // The carriers asked for, which a zone can choose (so two zones never share a
            // quote), and the plugin version, so an upgrade never serves rates cached in an
            // older shape (one without the tracked flag the hidden-service filter reads).
            SUREASSHIP_VERSION,
            wp_json_encode([
                $this->get_enabled_carriers(),
                $settings['packing_method'] ?? null,
                $settings['boxes'] ?? null,
                $settings['default_weight'] ?? null,
                $settings['default_dimensions'] ?? null,
                $settings['accessorial_signature'] ?? null,
                $settings['insurance'] ?? null,
                $settings['insurance_over'] ?? null,
                $settings['accessorial_saturday'] ?? null,
                $settings['accessorial_hold'] ?? null,
                // The dates and day counts shoppers see count it.
                self::handling_days(),
            ]),
            get_option('woocommerce_weight_unit'),
            get_option('woocommerce_dimension_unit'),
            strtoupper(get_woocommerce_currency()),
            WC_Cache_Helper::get_transient_version('shipping'),
        ];

        foreach (($package['contents'] ?? []) as $item) {
            $product = $item['data'] ?? null;
            if (!$product) {
                continue;
            }
            $parts[] = implode(':', [
                $product->get_id(),
                $item['quantity'] ?? 1,
                $product->get_weight(),
                $product->get_length(),
                $product->get_width(),
                $product->get_height(),
                // Customs value sent for cross-border quotes (build_cart_commodities).
                $item['line_subtotal'] ?? '',
            ]);
        }

        // Cross-border: the customs lines themselves (HS code, origin, metals and the
        // other U.S. answers), so a product the merchant has just corrected is quoted
        // its new duty at once rather than when the cached one expires.
        $origin = $this->get_origin_address();
        $from_country = strtoupper((string) ($origin['country'] ?? 'CA'));
        if ($from_country !== strtoupper((string) ($dest['country'] ?? $from_country))) {
            $parts[] = wp_json_encode($this->api->build_cart_commodities($package['contents'] ?? [], $from_country));
        }

        return 'sureasship_rates_' . md5(implode('|', $parts));
    }

    /**
     * Write a warning to the WooCommerce log (source "sureasship").
     */
    private function log_warning(string $event, string $message): void {
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->warning($event . ': ' . $message, ['source' => 'sureasship']);
        }
    }
}
