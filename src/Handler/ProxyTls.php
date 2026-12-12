<?php

declare(strict_types=1);

namespace GuzzleHttp\Handler;

use GuzzleHttp\Exception\InvalidArgumentException;

/**
 * @internal
 */
final class ProxyTls
{
    private function __construct()
    {
    }

    /**
     * @param mixed $proxyTls
     *
     * @return array{verify?: bool|string}
     *
     * @throws InvalidArgumentException
     */
    public static function normalize($proxyTls): array
    {
        if (!\is_array($proxyTls)) {
            throw new InvalidArgumentException('Invalid proxy_tls request option: an array is required');
        }

        foreach ($proxyTls as $key => $value) {
            if ($key !== 'verify') {
                throw new InvalidArgumentException('Invalid proxy_tls request option: unknown key provided');
            }

            if (!\is_bool($value) && !\is_string($value)) {
                throw new InvalidArgumentException('Invalid proxy_tls request option: verify must be a boolean or a string');
            }
        }

        return $proxyTls;
    }
}
