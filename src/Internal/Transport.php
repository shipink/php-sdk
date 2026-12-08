<?php

declare(strict_types=1);

namespace Shipink\Internal;

use Shipink\Exception\ApiException;
use Shipink\Exception\AuthException;
use Shipink\Exception\ConnectionException;
use Shipink\Exception\ShipinkException;
use Shipink\Exception\TimeoutException;
use Shipink\Http\Response;
use Shipink\Http\Sender;
use Shipink\Page;
use Shipink\Token\TokenStore;

/**
 * Everything between a resource method and the wire: token, time limit, retries, decoding.
 *
 * @internal
 */
final class Transport
{
    public const VERSION = '0.1.0';

    private ?string $access = null;
    private ?string $refresh = null;
    private float $expiresAt = 0.0;
    private bool $loaded = false;
    private readonly string $storeKey;

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    /** @var \Closure(float): void */
    private readonly \Closure $sleep;

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $username,
        private readonly string $password,
        private readonly float $timeout,
        public readonly float $shipmentTimeout,
        private readonly int $maxRetries,
        private readonly Sender $sender,
        private readonly ?TokenStore $store,
        ?callable $clock,
        ?callable $sleep,
    ) {
        $this->storeKey = hash('sha256', $baseUrl . '|' . $username);
        $this->clock = $clock !== null ? $clock(...) : static fn (): float => microtime(true);
        $this->sleep = $sleep !== null
            ? $sleep(...)
            : static function (float $seconds): void {
                usleep((int) round($seconds * 1_000_000));
            };
    }

    // ─── What the resources call ────────────────────────────────────────────

    /**
     * For calls that must return an object.
     *
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    public function one(string $method, string $path, ?array $body = null, ?float $timeout = null, ?string $language = null): array
    {
        [$data] = $this->send($method, $path, $body, $timeout, $language);
        if (!is_array($data)) {
            throw new ApiException(200, null, "Shipink answered $path without data.");
        }
        return $data;
    }

    /**
     * @param array<string, mixed>|null $body
     * @return list<array<string, mixed>>
     */
    public function list(string $method, string $path, ?array $body = null): array
    {
        [$data] = $this->send($method, $path, $body);
        return is_array($data) ? array_values($data) : [];
    }

    public function delete(string $path): void
    {
        $this->send('DELETE', $path);
    }

    /**
     * @param array<string, string|null> $filter
     */
    public function page(string $path, int $page, int $limit, array $filter = []): Page
    {
        if ($page < 1) {
            throw new \InvalidArgumentException('Shipink: pages start at 1.');
        }
        if ($limit < 1 || $limit > 100) {
            throw new \InvalidArgumentException('Shipink: limit must be between 1 and 100.');
        }
        $query = ['page' => $page, 'limit' => $limit];
        foreach ($filter as $name => $value) {
            if ($value !== null && $value !== '') {
                $query[$name] = $value;
            }
        }
        [$data, $total] = $this->send('GET', $path . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        return new Page(is_array($data) ? array_values($data) : [], $total, $page, $limit);
    }

    /**
     * Walks every page, fetching each one when the iteration reaches it.
     *
     * @param array<string, string|null> $filter
     * @return \Generator<int, array<string, mixed>>
     */
    public function all(string $path, array $filter = []): \Generator
    {
        for ($number = 1; ; $number++) {
            $page = $this->page($path, $number, 100, $filter);
            foreach ($page->items as $item) {
                yield $item;
            }
            if (!$page->hasMore()) {
                return;
            }
        }
    }

    public static function id(string $path, string $value): string
    {
        if ($value === '') {
            throw new \InvalidArgumentException("Shipink: an id is required for $path.");
        }
        return $path . '/' . rawurlencode($value);
    }

    // ─── One API call ───────────────────────────────────────────────────────

    /**
     * @param array<string, mixed>|null $body
     * @return array{0: mixed, 1: ?int} the data and, for lists, the total
     */
    private function send(string $method, string $path, ?array $body = null, ?float $timeout = null, ?string $language = null): array
    {
        $payload = $body === null ? null : self::encode($body);
        $timeout ??= $this->timeout;

        $isRead = $method === 'GET';
        $reauthenticated = false;

        for ($attempt = 0; ; $attempt++) {
            $access = $this->accessToken();

            try {
                $response = $this->roundTrip($method, $path, $access, $payload, $timeout, $language);
            } catch (ConnectionException $e) {
                // A read that failed on the network is always safe to repeat. A timeout is not repeated.
                if ($isRead && $attempt < $this->maxRetries) {
                    $this->pause($attempt);
                    continue;
                }
                throw $e;
            }

            if ($response->status === 401 && !$reauthenticated) {
                // The token was rejected before its time: get a new one and try once more.
                $reauthenticated = true;
                $this->invalidate($access);
                $attempt--;
                continue;
            }

            $parsed = self::parse($response->body);
            // Answers are wrapped as {success, meta, data}. The docs show some of them unwrapped,
            // so a body that is not a wrapper is the data itself.
            $wrapped = is_array($parsed) && !array_is_list($parsed)
                && (array_key_exists('success', $parsed) || array_key_exists('meta', $parsed) || array_key_exists('data', $parsed));
            $failed = $wrapped && ($parsed['success'] ?? null) === false;

            if ($response->status >= 200 && $response->status < 300 && !$failed) {
                if ($parsed === null && !in_array(trim($response->body), ['', 'null'], true)) {
                    // A proxy's HTML page with a 200, for example.
                    throw new ApiException(
                        $response->status,
                        null,
                        "Shipink answered $path with something that is not JSON.",
                        [],
                        self::snippet($response->body),
                    );
                }
                if (!$wrapped) {
                    return [$parsed, null];
                }
                $total = $parsed['meta']['total'] ?? null;
                return [$parsed['data'] ?? null, is_int($total) ? $total : null];
            }

            $error = self::readError($response, $parsed);
            $gateway = in_array($response->status, [502, 503, 504], true);
            if ($attempt < $this->maxRetries && ($error->isRetryable() || ($isRead && $gateway))) {
                $this->pause($attempt);
                continue;
            }
            throw $error;
        }
    }

    private function roundTrip(string $method, string $path, ?string $access, ?string $payload, float $timeout, ?string $language): Response
    {
        $headers = ['Accept' => 'application/json', 'User-Agent' => 'shipink-php/' . self::VERSION];
        if ($payload !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        if ($access !== null) {
            $headers['Authorization'] = 'Bearer ' . $access;
        }
        if ($language !== null && $language !== '') {
            $headers['X-Language'] = $language;
        }

        try {
            return $this->sender->send($method, $this->baseUrl . $path, $headers, $payload, $timeout);
        } catch (TimeoutException $e) {
            throw TimeoutException::for($method, $path, $timeout);
        }
    }

    private function pause(int $attempt): void
    {
        ($this->sleep)((float) (2 ** $attempt)); // 1 s, 2 s, ...
    }

    // ─── Token ──────────────────────────────────────────────────────────────

    /** Logs in once, keeps the token, and renews it shortly before it expires. */
    private function accessToken(): string
    {
        if (!$this->loaded) {
            $this->loaded = true;
            $kept = $this->store?->load($this->storeKey);
            if ($kept !== null) {
                $this->access = $kept['access'];
                $this->refresh = $kept['refresh'];
                $this->expiresAt = $kept['expires_at'];
            }
        }
        $current = $this->access;
        if ($current !== null && ($this->clock)() < $this->expiresAt) {
            return $current;
        }

        $token = null;
        if ($this->refresh !== null) {
            try {
                $token = $this->requestToken(['refresh_token' => $this->refresh]);
            } catch (AuthException) {
                $token = null; // the refresh token expired too: full login
                $this->refresh = null; // do not offer it again
            }
        }
        $token ??= $this->requestToken(['username' => $this->username, 'password' => $this->password]);

        $lifetime = $token['expires_in'] ?? 0;
        if (!is_numeric($lifetime) || $lifetime <= 0) {
            $lifetime = 300;
        }
        $margin = min(60, $lifetime / 2); // renew a little early

        $renewed = (string) $token['access_token'];
        $this->access = $renewed;
        $this->refresh = isset($token['refresh_token']) ? (string) $token['refresh_token'] : null;
        $this->expiresAt = ($this->clock)() + $lifetime - $margin;
        $this->keep();
        return $renewed;
    }

    /** Called when the API rejected a token: the next call gets a new one. */
    private function invalidate(string $access): void
    {
        if ($this->access === $access) {
            $this->access = null;
            $this->expiresAt = 0.0;
            $this->keep();
        }
    }

    private function keep(): void
    {
        $this->store?->save($this->storeKey, [
            'access' => $this->access,
            'refresh' => $this->refresh,
            'expires_at' => $this->expiresAt,
        ]);
    }

    /**
     * @param array<string, string> $payload
     * @return array<string, mixed>
     */
    private function requestToken(array $payload): array
    {
        $response = $this->roundTrip('POST', '/token', null, self::encode($payload), $this->timeout, null);

        $parsed = self::parse($response->body);
        $body = is_array($parsed) ? $parsed : [];
        $token = is_array($body['data'] ?? null) ? $body['data'] : $body;
        if ($response->status >= 200 && $response->status < 300 && !empty($token['access_token'])) {
            return $token;
        }

        // /token speaks OAuth: {"error": "invalid_grant", "error_description": "..."}.
        $meta = is_array($body['meta'] ?? null) ? $body['meta'] : [];
        // Only these say the credentials were turned down. A 5xx or 429 says nothing about them.
        $rejected = in_array($response->status, [400, 401, 403], true);
        $code = self::text($body['error'] ?? null) ?? self::text($meta['code'] ?? null);
        $message = self::text($body['error_description'] ?? null)
            ?? self::text($meta['message'] ?? null)
            ?? self::text($body['message'] ?? null)
            ?? "Shipink login failed with HTTP {$response->status}.";
        $raw = self::snippet($response->body);
        throw $rejected
            ? new AuthException($response->status, $code, $message, [], $raw)
            : new ApiException($response->status, $code, $message, [], $raw);
    }

    // ─── Small helpers ──────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $body
     */
    private static function encode(array $body): string
    {
        if ($body === []) {
            return '{}'; // PHP would write an empty array as []
        }
        try {
            return json_encode(
                $body,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION,
            );
        } catch (\JsonException $e) {
            throw new ShipinkException('The request could not be encoded: ' . $e->getMessage(), 0, $e);
        }
    }

    private static function parse(string $body): mixed
    {
        if ($body === '') {
            return null;
        }
        return json_decode($body, true); // null for gateway error pages, which are not JSON
    }

    private static function readError(Response $response, mixed $parsed): ApiException
    {
        $body = is_array($parsed) ? $parsed : [];
        $meta = is_array($body['meta'] ?? null) ? $body['meta'] : [];

        $details = [];
        foreach (is_array($meta['details'] ?? null) ? $meta['details'] : [] as $detail) {
            if (is_array($detail)) {
                $details[] = [
                    'field' => (string) ($detail['field'] ?? ''),
                    'error' => (string) ($detail['error'] ?? ''),
                ];
            }
        }

        return new ApiException(
            $response->status,
            self::text($meta['code'] ?? null) ?? self::text($body['error'] ?? null),
            self::text($meta['message'] ?? null)
                ?? self::text($body['message'] ?? null)
                ?? self::text($body['error_description'] ?? null)
                ?? "Shipink request failed with HTTP {$response->status}.",
            $details,
            self::snippet($response->body),
        );
    }

    private static function text(mixed $value): ?string
    {
        return is_scalar($value) && !is_bool($value) && (string) $value !== '' ? (string) $value : null;
    }

    private static function snippet(string $body): ?string
    {
        return $body === '' ? null : substr($body, 0, 2048);
    }
}
