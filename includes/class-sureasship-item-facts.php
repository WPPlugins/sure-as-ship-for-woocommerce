<?php
/**
 * The weights and sizes, or the parcels, typed in the Book dialog
 *
 * Why: a product with no weight or no size was booked at the Default Weight and Default
 * Dimensions (0.5 lb, 12x8x6 in), a guess the carrier re-measures and bills, and the dialog
 * had no place to type the real ones (Jeff, 2026-11-30, for Relaxacare, whose staff type a
 * weight and size on every label; the Shopify app's dialog takes them too). Nothing is booked
 * now until every parcel's weight and size is known, one of two ways:
 *
 *  - every product in the order has its weight and size, its own or typed here ("facts"); or
 *  - staff type the parcels they packed, each with its weight and size ("parcels"), which
 *    replace the packing of the whole order (store API `parcels`, hub 2026-11-30).
 *
 * Everything is typed in the store's own units. A fact is only ever asked for where the
 * product has none, side by side: a product with a length and a width is asked its height
 * only. Nothing is written by a quote. Once the order is booked, and only where the merchant
 * left the box ticked and may edit the product, what was typed is saved on the product's
 * Shipping tab (a variation's own), only into what is still blank. A line whose product was
 * deleted takes facts for that order only.
 */

defined('ABSPATH') || exit;

class SureAsShip_Item_Facts {

    public const SIDES = ['length', 'width', 'height'];

    /** What a typed weight or side may be at most, as the Shopify app takes them (hub ProductShippingFacts). */
    private const MAX_WEIGHT_LB = 2000.0;
    private const MAX_SIDE_IN = 300.0;

    /** The most parcels an order may be typed as (store API `parcels`). */
    public const MAX_PARCELS = 20;

    /** Inches or pounds a comparison of two measures may differ by: only rounding. */
    private const TOLERANCE = 0.01;

    // ------------------------------------------------------------------
    // What is missing
    // ------------------------------------------------------------------

    /**
     * A line's key: its product, as a packing ref names it, or the order's own line when the
     * product was deleted. Two lines of one variation share a key, so it is asked once.
     *
     * @param array<string,mixed> $line SureAsShip_Order_Handler's order line
     */
    public static function key(array $line): string {
        $product = $line['data'] ?? null;
        return $product instanceof WC_Product ? SureAsShip_API::packing_ref($product) : self::deleted_ref($line);
    }

    /**
     * The product a line was sold as, read from the line as stored: WooCommerce forgets both
     * ids as it reads a line whose product is gone (it refuses an id that is no product), so a
     * line whose product was deleted looks like one that never had any. [0, 0] for the latter.
     *
     * @return array{0: int, 1: int} product id, variation id
     */
    public static function stored_product_ids(int $item_id): array {
        return [
            (int) wc_get_order_item_meta($item_id, '_product_id', true),
            (int) wc_get_order_item_meta($item_id, '_variation_id', true),
        ];
    }

    /** The ref a deleted product's line is packed under: never a product's. */
    public static function deleted_ref(array $line): string {
        $item = $line['item'] ?? null;
        return 'line-' . ($item instanceof WC_Order_Item ? $item->get_id() : 0);
    }

    /** A line's name as a merchant reads it: the product's, or what the order calls a deleted one. */
    public static function name(array $line): string {
        $product = $line['data'] ?? null;
        $item = $line['item'] ?? null;
        $name = $product instanceof WC_Product ? $product->get_name() : ($item instanceof WC_Order_Item ? $item->get_name() : '');
        $name = trim(wp_strip_all_tags($name));
        return $name !== '' ? $name : __('A product', 'sure-as-ship-for-woocommerce');
    }

