<?php

declare(strict_types=1);

namespace Shipink;

/** The error codes the API documents (ApiException::$errorCode). */
final class ErrorCode
{
    public const INVALID_INPUT = 'INVALID_INPUT';
    public const NOT_FOUND = 'NOT_FOUND';

    /** One of your own carrier accounts has wrong credentials; the message names the carrier. */
    public const CREDENTIALS_INVALID = 'CREDENTIALS_INVALID';

    /** The carrier is unreachable. No shipment was created and any charge was reverted. */
    public const CARRIER_UNAVAILABLE = 'CARRIER_UNAVAILABLE';

    /** The carrier did not answer in time. No shipment was created and any charge was reverted. */
    public const SHIPMENT_CARRIER_REQUEST_TIMEOUT = 'SHIPMENT_CARRIER_REQUEST_TIMEOUT';

    private function __construct()
    {
    }
}
