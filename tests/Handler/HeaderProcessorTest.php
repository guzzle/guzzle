<?php

declare(strict_types=1);

namespace GuzzleHttp\Tests\Handler;

use GuzzleHttp\Handler\HeaderProcessor;
use PHPUnit\Framework\TestCase;

/**
 * @covers \GuzzleHttp\Handler\HeaderProcessor
 */
class HeaderProcessorTest extends TestCase
{
    public static function precedingLinesProvider(): iterable
    {
        yield 'interim response' => [['HTTP/1.1 100 Continue', 'Ignored: header']];
        yield 'early hints' => [['HTTP/1.1 103 Early Hints', 'Ignored: header']];
        yield 'empty line' => [['']];
    }

    /**
     * @dataProvider precedingLinesProvider
     *
     * @param string[] $lines
     */
    public function testParsesLastHeaderBlock(array $lines): void
    {
        [$version, $status, $reason, $headers] = HeaderProcessor::parseHeaders(\array_merge($lines, [
            'HTTP/1.1 200 OK',
            'X-Foo: bar',
            'X-Foo: baz',
            'X-Bar: qux',
        ]));

        self::assertSame('1.1', $version);
        self::assertSame(200, $status);
        self::assertSame('OK', $reason);
        self::assertSame(['X-Foo' => ['bar', 'baz'], 'X-Bar' => ['qux']], $headers);
    }

    public static function foldedHeaderLinesProvider(): iterable
    {
        yield 'field line' => [['X-Foo: bar', ' Set-Cookie: a=b'], ['X-Foo' => ['bar Set-Cookie: a=b']]];
        yield 'tab' => [['X-Foo: bar', "\tbaz"], ['X-Foo' => ['bar baz']]];
        yield 'several lines' => [['X-Foo: bar ', ' baz', "\t qux", 'X-Bar: quux'], ['X-Foo' => ['bar baz qux'], 'X-Bar' => ['quux']]];
        yield 'empty value' => [['X-Foo:', ' bar'], ['X-Foo' => ['bar']]];
        yield 'empty line' => [['X-Foo: bar', '', ' baz', 'X-Bar: qux'], ['X-Foo' => ['bar baz'], 'X-Bar' => ['qux']]];
    }

    /**
     * @dataProvider foldedHeaderLinesProvider
     *
     * @param string[] $lines
     */
    public function testUnfoldsHeaderLines(array $lines, array $expected): void
    {
        [, , , $headers] = HeaderProcessor::parseHeaders(\array_merge(['HTTP/1.1 200 OK'], $lines));

        self::assertSame($expected, $headers);
    }

    public function testParsesHeadersFromLines(): void
    {
        $lines = [
            'Foo: bar',
            'Foo: baz',
            'Abc: 123',
            'Def: a, b',
        ];

        $expected = [
            'Foo' => ['bar', 'baz'],
            'Abc' => ['123'],
            'Def' => ['a, b'],
        ];

        self::assertSame($expected, HeaderProcessor::headersFromLines($lines));
    }

    public function testParsesHeadersFromLinesWithMultipleLines(): void
    {
        $lines = ['Foo: bar', 'Foo: baz', 'Foo: 123'];
        $expected = ['Foo' => ['bar', 'baz', '123']];

        self::assertSame($expected, HeaderProcessor::headersFromLines($lines));
    }

    public static function statusLineCandidateProvider(): iterable
    {
        yield 'http/1.1' => ['HTTP/1.1 200 OK', true];
        yield 'http/2 without reason' => ['HTTP/2 200', true];
        yield 'http/2 with trailing space' => ['HTTP/2 200 ', true];
        yield 'lowercase protocol' => ['http/1.1 204 No Content', true];
        yield 'status-shaped out of range' => ['HTTP/1.1 999 Weird', true];
        yield 'leading whitespace' => [' HTTP/1.1 200 OK', false];
        yield 'tab between version and status' => ["HTTP/1.1\t200 OK", false];
        yield 'multiple spaces before status' => ['HTTP/1.1  200 OK', false];
        yield 'multiple spaces before reason' => ['HTTP/1.1 200  OK', true];
        yield 'tab before reason' => ["HTTP/1.1 200\tOK", false];
        yield 'non-numeric version' => ['HTTP/foo 200 OK', false];
        yield 'missing status' => ['HTTP/1.1', false];
        yield 'non-numeric status' => ['HTTP/1.1 OK', false];
        yield 'short status' => ['HTTP/1.1 20 OK', false];
        yield 'status suffix' => ['HTTP/1.1 200abc Weird', false];
    }

