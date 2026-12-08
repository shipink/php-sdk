<?php

declare(strict_types=1);

namespace Shipink\Token;

/**
 * Keeps the token in a file that only the PHP user can read. Point it at a directory that is not
 * served over the web.
 */
final class FileTokenStore implements TokenStore
{
    private readonly string $directory;

    public function __construct(?string $directory = null)
    {
        $this->directory = rtrim($directory ?? sys_get_temp_dir(), '/\\');
    }

    public function load(string $key): ?array
    {
        $raw = @file_get_contents($this->path($key));
        if ($raw === false) {
            return null;
        }
        $token = json_decode($raw, true);
        if (!is_array($token) || !isset($token['expires_at'])) {
            return null;
        }
        return [
            'access' => isset($token['access']) ? (string) $token['access'] : null,
            'refresh' => isset($token['refresh']) ? (string) $token['refresh'] : null,
            'expires_at' => (float) $token['expires_at'],
        ];
    }

    public function save(string $key, array $token): void
    {
        // Written beside the target and renamed, so a reader never sees half a file.
        $temporary = @tempnam($this->directory, 'shipink');
        if ($temporary === false) {
            return; // a token that cannot be kept is only slower, not an error
        }
        @chmod($temporary, 0600);
        if (@file_put_contents($temporary, json_encode($token)) === false || !@rename($temporary, $this->path($key))) {
            @unlink($temporary);
        }
    }

    private function path(string $key): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . 'shipink-token-' . $key . '.json';
    }
}
