<?php

declare(strict_types=1);

namespace Shipink;

/** Tracking status codes ($tracking['status']['code']). */
final class TrackingStatus
{
    /** Created, not yet handed to the carrier. */
    public const PENDING = 'pending';

    /** Handed to the carrier. */
    public const IN_TRANSIT = 'in-transit';

    /** Out for delivery. */
    public const IN_DELIVERY = 'in-delivery';

    /** An attempt failed or it waits at a branch; delivery continues. */
    public const DELAYED = 'delayed';

    public const DELIVERED = 'delivered';

    /** Lost or cannot be delivered to either party (final). */
    public const UNDELIVERED = 'undelivered';

    public const RETURNED = 'returned';
    public const CANCELED = 'canceled';

    /** Carrier status not yet mapped. */
    public const UNKNOWN = 'unknown';

    private function __construct()
    {
    }
}
