<?php

declare(strict_types=1);

namespace GuzzleHttp\Handler;

use GuzzleHttp\Psr7;

/**
 * @internal
 */
final class HeaderProcessor
{
    private function __construct()
    {
    }

    /**
     * Returns the HTTP version, status code, reason phrase, and headers.
     *
     * @param string[] $headers
     *
     * @return array{0:string, 1:int, 2:?string, 3:array}
     *
     * @throws \RuntimeException
     */
    public static function parseHeaders(
        #[\SensitiveParameter]
        array $headers
    ): array {
        if ($headers === []) {
            throw new \RuntimeException('Expected a non-empty array of header data');
        }

        $headers = self::getLastHeaderBlock(\array_values($headers));

        $statusLine = \array_shift($headers);
        if ($statusLine === null) {
            throw new \RuntimeException('Expected a non-empty array of header data');
        }

        $parts = \explode(' ', $statusLine, 3);
        $protocol = $parts[0];

        if (!Psr7\Utils::caselessEquals(\substr($protocol, 0, 5), 'HTTP/')) {
            throw new \RuntimeException('HTTP version missing from header data');
        }

        $version = \substr($protocol, 5);

        if (!\preg_match('/^\d+(?:\.\d+)?$/D', $version)) {
            throw new \RuntimeException('HTTP version is invalid');
        }

        $status = $parts[1] ?? null;

        if ($status === null) {
            throw new \RuntimeException('HTTP status code missing from header data');
        }

        if (!\preg_match('/^[1-5]\d{2}$/D', $status)) {
            throw new \RuntimeException('HTTP status code is invalid');
        }

        $reason = isset($parts[2]) ? \rtrim($parts[2], " \t") : null;

        if ($reason !== null && !\preg_match('/^[\x09\x20-\x7E\x80-\xFF]*$/D', $reason)) {
            throw new \RuntimeException('HTTP reason phrase is invalid');
        }

        $lines = [];
        $folds = [];
        $foldable = false;
        foreach ($headers as $header) {
            if ($header === '' || $header[0] === ' ' || $header[0] === "\t") {
                if (!$foldable) {
                    throw new \RuntimeException('HTTP header line is invalid');
                }

                $continuation = \trim($header, " \t");
                if ($continuation !== '') {
                    $folds[\count($lines) - 1][] = $continuation;
                }

                continue;
            }

            // A field name is a token directly followed by the colon.
            if (\preg_match('/^([a-zA-Z0-9\'`#$%&*+.^_|~!-]+):/', $header, $matches) !== 1) {
                throw new \RuntimeException('HTTP header line is invalid');
            }

            // The transport frames the body without the folded part of these.
            $name = Psr7\Utils::asciiToLower($matches[1]);
            $foldable = $name !== 'content-length' && $name !== 'transfer-encoding';
            $lines[] = $header;
        }

        // An obsolete line fold is replaced with a single space. Each line is
        // joined once so that many folds take linear time.
        foreach ($folds as $index => $continuations) {
            $lines[$index] = \rtrim($lines[$index], " \t").' '.\implode(' ', $continuations);
        }

        return [$version, (int) $status, $reason, self::headersFromLines($lines)];
    }

    /**
     * Parses an array of header lines into an associative array of headers.
     *
     * @param iterable $lines Header lines array of strings in the following
     *                        format: "Name: Value"
     */
    public static function headersFromLines(iterable $lines): array
    {
        $headers = [];

        foreach ($lines as $line) {
            $parts = \explode(':', $line, 2);
            $headers[\trim($parts[0], " \n\r\t\0\x0B")][] = isset($parts[1]) ? \trim($parts[1], " \n\r\t\0\x0B") : null;
        }

        return $headers;
    }

    public static function isStatusLineCandidate(string $line): bool
    {
        return \preg_match('/^HTTP\/[0-9]+(?:\.[0-9]+)? [0-9]{3}(?: [^\r\n]*)?(?:\r\n|\r|\n)?$/iD', $line) === 1;
    }

