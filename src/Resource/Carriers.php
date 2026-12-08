<?php

declare(strict_types=1);

namespace Shipink\Resource;

use Shipink\Internal\Transport;

/** The carriers available in Shipink. */
final class Carriers
{
    /** @internal */
    public function __construct(private readonly Transport $transport)
    {
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        return $this->transport->list('GET', '/carriers');
    }
}
