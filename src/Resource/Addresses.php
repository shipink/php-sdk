<?php

declare(strict_types=1);

namespace Shipink\Resource;

use Shipink\Internal\Transport;
use Shipink\Page;

/** The address book: saved customer and recipient addresses. */
final class Addresses
{
    /** @internal */
    public function __construct(private readonly Transport $transport)
    {
    }

    /**
     * One page of the address book. Pages start at 1; limit is at most 100.
     *
     * @param string|null $phone the main phone number
     * @param string|null $email the main e-mail address
     */
    public function list(int $page = 1, int $limit = 10, ?string $name = null, ?string $phone = null, ?string $email = null): Page
    {
        return $this->transport->page('/addresses', $page, $limit, compact('name', 'phone', 'email'));
    }

    /**
     * Every entry that matches; the pages are fetched as you iterate.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function all(?string $name = null, ?string $phone = null, ?string $email = null): \Generator
    {
        return $this->transport->all('/addresses', compact('name', 'phone', 'email'));
    }

    /** @return array<string, mixed> */
    public function get(string $addressId): array
    {
        return $this->transport->one('GET', Transport::id('/addresses', $addressId));
    }

    /**
     * name and an address with street, city, state and country_code are required.
     *
     * @param array<string, mixed> $address
     * @return array<string, mixed>
     */
    public function create(array $address): array
    {
        return $this->transport->one('POST', '/addresses', $address);
    }

    /**
     * Only the fields you send are changed.
     *
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    public function update(string $addressId, array $changes): array
    {
        return $this->transport->one('PUT', Transport::id('/addresses', $addressId), $changes);
    }

    public function delete(string $addressId): void
    {
        $this->transport->delete(Transport::id('/addresses', $addressId));
    }
}
