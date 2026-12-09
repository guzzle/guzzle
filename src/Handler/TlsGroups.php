<?php

declare(strict_types=1);

namespace GuzzleHttp\Handler;

use GuzzleHttp\Exception\InvalidArgumentException;
use GuzzleHttp\Psr7;

/**
 * @internal
 */
final class TlsGroups
{
    /**
     * IANA TLS Supported Groups names, in lower case, mapped to the spelling
     * that every OpenSSL release with the group accepts. Only known names are
     * let through, because an OpenSSL group list can also hold syntax that
     * falls back to other groups.
     */
    private const OPENSSL_NAMES = [
        'mlkem1024' => 'MLKEM1024',
        'mlkem512' => 'MLKEM512',
        'mlkem768' => 'MLKEM768',
        'secp256r1' => 'P-256',
        'secp256r1mlkem768' => 'SecP256r1MLKEM768',
        'secp384r1' => 'P-384',
        'secp384r1mlkem1024' => 'SecP384r1MLKEM1024',
        'secp521r1' => 'P-521',
        'x25519' => 'X25519',
        'x25519mlkem768' => 'X25519MLKEM768',
        'x448' => 'X448',
    ];

    private function __construct()
    {
    }

    /**
     * @param mixed $groups
     *
     * @return string[] the groups as OpenSSL names them
     *
     * @throws InvalidArgumentException
     */
    public static function normalize($groups): array
    {
        if (!\is_array($groups) || $groups === []) {
            throw new InvalidArgumentException('Invalid crypto_groups request option: a non-empty list of group names is required');
        }

        $normalized = [];

        foreach ($groups as $group) {
            $name = \is_string($group) ? self::OPENSSL_NAMES[Psr7\Utils::asciiToLower($group)] ?? null : null;
            if ($name === null) {
                throw new InvalidArgumentException('Invalid crypto_groups request option: unknown group provided');
            }

            $normalized[$name] = true;
        }

        return \array_keys($normalized);
    }

    /**
     * @param mixed $max
     *
     * @throws InvalidArgumentException
     */
    public static function assertRange($max): void
    {
        if ($max !== null && TlsVersion::ordinal('crypto_method_max', $max) < 13) {
            throw new InvalidArgumentException('Invalid crypto_method_max request option: crypto_groups requires TLS 1.3');
        }
    }
}
