<?php

declare(strict_types=1);

namespace Shipink\Tests;

use Shipink\Client;
use Shipink\Http\Response;
use Shipink\Http\Sender;
use Shipink\Token\TokenStore;

/** Plays Shipink in memory, with a clock and a sleep the tests control. */
final class FakeApi implements Sender
{
    /** @var list<array{method: string, path: string, token: ?string, body: ?string, language: ?string, timeout: float}> */
    public array $calls = [];

    /** @var list<float> */
    public array $delays = [];

    public float $now = 1000.0;

    /** Answers /token; null (or a null answer) means "issue the next token". */
    public ?\Closure $token = null;

    private int $issued = 0;

    /**
     * @param \Closure(array<string, mixed>): array{0: int, 1: string} $handler
     */
    public function __construct(public \Closure $handler)
    {
    }

    public static function always(int $status, string $body): self
    {
        return new self(static fn (): array => [$status, $body]);
    }

    public function client(?TokenStore $tokenStore = null, int $maxRetries = 2, float $timeout = 30.0): Client
    {
        return new Client(
            'user@example.com',
            'secret',
            environment: 'test',
            timeout: $timeout,
            maxRetries: $maxRetries,
            sender: $this,
            tokenStore: $tokenStore,
            clock: fn (): float => $this->now,
            sleep: function (float $seconds): void {
                $this->delays[] = $seconds;
            },
        );
    }

    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): Response
    {
        $authorization = $headers['Authorization'] ?? null;
        $call = [
            'method' => $method,
            'path' => substr($url, strlen('https://api.dev.shipink.io')),
            'token' => $authorization === null ? null : str_replace('Bearer ', '', $authorization),
            'body' => $body,
            'language' => $headers['X-Language'] ?? null,
            'timeout' => $timeout,
        ];
        $this->calls[] = $call;

        if ($call['path'] === '/token') {
            $answer = $this->token !== null ? ($this->token)($call) : null;
            if ($answer === null) {
                $n = ++$this->issued;
                $answer = [200, "{\"access_token\":\"access-$n\",\"refresh_token\":\"refresh-$n\",\"expires_in\":3600}"];
            }
        } else {
            $answer = ($this->handler)($call);
        }
        return new Response($answer[0], $answer[1]);
    }

    /** @return list<array<string, mixed>> */
    public function apiCalls(): array
    {
        return array_values(array_filter($this->calls, static fn (array $c): bool => $c['path'] !== '/token'));
    }

    /** @return list<array<string, mixed>> */
    public function tokenCalls(): array
    {
        return array_values(array_filter($this->calls, static fn (array $c): bool => $c['path'] === '/token'));
    }
}
