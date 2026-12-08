<?php

declare(strict_types=1);

namespace Shipink\Token;

/**
 * Keeps the token in a file that only the PHP user can read.
 *
 * Give it a directory of your own that is not served over the web and that other users of the
 * machine cannot write to. A shared directory such as /tmp is not safe: someone else could put a
 * token file of theirs there before you do.
 */
final class FileTokenStore implements TokenStore
{
    private readonly string $directory;

    public function __construct(string $directory)
    {
        $directory = rtrim($directory, '/\\');
        if ($directory === '') {
            throw new \InvalidArgumentException('Shipink: FileTokenStore needs a directory.');
        }
        $this->directory = $directory;
    }

    public function load(string $key): ?array
    {
        $path = $this->path($key);
        if (!$this->isOurs($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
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
        // tempnam() would quietly use the system's temporary directory instead.
        if (!is_dir($this->directory) || !is_writable($this->directory)) {
            return; // a token that cannot be kept is only slower, not an error
        }

        // Written beside the target and renamed, so a reader never sees half a file.
        $temporary = @tempnam($this->directory, 'shipink');
        if ($temporary === false) {
            return;
        }
        if (realpath(dirname($temporary)) !== realpath($this->directory)) {
            @unlink($temporary);
            return;
        }
        @chmod($temporary, 0600);
        if (@file_put_contents($temporary, json_encode($token)) === false || !@rename($temporary, $this->path($key))) {
            @unlink($temporary);
        }
    }

    /** A file somebody else put there, or a link to somewhere else, is not read. */
    private function isOurs(string $path): bool
    {
        if (is_link($path) || !is_file($path)) {
            return false;
        }
        if (function_exists('posix_geteuid')) {
            return @fileowner($path) === posix_geteuid();
        }
        return true; // Windows: no owner to compare
    }

    private function path(string $key): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . 'shipink-token-' . $key . '.json';
    }
}
