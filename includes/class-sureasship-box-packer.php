<?php
/**
 * SureAsShip Box Packer
 *
 * Unit conversions and the list of common carrier box sizes the settings page
 * offers. Packing itself runs on the Sure As Ship server (the same packer the
 * Shopify connector uses).
 *
 * @package SureAsShip_WooCommerce
 */

defined('ABSPATH') || exit;

class SureAsShip_Box_Packer {

    /**
     * Default packaging sizes by carrier (dimensions in inches, weight in lbs)
     * Includes envelopes, paks, and boxes
     */
    private static $default_boxes = [
        // ===================
        // ENVELOPES (flat, for documents/paper)
        // ===================
        [
            'id' => 'fedex_env',
            'name' => 'FedEx Envelope',
            'type' => 'envelope',
            'length' => 12.5,
            'width' => 9.5,
            'height' => 0.5,
            'max_weight' => 1, // ~0.5 kg
            'enabled' => true,
            'is_default' => true,
            'carrier' => 'fedex',
        ],
        [
            'id' => 'ups_env',
            'name' => 'UPS Express Envelope',
            'type' => 'envelope',
            'length' => 12.5,
            'width' => 9.5,
            'height' => 0.5,
            'max_weight' => 1,
            'enabled' => true,
            'is_default' => true,
            'carrier' => 'ups',
        ],
        [
            'id' => 'puro_env',
            'name' => 'Purolator Express Envelope',
            'type' => 'envelope',
            'length' => 12.5,
            'width' => 9.5,
            'height' => 0.5,
            'max_weight' => 1,
            'enabled' => true,
            'is_default' => true,
            'carrier' => 'purolator',
        ],
        // ===================
        // PAKS (padded, for small items)
        // ===================
        [
            'id' => 'fedex_pak',
            'name' => 'FedEx Pak',
            'type' => 'pak',
            'length' => 15.5,
            'width' => 12,
            'height' => 1,
            'max_weight' => 4, // ~2 kg
            'enabled' => true,
            'is_default' => true,
            'carrier' => 'fedex',
        ],
        [
            'id' => 'ups_pak',
            'name' => 'UPS Express Pak',
            'type' => 'pak',
            'length' => 16,
            'width' => 12.75,
            'height' => 1,
            'max_weight' => 4,
            'enabled' => true,
            'is_default' => true,
            'carrier' => 'ups',
        ],
        [
            'id' => 'puro_pak',
            'name' => 'Purolator Express Pack',
            'type' => 'pak',
            'length' => 15,
            'width' => 12,
            'height' => 1.5,
            'max_weight' => 4,
            'enabled' => true,
            'is_default' => true,
            'carrier' => 'purolator',
        ],
        // ===================
        // BOXES
        // ===================
        // Canada Post standard mailing boxes
        [
            'id' => 'cp_xs',
            'name' => 'Canada Post Extra Small',
            'type' => 'box',
            'length' => 5.5,
            'width' => 5.5,
            'height' => 5.5,
            'max_weight' => 11, // ~5 kg
            'enabled' => true,
            'is_default' => true,
            'carrier' => 'canadapost',
        ],
        [
            'id' => 'cp_sm',
            'name' => 'Canada Post Small',
            'type' => 'box',
            'length' => 11.25,
            'width' => 9,
            'height' => 2.5,
            'max_weight' => 22, // ~10 kg
            'enabled' => true,
            'is_default' => true,
            'carrier' => 'canadapost',
        ],
        [
            'id' => 'cp_md',
            'name' => 'Canada Post Medium',
            'type' => 'box',
            'length' => 12.25,
            'width' => 9.25,
            'height' => 5.25,
            'max_weight' => 33, // ~15 kg
            'enabled' => true,
            'is_default' => true,
            'carrier' => 'canadapost',
        ],
        [
            'id' => 'cp_lg',
            'name' => 'Canada Post Large',
            'type' => 'box',
            'length' => 15,
            'width' => 12,
            'height' => 3.75,
            'max_weight' => 44, // ~20 kg
            'enabled' => true,
            'is_default' => true,
            'carrier' => 'canadapost',
        ],
        [
            'id' => 'cp_xl',
            'name' => 'Canada Post Extra Large',
            'type' => 'box',
            'length' => 15.75,
            'width' => 12,
            'height' => 8.5,
            'max_weight' => 66, // ~30 kg (Canada Post max)
            'enabled' => true,
            'is_default' => true,
            'carrier' => 'canadapost',
        ],
        // FedEx boxes
        [
            'id' => 'fedex_sm',
            'name' => 'FedEx Small Box',
            'type' => 'box',
            'length' => 11.25,
            'width' => 8.75,
            'height' => 4.38,
            'max_weight' => 20,
            'enabled' => true,
            'is_default' => true,
            'carrier' => 'fedex',
        ],
        [
            'id' => 'fedex_md',
            'name' => 'FedEx Medium Box',
            'type' => 'box',
            'length' => 11.25,
            'width' => 8.75,
            'height' => 6,
            'max_weight' => 20,
            'enabled' => true,
            'is_default' => true,
            'carrier' => 'fedex',
        ],
        [
            'id' => 'fedex_lg',
            'name' => 'FedEx Large Box',
            'type' => 'box',
            'length' => 17.88,
            'width' => 12.38,
            'height' => 3,
            'max_weight' => 20,
            'enabled' => true,
            'is_default' => true,
            'carrier' => 'fedex',
        ],
        [
            'id' => 'fedex_xl',
            'name' => 'FedEx Extra Large Box',
            'type' => 'box',
            'length' => 18,
            'width' => 12,
            'height' => 11,
            'max_weight' => 30,
            'enabled' => true,
            'is_default' => true,
            'carrier' => 'fedex',
        ],
        // UPS boxes
        [
            'id' => 'ups_sm',
            'name' => 'UPS Small Box',
            'type' => 'box',
            'length' => 13,
            'width' => 11,
            'height' => 2,
            'max_weight' => 30,
            'enabled' => true,
            'is_default' => true,
            'carrier' => 'ups',
        ],
        [
            'id' => 'ups_md',
            'name' => 'UPS Medium Box',
            'type' => 'box',
            'length' => 15,
            'width' => 11,
            'height' => 3,
            'max_weight' => 30,
            'enabled' => true,
            'is_default' => true,
            'carrier' => 'ups',
        ],
        [
            'id' => 'ups_lg',
            'name' => 'UPS Large Box',
            'type' => 'box',
            'length' => 18,
            'width' => 13,
            'height' => 3,
            'max_weight' => 30,
            'enabled' => true,
            'is_default' => true,
            'carrier' => 'ups',
        ],
        [
            'id' => 'ups_xl',
            'name' => 'UPS Extra Large Box',
            'type' => 'box',
            'length' => 18,
            'width' => 13,
            'height' => 6,
            'max_weight' => 30,
            'enabled' => true,
            'is_default' => true,
            'carrier' => 'ups',
        ],
        // Purolator boxes
        [
            'id' => 'puro_sm',
            'name' => 'Purolator Small Box',
            'type' => 'box',
            'length' => 12,
            'width' => 9,
            'height' => 3,
            'max_weight' => 22,
            'enabled' => true,
            'is_default' => true,
            'carrier' => 'purolator',
        ],
        [
            'id' => 'puro_md',
            'name' => 'Purolator Medium Box',
            'type' => 'box',
            'length' => 14,
            'width' => 10,
            'height' => 5,
            'max_weight' => 33,
            'enabled' => true,
            'is_default' => true,
            'carrier' => 'purolator',
        ],
        [
            'id' => 'puro_lg',
            'name' => 'Purolator Large Box',
            'type' => 'box',
            'length' => 16,
            'width' => 12,
            'height' => 6,
            'max_weight' => 44,
            'enabled' => true,
            'is_default' => true,
            'carrier' => 'purolator',
        ],
    ];

