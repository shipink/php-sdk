<?php

declare(strict_types=1);

namespace Shipink\Resource;

use Shipink\Internal\Transport;
use Shipink\Page;

/** Orders. An order must exist before a shipment can be created for it. */
final class Orders
{
    /** @internal */
    public function __construct(private readonly Transport $transport)
    {
    }

    /** One page of orders. Pages start at 1; limit is at most 100. */
    public function list(int $page = 1, int $limit = 10): Page
    {
        return $this->transport->page('/orders', $page, $limit);
    }

    /**
     * Every order; the pages are fetched as you iterate.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function all(): \Generator
    {
        return $this->transport->all('/orders');
    }

    /** @return array<string, mixed> */
    public function get(string $orderId): array
    {
        return $this->transport->one('GET', Transport::id('/orders', $orderId));
    }

    /**
     * customer, items, currency and price are required.
     *
     * @param array<string, mixed> $order
     * @return array<string, mixed>
     */
    public function create(array $order): array
    {
        return $this->transport->one('POST', '/orders', $order);
    }

    /**
     * Only the fields you send are changed.
     *
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    public function update(string $orderId, array $changes): array
    {
        return $this->transport->one('PUT', Transport::id('/orders', $orderId), $changes);
    }

    public function delete(string $orderId): void
    {
        $this->transport->delete(Transport::id('/orders', $orderId));
    }
}
