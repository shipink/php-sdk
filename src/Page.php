<?php

declare(strict_types=1);

namespace Shipink;

/** One page of a list. */
final class Page
{
    /**
     * @param list<array<string, mixed>> $items
     * @param int|null $total items across all pages; null when the API does not report it
     */
    public function __construct(
        public readonly array $items,
        public readonly ?int $total,
        public readonly int $page,
        public readonly int $limit,
    ) {
    }

    /** Whether another page follows. */
    public function hasMore(): bool
    {
        if ($this->items === []) {
            return false;
        }
        return $this->total !== null
            ? $this->page * $this->limit < $this->total
            : count($this->items) >= $this->limit;
    }
}