    /**
     * Common carrier box sizes offered (unticked) by "Add carrier box sizes".
     * Never used for pricing unless the merchant ticks them.
     *
     * @return array
     */
    public static function get_default_boxes(): array {
        return self::$default_boxes;
    }

    /**
     * Convert dimensions from WooCommerce units to inches
     *
     * @param float $value Dimension value
     * @return float Value in inches
     */
    public static function to_inches(float $value): float {
        $wc_unit = get_option('woocommerce_dimension_unit', 'cm');

        return match($wc_unit) {
            'in' => $value,
            'cm' => $value / 2.54,
            // 100 / 2.54, as products convert (SureAsShip_API::convert_dimension).
            'm' => $value * 100 / 2.54,
            'mm' => $value / 25.4,
            'yd' => $value * 36,
            default => $value / 2.54, // Assume cm
        };
    }

    /**
     * Convert dimensions from inches to WooCommerce units (for display)
     *
     * @param float $value Dimension value in inches
     * @return float Value in WC units
     */
    public static function from_inches(float $value): float {
        $wc_unit = get_option('woocommerce_dimension_unit', 'cm');

        return match($wc_unit) {
            'in' => $value,
            'cm' => $value * 2.54,
            'm' => $value * 2.54 / 100,
            'mm' => $value * 25.4,
            'yd' => $value / 36,
            default => $value * 2.54, // Assume cm
        };
    }

    /**
     * Convert weight from WooCommerce units to pounds
     *
     * @param float $value Weight value
     * @return float Value in pounds
     */
    public static function to_pounds(float $value): float {
        $wc_unit = get_option('woocommerce_weight_unit', 'kg');

        return match($wc_unit) {
            'lbs', 'lb' => $value,
            'kg' => $value / 0.45359237,
            'g' => $value / 453.59237,
            'oz' => $value / 16,
            default => $value / 0.45359237, // Assume kg
        };
    }

    /**
     * Convert weight from pounds to WooCommerce units (for display)
     *
     * @param float $value Weight value in pounds
     * @return float Value in WC units
     */
    public static function from_pounds(float $value): float {
        $wc_unit = get_option('woocommerce_weight_unit', 'kg');

        return match($wc_unit) {
            'lbs', 'lb' => $value,
            'kg' => $value * 0.45359237,
            'g' => $value * 453.59237,
            'oz' => $value * 16,
            default => $value * 0.45359237, // Assume kg
        };
    }

    /**
     * Get the WooCommerce dimension unit label
     *
     * @return string
     */
    public static function get_dimension_unit(): string {
        return get_option('woocommerce_dimension_unit', 'cm');
    }

    /**
     * Get the WooCommerce weight unit label
     *
     * @return string
     */
    public static function get_weight_unit(): string {
        return get_option('woocommerce_weight_unit', 'kg');
    }
}