    /**
     * @dataProvider statusLineCandidateProvider
     */
    public function testIdentifiesStatusLineCandidates(string $line, bool $expected): void
    {
        self::assertSame($expected, HeaderProcessor::isStatusLineCandidate($line));
    }

    public static function trailerFieldLineProvider(): iterable
    {
        yield 'simple' => ['X-Checksum: abc', true];
        yield 'empty value' => ['X-Empty:', true];
        yield 'colon in value' => ['X-Value: a:b:c', true];
        yield 'ows value' => ["X-Value: \t abc \t", true];
        yield 'token chars' => ["!#$%&'*+.^_`|~-0123456789: ok", true];
        yield 'obs-text value' => ["X-Obs: \x80\xFF", true];
        yield 'semantic content-length' => ['Content-Length: 123', true];
        yield 'semantic transfer-encoding' => ['Transfer-Encoding: chunked', true];
        yield 'missing colon' => ['X-Checksum', false];
        yield 'empty name' => [': pseudo', false];
        yield 'leading whitespace' => [' X-Name: value', false];
        yield 'space in name' => ['Bad Name: value', false];
        yield 'tab in name' => ["Bad\tName: value", false];
        yield 'slash in name' => ['Bad/Name: value', false];
        yield 'control in name' => ["Bad\x01Name: value", false];
        yield 'nul in value' => ["Bad: value\x00", false];
        yield 'cr in value' => ["Bad: value\rmore", false];
        yield 'lf in value' => ["Bad: value\nmore", false];
        yield 'del in value' => ["Bad: value\x7F", false];
    }

    /**
     * @dataProvider trailerFieldLineProvider
     */
    public function testValidatesTrailerFieldLines(string $line, bool $expected): void
    {
        self::assertSame($expected, HeaderProcessor::isValidHeaderFieldLine($line));
    }

    /**
     * @dataProvider validContentLengthProvider
     *
     * @param string[] $values
     */
    public function testParsesContentLength(array $values, ?string $expected): void
    {
        self::assertSame($expected, HeaderProcessor::parseContentLength($values));
    }

    public static function validContentLengthProvider(): iterable
    {
        $max = (string) \PHP_INT_MAX;

        return [
            'absent' => [[], null],
            'zero' => [['0'], '0'],
            'zero with leading zeros' => [['0000'], '0'],
            'simple' => [['3'], '3'],
            'leading zeros' => [['0003'], '3'],
            'comma equivalent' => [['003, 3'], '3'],
            'duplicate equivalent' => [['003', '3'], '3'],
            'php int max' => [[$max], $max],
            'larger than php int max' => [[$max.'0'], $max.'0'],
        ];
    }

    /**
     * @dataProvider validResponseFramingProvider
     *
     * @param array<string, string[]> $headers
     */
    public function testValidatesResponseFraming(
        string $method,
        int $status,
        array $headers,
        ?string $expected
    ): void {
        self::assertSame($expected, HeaderProcessor::validateResponseFraming($method, $status, $headers));
    }