    /**
     * The lines with no weight or no size, one entry per product (or deleted line), in order:
     * what the dialog asks for, and what auto-booking refuses on.
     *
     * @param array<int, array<string,mixed>> $lines Order lines, typed facts ignored
     * @return list<array{key: string, name: string, weight: bool, size: bool, sides: list<string>, known: array<string,float>, deleted: bool, product: ?WC_Product}>
     */
    public static function to_fill(array $lines): array {
        $out = [];
        foreach ($lines as $line) {
            $product = $line['data'] ?? null;
            $deleted = !$product instanceof WC_Product;
            $missing = $deleted ? ['weight' => true, 'size' => true] : SureAsShip_API::missing_facts($product);
            $key = self::key($line);
            if ((!$missing['weight'] && !$missing['size']) || isset($out[$key])) {
                continue;
            }
            $sides = [];
            $known = [];
            foreach (self::SIDES as $side) {
                $value = $deleted ? 0.0 : (float) $product->{"get_$side"}();
                if ($value > 0) {
                    $known[$side] = $value;
                } elseif ($missing['size']) {
                    $sides[] = $side;
                }
            }
            $out[$key] = [
                'key'     => $key,
                'name'    => self::name($line),
                'weight'  => $missing['weight'],
                'size'    => $missing['size'],
                'sides'   => $sides,
                'known'   => $missing['size'] ? $known : [],
                'deleted' => $deleted,
                'product' => $deleted ? null : $product,
            ];
        }
        return array_values($out);
    }

    /**
     * The entries of to_fill() still unknown once what was typed is counted.
     *
     * @param list<array<string,mixed>> $to_fill
     * @param array<string, array<string, float>> $facts read_facts()
     * @return list<array<string,mixed>>
     */
    public static function still_missing(array $to_fill, array $facts): array {
        return array_values(array_filter($to_fill, static function (array $entry) use ($facts): bool {
            $typed = $facts[$entry['key']] ?? [];
            return ($entry['weight'] && !isset($typed['weight'])) || array_diff($entry['sides'], array_keys($typed)) !== [];
        }));
    }

    /**
     * The dialog's fields for to_fill(), as its script draws them. can_save: the product is the
     * store's and this person may edit it, so what is typed can be kept.
     *
     * @param list<array<string,mixed>> $to_fill
     * @return list<array<string,mixed>>
     */
    public static function fields(array $to_fill): array {
        return array_map(static function (array $entry): array {
            $fields = [];
            if ($entry['weight']) {
                $fields[] = ['name' => 'weight', 'what' => 'weight', 'label' => self::weight_label()];
            }
            foreach ($entry['sides'] as $side) {
                $fields[] = ['name' => $side, 'what' => 'size', 'label' => self::side_label($side)];
            }
            $notes = [];
            if ($entry['deleted']) {
                $notes[] = __('This item is no longer a product in your store, so what you enter is for this order only.', 'sure-as-ship-for-woocommerce');
            } elseif ($entry['known'] !== []) {
                $set = [];
                foreach ($entry['known'] as $side => $value) {
                    $set[] = self::side_name($side) . ' ' . self::number($value) . ' ' . SureAsShip_Box_Packer::get_dimension_unit();
                }
                /* translators: %s: the sides the product has, e.g. "length 30 cm, width 20 cm" */
                $notes[] = sprintf(__('Already set on the product: %s.', 'sure-as-ship-for-woocommerce'), implode(', ', $set));
            }
            return [
                'key'      => $entry['key'],
                'name'     => $entry['name'],
                'fields'   => $fields,
                'note'     => implode(' ', $notes),
                'can_save' => self::may_save($entry['product']),
            ];
        }, $to_fill);
    }

    /** Whether what is typed may be kept with this product: it exists and this person may edit it. */
    public static function may_save(?WC_Product $product): bool {
        if (!$product) {
            return false;
        }
        $id = $product->is_type('variation') ? $product->get_parent_id() : $product->get_id();
        return $id > 0 && current_user_can('edit_product', $id);
    }

    // ------------------------------------------------------------------
    // What was typed
    // ------------------------------------------------------------------

