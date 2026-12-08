<?php

declare(strict_types=1);

namespace Shipink\Exception;

use Shipink\ErrorCode;

/** An error answer from the API. */
class ApiException extends ShipinkException
{
    /**
     * @param int $status the HTTP status
     * @param string|null $errorCode stable and machine-readable (see ErrorCode). Branch on it, not on
     *                               the message, which is localized. Null when the answer carried none.
     * @param list<array{field: string, error: string}> $details the field errors
     * @param string|null $body the start of the raw answer, for diagnostics
     */
    public function __construct(
        public readonly int $status,
        public readonly ?string $errorCode,
        string $message,
        public readonly array $details = [],
        public readonly ?string $body = null,
    ) {
        parent::__construct($message, $status);
    }

    /** True when the API says nothing happened and the same request can be sent again. */
    public function isRetryable(): bool
    {
        return $this->errorCode === ErrorCode::CARRIER_UNAVAILABLE
            || $this->errorCode === ErrorCode::SHIPMENT_CARRIER_REQUEST_TIMEOUT;
    }

    /** The carrier's own message when the error came from the carrier, else null. Worth showing to the user. */
    public function carrierError(): ?string
    {
        foreach ($this->details as $detail) {
            if ($detail['field'] === 'carrier_error') {
                return $detail['error'];
            }
        }
        return null;
    }
}