    public static function validResponseFramingProvider(): iterable
    {
        yield 'absent' => ['GET', 200, [], null];
        yield 'valid' => ['GET', 200, ['Content-Length' => ['003']], '3'];
        yield 'mixed case' => ['GET', 200, ['cOnTeNt-LeNgTh' => ['003']], '3'];
        yield 'equivalent mixed-case duplicates' => [
            'GET',
            200,
            ['Content-Length' => ['003'], 'content-length' => ['3']],
            '3',
        ];
        yield 'transfer encoding only' => ['GET', 200, ['Transfer-Encoding' => ['identity, chunked']], null];
        yield 'head' => [
            'HEAD',
            200,
            ['Content-Length' => ['bad'], 'Transfer-Encoding' => ['chunked']],
            null,
        ];
        yield 'head with unsupported transfer coding' => ['HEAD', 200, ['Transfer-Encoding' => ['gzip']], null];
        yield 'informational' => [
            'GET',
            101,
            ['Content-Length' => ['bad'], 'Transfer-Encoding' => ['chunked']],
            null,
        ];
        yield 'no content' => [
            'GET',
            204,
            ['Content-Length' => ['bad'], 'Transfer-Encoding' => ['chunked']],
            null,
        ];
        yield 'not modified' => [
            'GET',
            304,
            ['Content-Length' => ['bad'], 'Transfer-Encoding' => ['chunked']],
            null,
        ];
        yield 'successful connect' => [
            'CONNECT',
            200,
            ['Content-Length' => ['bad'], 'Transfer-Encoding' => ['chunked']],
            null,
        ];
    }

    /**
     * @dataProvider invalidResponseFramingProvider
     *
     * @param array<string, string[]> $headers
     */
    public function testRejectsInvalidResponseFraming(
        string $method,
        int $status,
        array $headers,
        string $expectedMessage
    ): void {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($expectedMessage);

        HeaderProcessor::validateResponseFraming($method, $status, $headers);
    }

    public static function invalidResponseFramingProvider(): iterable
    {
        yield 'malformed' => [
            'GET',
            200,
            ['Content-Length' => ['three']],
            'Invalid Content-Length response header: value is not a non-negative decimal integer',
        ];
        yield 'conflicting mixed-case duplicates' => [
            'GET',
            200,
            ['Content-Length' => ['3'], 'content-length' => ['5']],
            'Invalid Content-Length response header: values conflict',
        ];
        yield 'content length and transfer encoding' => [
            'GET',
            200,
            ['Content-Length' => ['0'], 'tRaNsFeR-EnCoDiNg' => ['chunked']],
            'A response must not contain both Content-Length and Transfer-Encoding',
        ];
        yield 'reset content remains framing-validated' => [
            'GET',
            205,
            ['Content-Length' => ['0'], 'Transfer-Encoding' => ['chunked']],
            'A response must not contain both Content-Length and Transfer-Encoding',
        ];
        yield 'unsupported transfer coding' => [
            'GET',
            200,
            ['Transfer-Encoding' => ['gzip, chunked']],
            'Invalid Transfer-Encoding response header: unsupported transfer coding "gzip"',
        ];
        yield 'transfer coding after chunked' => [
            'GET',
            200,
            ['Transfer-Encoding' => ['chunked, identity']],
            'Invalid Transfer-Encoding response header: chunked is not the final transfer coding',
        ];
    }

    /**
     * @dataProvider transferEncodingProvider
     *
     * @param array<string, string[]> $headers
     */
    public function testParsesTransferEncoding(array $headers, bool $expected): void
    {
        self::assertSame($expected, HeaderProcessor::parseTransferEncoding($headers));
    }

    public static function transferEncodingProvider(): iterable
    {
        yield 'absent' => [[], false];
        yield 'chunked' => [['Transfer-Encoding' => ['chunked']], true];
        yield 'mixed case' => [['tRaNsFeR-EnCoDiNg' => ['ChUnKeD']], true];
        yield 'identity before chunked' => [['Transfer-Encoding' => ['identity', ' chunked ']], true];
        yield 'empty list elements' => [['Transfer-Encoding' => [', chunked,']], true];
        yield 'identity on a later field line' => [['Transfer-Encoding' => ['chunked', 'identity']], true];
        yield 'identity only' => [['Transfer-Encoding' => ['identity']], false];
        yield 'empty list' => [['Transfer-Encoding' => [',']], false];
    }

    /**
     * @dataProvider contentEncodingProvider
     *
     * @param array<string, string[]> $headers
     * @param list<string>            $expected
     */
    public function testParsesContentEncoding(array $headers, array $expected): void
    {
        self::assertSame($expected, HeaderProcessor::parseContentEncoding($headers));
    }