    public static function isValidHeaderFieldLine(string $line): bool
    {
        $parts = \explode(':', $line, 2);

        if (!isset($parts[1])) {
            return false;
        }

        if (!\preg_match('/^[a-zA-Z0-9\'`#$%&*+.^_|~!-]+$/D', $parts[0])) {
            return false;
        }

        return \preg_match('/^[\x20\x09\x21-\x7E\x80-\xFF]*(?:\r\n|\r|\n)?$/D', \trim($parts[1], " \t")) === 1;
    }

    /**
     * Returns a normalized decimal Content-Length, or null when absent.
     *
     * @param string[] $values
     *
     * @throws \RuntimeException when Content-Length is malformed or conflicting.
     */
    public static function parseContentLength(array $values): ?string
    {
        $length = null;

        foreach ($values as $value) {
            foreach (\explode(',', $value) as $part) {
                $part = \trim($part, " \t");
                if (\preg_match('/^[0-9]+$/D', $part) !== 1) {
                    throw new \RuntimeException('value is not a non-negative decimal integer');
                }

                $part = \ltrim($part, '0');
                $part = $part === '' ? '0' : $part;
                if ($length !== null && $part !== $length) {
                    throw new \RuntimeException('values conflict');
                }

                $length = $part;
            }
        }

        if ($length === null) {
            return null;
        }

        return $length;
    }

    public static function contentLengthToInt(?string $length): ?int
    {
        if ($length === null) {
            return null;
        }

        $max = (string) \PHP_INT_MAX;
        if (
            \strlen($length) > \strlen($max)
            || (\strlen($length) === \strlen($max) && \strcmp($length, $max) > 0)
        ) {
            return null;
        }

        return (int) $length;
    }

    public static function assertContentLengthWithinPlatformLimit(?string $length): void
    {
        if ($length === null || self::contentLengthToInt($length) !== null) {
            return;
        }

        throw new \OverflowException('Content-Length exceeds the maximum integer size supported on this platform');
    }

    /**
     * Validates response framing and returns its normalized Content-Length.
     * Returns null when absent or when ordinary body framing does not apply.
     *
     * @param array<string, string[]> $headers
     *
     * @throws \RuntimeException when Content-Length is malformed, conflicting,
     *                           or combined with Transfer-Encoding, or when a
     *                           transfer coding is unsupported or follows
     *                           chunked on the same field line
     */
    public static function validateResponseFraming(
        string $method,
        int $status,
        #[\SensitiveParameter]
        array $headers
    ): ?string {
        if (!self::responseCanHaveBody($method, $status)) {
            return null;
        }

        $normalizedKeys = self::normalizeHeaderKeys($headers);
        $contentLength = self::removeHeader('Content-Length', $headers);

        try {
            $length = self::parseContentLength($contentLength);
        } catch (\RuntimeException $e) {
            throw new \RuntimeException('Invalid Content-Length response header: '.$e->getMessage(), 0, $e);
        }

        if ($length !== null && isset($normalizedKeys['transfer-encoding'])) {
            throw new \RuntimeException('A response must not contain both Content-Length and Transfer-Encoding');
        }

        self::parseTransferEncoding($headers);

        return $length;
    }

