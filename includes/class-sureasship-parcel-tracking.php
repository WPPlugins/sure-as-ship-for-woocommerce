<?php
/**
 * Every tracking number a shipment's parcels travel under.
 *
 * A shipment of several parcels has one number per parcel. FedEx, UPS and Purolator tie
 * them to the first; Canada Post books each parcel on its own, so the first number follows
 * the first parcel alone (hub 2026-12-01, a live two-parcel booking). Wherever a merchant or
 * a customer is given a tracking number they are given every parcel's, each with its own
 * link. A shipment with one number reads as it always did.
 *
 * @package SureAsShip
 */

defined('ABSPATH') || exit;

final class SureAsShip_Parcel_Tracking {

    /**
     * Order meta: the numbers, the shipment's own first, then each other parcel's in parcel
     * order. Beside _sureasship_tracking_number (the shipment's own), which other plugins
     * read. Absent on an order booked before 2.0.32 until it is read from the API
     * (SureAsShip_Order_Handler::tracking_numbers).
     */
    public const META = '_sureasship_tracking_numbers';

    /**
     * A list of tracking numbers as the API or the order holds it: text, no blanks, no repeats.
     *
     * @param mixed $numbers
     * @return list<string>
     */
    public static function clean($numbers): array {
        $clean = [];
        foreach (is_array($numbers) ? $numbers : [] as $number) {
            $number = is_scalar($number) ? trim((string) $number) : '';
            if ($number !== '' && !in_array($number, $clean, true)) {
                $clean[] = $number;
            }
        }
        return $clean;
    }

    /**
     * A booking's numbers from the create answer: none for a service with no tracking; null
     * when it did not say every parcel's, which are then read from the shipment later.
     *
     * @return list<string>|null
     */
    public static function from_booking(array $response): ?array {
        $own = trim((string) ($response['tracking_number'] ?? ''));
        if ($own === '') {
            return [];
        }
        $packages = is_array($response['packages'] ?? null) ? $response['packages'] : [];
        $numbers = array_map(
            static fn($p): string => is_array($p) && is_scalar($p['tracking_number'] ?? null) ? trim((string) $p['tracking_number']) : '',
            array_values($packages)
        );
        if (count($numbers) > 1 && in_array('', $numbers, true)) {
            return null;
        }
        return self::clean(array_merge([$own], $numbers));
    }

    /**
     * The numbers with each one's carrier page and, when there is one number for each parcel,
     * which parcel it is ("Parcel 1 of 2", as the carrier scans name them).
     *
     * @param list<string> $numbers
     * @param string       $carrier Carrier code or display name
     * @return list<array{number: string, url: string, label: string}>
     */
    public static function parcels(array $numbers, string $carrier, int $package_count): array {
        $total = count($numbers);
        $parcels = [];
        foreach ($numbers as $index => $number) {
            $parcels[] = [
                'number' => $number,
                'url' => self::link($carrier, $number),
                'label' => $total > 1 && $total === $package_count
                    /* translators: 1: parcel number, 2: how many parcels the shipment has */
                    ? sprintf(__('Parcel %1$d of %2$d', 'sure-as-ship-for-woocommerce'), $index + 1, $total)
                    : '',
            ];
        }
        return $parcels;
    }

    /**
     * A parcel as text: "Parcel 1 of 2: 1234567890123456", or the number alone.
     *
     * @param array{number: string, url: string, label: string} $parcel
     */
    public static function text(array $parcel): string {
        /* translators: 1: "Parcel 1 of 2", 2: its tracking number */
        return $parcel['label'] === '' ? $parcel['number'] : sprintf(__('%1$s: %2$s', 'sure-as-ship-for-woocommerce'), $parcel['label'], $parcel['number']);
    }

    /**
     * A parcel as HTML, its number linked to the carrier's page.
     *
     * @param array{number: string, url: string, label: string} $parcel
     * @param string $attributes Attributes for the link, already escaped (' target="_blank"')
     */
    public static function html(array $parcel, string $attributes = ''): string {
        $number = $parcel['url'] === ''
            ? '<span>' . esc_html($parcel['number']) . '</span>'
            : '<a href="' . esc_url($parcel['url']) . '"' . $attributes . '>' . esc_html($parcel['number']) . '</a>';
        /* translators: 1: "Parcel 1 of 2", 2: its tracking number */
        return $parcel['label'] === '' ? $number : sprintf(esc_html__('%1$s: %2$s', 'sure-as-ship-for-woocommerce'), esc_html($parcel['label']), $number);
    }

    /**
     * The numbers in a sentence: "A", "A and B", "A, B, and C".
     *
     * @param list<string> $numbers
     */
    public static function sentence(array $numbers): string {
        return (string) wp_sprintf('%l', $numbers);
    }

    /**
     * Public tracking page for a carrier, or ''.
     *
     * @param string $carrier Carrier code or display name.
     */
    public static function link(string $carrier, string $tracking_number): string {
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

        return $urls[str_replace(' ', '', strtolower($carrier))] ?? '';
    }
}
