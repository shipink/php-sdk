<?php

declare(strict_types=1);

namespace Shipink\Exception;

/**
 * The SDK's time limit ran out. The request is never repeated automatically, because it may have been
 * processed: check before sending it again.
 */
class TimeoutException extends ShipinkException
{
    public static function for(string $method, string $path, float $timeout): self
    {
        return new self(sprintf(
            'No answer to %s %s within %s s; the request may still have been processed, check before sending it again.',
            $method,
            $path,
            rtrim(rtrim(number_format($timeout, 3, '.', ''), '0'), '.'),
        ));
    }
}
