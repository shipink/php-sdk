<?php

declare(strict_types=1);

namespace Shipink\Resource;

use Shipink\Internal\Transport;

/** Shipping prices. */
final class Rates
{
    /** @internal */
    public function __construct(private readonly Transport $transport)
    {
    }

    /**
     * Prices from the carriers available for these packages and this recipient. warehouse_id,
     * recipient and packages are required. Prices exclude VAT, and a price of 0 means "no price for
     * this route" (Util::hasPrice).
     *
     * @param array<string, mixed> $request
     * @return list<array<string, mixed>>
     */
    public function calculate(array $request): array
    {
        return $this->transport->list('POST', '/rates', $request);
    }
}
