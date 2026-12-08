<?php

declare(strict_types=1);

namespace Shipink\Http;

use Shipink\Exception\ConnectionException;
use Shipink\Exception\TimeoutException;

/** Sends one HTTP request. Implement it to route the SDK through your own HTTP client. */
interface Sender
{
    /**
     * @param array<string, string> $headers
     * @param float $timeout seconds for the whole exchange
     *
     * @throws TimeoutException when the request was sent but no answer came in time
     * @throws ConnectionException when the API could not be reached or the connection broke
     */
    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): Response;
}
