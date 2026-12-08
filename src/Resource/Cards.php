<?php

declare(strict_types=1);

namespace Shipink\Resource;

use Shipink\Internal\Transport;
use Shipink\Page;

/** Payment cards. A card id is needed to create shipments on Shipink agreements. */
final class Cards
{
    /** @internal */
    public function __construct(private readonly Transport $transport)
    {
    }

    /** One page of cards. Pages start at 1; limit is at most 100. */
    public function list(int $page = 1, int $limit = 10): Page
    {
        return $this->transport->page('/cards', $page, $limit);
    }

    /**
     * Every card; the pages are fetched as you iterate.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function all(): \Generator
    {
        return $this->transport->all('/cards');
    }
}