    public static function contentEncodingProvider(): iterable
    {
        yield 'field lines and casings' => [['Content-Encoding' => ['deflate , br', 'X-GZip'], 'content-encoding' => ['GZIP']], ['deflate', 'br', 'x-gzip', 'gzip']];
        yield 'empty list elements and identity' => [['Content-Encoding' => ['', ', gzip,', 'Identity']], ['gzip']];
    }

    public function testNormalizeHeaderKeys(): void
    {
        $input = ['HelLo' => 'foo', 'WORld' => 'bar'];
        $expected = ['hello' => 'HelLo', 'world' => 'WORld'];

        self::assertSame($expected, HeaderProcessor::normalizeHeaderKeys($input));
    }

    public function testNormalizeHeaderKeysHandlesNumericKeys(): void
    {
        $input = [0 => 'zero', 'HelLo' => 'foo'];
        $expected = [0 => 0, 'hello' => 'HelLo'];

        self::assertSame($expected, HeaderProcessor::normalizeHeaderKeys($input));
    }

    public function testReturnsUnrepresentableResponseContentLengthForCallerPolicy(): void
    {
        $overflow = ((string) \PHP_INT_MAX).'0';

        self::assertSame($overflow, HeaderProcessor::validateResponseFraming('GET', 200, ['Content-Length' => [$overflow]]));
    }

    /**
     * @dataProvider contentLengthToIntProvider
     */
    public function testConvertsContentLengthToIntWhenRepresentable(?string $length, ?int $expected): void
    {
        self::assertSame($expected, HeaderProcessor::contentLengthToInt($length));
    }

    public static function contentLengthToIntProvider(): iterable
    {
        $max = (string) \PHP_INT_MAX;

        return [
            'absent' => [null, null],
            'zero' => ['0', 0],
            'simple' => ['3', 3],
            'php int max' => [$max, \PHP_INT_MAX],
            'equal length too large' => [\str_repeat('9', \strlen($max)), null],
            'longer than php int max' => [$max.'0', null],
        ];
    }

    public function testAcceptsRepresentableContentLengthPlatformLimits(): void
    {
        HeaderProcessor::assertContentLengthWithinPlatformLimit(null);
        HeaderProcessor::assertContentLengthWithinPlatformLimit('0');
        HeaderProcessor::assertContentLengthWithinPlatformLimit((string) \PHP_INT_MAX);

        $this->addToAssertionCount(1);
    }

    public function testRejectsUnrepresentableContentLengthPlatformLimit(): void
    {
        $this->expectException(\OverflowException::class);
        $this->expectExceptionMessage('Content-Length exceeds the maximum integer size supported on this platform');

        HeaderProcessor::assertContentLengthWithinPlatformLimit(((string) \PHP_INT_MAX).'0');
    }

    /**
     * @dataProvider invalidContentLengthProvider
     *
     * @param string[] $values
     */
    public function testRejectsInvalidContentLength(array $values): void
    {
        $this->expectException(\RuntimeException::class);

        HeaderProcessor::parseContentLength($values);
    }

    public static function invalidContentLengthProvider(): iterable
    {
        return [
            'empty' => [['']],
            'ows only' => [[" \t"]],
            'empty first member' => [[', 3']],
            'empty last member' => [['3,']],
            'empty middle member' => [['3,,3']],
            'signed positive' => [['+3']],
            'signed negative' => [['-3']],
            'decimal' => [['3.0']],
            'partial numeric' => [['3abc']],
            'conflicting comma' => [['3, 5']],
            'conflicting duplicate' => [['3', '5']],
        ];
    }

    public function testRejectsEmptyHeaderData(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Expected a non-empty array of header data');

        HeaderProcessor::parseHeaders([]);
    }

    /**
     * @dataProvider finalStatusLineProvider
     */
    public function testRejectsStatusLineAfterFinalResponse(string $statusLine): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('HTTP header line is invalid');

