<?php

declare(strict_types=1);

namespace Shipink\Resource;

use Shipink\Internal\Transport;
use Shipink\Page;

/** The carrier accounts linked to your Shipink account. */
final class CarrierAccounts
{
    /** @internal */
    public function __construct(private readonly Transport $transport)
    {
    }

    /** One page of carrier accounts. Pages start at 1; limit is at most 100. */
    public function list(int $page = 1, int $limit = 10): Page
    {
        return $this->transport->page('/carrier-accounts', $page, $limit);
    }

    /**
     * Every carrier account; the pages are fetched as you iterate.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function all(): \Generator
    {
        return $this->transport->all('/carrier-accounts');
    }
}
