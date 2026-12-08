<?php

declare(strict_types=1);

namespace Shipink\Resource;

use Shipink\Internal\Transport;

/** Delivery status. */
final class Trackings
{
    /** @internal */
    public function __construct(private readonly Transport $transport)
    {
    }

    /**
     * The tracking for a tracking number ($shipment['tracking']['id']).
     *
     * @return array<string, mixed>
     */
    public function get(string $trackingNumber): array
    {
        return $this->transport->one('GET', Transport::id('/trackings', $trackingNumber));
    }
}
