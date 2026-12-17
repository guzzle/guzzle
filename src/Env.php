<?php

declare(strict_types=1);

namespace GuzzleHttp;

/**
 * Reads configuration from the process environment.
 *
 * Intentionally separate from Handler\ProxyEnv, which has different
 * lookup semantics.
 *
 * @internal
 */
final class Env
{
    private function __construct()
    {
    }

    public static function get(string $name): ?string
    {
        // HTTP servers put request headers in $_SERVER under "HTTP_" names.
        $source = \str_starts_with($name, 'HTTP_') ? $_ENV : $_SERVER;

        if (isset($source[$name])) {
            return (string) $source[$name];
        }

        if (\PHP_SAPI === 'cli' && ($value = \getenv($name)) !== false && $value !== null) {
            return (string) $value;
        }

        return null;
    }
}