    /**
     * Returns whether the response uses the chunked transfer coding.
     *
     * Guzzle never asks for a transfer coding, so like libcurl 8.14 and newer
     * it accepts only identity and chunked, with nothing but chunked after
     * chunked on the same field line. Empty list elements are ignored.
     *
     * @param array<string, string[]> $headers
     *
     * @throws \RuntimeException when a coding is unsupported or follows chunked
     *                           on the same field line
     */
    public static function parseTransferEncoding(
        #[\SensitiveParameter]
        array $headers
    ): bool {
        $chunked = false;

        foreach ($headers as $name => $values) {
            if (!Psr7\Utils::caselessEquals((string) $name, 'Transfer-Encoding')) {
                continue;
            }

            foreach ($values as $value) {
                $afterChunked = false;
                foreach (\explode(',', $value) as $coding) {
                    $coding = \trim($coding, " \t");
                    if ($coding === '') {
                        continue;
                    }

                    if (Psr7\Utils::caselessEquals($coding, 'chunked')) {
                        $chunked = true;
                        $afterChunked = true;
                    } elseif ($afterChunked) {
                        throw new \RuntimeException('Invalid Transfer-Encoding response header: chunked is not the final transfer coding');
                    } elseif (!Psr7\Utils::caselessEquals($coding, 'identity')) {
                        throw new \RuntimeException(\sprintf(
                            'Invalid Transfer-Encoding response header: unsupported transfer coding "%s"',
                            Psr7\DiagnosticValue::escape($coding)
                        ));
                    }
                }
            }
        }

        return $chunked;
    }

    /**
     * Returns the content codings of a response in lowercase, without empty
     * elements and identity. All field lines are one list.
     *
     * @param array<string, string[]> $headers
     *
     * @return list<string>
     */
    public static function parseContentEncoding(array $headers): array
    {
        $codings = [];

        foreach (\explode(',', \implode(',', self::removeHeader('Content-Encoding', $headers))) as $coding) {
            $coding = Psr7\Utils::asciiToLower(\trim($coding, " \t"));
            if ($coding !== '' && $coding !== 'identity') {
                $codings[] = $coding;
            }
        }

        return $codings;
    }

    /**
     * Removes every case-insensitive occurrence of a header and returns all
     * removed values in their original field order.
     *
     * @param array<string, string[]> $headers
     *
     * @return string[] Removed values across all header-name casings
     */
    public static function removeHeader(string $name, array &$headers): array
    {
        $values = [];

        foreach ($headers as $key => $headerValues) {
            if (Psr7\Utils::caselessEquals((string) $key, $name)) {
                \array_push($values, ...$headerValues);
                unset($headers[$key]);
            }
        }

        return $values;
    }

    /**
     * Creates an associative array of lowercase header names to the actual
     * header casing.
     */
    public static function normalizeHeaderKeys(array $headers): array
    {
        $result = [];
        foreach (\array_keys($headers) as $key) {
            $result[Psr7\Utils::asciiToLower((string) $key)] = $key;
        }

        return $result;
    }

    /**
     * Whether a response uses ordinary body framing. A response to HEAD, a
     * response with a 1xx, 204, or 304 status code, or a 2xx response to
     * CONNECT never has a body, whatever its framing headers claim. A 205
     * remains subject to framing even though its semantics require no content.
     */
    public static function responseCanHaveBody(string $method, int $status): bool
    {
        return $method !== 'HEAD'
            && !($method === 'CONNECT' && $status >= 200 && $status < 300)
            && $status >= 200
            && $status !== 204
            && $status !== 304;
    }

    /**
     * @param non-empty-list<string> $headers
     *
     * @return list<string>
     */
    private static function getLastHeaderBlock(
        #[\SensitiveParameter]
        array $headers
    ): array {
        $lastStatusLine = 0;

        foreach ($headers as $index => $line) {
            if ($index > 0 && self::isStatusLineCandidate($line)) {
                // Only an interim response or a leading empty line is followed by
                // another header block.
                if ($headers[$lastStatusLine] !== '' && \preg_match('/^HTTP\/[0-9]+(?:\.[0-9]+)? (?:100|10[2-9]|1[1-9][0-9])(?: |$)/iD', $headers[$lastStatusLine]) !== 1) {
                    throw new \RuntimeException('HTTP header line is invalid');
                }

                $lastStatusLine = $index;
            }
        }

        return \array_slice($headers, $lastStatusLine);
    }
}
