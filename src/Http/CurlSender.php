<?php

declare(strict_types=1);

namespace Shipink\Http;

use Shipink\Exception\ConnectionException;
use Shipink\Exception\TimeoutException;

/** The default sender. It keeps one curl handle, so connections are reused between calls. */
final class CurlSender implements Sender
{
    private ?\CurlHandle $handle = null;

    /**
     * @param array<int, mixed> $curlOptions extra CURLOPT_* settings, e.g. [CURLOPT_PROXY => '...']
     */
    public function __construct(
        private readonly float $connectTimeout = 10.0,
        private readonly array $curlOptions = [],
    ) {
    }

    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): Response
    {
        if ($this->handle === null) {
            $this->handle = curl_init();
        } else {
            curl_reset($this->handle); // keeps the open connections
        }

        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $lines[] = 'Expect:'; // no "100-continue" round trip on larger bodies

        // What the request itself needs comes first, so $curlOptions cannot replace it.
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
        ] + $this->curlOptions + [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_TIMEOUT_MS => max(1, (int) round($timeout * 1000)),
            CURLOPT_CONNECTTIMEOUT_MS => max(1, (int) round(min($this->connectTimeout, $timeout) * 1000)),
            CURLOPT_ENCODING => '', // gzip when the server offers it
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($this->handle, $options);

        $answer = curl_exec($this->handle);
        if (!is_string($answer)) {
            $errno = curl_errno($this->handle);
            $error = curl_error($this->handle);
            // Zero only while the connection is still coming up. The connect time cannot tell:
            // it is zero too when a connection is reused.
            $sent = curl_getinfo($this->handle, CURLINFO_PRETRANSFER_TIME) > 0;
            if ($errno === CURLE_OPERATION_TIMEDOUT && $sent) {
                throw new TimeoutException($error);
            }
            throw new ConnectionException(sprintf('Shipink %s %s failed: %s', $method, $url, $error), $errno);
        }
        return new Response((int) curl_getinfo($this->handle, CURLINFO_RESPONSE_CODE), $answer);
    }
}
