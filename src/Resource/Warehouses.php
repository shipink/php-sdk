<?php

declare(strict_types=1);

namespace Shipink\Resource;

use Shipink\Internal\Transport;
use Shipink\Page;

/** Warehouses: the addresses you ship from. */
final class Warehouses
{
    /** @internal */
    public function __construct(private readonly Transport $transport)
    {
    }

    /** One page of warehouses. Pages start at 1; limit is at most 100. */
    public function list(int $page = 1, int $limit = 10): Page
    {
        return $this->transport->page('/warehouses', $page, $limit);
    }

    /**
     * Every warehouse; the pages are fetched as you iterate.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function all(): \Generator
    {
        return $this->transport->all('/warehouses');
    }

    /** @return array<string, mixed> */
    public function get(string $warehouseId): array
    {
        return $this->transport->one('GET', Transport::id('/warehouses', $warehouseId));
    }

    /**
     * name, person_name, phone and address are required.
     *
     * @param array<string, mixed> $warehouse
     * @return array<string, mixed>
     */
    public function create(array $warehouse): array
    {
        return $this->transport->one('POST', '/warehouses', $warehouse);
    }

    /**
     * Only the fields you send are changed.
     *
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    public function update(string $warehouseId, array $changes): array
    {
        return $this->transport->one('PUT', Transport::id('/warehouses', $warehouseId), $changes);
    }

    public function delete(string $warehouseId): void
    {
        $this->transport->delete(Transport::id('/warehouses', $warehouseId));
    }
}