    /**
     * What the dialog sent for the products: a JSON list of {key, weight, length, width, height}
     * in the store's units, each blank or a number above 0. Checked against to_fill(): a key or
     * a measure not missing any more is ignored (the product has one now, and that one is
     * used). The sides asked for are all typed or all blank.
     *
     * @param string $json The posted item_facts
     * @param list<array<string,mixed>> $to_fill
     * @return array<string, array<string, float>>|WP_Error facts by key, or what is wrong with
     *         the first bad one ('item_facts', data: item, field 'weight' or 'size')
     */
    public static function read_facts(string $json, array $to_fill) {
        $rows = json_decode($json, true);
        $entries = array_column($to_fill, null, 'key');
        $facts = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $key = is_array($row) && is_scalar($row['key'] ?? null) ? (string) $row['key'] : '';
            $entry = $entries[$key] ?? null;
            if ($entry === null) {
                continue;
            }
            $typed = [];
            if ($entry['weight']) {
                $weight = self::measure($row['weight'] ?? null);
                if ($weight === false || ($weight !== null && !self::weight_ok($weight))) {
                    return self::facts_error($entry, 'weight');
                }
                if ($weight !== null) {
                    $typed['weight'] = $weight;
                }
            }
            $sides = [];
            foreach ($entry['sides'] as $side) {
                $value = self::measure($row[$side] ?? null);
                if ($value === false || ($value !== null && !self::side_ok($value))) {
                    return self::facts_error($entry, 'size');
                }
                if ($value !== null) {
                    $sides[$side] = $value;
                }
            }
            if ($sides !== [] && count($sides) < count($entry['sides'])) {
                return self::facts_error($entry, 'size');
            }
            $typed += $sides;
            if ($typed !== []) {
                $facts[$key] = $typed;
            }
        }
        return $facts;
    }

    private static function facts_error(array $entry, string $field): WP_Error {
        return new WP_Error('item_facts', self::field_error($entry['name'], $field, $entry['sides']), ['status' => 422, 'item' => $entry['key'], 'field' => $field]);
    }

    /**
     * What is wrong with a typed weight or size, naming the item; the script shows the same.
     *
     * @param list<string> $sides The sides asked for
     */
    public static function field_error(string $name, string $field, array $sides): string {
        if ($field === 'weight') {
            /* translators: 1: product name, 2: the most it may weigh, e.g. 907 kg */
            return sprintf(__('Enter a weight for “%1$s” above 0 and at most %2$s.', 'sure-as-ship-for-woocommerce'), $name, self::max_weight_text());
        }
        $names = array_map([self::class, 'side_name'], $sides);
        $last = array_pop($names);
        /* translators: 1: sides, e.g. "length, width", 2: the last side, e.g. "height" */
        $list = $names === [] ? (string) $last : sprintf(__('%1$s and %2$s', 'sure-as-ship-for-woocommerce'), implode(', ', $names), (string) $last);
        /* translators: 1: the sides to enter, e.g. "length, width and height", 2: product name, 3: the most a side may be, e.g. 762 cm */
        return sprintf(__('Enter the %1$s of “%2$s”, each above 0 and at most %3$s.', 'sure-as-ship-for-woocommerce'), $list, $name, self::max_side_text());
    }

    /**
     * The parcels the dialog sent: a JSON list of {weight, length, width, height} in the
     * store's units. A wholly blank row after the first is left out; any other needs all four.
     *
     * An empty list when the parcels are not being typed; else the parcels, or what is wrong with
     * the first bad one ('parcels', data: field 'parcels.N.weight' and so on).
     *
     * @param string $json The posted parcels
     * @return list<array{weight: float, length: float, width: float, height: float}>|WP_Error
     */
    public static function read_parcels(string $json) {
        $rows = json_decode($json, true);
        if (!is_array($rows) || $rows === []) {
            return [];
        }
        $parcels = [];
        foreach (array_values($rows) as $n => $row) {
            $row = is_array($row) ? $row : [];
            $blank = true;
            foreach (['weight', 'length', 'width', 'height'] as $key) {
                $blank = $blank && self::measure($row[$key] ?? null) === null;
            }
            if ($blank && $n > 0) {
                continue;
            }
            $parcel = [];
            foreach (['weight', 'length', 'width', 'height'] as $key) {
                $value = self::measure($row[$key] ?? null);
                if (!is_float($value)) {
                    return new WP_Error('parcels', self::parcel_error($n + 1, $key), ['status' => 422, 'field' => "parcels.$n.$key"]);
                }
                $parcel[$key] = $value;
            }
            /** @var array{weight: float, length: float, width: float, height: float} $parcel */
            $parcels[] = $parcel;
        }
        if (count($parcels) > self::MAX_PARCELS) {
            /* translators: %d: the most parcels one shipment may have */
            return new WP_Error('parcels', sprintf(__('One shipment can have at most %d parcels. Book the rest as another shipment.', 'sure-as-ship-for-woocommerce'), self::MAX_PARCELS), ['status' => 422, 'field' => 'parcels']);
        }
        return $parcels;
    }

    /**
     * What is wrong with one of a typed parcel's measures. Only that it must be there and above 0:
     * the carriers' limits are Sure As Ship's, which refuses a parcel over one at its field.
     */
    public static function parcel_error(int $number, string $key): string {
        return $key === 'weight'
            /* translators: %d: which parcel */
            ? sprintf(__('Enter the weight of parcel %d, above 0.', 'sure-as-ship-for-woocommerce'), $number)
            /* translators: 1: length, width or height, 2: which parcel */
            : sprintf(__('Enter the %1$s of parcel %2$d, above 0.', 'sure-as-ship-for-woocommerce'), self::side_name($key), $number);
    }

    /**
     * Typed parcels as the store API takes them, in pounds and inches. Not rounded here: Sure As
     * Ship rounds each up to what it stores, so a parcel is never declared smaller than typed.
     *
     * @param list<array{weight: float, length: float, width: float, height: float}> $parcels
     * @return list<array{weight_lb: float, length_in: float, width_in: float, height_in: float}>
     */
    public static function api_parcels(array $parcels): array {
        return array_map(static fn(array $p): array => [
            'weight_lb' => round(SureAsShip_Box_Packer::to_pounds($p['weight']), 6),
            'length_in' => round(SureAsShip_Box_Packer::to_inches($p['length']), 6),
            'width_in'  => round(SureAsShip_Box_Packer::to_inches($p['width']), 6),
            'height_in' => round(SureAsShip_Box_Packer::to_inches($p['height']), 6),
        ], $parcels);
    }

    /**
     * What the dialog says about typed parcels that cannot hold what is known to be in them: a
     * product bigger than every parcel, or the parcels lighter than the products. Said, never a
     * refusal: the merchant has the parcel in front of them.
     *
     * @param array<int, array<string,mixed>> $lines Order lines with typed facts
     * @param list<array{weight_lb: float, length_in: float, width_in: float, height_in: float}> $parcels api_parcels()
     * @return list<string>
     */
    public static function parcel_warnings(array $lines, array $parcels): array {
        if ($parcels === []) {
            return [];
        }
        $warnings = [];
        $known_lb = 0.0;
        foreach ($lines as $line) {
            $product = $line['data'] ?? null;
            $quantity = max(1, (int) ($line['quantity'] ?? 1));
            $boxes = $product instanceof WC_Product ? SureAsShip_API::own_box_parcels($product) : [];
            if ($boxes !== []) {
                $known_lb += array_sum(array_column($boxes, 'weight_lb')) * $quantity;
                continue;
            }
            $m = SureAsShip_API::line_measures($product instanceof WC_Product ? $product : null, (array) ($line['typed'] ?? []));
            $known_lb += (float) ($m['weight_lb'] ?? 0) * $quantity;
            if ($m['length_in'] === null) {
                continue;
            }
            $sides = [$m['length_in'], (float) $m['width_in'], (float) $m['height_in']];
            sort($sides);
            $fits = false;
            foreach ($parcels as $parcel) {
                $box = [$parcel['length_in'], $parcel['width_in'], $parcel['height_in']];
                sort($box);
                // A product's side is sent rounded to 0.1 in, so it may be 0.05 in over its parcel's.
                $fits = $fits || ($sides[0] <= $box[0] + 0.05 + self::TOLERANCE && $sides[1] <= $box[1] + 0.05 + self::TOLERANCE && $sides[2] <= $box[2] + 0.05 + self::TOLERANCE);
            }
            if (!$fits) {
                $size = implode(' × ', array_map(
                    static fn(string $side): string => self::number($product instanceof WC_Product && (float) $product->{"get_$side"}() > 0 ? (float) $product->{"get_$side"}() : (float) ($line['typed'][$side] ?? 0)),
                    self::SIDES
                )) . ' ' . SureAsShip_Box_Packer::get_dimension_unit();
                $warnings[] = sprintf(
                    count($parcels) === 1
                        /* translators: 1: product name, 2: its size, e.g. 40 × 30 × 20 cm */
                        ? __('“%1$s” is %2$s, bigger than the parcel. Check the parcel’s size: a carrier bills the difference when a parcel is larger than booked.', 'sure-as-ship-for-woocommerce')
                        /* translators: 1: product name, 2: its size, e.g. 40 × 30 × 20 cm */
                        : __('“%1$s” is %2$s, bigger than every parcel. Check the parcels’ sizes: a carrier bills the difference when a parcel is larger than booked.', 'sure-as-ship-for-woocommerce'),
                    self::name($line),
                    $size
                );
            }
        }
        $parcels_lb = array_sum(array_column($parcels, 'weight_lb'));
        if ($known_lb > $parcels_lb + self::TOLERANCE) {
            $warnings[] = sprintf(
                count($parcels) === 1
                    /* translators: 1: what the products weigh, e.g. 3 kg, 2: what the parcel weighs, e.g. 1.2 kg */
                    ? __('The items weigh %1$s together, and the parcel weighs %2$s. Check the parcel’s weight: a carrier bills the difference when a parcel is heavier than booked.', 'sure-as-ship-for-woocommerce')
                    /* translators: 1: what the products weigh, e.g. 3 kg, 2: what the parcels weigh, e.g. 1.2 kg */
                    : __('The items weigh %1$s together, and the parcels weigh %2$s. Check the parcels’ weights: a carrier bills the difference when a parcel is heavier than booked.', 'sure-as-ship-for-woocommerce'),
                self::weight_text($known_lb),
                self::weight_text($parcels_lb)
            );
        }
        return array_values(array_unique($warnings));
    }

    /**
     * Whether the parcels Sure As Ship booked are the ones typed, in order: each at least what
     * was typed (it rounds up) and within a tenth of it.
     *
     * @param list<array{weight_lb: float, length_in: float, width_in: float, height_in: float}> $typed api_parcels()
     * @param array<int, mixed> $packages The answer's packages
     */
    public static function booked_as_typed(array $typed, array $packages): bool {
        if (count($typed) !== count($packages)) {
            return false;
        }
        foreach (array_values($packages) as $n => $package) {
            foreach ($typed[$n] as $key => $value) {
                $booked = is_array($package) && is_numeric($package[$key] ?? null) ? (float) $package[$key] : 0.0;
                if ($booked < $value - self::TOLERANCE || $booked > $value + 0.1 + self::TOLERANCE) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * Save what was typed on its products, after the order was booked: only for a product this
     * person may edit, and only into what is still blank there. A variation's goes on the
     * variation. Never throws: the order is booked whatever happens here.
     *
     * @param list<array<string,mixed>> $to_fill to_fill() before anything typed was counted
     * @param array<string, array<string, float>> $facts read_facts()
     * @return array{saved: list<string>, failed: list<string>, ids: list<int>} names, and the
     *         ids of the products changed
     */
    public static function save(array $to_fill, array $facts): array {
        $out = ['saved' => [], 'failed' => [], 'ids' => []];
        foreach ($to_fill as $entry) {
            $typed = $facts[$entry['key']] ?? [];
            if ($typed === [] || !$entry['product'] instanceof WC_Product || !self::may_save($entry['product'])) {
                continue;
            }
            try {
                // Read again: it may have been filled in since the dialog opened.
                $product = wc_get_product($entry['product']->get_id());
                if (!$product instanceof WC_Product) {
                    continue;
                }
                $changed = false;
                foreach ($typed as $name => $value) {
                    if (in_array($name, array_merge(['weight'], self::SIDES), true) && (float) $product->{"get_$name"}() <= 0) {
                        $product->{"set_$name"}(wc_format_decimal($value));
                        $changed = true;
                    }
                }
                if ($changed) {
                    $product->save();
                    $out['saved'][] = $entry['name'];
                    $out['ids'][] = $product->get_id();
                }
            } catch (\Throwable $e) {
                $out['failed'][] = $entry['name'];
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Units and words
    // ------------------------------------------------------------------

    /**
     * A typed number: null when blank, false when it is not a finite number above 0.
     *
     * @param mixed $raw
     * @return float|false|null
     */
    private static function measure($raw) {
        if ($raw === null || $raw === '') {
            return null;
        }
        $text = is_scalar($raw) && !is_bool($raw) ? trim((string) $raw) : 'x';
        if ($text === '') {
            return null;
        }
        $value = is_numeric($text) ? (float) $text : 0.0;
        return $value > 0 && is_finite($value) ? $value : false;
    }

    /** Above 0 as sent (0.001 lb) and within the limit. */
    private static function weight_ok(float $value): bool {
        $lb = SureAsShip_Box_Packer::to_pounds($value);
        return round($lb, 3) > 0 && $lb <= self::MAX_WEIGHT_LB + self::TOLERANCE;
    }

    /** Above 0 as sent (0.1 in) and within the limit. */
    private static function side_ok(float $value): bool {
        $in = SureAsShip_Box_Packer::to_inches($value);
        return round($in, 1) > 0 && $in <= self::MAX_SIDE_IN + self::TOLERANCE;
    }

    private static function max_weight(): float {
        return (float) self::floor_number(SureAsShip_Box_Packer::from_pounds(self::MAX_WEIGHT_LB));
    }

    private static function max_side(): float {
        return (float) self::floor_number(SureAsShip_Box_Packer::from_inches(self::MAX_SIDE_IN));
    }

    /** Rounded down, so the number said and the input's max are always within the limit. */
    private static function floor_number(float $value): float {
        return $value >= 100 ? floor($value + 0.000001) : floor($value * 100 + 0.000001) / 100;
    }

    public static function max_weight_text(): string {
        return self::number(self::max_weight()) . ' ' . SureAsShip_Box_Packer::get_weight_unit();
    }

    public static function max_side_text(): string {
        return self::number(self::max_side()) . ' ' . SureAsShip_Box_Packer::get_dimension_unit();
    }

    /** A weight in pounds, as a merchant reads it in the store's units: "1.2 kg". */
    private static function weight_text(float $pounds): string {
        return self::number(SureAsShip_Box_Packer::from_pounds($pounds)) . ' ' . SureAsShip_Box_Packer::get_weight_unit();
    }

    public static function weight_label(): string {
        /* translators: %s: the store's weight unit, e.g. kg */
        return sprintf(__('Weight (%s)', 'sure-as-ship-for-woocommerce'), SureAsShip_Box_Packer::get_weight_unit());
    }

    public static function side_label(string $side): string {
        $formats = [
            /* translators: %s: the store's dimension unit, e.g. cm */
            'length' => __('Length (%s)', 'sure-as-ship-for-woocommerce'),
            /* translators: %s: the store's dimension unit, e.g. cm */
            'width'  => __('Width (%s)', 'sure-as-ship-for-woocommerce'),
            /* translators: %s: the store's dimension unit, e.g. cm */
            'height' => __('Height (%s)', 'sure-as-ship-for-woocommerce'),
        ];
        return sprintf($formats[$side] ?? '%s', SureAsShip_Box_Packer::get_dimension_unit());
    }

    /** A side in the middle of a sentence. */
    public static function side_name(string $side): string {
        $names = [
            'length' => __('length', 'sure-as-ship-for-woocommerce'),
            'width'  => __('width', 'sure-as-ship-for-woocommerce'),
            'height' => __('height', 'sure-as-ship-for-woocommerce'),
        ];
        return $names[$side] ?? $side;
    }

    /** At most two decimals, no trailing zeros, in the store's decimal separator. */
    private static function number(float $value): string {
        $text = number_format($value, 2, '.', '');
        return wc_format_localized_decimal(strpos($text, '.') !== false ? rtrim(rtrim($text, '0'), '.') : $text);
    }
}
