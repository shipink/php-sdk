<?php

declare(strict_types=1);

namespace Shipink\Resource;

use Shipink\Internal\Transport;
use Shipink\Page;

/** Shipments and their labels. */
final class Shipments
{
    /** @internal */
    public function __construct(private readonly Transport $transport)
    {
    }

    /** One page of shipments. Pages start at 1; limit is at most 100. */
    public function list(int $page = 1, int $limit = 10): Page
    {
        return $this->transport->page('/shipments', $page, $limit);
    }

    /**
     * Every shipment; the pages are fetched as you iterate.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function all(): \Generator
    {
        return $this->transport->all('/shipments');
    }

    /** @return array<string, mixed> */
    public function get(string $shipmentId): array
    {
        return $this->transport->one('GET', Transport::id('/shipments', $shipmentId));
    }

    /**
     * Creates a shipment and its label. It waits for the carrier and can take up to 45 seconds.
     * order_id, carrier_service_id, carrier_account_id, warehouse_id and packages are required.
     *
     * It is not idempotent. It is repeated automatically only when the API says no shipment was created
     * (ApiException::isRetryable). If it ends in a TimeoutException or a ConnectionException, the
     * shipment may exist: look for your order in list() before sending it again, or you may buy a
     * second label.
     *
     * @param array<string, mixed> $shipment
     * @param string|null $labelLanguage 'tr' or 'en'
     * @return array<string, mixed>
     */
    public function create(array $shipment, ?string $labelLanguage = null): array
    {
        return $this->transport->one('POST', '/shipments', $shipment, $this->transport->shipmentTimeout, $labelLanguage);
    }

    /**
     * Cancels a shipment. Only pending or cancelled shipments can be deleted; one that was handed to
     * the carrier or delivered answers INVALID_INPUT.
     */
    public function delete(string $shipmentId): void
    {
        $this->transport->delete(Transport::id('/shipments', $shipmentId));
    }
}
