<?php

declare(strict_types=1);

namespace GuzzleHttp\Tests\Handler;

use GuzzleHttp\Handler\UriDiagnostic;
use GuzzleHttp\Psr7\Uri;
use PHPUnit\Framework\TestCase;

/**
 * @covers \GuzzleHttp\Handler\UriDiagnostic
 */
class UriDiagnosticTest extends TestCase
{
    /**
     * @dataProvider quotedUrlProvider
     */
    public function testRemovesQueryFromUrlAsPhpQuotesIt(string $uri, string $message, string $expected): void
    {
        self::assertSame($expected, UriDiagnostic::redactInMessage($message, new Uri($uri)));
    }

    public static function quotedUrlProvider(): iterable
    {
        yield 'at sign in query' => [
            'http://example.test/path?email=user@example.org&token=secret#fragment',
            'fopen(http://...@example.org&token=secret): Failed to open stream: HTTP request failed!',
            'fopen(http://example.test/path): Failed to open stream: HTTP request failed!',
        ];
        yield 'user info again in query' => [
            'http://user:pass@example.test/path?next=user:pass@example.org&token=secret',
            'fopen(http://...@example.test/path?next=user:pass@example.org&token=secret): Failed to open stream: HTTP request failed!',
            'fopen(http://...@example.test/path): Failed to open stream: HTTP request failed!',
        ];
        yield 'html_errors' => [
            'http://example.test/path?name=o\'neil&token=secret',
            'fopen(http://example.test/path?name=o\'neil&amp;token=secret): Failed to open stream: HTTP request failed!',
            'fopen(http://example.test/path): Failed to open stream: HTTP request failed!',
        ];
        yield 'html_errors with one-letter user info' => [
            'http://u@example.test/a&b?email=user@example.org&token=secret',
            'fopen(http://.@example.test/a&amp;b?email=user@example.org&amp;token=secret): Failed to open stream: HTTP request failed!',
            'fopen(http://.@example.test/a&amp;b): Failed to open stream: HTTP request failed!',
        ];
    }
}
