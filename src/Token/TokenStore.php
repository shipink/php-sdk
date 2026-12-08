<?php

declare(strict_types=1);

namespace Shipink\Token;

/**
 * Keeps the token between PHP requests. Without one, every PHP request that calls Shipink signs in
 * again. Implement it over whatever you have (APCu, Redis, your framework's cache).
 */
interface TokenStore
{
    /**
     * @return array{access: ?string, refresh: ?string, expires_at: float}|null
     */
    public function load(string $key): ?array;

    /**
     * @param array{access: ?string, refresh: ?string, expires_at: float} $token
     */
    public function save(string $key, array $token): void;
}
