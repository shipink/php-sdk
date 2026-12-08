<?php

declare(strict_types=1);

namespace Shipink;

/** Small checks on answers. */
final class Util
{
    /**
     * False when the price is 0, which means "no price for this route", not free.
     *
     * @param array<string, mixed> $rate
     */
    public static function hasPrice(array $rate): bool
    {
        return ($rate['carrier_service']['price'] ?? 0) > 0;
    }

    /**
     * True for a Shipink agreement, which needs a card_id on the shipment.
     *
     * @param array<string, mixed> $rate
     */
    public static function requiresCard(array $rate): bool
    {
        return ($rate['carrier_service']['provider'] ?? null) === 'shipink';
    }

    /**
     * Whether a label ($shipment['document']['labels'][n]) can be downloaded.
     *
     * @param array<string, mixed> $label
     */
    public static function isLabelReady(array $label): bool
    {
        return ($label['process'] ?? null) === 'ready';
    }

    private function __construct()
    {
    }
}