        HeaderProcessor::parseHeaders([
            $statusLine,
            'X-Foo: bar',
            'HTTP/1.1 200 OK',
        ]);
    }

    public static function finalStatusLineProvider(): iterable
    {
        yield ['HTTP/1.1 101 Switching Protocols'];
        yield ['HTTP/1.1 204 No Content'];
        yield ['HTTP/1.1 500 Internal Server Error'];
        yield ["HTTP/1.1 200\tOK"];
    }

    public function testRejectsMissingStatusCode(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('HTTP status code missing from header data');

        HeaderProcessor::parseHeaders([
            'HTTP/1.1',
        ]);
    }

    public function testRejectsMissingProtocolVersion(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('HTTP version missing from header data');

        HeaderProcessor::parseHeaders([
            'FTP/1.1 200 OK',
        ]);
    }

    /**
     * @dataProvider invalidProtocolVersionProvider
     */
    public function testRejectsMalformedProtocolVersion(string $statusLine): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('HTTP version is invalid');

        HeaderProcessor::parseHeaders([$statusLine]);
    }

    public static function invalidProtocolVersionProvider(): iterable
    {
        yield ['HTTP/foo 200 OK'];
        yield ['HTTP/ 200 OK'];
        yield ['HTTP/1.1.1 200 OK'];
    }

    public function testParsesBoundaryStatusCodes(): void
    {
        [, $informationalStatus] = HeaderProcessor::parseHeaders(['HTTP/1.1 100 Continue']);
        [, $customServerErrorStatus] = HeaderProcessor::parseHeaders(['HTTP/1.1 599 Custom']);

        self::assertSame(100, $informationalStatus);
        self::assertSame(599, $customServerErrorStatus);
    }

    public function testRejectsMalformedStatusCode(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('HTTP status code is invalid');

        HeaderProcessor::parseHeaders([
            'HTTP/1.1 200abc Weird',
        ]);
    }

    public function testTrimsTrailingWhitespaceFromReasonPhrase(): void
    {
        [, , $reason] = HeaderProcessor::parseHeaders(["HTTP/1.1 200  Custom Phrase \t"]);
        [, , $blankReason] = HeaderProcessor::parseHeaders(['HTTP/1.1 200  ']);

        self::assertSame(' Custom Phrase', $reason);
        self::assertSame('', $blankReason);
    }

    public function testRejectsMalformedReasonPhrase(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('HTTP reason phrase is invalid');

        HeaderProcessor::parseHeaders([
            "HTTP/1.1 200 OK\x00",
        ]);
    }

    /**
     * @dataProvider invalidStatusCodeProvider
     */
    public function testRejectsOutOfRangeStatusCode(string $statusLine): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('HTTP status code is invalid');

        HeaderProcessor::parseHeaders([$statusLine]);
    }

    public function testRejectsStatusCodeWithTrailingNewline(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('HTTP status code is invalid');

        HeaderProcessor::parseHeaders([
            "HTTP/1.1 200\n",
        ]);
    }

    public static function invalidStatusCodeProvider(): iterable
    {
        return [
            ['HTTP/1.1 099 Bad'],
            ['HTTP/1.1 600 Bad'],
            ['HTTP/1.1 700 Bad'],
            ['HTTP/1.1 999 Bad'],
        ];
    }

    /**
     * @dataProvider malformedHeaderLinesProvider
     *
     * @param string[] $lines
     */
    public function testRejectsMalformedHeaderLine(array $lines): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('HTTP header line is invalid');

        HeaderProcessor::parseHeaders(\array_merge(['HTTP/1.1 200 OK'], $lines));
    }

    public static function malformedHeaderLinesProvider(): iterable
    {
        yield 'no colon' => [['X-Foo']];
        yield 'empty name' => [[': bar']];
        yield 'space in the name' => [['X Foo: bar']];
        yield 'space before the colon' => [['X-Foo : bar']];
        yield 'tab before the colon' => [["X-Foo\t: bar"]];
        yield 'vertical tab before the name' => [["\x0BX-Foo: bar"]];
        yield 'NUL after the name' => [["X-Foo\0: bar"]];
        yield 'fold after the status line' => [[' X-Foo: bar']];
        yield 'fold after Transfer-Encoding' => [['Transfer-Encoding: chunked', ' X-Foo: bar']];
        yield 'fold after Content-Length' => [['content-length: 2', ' X-Foo: bar']];
    }
}
