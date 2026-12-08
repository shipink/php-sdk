<?php

declare(strict_types=1);

namespace Shipink\Resource;

use Shipink\Internal\Transport;

/** The services the carriers offer. */
final class CarrierServices
{
    /** @internal */
    public function __construct(private readonly Transport $transport)
    {
    }

    /**
     * The services of one carrier (e.g. 'sendeo'), or of all carriers when $carrierId is null.
     *
     * @return list<array<string, mixed>>
     */
    public function list(?string $carrierId = null): array
    {
        $path = '/carrier-services';
        if ($carrierId !== null && $carrierId !== '') {
            $path .= '?carrier_id=' . rawurlencode($carrierId);
        }
        return $this->transport->list('GET', $path);
    }
}
