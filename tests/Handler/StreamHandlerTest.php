<?php

namespace GuzzleHttp\Tests\Handler;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\StreamHandler;
use GuzzleHttp\Handler\TlsVersion;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Multiplexing;
use GuzzleHttp\Psr7;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\RequestOptions;
use GuzzleHttp\Server\Server;
use GuzzleHttp\TransferStats;
use GuzzleHttp\TransportSharing;
use GuzzleHttp\Utils;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;

/**
 * @covers \GuzzleHttp\Handler\StreamHandler
 */
class StreamHandlerTest extends TestCase
{
    private function queueRes()
    {
        Server::flush();
        Server::enqueue([
            new Response(200, [
                'Foo' => 'Bar',
                'Content-Length' => '8',
            ], 'hi there'),
        ]);
    }

    public function testReturnsResponseForSuccessfulRequest()
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $response = $handler(
            new Request('GET', Server::$url, ['Foo' => 'Bar']),
            []
        )->wait();
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('OK', $response->getReasonPhrase());
        self::assertSame('Bar', $response->getHeaderLine('Foo'));
        self::assertSame('8', $response->getHeaderLine('Content-Length'));
        self::assertSame('hi there', (string) $response->getBody());
        $sent = Server::received()[0];
        self::assertSame('GET', $sent->getMethod());
        self::assertSame('127.0.0.1', $sent->getUri()->getHost());
        self::assertSame(8126, $sent->getUri()->getPort());
        self::assertSame('/', $sent->getUri()->getPath());
        self::assertSame('127.0.0.1:8126', $sent->getHeaderLine('Host'));
        self::assertSame('Bar', $sent->getHeaderLine('foo'));
    }

    public function testEmptyProtocolVersionDefaultsToHttp11()
    {
        $this->queueRes();
        $handler = new StreamHandler();

        $response = $handler(new Request('GET', Server::$url, [], null, ''), [])->wait();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('1.1', Server::received()[0]->getProtocolVersion());
    }

    /**
     * @dataProvider methodWithLineBreakOrNulProvider
     */
    public function testRejectsMethodWithLineBreakOrNul(string $method): void
    {
        $handler = new StreamHandler();
        $request = self::requestWithMethod($method);

        try {
            $handler($request, []);
            self::fail('Must throw a RequestException.');
        } catch (RequestException $e) {
            self::assertSame($request, $e->getRequest());
            self::assertSame('HTTP method must not contain a carriage return, line feed or NUL byte.', $e->getMessage());
        }
    }

    public static function methodWithLineBreakOrNulProvider(): iterable
    {
        yield 'crlf' => ["GET /other HTTP/1.1\r\nX-Injected: value\r\nX-Ignored:"];
        yield 'line feed' => ["GET\n"];
        yield 'carriage return' => ["GET\r/other"];
        yield 'nul' => ["GE\0T"];
    }

    private static function requestWithMethod(string $method): RequestInterface
    {
        return new class($method) extends Request {
            /** @var string */
            private $unvalidatedMethod;

            public function __construct(string $method)
            {
                parent::__construct('GET', Server::$url);

                $this->unvalidatedMethod = $method;
            }

            public function getMethod(): string
            {
                return $this->unvalidatedMethod;
            }
        };
    }

    /**
     * @dataProvider headerFieldWithLineBreakOrNulProvider
     */
    public function testDoesNotTransferAHeaderFieldWithALineBreakOrNulFromACustomRequest(string $name, string $value): void
    {
        Server::flush();
        Server::enqueue([new Response(200)]);

        $handler = new StreamHandler();
        $request = self::requestWithUnvalidatedHeader($name, $value);

        try {
            $handler($request, [])->wait();
            self::fail('Must throw a RequestException.');
        } catch (RequestException $e) {
            self::assertSame('Request header fields must not contain a carriage return, line feed or NUL byte.', $e->getMessage());
        }

        self::assertSame([], Server::received());
    }

    public static function headerFieldWithLineBreakOrNulProvider(): iterable
    {
        yield 'name with crlf' => ["X-Foo\r\nX-Injected", 'bar'];
        yield 'name with nul' => ["X-Foo\0", 'bar'];
        yield 'value with crlf' => ['X-Foo', "bar\r\nX-Injected: value"];
        yield 'value with line feed' => ['X-Foo', "bar\nX-Injected: value"];
        yield 'value with carriage return' => ['X-Foo', "bar\rX-Injected: value"];
        yield 'value with nul' => ['X-Foo', "bar\0baz"];
        yield 'content-length with nul' => ['Content-Length', "3\0"];
    }

    /**
     * @dataProvider invalidHeaderNameProvider
     */
    public function testDoesNotTransferAnInvalidHeaderNameFromACustomRequest(string $name): void
    {
        Server::flush();
        Server::enqueue([new Response(200)]);

        $handler = new StreamHandler();
        $request = self::requestWithUnvalidatedHeader($name, 'bar');

        try {
            $handler($request, [])->wait();
            self::fail('Must throw a RequestException.');
        } catch (RequestException $e) {
            self::assertSame('Request header names must be valid HTTP tokens.', $e->getMessage());
        }

        self::assertSame([], Server::received());
    }

    public static function invalidHeaderNameProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'colon' => ['Content-Length:'];
        yield 'colon and value' => ['X-Other: value; X-Rest'];
        yield 'trailing space' => ['Content-Length '];
    }

    private static function requestWithUnvalidatedHeader(string $name, string $value): RequestInterface
    {
        return new class($name, $value) extends Request {
            /** @var array<string, string[]> */
            private $unvalidatedHeaders;

            public function __construct(string $name, string $value)
            {
                parent::__construct('GET', Server::$url);

                $this->unvalidatedHeaders = [$name => [$value]];
            }

            public function getHeaders(): array
            {
                return parent::getHeaders() + $this->unvalidatedHeaders;
            }
        };
    }

    /**
     * @dataProvider requiredMultiplexProvider
     */
    public function testRejectsRequiredMultiplex(string $multiplex)
    {
        $handler = new StreamHandler();

        $this->expectException(ConnectException::class);
        $this->expectExceptionMessage('The stream handler cannot guarantee a multiplexed protocol; required multiplexing needs a cURL handler.');

        $handler(new Request('GET', Server::$url, [], null, '2.0'), [
            'multiplex' => $multiplex,
        ])->wait();
    }

    public static function requiredMultiplexProvider(): iterable
    {
        yield 'require_eager' => [Multiplexing::REQUIRE_EAGER];
        yield 'require_wait' => [Multiplexing::REQUIRE_WAIT];
    }

    /**
     * @dataProvider multiplexNoneHttp1Provider
     */
    public function testAllowsMultiplexNoneAsRequestOption(string $version)
    {
        $this->queueRes();
        $handler = new StreamHandler();

        // Multiplexing::NONE is trivially satisfied: the stream handler sends
        // one HTTP/1.x request per connection and never multiplexes.
        $response = $handler(new Request('GET', Server::$url, [], null, $version), ['multiplex' => Multiplexing::NONE])->wait();

        self::assertSame(200, $response->getStatusCode());
    }

    public static function multiplexNoneHttp1Provider(): iterable
    {
        yield 'http 1.0' => ['1.0'];
        yield 'http 1.1' => ['1.1'];
    }

    public function testMultiplexNoneFailsOnTheProtocolSupportCheckForHttp2()
    {
        $handler = new StreamHandler();

        // NONE passes the multiplex validation; the request then fails with
        // the handler's pre-existing unsupported-protocol error.
        $this->expectException(ConnectException::class);
        $this->expectExceptionMessage('HTTP/2 is not supported by the stream handler.');

        $handler(new Request('GET', Server::$url, [], null, '2'), ['multiplex' => Multiplexing::NONE])->wait();
    }

    /**
     * @dataProvider invalidMultiplexProvider
     *
     * @param mixed $value
     */
    public function testRejectsInvalidMultiplexValues($value)
    {
        $handler = new StreamHandler();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The "multiplex" option must be null or a GuzzleHttp\\Multiplexing::* constant');

        $handler(new Request('GET', Server::$url), ['multiplex' => $value])->wait();
    }

    public static function invalidMultiplexProvider(): iterable
    {
        yield 'bool true' => [true];
        yield 'bool false' => [false];
        yield 'int' => [1];
        yield 'unknown string' => ['always'];
    }

    /**
     * @dataProvider hintMultiplexProvider
     */
    public function testIgnoresHintMultiplex(string $multiplex)
    {
        $this->queueRes();
        $handler = new StreamHandler();

        $response = $handler(new Request('GET', Server::$url), ['multiplex' => $multiplex])->wait();

        self::assertSame(200, $response->getStatusCode());
    }

    public static function hintMultiplexProvider(): iterable
    {
        yield 'eager' => [Multiplexing::EAGER];
        yield 'wait' => [Multiplexing::WAIT];
    }

    public function testDeprecatesUnknownConstructorOption(): void
    {
        $deprecation = self::captureDeprecation(static function (): void {
            new StreamHandler(['unknown' => true]);
        });

        self::assertNotNull($deprecation, 'Expected a deprecation for the unknown constructor option.');
        self::assertStringContainsString('The "unknown" StreamHandler constructor option is unknown', $deprecation);
    }

    public function testRejectsOnTrailersRequestOption(): void
    {
        $handler = new StreamHandler();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Passing the "on_trailers" request option to the stream handler is not supported because the stream handler cannot observe trailers.');

        $handler(new Request('GET', 'http://localhost/'), [
            'on_trailers' => static function (): void {
            },
        ]);
    }

    /**
     * @dataProvider connectionCapOptionProvider
     */
    public function testRejectsStreamRequestsWhenConnectionCapsAreConfigured(string $option): void
    {
        $handler = new StreamHandler([$option => 5]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Enabling the "stream" request option on a stream handler configured with the "max_host_connections" or "max_total_connections" option is not supported because streamed connections cannot be capped.');

        $handler(new Request('GET', 'http://localhost/'), ['stream' => true]);
    }

    public static function connectionCapOptionProvider(): iterable
    {
        yield 'max host connections' => ['max_host_connections'];
        yield 'max total connections' => ['max_total_connections'];
    }

    public function testAllowsBufferedRequestsWhenConnectionCapsAreConfigured(): void
    {
        $this->queueRes();
        $handler = new StreamHandler(['max_host_connections' => 1, 'max_total_connections' => 1]);

        $response = $handler(new Request('GET', Server::$url), [])->wait();

        self::assertSame(200, $response->getStatusCode());
    }

    public function testAllowsDisabledStreamingWhenConnectionCapsAreConfigured(): void
    {
        $this->queueRes();
        $handler = new StreamHandler(['max_host_connections' => 1, 'max_total_connections' => 1]);

        $response = $handler(new Request('GET', Server::$url), ['stream' => false])->wait();

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($response->getBody()->isSeekable());
    }

    public function testTreatsNullConnectionCapsAsUnset(): void
    {
        $this->queueRes();
        $handler = new StreamHandler(['max_host_connections' => null, 'max_total_connections' => null]);

        $response = $handler(new Request('GET', Server::$url), ['stream' => true])->wait();

        self::assertSame(200, $response->getStatusCode());
    }

    /**
     * @dataProvider invalidConnectionCapOptionProvider
     *
     * @param mixed $value
     */
    public function testRejectsInvalidConnectionCapOptions(string $option, $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($option.' must be a positive integer.');

        new StreamHandler([$option => $value]);
    }

    public static function invalidConnectionCapOptionProvider(): iterable
    {
        foreach (['max_host_connections', 'max_total_connections'] as $option) {
            yield $option.' zero' => [$option, 0];
            yield $option.' negative' => [$option, -1];
            yield $option.' float' => [$option, 1.0];
            yield $option.' string' => [$option, '1'];
        }
    }

    public function testAddsErrorToResponse()
    {
        $handler = new StreamHandler();

        $this->expectException(ConnectException::class);
        $handler(
            new Request('GET', 'http://localhost:123'),
            ['timeout' => 0.01]
        )->wait();
    }

    public function testRedactsRequestUriCredentialsInConnectionErrorMessage()
    {
        $handler = new StreamHandler();
        $promise = $handler(
            new Request('GET', 'http://user:secret@localhost:123'),
            ['timeout' => 0.01]
        );

        try {
            $promise->wait();
            self::fail('Expected ConnectException');
        } catch (ConnectException $e) {
            self::assertStringNotContainsString('secret', $e->getMessage());
            self::assertStringContainsString('http://user:***@localhost:123', $e->getMessage());
        }
    }

    public function testDoesNotAttachStreamContextToConnectionErrors(): void
    {
        $handler = new StreamHandler();
        $promise = $handler(
            new Request('GET', 'http://localhost:123'),
            ['timeout' => 0.01]
        );

        try {
            $promise->wait();
            self::fail('Expected ConnectException');
        } catch (ConnectException $e) {
            self::assertSame([], $e->getHandlerContext());
        }
    }

    /**
     * @dataProvider forceIpResolveProvider
     */
    public function testResolveHostDoesNotResolveBracketedIpv6Literal(string $forceIpResolve): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', 'http://[::1]/');

        $method = new \ReflectionMethod(StreamHandler::class, 'resolveHost');
        if (\PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $uri = $method->invoke($handler, $request, ['force_ip_resolve' => $forceIpResolve]);

        self::assertSame('[::1]', $uri->getHost());
    }

    public static function forceIpResolveProvider(): array
    {
        return [
            ['v4'],
            ['v6'],
        ];
    }

    /**
     * @dataProvider numericIpv4HostProvider
     */
    public function testResolveHostFoldsNumericIpv4Hosts(string $host, string $expected): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', 'http://'.$host.'/');

        $method = new \ReflectionMethod(StreamHandler::class, 'resolveHost');
        if (\PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $uri = $method->invoke($handler, $request, []);

        self::assertSame($expected, $uri->getHost());
    }

    public static function numericIpv4HostProvider(): array
    {
        return [
            'dotted quad' => ['127.0.0.1', '127.0.0.1'],
            'two parts' => ['127.1', '127.0.0.1'],
            'one part' => ['2130706433', '127.0.0.1'],
            'hexadecimal' => ['0x7f000001', '127.0.0.1'],
            'zero-padded hexadecimal' => ['0x00000000007f000001', '127.0.0.1'],
            'octal' => ['0177.0.0.1', '127.0.0.1'],
            'zero-padded, reads as octal' => ['0127.0.0.1', '87.0.0.1'],
            'leading zeros' => ['127.000.000.001', '127.0.0.1'],
            'widest single part' => ['4294967295', '255.255.255.255'],
            'zero' => ['0', '0.0.0.0'],
            'name' => ['example.com', 'example.com'],
            'numeric label' => ['foo.1', 'foo.1'],
            'octet out of range' => ['127.0.0.256', '127.0.0.256'],
            'part out of range' => ['4294967296', '4294967296'],
            'oversized hexadecimal part' => ['0x10000000000000000', '0x10000000000000000'],
            'oversized octal part' => ['01000000000000000000000', '01000000000000000000000'],
            'five parts' => ['1.2.3.4.5', '1.2.3.4.5'],
            'invalid octal digit' => ['08', '08'],
            'bare hexadecimal prefix' => ['0x', '0x'],
            'trailing root dot' => ['0177.0.0.1.', '0177.0.0.1.'],
            'ipv6 literal' => ['[::1]', '[::1]'],
        ];
    }

    public function testResolveHostDoesNotLookUpFoldedNumericIpv4Hosts(): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', 'http://127.1/');

        $method = new \ReflectionMethod(StreamHandler::class, 'resolveHost');
        if (\PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $uri = $method->invoke($handler, $request, ['force_ip_resolve' => 'v4']);

        self::assertSame('127.0.0.1', $uri->getHost());
    }

    /**
     * @dataProvider numericIpv4PeerNameProvider
     */
    public function testDefaultContextFoldsNumericIpv4PeerName(string $host, string $expected): void
    {
        $context = $this->getDefaultContext(new Request('GET', 'https://'.$host.'/'));

        self::assertSame($expected, $context['ssl']['peer_name']);
    }

    public static function numericIpv4PeerNameProvider(): array
    {
        return [
            'dotted quad' => ['127.0.0.1', '127.0.0.1'],
            'numeric shorthand' => ['0177.0.0.1', '127.0.0.1'],
            'two parts' => ['127.1', '127.0.0.1'],
            'one part' => ['2130706433', '127.0.0.1'],
            'name' => ['example.com', 'example.com'],
            'ipv6 literal' => ['[::1]', '[::1]'],
        ];
    }

    public function testStreamAttributeKeepsStreamOpen()
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $request = new Request(
            'PUT',
            Server::$url.'foo?baz=bar',
            ['Foo' => 'Bar'],
            'test'
        );
        $response = $handler($request, ['stream' => true])->wait();
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('OK', $response->getReasonPhrase());
        self::assertSame('8', $response->getHeaderLine('Content-Length'));
        $body = $response->getBody();
        $stream = $body->detach();
        self::assertIsResource($stream);
        self::assertSame('http', \stream_get_meta_data($stream)['wrapper_type']);
        self::assertSame('hi there', \stream_get_contents($stream));
        \fclose($stream);
        $sent = Server::received()[0];
        self::assertSame('PUT', $sent->getMethod());
        self::assertSame('http://127.0.0.1:8126/foo?baz=bar', (string) $sent->getUri());
        self::assertSame('Bar', $sent->getHeaderLine('Foo'));
        self::assertSame('test', (string) $sent->getBody());
    }

    public function testDrainsResponseIntoTempStream()
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $response = $handler($request, [])->wait();
        $body = $response->getBody();
        $stream = $body->detach();
        self::assertSame('php://temp', \stream_get_meta_data($stream)['uri']);
        self::assertSame('hi', \fread($stream, 2));
        \fclose($stream);
    }

    public function testDrainsResponseIntoSaveToBody()
    {
        $r = \fopen('php://temp', 'r+');
        $this->queueRes();
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $response = $handler($request, ['sink' => $r])->wait();
        $body = $response->getBody()->detach();
        self::assertSame('php://temp', \stream_get_meta_data($body)['uri']);
        self::assertSame('hi', \fread($body, 2));
        self::assertSame(' there', \stream_get_contents($r));
        \fclose($r);
    }

    public function testDrainsResponseIntoSaveToBodyAtPath()
    {
        $tmpfname = \tempnam(\sys_get_temp_dir(), 'save_to_path');
        $body = null;

        try {
            $this->queueRes();
            $handler = new StreamHandler();
            $request = new Request('GET', Server::$url);
            $response = $handler($request, ['sink' => $tmpfname])->wait();
            $body = $response->getBody();
            self::assertSame($tmpfname, $body->getMetadata('uri'));
            self::assertSame('hi', $body->read(2));
        } finally {
            if ($body !== null) {
                $body->close();
            }
            if (\file_exists($tmpfname)) {
                \unlink($tmpfname);
            }
        }
    }

    public function testDrainsResponseIntoSaveToBodyAtNonExistentPath()
    {
        $tmpfname = \tempnam(\sys_get_temp_dir(), 'save_to_path');
        \unlink($tmpfname);
        $body = null;

        try {
            $this->queueRes();
            $handler = new StreamHandler();
            $request = new Request('GET', Server::$url);
            $response = $handler($request, ['sink' => $tmpfname])->wait();
            $body = $response->getBody();
            self::assertSame($tmpfname, $body->getMetadata('uri'));
            self::assertSame('hi', $body->read(2));
        } finally {
            if ($body !== null) {
                $body->close();
            }
            if (\file_exists($tmpfname)) {
                \unlink($tmpfname);
            }
        }
    }

    public function testDrainsResponseAndReadsOnlyContentLengthBytes()
    {
        Server::flush();
        Server::enqueue([
            new Response(200, [
                'Foo' => 'Bar',
                'Content-Length' => '8',
            ], 'hi there... This has way too much data!'),
        ]);
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $response = $handler($request, [])->wait();
        $body = $response->getBody();
        $stream = $body->detach();
        self::assertSame('hi there', \stream_get_contents($stream));
        \fclose($stream);
    }

    public function testDoesNotDrainWhenHeadRequest()
    {
        Server::flush();
        // Say the content-length is 8, but return no response.
        Server::enqueue([
            new Response(200, [
                'Foo' => 'Bar',
                'Content-Length' => '8',
            ], ''),
        ]);
        $handler = new StreamHandler();
        $request = new Request('HEAD', Server::$url);
        $response = $handler($request, [])->wait();
        $body = $response->getBody();
        $stream = $body->detach();
        self::assertSame('', \stream_get_contents($stream));
        \fclose($stream);
    }

    public function testAutomaticallyDecompressGzip()
    {
        Server::flush();
        $content = \gzencode('test');
        Server::enqueue([
            new Response(200, [
                'Content-Encoding' => 'gzip',
                'Content-Length' => (string) \strlen($content),
            ], $content),
        ]);
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $response = $handler($request, ['decode_content' => true])->wait();
        self::assertSame('test', (string) $response->getBody());
        self::assertFalse($response->hasHeader('content-encoding'));
        self::assertTrue(!$response->hasHeader('content-length') || $response->getHeaderLine('content-length') == $response->getBody()->getSize());
    }

    /**
     * @dataProvider contentCodingCaseProvider
     */
    public function testAutomaticallyDecompressesContentCodingsCaseInsensitively(string $coding, string $content)
    {
        Server::flush();
        Server::enqueue([
            new Response(200, [
                'Content-Encoding' => $coding,
                'Content-Length' => (string) \strlen($content),
            ], $content),
        ]);
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $response = $handler($request, ['decode_content' => true])->wait();
        self::assertSame('test', (string) $response->getBody());
        self::assertFalse($response->hasHeader('content-encoding'));
        self::assertSame([$coding], $response->getHeader('x-encoded-content-encoding'));
    }

    public static function contentCodingCaseProvider(): iterable
    {
        yield 'upper gzip' => ['GZIP', \gzencode('test')];
        yield 'mixed gzip' => ['Gzip', \gzencode('test')];
        yield 'upper deflate' => ['DEFLATE', \gzcompress('test')];
    }

    /**
     * @dataProvider undecodedContentCodingProvider
     */
    public function testLeavesOtherContentCodingsEncoded(string $coding)
    {
        Server::flush();
        $content = \gzencode('test');
        Server::enqueue([
            new Response(200, [
                'Content-Encoding' => $coding,
                'Content-Length' => (string) \strlen($content),
            ], $content),
        ]);
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $response = $handler($request, ['decode_content' => true])->wait();
        self::assertSame($content, (string) $response->getBody());
        self::assertSame($coding, $response->getHeaderLine('content-encoding'));
        self::assertFalse($response->hasHeader('x-encoded-content-encoding'));
    }

    public static function undecodedContentCodingProvider(): iterable
    {
        yield 'x-gzip' => ['x-gzip'];
        yield 'list' => ['gzip, identity'];
    }

    public function testDecodedGzipLargerThanEncodedReturnsFullBodyAndDropsContentLength()
    {
        $decoded = \str_repeat('A', 1000);
        $gzip = \gzencode($decoded);
        self::assertIsString($gzip);

        $resource = \fopen('php://temp', 'r+');
        self::assertIsResource($resource);
        \fwrite($resource, $gzip);
        \rewind($resource);

        $handler = new StreamHandler();
        $request = new Request('GET', 'http://example.com');

        $headers = [
            'HTTP/1.1 200 OK',
            'Content-Encoding: gzip',
            'Content-Length: '.\strlen($gzip),
        ];

        $ref = new \ReflectionObject($handler);
        $createResponse = $ref->getMethod('createResponse');
        if (\PHP_VERSION_ID < 80100) {
            $createResponse->setAccessible(true);
        }

        /** @var ResponseInterface $response */
        $response = $createResponse->invoke($handler, $request, ['decode_content' => true], $resource, $headers, null)->wait();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($decoded, (string) $response->getBody());
        self::assertFalse($response->hasHeader('Content-Length'));
        self::assertSame((string) \strlen($gzip), $response->getHeaderLine('x-encoded-content-length'));
    }

    public function testDecodedGzipWithMixedCaseContentLengthsReturnsFullBodyAndDropsContentLength()
    {
        $decoded = \str_repeat('A', 1000);
        $gzip = \gzencode($decoded);
        self::assertIsString($gzip);

        $resource = \fopen('php://temp', 'r+');
        self::assertIsResource($resource);
        \fwrite($resource, $gzip);
        \rewind($resource);

        $handler = new StreamHandler();
        $request = new Request('GET', 'http://example.com');

        $headers = [
            'HTTP/1.1 200 OK',
            'Content-Encoding: gzip',
            'Content-Length: '.\strlen($gzip),
            'content-length: '.\strlen($gzip),
        ];

        $ref = new \ReflectionObject($handler);
        $createResponse = $ref->getMethod('createResponse');
        if (\PHP_VERSION_ID < 80100) {
            $createResponse->setAccessible(true);
        }

        /** @var ResponseInterface $response */
        $response = $createResponse->invoke($handler, $request, ['decode_content' => true], $resource, $headers, null)->wait();

        self::assertSame($decoded, (string) $response->getBody());
        self::assertFalse($response->hasHeader('Content-Length'));
        self::assertSame((string) \strlen($gzip), $response->getHeaderLine('x-encoded-content-length'));
    }

    public function testAutomaticallyDecompressGzipHead()
    {
        Server::flush();
        $content = \gzencode('test');
        Server::enqueue([
            new Response(200, [
                'Content-Encoding' => 'gzip',
                'Content-Length' => (string) \strlen($content),
            ], $content),
        ]);
        $handler = new StreamHandler();
        $request = new Request('HEAD', Server::$url);
        $response = $handler($request, ['decode_content' => true])->wait();

        // Verify that the content-length is removed after decoding.
        self::assertTrue(!$response->hasHeader('content-length') || $response->getHeaderLine('content-length') == \strlen($content));
    }

    public function testReportsOriginalSizeAndContentEncodingAfterDecoding()
    {
        Server::flush();
        $content = \gzencode('test');
        Server::enqueue([
            new Response(200, [
                'Content-Encoding' => 'gzip',
                'Content-Length' => (string) \strlen($content),
            ], $content),
        ]);
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $response = $handler($request, ['decode_content' => true])->wait();

        self::assertSame(
            'gzip',
            $response->getHeaderLine('x-encoded-content-encoding')
        );
        self::assertSame(
            \strlen($content),
            (int) $response->getHeaderLine('x-encoded-content-length')
        );
    }

    public function testZeroStringDecodeContentReportsOriginalSizeAndContentEncodingAfterDecoding()
    {
        $decoded = 'test';
        $gzip = \gzencode($decoded);
        self::assertIsString($gzip);

        $resource = \fopen('php://temp', 'r+');
        self::assertIsResource($resource);
        \fwrite($resource, $gzip);
        \rewind($resource);

        $handler = new StreamHandler();
        $request = new Request('GET', 'http://example.com');

        $headers = [
            'HTTP/1.1 200 OK',
            'Content-Encoding: gzip',
            'Content-Length: '.\strlen($gzip),
        ];

        $ref = new \ReflectionObject($handler);
        $createResponse = $ref->getMethod('createResponse');
        if (\PHP_VERSION_ID < 80100) {
            $createResponse->setAccessible(true);
        }

        /** @var ResponseInterface $response */
        $response = $createResponse->invoke($handler, $request, ['decode_content' => '0'], $resource, $headers, null)->wait();

        self::assertSame($decoded, (string) $response->getBody());
        self::assertSame('gzip', $response->getHeaderLine('x-encoded-content-encoding'));
        self::assertSame((string) \strlen($gzip), $response->getHeaderLine('x-encoded-content-length'));
    }

    public function testDoesNotForceGzipDecode()
    {
        Server::flush();
        $content = \gzencode('test');
        Server::enqueue([
            new Response(200, [
                'Content-Encoding' => 'gzip',
                'Content-Length' => (string) \strlen($content),
            ], $content),
        ]);
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $response = $handler($request, ['decode_content' => false])->wait();
        self::assertSame($content, (string) $response->getBody());
        self::assertSame('gzip', $response->getHeaderLine('content-encoding'));
        self::assertEquals(\strlen($content), $response->getHeaderLine('content-length'));
    }

    public function testProtocolVersion()
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url, [], null, '1.0');
        $handler($request, []);
        self::assertSame('1.0', Server::received()[0]->getProtocolVersion());
    }

    protected function getSendResult(array $opts)
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $opts['stream'] = true;
        $request = new Request('GET', Server::$url);

        return $handler($request, $opts)->wait();
    }

    public function testAddsProxy()
    {
        $this->expectException(ConnectException::class);
        $this->expectExceptionMessage('Connection refused');

        $this->getSendResult(['proxy' => '127.0.0.1:8125']);
    }

    public function testAddsProxyByProtocol()
    {
        $url = Server::$url;
        $res = $this->getSendResult(['proxy' => ['http' => $url]]);
        $opts = \stream_context_get_options($res->getBody()->detach());

        foreach ([\PHP_URL_HOST, \PHP_URL_PORT] as $part) {
            self::assertSame(parse_url($url, $part), parse_url($opts['http']['proxy'], $part));
        }
    }

    public function testAddsProxyButHonorsNoProxy()
    {
        $url = Server::$url;
        $res = $this->getSendResult(['proxy' => [
            'http' => $url,
            'no' => ['*'],
        ]]);
        $opts = \stream_context_get_options($res->getBody()->detach());
        self::assertArrayNotHasKey('proxy', $opts['http']);
    }

    public function testAddsProxyButHonorsNoProxyPorts()
    {
        $proxy = [
            'http' => 'http://proxy.example.com:8125',
            'https' => 'http://proxy.example.com:8125',
            'no' => ['example.com:80'],
        ];

        self::assertArrayNotHasKey('proxy', $this->getProxyContext($proxy, 'http://example.com')['http']);
        self::assertSame('tcp://proxy.example.com:8125', $this->getProxyContext($proxy, 'https://example.com')['http']['proxy']);
        self::assertSame('tcp://proxy.example.com:8125', $this->getProxyContext($proxy, 'http://example.com:8080')['http']['proxy']);

        $proxy['no'] = ['.example.com:8080'];
        self::assertArrayNotHasKey('proxy', $this->getProxyContext($proxy, 'http://foo.example.com:8080')['http']);
        self::assertSame('tcp://proxy.example.com:8125', $this->getProxyContext($proxy, 'http://example.com:8080')['http']['proxy']);
        self::assertSame('tcp://proxy.example.com:8125', $this->getProxyContext($proxy, 'http://foo.example.com:8081')['http']['proxy']);

        $proxy['no'] = ['[::1]:8080'];
        self::assertArrayNotHasKey('proxy', $this->getProxyContext($proxy, 'http://[::1]:8080')['http']);
        self::assertSame('tcp://proxy.example.com:8125', $this->getProxyContext($proxy, 'http://[::1]:8081')['http']['proxy']);
    }

    public function testAddsProxyButHonorsStringNoProxy()
    {
        $proxy = [
            'http' => 'http://proxy.example.com:8125',
            'https' => 'http://proxy.example.com:8125',
            'no' => 'example.com, foo.example.com',
        ];

        self::assertArrayNotHasKey('proxy', $this->getProxyContext($proxy, 'http://example.com')['http']);
        self::assertArrayNotHasKey('proxy', $this->getProxyContext($proxy, 'http://foo.example.com')['http']);

        $proxy['no'] = ' example.com:80 , [::1]:8080 ';
        self::assertArrayNotHasKey('proxy', $this->getProxyContext($proxy, 'http://example.com')['http']);
        self::assertArrayNotHasKey('proxy', $this->getProxyContext($proxy, 'http://[::1]:8080')['http']);
        self::assertSame('tcp://proxy.example.com:8125', $this->getProxyContext($proxy, 'https://example.com')['http']['proxy']);

        $proxy['no'] = '';
        self::assertSame('tcp://proxy.example.com:8125', $this->getProxyContext($proxy, 'http://example.com')['http']['proxy']);

        $proxy['no'] = null;
        self::assertSame('tcp://proxy.example.com:8125', $this->getProxyContext($proxy, 'http://example.com')['http']['proxy']);
    }

    public function testUsesProxy()
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $request = new Request('GET', 'http://www.example.com', [], null, '1.0');
        $response = $handler($request, [
            'proxy' => Server::$url,
        ])->wait();
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('OK', $response->getReasonPhrase());
        self::assertSame('Bar', $response->getHeaderLine('Foo'));
        self::assertSame('8', $response->getHeaderLine('Content-Length'));
        self::assertSame('hi there', (string) $response->getBody());
    }

    private function getProxyContext($proxy, $uri = 'http://example.com')
    {
        $handler = new StreamHandler();
        $request = new Request('GET', $uri);
        $options = ['http' => []];
        $params = [];
        $method = new \ReflectionMethod(StreamHandler::class, 'add_proxy');
        if (\PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $method->invokeArgs($handler, [$request, &$options, $proxy, &$params]);

        return $options;
    }

    private function getDefaultContext(Request $request, array $options = []): array
    {
        $handler = new StreamHandler();
        $method = new \ReflectionMethod(StreamHandler::class, 'getDefaultContext');
        if (\PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        return $method->invoke($handler, $request, $options);
    }

    private function addProxyToContext(RequestInterface $request, array &$context, $proxy): void
    {
        $handler = new StreamHandler();
        $params = [];
        $method = new \ReflectionMethod(StreamHandler::class, 'add_proxy');
        if (\PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $method->invokeArgs($handler, [$request, &$context, $proxy, &$params]);
    }

    public function testOmitsProxyAuthorizationHeaderFromDefaultContext(): void
    {
        $context = $this->getDefaultContext(new Request('GET', 'http://example.com', [
            'Proxy-Authorization' => 'Basic dXNlcm5hbWU6cGFzc3dvcmQ=',
            'X-Control' => 'yes',
        ]));

        self::assertStringNotContainsString('Proxy-Authorization', $context['http']['header']);
        self::assertStringContainsString('X-Control: yes', $context['http']['header']);
    }

    public function testBypassedStreamProxyOmitsProxyAuthorizationHeader(): void
    {
        $request = new Request('GET', 'http://example.com', [
            'Proxy-Authorization' => 'Basic dXNlcm5hbWU6cGFzc3dvcmQ=',
            'X-Control' => 'yes',
        ]);
        $context = $this->getDefaultContext($request);

        $this->addProxyToContext($request, $context, [
            'http' => 'http://proxy.example.com:8125',
            'no' => ['*'],
        ]);

        self::assertArrayNotHasKey('proxy', $context['http']);
        self::assertStringNotContainsString('Proxy-Authorization', $context['http']['header']);
        self::assertStringContainsString('X-Control: yes', $context['http']['header']);
    }

    public function testSelectedStreamProxyAddsOneManagedProxyAuthorizationValue(): void
    {
        $request = new Request('GET', 'http://example.com', [
            'Proxy-Authorization' => 'Basic dXNlcm5hbWU6cGFzc3dvcmQ=',
        ]);
        $context = $this->getDefaultContext($request);

        $this->addProxyToContext($request, $context, 'http://proxy.example.com:8125');

        self::assertSame('tcp://proxy.example.com:8125', $context['http']['proxy']);
        self::assertSame(1, \substr_count($context['http']['header'], 'Proxy-Authorization'));
        self::assertStringStartsWith("Proxy-Authorization: Basic dXNlcm5hbWU6cGFzc3dvcmQ=\r\n", $context['http']['header']);
    }

    public function testSelectedStreamProxyPlacesProxyUrlCredentialsBeforeRequestHeaders(): void
    {
        $request = new Request('GET', 'https://example.com', [
            'Cookie' => 'pref=proxy-authorization:1',
        ]);
        $context = $this->getDefaultContext($request);

        $this->addProxyToContext($request, $context, 'http://user:pass@proxy.example.com:8125');

        self::assertStringStartsWith('Proxy-Authorization: Basic '.\base64_encode('user:pass')."\r\n", $context['http']['header']);
        self::assertStringContainsString('Cookie: pref=proxy-authorization:1', $context['http']['header']);
    }

    public static function proxiedUriCredentialsProvider(): array
    {
        return [
            'authorization header' => [['Authorization' => 'Bearer token'], 'http://www.example.com/', 'Bearer token'],
            'no authorization header' => [[], 'http://user:pass@www.example.com/', 'Basic '.\base64_encode('user:pass')],
        ];
    }

    /**
     * @dataProvider proxiedUriCredentialsProvider
     */
    public function testProxiedStreamRequestSendsUriCredentialsOnlyWithoutAuthorizationHeader(array $headers, string $uri, string $authorization): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $response = $handler(new Request('GET', 'http://user:pass@www.example.com/', $headers), [
            'proxy' => 'http://proxyuser:proxypass@127.0.0.1:'.Server::$port,
            'stream' => true,
        ])->wait();

        self::assertSame($uri, $response->getBody()->getMetadata('uri'));
        self::assertSame([$authorization], Server::received()[0]->getHeader('Authorization'));
    }

    public function testSelectedStreamProxyUsesEmptyManagedValueInsteadOfProxyUrlCredentials(): void
    {
        $request = new Request('GET', 'http://example.com', [
            'Proxy-Authorization' => '',
        ]);
        $context = $this->getDefaultContext($request);

        $this->addProxyToContext($request, $context, 'http://user:pass@proxy.example.com:8125');

        self::assertSame('tcp://proxy.example.com:8125', $context['http']['proxy']);
        self::assertSame(1, \substr_count($context['http']['header'], 'Proxy-Authorization'));
        self::assertStringStartsWith("Proxy-Authorization: \r\n", $context['http']['header']);
        self::assertStringNotContainsString('Basic '.\base64_encode('user:pass'), $context['http']['header']);
    }

    public function testSelectedStreamProxyRejectsMultipleManagedValues(): void
    {
        $request = new Request('GET', 'http://example.com', [
            'Proxy-Authorization' => ['Basic dXNlcjE6cGFzczE=', 'Basic dXNlcjI6cGFzczI='],
        ]);
        $context = $this->getDefaultContext($request);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The stream handler supports exactly one Proxy-Authorization request header value when a proxy is selected.');

        $this->addProxyToContext($request, $context, 'http://proxy.example.com:8125');
    }

    public function testSelectedStreamProxyRejectsManagedValueContainingNewlines(): void
    {
        $request = $this->createMock(RequestInterface::class);
        $request->method('getUri')->willReturn(new Psr7\Uri('http://example.com'));
        $request->method('getHeader')->with('Proxy-Authorization')->willReturn(["Basic credential\r\nX-Injected: yes"]);
        $context = ['http' => ['header' => '']];

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Proxy-Authorization request header values must not contain a carriage return or line feed.');

        $this->addProxyToContext($request, $context, 'http://proxy.example.com:8125');
    }

    public function testDirectStreamRequestDoesNotSendProxyAuthorizationToOrigin(): void
    {
        $this->queueRes();
        $handler = new StreamHandler();

        $response = $handler(
            new Request('GET', Server::$url, ['Proxy-Authorization' => 'Basic dXNlcm5hbWU6cGFzc3dvcmQ=']),
            []
        )->wait();

        self::assertSame(200, $response->getStatusCode());
        self::assertFalse(Server::received()[0]->hasHeader('Proxy-Authorization'));
    }

    public function testSelectedStreamProxySendsOneManagedProxyAuthorizationValue(): void
    {
        Server::flush();
        Server::enqueue([new Response(200)]);
        $handler = new StreamHandler();

        $response = $handler(
            new Request('GET', 'http://www.example.com', ['Proxy-Authorization' => 'Basic dXNlcm5hbWU6cGFzc3dvcmQ='], null, '1.0'),
            ['proxy' => Server::$url]
        )->wait();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Basic dXNlcm5hbWU6cGFzc3dvcmQ=', Server::received()[0]->getHeaderLine('Proxy-Authorization'));
    }

    public function testEmptyManagedProxyAuthorizationSuppressesStreamProxyUrlCredentials(): void
    {
        Server::flush();
        Server::enqueue([new Response(200)]);
        $handler = new StreamHandler();
        $proxy = (new Psr7\Uri(Server::$url))->withUserInfo('username', 'password');

        $response = $handler(
            new Request('GET', 'http://www.example.com', ['Proxy-Authorization' => ''], null, '1.0'),
            ['proxy' => (string) $proxy]
        )->wait();

        self::assertSame(200, $response->getStatusCode());
        $received = Server::received()[0];
        self::assertTrue($received->hasHeader('Proxy-Authorization'));
        self::assertSame('', $received->getHeaderLine('Proxy-Authorization'));
    }

    public function testRawStreamHeaderReplacementSuppressesManagedProxyAuthorization(): void
    {
        Server::flush();
        Server::enqueue([new Response(200)]);
        $handler = new StreamHandler();

        $deprecation = self::captureDeprecation(static function () use ($handler): void {
            $response = $handler(
                new Request('GET', 'http://www.example.com', [
                    'Proxy-Authorization' => 'Basic dXNlcm5hbWU6cGFzc3dvcmQ=',
                ], null, '1.0'),
                [
                    'proxy' => Server::$url,
                    'stream_context' => ['http' => ['header' => 'X-Control: raw']],
                ]
            )->wait();

            self::assertSame(200, $response->getStatusCode());
        });

        self::assertNotNull($deprecation);
        $received = Server::received()[0];
        self::assertSame('raw', $received->getHeaderLine('X-Control'));
        self::assertFalse($received->hasHeader('Proxy-Authorization'));
    }

    /**
     * @dataProvider generatedProxyAuthorizationProvider
     *
     * @param array<string, string> $headers
     */
    public function testRejectsRawStreamProxyOverrideAfterGeneratingProxyAuthorizationBeforeOriginIo(array $headers, string $proxy): void
    {
        Server::flush();
        Server::enqueue([new Response(200)]);
        $handler = new StreamHandler();

        try {
            $handler(
                new Request('GET', Server::$url, $headers),
                [
                    'proxy' => $proxy,
                    'stream_context' => ['http' => ['proxy' => '']],
                ]
            )->wait();
            self::fail('Expected the raw stream proxy override to be rejected after proxy authorization was generated.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('stream_context.http.proxy cannot override a proxy after the stream handler has generated a Proxy-Authorization header', $e->getMessage());
        }

        self::assertCount(0, Server::received());
    }

    public static function generatedProxyAuthorizationProvider(): iterable
    {
        yield 'first-class credential' => [
            ['Proxy-Authorization' => 'Basic dXNlcm5hbWU6cGFzc3dvcmQ='],
            'http://127.0.0.1:1',
        ];
        yield 'empty first-class control field' => [
            ['Proxy-Authorization' => ''],
            'http://127.0.0.1:1',
        ];
        yield 'proxy URI userinfo' => [
            [],
            'http://username:password@127.0.0.1:1',
        ];
    }

    public function testUnauthenticatedRawStreamProxyOverrideRemainsAllowed(): void
    {
        Server::flush();
        Server::enqueue([new Response(200)]);
        $handler = new StreamHandler();

        $deprecation = self::captureDeprecation(static function () use ($handler): void {
            $response = $handler(
                new Request('GET', Server::$url),
                [
                    'proxy' => 'http://127.0.0.1:1',
                    'stream_context' => ['http' => ['proxy' => '']],
                ]
            )->wait();

            self::assertSame(200, $response->getStatusCode());
        });

        self::assertNotNull($deprecation);
        self::assertStringContainsString('stream_context.http.proxy', $deprecation);
        self::assertCount(1, Server::received());
        self::assertFalse(Server::received()[0]->hasHeader('Proxy-Authorization'));
    }

    public function testSelectedStreamProxyRejectsMultipleManagedValuesBeforeSendingRequest(): void
    {
        Server::flush();
        Server::enqueue([new Response(200)]);
        $handler = new StreamHandler();

        try {
            $handler(
                new Request('GET', 'http://www.example.com', [
                    'Proxy-Authorization' => ['Basic dXNlcjE6cGFzczE=', 'Basic dXNlcjI6cGFzczI='],
                ]),
                ['proxy' => Server::$url]
            )->wait();
            self::fail('Expected the selected stream proxy to reject multiple Proxy-Authorization values.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('supports exactly one Proxy-Authorization', $e->getMessage());
        }

        self::assertCount(0, Server::received());
    }

    public function testAddsTimeout()
    {
        $res = $this->getSendResult(['stream' => true, 'timeout' => 200]);
        $opts = \stream_context_get_options($res->getBody()->detach());
        self::assertEquals(200, $opts['http']['timeout']);
    }

    public function testVerifiesVerifyIsValidIfPath()
    {
        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('SSL CA bundle not found: /does/not/exist');

        $this->getSendResult(['verify' => '/does/not/exist']);
    }

    public function testVerifyCanBeDisabled()
    {
        $handler = $this->getSendResult(['verify' => false]);
        self::assertInstanceOf(Response::class, $handler);
    }

    public function testVerifiesCertIfValidPath()
    {
        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('SSL certificate not found: /does/not/exist');

        $this->getSendResult(['cert' => '/does/not/exist']);
    }

    public function testVerifyCanBeSetToPath()
    {
        $path = Utils::defaultCaBundle();
        $res = $this->getSendResult(['verify' => $path]);
        $opts = \stream_context_get_options($res->getBody()->detach());
        self::assertTrue($opts['ssl']['verify_peer']);
        self::assertTrue($opts['ssl']['verify_peer_name']);
        self::assertSame($path, $opts['ssl']['cafile']);
        self::assertFileExists($opts['ssl']['cafile']);
    }

    public function testUsesSystemDefaultBundle()
    {
        $res = $this->getSendResult(['verify' => true]);
        $opts = \stream_context_get_options($res->getBody()->detach());
        self::assertArrayNotHasKey('cafile', $opts['ssl']);
    }

    public function testEnsuresVerifyOptionIsValid()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid verify request option');

        $this->getSendResult(['verify' => 10]);
    }

    public function testEnsuresCryptoMethodOptionIsValid()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid crypto_method request option: unknown version provided');

        $this->getSendResult(['crypto_method' => 123]);
    }

    public function testSetsCryptoMethodTls10()
    {
        if (!\defined('STREAM_CRYPTO_PROTO_TLSv1_2')) {
            self::markTestSkipped('ssl.min_proto_version / STREAM_CRYPTO_PROTO_* require PHP 7.3+.');
        }

        $res = $this->getSendResult(['crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_0_CLIENT]);
        $opts = \stream_context_get_options($res->getBody()->detach());
        self::assertSame(\STREAM_CRYPTO_PROTO_TLSv1_0, $opts['ssl']['min_proto_version']);
    }

    public function testSetsCryptoMethodTls11()
    {
        if (!\defined('STREAM_CRYPTO_PROTO_TLSv1_2')) {
            self::markTestSkipped('ssl.min_proto_version / STREAM_CRYPTO_PROTO_* require PHP 7.3+.');
        }

        $res = $this->getSendResult(['crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT]);
        $opts = \stream_context_get_options($res->getBody()->detach());
        self::assertSame(\STREAM_CRYPTO_PROTO_TLSv1_1, $opts['ssl']['min_proto_version']);
    }

    public function testSetsCryptoMethodTls12()
    {
        if (!\defined('STREAM_CRYPTO_PROTO_TLSv1_2')) {
            self::markTestSkipped('ssl.min_proto_version / STREAM_CRYPTO_PROTO_* require PHP 7.3+.');
        }

        $res = $this->getSendResult(['crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT]);
        $opts = \stream_context_get_options($res->getBody()->detach());
        self::assertSame(\STREAM_CRYPTO_PROTO_TLSv1_2, $opts['ssl']['min_proto_version']);
    }

    /**
     * @requires PHP >=7.4
     */
    public function testSetsCryptoMethodTls13()
    {
        $res = $this->getSendResult(['crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT]);
        $opts = \stream_context_get_options($res->getBody()->detach());
        self::assertSame(\STREAM_CRYPTO_PROTO_TLSv1_3, $opts['ssl']['min_proto_version']);
    }

    /**
     * @requires PHP >=7.4
     */
    public function testAllowsHttpsCryptoMethodTls13()
    {
        if (@\stream_socket_client('tlsv1.3://127.0.0.1:0', $errno, $errstr, 0.0, 0) === false) {
            self::markTestSkipped('TLS 1.3 requires PHP built with TLS 1.3 support.');
        }

        $this->expectException(ConnectException::class);

        $handler = new StreamHandler();
        $handler(new Request('GET', 'https://127.0.0.1:8125'), [
            'crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ])->wait();
    }

    /**
     * @requires PHP >=7.4
     */
    public function testStreamSupportsTls13WithDisabledFunctions()
    {
        if (!\function_exists('proc_open')) {
            self::markTestSkipped('Disabling functions requires proc_open().');
        }

        $process = \proc_open(
            [\PHP_BINARY, '-d', 'disable_functions=stream_get_transports,stream_socket_client', '-r', 'require $argv[1]; exit(GuzzleHttp\Handler\TlsVersion::streamSupportsTls13() ? 0 : 1);', __DIR__.'/../../src/Handler/TlsVersion.php'],
            [],
            $pipes
        );
        self::assertIsResource($process);

        self::assertSame(0, \proc_close($process));
    }

    /**
     * @requires PHP >=7.4
     */
    public function testRejectsHttpsCryptoMethodTls13WhenTls13Unavailable()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid crypto_method request option: TLS 1.3 not supported by your version of PHP');

        $previous = self::setStreamSupportsTls13(false);

        try {
            $handler = new StreamHandler();
            $handler(new Request('GET', 'https://127.0.0.1:8125'), [
                'crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            ])->wait();
        } finally {
            self::setStreamSupportsTls13($previous);
        }
    }

    /**
     * @requires PHP >=7.4
     *
     * @dataProvider cryptoMethodWithoutTls13Provider
     */
    public function testAllowsCryptoMethodWhenTls13Unavailable(string $uri, string $cryptoMethod)
    {
        $this->expectException(ConnectException::class);

        $previous = self::setStreamSupportsTls13(false);

        try {
            $handler = new StreamHandler();
            $handler(new Request('GET', $uri), [
                'crypto_method' => \constant($cryptoMethod),
            ])->wait();
        } finally {
            self::setStreamSupportsTls13($previous);
        }
    }

    public static function cryptoMethodWithoutTls13Provider(): iterable
    {
        yield 'TLS 1.3 for HTTP' => ['http://127.0.0.1:8125', 'STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT'];
        yield 'TLS 1.2 for HTTPS' => ['https://127.0.0.1:8125', 'STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT'];
    }

    private static function setStreamSupportsTls13(?bool $supported): ?bool
    {
        $property = new \ReflectionProperty(TlsVersion::class, 'streamSupportsTls13');
        if (\PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }

        $previous = $property->getValue();
        $property->setValue(null, $supported);

        return $previous;
    }

    /**
     * @dataProvider tlsHandshakeStreamContextProvider
     */
    public function testCryptoMethodRefusesLowerTlsVersion(array $streamContext)
    {
        if (!\defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT') || @\stream_socket_client('tlsv1.3://127.0.0.1:0', $errno, $errstr, 0.0, 0) === false) {
            self::markTestSkipped('TLS 1.3 requires PHP 7.4+ built with TLS 1.3 support.');
        }
        $this->skipIfTlsHttpServerIsUnavailable();

        [$address, $certificate, $process, $pipes] = $this->startTlsHttpServer('tls1.2');

        \set_error_handler(static function (): bool {
            return true;
        }, \E_USER_DEPRECATED);

        try {
            $handler = new StreamHandler();
            $request = new Request('GET', "https://$address/");
            $options = ['verify' => false, 'timeout' => 10, 'stream_context' => $streamContext];

            $response = $handler($request, $options + ['crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT])->wait();
            self::assertSame('ok', (string) $response->getBody());

            $this->expectException(ConnectException::class);
            $handler($request, $options + ['crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT])->wait();
        } finally {
            \restore_error_handler();
            $this->stopTlsHttpServer($process, $pipes, $certificate);
        }
    }

    public static function tlsHandshakeStreamContextProvider(): iterable
    {
        yield 'no raw options' => [[]];
        yield 'raw max_proto_version' => [['ssl' => ['max_proto_version' => null]]];
    }

    private function skipIfTlsHttpServerIsUnavailable(): void
    {
        if (\DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('The TLS server fixture requires a POSIX environment.');
        }
        if (!\function_exists('proc_open')) {
            self::markTestSkipped('The TLS server fixture requires proc_open().');
        }
        if (!\filter_var(\ini_get('allow_url_fopen'), \FILTER_VALIDATE_BOOLEAN)) {
            self::markTestSkipped('The TLS server fixture requires allow_url_fopen.');
        }
    }

    /**
     * @return array{0: string, 1: string, 2: resource, 3: array<int, resource>}
     */
    private function startTlsHttpServer(?string $mode = null): array
    {
        $certificate = self::createSelfSignedCertificate();
        $command = [\PHP_BINARY, __DIR__.'/tls-http-server.php', $certificate];
        if ($mode !== null) {
            $command[] = $mode;
        }

        $process = \proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!\is_resource($process)) {
            @\unlink($certificate);
            self::fail('Unable to start the TLS server fixture.');
        }

        \stream_set_blocking($pipes[1], false);
        \stream_set_blocking($pipes[2], false);
        $output = '';
        $lineEnd = false;
        $deadline = \microtime(true) + 10;
        while (\microtime(true) < $deadline) {
            $chunk = \fread($pipes[1], 8192);
            if ($chunk !== false) {
                $output .= $chunk;
                $lineEnd = \strpos($output, "\n");
                if ($lineEnd !== false) {
                    break;
                }
            }

            $status = \proc_get_status($process);
            if (!$status['running']) {
                break;
            }

            \usleep(1000);
        }

        $address = $lineEnd === false
            ? ''
            : \trim(\substr($output, 0, $lineEnd), " \r\n");
        if ($address === '') {
            $error = \trim((string) \stream_get_contents($pipes[2]), " \r\n");
            $this->stopTlsHttpServer($process, $pipes, $certificate);

            self::fail('The TLS server fixture did not report an address'.($error !== '' ? ': '.\json_encode($error) : '.'));
        }

        return [$address, $certificate, $process, $pipes];
    }

    /**
     * @param resource             $process
     * @param array<int, resource> $pipes
     */
    private function stopTlsHttpServer($process, array $pipes, string $certificate): void
    {
        \proc_terminate($process);
        foreach ($pipes as $pipe) {
            \fclose($pipe);
        }
        \proc_close($process);
        @\unlink($certificate);
    }

    /**
     * Writes a throwaway self-signed certificate and key for the TLS server
     * fixture to a temporary PEM file and returns its path.
     */
    private static function createSelfSignedCertificate(): string
    {
        $key = \openssl_pkey_new([
            'private_key_type' => \OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);
        if ($key === false) {
            self::fail('Unable to generate a private key for the TLS server fixture.');
        }

        $csr = \openssl_csr_new(['commonName' => '127.0.0.1'], $key, ['digest_alg' => 'sha256']);
        if ($csr === false) {
            self::fail('Unable to generate a certificate signing request for the TLS server fixture.');
        }

        $certificate = \openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);
        if ($certificate === false) {
            self::fail('Unable to self-sign a certificate for the TLS server fixture.');
        }

        \openssl_x509_export($certificate, $certificatePem);
        \openssl_pkey_export($key, $keyPem);

        $path = \tempnam(\sys_get_temp_dir(), 'guzzle-test-tls-');
        if ($path === false) {
            self::fail('Unable to create a temporary certificate file.');
        }

        \file_put_contents($path, $certificatePem.$keyPem);

        return $path;
    }

    /**
     * @dataProvider cryptoMethodMaskProvider
     */
    public function testSetsCryptoMethodMaskWhenProtoConstantsUnavailable(int $cryptoMethod, int $expected)
    {
        if (\defined('STREAM_CRYPTO_PROTO_TLSv1_2')) {
            self::markTestSkipped('PHP supports ssl.min_proto_version; degradation path not applicable.');
        }

        $res = $this->getSendResult(['crypto_method' => $cryptoMethod]);
        $opts = \stream_context_get_options($res->getBody()->detach());
        self::assertSame($expected, $opts['ssl']['crypto_method']);
    }

    public static function cryptoMethodMaskProvider(): iterable
    {
        yield 'TLS 1.0' => [\STREAM_CRYPTO_METHOD_TLSv1_0_CLIENT, (1 << 6) | \STREAM_CRYPTO_METHOD_TLSv1_0_CLIENT | \STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT | \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT];
        yield 'TLS 1.1' => [\STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT, (1 << 6) | \STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT | \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT];
        yield 'TLS 1.2' => [\STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT, (1 << 6) | \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT];
    }

    /**
     * @dataProvider proxiedCryptoMethodProvider
     */
    public function testRejectsProxiedStreamCryptoMethodWhenProtoConstantsUnavailable(array $options)
    {
        if (\defined('STREAM_CRYPTO_PROTO_TLSv1_2')) {
            self::markTestSkipped('PHP supports ssl.min_proto_version; degradation path not applicable.');
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid crypto_method request option: minimum TLS version control through a proxy is not supported by your version of PHP');

        $handler = new StreamHandler();
        $handler(new Request('GET', 'https://example.com'), $options + [
            'crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
        ])->wait();
    }

    public static function proxiedCryptoMethodProvider(): iterable
    {
        yield 'proxy' => [['proxy' => 'http://127.0.0.1:8125']];
        yield 'proxy by scheme' => [['proxy' => ['https' => 'http://127.0.0.1:8125']]];
        yield 'stream context proxy' => [['stream_context' => ['http' => ['proxy' => 'tcp://127.0.0.1:8125']]]];
    }

    public function testAllowsProxiedStreamCryptoMethodTls10WhenProtoConstantsUnavailable()
    {
        if (\defined('STREAM_CRYPTO_PROTO_TLSv1_2')) {
            self::markTestSkipped('PHP supports ssl.min_proto_version; degradation path not applicable.');
        }

        $this->expectException(ConnectException::class);

        $handler = new StreamHandler();
        $handler(new Request('GET', 'https://example.com'), [
            'crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_0_CLIENT,
            'proxy' => 'http://127.0.0.1:8125',
        ])->wait();
    }

    public function testAllowsProxiedHttpStreamCryptoMethodWhenProtoConstantsUnavailable()
    {
        if (\defined('STREAM_CRYPTO_PROTO_TLSv1_2')) {
            self::markTestSkipped('PHP supports ssl.min_proto_version; degradation path not applicable.');
        }

        $res = $this->getSendResult([
            'crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
            'proxy' => Server::$url,
        ]);
        $opts = \stream_context_get_options($res->getBody()->detach());
        self::assertArrayHasKey('proxy', $opts['http']);
    }

    /**
     * @dataProvider rawStreamContextTlsVersionProvider
     */
    public function testKeepsCryptoMethodMinimumWithRawStreamContextTlsVersions(array $ssl, string $expected)
    {
        if (!\defined('STREAM_CRYPTO_PROTO_TLSv1_2')) {
            self::markTestSkipped('ssl.min_proto_version / STREAM_CRYPTO_PROTO_* require PHP 7.3+.');
        }

        \set_error_handler(static function (): bool {
            return true;
        }, \E_USER_DEPRECATED);

        try {
            $res = $this->getSendResult([
                'crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT,
                'stream_context' => ['ssl' => \array_map('constant', $ssl)],
            ]);
        } finally {
            \restore_error_handler();
        }

        $opts = \stream_context_get_options($res->getBody()->detach());
        self::assertSame(\constant($expected), $opts['ssl']['min_proto_version']);
    }

    public static function rawStreamContextTlsVersionProvider(): iterable
    {
        yield 'lower min_proto_version' => [['min_proto_version' => 'STREAM_CRYPTO_PROTO_TLSv1_0'], 'STREAM_CRYPTO_PROTO_TLSv1_1'];
        yield 'higher min_proto_version' => [['min_proto_version' => 'STREAM_CRYPTO_PROTO_TLSv1_2'], 'STREAM_CRYPTO_PROTO_TLSv1_2'];
        yield 'max_proto_version' => [['max_proto_version' => 'STREAM_CRYPTO_PROTO_TLSv1_1'], 'STREAM_CRYPTO_PROTO_TLSv1_1'];
        yield 'lower crypto_method' => [['crypto_method' => 'STREAM_CRYPTO_METHOD_SSLv23_CLIENT'], 'STREAM_CRYPTO_PROTO_TLSv1_1'];
        yield 'higher crypto_method' => [['crypto_method' => 'STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT'], 'STREAM_CRYPTO_PROTO_TLSv1_2'];
        yield 'higher crypto_method with min_proto_version' => [['crypto_method' => 'STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT', 'min_proto_version' => 'STREAM_CRYPTO_PROTO_TLSv1_1'], 'STREAM_CRYPTO_PROTO_TLSv1_1'];
    }

    /**
     * @dataProvider rawStreamContextCryptoMethodProvider
     */
    public function testKeepsCryptoMethodMinimumWithRawStreamContextCryptoMethodWhenProtoConstantsUnavailable(int $raw, int $expected)
    {
        if (\defined('STREAM_CRYPTO_PROTO_TLSv1_2')) {
            self::markTestSkipped('PHP supports ssl.min_proto_version; degradation path not applicable.');
        }

        \set_error_handler(static function (): bool {
            return true;
        }, \E_USER_DEPRECATED);

        try {
            $res = $this->getSendResult([
                'crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT,
                'stream_context' => ['ssl' => ['crypto_method' => $raw]],
            ]);
        } finally {
            \restore_error_handler();
        }

        $opts = \stream_context_get_options($res->getBody()->detach());
        self::assertSame($expected, $opts['ssl']['crypto_method']);
    }

    public static function rawStreamContextCryptoMethodProvider(): iterable
    {
        yield 'lower versions' => [\STREAM_CRYPTO_METHOD_TLSv1_0_CLIENT | \STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT, (1 << 6) | \STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT];
        yield 'higher version' => [\STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT, \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT];
    }

    /**
     * @dataProvider rawStreamContextTlsMaximumProvider
     */
    public function testRejectsCryptoMethodAboveRawStreamContextTlsVersions(string $key, string $value)
    {
        if (!\defined($value)) {
            self::markTestSkipped('ssl.max_proto_version / STREAM_CRYPTO_PROTO_* require PHP 7.3+.');
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid crypto_method request option: minimum TLS version must be less than or equal to the maximum TLS version allowed by stream_context');

        \set_error_handler(static function (): bool {
            return true;
        }, \E_USER_DEPRECATED);

        try {
            $this->getSendResult([
                'crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
                'stream_context' => ['ssl' => [$key => \constant($value)]],
            ]);
        } finally {
            \restore_error_handler();
        }
    }

    public static function rawStreamContextTlsMaximumProvider(): iterable
    {
        yield 'max_proto_version' => ['max_proto_version', 'STREAM_CRYPTO_PROTO_TLSv1_1'];
        yield 'crypto_method' => ['crypto_method', 'STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT'];
    }

    public function testSetsCryptoMethodMaxTls12()
    {
        if (!\defined('STREAM_CRYPTO_PROTO_TLSv1_2')) {
            self::markTestSkipped('ssl.max_proto_version / STREAM_CRYPTO_PROTO_* require PHP 7.3+.');
        }

        $res = $this->getSendResult([
            'crypto_method_max' => \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
        ]);

        $opts = \stream_context_get_options($res->getBody()->detach());

        self::assertSame(\STREAM_CRYPTO_PROTO_TLSv1_2, $opts['ssl']['max_proto_version']);
    }

    public function testRejectsStreamCryptoMethodMaxLowerThanMin()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('crypto_method_max');

        $this->getSendResult([
            'crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
            'crypto_method_max' => \STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT,
        ]);
    }

    public function testRejectsStreamCryptoMethodMaxUnknownInteger()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid crypto_method_max request option: unknown version provided');

        $this->getSendResult([
            'crypto_method_max' => 123,
        ]);
    }

    public function testRejectsNonIntStreamCryptoMethodMaxWithInvalidArgumentException()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('unknown version provided');

        $this->getSendResult([
            'crypto_method_max' => 'foo',
        ]);
    }

    public function testSetsCryptoMethodMinAndMax()
    {
        if (!\defined('STREAM_CRYPTO_PROTO_TLSv1_2')) {
            self::markTestSkipped('ssl.min_proto_version / ssl.max_proto_version / STREAM_CRYPTO_PROTO_* require PHP 7.3+.');
        }

        $res = $this->getSendResult([
            'crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_0_CLIENT,
            'crypto_method_max' => \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
        ]);

        $opts = \stream_context_get_options($res->getBody()->detach());

        self::assertSame(\STREAM_CRYPTO_PROTO_TLSv1_0, $opts['ssl']['min_proto_version']);
        self::assertSame(\STREAM_CRYPTO_PROTO_TLSv1_2, $opts['ssl']['max_proto_version']);
    }

    public function testDeprecatesRawStreamContextMaxProtoVersion()
    {
        if (!\defined('STREAM_CRYPTO_PROTO_TLSv1_2')) {
            self::markTestSkipped('ssl.max_proto_version / STREAM_CRYPTO_PROTO_* require PHP 7.3+.');
        }

        $deprecation = null;
        \set_error_handler(static function (int $severity, string $message) use (&$deprecation): bool {
            $deprecation = $message;

            return true;
        }, \E_USER_DEPRECATED);

        try {
            $this->getSendResult([
                'stream_context' => [
                    'ssl' => [
                        'max_proto_version' => \STREAM_CRYPTO_PROTO_TLSv1_2,
                    ],
                ],
            ]);
        } finally {
            \restore_error_handler();
        }

        self::assertNotNull($deprecation, 'Expected a deprecation for stream_context.ssl.max_proto_version.');
        self::assertStringContainsString('max_proto_version', $deprecation);
        self::assertStringContainsString('crypto_method_max', $deprecation);
    }

    public function testRejectsStreamCryptoMethodMaxWhenProtoConstantsUnavailable()
    {
        if (\defined('STREAM_CRYPTO_PROTO_TLSv1_2')) {
            self::markTestSkipped('PHP supports ssl.max_proto_version; degradation path not applicable.');
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('maximum TLS version control is not supported by your version of PHP');

        // STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT exists since PHP 5.6, so the input
        // is valid; only the PROTO mapping target is missing on PHP < 7.3.
        $this->getSendResult([
            'crypto_method_max' => \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
        ]);
    }

    public function testCanSetPasswordWhenSettingCert()
    {
        $path = __FILE__;
        $res = $this->getSendResult(['cert' => [$path, 'foo']]);
        $opts = \stream_context_get_options($res->getBody()->detach());
        self::assertSame($path, $opts['ssl']['local_cert']);
        self::assertSame('foo', $opts['ssl']['passphrase']);
    }

    public function testCanSetCertWithArrayPathOnly()
    {
        $path = __FILE__;
        $handler = new StreamHandler();
        $options = [];
        $params = [];
        $method = new \ReflectionMethod(StreamHandler::class, 'add_cert');
        if (\PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $method->invokeArgs($handler, [new Request('GET', 'http://example.com'), &$options, [$path], &$params]);

        self::assertSame($path, $options['ssl']['local_cert']);
        self::assertArrayNotHasKey('passphrase', $options['ssl']);
    }

    public function testCanSetCertTypeToPem()
    {
        $response = $this->getSendResult(['cert_type' => 'pem']);

        self::assertSame(200, $response->getStatusCode());
    }

    public function testRejectsNonPemCertType()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The stream handler only supports "PEM" for the cert_type request option.');

        $this->getSendResult(['cert_type' => 'DER']);
    }

    public function testCanSetSslKey()
    {
        $path = __FILE__;
        $res = $this->getSendResult(['ssl_key' => $path]);
        $opts = \stream_context_get_options($res->getBody()->detach());
        self::assertSame($path, $opts['ssl']['local_pk']);
    }

    public function testCanSetPasswordWhenSettingSslKey()
    {
        $path = __FILE__;
        $res = $this->getSendResult(['ssl_key' => [$path, 'foo']]);
        $opts = \stream_context_get_options($res->getBody()->detach());
        self::assertSame($path, $opts['ssl']['local_pk']);
        self::assertSame('foo', $opts['ssl']['passphrase']);
    }

    public function testCanSetCertAndSslKeyWithSamePassword()
    {
        $path = __FILE__;
        $res = $this->getSendResult([
            'cert' => [$path, 'foo'],
            'ssl_key' => [$path, 'foo'],
        ]);
        $opts = \stream_context_get_options($res->getBody()->detach());
        self::assertSame($path, $opts['ssl']['local_cert']);
        self::assertSame($path, $opts['ssl']['local_pk']);
        self::assertSame('foo', $opts['ssl']['passphrase']);
    }

    public function testRejectsCertAndSslKeyWithDifferentPasswords()
    {
        $path = __FILE__;

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot use different passphrases for cert and ssl_key with the stream handler');

        $this->getSendResult([
            'cert' => [$path, 'foo'],
            'ssl_key' => [$path, 'bar'],
        ]);
    }

    public function testCanSetSslKeyWithArrayPathOnly()
    {
        $path = __FILE__;
        $handler = new StreamHandler();
        $options = [];
        $params = [];
        $method = new \ReflectionMethod(StreamHandler::class, 'add_ssl_key');
        if (\PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $method->invokeArgs($handler, [new Request('GET', 'http://example.com'), &$options, [$path], &$params]);

        self::assertSame($path, $options['ssl']['local_pk']);
        self::assertArrayNotHasKey('passphrase', $options['ssl']);
    }

    public function testCanSetSslKeyTypeToPem()
    {
        $response = $this->getSendResult(['ssl_key_type' => 'pem']);

        self::assertSame(200, $response->getStatusCode());
    }

    public function testRejectsNonPemSslKeyType()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The stream handler only supports "PEM" for the ssl_key_type request option.');

        $this->getSendResult(['ssl_key_type' => 'DER']);
    }

    /**
     * @dataProvider invalidCertOptionProvider
     *
     * @param mixed $cert
     */
    public function testEnsuresCertOptionShapeIsValid($cert)
    {
        $handler = new StreamHandler();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid cert request option');
        $handler(new Request('GET', 'http://example.com'), ['cert' => $cert]);
    }

    public static function invalidCertOptionProvider(): array
    {
        return [
            [[]],
            [['passphrase' => 'test']],
            [[new \stdClass(), 'test']],
            [[__FILE__, new \stdClass()]],
            [new \stdClass()],
        ];
    }

    /**
     * @dataProvider invalidSslKeyOptionProvider
     *
     * @param mixed $sslKey
     */
    public function testEnsuresSslKeyOptionShapeIsValid($sslKey)
    {
        $handler = new StreamHandler();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid ssl_key request option');
        $handler(new Request('GET', 'http://example.com'), ['ssl_key' => $sslKey]);
    }

    public static function invalidSslKeyOptionProvider(): array
    {
        return [
            [[]],
            [['passphrase' => 'test']],
            [[new \stdClass(), 'test']],
            [[__FILE__, new \stdClass()]],
            [new \stdClass()],
        ];
    }

    public function testDebugAttributeWritesToStream()
    {
        $this->queueRes();
        $f = \fopen('php://temp', 'w+');
        $this->getSendResult(['debug' => $f]);
        \fseek($f, 0);
        $contents = \stream_get_contents($f);
        self::assertStringContainsString('<GET http://127.0.0.1:8126/> [CONNECT]', $contents);
        self::assertStringContainsString('<GET http://127.0.0.1:8126/> [FILE_SIZE_IS]', $contents);
        self::assertStringContainsString('<GET http://127.0.0.1:8126/> [PROGRESS]', $contents);
    }

    public function testDebugAttributeWritesStreamInfoToBuffer()
    {
        $called = false;
        $this->queueRes();
        $buffer = \fopen('php://temp', 'r+');
        $this->getSendResult([
            'progress' => static function () use (&$called) {
                $called = true;
            },
            'debug' => $buffer,
        ]);
        \fseek($buffer, 0);
        $contents = \stream_get_contents($buffer);
        self::assertStringContainsString('<GET http://127.0.0.1:8126/> [CONNECT]', $contents);
        self::assertStringContainsString('<GET http://127.0.0.1:8126/> [FILE_SIZE_IS] message: "Content-Length: 8"', $contents);
        self::assertStringContainsString('<GET http://127.0.0.1:8126/> [PROGRESS] bytes_max: "8"', $contents);
        self::assertTrue($called);
    }

    public function testDebugAttributeRedactsRequestUriPassword()
    {
        $this->queueRes();
        $f = \fopen('php://temp', 'w+');
        $handler = new StreamHandler();
        $request = new Request('GET', (new Psr7\Uri(Server::$url.'?foo=bar'))->withUserInfo('user', 'secret'));
        $handler($request, ['debug' => $f])->wait();
        \fseek($f, 0);
        $contents = \stream_get_contents($f);
        self::assertStringContainsString('<GET http://user:***@127.0.0.1:8126/?foo=bar> [CONNECT]', $contents);
        self::assertStringNotContainsString('secret', $contents);
    }

    public function testEmitsProgressInformation()
    {
        $called = [];
        $this->queueRes();
        $this->getSendResult([
            'progress' => static function (...$args) use (&$called) {
                $called[] = $args;
            },
        ]);
        self::assertNotEmpty($called);
        self::assertEquals(8, $called[0][0]);
        self::assertEquals(0, $called[0][1]);
    }

    public function testEmitsProgressInformationAndDebugInformation()
    {
        $called = [];
        $this->queueRes();
        $buffer = \fopen('php://memory', 'w+');
        $this->getSendResult([
            'debug' => $buffer,
            'progress' => static function (...$args) use (&$called) {
                $called[] = $args;
            },
        ]);
        self::assertNotEmpty($called);
        self::assertEquals(8, $called[0][0]);
        self::assertEquals(0, $called[0][1]);
        \rewind($buffer);
        self::assertNotEmpty(\stream_get_contents($buffer));
        \fclose($buffer);
    }

    public function testPerformsShallowMergeOfCustomContextOptions()
    {
        $res = $this->getSendResult([
            'stream_context' => [
                'http' => [
                    'request_fulluri' => true,
                ],
                'socket' => [
                    'bindto' => '127.0.0.1:0',
                ],
                'ssl' => [
                    'ciphers' => 'DEFAULT',
                ],
            ],
        ]);
        $opts = \stream_context_get_options($res->getBody()->detach());
        self::assertTrue($opts['http']['request_fulluri']);
        self::assertSame('127.0.0.1:0', $opts['socket']['bindto']);
        self::assertSame('DEFAULT', $opts['ssl']['ciphers']);
    }

    public function testExcludesUriFragmentFromFullRequestUri()
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url.'foo?baz=bar#fragment');
        $response = $handler($request, [
            'stream' => true,
            'stream_context' => [
                'http' => [
                    'request_fulluri' => true,
                ],
            ],
        ])->wait();
        self::assertSame(Server::$url.'foo?baz=bar', $response->getBody()->getMetadata('uri'));
    }

    public function testReturnsLastResponseWhenRawStreamContextFollowsRedirects(): void
    {
        Server::flush();
        Server::enqueue([
            new Response(301, ['Location' => Server::$url.'first', 'Content-Length' => '0']),
            new Response(302, ['Location' => Server::$url.'second', 'Content-Length' => '0']),
            new Response(200, ['Foo' => 'Bar', 'Content-Length' => '8'], 'hi there'),
        ]);
        $handler = new StreamHandler();

        $deprecation = self::captureDeprecation(static function () use ($handler): void {
            $response = $handler(
                new Request('GET', Server::$url),
                ['stream_context' => ['http' => ['follow_location' => 1]]]
            )->wait();

            self::assertSame(200, $response->getStatusCode());
            self::assertSame('Bar', $response->getHeaderLine('Foo'));
            self::assertFalse($response->hasHeader('Location'));
            self::assertSame('hi there', (string) $response->getBody());
        });

        self::assertNotNull($deprecation);
        self::assertStringContainsString('stream_context.http.follow_location', $deprecation);
        self::assertCount(3, Server::received());
    }

    public function testRejectsSecondFinalResponseWhenRawStreamContextDoesNotFollowRedirects(): void
    {
        $handler = new StreamHandler();
        $ref = new \ReflectionObject($handler);
        $createResponse = $ref->getMethod('createResponse');
        if (\PHP_VERSION_ID < 80100) {
            $createResponse->setAccessible(true);
        }

        $promise = $createResponse->invoke(
            $handler,
            new Request('GET', 'http://example.com'),
            ['stream_context' => ['http' => ['follow_location' => 0]]],
            \fopen('php://temp', 'r+'),
            ['HTTP/1.1 302 Found', 'Location: /', 'HTTP/1.1 200 OK'],
            null
        );

        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('An error was encountered while creating the response');

        $promise->wait();
    }

    public function testEnsuresThatStreamContextIsAnArray()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('stream_context must be an array');

        $this->getSendResult(['stream_context' => new \stdClass()]);
    }

    public function testDoesNotAddContentTypeByDefault()
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $request = new Request('PUT', Server::$url, ['Content-Length' => '3'], 'foo');
        $handler($request, []);
        $req = Server::received()[0];
        self::assertEquals('', $req->getHeaderLine('Content-Type'));
        self::assertEquals(3, $req->getHeaderLine('Content-Length'));
    }

    public function testAddsContentLengthByDefault()
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $request = new Request('PUT', Server::$url, [], 'foo');
        $handler($request, []);
        $req = Server::received()[0];
        self::assertEquals(3, $req->getHeaderLine('Content-Length'));
    }

    /**
     * @dataProvider mismatchedContentLengthProvider
     *
     * @param string|StreamInterface $body
     */
    public function testSendsContentLengthMatchingBody(string $method, array $headers, $body, string $sent): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $request = new Request($method, Server::$url, $headers + ['X-Note' => 'Content-Length: recorded'], $body);
        $handler($request, [])->wait();
        $req = Server::received()[0];
        self::assertSame((string) \strlen($sent), $req->getHeaderLine('Content-Length'));
        self::assertSame('Content-Length: recorded', $req->getHeaderLine('X-Note'));
        self::assertSame($sent, (string) $req->getBody());
    }

    public static function mismatchedContentLengthProvider(): iterable
    {
        yield 'equal to the body' => ['PUT', ['Content-Length' => '3'], 'foo', 'foo'];
        yield 'smaller than the body' => ['PUT', ['Content-Length' => '1'], 'foo', 'f'];
        yield 'larger than the body' => ['PUT', ['Content-Length' => '9'], 'foo', 'foo'];
        yield 'lower-case name' => ['PUT', ['content-length' => '9'], 'foo', 'foo'];
        yield 'without a body' => ['GET', ['Content-Length' => '3'], '', ''];
        yield 'body reporting zero size' => ['PUT', [], FnStream::decorate(Psr7\Utils::streamFor('foo'), [
            'getSize' => static function (): ?int {
                return 0;
            },
        ]), ''];
    }

    /**
     * @dataProvider contentLengthBoundProvider
     *
     * @param string|StreamInterface $body
     */
    public function testSendsBodyWithinContentLength(array $headers, $body, string $content): void
    {
        $context = $this->getDefaultContext(new Request('GET', 'http://example.com', $headers, $body));

        self::assertSame($content, $context['http']['content'] ?? '');
        self::assertSame('Content-Length: '.\strlen($content)."\r\nHost: example.com".('' === $content ? '' : "\r\nContent-Type:"), $context['http']['header']);
    }

    public static function contentLengthBoundProvider(): iterable
    {
        yield 'smaller than the body' => [['Content-Length' => '1'], 'foo', 'f'];
        yield 'zero' => [['Content-Length' => '0'], 'foo', ''];
        yield 'repeated' => [['Content-Length' => ['1', '1']], 'foo', 'f'];
        yield 'repeated in one value' => [['Content-Length' => '1, 1'], 'foo', 'f'];
        yield 'repeated with another value' => [['Content-Length' => ['0', '1']], 'foo', 'foo'];
        yield 'larger than the body' => [['Content-Length' => '9'], 'foo', 'foo'];
        yield 'larger than a float' => [['Content-Length' => \str_repeat('9', 400)], 'foo', 'foo'];
        yield 'none' => [[], 'foo', 'foo'];
        yield 'signed' => [['Content-Length' => '+1'], 'foo', 'foo'];
        yield 'not a number' => [['Content-Length' => '1x'], 'foo', 'foo'];

        $body = Psr7\Utils::streamFor('foo');
        $body->read(1);
        yield 'seekable body read before sending' => [['Content-Length' => '2'], $body, 'fo'];

        $body = new Psr7\NoSeekStream(Psr7\Utils::streamFor('foo'));
        $body->read(1);
        yield 'non-seekable body read before sending' => [['Content-Length' => '1'], $body, 'o'];
    }

    /**
     * @dataProvider provisionalTransferEncodingProvider
     */
    public function testSendsContentLengthInsteadOfProvisionalTransferEncoding(string $method, string $contents): void
    {
        $this->queueRes();
        $body = FnStream::decorate(Psr7\Utils::streamFor($contents), [
            'getSize' => static function (): ?int {
                return null;
            },
        ]);
        $client = new Client(['handler' => HandlerStack::create(new StreamHandler())]);
        $client->request($method, Server::$url, ['body' => $body]);
        $req = Server::received()[0];
        self::assertSame((string) \strlen($contents), $req->getHeaderLine('Content-Length'));
        self::assertFalse($req->hasHeader('Transfer-Encoding'));
        self::assertSame($contents, (string) $req->getBody());
    }

    public static function provisionalTransferEncodingProvider(): array
    {
        return [
            'PUT' => ['PUT', 'foo'],
            'empty PUT' => ['PUT', ''],
            'empty POST' => ['POST', ''],
        ];
    }

    /**
     * @dataProvider transferEncodingProvider
     */
    public function testDropsOnlyProvisionalTransferEncoding(array $headers, string $contents, array $options, string $header): void
    {
        $context = $this->getDefaultContext(new Request('PUT', 'http://example.com', $headers, $contents), $options);

        self::assertSame($contents, $context['http']['content'] ?? '');
        self::assertSame($header, $context['http']['header']);
    }

    public static function transferEncodingProvider(): iterable
    {
        $provisional = ['_provisional_transfer_encoding' => true];

        yield 'supplied by the caller' => [['Transfer-Encoding' => 'chunked'], "3\r\nfoo\r\n0\r\n\r\n", [], "Host: example.com\r\nTransfer-Encoding: chunked\r\nContent-Type:"];
        yield 'beside Content-Length' => [['Content-Length' => '1', 'Transfer-Encoding' => 'chunked'], 'foo', [], "Host: example.com\r\nContent-Length: 1\r\nTransfer-Encoding: chunked\r\nContent-Type:"];
        yield 'without a body' => [['Transfer-Encoding' => 'chunked'], '', [], "Host: example.com\r\nTransfer-Encoding: chunked"];
        yield 'rewritten after prepare_body' => [['Transfer-Encoding' => 'gzip, chunked'], 'foo', $provisional, "Host: example.com\r\nTransfer-Encoding: gzip, chunked\r\nContent-Type:"];
        yield 'provisional beside raw content' => [['Transfer-Encoding' => 'chunked'], 'foo', $provisional + ['stream_context' => ['http' => ['content' => 'bar']]], "Host: example.com\r\nTransfer-Encoding: chunked\r\nContent-Type:"];
        yield 'provisional beside another stream context option' => [['Transfer-Encoding' => 'chunked'], 'foo', $provisional + ['stream_context' => ['http' => ['request_fulluri' => true]]], "Content-Length: 3\r\nHost: example.com\r\nContent-Type:"];
        yield 'provisional with a lower-case name' => [['transfer-encoding' => 'chunked', 'Foo' => 'Bar'], 'foo', $provisional, "Content-Length: 3\r\nHost: example.com\r\nFoo: Bar\r\nContent-Type:"];
    }

    /**
     * @dataProvider rawStreamContextProvider
     */
    public function testSendsRawStreamContextOverridesUnchanged(string $method, string $body, string $contentLength, array $http): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $request = new Request($method, Server::$url, ['Content-Length' => $contentLength], $body);
        $deprecation = self::captureDeprecation(static function () use ($handler, $request, $http): void {
            $handler($request, ['stream_context' => ['http' => $http]])->wait();
        });
        $req = Server::received()[0];
        self::assertNotNull($deprecation);
        self::assertSame('3', $req->getHeaderLine('Content-Length'));
        self::assertSame('foo', (string) $req->getBody());
    }

    public static function rawStreamContextProvider(): iterable
    {
        yield 'content' => ['PATCH', '', '3', ['content' => 'foo']];
        yield 'header' => ['PUT', 'foo', '1', ['header' => 'Host: 127.0.0.1:'.Server::$port."\r\nContent-Length: 3"]];
    }

    public function testAddsContentLengthForPUTEvenWhenEmpty()
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $request = new Request('PUT', Server::$url, [], '');
        $handler($request, []);
        $req = Server::received()[0];
        self::assertEquals(0, $req->getHeaderLine('Content-Length'));
    }

    public function testAddsContentLengthForPOSTEvenWhenEmpty()
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $request = new Request('POST', Server::$url, [], '');
        $handler($request, []);
        $req = Server::received()[0];
        self::assertEquals(0, $req->getHeaderLine('Content-Length'));
    }

    public function testDontAddContentLengthForGETEvenWhenEmpty()
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url, [], '');
        $handler($request, []);
        $req = Server::received()[0];
        self::assertSame('', $req->getHeaderLine('Content-Length'));
    }

    public function testSupports100Continue()
    {
        Server::flush();
        $response = new Response(200, ['Test' => 'Hello', 'Content-Length' => '4'], 'test');
        Server::enqueue([$response]);
        $request = new Request('PUT', Server::$url, ['Expect' => '100-Continue'], 'test');
        $handler = new StreamHandler();
        $response = $handler($request, [])->wait();
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Hello', $response->getHeaderLine('Test'));
        self::assertSame('4', $response->getHeaderLine('Content-Length'));
        self::assertSame('test', (string) $response->getBody());
    }

    public function testDoesSleep()
    {
        $response = new Response(200);
        Server::enqueue([$response]);
        $a = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $s = Utils::currentTime();
        $a($request, ['delay' => 0.1])->wait();
        self::assertGreaterThan(0.0001, Utils::currentTime() - $s);
    }

    public function testEnsuresOnHeadersIsCallable()
    {
        $req = new Request('GET', Server::$url);
        $handler = new StreamHandler();

        $this->expectException(\InvalidArgumentException::class);
        $handler($req, ['on_headers' => 'error!']);
    }

    public function testEnsuresProgressIsCallable()
    {
        $req = new Request('GET', 'http://example.com');
        $handler = new StreamHandler();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('progress client option must be callable');
        $handler($req, ['progress' => 'error!']);
    }

    public function testRejectsPromiseWhenOnHeadersFails()
    {
        Server::flush();
        Server::enqueue([
            new Response(200, ['X-Foo' => 'bar'], 'abc 123'),
        ]);
        $req = new Request('GET', Server::$url);
        $handler = new StreamHandler();
        $promise = $handler($req, [
            'on_headers' => static function () {
                throw new \Exception('test');
            },
        ]);

        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('An error was encountered during the on_headers event');
        $promise->wait();
    }

    public function testRejectsPromiseWhenOnHeadersThrowsThrowable()
    {
        Server::flush();
        Server::enqueue([
            new Response(200, ['X-Foo' => 'bar'], 'abc 123'),
        ]);
        $req = new Request('GET', Server::$url);
        $handler = new StreamHandler();
        $promise = $handler($req, [
            'on_headers' => static function (): void {
                throw new \Error('test');
            },
        ]);

        try {
            $promise->wait();
            self::fail('Expected RequestException');
        } catch (RequestException $e) {
            self::assertStringContainsString(
                'An error was encountered during the on_headers event',
                $e->getMessage()
            );
            self::assertInstanceOf(\Error::class, $e->getPrevious());
        }
    }

    public function testSuccessfullyCallsOnHeadersBeforeWritingToSink()
    {
        Server::flush();
        Server::enqueue([
            new Response(200, ['X-Foo' => 'bar'], 'abc 123'),
        ]);
        $req = new Request('GET', Server::$url);
        $got = null;

        $stream = Psr7\Utils::streamFor();
        $stream = FnStream::decorate($stream, [
            'write' => static function ($data) use ($stream, &$got) {
                self::assertNotNull($got);

                return $stream->write($data);
            },
        ]);

        $handler = new StreamHandler();
        $promise = $handler($req, [
            'sink' => $stream,
            'on_headers' => static function (ResponseInterface $res) use (&$got) {
                $got = $res;
                self::assertSame('bar', $res->getHeaderLine('X-Foo'));
            },
        ]);

        $response = $promise->wait();
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('bar', $response->getHeaderLine('X-Foo'));
        self::assertSame('abc 123', (string) $response->getBody());
    }

    public function testInvokesOnStatsOnSuccess()
    {
        Server::flush();
        Server::enqueue([new Response(200)]);
        $req = new Request('GET', Server::$url);
        $gotStats = null;
        $handler = new StreamHandler();
        $promise = $handler($req, [
            'on_stats' => static function (TransferStats $stats) use (&$gotStats) {
                $gotStats = $stats;
            },
        ]);
        $response = $promise->wait();
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(200, $gotStats->getResponse()->getStatusCode());
        self::assertSame(
            Server::$url,
            (string) $gotStats->getEffectiveUri()
        );
        self::assertSame(
            Server::$url,
            (string) $gotStats->getRequest()->getUri()
        );
        self::assertGreaterThan(0, $gotStats->getTransferTime());
    }

    public function testInvokesOnStatsOnError()
    {
        $req = new Request('GET', 'http://127.0.0.1:123');
        $gotStats = null;
        $handler = new StreamHandler();
        $promise = $handler($req, [
            'connect_timeout' => 0.001,
            'timeout' => 0.001,
            'on_stats' => static function (TransferStats $stats) use (&$gotStats) {
                $gotStats = $stats;
            },
        ]);
        $promise->wait(false);
        self::assertFalse($gotStats->hasResponse());
        self::assertSame(
            'http://127.0.0.1:123',
            (string) $gotStats->getEffectiveUri()
        );
        self::assertSame(
            'http://127.0.0.1:123',
            (string) $gotStats->getRequest()->getUri()
        );
        self::assertIsFloat($gotStats->getTransferTime());
        self::assertInstanceOf(
            ConnectException::class,
            $gotStats->getHandlerErrorData()
        );
    }

    public function testStreamIgnoresZeroTimeout()
    {
        Server::flush();
        Server::enqueue([new Response(200)]);
        $req = new Request('GET', Server::$url);
        $handler = new StreamHandler();
        $promise = $handler($req, [
            'connect_timeout' => 10,
            'timeout' => 0,
        ]);
        $response = $promise->wait();
        self::assertSame(200, $response->getStatusCode());
    }

    public function testStreamAcceptsDisabledTransportSharingConstructorOption()
    {
        Server::flush();
        Server::enqueue([new Response(200)]);

        $handler = new StreamHandler(['transport_sharing' => TransportSharing::NONE]);
        $response = $handler(new Request('GET', Server::$url), [])->wait();

        self::assertSame(200, $response->getStatusCode());
    }

    public function testStreamAcceptsNullTransportSharingConstructorOption()
    {
        Server::flush();
        Server::enqueue([new Response(200)]);

        $handler = new StreamHandler(['transport_sharing' => null]);
        $response = $handler(new Request('GET', Server::$url), [])->wait();

        self::assertSame(200, $response->getStatusCode());
    }

    public function testStreamAcceptsPreferredTransportSharingConstructorOption()
    {
        Server::flush();
        Server::enqueue([new Response(200)]);

        $handler = new StreamHandler(['transport_sharing' => TransportSharing::HANDLER_PREFER]);
        $response = $handler(new Request('GET', Server::$url), [])->wait();

        self::assertSame(200, $response->getStatusCode());
    }

    public function testStreamRejectsRequiredTransportSharingConstructorOption()
    {
        $handler = new StreamHandler(['transport_sharing' => TransportSharing::HANDLER_REQUIRE]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('transport_sharing');

        $handler(new Request('GET', Server::$url), []);
    }

    /**
     * @dataProvider requestTransportSharingOptionProvider
     *
     * @param mixed $transportSharing
     */
    public function testStreamIgnoresRequestLevelTransportSharingOption($transportSharing)
    {
        Server::flush();
        Server::enqueue([new Response(200)]);

        $handler = new StreamHandler();
        $response = $handler(new Request('GET', Server::$url), [
            'transport_sharing' => $transportSharing,
        ])->wait();

        self::assertSame(200, $response->getStatusCode());
    }

    public function requestTransportSharingOptionProvider(): iterable
    {
        yield 'null' => [null];
        yield 'none' => [TransportSharing::NONE];
        yield 'handler prefer' => [TransportSharing::HANDLER_PREFER];
        yield 'handler require' => [TransportSharing::HANDLER_REQUIRE];
        yield 'invalid' => ['invalid'];
    }

    public function testDrainsResponseAndReadsAllContentWhenContentLengthIsZero()
    {
        Server::flush();
        Server::enqueue([
            new Response(200, [
                'Foo' => 'Bar',
                'Content-Length' => '0',
            ], 'hi there... This has a lot of data!'),
        ]);
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $response = $handler($request, [])->wait();
        $body = $response->getBody();
        $stream = $body->detach();
        self::assertSame('hi there... This has a lot of data!', \stream_get_contents($stream));
        \fclose($stream);
    }

    public function testHonorsReadTimeout()
    {
        Server::flush();
        $handler = new StreamHandler();
        $response = $handler(
            new Request('GET', Server::$url.'guzzle-server/read-timeout'),
            [
                RequestOptions::READ_TIMEOUT => 1,
                RequestOptions::STREAM => true,
            ]
        )->wait();
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('OK', $response->getReasonPhrase());
        $body = $response->getBody()->detach();
        $line = \fgets($body);
        self::assertSame("sleeping 60 seconds ...\n", $line);
        $line = \fgets($body);
        self::assertFalse($line);
        self::assertTrue(\stream_get_meta_data($body)['timed_out']);
        self::assertFalse(\feof($body));
    }

    public function testHandlesGarbageHttpServerGracefully()
    {
        $handler = new StreamHandler();

        try {
            $handler(
                new Request('GET', Server::$url.'guzzle-server/garbage'),
                [
                    RequestOptions::STREAM => true,
                ]
            )->wait();
            self::fail('Expected an exception');
        } catch (ConnectException $e) {
            self::assertStringContainsString('Connection refused', $e->getMessage());
        } catch (RequestException $e) {
            self::assertStringContainsString('An error was encountered while creating the response', $e->getMessage());
        }
    }

    /**
     * @dataProvider cutOffResponseHeadersProvider
     */
    public function testRejectsResponseHeadersCutOffByConnectionClose(string $bytes)
    {
        Server::flush();
        Server::enqueueRawBytes($bytes);
        $handler = new StreamHandler();

        try {
            $handler(new Request('GET', Server::$url), [])->wait();
            self::fail('Expected RequestException');
        } catch (RequestException $e) {
            self::assertSame('The connection closed before a complete response header block was received', $e->getMessage());
            self::assertNull($e->getResponse());
        }
    }

    public static function cutOffResponseHeadersProvider(): iterable
    {
        yield 'inside a header line' => ["HTTP/1.1 200 OK\r\nFoo: Ba"];
        yield 'before the empty line' => ["HTTP/1.1 200 OK\r\nFoo: Bar\r\n"];
    }

    public function testHandlesInvalidStatusCodeGracefully()
    {
        $handler = new StreamHandler();
        $called = false;
        $stats = null;

        try {
            $handler(
                new Request('GET', Server::$url.'guzzle-server/bad-status'),
                [
                    RequestOptions::STREAM => true,
                    'on_headers' => static function () use (&$called): void {
                        $called = true;
                    },
                    'on_stats' => static function (TransferStats $transferStats) use (&$stats): void {
                        $stats = $transferStats;
                    },
                ]
            )->wait();
            self::fail('Expected RequestException');
        } catch (RequestException $e) {
            self::assertStringContainsString(
                'An error was encountered while creating the response',
                $e->getMessage()
            );
            self::assertFalse($called);
            self::assertFalse($e->hasResponse());
            self::assertNull($e->getResponse());
            self::assertInstanceOf(\InvalidArgumentException::class, $e->getPrevious());
            self::assertInstanceOf(TransferStats::class, $stats);
            self::assertFalse($stats->hasResponse());
            self::assertNull($stats->getResponse());
            self::assertSame($e, $stats->getHandlerErrorData());
        }
    }

    public function testRejectsNonHttpSchemes()
    {
        $handler = new StreamHandler();

        $this->expectException(RequestException::class);
        $this->expectExceptionMessage("The scheme 'file' is not supported.");

        $handler(
            new Request('GET', 'file:///etc/passwd'),
            [
                RequestOptions::STREAM => true,
            ]
        )->wait();
    }

    /**
     * @dataProvider uriMissingSchemeOrHostProvider
     */
    public function testRejectsRequestUriMissingSchemeOrHost($uri)
    {
        $handler = new StreamHandler();

        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('URI must include a scheme and host');

        $handler(
            new Request('GET', $uri),
            [
                RequestOptions::STREAM => true,
            ]
        )->wait();
    }

    public static function uriMissingSchemeOrHostProvider(): iterable
    {
        yield 'relative path' => ['baz'];
        yield 'host-like relative path' => ['gstatic.com/generate_204'];
        yield 'path starting with colon-slash-slash' => ['://gstatic.com/generate_204'];
        yield 'absolute path' => ['/generate_204'];
        yield 'scheme without host' => ['https:/generate_204'];
    }

    public function testProtocolsOptionRejectsDisallowedStreamScheme()
    {
        $handler = new StreamHandler();

        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('not allowed by the protocols request option');

        $handler(
            new Request('GET', Server::$url),
            [
                RequestOptions::STREAM => true,
                RequestOptions::PROTOCOLS => ['https'],
            ]
        )->wait();
    }

    private function parseProxyResult($url)
    {
        $method = new \ReflectionMethod(StreamHandler::class, 'parse_proxy');
        if (\PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        return $method->invokeArgs(new StreamHandler(), [$url]);
    }

    public function proxyParseProvider()
    {
        return [
            'scheme-less host' => [
                'proxy.example.com:8125',
                ['proxy' => 'tcp://proxy.example.com:8125', 'auth' => null],
            ],
            'scheme-less credentials' => [
                'user:pass@proxy.example.com:8125',
                ['proxy' => 'tcp://proxy.example.com:8125', 'auth' => 'Basic '.\base64_encode('user:pass')],
            ],
            'scheme-less username only' => [
                'user@proxy.example.com:8125',
                ['proxy' => 'tcp://proxy.example.com:8125', 'auth' => 'Basic '.\base64_encode('user:')],
            ],
            'scheme-less empty password' => [
                'user:@proxy.example.com:8125',
                ['proxy' => 'tcp://proxy.example.com:8125', 'auth' => 'Basic '.\base64_encode('user:')],
            ],
            'scheme-less empty userinfo' => [
                '@proxy.example.com:8125',
                ['proxy' => 'tcp://proxy.example.com:8125', 'auth' => null],
            ],
            'scheme-less ipv6' => [
                '[::1]:8125',
                ['proxy' => 'tcp://[::1]:8125', 'auth' => null],
            ],
            'scheme-less ipv6 credentials' => [
                'user:pass@[::1]:8125',
                ['proxy' => 'tcp://[::1]:8125', 'auth' => 'Basic '.\base64_encode('user:pass')],
            ],
            'explicit http credentials' => [
                'http://user:pass@proxy.example.com:8125',
                ['proxy' => 'tcp://proxy.example.com:8125', 'auth' => 'Basic '.\base64_encode('user:pass')],
            ],
            'uppercase http scheme' => [
                'HTTP://user:pass@proxy.example.com:8125',
                ['proxy' => 'tcp://proxy.example.com:8125', 'auth' => 'Basic '.\base64_encode('user:pass')],
            ],
            'percent-encoded credentials' => [
                'http://user%40example.org:p%40ss@proxy.example.com:8125',
                ['proxy' => 'tcp://proxy.example.com:8125', 'auth' => 'Basic '.\base64_encode('user@example.org:p@ss')],
            ],
            'percent-encoded colon in username only' => [
                'http://user%3Aname@proxy.example.com:8125',
                ['proxy' => 'tcp://proxy.example.com:8125', 'auth' => 'Basic '.\base64_encode('user:name:')],
            ],
            'percent-encoded slash and percent sign decoded once' => [
                'http://user:a%2Fb%2525@proxy.example.com:8125',
                ['proxy' => 'tcp://proxy.example.com:8125', 'auth' => 'Basic '.\base64_encode('user:a/b%25')],
            ],
            'percent-encoded space and literal plus sign' => [
                'http://user:a%20b+c@proxy.example.com:8125',
                ['proxy' => 'tcp://proxy.example.com:8125', 'auth' => 'Basic '.\base64_encode('user:a b+c')],
            ],
            'raw transport unchanged' => [
                'ssl://proxy.example.com:8125',
                ['proxy' => 'ssl://proxy.example.com:8125', 'auth' => null],
            ],
            'malformed socks-like unchanged' => [
                'socks5:127.0.0.1:1080',
                ['proxy' => 'socks5:127.0.0.1:1080', 'auth' => null],
            ],
            'malformed http-like unchanged' => [
                'http:127.0.0.1:8125',
                ['proxy' => 'http:127.0.0.1:8125', 'auth' => null],
            ],
            'protocol-relative unchanged' => [
                '//proxy.example.com:8125',
                ['proxy' => '//proxy.example.com:8125', 'auth' => null],
            ],
        ];
    }

    /**
     * @dataProvider proxyParseProvider
     */
    public function testTranslatesProxyForStreamContext($url, $expected)
    {
        self::assertSame($expected, $this->parseProxyResult($url));
    }

    public function testAddsProxyAuthorizationHeaderForSchemeLessCredentials()
    {
        $context = $this->getProxyContext('user:pass@proxy.example.com:8125');

        self::assertSame('tcp://proxy.example.com:8125', $context['http']['proxy']);
        self::assertStringContainsString(
            'Proxy-Authorization: Basic '.\base64_encode('user:pass'),
            $context['http']['header']
        );
    }

    public function testRejectsANonAsciiUriHostBeforeOpeningAStream(): void
    {
        $handler = new StreamHandler();

        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('must contain only printable ASCII characters');

        $handler(new Request('GET', "http://local\u{200B}host:1/"), [])->wait();
    }

    public function testRejectsAPercentEncodedUriHostBeforeOpeningAStream(): void
    {
        $handler = new StreamHandler();

        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('must not contain a percent escape');

        $handler(new Request('GET', 'http://%65vil.test:1/'), [])->wait();
    }

    public function testRejectsANonAsciiHostHeaderBeforeOpeningAStream(): void
    {
        $handler = new StreamHandler();
        $request = (new Request('GET', 'http://example.com:1/'))->withHeader('Host', "e\u{200B}vil.test");

        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('The request Host header');

        $handler($request, [])->wait();
    }

    public function testRejectsNonHttpSchemesBeforeANoncanonicalHost(): void
    {
        $handler = new StreamHandler();

        $this->expectException(RequestException::class);
        $this->expectExceptionMessage("The scheme 'file' is not supported.");

        $handler(new Request('GET', "file://e\u{200B}vil.test/etc/passwd"), [])->wait();
    }

    public function testRejectsAMissingHostBeforeANoncanonicalHostHeader(): void
    {
        $handler = new StreamHandler();
        $request = (new Request('GET', 'http:/generate_204'))->withHeader('Host', "e\u{200B}vil.test");

        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('URI must include a scheme and host');

        $handler($request, [])->wait();
    }

    public function testDoesNotReclassifyAHostRejectionAsAConnectionError(): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', 'http://getaddrinfo%2e.test:1/');

        try {
            $handler($request, [])->wait();
            self::fail('Must throw a RequestException.');
        } catch (RequestException $e) {
            self::assertNotInstanceOf(ConnectException::class, $e);
            self::assertStringContainsString('must not contain a percent escape', $e->getMessage());
        }
    }

    public function testDoesNotTransferAForeignUriHostWithAnAuthorityDelimiter(): void
    {
        Server::flush();
        Server::enqueue([new Response(200)]);

        $uri = $this->createMock(UriInterface::class);
        $uri->method('getScheme')->willReturn('http');
        $uri->method('getHost')->willReturn('blocked.example.com@127.0.0.1');
        $uri->method('__toString')->willReturn('http://blocked.example.com@127.0.0.1:'.Server::$port.'/');

        $handler = new StreamHandler();
        $request = (new Request('GET', Server::$url))->withUri($uri, true);

        try {
            $handler($request, [])->wait();
            self::fail('Must throw a RequestException.');
        } catch (RequestException $e) {
            self::assertStringContainsString('must not contain a URI authority delimiter', $e->getMessage());
        }

        self::assertSame([], Server::received());
    }

    public function testDoesNotTransferAForeignUriHostWithBracketsAroundAnIpv4Address(): void
    {
        Server::flush();
        Server::enqueue([new Response(200)]);

        $uri = $this->createMock(UriInterface::class);
        $uri->method('getScheme')->willReturn('http');
        $uri->method('getHost')->willReturn('[127.0.0.1]');
        $uri->method('__toString')->willReturn('http://[127.0.0.1]:'.Server::$port.'/');

        $handler = new StreamHandler();
        $request = (new Request('GET', Server::$url))->withUri($uri, true);

        try {
            $handler($request, [])->wait();
            self::fail('Must throw a RequestException.');
        } catch (RequestException $e) {
            self::assertStringContainsString('must not contain a URI authority delimiter', $e->getMessage());
        }

        self::assertSame([], Server::received());
    }

    private static function captureDeprecation(callable $callback): ?string
    {
        $deprecation = null;
        \set_error_handler(static function (int $severity, string $message) use (&$deprecation): bool {
            if ($severity !== \E_USER_DEPRECATED) {
                return false;
            }

            $deprecation = $message;

            return true;
        }, \E_USER_DEPRECATED);

        try {
            $callback();
        } finally {
            \restore_error_handler();
        }

        return $deprecation;
    }
}
