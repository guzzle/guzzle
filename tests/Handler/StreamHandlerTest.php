<?php

declare(strict_types=1);

namespace GuzzleHttp\Tests\Handler;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\InvalidArgumentException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use GuzzleHttp\Exception\ResponseTransferException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Exception\TlsException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Handler\Clock;
use GuzzleHttp\Handler\StreamHandler;
use GuzzleHttp\Handler\StreamTlsSessionCache;
use GuzzleHttp\Handler\TlsVersion;
use GuzzleHttp\Handler\TransferByteCounter;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Multiplexing;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\ProxyOptions;
use GuzzleHttp\Psr7;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\RedirectMiddleware;
use GuzzleHttp\RequestOptions;
use GuzzleHttp\Server\Server;
use GuzzleHttp\Tests\Psr17SpyFactory;
use GuzzleHttp\Tests\SpyResponse;
use GuzzleHttp\Tests\SpyStream;
use GuzzleHttp\Tests\StrictReadableResourceStreamFactory;
use GuzzleHttp\Tests\UnvalidatedUri;
use GuzzleHttp\Tests\UnvalidatedUriRequest;
use GuzzleHttp\TransferStats;
use GuzzleHttp\TransportSharing;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Client\RequestExceptionInterface;
use Psr\Http\Message\MessageInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;

/**
 * @covers \GuzzleHttp\Handler\StreamHandler
 */
class StreamHandlerTest extends TestCase
{
    use TlsHttpServerFixtureTrait;

    private function queueRes(): void
    {
        Server::flush();
        Server::enqueue([
            new Response(200, [
                'Foo' => 'Bar',
                'Content-Length' => '8',
            ], 'hi there'),
        ]);
    }

    public function testReturnsResponseForSuccessfulRequest(): void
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

    public function testRejectsUnknownConstructorOption(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid StreamHandler constructor option "unknown".');

        new StreamHandler(['unknown' => true]);
    }

    /**
     * @dataProvider connectionCapOptionProvider
     */
    public function testRejectsStreamRequestsWhenConnectionCapsAreConfigured(string $option): void
    {
        $handler = new StreamHandler([$option => 5]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Enabling the "stream" request option on a stream handler configured with the "max_host_connections" or "max_total_connections" option is not supported because streamed connections cannot be capped.');

        $handler(new Request('GET', 'http://localhost/'), ['stream' => true])->wait();
    }

    public function testRejectsOnTrailersRequestOption(): void
    {
        $handler = new StreamHandler();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Passing the "on_trailers" request option to the stream handler is not supported because the stream handler cannot observe trailers.');

        $handler(new Request('GET', 'http://localhost/'), [
            'on_trailers' => static function (): void {
            },
        ])->wait();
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
        $this->expectException(InvalidArgumentException::class);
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

    public function testRejectsEmptyProtocolVersion(): void
    {
        $handler = new StreamHandler();
        $request = self::requestWithProtocolVersion('');

        try {
            $handler($request, [])->wait();
            self::fail('Expected request exception.');
        } catch (RequestException $e) {
            self::assertSame($request, $e->getRequest());
            self::assertNotInstanceOf(ResponseException::class, $e);
            self::assertSame('HTTP protocol version must not be empty.', $e->getMessage());
        }
    }

    public function testRejectsMalformedProtocolVersion(): void
    {
        $handler = new StreamHandler();
        $request = self::requestWithProtocolVersion('HTTP/1.1');

        try {
            $handler($request, [])->wait();
            self::fail('Expected request exception.');
        } catch (RequestException $e) {
            self::assertSame($request, $e->getRequest());
            self::assertNotInstanceOf(ResponseException::class, $e);
            self::assertSame('HTTP protocol version must be a valid HTTP version number.', $e->getMessage());
        }
    }

    /**
     * @dataProvider invalidMethodProvider
     */
    public function testRejectsInvalidMethod(string $method): void
    {
        $handler = new StreamHandler();
        $request = self::requestWithMethod($method);

        try {
            $handler($request, [])->wait();
            self::fail('Expected request exception.');
        } catch (RequestException $e) {
            self::assertSame($request, $e->getRequest());
            self::assertNotInstanceOf(ResponseException::class, $e);
            self::assertSame('HTTP method must be a valid HTTP token.', $e->getMessage());
        }
    }

    public static function invalidMethodProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'crlf' => ["GET /other HTTP/1.1\r\nX-Injected: value\r\nX-Ignored:"];
        yield 'line feed' => ["GET\n"];
        yield 'carriage return' => ["GET\r/other"];
        yield 'slash' => ['GET/other'];
        yield 'space' => ['GET x'];
        yield 'nul' => ["GE\0T"];
    }

    public function testSendsMethodWithEveryTokenCharacter(): void
    {
        $handler = new StreamHandler();
        $response = $handler(self::requestWithMethod("aZ09!#$%&'*+-.^_`|~"), ['stream' => true])->wait();
        $opts = \stream_context_get_options($response->getBody()->detach());

        self::assertSame("aZ09!#$%&'*+-.^_`|~", $opts['http']['method']);
    }

    /**
     * @dataProvider invalidRequestContentLengthProvider
     *
     * @param string|string[] $contentLength
     */
    public function testRejectsInvalidRequestContentLength($contentLength): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url, [
            'Content-Length' => $contentLength,
        ]);

        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('Invalid Content-Length request header');

        $handler($request, [])->wait();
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
            self::fail('An exception was not thrown');
        } catch (RequestException $e) {
            self::assertSame('Request header fields must not contain a carriage return, line feed or NUL byte.', $e->getMessage());
            self::assertSame($request, $e->getRequest());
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
            self::fail('An exception was not thrown');
        } catch (RequestException $e) {
            self::assertSame('Request header names must be valid HTTP tokens.', $e->getMessage());
            self::assertSame($request, $e->getRequest());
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

    /**
     * @dataProvider forceIpResolveIpLiteralProvider
     */
    public function testResolveAddressesDoesNotResolveIpLiterals(string $host, string $forceIpResolve): void
    {
        $request = new Request('GET', 'http://'.$host.'/');

        $method = new \ReflectionMethod(StreamHandler::class, 'resolveAddresses');
        if (\PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        self::assertSame([], $method->invoke(null, $request, ['force_ip_resolve' => $forceIpResolve], $host));
    }

    public static function forceIpResolveIpLiteralProvider(): array
    {
        return [
            ['[::1]', 'v4'],
            ['[::1]', 'v6'],
            ['[2001:db8::1]', 'v4'],
            ['[2001:db8::1]', 'v6'],
            ['127.0.0.1', 'v4'],
            ['127.0.0.1', 'v6'],
            ['127.1', 'v4'],
            ['127.1', 'v6'],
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

        $uri = $method->invoke($handler, $request);

        self::assertSame($expected, $uri->getHost());
    }

    public static function numericIpv4HostProvider(): array
    {
        return [
            'dotted quad' => ['127.0.0.1', '127.0.0.1'],
            'two parts' => ['127.1', '127.0.0.1'],
            'one part' => ['2130706433', '127.0.0.1'],
            'hexadecimal' => ['0x7f000001', '127.0.0.1'],
            'octal' => ['0177.0.0.1', '127.0.0.1'],
            'leading zeros' => ['127.000.000.001', '127.0.0.1'],
            'name' => ['example.com', 'example.com'],
            'numeric label' => ['foo.1', 'foo.1'],
            'octet out of range' => ['127.0.0.256', '127.0.0.256'],
            'five parts' => ['1.2.3.4.5', '1.2.3.4.5'],
            'invalid octal digit' => ['08', '08'],
            'ipv6 literal' => ['[::1]', '[::1]'],
        ];
    }

    public function testForceIpResolveUsesTheSystemResolver(): void
    {
        Server::flush();
        Server::enqueue([new Response(200)]);

        $handler = new StreamHandler();
        $_SERVER['gethostbynamel'] = ['example.test' => ['127.0.0.1']];

        try {
            $response = $handler(new Request('GET', 'http://example.test:8126/'), ['force_ip_resolve' => 'v4'])->wait();
        } finally {
            unset($_SERVER['gethostbynamel']);
        }

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('example.test:8126', Server::received()[0]->getHeaderLine('Host'));
    }

    public function testForceIpResolveReportsAnIpv6LookupFailure(): void
    {
        $handler = new StreamHandler();
        // A label of more than 63 bytes cannot be put in a DNS query.
        $host = \str_repeat('a', 64).'.test';

        $this->expectException(ConnectException::class);
        $this->expectExceptionMessage("Could not resolve IPv6 address for host '".$host."'");

        $handler(new Request('GET', 'http://'.$host.'/'), ['force_ip_resolve' => 'v6'])->wait();
    }

    public function testForceIpResolveTriesEveryAddress(): void
    {
        if (\PHP_OS_FAMILY === 'Darwin') {
            self::markTestSkipped('macOS does not answer on 127.0.0.2.');
        }

        Server::flush();
        Server::enqueue([new Response(200)]);

        $handler = new StreamHandler();
        $_SERVER['gethostbynamel'] = ['example.test' => ['127.0.0.2', '127.0.0.1']];

        try {
            $response = $handler(new Request('GET', 'http://example.test:8126/'), ['force_ip_resolve' => 'v4'])->wait();
        } finally {
            unset($_SERVER['gethostbynamel']);
        }

        self::assertSame(200, $response->getStatusCode());
    }

    public function testForceIpResolveDoesNotTryTheNextAddressAfterSendingTheRequest(): void
    {
        Server::flush();
        Server::enqueueRawBytes('');

        $handler = new StreamHandler();
        $_SERVER['gethostbynamel'] = ['example.test' => ['127.0.0.1', '127.0.0.1']];

        try {
            $handler(new Request('GET', 'http://example.test:8126/'), ['force_ip_resolve' => 'v4'])->wait();
            self::fail('Expected NetworkException');
        } catch (NetworkException $e) {
            self::assertCount(1, Server::received());
        } finally {
            unset($_SERVER['gethostbynamel']);
        }
    }

    public function testForceIpResolveAppliesToTheProxy(): void
    {
        Server::flush();
        Server::enqueue([new Response(200)]);

        $handler = new StreamHandler();
        $_SERVER['gethostbynamel'] = ['proxy.example.test' => ['127.0.0.1'], 'example.test' => false];

        try {
            $response = $handler(new Request('GET', 'http://example.test/'), [
                'proxy' => 'http://proxy.example.test:8126',
                'force_ip_resolve' => 'v4',
                'stream' => true,
            ])->wait();
        } finally {
            unset($_SERVER['gethostbynamel']);
        }

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('http://example.test/', $response->getBody()->getMetadata('uri'));
        self::assertSame('example.test', Server::received()[0]->getHeaderLine('Host'));
    }

    public function testForceIpResolveFailureReportsTheRequest(): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', 'http://example.test/');
        $stats = null;
        $_SERVER['gethostbynamel'] = ['example.test' => false];

        try {
            $handler($request, [
                'force_ip_resolve' => 'v4',
                'on_stats' => static function (TransferStats $transferStats) use (&$stats): void {
                    $stats = $transferStats;
                },
            ])->wait();
            self::fail('An exception was not thrown');
        } catch (ConnectException $e) {
            self::assertSame("Could not resolve IPv4 address for host 'example.test'", $e->getMessage());
            self::assertSame($request, $e->getRequest());
            self::assertInstanceOf(TransferStats::class, $stats);
            self::assertSame($e, $stats->getHandlerErrorData());
        } finally {
            unset($_SERVER['gethostbynamel']);
        }
    }

    /**
     * @dataProvider numericIpv4PeerNameProvider
     */
    public function testDefaultContextFoldsNumericIpv4PeerName(string $host, string $expected): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', 'https://'.$host.'/');

        $method = new \ReflectionMethod(StreamHandler::class, 'getDefaultContext');
        if (\PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $context = $method->invoke($handler, $request, '');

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
            'ipv6 literal' => ['[::1]', '::1'],
        ];
    }

    public static function invalidRequestContentLengthProvider(): iterable
    {
        return [
            'empty' => [''],
            'empty comma member' => ['3,'],
            'non digit' => ['abc'],
            'partial numeric' => ['3abc'],
            'signed' => ['-1'],
            'decimal' => ['3.0'],
            'conflicting comma' => ['3, 5'],
            'conflicting duplicate' => [['3', '5']],
        ];
    }

    public function testPrepareRequestFailureDoesNotInvokeOnStats(): void
    {
        $handler = new StreamHandler();
        $called = false;
        $request = new Request('GET', Server::$url, [
            'Content-Length' => 'abc',
        ]);

        try {
            $handler($request, [
                'on_stats' => static function () use (&$called): void {
                    $called = true;
                },
            ])->wait();

            self::fail('Expected RequestException');
        } catch (RequestException $e) {
            self::assertSame($request, $e->getRequest());
            self::assertSame(
                'Invalid Content-Length request header: value is not a non-negative decimal integer',
                $e->getMessage()
            );
        }

        self::assertFalse($called);
    }

    public function testRequestBodyGetSizeTimeoutRejectsAsRequestExceptionWithoutStats(): void
    {
        $handler = new StreamHandler();
        $called = false;
        $previous = new Psr7\Exception\TimeoutException('Unable to determine stream size: timed out');
        $body = FnStream::decorate(Psr7\Utils::streamFor('data'), [
            'getSize' => static function () use ($previous): ?int {
                throw $previous;
            },
        ]);
        $request = new Request('PUT', Server::$url, [], $body);

        try {
            $handler($request, [
                'on_stats' => static function () use (&$called): void {
                    $called = true;
                },
            ])->wait();

            self::fail('Expected RequestException');
        } catch (RequestException $e) {
            self::assertSame($request, $e->getRequest());
            self::assertSame('Timed out while determining the request body size', $e->getMessage());
            self::assertSame($previous, $e->getPrevious());
            self::assertInstanceOf(RequestExceptionInterface::class, $e);
            self::assertNotInstanceOf(ResponseException::class, $e);
            self::assertNotInstanceOf(NetworkExceptionInterface::class, $e);
        }

        self::assertFalse($called);
    }

    public function testRequestBodyGetSizeFailureUsesFallbackMessageWhenMessageEmpty(): void
    {
        $handler = new StreamHandler();
        $previous = new \RuntimeException('');
        $body = FnStream::decorate(Psr7\Utils::streamFor('data'), [
            'getSize' => static function () use ($previous): ?int {
                throw $previous;
            },
        ]);
        $request = new Request('PUT', Server::$url, [], $body);

        try {
            $handler($request, [])->wait();

            self::fail('Expected RequestException');
        } catch (RequestException $e) {
            self::assertSame($request, $e->getRequest());
            self::assertSame('Failed to determine the request body size', $e->getMessage());
            self::assertSame($previous, $e->getPrevious());
        }
    }

    public function testRejectsInvalidRequestContentLengthBeforeAddingEmptyBodyDefault(): void
    {
        $handler = new StreamHandler();
        $request = new Request('PUT', Server::$url, [
            'Content-Length' => 'abc',
        ]);

        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('Invalid Content-Length request header');

        $handler($request, [])->wait();
    }

    public function testAddsErrorToResponse(): void
    {
        $handler = new StreamHandler();

        $this->expectException(ConnectException::class);
        $handler(
            new Request('GET', 'http://localhost:123'),
            ['timeout' => 0.01]
        )->wait();
    }

    /**
     * @dataProvider resolverWordProvider
     */
    public function testUrlTextDoesNotMakeUnansweredRequestConnectException(string $path): void
    {
        Server::flush();
        Server::enqueueRawBytes('');
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url.$path);

        try {
            $handler($request, [])->wait();
            self::fail('Expected TransferException');
        } catch (TransferException $e) {
            self::assertSame($request, $e->getRequest());
            self::assertStringContainsString('HTTP request failed!', $e->getMessage());
            self::assertNotInstanceOf(ConnectException::class, $e);
        }
    }

    public static function resolverWordProvider(): iterable
    {
        yield 'function name' => ['getaddrinfo'];
        yield 'message prefix' => ['php_network_getaddresses:'];
    }

    public function testDoesNotLeakRequestUriCredentialsInConnectionErrorMessage(): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', 'http://STREAM_USER:STREAM_PASSWORD@localhost:123/path?token=STREAM_QUERY#STREAM_FRAGMENT');
        $promise = $handler($request, ['timeout' => 0.01]);

        try {
            $promise->wait();
            self::fail('Expected ConnectException');
        } catch (ConnectException $e) {
            self::assertSame($request, $e->getRequest());
            self::assertStringNotContainsString('STREAM_USER', $e->getMessage());
            self::assertStringNotContainsString('STREAM_PASSWORD', $e->getMessage());
            self::assertStringNotContainsString('STREAM_QUERY', $e->getMessage());
            self::assertStringNotContainsString('STREAM_FRAGMENT', $e->getMessage());
            self::assertInstanceOf(\RuntimeException::class, $e->getPrevious());
            self::assertStringNotContainsString('STREAM_USER', $e->getPrevious()->getMessage());
            self::assertStringNotContainsString('STREAM_PASSWORD', $e->getPrevious()->getMessage());
            self::assertStringNotContainsString('STREAM_QUERY', $e->getPrevious()->getMessage());
            self::assertStringNotContainsString('STREAM_FRAGMENT', $e->getPrevious()->getMessage());
        }
    }

    /**
     * @dataProvider rewrittenQueryProvider
     */
    public function testDoesNotLeakRequestUriQueryInConnectionErrorMessageWhenPhpRewritesUrl(string $uri, string $htmlErrors): void
    {
        $handler = new StreamHandler();
        $previous = \ini_set('html_errors', $htmlErrors);

        try {
            $handler(new Request('GET', $uri), ['timeout' => 0.01])->wait();
            self::fail('Expected ConnectException');
        } catch (ConnectException $e) {
            self::assertStringNotContainsString('STREAM_QUERY', $e->getMessage());
            self::assertInstanceOf(\RuntimeException::class, $e->getPrevious());
            self::assertStringNotContainsString('STREAM_QUERY', $e->getPrevious()->getMessage());
        } finally {
            if ($previous !== false) {
                \ini_set('html_errors', $previous);
            }
        }
    }

    public static function rewrittenQueryProvider(): iterable
    {
        yield 'at sign in query' => ['http://localhost:123/path?email=user@example.org&token=STREAM_QUERY', '0'];
        yield 'html_errors' => ['http://localhost:123/path?name=o\'neil&token=STREAM_QUERY', '1'];
    }

    /**
     * @dataProvider emptyReplyOptionsProvider
     */
    public function testEmptyReplyIsNetworkException(array $options): void
    {
        Server::flush();
        Server::enqueueRawBytes('');
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);

        try {
            $handler($request, $options)->wait();
            self::fail('Expected NetworkException');
        } catch (NetworkException $e) {
            self::assertSame($request, $e->getRequest());
            self::assertStringContainsString('HTTP request failed!', $e->getMessage());
            self::assertNotInstanceOf(ConnectException::class, $e);
            self::assertNotInstanceOf(NetworkTimeoutException::class, $e);
        }
    }

    public static function emptyReplyOptionsProvider(): iterable
    {
        yield 'timeout not reached' => [[RequestOptions::TIMEOUT => 10]];
        yield 'timeouts disabled' => [[RequestOptions::TIMEOUT => 0, RequestOptions::READ_TIMEOUT => 0]];
    }

    public function testClassifiesStreamTimeoutErrors(): void
    {
        self::assertTrue($this->matchesStreamHandlerError('isConnectTimeoutError', 'fopen(): SSL: Handshake timed out'));
        self::assertTrue($this->matchesStreamHandlerError('isConnectTimeoutError', 'fopen(): Failed to open stream: Connection timed out'));
        self::assertTrue($this->matchesStreamHandlerError('isConnectTimeoutError', 'fopen(): Failed to open stream: Operation timed out'));
        self::assertTrue($this->matchesStreamHandlerError('isConnectTimeoutError', 'stream_socket_client(): Unable to connect to example.test:443 (Operation timed out)'));
        // Windows WSAETIMEDOUT (errno 10060) wording matches for both connect-phase
        // and post-connect send timeouts; the send-error matcher is checked first.
        self::assertTrue($this->matchesStreamHandlerError('isConnectTimeoutError', 'A connection attempt failed because the connected party did not properly respond after a period of time, or established connection failed because connected host has failed to respond'));
        self::assertTrue($this->matchesStreamHandlerError('isConnectTimeoutError', 'Send of 65536 bytes failed with errno=10060 A connection attempt failed because the connected party did not properly respond after a period of time, or established connection failed because connected host has failed to respond'));
        self::assertFalse($this->matchesStreamHandlerError('isConnectTimeoutError', 'HTTP request failed!'));
        self::assertFalse($this->matchesStreamHandlerError('isConnectionError', 'fopen(): SSL: Handshake timed out'));
    }

    public function testClassifiesStreamTlsErrors(): void
    {
        $file = '; [file] StreamHandler.php; [line] 1';
        $failed = '[message] fopen(): Failed to enable crypto'.$file.'; [message] fopen(https://example.test/): Failed to open stream: operation failed'.$file;
        $open = $file.'; '.$failed;
        $openssl = 'Error creating resource: [message] fopen(): SSL operation failed with code 1. OpenSSL Error messages:\x0A';

        // PHP's own words, the same from PHP 8.0 to 8.6 but for the quotes.
        self::assertTrue($this->matchesStreamHandlerError('isTlsError', "Error creating resource: [message] fopen(): Unable to set local cert chain file `/tmp/cert.pem'; Check that your cafile/capath settings include details of your certificate and its issuer".$open));
        self::assertTrue($this->matchesStreamHandlerError('isTlsError', "Error creating resource: [message] fopen(): Unable to set private key file `/tmp/key.pem'".$open));
        self::assertTrue($this->matchesStreamHandlerError('isTlsError', "Error creating resource: [message] failed loading cafile stream: `/tmp/ca.pem'".$open));
        self::assertTrue($this->matchesStreamHandlerError('isTlsError', "Error creating resource: [message] fopen(): no valid certs found cafile stream: '/tmp/ca.pem'".$open));
        self::assertTrue($this->matchesStreamHandlerError('isTlsError', "Error creating resource: [message] fopen(): Peer certificate subjectAltName did not match expected name `other.test'".$open));
        self::assertTrue($this->matchesStreamHandlerError('isTlsError', 'Error creating resource: [message] fopen(): Could not verify peer: code:18 self-signed certificate'.$open));
        self::assertTrue($this->matchesStreamHandlerError('isTlsError', 'Error creating resource: [message] fopen(): peer_fingerprint match failure'.$open));
        // PHP 8.6 only.
        self::assertTrue($this->matchesStreamHandlerError('isTlsError', "Error creating resource: [message] fopen(): peer_fingerprint length doesn't match a md5 or sha1 hash".$open));

        // OpenSSL's line, as PHP frames it.
        self::assertTrue($this->matchesStreamHandlerError('isTlsError', $openssl.'error:0A000410:SSL routines::ssl/tls alert handshake failure'.$open));

        // An alert that does not say the offer was refused.
        self::assertFalse($this->matchesStreamHandlerError('isTlsError', $openssl.'error:0A000438:SSL routines::tlsv1 alert internal error'.$open));
        // A warning that does not fail the open may precede any failure.
        self::assertFalse($this->matchesStreamHandlerError('isTlsError', 'Error creating resource: [message] fopen(): Private key does not match certificate!'.$file.'; [message] fopen(): SSL: Connection reset by peer'.$open));
        // A path PHP quotes must not supply OpenSSL's line.
        self::assertFalse($this->matchesStreamHandlerError('isTlsError', "Error creating resource: [message] fopen(): Unable to get real path of certificate file `/tmp/error:0A000410:SSL routines::x'".$open));
        // Nor may the path of the handler's file, which follows each message.
        $path = '/srv/Failed to enable crypto/peer certificate/OpenSSL Error messages:\x0Aerror:0A000410:SSL routines::x/StreamHandler.php';
        self::assertFalse($this->matchesStreamHandlerError('isTlsError', \str_replace('StreamHandler.php', $path, 'Error creating resource: '.$failed)));
        $sent = $openssl.'error:0A00045C:SSL routines::tlsv13 alert certificate required'.$file.'; [message] fopen(https://example.test/): Failed to open stream: HTTP request failed!'.$file;
        self::assertFalse($this->matchesStreamHandlerError('isTlsError', \str_replace('StreamHandler.php', $path, $sent)));
    }

    public function testClassifiesStreamConnectionErrors(): void
    {
        self::assertTrue($this->matchesStreamHandlerError('isConnectionError', 'php_network_getaddresses: getaddrinfo for example.test failed'));
        // PHP 8.0 and older do not name the host.
        self::assertTrue($this->matchesStreamHandlerError('isConnectionError', 'php_network_getaddresses: getaddrinfo failed: Name or service not known'));
        self::assertTrue($this->matchesStreamHandlerError('isConnectionError', 'Unable to connect to example.test:80'));
        self::assertTrue($this->matchesStreamHandlerError('isConnectionError', 'fopen(): Failed to open stream: Connection refused'));
        self::assertTrue($this->matchesStreamHandlerError('isConnectionError', 'fopen(): Failed to open stream: No connection could be made because the target machine actively refused it'));
        self::assertTrue($this->matchesStreamHandlerError('isConnectionError', 'Cannot connect to HTTPS server through proxy'));
        self::assertTrue($this->matchesStreamHandlerError('isConnectionError', 'Failed to enable crypto'));
        self::assertTrue($this->matchesStreamHandlerError('isConnectionError', 'fopen(): Failed to open stream: Network is unreachable'));
        self::assertTrue($this->matchesStreamHandlerError('isConnectionError', 'fopen(): Failed to open stream: No route to host'));
        self::assertTrue($this->matchesStreamHandlerError('isConnectionError', 'fopen(): Failed to open stream: Host is down'));
        self::assertTrue($this->matchesStreamHandlerError('isConnectionError', 'A connection attempt failed because the connected party did not properly respond after a period of time'));
        self::assertFalse($this->matchesStreamHandlerError('isConnectionError', 'HTTP request failed!'));
        // PHP 8.5 and older quote the URL, which must not supply a match.
        self::assertFalse($this->matchesStreamHandlerError('isConnectionError', 'fopen(http://getaddrinfo.example.test/getaddrinfo): Failed to open stream: HTTP request failed!'));
        self::assertFalse($this->matchesStreamHandlerError('isConnectionError', 'fopen(http://example.test/php_network_getaddresses:): Failed to open stream: HTTP request failed!'));
    }

    public function testClassifiesStreamAddressErrors(): void
    {
        self::assertTrue($this->matchesStreamHandlerError('isAddressError', 'Error creating resource: [message] fopen(http://127.0.0.2/): Failed to open stream: Connection refused; [file] StreamHandler.php; [line] 1'));
        self::assertTrue($this->matchesStreamHandlerError('isAddressError', 'Error creating resource: [message] fopen(http://127.0.0.2/): Failed to open stream: No route to host; [file] StreamHandler.php; [line] 1'));
        // A timeout ends PHP's own loop over the addresses of a name.
        self::assertFalse($this->matchesStreamHandlerError('isAddressError', 'Error creating resource: [message] fopen(http://127.0.0.2/): Failed to open stream: Connection timed out; [file] StreamHandler.php; [line] 1'));
        // A proxy or TLS failure follows a connection.
        self::assertFalse($this->matchesStreamHandlerError('isAddressError', 'Error creating resource: [message] fopen(https://example.test/): Failed to open stream: Cannot connect to HTTPS server through proxy; [file] StreamHandler.php; [line] 1'));
        self::assertFalse($this->matchesStreamHandlerError('isAddressError', 'Error creating resource: [message] fopen(): Failed to enable crypto; [file] StreamHandler.php; [line] 1; [message] fopen(https://127.0.0.2/): Failed to open stream: Connection refused; [file] StreamHandler.php; [line] 1'));
        self::assertFalse($this->matchesStreamHandlerError('isAddressError', 'Error creating resource: [message] fopen(): Send of 4 bytes failed with errno=111 Connection refused; [file] StreamHandler.php; [line] 1; [message] fopen(http://127.0.0.2/): Failed to open stream: HTTP request failed!; [file] StreamHandler.php; [line] 1'));
        // PHP 8.5 and older quote the URL, which must not supply a match.
        self::assertFalse($this->matchesStreamHandlerError('isAddressError', 'Error creating resource: [message] fopen(http://127.0.0.2/open stream: Connection refused): Failed to open stream: HTTP request failed!; [file] StreamHandler.php; [line] 1'));
        // Nor must the file path.
        self::assertFalse($this->matchesStreamHandlerError('isAddressError', 'Error creating resource: [message] fopen(http://127.0.0.2/): Failed to open stream: HTTP request failed!; [file] /Host is down/StreamHandler.php; [line] 1'));
    }

    public function testClassifiesStreamSendErrors(): void
    {
        self::assertTrue($this->matchesStreamHandlerError('isSendError', 'Send of 65536 bytes failed with errno=110 Connection timed out'));
        self::assertTrue($this->matchesStreamHandlerError('isSendError', 'Send of 8192 bytes failed with errno=60 Operation timed out'));
        self::assertFalse($this->matchesStreamHandlerError('isSendError', 'fopen(): Failed to open stream: Connection timed out'));
        self::assertFalse($this->matchesStreamHandlerError('isSendError', 'HTTP request failed!'));
    }

    public function testClassifiesStreamNetworkErrors(): void
    {
        // PHP reports a request that got no response this way.
        self::assertTrue($this->matchesStreamHandlerError('isNetworkError', 'fopen(http://example.test/): Failed to open stream: HTTP request failed!'));
        self::assertTrue($this->matchesStreamHandlerError('isNetworkError', 'SSL: Connection reset by peer'));
        self::assertTrue($this->matchesStreamHandlerError('isNetworkError', 'SSL: Broken pipe'));
        // OpenSSL 3.0+ reports a peer closing the connection without close_notify this way.
        self::assertTrue($this->matchesStreamHandlerError('isNetworkError', 'SSL operation failed with code 1. OpenSSL Error messages: error:0A000126:SSL routines::unexpected eof while reading'));
        // A bare connect-phase reset (no "SSL:" prefix) is not a network error.
        self::assertFalse($this->matchesStreamHandlerError('isNetworkError', 'fopen(): Failed to open stream: Connection reset by peer'));
        self::assertFalse($this->matchesStreamHandlerError('isNetworkError', 'fopen(): Failed to open stream: Connection refused'));
    }

    public function testClassifiesStreamNoResponseErrors(): void
    {
        self::assertTrue($this->matchesStreamHandlerError('isNoResponseError', 'Error creating resource: [message] fopen(http://example.test/): Failed to open stream: HTTP request failed!; [file] StreamHandler.php; [line] 1'));
        // A failure with a cause of its own is never judged by the clock.
        self::assertFalse($this->matchesStreamHandlerError('isNoResponseError', 'Error creating resource: [message] fopen(): SSL operation failed with code 5; [file] StreamHandler.php; [line] 1; [message] fopen(https://example.test/): Failed to open stream: HTTP request failed!; [file] StreamHandler.php; [line] 1'));
        self::assertFalse($this->matchesStreamHandlerError('isNoResponseError', 'Error creating resource: [message] fopen(http://example.test/): Failed to open stream: Connection refused; [file] StreamHandler.php; [line] 1'));
    }

    public function testClassifiesDirectStructuredSslUnsupportedError(): void
    {
        $e = $this->createStreamFailureException('stream failed', ['SslNotSupported']);

        self::assertInstanceOf(ConnectException::class, $e);
        self::assertNotInstanceOf(ConnectTimeoutException::class, $e);
    }

    public function testTimeoutMessageTakesPrecedenceOverDirectSslUnsupportedCode(): void
    {
        $e = $this->createStreamFailureException('Operation timed out', ['SslNotSupported']);

        self::assertInstanceOf(ConnectTimeoutException::class, $e);
    }

    public function testClassifiesStructuredStreamNetworkErrorBeforeTimeoutMessage(): void
    {
        $e = $this->createStreamFailureException('Operation timed out', ['NetworkSendFailed']);

        self::assertInstanceOf(NetworkTimeoutException::class, $e);
        self::assertNotInstanceOf(ConnectTimeoutException::class, $e);
    }

    public function testClassifiesStructuredStreamSendErrorAsNetworkError(): void
    {
        $e = $this->createStreamFailureException('stream failed', ['NetworkSendFailed']);

        self::assertInstanceOf(NetworkException::class, $e);
        self::assertNotInstanceOf(NetworkTimeoutException::class, $e);
    }

    public function testClassifiesStructuredStreamCertificatePolicyErrorAsTlsError(): void
    {
        $e = $this->createStreamFailureException(
            'Error creating resource: [message] fopen(): Could not get peer certificate; [file] StreamHandler.php; [line] 1; [message] fopen(): Failed to enable crypto; [file] StreamHandler.php; [line] 1',
            ['NetworkRecvFailed', 'ProtocolError']
        );

        self::assertInstanceOf(TlsException::class, $e);
    }

    public function testTimeoutMessageTakesPrecedenceOverTlsError(): void
    {
        $e = $this->createStreamFailureException('Error creating resource: [message] fopen(): SSL: Handshake timed out; [file] StreamHandler.php; [line] 1; [message] fopen(): Could not get peer certificate; [file] StreamHandler.php; [line] 1; [message] fopen(): Failed to enable crypto; [file] StreamHandler.php; [line] 1', []);

        self::assertInstanceOf(ConnectTimeoutException::class, $e);
    }

    public function testClassifiesCutTlsHandshakeAsConnectionError(): void
    {
        $e = $this->createStreamFailureException('Error creating resource: [message] fopen(): SSL: Connection reset by peer; [file] StreamHandler.php; [line] 1; [message] fopen(): Failed to enable crypto; [file] StreamHandler.php; [line] 1', []);

        self::assertInstanceOf(ConnectException::class, $e);
        self::assertNotInstanceOf(ConnectTimeoutException::class, $e);
    }

    public function testIgnoresGenericStructuredStreamOpenError(): void
    {
        $e = $this->createStreamFailureException('stream failed', ['OpenFailed']);

        self::assertInstanceOf(RequestException::class, $e);
        self::assertNotInstanceOf(NetworkExceptionInterface::class, $e);
    }

    public function testClassifiesCollapsedProxyTlsFailureByMessage(): void
    {
        $e = $this->createStreamFailureException('Failed to open stream: Cannot connect to HTTPS server through proxy', ['OpenFailed']);

        self::assertInstanceOf(ConnectException::class, $e);
        self::assertNotInstanceOf(ConnectTimeoutException::class, $e);
    }

    public function testStructuredStreamErrorHandlerStopsCapturingAndDeduplicates(): void
    {
        if (\PHP_VERSION_ID < 80600 || !\class_exists(\StreamError::class, false)) {
            self::markTestSkipped('PHP 8.6 structured stream errors are required.');
        }

        $handler = new StreamHandler();
        $context = [];
        $streamErrorCodes = [];
        $captureStreamErrors = true;
        $method = new \ReflectionMethod($handler, 'addStructuredStreamErrorHandler');
        $method->invokeArgs($handler, [&$context, &$streamErrorCodes, &$captureStreamErrors]);

        $errorHandler = $context['stream']['error_handler'];
        $networkSendFailed = (object) ['code' => (object) ['name' => 'NetworkSendFailed']];
        $errorHandler([$networkSendFailed, $networkSendFailed]);

        self::assertSame(['NetworkSendFailed'], $streamErrorCodes);

        $captureStreamErrors = false;
        $errorHandler([(object) ['code' => (object) ['name' => 'OpenFailed']]]);

        self::assertSame(['NetworkSendFailed'], $streamErrorCodes);
    }

    public function testRejectsRequestExceptionWhenRequestBodyReadTimesOut(): void
    {
        $handler = new StreamHandler();
        $previous = new Psr7\Exception\TimeoutException('Unable to read stream contents: timed out');
        $body = FnStream::decorate(Psr7\Utils::streamFor('data'), [
            'getSize' => static function (): ?int {
                return null;
            },
            '__toString' => static function () use ($previous): string {
                throw $previous;
            },
        ]);
        $request = new Request('PUT', Server::$url, [], $body);
        $called = false;

        try {
            $handler($request, [
                'on_stats' => static function () use (&$called): void {
                    $called = true;
                },
            ])->wait();

            self::fail('Expected RequestException');
        } catch (RequestException $e) {
            $exceptionRequest = $e->getRequest();
            self::assertSame($request->getMethod(), $exceptionRequest->getMethod());
            self::assertSame((string) $request->getUri(), (string) $exceptionRequest->getUri());
            self::assertSame('Timed out while reading the request body', $e->getMessage());
            self::assertSame($previous, $e->getPrevious());
            self::assertInstanceOf(RequestExceptionInterface::class, $e);
            self::assertNotInstanceOf(NetworkExceptionInterface::class, $e);
            self::assertNotInstanceOf(ResponseException::class, $e);
        }

        self::assertFalse($called);
    }

    public function testRequestBodyReadFailureUsesFallbackMessageWhenMessageEmpty(): void
    {
        $handler = new StreamHandler();
        $previous = new \RuntimeException('');
        $body = FnStream::decorate(Psr7\Utils::streamFor('data'), [
            'getSize' => static function (): ?int {
                return null;
            },
            '__toString' => static function () use ($previous): string {
                throw $previous;
            },
        ]);
        $request = new Request('PUT', Server::$url, [], $body);

        try {
            $handler($request, [])->wait();

            self::fail('Expected RequestException');
        } catch (RequestException $e) {
            $exceptionRequest = $e->getRequest();
            self::assertSame($request->getMethod(), $exceptionRequest->getMethod());
            self::assertSame((string) $request->getUri(), (string) $exceptionRequest->getUri());
            self::assertSame('Failed to read the request body', $e->getMessage());
            self::assertSame($previous, $e->getPrevious());
        }
    }

    /**
     * @dataProvider transportLookingRequestBodyFailureMessageProvider
     */
    public function testRequestBodyFailureIsNotRepromotedToNetworkExceptionByMessage(string $message): void
    {
        $handler = new StreamHandler();
        $previous = new \RuntimeException($message);
        $body = FnStream::decorate(Psr7\Utils::streamFor('x'), [
            'getSize' => static function (): ?int {
                return null;
            },
            '__toString' => static function () use ($previous): string {
                throw $previous;
            },
        ]);
        $request = new Request('PUT', Server::$url, [], $body);

        try {
            $handler($request, [])->wait();

            self::fail('Expected RequestException');
        } catch (RequestException $e) {
            $exceptionRequest = $e->getRequest();
            self::assertSame($request->getMethod(), $exceptionRequest->getMethod());
            self::assertSame((string) $request->getUri(), (string) $exceptionRequest->getUri());
            self::assertSame($message, $e->getMessage());
            self::assertSame($previous, $e->getPrevious());
            self::assertInstanceOf(RequestExceptionInterface::class, $e);
            self::assertNotInstanceOf(ResponseException::class, $e);
            self::assertNotInstanceOf(NetworkExceptionInterface::class, $e);
        }
    }

    public static function transportLookingRequestBodyFailureMessageProvider(): iterable
    {
        return [
            'connect timeout' => ['Operation timed out'],
            'fopen connect timeout' => ['fopen(): Failed to open stream: Connection timed out'],
            'send timeout' => ['Send of 65536 bytes failed with errno=110 Connection timed out'],
            'send failure' => ['Send of 65536 bytes failed with errno=104 Connection reset by peer'],
            'windows timeout' => ['A connection attempt failed because the connected party did not properly respond after a period of time, or established connection failed because connected host has failed to respond'],
            'windows send timeout' => ['Send of 65536 bytes failed with errno=10060 A connection attempt failed because the connected party did not properly respond after a period of time, or established connection failed because connected host has failed to respond'],
            'no response' => ['fopen(): Failed to open stream: HTTP request failed!'],
            'tls reset' => ['SSL: Connection reset by peer'],
            'unexpected eof' => ['SSL operation failed with code 1. OpenSSL Error messages: error:0A000126:SSL routines::unexpected eof while reading'],
            'handshake eof' => ['SSL operation failed with code 1. OpenSSL Error messages: error:0A000126:SSL routines::unexpected eof while reading. Failed to enable crypto'],
        ];
    }

    public function testRejectsHttp3(): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', 'https://example.com', [], null, '3.0');

        try {
            $handler($request, [])->wait();
            self::fail('Expected request exception.');
        } catch (RequestException $e) {
            self::assertSame($request, $e->getRequest());
            self::assertSame('HTTP/3.0 is not supported by the stream handler.', $e->getMessage());
        }
    }

    /**
     * @dataProvider requiredMultiplexProvider
     */
    public function testRejectsRequiredMultiplex(string $multiplex): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', 'https://example.com', [], null, '2.0');

        try {
            $handler($request, ['multiplex' => $multiplex])->wait();
            self::fail('Expected request exception.');
        } catch (RequestException $e) {
            self::assertSame($request, $e->getRequest());
            self::assertSame('The stream handler cannot guarantee a multiplexed protocol; required multiplexing needs a cURL handler.', $e->getMessage());
        }
    }

    public static function requiredMultiplexProvider(): iterable
    {
        yield 'require_eager' => [Multiplexing::REQUIRE_EAGER];
        yield 'require_wait' => [Multiplexing::REQUIRE_WAIT];
    }

    /**
     * @dataProvider invalidMultiplexProvider
     *
     * @param mixed $value
     */
    public function testRejectsInvalidMultiplexValues($value): void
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
     * @dataProvider multiplexNoneHttp1Provider
     */
    public function testAllowsMultiplexNoneAsRequestOption(string $version): void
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

    public function testMultiplexNoneFailsOnTheProtocolSupportCheckForHttp2(): void
    {
        $handler = new StreamHandler();

        // NONE passes the multiplex validation; the request then fails with
        // the handler's pre-existing unsupported-protocol error.
        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('HTTP/2 is not supported by the stream handler.');

        $handler(new Request('GET', Server::$url, [], null, '2'), ['multiplex' => Multiplexing::NONE])->wait();
    }

    /**
     * @dataProvider hintMultiplexProvider
     */
    public function testIgnoresHintMultiplex(string $multiplex): void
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

    public function testRejectsNonCallableOnStats(): void
    {
        $handler = new StreamHandler();
        $promise = $handler(new Request('GET', 'http://example.com'), ['on_stats' => false]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('on_stats must be callable');

        $promise->wait();
    }

    public function testStreamAttributeKeepsStreamOpen(): void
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

    public function testDrainsResponseIntoTempStream(): void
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

    public function testDrainsResponseIntoSaveToBody(): void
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

    public function testDoesNotCloseResourceSinkWhenResponseIsDestroyed(): void
    {
        $stream = (function () {
            $stream = \tmpfile();
            self::assertIsResource($stream);

            $this->queueRes();
            $handler = new StreamHandler();
            $request = new Request('GET', Server::$url);
            $response = $handler($request, ['sink' => $stream])->wait();

            self::assertSame(200, $response->getStatusCode());

            return $stream;
        })();

        \gc_collect_cycles();

        try {
            self::assertIsResource($stream);
            \rewind($stream);
            self::assertSame('hi there', \stream_get_contents($stream));
        } finally {
            if (\is_resource($stream)) {
                \fclose($stream);
            }
        }
    }

    public function testDoesNotCloseResourceSinkWhenResponseBodyIsClosed(): void
    {
        $stream = \tmpfile();
        self::assertIsResource($stream);

        try {
            $this->queueRes();
            $handler = new StreamHandler();
            $request = new Request('GET', Server::$url);
            $response = $handler($request, ['sink' => $stream])->wait();

            $response->getBody()->close();

            self::assertIsResource($stream);
            \rewind($stream);
            self::assertSame('hi there', \stream_get_contents($stream));
        } finally {
            if (\is_resource($stream)) {
                \fclose($stream);
            }
        }
    }

    public function testDrainsResponseIntoSaveToBodyAtPath(): void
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

    public function testDrainsResponseIntoSaveToBodyAtNonExistentPath(): void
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

    public function testDrainsResponseAndReadsOnlyContentLengthBytes(): void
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

    public function testThrowsResponseTransferExceptionWhenContentLengthBodyIsShort(): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $stats = null;
        $exception = null;

        $headers = [
            'HTTP/1.1 200 OK',
            'Content-Length: 3',
        ];

        try {
            $this->invokeStreamHandlerCreateResponse(
                $handler,
                $request,
                [
                    'on_stats' => static function (TransferStats $transferStats) use (&$stats): void {
                        $stats = $transferStats;
                    },
                ],
                Psr7\Utils::streamFor('ab'),
                $headers
            )->wait();
            self::fail('Expected ResponseTransferException');
        } catch (ResponseTransferException $e) {
            $exception = $e;
            self::assertSame($request, $e->getRequest());
            self::assertSame(200, $e->getResponse()->getStatusCode());
            self::assertSame('Response body ended before the declared Content-Length was reached', $e->getMessage());
            self::assertNull($e->getPrevious());
            self::assertNotInstanceOf(ResponseTimeoutException::class, $e);
            self::assertNotInstanceOf(NetworkExceptionInterface::class, $e);
        }

        self::assertInstanceOf(ResponseTransferException::class, $exception);
        self::assertInstanceOf(TransferStats::class, $stats);
        self::assertTrue($stats->hasResponse());
        self::assertSame($exception->getResponse(), $stats->getResponse());
        self::assertSame($exception, $stats->getHandlerErrorData());
    }

    public function testExactContentLengthBodySucceeds(): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);

        $headers = [
            'HTTP/1.1 200 OK',
            'Content-Length: 3',
        ];

        $response = $this->invokeStreamHandlerCreateResponse($handler, $request, [], Psr7\Utils::streamFor('abc'), $headers)->wait();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('abc', (string) $response->getBody());
    }

    public function testOverlongContentLengthBodySucceedsAndStopsAtDeclaredLength(): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);

        $headers = [
            'HTTP/1.1 200 OK',
            'Content-Length: 3',
        ];

        $response = $this->invokeStreamHandlerCreateResponse($handler, $request, [], Psr7\Utils::streamFor('abcdef'), $headers)->wait();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('abc', (string) $response->getBody());
    }

    /**
     * @dataProvider bodilessStatusProvider
     */
    public function testBodilessStatusWithPositiveContentLengthSucceeds(int $status, string $reason): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);

        $headers = [
            "HTTP/1.1 {$status} {$reason}",
            'Content-Length: 3',
        ];

        $response = $this->invokeStreamHandlerCreateResponse($handler, $request, [], Psr7\Utils::streamFor(''), $headers)->wait();

        self::assertSame($status, $response->getStatusCode());
    }

    public static function bodilessStatusProvider(): array
    {
        return [
            '100 Continue' => [100, 'Continue'],
            '101 Switching Protocols' => [101, 'Switching Protocols'],
            '204 No Content' => [204, 'No Content'],
            '304 Not Modified' => [304, 'Not Modified'],
        ];
    }

    public function testShortContentLengthBodyOn205Rejects(): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);

        $headers = [
            'HTTP/1.1 205 Reset Content',
            'Content-Length: 3',
        ];

        try {
            $this->invokeStreamHandlerCreateResponse($handler, $request, [], Psr7\Utils::streamFor('ab'), $headers)->wait();
            self::fail('Expected ResponseTransferException');
        } catch (ResponseTransferException $e) {
            self::assertSame(205, $e->getResponse()->getStatusCode());
        }
    }

    public function testExactContentLengthBodyOn205Succeeds(): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);

        $headers = [
            'HTTP/1.1 205 Reset Content',
            'Content-Length: 3',
        ];

        $response = $this->invokeStreamHandlerCreateResponse($handler, $request, [], Psr7\Utils::streamFor('abc'), $headers)->wait();

        self::assertSame(205, $response->getStatusCode());
    }

    public function testConnect2xxWithPositiveContentLengthSucceeds(): void
    {
        $handler = new StreamHandler();
        $request = new Request('CONNECT', Server::$url);

        $headers = [
            'HTTP/1.1 200 Connection Established',
            'Content-Length: 3',
        ];

        $response = $this->invokeStreamHandlerCreateResponse($handler, $request, [], Psr7\Utils::streamFor(''), $headers)->wait();

        self::assertSame(200, $response->getStatusCode());
    }

    public function testLeadingZeroContentLengthIsEnforced(): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);

        $headers = [
            'HTTP/1.1 200 OK',
            'Content-Length: 0003',
        ];

        $this->expectException(ResponseTransferException::class);

        $this->invokeStreamHandlerCreateResponse($handler, $request, [], Psr7\Utils::streamFor('ab'), $headers)->wait();
    }

    public function testDuplicateIdenticalContentLengthIsEnforced(): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);

        $headers = [
            'HTTP/1.1 200 OK',
            'Content-Length: 3',
            'Content-Length: 3',
        ];

        $this->expectException(ResponseTransferException::class);

        $this->invokeStreamHandlerCreateResponse($handler, $request, [], Psr7\Utils::streamFor('ab'), $headers)->wait();
    }

    public function testRejectsConflictingContentLengthBeforeReadingBody(): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $read = false;
        $source = FnStream::decorate(Psr7\Utils::streamFor('ab'), [
            'read' => static function (int $length) use (&$read): string {
                $read = true;

                return '';
            },
        ]);

        $headers = [
            'HTTP/1.1 200 OK',
            'Content-Length: 3',
            'Content-Length: 5',
        ];

        try {
            $this->invokeStreamHandlerCreateResponse($handler, $request, [], $source, $headers)->wait();
            self::fail('Expected ResponseTransferException');
        } catch (ResponseTransferException $e) {
            self::assertSame('Invalid Content-Length response header: values conflict', $e->getMessage());
            self::assertInstanceOf(\RuntimeException::class, $e->getPrevious());
            self::assertSame(['3', '5'], $e->getResponse()->getHeader('Content-Length'));
        }

        self::assertFalse($read);
    }

    public function testContentLengthAbovePhpIntMaxRejectsNonStreamedResponse(): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $overflow = '99999999999999999999999999';

        $headers = [
            'HTTP/1.1 200 OK',
            "Content-Length: {$overflow}",
        ];

        try {
            $this->invokeStreamHandlerCreateResponse($handler, $request, [], Psr7\Utils::streamFor('ab'), $headers)->wait();
            self::fail('Expected ResponseException');
        } catch (ResponseException $e) {
            self::assertResponseContentLengthPlatformException($e);
        }
    }

    public function testContentLengthAbovePhpIntMaxAllowsStreamedResponse(): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $overflow = '99999999999999999999999999';

        $headers = [
            'HTTP/1.1 200 OK',
            "Content-Length: {$overflow}",
        ];

        $response = $this->invokeStreamHandlerCreateResponse($handler, $request, ['stream' => true], Psr7\Utils::streamFor('ab'), $headers)->wait();

        self::assertSame($overflow, $response->getHeaderLine('Content-Length'));
        self::assertSame('ab', (string) $response->getBody());
    }

    public function testAttemptsSourceCloseWhenContentLengthOverflows(): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $closeCalled = false;
        $source = FnStream::decorate(Psr7\Utils::streamFor('ab'), [
            'close' => static function () use (&$closeCalled): void {
                $closeCalled = true;

                throw new \RuntimeException('close failed');
            },
        ]);

        $headers = [
            'HTTP/1.1 200 OK',
            'Content-Length: 99999999999999999999999999',
        ];

        try {
            $this->invokeStreamHandlerCreateResponse($handler, $request, [], $source, $headers)->wait();
            self::fail('Expected ResponseException');
        } catch (ResponseException $e) {
            self::assertResponseContentLengthPlatformException($e);
        }

        self::assertTrue($closeCalled);
    }

    public function testAttemptsSourceCloseWhenContentLengthBodyIsShort(): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $closeCalled = false;
        $source = FnStream::decorate(Psr7\Utils::streamFor('ab'), [
            'close' => static function () use (&$closeCalled): void {
                $closeCalled = true;

                throw new \RuntimeException('close failed');
            },
        ]);

        $headers = [
            'HTTP/1.1 200 OK',
            'Content-Length: 3',
        ];

        try {
            $this->invokeStreamHandlerCreateResponse($handler, $request, [], $source, $headers)->wait();
            self::fail('Expected ResponseTransferException');
        } catch (ResponseTransferException $e) {
            self::assertSame('Response body ended before the declared Content-Length was reached', $e->getMessage());
            self::assertNull($e->getPrevious());
        }

        self::assertTrue($closeCalled);
    }

    public function testClosesTransportWhenResponseHeadersAreRejected(): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $transport = Psr7\Utils::tryFopen('php://temp', 'r+');

        try {
            $this->invokeStreamHandlerCreateResponse($handler, $request, [], $transport, ['HTTP/1.1 200 OK', 'junk'])->wait();
            self::fail('Expected RequestException');
        } catch (RequestException $e) {
            self::assertSame('An error was encountered while creating the response', $e->getMessage());
        }

        self::assertFalse(\is_resource($transport));
    }

    public function testClosesTransportWhenStreamFactoryFails(): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $factoryFailure = new \Error('factory bug');
        $transport = null;
        $factory = $this->createMock(StreamFactoryInterface::class);
        $factory->method('createStreamFromResource')->willReturnCallback(
            static function ($resource) use (&$transport, $factoryFailure): StreamInterface {
                $transport = $resource;

                throw $factoryFailure;
            }
        );

        try {
            $handler(new Request('GET', Server::$url), [RequestOptions::STREAM_FACTORY => $factory])->wait();
            self::fail('Expected Error');
        } catch (\Error $e) {
            self::assertSame($factoryFailure, $e);
        }

        self::assertNotNull($transport);
        self::assertFalse(\is_resource($transport));
    }

    public function testClosesTransportWhenOnStatsFailsForStreamedResponse(): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $failure = new \RuntimeException('stats failure');
        $body = null;

        try {
            $handler(new Request('GET', Server::$url), [
                'stream' => true,
                'on_stats' => static function (TransferStats $stats) use (&$body, $failure): void {
                    $body = $stats->getResponse()->getBody();

                    throw $failure;
                },
            ])->wait();
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            self::assertSame($failure, $e);
        }

        self::assertFalse(\is_resource($body->detach()));
    }

    public function testAttemptsSourceCloseWhenResponseFactoryFails(): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $factoryFailure = new \RuntimeException('factory failed');
        $closeCalled = false;
        $source = FnStream::decorate(Psr7\Utils::streamFor('ab'), [
            'close' => static function () use (&$closeCalled): void {
                $closeCalled = true;

                throw new \RuntimeException('close failed');
            },
        ]);
        $factory = $this->createMock(ResponseFactoryInterface::class);
        $factory->method('createResponse')->willThrowException($factoryFailure);

        try {
            $this->invokeStreamHandlerCreateResponse($handler, $request, [RequestOptions::RESPONSE_FACTORY => $factory], $source, ['HTTP/1.1 200 OK'])->wait();
            self::fail('Expected RequestException');
        } catch (RequestException $e) {
            self::assertSame('An error was encountered while creating the response', $e->getMessage());
            self::assertSame($factoryFailure, $e->getPrevious());
        }

        self::assertTrue($closeCalled);
    }

    public function testResponseFactoryErrorPropagates(): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $previous = new \Error('factory bug');
        $factory = $this->createMock(ResponseFactoryInterface::class);
        $factory->method('createResponse')->willThrowException($previous);

        try {
            $handler(new Request('GET', Server::$url), [RequestOptions::RESPONSE_FACTORY => $factory])->wait();
            self::fail('Expected Error');
        } catch (\Error $e) {
            self::assertSame($previous, $e);
        }
    }

    /**
     * @dataProvider onHeadersFailureSourceCloseProvider
     */
    public function testAttemptsSourceCloseWhenOnHeadersFails(array $options): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $closeCalled = false;
        $source = FnStream::decorate(Psr7\Utils::streamFor('ab'), [
            'close' => static function () use (&$closeCalled): void {
                $closeCalled = true;

                throw new \RuntimeException('close failed');
            },
        ]);
        $callbackFailure = new \RuntimeException('rejected');
        $options['on_headers'] = static function () use ($callbackFailure): void {
            throw $callbackFailure;
        };

        try {
            $this->invokeStreamHandlerCreateResponse($handler, $request, $options, $source, ['HTTP/1.1 200 OK', 'Content-Length: 2'])->wait();
            self::fail('Expected ResponseException');
        } catch (ResponseException $e) {
            self::assertSame('An error was encountered during the on_headers event', $e->getMessage());
            self::assertSame($callbackFailure, $e->getPrevious());
            self::assertSame('', (string) $e->getResponse()->getBody());
        }

        self::assertTrue($closeCalled);
    }

    public static function onHeadersFailureSourceCloseProvider(): iterable
    {
        yield 'buffered' => [[]];
        yield 'streamed' => [[RequestOptions::STREAM => true]];
    }

    public function testRejectsContentLengthWithTransferEncodingBeforeCallbacksOrBodyReads(): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $read = false;
        $closed = false;
        $written = false;
        $onHeadersCalled = false;
        $stats = null;
        $source = FnStream::decorate(Psr7\Utils::streamFor('encoded'), [
            'read' => static function (int $length) use (&$read): string {
                $read = true;

                return '';
            },
            'close' => static function () use (&$closed): void {
                $closed = true;
            },
        ]);
        $sink = FnStream::decorate(Psr7\Utils::streamFor(''), [
            'write' => static function (string $data) use (&$written): int {
                $written = true;

                return \strlen($data);
            },
        ]);

        $headers = [
            'HTTP/1.1 200 OK',
            'Content-Encoding: gzip',
            'Transfer-Encoding: chunked',
            'Content-Length: 7',
        ];

        try {
            $this->invokeStreamHandlerCreateResponse($handler, $request, [
                'decode_content' => true,
                'sink' => $sink,
                'on_headers' => static function () use (&$onHeadersCalled): void {
                    $onHeadersCalled = true;
                },
                'on_stats' => static function (TransferStats $transferStats) use (&$stats): void {
                    $stats = $transferStats;
                },
            ], $source, $headers)->wait();
            self::fail('Expected ResponseTransferException');
        } catch (ResponseTransferException $e) {
            self::assertSame('A response must not contain both Content-Length and Transfer-Encoding', $e->getMessage());
            self::assertSame('gzip', $e->getResponse()->getHeaderLine('Content-Encoding'));
            self::assertSame('chunked', $e->getResponse()->getHeaderLine('Transfer-Encoding'));
            self::assertSame('7', $e->getResponse()->getHeaderLine('Content-Length'));
            self::assertFalse($e->getResponse()->hasHeader('x-encoded-content-encoding'));
            self::assertInstanceOf(TransferStats::class, $stats);
            self::assertSame($e, $stats->getHandlerErrorData());
            self::assertSame($e->getResponse(), $stats->getResponse());
            self::assertNotSame($sink, $e->getResponse()->getBody());
            self::assertTrue($e->getResponse()->getBody()->isReadable());
            self::assertSame('', $e->getResponse()->getBody()->getContents());
        }

        self::assertFalse($read);
        self::assertTrue($closed);
        self::assertFalse($written);
        self::assertFalse($onHeadersCalled);
    }

    public function testChunkedResponseWithoutContentLengthRemainsValid(): void
    {
        Server::flush();
        Server::enqueueRawBytes("HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n3\r\nabc\r\n0\r\n\r\n");
        $handler = new StreamHandler();
        $response = $handler(new Request('GET', Server::$url), ['stream' => true])->wait();

        self::assertFalse($response->hasHeader('Transfer-Encoding'));
        $wrapperData = $response->getBody()->getMetadata('wrapper_data');
        self::assertIsArray($wrapperData);
        self::assertContains('Transfer-Encoding: chunked', $wrapperData);
        self::assertSame('abc', (string) $response->getBody());
        $context = \stream_context_get_options($response->getBody()->detach());
        self::assertFalse($context['http']['auto_decode']);
    }

    public function testBuffersChunkedResponseWithoutExposingTransferEncoding(): void
    {
        Server::flush();
        Server::enqueueRawBytes("HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n3\r\nabc\r\n0\r\n\r\n");
        $handler = new StreamHandler();
        $response = $handler(new Request('GET', Server::$url), [])->wait();

        self::assertFalse($response->hasHeader('Transfer-Encoding'));
        self::assertSame('abc', (string) $response->getBody());
    }

    public function testDecodesChunkedHttp10Response(): void
    {
        Server::flush();
        Server::enqueueRawBytes("HTTP/1.0 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n3\r\nabc\r\n0\r\n\r\n");
        $handler = new StreamHandler();
        $response = $handler(new Request('GET', Server::$url), [])->wait();

        self::assertSame('1.0', $response->getProtocolVersion());
        self::assertFalse($response->hasHeader('Transfer-Encoding'));
        self::assertSame('abc', (string) $response->getBody());
    }

    public function testDetachesUnreadStreamedChunkedBodyWithPhpDecoding(): void
    {
        Server::flush();
        Server::enqueueRawBytes("HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n3\r\nabc\r\n0\r\n\r\n");
        $handler = new StreamHandler();
        $body = $handler(new Request('GET', Server::$url), ['stream' => true])->wait()->getBody();

        $resource = $body->detach();
        self::assertIsResource($resource);
        self::assertSame('abc', \stream_get_contents($resource));
        \fclose($resource);
    }

    public function testDetachesPartiallyReadStreamedChunkedBody(): void
    {
        Server::flush();
        Server::enqueueRawBytes("HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n3\r\nabc\r\n0\r\n\r\n");
        $handler = new StreamHandler();
        $body = $handler(new Request('GET', Server::$url), ['stream' => true])->wait()->getBody();
        self::assertSame('a', $body->read(1));

        $resource = $body->detach();
        self::assertIsResource($resource);
        self::assertSame('bc', \stream_get_contents($resource));
        \fclose($resource);
    }

    public function testDecodesChunkedTransferBeforeGzipContent(): void
    {
        $encoded = \gzencode('decoded');
        self::assertIsString($encoded);
        Server::flush();
        Server::enqueueRawBytes("HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nContent-Encoding: gzip\r\n\r\n".\dechex(\strlen($encoded))."\r\n{$encoded}\r\n0\r\n\r\n");
        $handler = new StreamHandler();
        $response = $handler(new Request('GET', Server::$url), ['decode_content' => true])->wait();

        self::assertFalse($response->hasHeader('Transfer-Encoding'));
        self::assertFalse($response->hasHeader('Content-Encoding'));
        self::assertSame('gzip', $response->getHeaderLine('x-encoded-content-encoding'));
        self::assertSame('decoded', (string) $response->getBody());
    }

    public function testRejectsTruncatedChunkedGzipContent(): void
    {
        $encoded = \gzencode(\str_repeat("hello world\n", 200));
        self::assertIsString($encoded);
        $truncated = \substr($encoded, 0, \intdiv(\strlen($encoded), 2));
        Server::flush();
        Server::enqueueRawBytes("HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nContent-Encoding: gzip\r\n\r\n".\dechex(\strlen($truncated))."\r\n{$truncated}\r\n");
        $handler = new StreamHandler();

        $this->expectException(ResponseTransferException::class);
        $this->expectExceptionMessage('Response body ended before the chunked body was complete');
        $handler(new Request('GET', Server::$url), ['decode_content' => true])->wait();
    }

    /**
     * @dataProvider validChunkedBodyProvider
     */
    public function testDecodesChunkedResponseBodies(string $wireBody, string $expectedBody, bool $stream): void
    {
        Server::flush();
        Server::enqueueRawBytes("HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n{$wireBody}");
        $handler = new StreamHandler();
        $response = $handler(new Request('GET', Server::$url), ['stream' => $stream])->wait();

        self::assertFalse($response->hasHeader('Transfer-Encoding'));
        self::assertSame($expectedBody, (string) $response->getBody());
    }

    public static function validChunkedBodyProvider(): iterable
    {
        $cases = [
            'single chunk' => ["5\r\nhello\r\n0\r\n\r\n", 'hello'],
            'uppercase hex' => ["A\r\n0123456789\r\n0\r\n\r\n", '0123456789'],
            'seventeen digit chunk size' => ["00000000000000005\r\nhello\r\n0\r\n\r\n", 'hello'],
            'zero padded last chunk' => ["5\r\nhello\r\n000\r\n\r\n", 'hello'],
            'only last chunk' => ["0\r\n\r\n", ''],
            'chunk extensions' => ["5;a=b\r\nhello\r\n6 ; c=\"d;e\"\r\n world\r\n0;z\r\n\r\n", 'hello world'],
            'text after chunk size' => ["5x\r\nhello\r\n0\r\n\r\n", 'hello'],
            'long chunk extension' => ['5;'.\str_repeat('a', 20000)."\r\nhello\r\n0\r\n\r\n", 'hello'],
            'bare LF line endings' => ["5\nhello\n6\n world\n0\n\n", 'hello world'],
            'repeated CR after chunk data' => ["5\r\nhello\r\r\n0\r\n\r\n", 'hello'],
            'trailer fields' => ["5\r\nhello\r\n0\r\nX-A: 1\r\nX-B: 2\r\n\r\n", 'hello'],
            'trailer field with bare LF' => ["5\r\nhello\r\n0\r\nX-A: 1\n\n", 'hello'],
            'trailer field with leading whitespace' => ["5\r\nhello\r\n0\r\n \tX-A: 1\r\n\r\n", 'hello'],
            'longest trailer field' => ["5\r\nhello\r\n0\r\nX-A: ".\str_repeat('a', 4088)."\r\n\r\n", 'hello'],
            'bytes after the final CRLF' => ["5\r\nhello\r\n0\r\n\r\n5\r\nworld\r\n0\r\n\r\n", 'hello'],
        ];

        foreach ($cases as $name => [$wireBody, $expectedBody]) {
            yield "{$name}, buffered" => [$wireBody, $expectedBody, false];
            yield "{$name}, streamed" => [$wireBody, $expectedBody, true];
        }
    }

    /**
     * @dataProvider invalidChunkedBodyProvider
     */
    public function testRejectsInvalidBufferedChunkedResponseBodies(string $wireBody, string $expectedMessage): void
    {
        Server::flush();
        Server::enqueueRawBytes("HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n{$wireBody}");
        $handler = new StreamHandler();

        try {
            $handler(new Request('GET', Server::$url), [])->wait();
            self::fail('Expected ResponseTransferException');
        } catch (ResponseTransferException $e) {
            self::assertSame($expectedMessage, $e->getMessage());
            self::assertSame(200, $e->getResponse()->getStatusCode());
        }
    }

    /**
     * @dataProvider invalidChunkedBodyProvider
     */
    public function testThrowsWhenReadingInvalidStreamedChunkedResponseBodies(string $wireBody, string $expectedMessage): void
    {
        Server::flush();
        Server::enqueueRawBytes("HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n{$wireBody}");
        $handler = new StreamHandler();
        $body = $handler(new Request('GET', Server::$url), ['stream' => true])->wait()->getBody();

        try {
            while (!$body->eof()) {
                $body->read(8192);
            }
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            self::assertNotInstanceOf(Psr7\Exception\TimeoutException::class, $e);
            self::assertSame($expectedMessage, $e->getMessage());
        }
    }

    public static function invalidChunkedBodyProvider(): iterable
    {
        $ended = 'Response body ended before the chunked body was complete';
        $size = 'Invalid chunked response body: invalid chunk size';
        $data = 'Invalid chunked response body: missing CRLF after chunk data';
        $trailer = 'Invalid chunked response body: invalid trailer section';

        yield 'empty body' => ['', $ended];
        yield 'missing last chunk' => ["5\r\nhello\r\n", $ended];
        yield 'ends in chunk data' => ["5\r\nhel", $ended];
        yield 'ends before CRLF after chunk data' => ["5\r\nhello", $ended];
        yield 'ends in chunk size' => ["5\r\nhello\r\n6", $ended];
        yield 'ends in chunk extension' => ["5\r\nhello\r\n6;a\r", $ended];
        yield 'ends after last chunk' => ["5\r\nhello\r\n0\r\n", $ended];
        yield 'ends in final CRLF' => ["5\r\nhello\r\n0\r\n\r", $ended];
        yield 'ends in trailer section' => ["5\r\nhello\r\n0\r\nX-A: 1\r\n", $ended];
        yield 'bare CR ends chunk size' => ["5\rhello\r\n0\r\n\r\n", $ended];
        yield 'largest chunk size' => [\dechex(\PHP_INT_MAX)."\r\nhello", $ended];
        yield 'non-hex chunk size' => ["zz\r\nhello\r\n0\r\n\r\n", $size];
        yield 'empty chunk size' => ["\r\nhello\r\n0\r\n\r\n", $size];
        yield 'signed chunk size' => ["+5\r\nhello\r\n0\r\n\r\n", $size];
        yield 'negative chunk size' => ["-5\r\nhello\r\n0\r\n\r\n", $size];
        yield 'space before chunk size' => [" 5\r\nhello\r\n0\r\n\r\n", $size];
        yield 'invalid later chunk size' => ["5\r\nhello\r\nzz\r\n world\r\n0\r\n\r\n", $size];
        yield 'eighteen digit chunk size' => ["000000000000000005\r\nhello\r\n0\r\n\r\n", $size];
        yield 'chunk size above the signed 64-bit range' => ["8000000000000000\r\nhello\r\n0\r\n\r\n", $size];
        yield 'seventeen significant digits' => ["10000000000000000\r\nhello\r\n0\r\n\r\n", $size];
        yield 'chunk data longer than its size' => ["5\r\nhello!\r\n0\r\n\r\n", $data];
        yield 'text instead of CRLF after chunk data' => ["5\r\nhelloXX0\r\n\r\n", $data];
        yield 'CR then text after chunk data' => ["5\r\nhello\rX\n0\r\n\r\n", $data];
        yield 'trailer field without colon' => ["5\r\nhello\r\n0\r\nbogus\r\n\r\n", $trailer];
        yield 'trailer field with NUL' => ["5\r\nhello\r\n0\r\nX-A: a\0b\r\n\r\n", $trailer];
        yield 'folded trailer field' => ["5\r\nhello\r\n0\r\nX-A: a\r\n b\r\n\r\n", $trailer];
        yield 'bare CR in trailer field' => ["5\r\nhello\r\n0\r\nX-A: a\rb\r\n\r\n", $trailer];
        yield 'trailer field too long' => ["5\r\nhello\r\n0\r\nX-A: ".\str_repeat('a', 4089)."\r\n\r\n", $trailer];
        yield 'trailer section too long' => ["5\r\nhello\r\n0\r\n".\str_repeat('X-A: '.\str_repeat('a', 4000)."\r\n", 77)."\r\n", $trailer];
        yield 'text after final CR' => ["5\r\nhello\r\n0\r\n\rX", $trailer];
        yield 'second CR in final CRLF' => ["5\r\nhello\r\n0\r\n\r\r\n", $trailer];
        yield 'zero chunk followed by data' => ["0\r\nhello\r\n\r\n", $trailer];
    }

    /**
     * @dataProvider acceptedTransferEncodingProvider
     */
    public function testAcceptsResponseTransferEncodings(string $transferEncodingHeaders, string $wireBody, string $expectedBody, string $expectedHeader): void
    {
        Server::flush();
        Server::enqueueRawBytes("HTTP/1.1 200 OK\r\n{$transferEncodingHeaders}\r\n\r\n{$wireBody}");
        $handler = new StreamHandler();
        $response = $handler(new Request('GET', Server::$url), [])->wait();

        self::assertSame($expectedHeader, $response->getHeaderLine('Transfer-Encoding'));
        self::assertSame($expectedBody, (string) $response->getBody());
    }

    public static function acceptedTransferEncodingProvider(): iterable
    {
        $chunked = "3\r\nabc\r\n0\r\n\r\n";
        yield 'mixed case chunked' => ['Transfer-Encoding: ChUnKeD', $chunked, 'abc', ''];
        yield 'empty list elements' => ['Transfer-Encoding: , chunked,', $chunked, 'abc', ''];
        yield 'identity before chunked' => ['Transfer-Encoding: identity, chunked', $chunked, 'abc', ''];
        yield 'repeated chunked' => ['Transfer-Encoding: chunked, chunked', $chunked, 'abc', ''];
        yield 'split identity and chunked' => ["Transfer-Encoding: identity\r\nTransfer-Encoding: chunked", $chunked, 'abc', ''];
        yield 'identity only' => ['Transfer-Encoding: identity', 'abc', 'abc', 'identity'];
        yield 'empty list' => ['Transfer-Encoding: ,', 'abc', 'abc', ','];
    }

    /**
     * @dataProvider rejectedTransferEncodingProvider
     */
    public function testRejectsUnsupportedResponseTransferEncodings(string $transferEncodingHeaders, string $wireBody, string $expectedMessage, bool $stream): void
    {
        Server::flush();
        Server::enqueueRawBytes("HTTP/1.1 200 OK\r\n{$transferEncodingHeaders}\r\n\r\n{$wireBody}");
        $handler = new StreamHandler();
        $onHeadersCalled = false;

        try {
            $handler(new Request('GET', Server::$url), [
                'stream' => $stream,
                'on_headers' => static function () use (&$onHeadersCalled): void {
                    $onHeadersCalled = true;
                },
            ])->wait();
            self::fail('Expected ResponseTransferException');
        } catch (ResponseTransferException $e) {
            self::assertSame($expectedMessage, $e->getMessage());
            self::assertSame('', (string) $e->getResponse()->getBody());
        }

        self::assertFalse($onHeadersCalled);
    }

    public static function rejectedTransferEncodingProvider(): iterable
    {
        $chunked = "3\r\nabc\r\n0\r\n\r\n";
        $gzip = (string) \gzencode('abc');
        $cases = [
            'coding before chunked' => ['Transfer-Encoding: gzip, chunked', \dechex(\strlen($gzip))."\r\n{$gzip}\r\n0\r\n\r\n", 'Invalid Transfer-Encoding response header: unsupported transfer coding "gzip"'],
            'split coding before chunked' => ["Transfer-Encoding: gzip\r\nTransfer-Encoding: chunked", \dechex(\strlen($gzip))."\r\n{$gzip}\r\n0\r\n\r\n", 'Invalid Transfer-Encoding response header: unsupported transfer coding "gzip"'],
            'coding without chunked' => ['Transfer-Encoding: gzip', $gzip, 'Invalid Transfer-Encoding response header: unsupported transfer coding "gzip"'],
            'chunked prefix' => ['Transfer-Encoding: chunkedx', $chunked, 'Invalid Transfer-Encoding response header: unsupported transfer coding "chunkedx"'],
            'chunked parameter' => ['Transfer-Encoding: chunked;q=1', $chunked, 'Invalid Transfer-Encoding response header: unsupported transfer coding "chunked;q=1"'],
            'quoted chunked' => ['Transfer-Encoding: "chunked"', $chunked, 'Invalid Transfer-Encoding response header: unsupported transfer coding ""chunked""'],
            'coding after chunked' => ['Transfer-Encoding: chunked, gzip', (string) \gzencode($chunked), 'Invalid Transfer-Encoding response header: chunked is not the final transfer coding'],
            'identity after chunked' => ['Transfer-Encoding: chunked, identity', $chunked, 'Invalid Transfer-Encoding response header: chunked is not the final transfer coding'],
            'split coding after chunked' => ["Transfer-Encoding: chunked\r\nTransfer-Encoding: gzip", (string) \gzencode($chunked), 'Invalid Transfer-Encoding response header: unsupported transfer coding "gzip"'],
        ];

        foreach ($cases as $name => [$headers, $wireBody, $message]) {
            yield "{$name}, buffered" => [$headers, $wireBody, $message, false];
            yield "{$name}, streamed" => [$headers, $wireBody, $message, true];
        }
    }

    public function testRejectsChunkedResponseWithContentLengthOverTheWire(): void
    {
        Server::flush();
        Server::enqueueRawBytes("HTTP/1.1 200 OK\r\nContent-Length: 3\r\nTransfer-Encoding: chunked\r\n\r\n3\r\nabc\r\n0\r\n\r\n");
        $handler = new StreamHandler();

        try {
            $handler(new Request('GET', Server::$url), [])->wait();
            self::fail('Expected ResponseTransferException');
        } catch (ResponseTransferException $e) {
            self::assertSame('A response must not contain both Content-Length and Transfer-Encoding', $e->getMessage());
            self::assertSame('3', $e->getResponse()->getHeaderLine('Content-Length'));
            self::assertSame('chunked', $e->getResponse()->getHeaderLine('Transfer-Encoding'));
        }
    }

    public function testShortRawBodyWithUnsupportedEncodingAndDecodeOnThrows(): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);

        $headers = [
            'HTTP/1.1 200 OK',
            'Content-Encoding: br',
            'Content-Length: 10',
        ];

        try {
            $this->invokeStreamHandlerCreateResponse($handler, $request, ['decode_content' => true], Psr7\Utils::streamFor('rawbytes'), $headers)->wait();
            self::fail('Expected ResponseTransferException');
        } catch (ResponseTransferException $e) {
            self::assertSame(200, $e->getResponse()->getStatusCode());
        }
    }

    public function testShortRawBodyWithGzipEncodingAndDecodeOffThrows(): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);

        $headers = [
            'HTTP/1.1 200 OK',
            'Content-Encoding: gzip',
            'Content-Length: 10',
        ];

        try {
            $this->invokeStreamHandlerCreateResponse($handler, $request, ['decode_content' => false], Psr7\Utils::streamFor('rawbytes'), $headers)->wait();
            self::fail('Expected ResponseTransferException');
        } catch (ResponseTransferException $e) {
            self::assertSame(200, $e->getResponse()->getStatusCode());
        }
    }

    public function testDoesNotDrainWhenHeadRequest(): void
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
        self::assertSame('8', $response->getHeaderLine('Content-Length'));
        $body = $response->getBody();
        $stream = $body->detach();
        self::assertIsResource($stream);
        self::assertNotSame('http', \stream_get_meta_data($stream)['wrapper_type']);
        self::assertSame('', \stream_get_contents($stream));
        \fclose($stream);
    }

    /**
     * @dataProvider noContentStatusProvider
     */
    public function testNoContentStatusWithContentLengthHasEmptyBody(int $status): void
    {
        Server::flush();
        Server::enqueue([new Response($status, ['Content-Length' => '8'], '')]);
        $handler = new StreamHandler();
        $response = $handler(new Request('GET', Server::$url), [])->wait();

        self::assertSame($status, $response->getStatusCode());
        self::assertSame('8', $response->getHeaderLine('Content-Length'));
        self::assertSame('', (string) $response->getBody());
    }

    public static function noContentStatusProvider(): array
    {
        return [
            '204 No Content' => [204],
            '304 Not Modified' => [304],
        ];
    }

    /**
     * @dataProvider noContentSinkProvider
     */
    public function testNoContentResponseDoesNotCreateStringSinkFile(string $method, int $status): void
    {
        Server::flush();
        Server::enqueue([new Response($status, ['Content-Length' => '8'], '')]);
        $tmpfname = \tempnam(\sys_get_temp_dir(), 'nocontent');
        self::assertIsString($tmpfname);
        \unlink($tmpfname);

        try {
            $handler = new StreamHandler();
            $response = $handler(new Request($method, Server::$url), ['sink' => $tmpfname])->wait();

            self::assertSame($status, $response->getStatusCode());
            self::assertSame('', (string) $response->getBody());
            self::assertFileDoesNotExist($tmpfname);
        } finally {
            if (\file_exists($tmpfname)) {
                \unlink($tmpfname);
            }
        }
    }

    public static function noContentSinkProvider(): array
    {
        return [
            'HEAD 200' => ['HEAD', 200],
            'GET 204' => ['GET', 204],
            'GET 304' => ['GET', 304],
        ];
    }

    public function testKeepsRedirectResponseBodyOutOfSink(): void
    {
        Server::flush();
        Server::enqueue([
            new Response(302, ['Location' => Server::$url, 'Content-Length' => '11'], 'redirecting'),
            new Response(200, ['Content-Length' => '5'], 'hello'),
        ]);
        $sink = Psr7\Utils::streamFor();
        $handler = new RedirectMiddleware(new StreamHandler());
        $request = new Request('GET', Server::$url);
        $redirectBody = null;
        $response = $handler($request, [
            'allow_redirects' => [
                'on_redirect' => static function (RequestInterface $request, ResponseInterface $response) use (&$redirectBody): void {
                    $redirectBody = (string) $response->getBody();
                },
            ],
            'sink' => $sink,
        ])->wait();

        self::assertSame($sink, $response->getBody());
        self::assertSame('hello', (string) $sink);
        self::assertSame('redirecting', $redirectBody);
    }

    public function testRedirectResponseDoesNotCreateStringSinkFile(): void
    {
        Server::flush();
        Server::enqueue([
            new Response(302, ['Location' => Server::$url, 'Content-Length' => '11'], 'redirecting'),
            new Response(204),
        ]);
        $tmpfname = \tempnam(\sys_get_temp_dir(), 'redirect');
        self::assertIsString($tmpfname);
        \unlink($tmpfname);

        try {
            $handler = new RedirectMiddleware(new StreamHandler());
            $request = new Request('GET', Server::$url);
            $response = $handler($request, ['allow_redirects' => true, 'sink' => $tmpfname])->wait();

            self::assertSame(204, $response->getStatusCode());
            self::assertFileDoesNotExist($tmpfname);
        } finally {
            if (\file_exists($tmpfname)) {
                \unlink($tmpfname);
            }
        }
    }

    /**
     * @dataProvider noContentStreamOptionProvider
     */
    public function testStreamOptionYieldsEmptyFactoryStreamForNoContentResponse(string $method, int $status): void
    {
        Server::flush();
        Server::enqueue([new Response($status, ['Content-Length' => '8'], '')]);
        $factory = new Psr17SpyFactory();
        $handler = new StreamHandler();
        $response = $handler(new Request($method, Server::$url), [
            RequestOptions::STREAM => true,
            RequestOptions::STREAM_FACTORY => $factory,
        ])->wait();

        self::assertSame($status, $response->getStatusCode());
        self::assertInstanceOf(SpyStream::class, $response->getBody());
        self::assertSame(1, $factory->createStreamCalls);
        self::assertSame('', (string) $response->getBody());
        $stream = $response->getBody()->detach();
        self::assertIsResource($stream);
        self::assertNotSame('http', \stream_get_meta_data($stream)['wrapper_type']);
        \fclose($stream);
    }

    public static function noContentStreamOptionProvider(): array
    {
        return [
            'HEAD 200' => ['HEAD', 200],
            'GET 204' => ['GET', 204],
            'GET 304' => ['GET', 304],
        ];
    }

    /**
     * @dataProvider noContentReadProvider
     *
     * @param string[] $headers
     */
    public function testNoContentResponseSkipsDrainAndClosesSourceUnread(string $method, array $headers, string $sourceBytes, int $status, string $contentLength, string $transferEncoding): void
    {
        $handler = new StreamHandler();
        $request = new Request($method, Server::$url);

        $read = false;
        $closed = false;
        $source = FnStream::decorate(Psr7\Utils::streamFor($sourceBytes), [
            'read' => static function (int $length) use (&$read): string {
                $read = true;

                return '';
            },
            'close' => static function () use (&$closed): void {
                $closed = true;
            },
        ]);

        $response = $this->invokeStreamHandlerCreateResponse($handler, $request, ['decode_content' => true], $source, $headers)->wait();

        self::assertSame($status, $response->getStatusCode());
        self::assertSame($contentLength, $response->getHeaderLine('Content-Length'));
        self::assertSame($transferEncoding, $response->getHeaderLine('Transfer-Encoding'));
        self::assertSame('', (string) $response->getBody());
        self::assertFalse($read);
        self::assertTrue($closed);
    }

    public static function noContentReadProvider(): array
    {
        return [
            'HEAD 200, rogue body' => ['HEAD', ['HTTP/1.1 200 OK', 'Content-Encoding: gzip', 'Content-Length: 9', 'Transfer-Encoding: chunked'], 'roguebody', 200, '9', 'chunked'],
            'GET 100' => ['GET', ['HTTP/1.1 100 Continue'], 'roguebody', 100, '', ''],
            'GET 101' => ['GET', ['HTTP/1.1 101 Switching Protocols', 'Content-Encoding: gzip', 'Content-Length: 4', 'Transfer-Encoding: chunked'], 'roguebody', 101, '4', 'chunked'],
            'GET 204' => ['GET', ['HTTP/1.1 204 No Content', 'Content-Encoding: gzip', 'Content-Length: 8'], 'roguebody', 204, '8', ''],
            'GET 304' => ['GET', ['HTTP/1.1 304 Not Modified', 'Content-Encoding: gzip', 'Content-Length: 8', 'Transfer-Encoding: chunked'], 'roguebody', 304, '8', 'chunked'],
            'CONNECT 200' => ['CONNECT', ['HTTP/1.1 200 OK', 'Content-Encoding: gzip', 'Content-Length: 3', 'Transfer-Encoding: chunked'], 'roguebody', 200, '3', 'chunked'],
            'GET 204, chunked, rogue bytes' => ['GET', ['HTTP/1.1 204 No Content', 'Transfer-Encoding: chunked'], "0\r\n\r\nrogue", 204, '', 'chunked'],
            'GET 204, chunked then another coding' => ['GET', ['HTTP/1.1 204 No Content', 'Transfer-Encoding: chunked, gzip'], 'roguebody', 204, '', 'chunked, gzip'],
        ];
    }

    public function testIgnoresSourceCloseFailureForNoContentResponse(): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);

        $headers = [
            'HTTP/1.1 204 No Content',
            'Content-Length: 8',
        ];

        $closeCalled = false;
        $source = FnStream::decorate(Psr7\Utils::streamFor(''), [
            'close' => static function () use (&$closeCalled): void {
                if (!$closeCalled) {
                    $closeCalled = true;

                    throw new \RuntimeException('close failed');
                }
            },
        ]);

        $response = $this->invokeStreamHandlerCreateResponse($handler, $request, [], $source, $headers)->wait();

        self::assertSame(204, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
        self::assertTrue($closeCalled);
    }

    public function testRogueHeadResponseBodyBytesOverTheWireAreIgnored(): void
    {
        Server::flush();
        Server::enqueueRawBytes("HTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\nhello");
        $handler = new StreamHandler();
        $response = $handler(new Request('HEAD', Server::$url), [])->wait();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('5', $response->getHeaderLine('Content-Length'));
        self::assertSame('', (string) $response->getBody());
        self::assertSame('HEAD', Server::received()[0]->getMethod());
    }

    public function testRogue204TrailingBytesAreNotReadIntoTheBody(): void
    {
        Server::flush();
        Server::enqueueRawBytes("HTTP/1.1 204 No Content\r\nContent-Length: 5\r\n\r\nhello");
        $handler = new StreamHandler();
        $response = $handler(new Request('GET', Server::$url), [])->wait();

        self::assertSame(204, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
    }

    /**
     * @dataProvider interimResponsesProvider
     */
    public function testReturnsFinalResponseAfterSeveralInterimResponses(string $bytes, bool $stream): void
    {
        Server::flush();
        Server::enqueueRawBytes($bytes);
        $handler = new StreamHandler();
        $statuses = [];
        $response = $handler(new Request('GET', Server::$url), [
            'stream' => $stream,
            'on_headers' => static function (ResponseInterface $response) use (&$statuses): void {
                $statuses[] = $response->getStatusCode();
            },
        ])->wait();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('OK', $response->getReasonPhrase());
        self::assertFalse($response->hasHeader('Link'));
        self::assertSame(0, $response->getBody()->tell());
        self::assertSame('hello', (string) $response->getBody());
        self::assertSame([200], $statuses);
    }

    public static function interimResponsesProvider(): iterable
    {
        $continue = "HTTP/1.1 100 Continue\r\n\r\n";
        $processing = "HTTP/1.1 102 Processing\r\n\r\n";
        $earlyHints = "HTTP/1.1 103 Early Hints\r\nLink: </style.css>; rel=preload\r\n\r\n";
        $responses = [
            'two 103' => $earlyHints.$earlyHints."HTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\nhello",
            '100, then 103' => $continue.$earlyHints."HTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\nhello",
            'two 103, then a blank line' => $earlyHints.$earlyHints."\r\nHTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\nhello",
            'two 103, bare line feeds' => $earlyHints.$earlyHints."HTTP/1.1 200 OK\nContent-Length: 5\n\nhello",
            'two 103, long header line' => $earlyHints.$earlyHints."HTTP/1.1 200 OK\r\nX-Foo: ".\str_repeat('a', 10000)."\r\nContent-Length: 5\r\n\r\nhello",
            'four 102' => \str_repeat($processing, 4)."HTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\nhello",
            'two 100, chunked' => $continue.$continue."HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n5\r\nhello\r\n0\r\n\r\n",
        ];

        foreach ($responses as $name => $bytes) {
            yield $name.', buffered' => [$bytes, false];
            yield $name.', streamed' => [$bytes, true];
        }
    }

    public function testHttpErrorsApplyToFinalResponseAfterSeveralInterimResponses(): void
    {
        Server::flush();
        Server::enqueueRawBytes("HTTP/1.1 103 Early Hints\r\n\r\nHTTP/1.1 103 Early Hints\r\n\r\nHTTP/1.1 500 Internal Server Error\r\nContent-Length: 5\r\n\r\nerror");
        $client = new Client(['handler' => HandlerStack::create(new StreamHandler())]);

        try {
            $client->send(new Request('GET', Server::$url));
            self::fail('Expected ServerException');
        } catch (ServerException $e) {
            self::assertSame(500, $e->getResponse()->getStatusCode());
            self::assertSame('error', (string) $e->getResponse()->getBody());
        }
    }

    public function testSwitchingProtocolsResponseStaysFinalAfterInterimResponses(): void
    {
        Server::flush();
        Server::enqueueRawBytes("HTTP/1.1 103 Early Hints\r\n\r\nHTTP/1.1 103 Early Hints\r\n\r\nHTTP/1.1 101 Switching Protocols\r\nUpgrade: test\r\n\r\nHTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\nhello");
        $handler = new StreamHandler();
        $response = $handler(new Request('GET', Server::$url), [])->wait();

        self::assertSame(101, $response->getStatusCode());
        self::assertSame('test', $response->getHeaderLine('Upgrade'));
        self::assertSame('', (string) $response->getBody());
    }

    public function testUnfoldsResponseHeaderLinesAfterSeveralInterimResponses(): void
    {
        Server::flush();
        Server::enqueueRawBytes("HTTP/1.1 103 Early Hints\r\n\r\nHTTP/1.1 103 Early Hints\r\n\r\nHTTP/1.1 200 OK\r\nX-Foo: bar\r\n Set-Cookie: a=b\r\n \r\n\tbaz\r\nContent-Length: 5\r\n\r\nhello");
        $handler = new StreamHandler();
        $response = $handler(new Request('GET', Server::$url), [])->wait();

        self::assertSame(['X-Foo' => ['bar Set-Cookie: a=b baz'], 'Content-Length' => ['5']], $response->getHeaders());
        self::assertSame('hello', (string) $response->getBody());
    }

    public function testIgnoresLineEndingDetectionAfterSeveralInterimResponses(): void
    {
        Server::flush();
        Server::enqueueRawByteParts(["HTTP/1.1 103 Early Hints\r\n\r\nHTTP/1.1 103 Early Hints\r\n\r\nHTTP/1.1 200 OK\r", 100, "\nContent-Length: 5\r\n\r\nhello"]);
        $handler = new StreamHandler();
        // Deprecated as of PHP 8.1.
        $previous = @\ini_set('auto_detect_line_endings', '1');

        try {
            $response = $handler(new Request('GET', Server::$url), [])->wait();
        } finally {
            if ($previous !== false) {
                @\ini_set('auto_detect_line_endings', $previous);
            }
        }

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('hello', (string) $response->getBody());
    }

    /**
     * @dataProvider malformedHeaderLinesProvider
     */
    public function testRejectsMalformedHeaderLineAfterSeveralInterimResponses(string $bytes): void
    {
        Server::flush();
        Server::enqueueRawBytes($bytes);
        $handler = new StreamHandler();

        try {
            $handler(new Request('GET', Server::$url), [])->wait();
            self::fail('Expected RequestException');
        } catch (RequestException $e) {
            self::assertSame('An error was encountered while creating the response', $e->getMessage());
            self::assertInstanceOf(\RuntimeException::class, $e->getPrevious());
            self::assertSame('HTTP header line is invalid', $e->getPrevious()->getMessage());
        }
    }

    public static function malformedHeaderLinesProvider(): iterable
    {
        $earlyHints = "HTTP/1.1 103 Early Hints\r\n\r\n";

        yield 'line of carriage returns' => [$earlyHints.$earlyHints."HTTP/1.1 200 OK\r\nFoo: Bar\r\n\r\r\nBaz: Qux\r\n\r\n"];
        yield 'line before the status line' => [$earlyHints.$earlyHints."junk\r\nHTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\nhello"];
    }

    public function testAutomaticallyDecompressGzip(): void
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
    public function testAutomaticallyDecompressesContentCodingsCaseInsensitively(string $coding, string $content): void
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
        yield 'lower x-gzip' => ['x-gzip', \gzencode('test')];
        yield 'upper x-gzip' => ['X-GZIP', \gzencode('test')];
        yield 'upper deflate' => ['DEFLATE', \gzcompress('test')];
        yield 'upper raw deflate' => ['DEFLATE', \gzdeflate('test')];
    }

    /**
     * @dataProvider contentCodingListProvider
     */
    public function testDecodesEveryContentCoding(string $codings, string $content): void
    {
        Server::flush();
        Server::enqueue([
            new Response(200, [
                'Content-Encoding' => $codings,
                'Content-Length' => (string) \strlen($content),
            ], $content),
        ]);
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $response = $handler($request, ['decode_content' => true])->wait();
        self::assertSame('test', (string) $response->getBody());
        self::assertFalse($response->hasHeader('content-encoding'));
        self::assertSame([$codings], $response->getHeader('x-encoded-content-encoding'));
    }

    public static function contentCodingListProvider(): iterable
    {
        // Only a decoder for "deflate" accepts raw deflate data.
        yield 'raw deflate, then gzip' => ['deflate, gzip', \gzencode(\gzdeflate('test'))];
        yield 'five codings' => ['gzip, gzip, gzip, gzip, gzip', \gzencode(\gzencode(\gzencode(\gzencode(\gzencode('test')))))];
    }

    /**
     * @dataProvider undecodedContentCodingProvider
     */
    public function testLeavesOtherContentCodingsEncoded(string $coding): void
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
        yield 'br' => ['br'];
        yield 'br first in a list' => ['br, gzip'];
        yield 'br last in a list' => ['gzip, br'];
        yield 'six codings' => ['gzip, gzip, gzip, gzip, gzip, gzip'];
    }

    /**
     * @dataProvider streamOptionProvider
     */
    public function testDecodedGzipLargerThanEncodedReturnsFullBodyAndDropsContentLength(bool $stream): void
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

        /** @var ResponseInterface $response */
        $response = $this->invokeStreamHandlerCreateResponse($handler, $request, ['decode_content' => true, 'stream' => $stream], $resource, $headers)->wait();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($decoded, (string) $response->getBody());
        self::assertFalse($response->hasHeader('Content-Length'));
        self::assertSame((string) \strlen($gzip), $response->getHeaderLine('x-encoded-content-length'));
    }

    public function testStreamedDecodedResponseRejectsShortEncodedContentLength(): void
    {
        $decoded = 'decoded';
        $gzip = \gzencode($decoded);
        self::assertIsString($gzip);

        $handler = new StreamHandler();
        $request = new Request('GET', 'http://example.com');
        $declaredLength = (string) (\strlen($gzip) + 1);

        $headers = [
            'HTTP/1.1 200 OK',
            'Content-Encoding: gzip',
            'Content-Length: '.$declaredLength,
        ];

        $response = $this->invokeStreamHandlerCreateResponse(
            $handler,
            $request,
            ['decode_content' => true, 'stream' => true],
            Psr7\Utils::streamFor($gzip),
            $headers
        )->wait();

        self::assertFalse($response->hasHeader('Content-Length'));
        self::assertSame($declaredLength, $response->getHeaderLine('x-encoded-content-length'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Response body ended before the declared Content-Length was reached');

        $response->getBody()->getContents();
    }

    /**
     * @dataProvider streamedGzipProtocolVersionProvider
     */
    public function testReadsStreamedGzipResponseAsItArrives(string $protocolVersion): void
    {
        Server::flush();
        $response = (new StreamHandler())(
            new Request('GET', Server::$url.'guzzle-server/drip-timeout-gzip', [], null, $protocolVersion),
            ['decode_content' => true, 'stream' => true, 'read_timeout' => 10]
        )->wait();
        $body = $response->getBody();
        $expected = \str_repeat("hi there ... this gzip body arrives slowly\n", 64);

        try {
            $first = $body->read(8192);
            self::assertNotSame('', $first);
            self::assertLessThan(\strlen($expected), \strlen($first));
            self::assertSame($expected, $first.$body->getContents());
        } finally {
            $body->close();
        }
    }

    public static function streamedGzipProtocolVersionProvider(): iterable
    {
        // The test server only uses chunked transfer coding for HTTP/1.1.
        yield 'close-delimited' => ['1.0'];
        yield 'chunked' => ['1.1'];
    }

    /**
     * @dataProvider streamedGzipProtocolVersionProvider
     */
    public function testReadsStreamedGzipBytesThatArrivedWithTheHeaders(string $protocolVersion): void
    {
        Server::flush();
        $response = (new StreamHandler())(
            new Request('GET', Server::$url.'guzzle-server/read-timeout-gzip', [], null, $protocolVersion),
            ['decode_content' => true, 'stream' => true, 'read_timeout' => 10]
        )->wait();
        $body = $response->getBody();

        try {
            // The server sends the headers and half of the body together, then
            // stalls for 60 seconds.
            $start = Clock::now();
            $first = $body->read(8192);
            self::assertLessThan(5, Clock::now() - $start);
            self::assertNotSame('', $first);
            self::assertStringStartsWith($first, \str_repeat("hi there ... this gzip body never finishes\n", 64));
        } finally {
            $body->close();
        }
    }

    /**
     * @dataProvider invalidCompressedBodyProvider
     */
    public function testRejectsInvalidCompressedResponseBody(string $body): void
    {
        Server::flush();
        Server::enqueueRawBytes("HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: ".\strlen($body)."\r\n\r\n".$body);

        try {
            (new StreamHandler())(new Request('GET', Server::$url), ['decode_content' => true])->wait();
            self::fail('Expected ResponseTransferException');
        } catch (ResponseTransferException $e) {
            self::assertSame('Unable to decode the response body: invalid gzip or deflate data', $e->getMessage());
            self::assertSame('gzip', $e->getResponse()->getHeaderLine('x-encoded-content-encoding'));
        }
    }

    /**
     * @dataProvider invalidCompressedBodyProvider
     */
    public function testFailsReadingInvalidCompressedStreamedBody(string $body): void
    {
        Server::flush();
        Server::enqueueRawBytes("HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: ".\strlen($body)."\r\n\r\n".$body);
        $onHeaders = false;

        $response = (new StreamHandler())(new Request('GET', Server::$url), [
            'decode_content' => true,
            'stream' => true,
            'on_headers' => static function () use (&$onHeaders): void {
                $onHeaders = true;
            },
        ])->wait();

        self::assertTrue($onHeaders);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unable to decode the response body: invalid gzip or deflate data');
        $response->getBody()->getContents();
    }

    public static function invalidCompressedBodyProvider(): iterable
    {
        $decoded = \str_repeat('payload-', 100);
        $gzip = (string) \gzencode($decoded);
        $badChecksum = $gzip;
        $badChecksum[\strlen($gzip) - 8] = \chr(\ord($gzip[\strlen($gzip) - 8]) ^ 0xFF);

        yield 'raw deflate' => [(string) \gzdeflate($decoded)];
        yield 'not compressed' => [$decoded];
        yield 'bad checksum' => [$badChecksum];
    }

    public function testRejectsDataAfterCompressedResponseBody(): void
    {
        $decoded = \str_repeat('payload-', 100);
        $body = \gzencode($decoded).\gzencode('second');
        Server::flush();
        Server::enqueueRawBytes("HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: ".\strlen($body)."\r\n\r\n".$body);

        try {
            (new StreamHandler())(new Request('GET', Server::$url), ['decode_content' => true])->wait();
            self::fail('Expected ResponseTransferException');
        } catch (ResponseTransferException $e) {
            self::assertSame('Unable to decode the response body: unexpected data after the compressed stream', $e->getMessage());

            $body = $e->getResponse()->getBody();
            $body->rewind();
            self::assertSame($decoded, (string) $body);
        }
    }

    public function testDecodesRawDeflateResponseBodyLabelledDeflate(): void
    {
        $decoded = \str_repeat('payload-', 100);
        $body = (string) \gzdeflate($decoded);
        Server::flush();
        Server::enqueueRawBytes("HTTP/1.1 200 OK\r\nContent-Encoding: deflate\r\nContent-Length: ".\strlen($body)."\r\n\r\n".$body);

        $response = (new StreamHandler())(new Request('GET', Server::$url), ['decode_content' => true])->wait();

        self::assertSame($decoded, (string) $response->getBody());
    }

    public function testDecodedResponseStopsAtEncodedContentLength(): void
    {
        $decoded = 'decoded';
        $gzip = \gzencode($decoded);
        self::assertIsString($gzip);

        $source = Psr7\Utils::streamFor($gzip.'trailing bytes');
        $nonClosingSource = FnStream::decorate($source, [
            'close' => static function (): void {
            },
        ]);
        $handler = new StreamHandler();
        $request = new Request('GET', 'http://example.com');

        $headers = [
            'HTTP/1.1 200 OK',
            'Content-Encoding: gzip',
            'Content-Length: '.\strlen($gzip),
        ];

        $response = $this->invokeStreamHandlerCreateResponse(
            $handler,
            $request,
            ['decode_content' => true],
            $nonClosingSource,
            $headers
        )->wait();

        self::assertSame($decoded, (string) $response->getBody());
        self::assertSame(\strlen($gzip), $source->tell());
    }

    /**
     * @dataProvider decodedContentEncodingProvider
     */
    public function testRejectsDecodedResponseWhenEncodedBodyIsShort(
        string $encoding,
        string $decoded,
        string $encoded
    ): void {
        $handler = new StreamHandler();
        $request = new Request('GET', 'http://example.com');

        $headers = [
            'HTTP/1.1 200 OK',
            "Content-Encoding: {$encoding}",
            'Content-Length: '.\strlen($encoded),
        ];

        try {
            $this->invokeStreamHandlerCreateResponse(
                $handler,
                $request,
                ['decode_content' => true],
                Psr7\Utils::streamFor(\substr($encoded, 0, -1)),
                $headers
            )->wait();
            self::fail('Expected ResponseTransferException');
        } catch (ResponseTransferException $e) {
            self::assertSame('Response body ended before the declared Content-Length was reached', $e->getMessage());
            self::assertFalse($e->getResponse()->hasHeader('Content-Length'));
            self::assertSame((string) \strlen($encoded), $e->getResponse()->getHeaderLine('x-encoded-content-length'));

            $body = $e->getResponse()->getBody();
            $body->rewind();
            self::assertSame($decoded, (string) $body);
        }
    }

    public static function decodedContentEncodingProvider(): iterable
    {
        $decoded = \str_repeat('payload-', 100);

        yield 'gzip' => ['gzip', $decoded, (string) \gzencode($decoded)];
        yield 'deflate' => ['deflate', $decoded, (string) \gzcompress($decoded)];
    }

    public function testRejectsDecodedConflictingMixedCaseContentLengths(): void
    {
        $decoded = 'decoded';
        $gzip = \gzencode($decoded);
        self::assertIsString($gzip);

        $handler = new StreamHandler();
        $request = new Request('GET', 'http://example.com');
        $encodedLength = (string) \strlen($gzip);

        $headers = [
            'HTTP/1.1 200 OK',
            'Content-Encoding: gzip',
            'Content-Length: '.$encodedLength,
            'content-length: '.(\strlen($gzip) + 1),
        ];

        try {
            $this->invokeStreamHandlerCreateResponse(
                $handler,
                $request,
                ['decode_content' => true],
                Psr7\Utils::streamFor($gzip),
                $headers
            )->wait();
            self::fail('Expected ResponseTransferException');
        } catch (ResponseTransferException $e) {
            self::assertSame('Invalid Content-Length response header: values conflict', $e->getMessage());
            self::assertSame('gzip', $e->getResponse()->getHeaderLine('Content-Encoding'));
            self::assertSame(
                [$encodedLength, (string) (\strlen($gzip) + 1)],
                $e->getResponse()->getHeader('Content-Length')
            );
            self::assertFalse($e->getResponse()->hasHeader('x-encoded-content-length'));
        }
    }

    public function testUnrepresentableDecodedContentLengthCreatesResponseException(): void
    {
        $gzip = \gzencode('decoded');
        self::assertIsString($gzip);

        $handler = new StreamHandler();
        $request = new Request('GET', 'http://example.com');

        $headers = [
            'HTTP/1.1 200 OK',
            'Content-Encoding: gzip',
            'Content-Length: 99999999999999999999999999',
        ];

        try {
            $this->invokeStreamHandlerCreateResponse(
                $handler,
                $request,
                ['decode_content' => true],
                Psr7\Utils::streamFor($gzip),
                $headers
            )->wait();
            self::fail('Expected ResponseException');
        } catch (ResponseException $e) {
            self::assertResponseContentLengthPlatformException($e);
        }
    }

    public function testAutomaticallyDecompressGzipHead(): void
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

        // Nothing is decoded, so the headers stay as they were received.
        self::assertSame('gzip', $response->getHeaderLine('Content-Encoding'));
        self::assertSame((string) \strlen($content), $response->getHeaderLine('Content-Length'));
        self::assertFalse($response->hasHeader('x-encoded-content-encoding'));
        self::assertFalse($response->hasHeader('x-encoded-content-length'));
    }

    public function testReportsOriginalSizeAndContentEncodingAfterDecoding(): void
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

    public function testZeroStringDecodeContentReportsOriginalSizeAndContentEncodingAfterDecoding(): void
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

        /** @var ResponseInterface $response */
        $response = $this->invokeStreamHandlerCreateResponse($handler, $request, ['decode_content' => '0'], $resource, $headers)->wait();

        self::assertSame($decoded, (string) $response->getBody());
        self::assertSame('gzip', $response->getHeaderLine('x-encoded-content-encoding'));
        self::assertSame((string) \strlen($gzip), $response->getHeaderLine('x-encoded-content-length'));
    }

    public function testDecodedContentEncodingCombinesMixedCaseFields(): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', 'http://example.com');

        $headers = [
            'HTTP/1.1 200 OK',
            'Content-Encoding: identity',
            'content-encoding: gzip',
        ];

        /** @var ResponseInterface $response */
        $response = $this->invokeStreamHandlerCreateResponse($handler, $request, ['decode_content' => true], Psr7\Utils::streamFor(\gzencode('test')), $headers)->wait();

        self::assertSame('test', (string) $response->getBody());
        self::assertFalse($response->hasHeader('Content-Encoding'));
        self::assertSame(['identity', 'gzip'], $response->getHeader('x-encoded-content-encoding'));
    }

    public function testDoesNotForceGzipDecode(): void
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

    public function testProtocolVersion(): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url, [], null, '1.0');
        $handler($request, []);
        self::assertSame('1.0', Server::received()[0]->getProtocolVersion());
    }

    public function testDoesNotInjectUserAgentFromIni(): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $previous = \ini_set('user_agent', 'IniAgent/1.0');

        try {
            $handler(new Request('GET', Server::$url), [])->wait();
        } finally {
            if ($previous !== false) {
                \ini_set('user_agent', $previous);
            }
        }

        self::assertFalse(Server::received()[0]->hasHeader('User-Agent'));
    }

    public function testSendsOnlyTheRequestUserAgentWhenTheIniIsSet(): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $previous = \ini_set('user_agent', 'IniAgent/1.0');

        try {
            $handler(new Request('GET', Server::$url, ['User-Agent' => 'RequestAgent/2.0']), [])->wait();
        } finally {
            if ($previous !== false) {
                \ini_set('user_agent', $previous);
            }
        }

        self::assertSame(['RequestAgent/2.0'], Server::received()[0]->getHeader('User-Agent'));
    }

    public function testDoesNotSendTheFromIniValue(): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $previous = \ini_set('from', 'ini@example.com');

        try {
            $handler(new Request('GET', Server::$url), [])->wait();
        } finally {
            if ($previous !== false) {
                \ini_set('from', $previous);
            }
        }

        // The wrapper offers no way to omit the From header entirely when the
        // ini is configured, so accept absence or an empty value.
        self::assertSame('', Server::received()[0]->getHeaderLine('From'));
    }

    public function testDoesNotSendAFromHeaderWhenTheIniIsNotSet(): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $previous = \ini_get_all(null, false)['from'];
        \ini_restore('from');

        try {
            if (\ini_get_all(null, false)['from'] !== null) {
                self::markTestSkipped('The from ini setting is configured.');
            }

            $handler(new Request('GET', Server::$url), [])->wait();
            $after = \ini_get_all(null, false)['from'];
        } finally {
            \ini_restore('from');
            if ($previous !== null) {
                \ini_set('from', $previous);
            }
        }

        self::assertFalse(Server::received()[0]->hasHeader('From'));
        // ini_get() reports an unset setting and an empty one alike.
        self::assertNull($after);
    }

    public function testSendsExplicitFromHeaderWhenTheIniIsSet(): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $previous = \ini_set('from', 'ini@example.com');

        try {
            $handler(new Request('GET', Server::$url, ['From' => 'request@example.com']), [])->wait();
        } finally {
            if ($previous !== false) {
                \ini_set('from', $previous);
            }
        }

        self::assertSame(['request@example.com'], Server::received()[0]->getHeader('From'));
    }

    public function testDoesNotSendAFromIniValueSetDuringAnotherTransfer(): void
    {
        Server::flush();
        Server::enqueue([
            new Response(200, ['Content-Length' => '8'], 'hi there'),
            new Response(200, ['Content-Length' => '8'], 'hi there'),
        ]);
        $handler = new StreamHandler();
        $outerFrom = null;
        $previous = \ini_set('from', 'ini@example.com');

        try {
            $handler(new Request('GET', Server::$url), [
                'progress' => static function () use ($handler, &$outerFrom): void {
                    if ($outerFrom === null) {
                        $outerFrom = \ini_get('from');
                        \ini_set('from', 'other@example.com');
                        $handler(new Request('GET', Server::$url), [])->wait();
                    }
                },
            ])->wait();
        } finally {
            if ($previous !== false) {
                \ini_set('from', $previous);
            }
        }

        // The nested transfer started inside the outer open.
        self::assertSame('', $outerFrom);
        self::assertSame('', Server::received()[1]->getHeaderLine('From'));
    }

    public function testDoesNotSendAFromIniValueSetWhileAnotherTransferConnects(): void
    {
        Server::flush();
        Server::enqueue([
            new Response(200, ['Content-Length' => '8'], 'hi there'),
            new Response(200, ['Content-Length' => '8'], 'hi there'),
        ]);
        $handler = new StreamHandler();
        $wrapper = new class {
            /** @var resource */
            public $context;

            public function stream_open(): bool
            {
                return true;
            }

            public function stream_write(string $data): int
            {
                \stream_context_get_options($this->context)['guzzle-test']['write']($data);

                return \strlen($data);
            }
        };
        \stream_wrapper_register('guzzle-test', \get_class($wrapper));
        $nested = false;
        $debug = \fopen('guzzle-test://debug', 'w', false, \stream_context_create(['guzzle-test' => [
            'write' => static function (string $data) use ($handler, &$nested): void {
                if (!$nested && \strpos($data, '[CONNECT]') !== false) {
                    $nested = true;
                    \ini_set('from', 'other@example.com');
                    $handler(new Request('GET', Server::$url.'b'), [])->wait();
                }
            },
        ]]));
        $previous = \ini_set('from', '');

        try {
            $handler(new Request('GET', Server::$url.'a'), ['debug' => $debug])->wait();
        } finally {
            if ($previous !== false) {
                \ini_set('from', $previous);
            }
            \fclose($debug);
            \stream_wrapper_unregister('guzzle-test');
        }

        // The nested transfer completed before the outer request was built.
        $received = Server::received();
        self::assertSame('/b', $received[0]->getUri()->getPath());
        self::assertSame('', $received[0]->getHeaderLine('From'));
        self::assertSame('/a', $received[1]->getUri()->getPath());
        self::assertSame('', $received[1]->getHeaderLine('From'));
    }

    public function testRestoresTheFromIniAfterOverlappingTransfers(): void
    {
        if (\PHP_VERSION_ID < 80100) {
            self::markTestSkipped('Fibers are unavailable.');
        }

        Server::flush();
        Server::enqueue([
            new Response(200, ['Content-Length' => '8'], 'hi there'),
            new Response(200, ['Content-Length' => '8'], 'hi there'),
        ]);
        $handler = new StreamHandler();
        $transfer = static function () use ($handler): void {
            $suspended = false;
            $handler(new Request('GET', Server::$url), [
                'progress' => static function () use (&$suspended): void {
                    if (!$suspended) {
                        $suspended = true;
                        \Fiber::suspend(\ini_get('from'));
                    }
                },
            ])->wait();
        };
        $previous = \ini_set('from', 'ini@example.com');

        try {
            $first = new \Fiber($transfer);
            $second = new \Fiber($transfer);

            // Both transfers are parked inside the open with the setting blanked.
            self::assertSame('', $first->start());
            self::assertSame('', $second->start());

            $first->resume();
            $second->resume();

            self::assertSame('ini@example.com', \ini_get('from'));
        } finally {
            if ($previous !== false) {
                \ini_set('from', $previous);
            }
        }
    }

    protected function getSendResult(array $opts): ResponseInterface
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $opts['stream'] = true;
        $request = new Request('GET', Server::$url);

        return $handler($request, $opts)->wait();
    }

    private function applyDefaultTlsMinimum(string $uri, array $context): array
    {
        $handler = new StreamHandler();
        $request = new Request('GET', $uri);
        $method = new \ReflectionMethod(StreamHandler::class, 'addDefaultTlsMinimum');
        if (\PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $method->invokeArgs($handler, [$request, &$context]);

        return $context;
    }

    private function applyProxyTlsMaximum(string $uri, array $context): array
    {
        $handler = new StreamHandler();
        $request = new Request('GET', $uri);
        $method = new \ReflectionMethod(StreamHandler::class, 'addProxyTlsMaximum');
        if (\PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $method->invokeArgs($handler, [$request, &$context]);

        return $context;
    }

    private function buildHttpsTlsContext(string $uri, array $options): array
    {
        $handler = new StreamHandler();
        $request = new Request('GET', $uri);
        $context = ['ssl' => []];
        $params = [];
        $wrapProgressFailures = true;

        $apply = new \ReflectionMethod(StreamHandler::class, 'applyHandlerOptions');
        $addDefault = new \ReflectionMethod(StreamHandler::class, 'addDefaultTlsMinimum');
        if (\PHP_VERSION_ID < 80100) {
            $apply->setAccessible(true);
            $addDefault->setAccessible(true);
        }

        $apply->invokeArgs($handler, [$request, &$context, $options, &$params, &$wrapProgressFailures]);
        $addDefault->invokeArgs($handler, [$request, &$context]);

        return $context;
    }

    private function assertTlsVersionRangeForOptions(string $uri, array $options): void
    {
        $request = new Request('GET', $uri);
        $method = new \ReflectionMethod(StreamHandler::class, 'assertTlsVersionRangeForOptions');
        if (\PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $method->invoke(null, $request, $options);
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
     * @param mixed $value
     */
    private function applyProxy(string $uri, array $context, $value): array
    {
        $handler = new StreamHandler();
        $request = new Request('GET', $uri);
        $method = new \ReflectionMethod(StreamHandler::class, 'applyProxy');
        if (\PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $method->invokeArgs($handler, [$request, &$context, $value]);

        return $context;
    }

    /**
     * Builds the stream context the way send() does: getDefaultContext()
     * first, so the origin header block is real, then applyProxy().
     *
     * @param mixed $proxyValue
     */
    private function buildContextWithProxy(RequestInterface $request, $proxyValue): array
    {
        $handler = new StreamHandler();

        $getDefaultContext = new \ReflectionMethod(StreamHandler::class, 'getDefaultContext');
        if (\PHP_VERSION_ID < 80100) {
            $getDefaultContext->setAccessible(true);
        }
        $context = $getDefaultContext->invoke($handler, $request, (string) $request->getBody());

        $applyProxy = new \ReflectionMethod(StreamHandler::class, 'applyProxy');
        if (\PHP_VERSION_ID < 80100) {
            $applyProxy->setAccessible(true);
        }
        $applyProxy->invokeArgs($handler, [$request, &$context, $proxyValue]);

        return $context;
    }

    private static function skipIfWindows(): void
    {
        if (\PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Environment variables are case-insensitive on Windows.');
        }
    }

    /**
     * Runs the callback with only the given proxy environment variables set,
     * restoring the process environment afterwards.
     *
     * @param array<string, string> $env
     */
    private static function withProxyEnvironment(array $env, callable $test): void
    {
        $names = ['http_proxy', 'HTTP_PROXY', 'https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY', 'no_proxy', 'NO_PROXY'];
        $previous = [];
        foreach ($names as $name) {
            $previous[$name] = \getenv($name, true);
            \putenv($name);
        }
        foreach ($env as $name => $value) {
            \putenv($name.'='.$value);
        }

        try {
            $test();
        } finally {
            foreach ($names as $name) {
                \putenv($name);
            }
            foreach ($previous as $name => $value) {
                if ($value !== false) {
                    \putenv($name.'='.$value);
                }
            }
        }
    }

    private function matchesStreamHandlerError(string $method, string $message): bool
    {
        $reflection = new \ReflectionMethod(StreamHandler::class, $method);
        if (\PHP_VERSION_ID < 80100) {
            $reflection->setAccessible(true);
        }

        return $reflection->invoke(null, $message) === true;
    }

    private function createStreamFailureException(string $message, array $streamErrorCodes)
    {
        $reflection = new \ReflectionMethod(StreamHandler::class, 'createStreamFailureException');
        if (\PHP_VERSION_ID < 80100) {
            $reflection->setAccessible(true);
        }

        return $reflection->invoke(
            null,
            $message,
            new Request('GET', 'http://example.com'),
            new \RuntimeException($message),
            $streamErrorCodes
        );
    }

    public function testAddsProxy(): void
    {
        try {
            $this->getSendResult(['proxy' => '127.0.0.1:8125']);
            self::fail('Expected ConnectException');
        } catch (ConnectException $e) {
            self::assertMatchesRegularExpression('/refused/i', $e->getMessage());
        }
    }

    public function testStreamOpenFailureKeepsTheCallerRequestInstance(): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', 'http://127.0.0.1:8125/');

        try {
            $handler($request, [])->wait();
            self::fail('Expected ConnectException');
        } catch (ConnectException $e) {
            self::assertSame($request, $e->getRequest());
        }
    }

    public function testClassifiesCollapsedHttpsProxyFailureByMessageFallback(): void
    {
        if (\PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Windows can reset the proxy connection before the wrapper reads a response.');
        }

        $handler = new StreamHandler();

        try {
            // The HTTP wrapper normally collapses the semantic proxy error to
            // OpenFailed. Its message fallback must retain the classification.
            $handler(new Request('GET', 'https://example.com/'), [
                'proxy' => '127.0.0.1:8126',
                'timeout' => 5,
            ])->wait();
            self::fail('Expected ConnectException');
        } catch (ConnectException $e) {
            self::assertStringContainsString('Cannot connect to HTTPS server through proxy', $e->getMessage());
            self::assertNotInstanceOf(ConnectTimeoutException::class, $e);
        }
    }

    public function testCapturesCollapsedHttpsProxyErrorCode(): void
    {
        if (\PHP_VERSION_ID < 80600 || !\class_exists(\StreamError::class, false)) {
            self::markTestSkipped('PHP 8.6 structured stream errors are required.');
        }
        if (!\extension_loaded('openssl')) {
            self::markTestSkipped('OpenSSL is required.');
        }

        $handler = new StreamHandler();
        $request = new Request('GET', 'https://example.com/');
        $context = $this->buildContextWithProxy($request, '127.0.0.1:8126');
        $context['http']['timeout'] = 5;
        $streamErrorCodes = [];
        $captureStreamErrors = true;
        $method = new \ReflectionMethod($handler, 'addStructuredStreamErrorHandler');
        $method->invokeArgs($handler, [&$context, &$streamErrorCodes, &$captureStreamErrors]);
        $contextResource = \stream_context_create($context);

        try {
            $resource = @\fopen((string) $request->getUri(), 'r', false, $contextResource);
        } finally {
            $captureStreamErrors = false;
        }

        if (\is_resource($resource)) {
            \fclose($resource);
        }

        self::assertFalse($resource);
        self::assertContains('OpenFailed', $streamErrorCodes);
        self::assertNotContains('SslNotSupported', $streamErrorCodes);
    }

    public function testAddsProxyByProtocol(): void
    {
        $url = Server::$url;
        $res = $this->getSendResult(['proxy' => ['http' => $url]]);
        $opts = \stream_context_get_options($res->getBody()->detach());

        foreach ([\PHP_URL_HOST, \PHP_URL_PORT] as $part) {
            self::assertSame(parse_url($url, $part), parse_url($opts['http']['proxy'], $part));
        }
    }

    public function testAddsProxyButHonorsNoProxy(): void
    {
        $url = Server::$url;
        $res = $this->getSendResult(['proxy' => [
            'http' => $url,
            'no' => ['*'],
        ]]);
        $opts = \stream_context_get_options($res->getBody()->detach());
        self::assertArrayNotHasKey('proxy', $opts['http']);
        self::assertArrayNotHasKey('request_fulluri', $opts['http']);
    }

    public function testHonorsNoProxyWithoutSchemeSpecificProxy(): void
    {
        $res = $this->getSendResult(['proxy' => [
            'no' => ['*'],
        ]]);
        $opts = \stream_context_get_options($res->getBody()->detach());
        self::assertArrayNotHasKey('proxy', $opts['http']);
    }

    /**
     * @dataProvider invalidProxyOptionProvider
     *
     * @param mixed $proxy
     */
    public function testEnsuresProxyOptionShapeIsValid($proxy): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->getSendResult(['proxy' => $proxy]);
    }

    public static function invalidProxyOptionProvider(): array
    {
        return [
            [new \stdClass()],
            [['http' => new \stdClass()]],
            [['http' => 'http://proxy.example.com:8125', 'no' => new \stdClass()]],
            [['http' => 'http://proxy.example.com:8125', 'no' => [new \stdClass()]]],
            [['no' => [new \stdClass()]]],
        ];
    }

    public function testAddsProxyButHonorsStringNoProxy(): void
    {
        $url = Server::$url;
        $host = (string) parse_url($url, \PHP_URL_HOST);

        $res = $this->getSendResult(['proxy' => [
            'http' => $url,
            'no' => 'example.com, '.$host,
        ]]);
        $opts = \stream_context_get_options($res->getBody()->detach());

        self::assertArrayNotHasKey('proxy', $opts['http']);
    }

    public static function rejectedProxySchemeProvider(): array
    {
        $https = 'HTTPS proxies are not supported by the stream handler.';
        $socks = 'SOCKS proxies are not supported by the stream handler.';
        $generic = static function (string $scheme): string {
            return \sprintf('The "%s" proxy scheme is not supported by the stream handler.', $scheme);
        };

        return [
            ['https://proxy.example.com:3128', $https],
            ['HTTPS://proxy.example.com:3128', $https],
            ['socks4://proxy.example.com:1080', $socks],
            ['socks4a://proxy.example.com:1080', $socks],
            ['socks5://proxy.example.com:1080', $socks],
            ['socks5h://proxy.example.com:1080', $socks],
            [['http' => 'socks5://proxy.example.com:1080'], $socks],
            ['ftp://proxy.example.com:21', $generic('ftp')],
            ['ws://proxy.example.com:80', $generic('ws')],
            ['gopher://proxy.example.com:70', $generic('gopher')],
            ['socks6://proxy.example.com:1080', $generic('socks6')],
            ['htps://proxy.example.com:3128', $generic('htps')],
            ['tlsx://proxy.example.com:8125', $generic('tlsx')],
            ['tlsfoo://proxy.example.com:8125', $generic('tlsfoo')],
            ['udp://127.0.0.1:8125', $generic('udp')],
            [['http' => 'ftp://proxy.example.com:21'], $generic('ftp')],
        ];
    }

    /**
     * @dataProvider rejectedProxySchemeProvider
     *
     * @param string|array $proxy
     */
    public function testRejectsUnsupportedProxySchemes($proxy, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $context = [];
        $this->applyProxy('http://example.com', $context, $proxy);
    }

    public function testPassesRawTransportProxySchemesThrough(): void
    {
        foreach (['tcp://127.0.0.1:8125', 'ssl://127.0.0.1:8125', 'tls://127.0.0.1:8125'] as $proxy) {
            $context = [];
            $result = $this->applyProxy('http://example.com', $context, $proxy);

            self::assertSame($proxy, $result['http']['proxy']);
        }

        $context = [];
        $result = $this->applyProxy('https://example.com', $context, 'tcp://127.0.0.1:8125');

        self::assertSame('tcp://127.0.0.1:8125', $result['http']['proxy']);
    }

    public function testRejectsCredentialsInRawTransportProxy(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "tcp" proxy transport does not support credentials in the proxy URL.');

        $context = [];
        $this->applyProxy('http://example.com', $context, 'tcp://user:pass@proxy.example.com:8125');
    }

    public function testRejectsBuildUnavailableRawTransportProxyWithRequestException(): void
    {
        // A recognized TLS-family transport the build's stream_get_transports()
        // does not provide is build-specific, so it throws RequestException
        // rather than the InvalidArgumentException used for a scheme invalid
        // everywhere.
        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('proxy transport is not available in this PHP build');

        $context = [];
        $this->applyProxy('http://example.com', $context, 'tlsv1.9://proxy.example.com:443');
    }

    public function testRejectsHttpsRequestsThroughTlsTransportProxy(): void
    {
        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('HTTPS requests through the "tls" proxy transport are not supported by the stream handler.');

        $context = [];
        $this->applyProxy('https://example.com', $context, 'tls://127.0.0.1:8125');
    }

    public function testResolvesProxyFromEnvironmentWithoutProxyOption(): void
    {
        self::skipIfWindows();

        // With no proxy option, the closed-port http_proxy is used only if the
        // createStream hoist resolves it (refused); prime before setting it.
        $this->queueRes();

        self::withProxyEnvironment(['http_proxy' => 'http://127.0.0.1:8125'], function (): void {
            $handler = new StreamHandler();
            try {
                $handler(new Request('GET', Server::$url), [])->wait();
                self::fail('Expected a ConnectException for the environment proxy');
            } catch (ConnectException $e) {
                self::assertMatchesRegularExpression('/refused/i', $e->getMessage());
            }
        });
    }

    public function testResolvesLowercaseHttpProxyFromEnvironment(): void
    {
        self::skipIfWindows();

        self::withProxyEnvironment(['http_proxy' => 'http://env.example.com:8125'], function (): void {
            $context = $this->applyProxy('http://example.com', [], null);

            self::assertSame('tcp://env.example.com:8125', $context['http']['proxy']);
        });
    }

    public function testEnvironmentNoProxyWildcardDisablesProxy(): void
    {
        self::skipIfWindows();

        self::withProxyEnvironment([
            'http_proxy' => 'http://env.example.com:8125',
            'NO_PROXY' => '*',
        ], function (): void {
            self::assertSame([], $this->applyProxy('http://example.com', [], null));
        });
    }

    public function testExplicitProxyOptionBeatsEnvironmentProxy(): void
    {
        self::skipIfWindows();

        self::withProxyEnvironment(['http_proxy' => 'http://env.example.com:8125'], function (): void {
            $context = $this->applyProxy('http://example.com', [], 'http://option.example.com:8125');

            self::assertSame('tcp://option.example.com:8125', $context['http']['proxy']);
        });
    }

    public function testRejectsEnvironmentHttpsProxy(): void
    {
        self::skipIfWindows();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('HTTPS proxies are not supported by the stream handler.');

        self::withProxyEnvironment(['https_proxy' => 'https://env.example.com:8125'], function (): void {
            $this->applyProxy('https://example.com', [], null);
        });
    }

    public function testRejectsHttpsRequestsThroughEnvironmentTlsTransportProxy(): void
    {
        self::withProxyEnvironment(['HTTPS_PROXY' => 'tlsv1.2://127.0.0.1:1'], static function (): void {
            $handler = new StreamHandler();
            $request = new Request('GET', 'https://127.0.0.1:8125/');

            try {
                $handler($request, [])->wait();
                self::fail('Expected RequestException');
            } catch (RequestException $e) {
                self::assertSame('HTTPS requests through the "tlsv1.2" proxy transport are not supported by the stream handler.', $e->getMessage());
                self::assertSame($request, $e->getRequest());
            }
        });
    }

    public function testAddsProxyAuthorizationHeaderForEnvironmentProxyCredentials(): void
    {
        self::skipIfWindows();

        self::withProxyEnvironment(['http_proxy' => 'http://user:pass@env.example.com:8125'], function (): void {
            $context = $this->applyProxy('http://example.com', [], null);

            self::assertSame('tcp://env.example.com:8125', $context['http']['proxy']);
            self::assertStringContainsString(
                'Proxy-Authorization: Basic '.\base64_encode('user:pass'),
                $context['http']['header']
            );
        });
    }

    public function testPlacesProxyUrlCredentialsBeforeRequestHeaders(): void
    {
        $context = $this->buildContextWithProxy(
            new Request('GET', 'https://example.com', ['Cookie' => 'pref=proxy-authorization:1']),
            'http://user:pass@proxy.example.com:8125'
        );

        self::assertStringStartsWith(
            'Proxy-Authorization: Basic '.\base64_encode('user:pass')."\r\n",
            $context['http']['header']
        );
        self::assertStringContainsString('Cookie: pref=proxy-authorization:1', $context['http']['header']);
    }

    public static function malformedProxyUrlProvider(): array
    {
        return [
            ['http://exa mple.com:3128'],               // space in host
            ['tcp://[v1.proxy.test]:8080'],             // ipvfuture host
            ['127.0.0.1:99999999'],                     // scheme-less, port out of range
            ['user:pass@127.0.0.1:000008125'],          // in-range port of more than five characters
            ['127.0.0.1:008125'],                       // the same without credentials
            [' https://proxy.example.com:3128'],        // leading space before the scheme
            ["\u{00A0}https://proxy.example.com:3128"], // leading non-breaking space
            ['socks5:127.0.0.1:1080'],                  // single-colon scheme-like, not an authority
            ['http:127.0.0.1:8125'],                    // single-colon scheme-like, not an authority
            ['//proxy.example.com:8125'],               // protocol-relative, not an authority
        ];
    }

    /**
     * @dataProvider malformedProxyUrlProvider
     */
    public function testRejectsMalformedProxyUrl(string $proxy): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid proxy URL');

        $context = [];
        $this->applyProxy('http://example.com', $context, $proxy);
    }

    public function testUsesProxy(): void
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

    public function testSendsAbsoluteFormToProxy(): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $response = $handler(new Request('GET', 'http://www.example.com'), [
            'proxy' => Server::$url,
            'stream' => true,
        ])->wait();

        // PHP sends this URI as the request target.
        self::assertSame('http://www.example.com/', $response->getBody()->getMetadata('uri'));
        self::assertTrue(\stream_context_get_options($response->getBody()->detach())['http']['request_fulluri']);
    }

    public function testStreamContextCanRestoreOriginFormToProxy(): void
    {
        $res = $this->getSendResult([
            'proxy' => Server::$url,
            'stream_context' => ['http' => ['request_fulluri' => false]],
        ]);
        $opts = \stream_context_get_options($res->getBody()->detach());

        self::assertFalse($opts['http']['request_fulluri']);
    }

    public function testDirectStreamContextOmitsProxyAuthorizationHeader(): void
    {
        self::withProxyEnvironment([], function (): void {
            $context = $this->buildContextWithProxy(
                new Request('GET', 'http://example.com', [
                    'Proxy-Authorization' => 'Basic dXNlcm5hbWU6cGFzc3dvcmQ=',
                    'Foo' => 'Bar',
                ]),
                ''
            );

            self::assertArrayNotHasKey('proxy', $context['http']);
            self::assertStringNotContainsString('Proxy-Authorization', $context['http']['header']);
            self::assertStringContainsString('Foo: Bar', $context['http']['header']);
        });
    }

    public function testOptionBypassedStreamContextOmitsProxyAuthorizationHeader(): void
    {
        $context = $this->buildContextWithProxy(
            new Request('GET', 'http://example.com', ['Proxy-Authorization' => 'Basic dXNlcm5hbWU6cGFzc3dvcmQ=']),
            ['http' => 'http://proxy.example.com:8125', 'no' => ['example.com']]
        );

        self::assertArrayNotHasKey('proxy', $context['http']);
        self::assertStringNotContainsString('Proxy-Authorization', $context['http']['header']);
    }

    public function testEnvironmentNoProxyStreamContextOmitsProxyAuthorizationHeader(): void
    {
        self::withProxyEnvironment([
            'http_proxy' => 'http://env.example.com:8125',
            'NO_PROXY' => 'example.com',
        ], function (): void {
            $context = $this->buildContextWithProxy(
                new Request('GET', 'http://example.com', ['Proxy-Authorization' => 'Basic dXNlcm5hbWU6cGFzc3dvcmQ=']),
                null
            );

            self::assertArrayNotHasKey('proxy', $context['http']);
            self::assertStringNotContainsString('Proxy-Authorization', $context['http']['header']);
        });
    }

    public function testRejectsProxyAuthorizationHeaderWhenStreamProxyIsSelected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Proxy-Authorization request headers are not supported through the stream handler; configure credentials in the proxy URI or use a cURL handler.');

        $this->buildContextWithProxy(
            new Request('GET', 'http://example.com', ['Proxy-Authorization' => 'Basic dXNlcm5hbWU6cGFzc3dvcmQ=']),
            'http://proxy.example.com:8125'
        );
    }

    public function testRejectsEmptyProxyAuthorizationHeaderWhenStreamProxyIsSelected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Proxy-Authorization request headers are not supported through the stream handler; configure credentials in the proxy URI or use a cURL handler.');

        $this->buildContextWithProxy(
            new Request('GET', 'http://example.com', ['Proxy-Authorization' => '']),
            'http://user:pass@proxy.example.com:8125'
        );
    }

    public static function unsupportedStreamProxySchemePrecedenceProvider(): array
    {
        return [
            ['socks5://proxy.example.com:1080', 'SOCKS proxies are not supported by the stream handler.'],
            ['https://proxy.example.com:3128', 'HTTPS proxies are not supported by the stream handler.'],
        ];
    }

    /**
     * @dataProvider unsupportedStreamProxySchemePrecedenceProvider
     */
    public function testUnsupportedStreamProxySchemeRejectionPrecedesProxyAuthorizationRejection(string $proxy, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $this->buildContextWithProxy(
            new Request('GET', 'http://example.com', ['Proxy-Authorization' => 'Basic dXNlcm5hbWU6cGFzc3dvcmQ=']),
            $proxy
        );
    }

    public function testDirectStreamRequestDoesNotSendProxyAuthorizationToOrigin(): void
    {
        self::withProxyEnvironment([], function (): void {
            $this->queueRes();
            $handler = new StreamHandler();
            $response = $handler(
                new Request('GET', Server::$url, ['Proxy-Authorization' => 'Basic dXNlcm5hbWU6cGFzc3dvcmQ=']),
                ['proxy' => '']
            )->wait();

            self::assertSame(200, $response->getStatusCode());
            self::assertFalse(Server::received()[0]->hasHeader('Proxy-Authorization'));
        });
    }

    public static function tunneledProxyAuthorizationLookalikeProvider(): array
    {
        return [
            'header value' => [['Cookie' => 'pref=proxy-authorization:1']],
            'header name' => [['X-Proxy-Authorization' => 'foo']],
        ];
    }

    /**
     * @dataProvider tunneledProxyAuthorizationLookalikeProvider
     */
    public function testTunneledStreamRequestDoesNotSendProxyUrlCredentialsToOrigin(array $headers): void
    {
        $this->skipIfTlsHttpServerIsUnavailable();
        [$address, $certificate, $process, $pipes] = $this->startTlsHttpServer('tunnel');

        try {
            $handler = new StreamHandler();
            $response = $handler(new Request('GET', 'https://example.com/', $headers), [
                RequestOptions::PROXY => 'http://user:pass@'.$address,
                RequestOptions::TIMEOUT => 10,
                RequestOptions::VERIFY => false,
            ])->wait();
            $received = \json_decode((string) $response->getBody(), true);

            $credentials = 'Proxy-Authorization: Basic '.\base64_encode('user:pass');
            self::assertStringContainsString($credentials, $received['connect']);
            self::assertStringStartsWith("GET / HTTP/1.1\r\n", $received['request']);
            self::assertStringContainsString(\key($headers).': '.\reset($headers), $received['request']);
            self::assertStringNotContainsString($credentials, $received['request']);
        } finally {
            $this->stopTlsHttpServer($process, $pipes, $certificate);
        }
    }

    public function testTunneledStreamRequestNegotiatesTls13(): void
    {
        if (@\stream_socket_client('tlsv1.3://127.0.0.1:0', $errno, $errstr, 0.0, 0) === false) {
            self::markTestSkipped('TLS 1.3 requires PHP built with TLS 1.3 support.');
        }
        $this->skipIfTlsHttpServerIsUnavailable();
        [$address, $certificate, $process, $pipes] = $this->startTlsHttpServer('tunnel');

        try {
            $handler = new StreamHandler();
            $response = $handler(new Request('GET', 'https://example.com/'), [
                RequestOptions::PROXY => 'http://'.$address,
                RequestOptions::STREAM => true,
                RequestOptions::TIMEOUT => 10,
                RequestOptions::VERIFY => false,
            ])->wait();

            self::assertSame('TLSv1.3', $response->getBody()->getMetadata('crypto')['protocol']);
        } finally {
            $this->stopTlsHttpServer($process, $pipes, $certificate);
        }
    }

    public function testVerifiesTunneledOriginAgainstItsHostName(): void
    {
        $this->skipIfTlsHttpServerIsUnavailable();
        [$address, $certificate, $process, $pipes] = $this->startTlsHttpServer('tunnel');

        try {
            // The certificate names 127.0.0.1 only.
            $this->expectException(TlsException::class);
            $this->expectExceptionMessage("did not match expected CN=`example.com'");

            (new StreamHandler())(new Request('GET', 'https://example.com/'), [
                RequestOptions::PROXY => 'http://'.$address,
                RequestOptions::TIMEOUT => 10,
                RequestOptions::VERIFY => $certificate,
            ])->wait();
        } finally {
            $this->stopTlsHttpServer($process, $pipes, $certificate);
        }
    }

    public function testVerifiesTlsProxyAgainstTheProxyHostName(): void
    {
        $this->skipIfTlsHttpServerIsUnavailable();
        [$address, $certificate, $process, $pipes] = $this->startTlsHttpServer();

        try {
            $handler = new StreamHandler();
            $response = $handler(new Request('GET', 'http://example.com/'), [
                RequestOptions::PROXY => 'tls://'.$address,
                RequestOptions::PROXY_TLS => ['verify' => $certificate],
                RequestOptions::TIMEOUT => 10,
            ])->wait();

            self::assertSame('ok', (string) $response->getBody());

            // The certificate names 127.0.0.1 only.
            $this->expectException(TlsException::class);
            $this->expectExceptionMessage("did not match expected CN=`localhost'");

            $handler(new Request('GET', 'http://example.com/'), [
                RequestOptions::PROXY => 'tls://'.\str_replace('127.0.0.1', 'localhost', $address),
                RequestOptions::PROXY_TLS => ['verify' => $certificate],
                RequestOptions::TIMEOUT => 10,
            ])->wait();
        } finally {
            $this->stopTlsHttpServer($process, $pipes, $certificate);
        }
    }

    public function testVerifiesTlsProxyAgainstTheProxyHostNameWithForceIpResolve(): void
    {
        $this->skipIfTlsHttpServerIsUnavailable();
        [$address, $certificate, $process, $pipes] = $this->startTlsHttpServer();
        $_SERVER['gethostbynamel'] = ['localhost.' => ['127.0.0.1']];

        try {
            // The certificate names 127.0.0.1 only, and PHP drops the root dot.
            $this->expectException(TlsException::class);
            $this->expectExceptionMessage("did not match expected CN=`localhost'");

            (new StreamHandler())(new Request('GET', 'http://example.invalid/'), [
                RequestOptions::PROXY => 'tls://'.\str_replace('127.0.0.1', 'localhost.', $address),
                RequestOptions::PROXY_TLS => ['verify' => $certificate],
                RequestOptions::FORCE_IP_RESOLVE => 'v4',
                RequestOptions::TIMEOUT => 10,
            ])->wait();
        } finally {
            unset($_SERVER['gethostbynamel']);
            $this->stopTlsHttpServer($process, $pipes, $certificate);
        }
    }

    /**
     * @dataProvider originVerifyProvider
     */
    public function testVerifiesTlsProxyWhateverVerifyIs(array $options): void
    {
        $this->skipIfTlsHttpServerIsUnavailable();
        [$address, $certificate, $process, $pipes] = $this->startTlsHttpServer();

        try {
            $this->expectException(TlsException::class);
            $this->expectExceptionMessage('certificate verify failed');

            (new StreamHandler())(new Request('GET', 'http://example.com/'), $options + [
                RequestOptions::PROXY => 'tls://'.$address,
                RequestOptions::TIMEOUT => 10,
                RequestOptions::VERIFY => $certificate,
            ])->wait();
        } finally {
            $this->stopTlsHttpServer($process, $pipes, $certificate);
        }
    }

    public static function originVerifyProvider(): iterable
    {
        yield 'disabled' => [[RequestOptions::VERIFY => false]];
        yield 'proxy certificate' => [[]];
    }

    /**
     * @dataProvider tlsProxyTransportProvider
     */
    public function testTlsOptionsDoNotConfigureTheConnectionToATlsProxy(string $transport, array $minimum): void
    {
        $this->skipIfTlsHttpServerIsUnavailable();
        [$address, $certificate, $process, $pipes] = $this->startTlsHttpServer();

        try {
            // The server refuses a client certificate that it does not trust.
            $response = (new StreamHandler())(new Request('GET', 'http://example.com/'), [
                RequestOptions::CERT => $certificate,
                RequestOptions::CRYPTO_METHOD => \STREAM_CRYPTO_METHOD_TLSv1_0_CLIENT,
                RequestOptions::CRYPTO_METHOD_MAX => \STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT,
                RequestOptions::PROXY => $transport.'://'.$address,
                RequestOptions::PROXY_TLS => ['verify' => $certificate],
                RequestOptions::SSL_KEY => $certificate,
                RequestOptions::STREAM => true,
                RequestOptions::STREAM_CONTEXT => ['ssl' => ['verify_depth' => 5]],
                RequestOptions::TIMEOUT => 10,
                RequestOptions::VERIFY => __DIR__,
            ])->wait();

            self::assertSame('ok', (string) $response->getBody());
            self::assertSame([
                'cafile' => $certificate,
                'capath' => \PATH_SEPARATOR,
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
            ] + $minimum + ['verify_depth' => 5], \stream_context_get_options($response->getBody()->detach())['ssl']);
        } finally {
            $this->stopTlsHttpServer($process, $pipes, $certificate);
        }
    }

    public static function tlsProxyTransportProvider(): iterable
    {
        yield 'ssl' => ['ssl', ['min_proto_version' => \STREAM_CRYPTO_PROTO_TLSv1_2]];
        yield 'tls' => ['tls', ['min_proto_version' => \STREAM_CRYPTO_PROTO_TLSv1_2]];
        yield 'transport that names its version' => ['tlsv1.2', []];
    }

    /**
     * @dataProvider repeatingTlsFailureProvider
     */
    public function testReportsTlsFailuresThatRepeatAsTlsException(?string $mode, array $options, string $message): void
    {
        $this->skipIfTlsHttpServerIsUnavailable();
        [$address, $certificate, $process, $pipes] = $this->startTlsHttpServer($mode);

        try {
            $handler = new StreamHandler();
            $request = new Request('GET', "https://$address/");
            $working = [RequestOptions::TIMEOUT => 10, RequestOptions::VERIFY => $certificate];

            $response = $handler($request, $working)->wait();
            self::assertSame('ok', (string) $response->getBody());

            $this->expectException(TlsException::class);
            $this->expectExceptionMessage($message);
            $handler($request, $options + $working)->wait();
        } finally {
            $this->stopTlsHttpServer($process, $pipes, $certificate);
        }
    }

    public static function repeatingTlsFailureProvider(): iterable
    {
        yield 'client certificate that is not one' => [null, [RequestOptions::CERT => __FILE__], 'Unable to set local cert chain file'];
        yield 'no common TLS version' => ['tls1.2', [RequestOptions::CRYPTO_METHOD => \STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT], 'alert protocol version'];
    }

    public function testProxyTlsLeavesVerifyAloneWithoutTlsProxy(): void
    {
        $res = $this->getSendResult(['proxy' => Server::$url, 'proxy_tls' => ['verify' => false]]);
        $opts = \stream_context_get_options($res->getBody()->detach());

        self::assertTrue($opts['ssl']['verify_peer']);
    }

    public function testValidatesProxyTls(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid proxy_tls request option: unknown key provided');

        $this->getSendResult(['proxy_tls' => ['cert' => __FILE__]]);
    }

    public static function proxiedUriCredentialsProvider(): array
    {
        return [
            'authorization header' => [['Authorization' => 'Bearer token'], 'user:pass', 'Bearer token'],
            'empty authorization header' => [['Authorization' => ''], 'user:pass', ''],
            'no authorization header' => [[], 'user:pass', 'Basic '.\base64_encode('user:pass')],
            'user only' => [[], 'user', 'Basic '.\base64_encode('user:')],
            'plus sign and percent-encoded colon' => [[], 'us+er:pa%3Ass', 'Basic '.\base64_encode('us+er:pa:ss')],
        ];
    }

    /**
     * @dataProvider proxiedUriCredentialsProvider
     */
    public function testProxiedStreamRequestSendsUriCredentialsOnlyWithoutAuthorizationHeader(array $headers, string $userInfo, string $authorization): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $response = $handler(new Request('GET', 'http://'.$userInfo.'@www.example.com/', $headers), [
            RequestOptions::PROXY => 'http://proxyuser:proxypass@127.0.0.1:'.Server::$port,
            RequestOptions::STREAM => true,
        ])->wait();

        self::assertSame('http://www.example.com/', $response->getBody()->getMetadata('uri'));
        self::assertSame([$authorization], Server::received()[0]->getHeader('Authorization'));
        // The test server keeps only the first one.
        self::assertSame(1, \substr_count(\stream_context_get_options($response->getBody()->detach())['http']['header'], "\r\nAuthorization:"));
    }

    public static function selectedStreamProxyAuthorizationProvider(): array
    {
        return [
            'non-empty' => ['Basic dXNlcm5hbWU6cGFzc3dvcmQ='],
            'empty' => [''],
        ];
    }

    /**
     * @dataProvider selectedStreamProxyAuthorizationProvider
     */
    public function testSelectedStreamProxyRejectsProxyAuthorizationBeforeStreamCreation(string $headerValue): void
    {
        Server::flush();

        $handler = new StreamHandler();

        try {
            $handler(
                new Request('GET', 'http://www.example.com', ['Proxy-Authorization' => $headerValue]),
                ['proxy' => Server::$url]
            )->wait();
            self::fail('Expected an InvalidArgumentException for the selected stream proxy.');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Proxy-Authorization request headers are not supported through the stream handler; configure credentials in the proxy URI or use a cURL handler.', $e->getMessage());
        }

        self::assertSame([], Server::received());
    }

    public function testContextTimeoutTakesTheIdleTimeoutWhenTheDeadlineIsHigher(): void
    {
        $res = $this->getSendResult(['stream' => true, 'timeout' => 200]);
        $opts = \stream_context_get_options($res->getBody()->detach());
        self::assertEquals(60, $opts['http']['timeout']);
    }

    public function testContextTimeoutTakesTheDeadlineWhenLowerThanTheIdleTimeout(): void
    {
        $res = $this->getSendResult(['stream' => true, 'timeout' => 0.5]);
        $opts = \stream_context_get_options($res->getBody()->detach());
        self::assertEquals(0.5, $opts['http']['timeout']);
    }

    public function testContextTimeoutTakesTheReadTimeoutWhenSet(): void
    {
        $res = $this->getSendResult(['stream' => true, 'read_timeout' => 200]);
        $opts = \stream_context_get_options($res->getBody()->detach());
        self::assertEquals(200, $opts['http']['timeout']);
    }

    public function testContextTimeoutIsDisabledWhenTheReadTimeoutIsZero(): void
    {
        $res = $this->getSendResult(['stream' => true, 'read_timeout' => 0]);
        $opts = \stream_context_get_options($res->getBody()->detach());
        self::assertEquals(\PHP_OS_FAMILY === 'Windows' ? -1 : 31536000, $opts['http']['timeout']);
    }

    public function testTriesTheNextAddressAfterARefusedOneWhenTheReadTimeoutIsZero(): void
    {
        if (\PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('PHP does not try the next address with the timeout used on Windows.');
        }

        // "localhost" usually resolves to ::1 first, where the server does not listen.
        $this->queueRes();
        $handler = new StreamHandler();
        $request = new Request('GET', \str_replace('127.0.0.1', 'localhost', Server::$url));
        $response = $handler($request, ['read_timeout' => 0])->wait();

        self::assertSame(200, $response->getStatusCode());
    }

    /**
     * @dataProvider invalidStreamTimeoutProvider
     *
     * @param mixed $value
     */
    public function testRejectsInvalidStreamTimeouts(string $option, $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($option.' must be 0 or greater than or equal to 0.001 seconds');
        $this->getSendResult([$option => $value]);
    }

    public static function invalidStreamTimeoutProvider(): array
    {
        return [
            ['timeout', 0.0001],
            ['timeout', -1],
            ['read_timeout', 0.0001],
            ['read_timeout', -1],
        ];
    }

    public function testVerifiesVerifyIsValidIfPath(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('SSL CA bundle not found: /does/not/exist');

        $this->getSendResult(['verify' => '/does/not/exist']);
    }

    public function testRedactsUrlUserInfoInMissingVerifyError(): void
    {
        $wrapper = new class {
            /** @var resource */
            public $context;

            public function url_stat(): bool
            {
                return false;
            }
        };
        \stream_wrapper_register('guzzle-test', \get_class($wrapper));

        try {
            $this->getSendResult(['verify' => 'guzzle-test://user:secret@example.com/does/not/exist']);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            self::assertSame('SSL CA bundle not found: guzzle-test://***@example.com/does/not/exist', $e->getMessage());
        } finally {
            \stream_wrapper_unregister('guzzle-test');
        }
    }

    public function testVerifyCanBeDisabled(): void
    {
        $handler = $this->getSendResult(['verify' => false]);
        self::assertInstanceOf(Response::class, $handler);
    }

    public function testVerifiesCertIfValidPath(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('SSL certificate not found: /does/not/exist');

        $this->getSendResult(['cert' => '/does/not/exist']);
    }

    public function testVerifiesSslKeyIfValidPath(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('SSL private key not found: /does/not/exist');

        $this->getSendResult(['ssl_key' => '/does/not/exist']);
    }

    public function testUsesSystemDefaultBundle(): void
    {
        $res = $this->getSendResult(['verify' => true]);
        $opts = \stream_context_get_options($res->getBody()->detach());
        self::assertArrayNotHasKey('cafile', $opts['ssl']);
    }

    public function testCanSetVerifyToFile(): void
    {
        $res = $this->getSendResult(['verify' => __FILE__]);
        $opts = \stream_context_get_options($res->getBody()->detach());
        self::assertSame(__FILE__, $opts['ssl']['cafile']);
        self::assertSame(\PATH_SEPARATOR, $opts['ssl']['capath']);
    }

    public function testCanSetVerifyToDir(): void
    {
        $res = $this->getSendResult(['verify' => __DIR__]);
        $opts = \stream_context_get_options($res->getBody()->detach());
        self::assertSame(__DIR__, $opts['ssl']['capath']);
        self::assertArrayNotHasKey('cafile', $opts['ssl']);
    }

    public function testVerifiesAgainstCaDirectory(): void
    {
        $this->skipIfTlsHttpServerIsUnavailable();
        [$address, $certificate, $process, $pipes] = $this->startTlsHttpServer();

        // OpenSSL finds a CA in a directory by the hash of its subject name.
        $directory = $certificate.'.d';
        $hashed = $directory.'/'.\openssl_x509_parse((string) \file_get_contents($certificate))['hash'].'.0';

        try {
            \mkdir($directory);
            \copy($certificate, $hashed);

            $handler = new StreamHandler();
            $request = new Request('GET', "https://$address/");

            $response = $handler($request, ['verify' => $directory, 'timeout' => 10])->wait();
            self::assertSame('ok', (string) $response->getBody());

            $this->expectException(TlsException::class);
            $this->expectExceptionMessage('certificate verify failed');
            $handler($request, ['verify' => __DIR__, 'timeout' => 10])->wait();
        } finally {
            @\unlink($hashed);
            @\rmdir($directory);
            $this->stopTlsHttpServer($process, $pipes, $certificate);
        }
    }

    public function testEnsuresVerifyOptionIsValid(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid verify request option');

        $this->getSendResult(['verify' => 10]);
    }

    public function testEnsuresCryptoMethodOptionIsValid(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid crypto_method request option: unknown version provided');

        $this->getSendResult(['crypto_method' => 123]);
    }

    public function testDefaultsHttpsToTls12Minimum(): void
    {
        $context = $this->applyDefaultTlsMinimum('https://example.com', ['ssl' => []]);

        self::assertSame(\STREAM_CRYPTO_PROTO_TLSv1_2, $context['ssl']['min_proto_version']);
    }

    public function testDoesNotDefaultTlsMinimumForHttp(): void
    {
        $context = $this->applyDefaultTlsMinimum('http://example.com', ['ssl' => []]);

        self::assertArrayNotHasKey('min_proto_version', $context['ssl']);
    }

    public function testDoesNotDefaultTlsMinimumWhenTlsContextExists(): void
    {
        $context = $this->applyDefaultTlsMinimum('https://example.com', [
            'ssl' => ['crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_0_CLIENT],
        ]);

        self::assertArrayNotHasKey('min_proto_version', $context['ssl']);
    }

    public function testSetsCryptoMethodTls10(): void
    {
        $res = $this->getSendResult(['crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_0_CLIENT]);
        $opts = \stream_context_get_options($res->getBody()->detach());
        self::assertSame(\STREAM_CRYPTO_PROTO_TLSv1_0, $opts['ssl']['min_proto_version']);
    }

    public function testSetsCryptoMethodTls11(): void
    {
        $res = $this->getSendResult(['crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT]);
        $opts = \stream_context_get_options($res->getBody()->detach());
        self::assertSame(\STREAM_CRYPTO_PROTO_TLSv1_1, $opts['ssl']['min_proto_version']);
    }

    public function testSetsCryptoMethodTls12(): void
    {
        $res = $this->getSendResult(['crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT]);
        $opts = \stream_context_get_options($res->getBody()->detach());
        self::assertSame(\STREAM_CRYPTO_PROTO_TLSv1_2, $opts['ssl']['min_proto_version']);
    }

    public function testSetsCryptoMethodTls13(): void
    {
        $res = $this->getSendResult(['crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT]);
        $opts = \stream_context_get_options($res->getBody()->detach());
        self::assertSame(\STREAM_CRYPTO_PROTO_TLSv1_3, $opts['ssl']['min_proto_version']);
    }

    public function testSetsHttpsCryptoMethodTls13(): void
    {
        if (@\stream_socket_client('tlsv1.3://127.0.0.1:0', $errno, $errstr, 0.0, 0) === false) {
            self::markTestSkipped('TLS 1.3 requires PHP built with TLS 1.3 support.');
        }

        $context = $this->buildHttpsTlsContext('https://example.com', [
            'crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ]);

        self::assertSame(\STREAM_CRYPTO_PROTO_TLSv1_3, $context['ssl']['min_proto_version']);
    }

    public function testStreamSupportsTls13WithDisabledFunctions(): void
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

    public function testRejectsHttpsCryptoMethodTls13WhenTls13Unavailable(): void
    {
        $previous = self::setStreamSupportsTls13(false);

        try {
            $this->buildHttpsTlsContext('https://example.com', [
                'crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            ]);
            self::fail('Expected a RequestException for unsupported TLS 1.3.');
        } catch (RequestException $e) {
            self::assertSame('Invalid crypto_method request option: TLS 1.3 not supported by your version of PHP', $e->getMessage());
        } finally {
            self::setStreamSupportsTls13($previous);
        }
    }

    /**
     * @dataProvider cryptoMethodWithoutTls13Provider
     */
    public function testAllowsCryptoMethodWhenTls13Unavailable(string $uri, int $cryptoMethod, int $expected): void
    {
        $previous = self::setStreamSupportsTls13(false);

        try {
            $context = $this->buildHttpsTlsContext($uri, ['crypto_method' => $cryptoMethod]);
        } finally {
            self::setStreamSupportsTls13($previous);
        }

        self::assertSame($expected, $context['ssl']['min_proto_version']);
    }

    public static function cryptoMethodWithoutTls13Provider(): iterable
    {
        yield 'TLS 1.3 for HTTP' => ['http://example.com', \STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT, \STREAM_CRYPTO_PROTO_TLSv1_3];
        yield 'TLS 1.2 for HTTPS' => ['https://example.com', \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT, \STREAM_CRYPTO_PROTO_TLSv1_2];
    }

    public function testSetsCryptoMethodMaxTls12(): void
    {
        $res = $this->getSendResult([
            'crypto_method_max' => \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
        ]);

        $opts = \stream_context_get_options($res->getBody()->detach());

        self::assertSame(\STREAM_CRYPTO_PROTO_TLSv1_2, $opts['ssl']['max_proto_version']);
    }

    public function testSetsCryptoMethodMaxTls13(): void
    {
        $res = $this->getSendResult([
            'crypto_method_max' => \STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ]);

        $opts = \stream_context_get_options($res->getBody()->detach());

        self::assertSame(\STREAM_CRYPTO_PROTO_TLSv1_3, $opts['ssl']['max_proto_version']);
    }

    public function testSetsCryptoMethodRangeTls10ToTls11(): void
    {
        $res = $this->getSendResult([
            'crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_0_CLIENT,
            'crypto_method_max' => \STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT,
        ]);

        $opts = \stream_context_get_options($res->getBody()->detach());

        self::assertSame(\STREAM_CRYPTO_PROTO_TLSv1_0, $opts['ssl']['min_proto_version']);
        self::assertSame(\STREAM_CRYPTO_PROTO_TLSv1_1, $opts['ssl']['max_proto_version']);
    }

    public function testRejectsInvertedCryptoMethodRange(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('crypto_method_max');

        $this->getSendResult([
            'crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
            'crypto_method_max' => \STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT,
        ]);
    }

    public function testCryptoMethodMaxTls12KeepsDefaultHttpsTls12Minimum(): void
    {
        $context = $this->applyDefaultTlsMinimum('https://example.com', [
            'ssl' => ['max_proto_version' => \STREAM_CRYPTO_PROTO_TLSv1_2],
        ]);

        self::assertSame(\STREAM_CRYPTO_PROTO_TLSv1_2, $context['ssl']['min_proto_version']);
        self::assertSame(\STREAM_CRYPTO_PROTO_TLSv1_2, $context['ssl']['max_proto_version']);
    }

    public function testHttpsCryptoMethodMaxTls12RequestOptionKeepsDefaultMinimum(): void
    {
        $context = $this->buildHttpsTlsContext('https://example.com', [
            'crypto_method_max' => \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
        ]);

        self::assertSame(\STREAM_CRYPTO_PROTO_TLSv1_2, $context['ssl']['min_proto_version']);
        self::assertSame(\STREAM_CRYPTO_PROTO_TLSv1_2, $context['ssl']['max_proto_version']);
    }

    public function testRejectsHttpsCryptoMethodMaxBelowDefaultMinimum(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('crypto_method_max');

        $this->assertTlsVersionRangeForOptions('https://example.com', [
            'crypto_method_max' => \STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT,
        ]);
    }

    public function testAllowsTls13ForProxiedHttps(): void
    {
        $context = $this->applyProxyTlsMaximum('https://example.com', [
            'http' => ['proxy' => 'tcp://127.0.0.1:8125'],
            'ssl' => ['min_proto_version' => \STREAM_CRYPTO_PROTO_TLSv1_2],
        ]);

        self::assertSame(\STREAM_CRYPTO_PROTO_TLSv1_2, $context['ssl']['min_proto_version']);
        self::assertSame(\STREAM_CRYPTO_PROTO_TLSv1_3, $context['ssl']['max_proto_version']);
    }

    public function testDoesNotSetTlsMaximumForDirectHttps(): void
    {
        $context = $this->applyProxyTlsMaximum('https://example.com', ['http' => [], 'ssl' => []]);

        self::assertArrayNotHasKey('max_proto_version', $context['ssl']);
    }

    public function testDoesNotSetTlsMaximumForProxiedHttp(): void
    {
        $context = $this->applyProxyTlsMaximum('http://example.com', [
            'http' => ['proxy' => 'tcp://127.0.0.1:8125'],
            'ssl' => [],
        ]);

        self::assertArrayNotHasKey('max_proto_version', $context['ssl']);
    }

    public function testDoesNotSetTlsMaximumForTlsProxy(): void
    {
        $context = $this->applyProxyTlsMaximum('https://example.com', [
            'http' => ['proxy' => 'tlsv1.2://127.0.0.1:8125'],
            'ssl' => [],
        ]);

        self::assertArrayNotHasKey('max_proto_version', $context['ssl']);
    }

    public function testDoesNotSetTlsMaximumWhenTlsContextExists(): void
    {
        $context = $this->applyProxyTlsMaximum('https://example.com', [
            'http' => ['proxy' => 'tcp://127.0.0.1:8125'],
            'ssl' => ['crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT],
        ]);

        self::assertArrayNotHasKey('max_proto_version', $context['ssl']);
    }

    public function testKeepsCryptoMethodMaxForProxiedHttps(): void
    {
        $context = $this->applyProxyTlsMaximum('https://example.com', [
            'http' => ['proxy' => 'tcp://127.0.0.1:8125'],
            'ssl' => ['max_proto_version' => \STREAM_CRYPTO_PROTO_TLSv1_2],
        ]);

        self::assertSame(\STREAM_CRYPTO_PROTO_TLSv1_2, $context['ssl']['max_proto_version']);
    }

    public function testRejectsCryptoGroupsForHttpsRequests(): void
    {
        $options = ['crypto_groups' => ['X25519MLKEM768']];

        // Without TLS there are no groups to restrict.
        self::assertSame(200, $this->getSendResult($options)->getStatusCode());

        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('Invalid crypto_groups request option: TLS groups not supported by the stream handler');

        (new StreamHandler())(new Request('GET', 'https://example.com'), $options)->wait();
    }

    public function testCryptoGroupsDoNotRestrictTheConnectionToAProxy(): void
    {
        $this->skipIfTlsHttpServerIsUnavailable();
        [$address, $certificate, $process, $pipes] = $this->startTlsHttpServer();

        try {
            $response = (new StreamHandler())(new Request('GET', 'http://example.com/'), [
                'crypto_groups' => ['X25519MLKEM768'],
                'proxy' => "tls://$address",
                'proxy_tls' => ['verify' => false],
                'timeout' => 10,
            ])->wait();

            self::assertSame('ok', (string) $response->getBody());
        } finally {
            $this->stopTlsHttpServer($process, $pipes, $certificate);
        }
    }

    public static function invalidCryptoGroupsProvider(): array
    {
        return [
            'unknown group' => [
                ['crypto_groups' => ['?X25519MLKEM768']],
                'Invalid crypto_groups request option: unknown group provided',
            ],
            'maximum below TLS 1.3' => [
                ['crypto_groups' => ['X25519MLKEM768'], 'crypto_method_max' => \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT],
                'Invalid crypto_method_max request option: crypto_groups requires TLS 1.3',
            ],
        ];
    }

    /**
     * @dataProvider invalidCryptoGroupsProvider
     */
    public function testValidatesCryptoGroups(array $options, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $this->getSendResult($options);
    }

    /**
     * @dataProvider conflictingStreamContextProvider
     *
     * @param mixed $value
     */
    public function testRejectsConflictingStreamContextOptions(string $wrapper, string $option, $value, ?string $replacement): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('stream_context.'.$wrapper.'.'.$option);
        $this->expectExceptionMessage('conflicts with Guzzle-managed');
        if ($replacement !== null) {
            $this->expectExceptionMessage($replacement);
        }

        $this->getSendResult([
            'stream_context' => [
                $wrapper => [$option => $value],
            ],
        ]);
    }

    public static function conflictingStreamContextProvider(): iterable
    {
        yield 'http auto decode enabled' => ['http', 'auto_decode', true, 'response framing'];
        yield 'http auto decode disabled' => ['http', 'auto_decode', false, 'response framing'];
        yield 'http content' => ['http', 'content', 'body', 'request body'];
        yield 'http follow location' => ['http', 'follow_location', 1, 'allow_redirects'];
        yield 'http header' => ['http', 'header', 'X-Test: 1', 'request headers'];
        yield 'http max redirects' => ['http', 'max_redirects', 5, 'allow_redirects'];
        yield 'http method' => ['http', 'method', 'POST', 'request method'];
        yield 'http protocol version' => ['http', 'protocol_version', '1.0', 'request protocol version'];
        yield 'http proxy' => ['http', 'proxy', 'tcp://proxy.example.com:8125', 'proxy'];
        yield 'http timeout' => ['http', 'timeout', 1, 'timeout'];
        yield 'ssl allow self signed' => ['ssl', 'allow_self_signed', true, 'verify'];
        yield 'ssl cafile' => ['ssl', 'cafile', __FILE__, 'verify'];
        yield 'ssl capath' => ['ssl', 'capath', __DIR__, 'verify'];
        yield 'ssl crypto method' => ['ssl', 'crypto_method', \STREAM_CRYPTO_METHOD_TLSv1_0_CLIENT, 'crypto_method'];
        yield 'ssl local cert' => ['ssl', 'local_cert', __FILE__, 'cert'];
        yield 'ssl local pk' => ['ssl', 'local_pk', __FILE__, 'ssl_key'];
        yield 'ssl max protocol version' => ['ssl', 'max_proto_version', \STREAM_CRYPTO_PROTO_TLSv1_2, 'crypto_method_max'];
        yield 'ssl min protocol version' => ['ssl', 'min_proto_version', \STREAM_CRYPTO_PROTO_TLSv1_0, 'crypto_method'];
        yield 'ssl passphrase' => ['ssl', 'passphrase', 'secret', 'cert'];
        yield 'ssl peer name' => ['ssl', 'peer_name', 'example.com', 'request URI or the "proxy" request option'];
        yield 'ssl verify peer' => ['ssl', 'verify_peer', false, 'verify'];
        yield 'ssl verify peer name' => ['ssl', 'verify_peer_name', false, 'verify'];
        yield 'stream error handler' => ['stream', 'error_handler', 'callback', 'stream error handling'];
        yield 'stream error mode' => ['stream', 'error_mode', 'error', 'stream error handling'];
        yield 'stream error store' => ['stream', 'error_store', 'none', 'stream error handling'];
    }

    public function testCanSetPasswordWhenSettingCert(): void
    {
        $path = __FILE__;
        $res = $this->getSendResult(['cert' => [$path, 'foo']]);
        $opts = \stream_context_get_options($res->getBody()->detach());
        self::assertSame($path, $opts['ssl']['local_cert']);
        self::assertSame('foo', $opts['ssl']['passphrase']);
    }

    public function testCanSetCertWithArrayPathOnly(): void
    {
        $path = __FILE__;
        $res = $this->getSendResult(['cert' => [$path]]);
        $opts = \stream_context_get_options($res->getBody()->detach());

        self::assertSame($path, $opts['ssl']['local_cert']);
        self::assertArrayNotHasKey('passphrase', $opts['ssl']);
    }

    public function testCanSetCertTypeToPem(): void
    {
        $response = $this->getSendResult(['cert_type' => 'pem']);

        self::assertSame(200, $response->getStatusCode());
    }

    public function testRejectsNonPemCertType(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The stream handler only supports "PEM" for the cert_type request option.');

        $this->getSendResult(['cert_type' => 'DER']);
    }

    public function testCanSetSslKey(): void
    {
        $path = __FILE__;
        $res = $this->getSendResult(['ssl_key' => $path]);
        $opts = \stream_context_get_options($res->getBody()->detach());
        self::assertSame($path, $opts['ssl']['local_pk']);
    }

    public function testCanSetPasswordWhenSettingSslKey(): void
    {
        $path = __FILE__;
        $res = $this->getSendResult(['ssl_key' => [$path, 'foo']]);
        $opts = \stream_context_get_options($res->getBody()->detach());
        self::assertSame($path, $opts['ssl']['local_pk']);
        self::assertSame('foo', $opts['ssl']['passphrase']);
    }

    public function testCanSetCertAndSslKeyWithSamePassword(): void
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

    public function testRejectsCertAndSslKeyWithDifferentPasswords(): void
    {
        $path = __FILE__;

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot use different passphrases for cert and ssl_key with the stream handler');

        $this->getSendResult([
            'cert' => [$path, 'foo'],
            'ssl_key' => [$path, 'bar'],
        ]);
    }

    public function testCanSetSslKeyWithArrayPathOnly(): void
    {
        $path = __FILE__;
        $res = $this->getSendResult(['ssl_key' => [$path]]);
        $opts = \stream_context_get_options($res->getBody()->detach());

        self::assertSame($path, $opts['ssl']['local_pk']);
        self::assertArrayNotHasKey('passphrase', $opts['ssl']);
    }

    public function testCanSetSslKeyTypeToPem(): void
    {
        $response = $this->getSendResult(['ssl_key_type' => 'pem']);

        self::assertSame(200, $response->getStatusCode());
    }

    public function testRejectsNonPemSslKeyType(): void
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
    public function testEnsuresCertOptionShapeIsValid($cert): void
    {
        $handler = new StreamHandler();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid cert request option');
        $handler(new Request('GET', 'http://example.com'), ['cert' => $cert])->wait();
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
    public function testEnsuresSslKeyOptionShapeIsValid($sslKey): void
    {
        $handler = new StreamHandler();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid ssl_key request option');
        $handler(new Request('GET', 'http://example.com'), ['ssl_key' => $sslKey])->wait();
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

    public function testDebugAttributeWritesToStream(): void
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

    public function testDebugAttributeIgnoresEmptyValue(): void
    {
        $res = $this->getSendResult(['debug' => 0]);
        $params = \stream_context_get_params($res->getBody()->detach());
        self::assertArrayNotHasKey('notification', $params);
    }

    public function testDebugAttributeWritesStreamInfoToBuffer(): void
    {
        $called = false;
        $this->queueRes();
        $buffer = \fopen('php://temp', 'r+');
        $this->getSendResult([
            'progress' => static function () use (&$called): void {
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

    public function testDebugAttributeRedactsRequestUriCredentials(): void
    {
        $this->queueRes();
        $f = \fopen('php://temp', 'w+');
        $handler = new StreamHandler();
        $request = new Request('GET', (new Psr7\Uri(Server::$url.'?foo=bar'))->withUserInfo('user', 'secret'));
        $handler($request, ['debug' => $f])->wait();
        \fseek($f, 0);
        $contents = \stream_get_contents($f);
        self::assertStringContainsString('<GET http://***@127.0.0.1:8126/?foo=bar> [CONNECT]', $contents);
        self::assertStringNotContainsString('secret', $contents);
    }

    public function testEmitsProgressInformation(): void
    {
        $called = [];
        $this->queueRes();
        $this->getSendResult([
            'progress' => static function (...$args) use (&$called): void {
                $called[] = $args;
            },
        ]);
        self::assertNotEmpty($called);
        self::assertEquals(8, $called[0][0]);
        self::assertEquals(0, $called[0][1]);
    }

    public function testEmitsIntegerProgressInformation(): void
    {
        $called = [];
        $this->queueRes();
        $this->getSendResult([
            'progress' => static function (int $downloadTotal, int $downloadedBytes, int $uploadTotal, int $uploadedBytes) use (&$called): void {
                $called[] = [$downloadTotal, $downloadedBytes, $uploadTotal, $uploadedBytes];
            },
        ]);
        self::assertNotEmpty($called);
        self::assertSame(8, $called[0][0]);
        self::assertSame(0, $called[0][1]);
        self::assertSame(0, $called[0][2]);
        self::assertSame(0, $called[0][3]);
    }

    public function testProgressReturnValueDoesNotAbortTransfer(): void
    {
        $this->queueRes();

        $response = $this->getSendResult([
            'progress' => static function (): bool {
                return true;
            },
        ]);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('hi there', (string) $response->getBody());
    }

    /**
     * @dataProvider progressExceptionProvider
     */
    public function testProgressExceptionRejectsWithRequestException(\Exception $previous): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $gotStats = null;

        try {
            $handler($request, [
                'progress' => static function () use ($previous): void {
                    throw $previous;
                },
                'on_stats' => static function (TransferStats $stats) use (&$gotStats): void {
                    $gotStats = $stats;
                },
            ])->wait();
            self::fail('Expected RequestException');
        } catch (RequestException $e) {
            self::assertSame('An error was encountered during the progress event', $e->getMessage());
            self::assertSame($previous, $e->getPrevious());
            self::assertSame($request, $e->getRequest());
            self::assertNotInstanceOf(ResponseException::class, $e);
            self::assertInstanceOf(TransferStats::class, $gotStats);
            self::assertSame($e, $gotStats->getHandlerErrorData());
        }
    }

    /**
     * @dataProvider progressExceptionProvider
     */
    public function testProgressExceptionRejectsWithResponseExceptionAfterHeaders(\Exception $previous): void
    {
        Server::flush();
        Server::enqueue([
            new Response(200, [], \str_repeat('a', 65536)),
        ]);
        $handler = new StreamHandler();
        $headersReceived = false;
        $gotStats = null;

        try {
            $handler(new Request('GET', Server::$url), [
                'on_headers' => static function () use (&$headersReceived): void {
                    $headersReceived = true;
                },
                'progress' => static function () use (&$headersReceived, $previous): void {
                    if ($headersReceived) {
                        throw $previous;
                    }
                },
                'on_stats' => static function (TransferStats $stats) use (&$gotStats): void {
                    $gotStats = $stats;
                },
            ])->wait();
            self::fail('Expected ResponseException');
        } catch (ResponseException $e) {
            self::assertSame('An error was encountered during the progress event', $e->getMessage());
            self::assertSame($previous, $e->getPrevious());
            self::assertSame(200, $e->getResponse()->getStatusCode());
            self::assertNotInstanceOf(ResponseTransferException::class, $e);
            self::assertInstanceOf(TransferStats::class, $gotStats);
            self::assertSame($e, $gotStats->getHandlerErrorData());
        }
    }

    public static function progressExceptionProvider(): iterable
    {
        yield 'exception' => [new \RuntimeException('progress failed')];
        yield 'invalid argument' => [new \InvalidArgumentException('progress failed')];
        yield 'transfer exception' => [new ConnectException('progress failed', new Request('GET', 'http://nested.example'))];
    }

    public function testProgressErrorPropagates(): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $previous = new \Error('progress bug');
        $stats = null;

        try {
            $handler(new Request('GET', Server::$url), [
                'progress' => static function () use ($previous): void {
                    throw $previous;
                },
                'on_stats' => static function (TransferStats $transferStats) use (&$stats): void {
                    $stats = $transferStats;
                },
            ])->wait();
            self::fail('Expected Error');
        } catch (\Error $e) {
            self::assertSame($previous, $e);
        }

        self::assertInstanceOf(TransferStats::class, $stats);
        self::assertSame($previous, $stats->getHandlerErrorData());
    }

    public function testProgressExceptionRejectsStreamedRequest(): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $previous = new \RuntimeException('progress failed');

        try {
            $handler(new Request('GET', Server::$url), [
                'stream' => true,
                'progress' => static function () use ($previous): void {
                    throw $previous;
                },
            ])->wait();
            self::fail('Expected RequestException');
        } catch (RequestException $e) {
            self::assertSame('An error was encountered during the progress event', $e->getMessage());
            self::assertSame($previous, $e->getPrevious());
        }
    }

    public function testProgressExceptionFailsStreamedBodyRead(): void
    {
        Server::flush();
        Server::enqueue([
            new Response(200, [], \str_repeat('a', 65536)),
        ]);
        $handler = new StreamHandler();
        $thrown = new \RuntimeException('progress failed');
        $headersReceived = false;

        $response = $handler(new Request('GET', Server::$url), [
            'stream' => true,
            'on_headers' => static function () use (&$headersReceived): void {
                $headersReceived = true;
            },
            'progress' => static function () use (&$headersReceived, $thrown): void {
                if ($headersReceived) {
                    throw $thrown;
                }
            },
        ])->wait();

        try {
            Psr7\Utils::copyToString($response->getBody());
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            self::assertSame('Unable to read from stream', $e->getMessage());
            self::assertSame($thrown, $e->getPrevious());
        }
    }

    public function testDoesNotCaptureUnrelatedErrorsWhileSuspendedInProgressCallback(): void
    {
        if (\PHP_VERSION_ID < 80100) {
            self::markTestSkipped('Fibers are unavailable.');
        }

        $this->queueRes();
        $handler = new StreamHandler();
        $fiber = new \Fiber(static function () use ($handler): void {
            $suspended = false;
            $handler(new Request('GET', Server::$url), [
                'progress' => static function () use (&$suspended): void {
                    if (!$suspended) {
                        $suspended = true;
                        \Fiber::suspend();
                    }
                },
            ])->wait();
        });
        $errors = [];
        \set_error_handler(static function (int $level, string $message) use (&$errors): bool {
            $errors[] = $message;

            return true;
        });

        try {
            $fiber->start();
            self::assertTrue($fiber->isSuspended());

            \trigger_error('Unrelated warning', \E_USER_WARNING);

            $fiber->resume();
        } finally {
            \restore_error_handler();
        }

        self::assertSame(['Unrelated warning'], $errors);
    }

    public function testProgressOverflowValueThrows(): void
    {
        $this->expectException(\OverflowException::class);
        $this->expectExceptionMessage('Progress byte count exceeds the maximum integer size supported on this platform');

        TransferByteCounter::progressValueToInt(\INF);
    }

    public function testEmitsProgressInformationAndDebugInformation(): void
    {
        $called = [];
        $this->queueRes();
        $buffer = \fopen('php://memory', 'w+');
        $this->getSendResult([
            'debug' => $buffer,
            'progress' => static function (...$args) use (&$called): void {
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

    public function testPerformsShallowMergeOfCustomContextOptions(): void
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

    public function testExcludesUriFragmentFromFullRequestUri(): void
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

    public function testRejectsUnsupportedStreamContextOptions(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('stream_context.http.unknown_option');
        $this->expectExceptionMessage('stream_context.http.ignore_errors');
        $this->expectExceptionMessage('stream_context.ssl.SNI_server_name');
        $this->expectExceptionMessage('stream_context.custom.foo');
        $this->expectExceptionMessage('stream_context.cus\\x00tom.f\\xFFoo');

        $this->getSendResult([
            'stream_context' => [
                'http' => [
                    'ignore_errors' => true,
                    'unknown_option' => true,
                ],
                'ssl' => [
                    'SNI_server_name' => 'example.com',
                ],
                'custom' => [
                    'foo' => true,
                ],
                "cus\x00tom" => [
                    "f\xFFoo" => true,
                ],
            ],
        ]);
    }

    public function testEnsuresThatStreamContextIsAnArray(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('stream_context must be an array');

        $this->getSendResult(['stream_context' => 'foo']);
    }

    public function testDoesNotAddContentTypeByDefault(): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $request = new Request('PUT', Server::$url, ['Content-Length' => '3'], 'foo');
        $handler($request, []);
        $req = Server::received()[0];
        self::assertEquals('', $req->getHeaderLine('Content-Type'));
        self::assertEquals(3, $req->getHeaderLine('Content-Length'));
    }

    public function testAddsContentLengthByDefault(): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $request = new Request('PUT', Server::$url, [], 'foo');
        $handler($request, []);
        $req = Server::received()[0];
        self::assertEquals(3, $req->getHeaderLine('Content-Length'));
    }

    public function testFinalizesProvisionalChunkedBodyWithExactContentLength(): void
    {
        $this->queueRes();
        $body = FnStream::decorate(Psr7\Utils::streamFor('foo'), [
            'getSize' => static function (): ?int {
                return null;
            },
        ]);
        $handler = new StreamHandler();

        $handler(new Request('PUT', Server::$url, ['Transfer-Encoding' => 'chunked'], $body), [])->wait();

        $request = Server::received()[0];
        self::assertSame('3', $request->getHeaderLine('Content-Length'));
        self::assertFalse($request->hasHeader('Transfer-Encoding'));
        self::assertSame('foo', (string) $request->getBody());
    }

    public function testSendsOnlyExplicitContentLengthFromUnknownBody(): void
    {
        $this->queueRes();
        $source = Psr7\Utils::streamFor('abcdef');
        $body = FnStream::decorate($source, [
            'getSize' => static function (): ?int {
                return null;
            },
        ]);
        $handler = new StreamHandler();

        $handler(new Request('PUT', Server::$url, ['Content-Length' => '3'], $body), [])->wait();

        $request = Server::received()[0];
        self::assertSame('3', $request->getHeaderLine('Content-Length'));
        self::assertSame('abc', (string) $request->getBody());
        self::assertSame('def', $source->getContents());
    }

    public function testSendsRequestBodyFromPipe(): void
    {
        $this->queueRes();
        $body = Psr7\Utils::streamFor(\popen('echo foo', 'r'));
        $handler = new StreamHandler();

        $handler(new Request('PUT', Server::$url, [], $body), [])->wait();

        self::assertSame('foo', \rtrim((string) Server::received()[0]->getBody(), "\r\n"));
    }

    public function testSendsRequestBodyFromSocket(): void
    {
        $this->queueRes();
        $domain = \PHP_OS_FAMILY === 'Windows' ? \STREAM_PF_INET : \STREAM_PF_UNIX;
        [$socket, $peer] = \stream_socket_pair($domain, \STREAM_SOCK_STREAM, 0);
        \fwrite($peer, 'foo');
        \fclose($peer);
        $handler = new StreamHandler();

        $handler(new Request('PUT', Server::$url, [], Psr7\Utils::streamFor($socket)), [])->wait();

        self::assertSame('foo', (string) Server::received()[0]->getBody());
    }

    public function testRejectsShortUnknownBodyBeforeOpeningStreamTransport(): void
    {
        Server::flush();
        $body = FnStream::decorate(Psr7\Utils::streamFor('ab'), [
            'getSize' => static function (): ?int {
                return null;
            },
        ]);
        $handler = new StreamHandler();

        try {
            $handler(new Request('PUT', Server::$url, ['Content-Length' => '3'], $body), [])->wait();
            self::fail('Expected RequestException');
        } catch (RequestException $e) {
            self::assertSame('Request body ended before the declared Content-Length was reached', $e->getMessage());
        }

        self::assertSame([], Server::received());
    }

    public function testRejectsMismatchedHeadRequestBodyBeforeOpeningStreamTransport(): void
    {
        Server::flush();
        $handler = new StreamHandler();
        $request = new Request('HEAD', Server::$url, ['Content-Length' => '1'], 'abc');

        try {
            $handler($request, [])->wait();
            self::fail('Expected RequestException');
        } catch (RequestException $e) {
            self::assertEquals($request, $e->getRequest());
            self::assertSame('Content-Length does not match the request body size', $e->getMessage());
        }

        self::assertSame([], Server::received());
    }

    public function testRejectsUnknownHttp10BodyWithoutOpeningStreamTransport(): void
    {
        Server::flush();
        $body = FnStream::decorate(Psr7\Utils::streamFor('abc'), [
            'getSize' => static function (): ?int {
                return null;
            },
        ]);
        $handler = new StreamHandler();

        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('An unknown-size HTTP/1.0 request body requires Content-Length');

        try {
            $handler(new Request('PUT', Server::$url, [], $body, '1.0'), [])->wait();
        } finally {
            self::assertSame([], Server::received());
        }
    }

    public function testAddsContentLengthForPUTEvenWhenEmpty(): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $request = new Request('PUT', Server::$url, [], '');
        $handler($request, []);
        $req = Server::received()[0];
        self::assertEquals(0, $req->getHeaderLine('Content-Length'));
    }

    public function testAddsContentLengthForPOSTEvenWhenEmpty(): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $request = new Request('POST', Server::$url, [], '');
        $handler($request, []);
        $req = Server::received()[0];
        self::assertEquals(0, $req->getHeaderLine('Content-Length'));
    }

    public function testDontAddContentLengthForGETEvenWhenEmpty(): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url, [], '');
        $handler($request, []);
        $req = Server::received()[0];
        self::assertSame('', $req->getHeaderLine('Content-Length'));
    }

    public function testSupports100Continue(): void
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
        self::assertFalse(Server::received()[0]->hasHeader('Expect'));
    }

    public function testDoesSleep(): void
    {
        $response = new Response(200);
        Server::enqueue([$response]);
        $a = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $s = Clock::now();
        $a($request, ['delay' => 0.1])->wait();
        self::assertGreaterThan(0.0001, Clock::now() - $s);
    }

    public function testEnsuresOnHeadersIsCallable(): void
    {
        $req = new Request('GET', Server::$url);
        $handler = new StreamHandler();

        $this->expectException(\InvalidArgumentException::class);
        $handler($req, ['on_headers' => 'error!'])->wait();
    }

    public function testEnsuresProgressIsCallable(): void
    {
        $req = new Request('GET', 'http://example.com');
        $handler = new StreamHandler();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('progress client option must be callable');
        $handler($req, ['progress' => 'error!'])->wait();
    }

    public function testRejectsPromiseWhenOnHeadersFails(): void
    {
        Server::flush();
        Server::enqueue([
            new Response(200, ['X-Foo' => 'bar'], 'abc 123'),
        ]);
        $req = new Request('GET', Server::$url);
        $handler = new StreamHandler();
        $promise = $handler($req, [
            'on_headers' => static function (): void {
                throw new \Exception('test');
            },
        ]);

        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('An error was encountered during the on_headers event');
        $promise->wait();
    }

    public function testOnHeadersErrorPropagates(): void
    {
        Server::flush();
        Server::enqueue([
            new Response(200, ['X-Foo' => 'bar'], 'abc 123'),
        ]);
        $req = new Request('GET', Server::$url);
        $previous = new \Error('test');
        $stats = null;
        $handler = new StreamHandler();
        $promise = $handler($req, [
            'on_headers' => static function () use ($previous): void {
                throw $previous;
            },
            'on_stats' => static function (TransferStats $transferStats) use (&$stats): void {
                $stats = $transferStats;
            },
        ]);

        try {
            $promise->wait();
            self::fail('Expected Error');
        } catch (\Error $e) {
            self::assertSame($previous, $e);
        }

        self::assertInstanceOf(TransferStats::class, $stats);
        self::assertTrue($stats->hasResponse());
        self::assertSame($previous, $stats->getHandlerErrorData());
    }

    public function testInvokesOnStatsWhenOnHeadersFails(): void
    {
        Server::flush();
        Server::enqueue([
            new Response(200, ['X-Foo' => 'bar'], 'abc 123'),
        ]);
        $req = new Request('GET', Server::$url);
        $gotStats = null;
        $handler = new StreamHandler();
        $promise = $handler($req, [
            'on_headers' => static function (): void {
                throw new \RuntimeException('test');
            },
            'on_stats' => static function (TransferStats $stats) use (&$gotStats): void {
                $gotStats = $stats;
            },
        ]);

        try {
            $promise->wait();
            self::fail('Expected RequestException');
        } catch (RequestException $e) {
            self::assertStringContainsString('An error was encountered during the on_headers event', $e->getMessage());
            self::assertNotInstanceOf(ResponseTransferException::class, $e);
            self::assertNotInstanceOf(NetworkExceptionInterface::class, $e);
            self::assertInstanceOf(TransferStats::class, $gotStats);
            self::assertTrue($gotStats->hasResponse());
            self::assertSame(200, $gotStats->getResponse()->getStatusCode());
            self::assertSame($e, $gotStats->getHandlerErrorData());
        }
    }

    public function testSuccessfullyCallsOnHeadersBeforeWritingToSink(): void
    {
        Server::flush();
        Server::enqueue([
            new Response(200, ['X-Foo' => 'bar'], 'abc 123'),
        ]);
        $req = new Request('GET', Server::$url);
        $got = null;
        $gotRequest = null;

        $stream = Psr7\Utils::streamFor();
        $stream = FnStream::decorate($stream, [
            'write' => static function (string $data) use ($stream, &$got): int {
                self::assertNotNull($got);

                return $stream->write($data);
            },
        ]);

        $handler = new StreamHandler();
        $promise = $handler($req, [
            'sink' => $stream,
            'on_headers' => static function (
                ResponseInterface $res,
                RequestInterface $request
            ) use (&$got, &$gotRequest, $req): void {
                $got = $res;
                $gotRequest = $request;
                self::assertSame($req, $request);
                self::assertSame('bar', $res->getHeaderLine('X-Foo'));
            },
        ]);

        $response = $promise->wait();
        self::assertSame($req, $gotRequest);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('bar', $response->getHeaderLine('X-Foo'));
        self::assertSame('abc 123', (string) $response->getBody());
    }

    public function testThrowsResponseExceptionWhenSinkWriteTimesOut(): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $stats = null;
        $exception = null;
        $writeCalled = false;
        $previous = new Psr7\Exception\TimeoutException('Unable to write to stream: timed out');
        $sink = FnStream::decorate(Psr7\Utils::streamFor(), [
            'write' => static function (string $data) use (&$writeCalled, $previous): int {
                $writeCalled = true;

                throw $previous;
            },
        ]);

        try {
            $handler(
                $request,
                [
                    'sink' => $sink,
                    'on_stats' => static function (TransferStats $transferStats) use (&$stats): void {
                        $stats = $transferStats;
                    },
                ]
            )->wait();

            self::fail('Expected ResponseException');
        } catch (ResponseException $e) {
            $exception = $e;
            self::assertSame($request, $e->getRequest());
            self::assertSame(200, $e->getResponse()->getStatusCode());
            self::assertSame('Timed out while writing the response body', $e->getMessage());
            self::assertSame($previous, $e->getPrevious());
            self::assertNotInstanceOf(ResponseTimeoutException::class, $e);
            self::assertNotInstanceOf(ResponseTransferException::class, $e);
            self::assertNotInstanceOf(NetworkExceptionInterface::class, $e);
        }

        self::assertTrue($writeCalled);
        self::assertInstanceOf(TransferStats::class, $stats);
        self::assertTrue($stats->hasResponse());
        self::assertSame($exception->getResponse(), $stats->getResponse());
        self::assertSame($exception, $stats->getHandlerErrorData());
    }

    public function testThrowsResponseExceptionWhenSinkWriteFails(): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $stats = null;
        $exception = null;
        $previous = new \Exception("sink \x1B\xFF failed");
        $sink = FnStream::decorate(Psr7\Utils::streamFor(), [
            'write' => static function (string $data) use ($previous): int {
                throw $previous;
            },
        ]);

        try {
            $handler(
                $request,
                [
                    'sink' => $sink,
                    'on_stats' => static function (TransferStats $transferStats) use (&$stats): void {
                        $stats = $transferStats;
                    },
                ]
            )->wait();

            self::fail('Expected ResponseException');
        } catch (ResponseException $e) {
            $exception = $e;
            self::assertSame("sink \x1B\xFF failed", $e->getMessage());
            self::assertNotInstanceOf(ResponseTransferException::class, $e);
            self::assertNotInstanceOf(NetworkExceptionInterface::class, $e);
            self::assertSame($request, $e->getRequest());
            self::assertSame(200, $e->getResponse()->getStatusCode());
            self::assertSame($previous, $e->getPrevious());
        }

        self::assertInstanceOf(TransferStats::class, $stats);
        self::assertTrue($stats->hasResponse());
        self::assertSame($exception->getResponse(), $stats->getResponse());
        self::assertSame($exception, $stats->getHandlerErrorData());
    }

    public function testSinkWriteErrorPropagates(): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $previous = new \Error('sink bug');
        $stats = null;
        $sink = FnStream::decorate(Psr7\Utils::streamFor(), [
            'write' => static function (string $data) use ($previous): int {
                throw $previous;
            },
        ]);

        try {
            $handler($request, [
                'sink' => $sink,
                'on_stats' => static function (TransferStats $transferStats) use (&$stats): void {
                    $stats = $transferStats;
                },
            ])->wait();
            self::fail('Expected Error');
        } catch (\Error $e) {
            self::assertSame($previous, $e);
        }

        self::assertInstanceOf(TransferStats::class, $stats);
        self::assertTrue($stats->hasResponse());
        self::assertSame($previous, $stats->getHandlerErrorData());
    }

    public function testThrowsResponseTransferExceptionWhenResponseBodyReadFails(): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $previous = new \Exception('SSL: Connection reset by peer');
        $stats = null;
        $source = FnStream::decorate(Psr7\Utils::streamFor('abc'), [
            'read' => static function (int $length) use ($previous): string {
                throw $previous;
            },
        ]);

        $headers = [
            'HTTP/1.1 200 OK',
            'Content-Length: 3',
        ];

        $promise = $this->invokeStreamHandlerCreateResponse(
            $handler,
            $request,
            [
                'on_stats' => static function (TransferStats $transferStats) use (&$stats): void {
                    $stats = $transferStats;
                },
            ],
            $source,
            $headers
        );

        try {
            $promise->wait();

            self::fail('Expected ResponseTransferException');
        } catch (ResponseTransferException $e) {
            self::assertSame($request, $e->getRequest());
            self::assertSame(200, $e->getResponse()->getStatusCode());
            self::assertSame($previous, $e->getPrevious());
            self::assertNotInstanceOf(NetworkExceptionInterface::class, $e);
            self::assertInstanceOf(TransferStats::class, $stats);
            self::assertTrue($stats->hasResponse());
            self::assertSame($e->getResponse(), $stats->getResponse());
            self::assertSame($e, $stats->getHandlerErrorData());
        }
    }

    public function testResponseBodyReadErrorPropagates(): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $previous = new \Error('source bug');
        $source = FnStream::decorate(Psr7\Utils::streamFor('abc'), [
            'read' => static function (int $length) use ($previous): string {
                throw $previous;
            },
        ]);

        $headers = [
            'HTTP/1.1 200 OK',
            'Content-Length: 3',
        ];

        try {
            $this->invokeStreamHandlerCreateResponse($handler, $request, [], $source, $headers)->wait();
            self::fail('Expected Error');
        } catch (\Error $e) {
            self::assertSame($previous, $e);
        }
    }

    public function testKeepsSinkWriteFailureAsResponseExceptionWhenUnderlyingSinkReportsTimedOut(): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $previous = new \RuntimeException('sink failed');
        $underlying = Psr7\Utils::streamFor();
        $sink = FnStream::decorate($underlying, [
            'write' => static function (string $data) use ($previous): int {
                throw $previous;
            },
            'getMetadata' => static function (?string $key = null) use ($underlying) {
                if ($key === 'timed_out') {
                    return true;
                }

                return $underlying->getMetadata($key);
            },
        ]);

        try {
            $handler($request, ['sink' => $sink])->wait();
            self::fail('Expected ResponseException');
        } catch (ResponseException $e) {
            self::assertSame($request, $e->getRequest());
            self::assertSame(200, $e->getResponse()->getStatusCode());
            self::assertSame('sink failed', $e->getMessage());
            self::assertSame($previous, $e->getPrevious());
            self::assertNotInstanceOf(ResponseTimeoutException::class, $e);
            self::assertNotInstanceOf(ResponseTransferException::class, $e);
            self::assertNotInstanceOf(NetworkExceptionInterface::class, $e);
        }
    }

    public function testThrowsResponseExceptionWhenSinkWriteReturnsZero(): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $sink = FnStream::decorate(Psr7\Utils::streamFor(), [
            'write' => static function (string $data): int {
                return 0;
            },
        ]);

        try {
            $handler($request, ['sink' => $sink])->wait();
            self::fail('Expected ResponseException');
        } catch (ResponseException $e) {
            self::assertSame($request, $e->getRequest());
            self::assertSame(200, $e->getResponse()->getStatusCode());
            self::assertSame('Unable to write to stream', $e->getMessage());
            self::assertNotInstanceOf(ResponseTimeoutException::class, $e);
            self::assertNotInstanceOf(ResponseTransferException::class, $e);
            self::assertNotInstanceOf(NetworkExceptionInterface::class, $e);
        }
    }

    public function testUsesFallbackMessageWhenResponseBodyReadFailsWithEmptyMessage(): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $previous = new \RuntimeException('');
        $source = FnStream::decorate(Psr7\Utils::streamFor('abc'), [
            'read' => static function (int $length) use ($previous): string {
                throw $previous;
            },
        ]);

        $headers = [
            'HTTP/1.1 200 OK',
            'Content-Length: 3',
        ];

        $promise = $this->invokeStreamHandlerCreateResponse($handler, $request, [], $source, $headers);

        try {
            $promise->wait();
            self::fail('Expected ResponseTransferException');
        } catch (ResponseTransferException $e) {
            self::assertSame($request, $e->getRequest());
            self::assertSame(200, $e->getResponse()->getStatusCode());
            self::assertSame('Failed while transferring the response body', $e->getMessage());
            self::assertSame($previous, $e->getPrevious());
        }
    }

    public function testUsesFallbackMessageWhenSinkWriteFailsWithEmptyMessage(): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $previous = new \RuntimeException('');
        $sink = FnStream::decorate(Psr7\Utils::streamFor(), [
            'write' => static function (string $data) use ($previous): int {
                throw $previous;
            },
        ]);

        try {
            $handler($request, ['sink' => $sink])->wait();
            self::fail('Expected ResponseException');
        } catch (ResponseException $e) {
            self::assertSame('Failed to write the response body', $e->getMessage());
            self::assertSame($previous, $e->getPrevious());
            self::assertNotInstanceOf(ResponseTransferException::class, $e);
            self::assertNotInstanceOf(ResponseTimeoutException::class, $e);
        }
    }

    public function testSurfacesSeekableSinkRewindFailureAsResponseException(): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $previous = new \Exception('rewind failed');
        $exception = null;
        $stats = null;
        $sink = FnStream::decorate(Psr7\Utils::streamFor(), [
            'rewind' => static function () use ($previous): void {
                throw $previous;
            },
        ]);

        try {
            $handler($request, [
                'sink' => $sink,
                'on_stats' => static function (TransferStats $transferStats) use (&$stats): void {
                    $stats = $transferStats;
                },
            ])->wait();
            self::fail('Expected ResponseException');
        } catch (ResponseException $e) {
            $exception = $e;
            self::assertSame($request, $e->getRequest());
            self::assertSame(200, $e->getResponse()->getStatusCode());
            self::assertSame($previous, $e->getPrevious());
            self::assertNotInstanceOf(ResponseTransferException::class, $e);
            self::assertNotInstanceOf(ResponseTimeoutException::class, $e);
            self::assertNotInstanceOf(NetworkExceptionInterface::class, $e);
        }

        self::assertInstanceOf(ResponseException::class, $exception);
        self::assertInstanceOf(TransferStats::class, $stats);
        self::assertTrue($stats->hasResponse());
        self::assertSame($exception->getResponse(), $stats->getResponse());
        self::assertSame($exception, $stats->getHandlerErrorData());
    }

    public function testSeekableSinkRewindErrorPropagates(): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $previous = new \Error('rewind bug');
        $sink = FnStream::decorate(Psr7\Utils::streamFor(), [
            'rewind' => static function () use ($previous): void {
                throw $previous;
            },
        ]);

        try {
            $handler($request, ['sink' => $sink])->wait();
            self::fail('Expected Error');
        } catch (\Error $e) {
            self::assertSame($previous, $e);
        }
    }

    public function testNonSeekableSinkSucceedsWithoutRewind(): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $underlying = Psr7\Utils::streamFor();
        $stats = null;
        $statsCalled = 0;
        $rewindCalled = false;
        $seekCalled = false;
        $sink = FnStream::decorate($underlying, [
            'isSeekable' => static function (): bool {
                return false;
            },
            'rewind' => static function () use (&$rewindCalled): void {
                $rewindCalled = true;

                throw new \RuntimeException('must not rewind a non-seekable sink');
            },
            'seek' => static function ($offset, $whence = \SEEK_SET) use (&$seekCalled): void {
                $seekCalled = true;

                throw new \RuntimeException('must not seek a non-seekable sink');
            },
        ]);

        $response = $handler($request, [
            'sink' => $sink,
            'on_stats' => static function (TransferStats $transferStats) use (&$stats, &$statsCalled): void {
                ++$statsCalled;
                $stats = $transferStats;
            },
        ])->wait();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($sink, $response->getBody());
        self::assertFalse($rewindCalled);
        self::assertFalse($seekCalled);
        $underlying->rewind();
        self::assertSame('hi there', $underlying->getContents());
        self::assertSame(1, $statsCalled);
        self::assertInstanceOf(TransferStats::class, $stats);
        self::assertTrue($stats->hasResponse());
        self::assertSame($response, $stats->getResponse());
        self::assertNull($stats->getHandlerErrorData());
    }

    public function testIgnoresSourceCloseFailureAfterCompleteBody(): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $closeCalled = false;
        $throwOnClose = true;
        $source = FnStream::decorate(Psr7\Utils::streamFor('abc'), [
            'close' => static function () use (&$closeCalled, &$throwOnClose): void {
                $closeCalled = true;

                if ($throwOnClose) {
                    $throwOnClose = false;

                    throw new \RuntimeException('close failed');
                }
            },
        ]);
        $headers = [
            'HTTP/1.1 200 OK',
            'Content-Length: 3',
        ];

        $response = $this->invokeStreamHandlerCreateResponse($handler, $request, [], $source, $headers)->wait();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('abc', (string) $response->getBody());
        self::assertTrue($closeCalled);
    }

    public function testAttemptsSourceCloseWhenSinkRewindFails(): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $rewindFailure = new \RuntimeException('rewind failed');
        $closeFailure = new \RuntimeException('close failed');
        $closeCalled = false;
        $throwOnClose = true;
        $source = FnStream::decorate(Psr7\Utils::streamFor('abc'), [
            'close' => static function () use (&$closeCalled, &$throwOnClose, $closeFailure): void {
                $closeCalled = true;

                if ($throwOnClose) {
                    $throwOnClose = false;

                    throw $closeFailure;
                }
            },
        ]);
        $sink = FnStream::decorate(Psr7\Utils::streamFor(), [
            'rewind' => static function () use ($rewindFailure): void {
                throw $rewindFailure;
            },
        ]);
        $headers = [
            'HTTP/1.1 200 OK',
            'Content-Length: 3',
        ];

        try {
            $this->invokeStreamHandlerCreateResponse($handler, $request, ['sink' => $sink], $source, $headers)->wait();
            self::fail('Expected ResponseException');
        } catch (ResponseException $e) {
            self::assertSame($rewindFailure, $e->getPrevious());
            self::assertNotSame($closeFailure, $e->getPrevious());
            self::assertNotInstanceOf(ResponseTransferException::class, $e);
        }

        self::assertTrue($closeCalled);
    }

    public function testInvokesOnStatsOnSuccess(): void
    {
        Server::flush();
        Server::enqueue([new Response(200)]);
        $req = new Request('GET', Server::$url);
        $gotStats = null;
        $handler = new StreamHandler();
        $promise = $handler($req, [
            'on_stats' => static function (TransferStats $stats) use (&$gotStats): void {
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

    public function testOnStatsExceptionEscapesOnSuccessWithoutWrapping(): void
    {
        Server::flush();
        Server::enqueue([new Response(200)]);
        $req = new Request('GET', Server::$url);
        $handler = new StreamHandler();
        $previous = new \RuntimeException('stats failed');
        $called = 0;

        try {
            $handler($req, [
                'on_stats' => static function (TransferStats $stats) use (&$called, $previous): void {
                    ++$called;
                    self::assertTrue($stats->hasResponse());

                    throw $previous;
                },
            ])->wait();

            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            self::assertSame($previous, $e);
            self::assertSame(1, $called);
        }
    }

    public function testOnStatsErrorEscapesWhenOnHeadersFails(): void
    {
        Server::flush();
        Server::enqueue([new Response(200, ['X-Foo' => 'bar'], 'abc 123')]);
        $req = new Request('GET', Server::$url);
        $handler = new StreamHandler();
        $previous = new \Error('stats bug');
        $called = 0;

        $promise = $handler($req, [
            'on_headers' => static function (): void {
                throw new \RuntimeException('headers failed');
            },
            'on_stats' => static function (TransferStats $stats) use (&$called, $previous): void {
                ++$called;
                self::assertTrue($stats->hasResponse());

                throw $previous;
            },
        ]);

        try {
            $promise->wait();

            self::fail('Expected Error');
        } catch (\Error $e) {
            self::assertSame($previous, $e);
            self::assertSame(1, $called);
        }
    }

    public function testOnStatsExceptionEscapesWhenResponseFactoryFails(): void
    {
        Server::flush();
        Server::enqueue([new Response(200)]);
        $req = new Request('GET', Server::$url);
        $handler = new StreamHandler();
        $factory = $this->createMock(ResponseFactoryInterface::class);
        $factory->method('createResponse')->willThrowException(new \RuntimeException('factory failed'));
        $previous = new \RuntimeException('stats failed');
        $called = 0;

        try {
            $handler($req, [
                RequestOptions::RESPONSE_FACTORY => $factory,
                'on_stats' => static function (TransferStats $stats) use (&$called, $previous): void {
                    ++$called;
                    self::assertFalse($stats->hasResponse());

                    throw $previous;
                },
            ])->wait();

            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            self::assertSame($previous, $e);
            self::assertSame(1, $called);
        }
    }

    public function testDoesNotRetainOnStatsError(): void
    {
        Server::flush();
        Server::enqueue([new Response(200)]);
        $req = new Request('GET', Server::$url);
        $handler = new StreamHandler();
        $reference = null;
        $previous = \ini_set('zend.exception_ignore_args', '0');

        try {
            $handler($req, [
                'on_stats' => static function () use (&$reference): void {
                    $failure = new \Error('stats failed');
                    $reference = \WeakReference::create($failure);

                    throw $failure;
                },
            ])->wait();

            self::fail('Expected Error');
        } catch (\Error $e) {
            self::assertSame($reference->get(), $e);
        } finally {
            if ($previous !== false) {
                \ini_set('zend.exception_ignore_args', $previous);
            }
        }

        unset($e);

        self::assertNull($reference->get());
    }

    public function testNestedRequestDuringStreamCleanupPreservesStatsFailure(): void
    {
        Server::flush();
        Server::enqueue([new Response(), new Response()]);
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $nestedFailure = new \RuntimeException('nested stats failed');
        $nestedCaught = null;
        $factory = $this->createMock(StreamFactoryInterface::class);
        $factory->method('createStreamFromResource')->willReturnCallback(static function ($resource) use ($handler, $request, $nestedFailure, &$nestedCaught): StreamInterface {
            $stream = Psr7\Utils::streamFor($resource);

            return FnStream::decorate($stream, [
                'close' => static function () use ($stream, $handler, $request, $nestedFailure, &$nestedCaught): void {
                    $stream->close();
                    try {
                        $handler($request, [
                            'on_stats' => static function () use ($nestedFailure): void {
                                throw $nestedFailure;
                            },
                        ])->wait();
                    } catch (\RuntimeException $e) {
                        $nestedCaught = $e;
                    }
                },
            ]);
        });
        $failure = new \RuntimeException('stats failed');
        $calls = 0;

        try {
            $handler($request, [
                'stream' => true,
                'stream_factory' => $factory,
                'on_stats' => static function () use (&$calls, $failure): void {
                    if (++$calls === 1) {
                        throw $failure;
                    }
                },
            ])->wait();

            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            self::assertSame($failure, $e);
        }

        self::assertSame($nestedFailure, $nestedCaught);
        self::assertSame(1, $calls);
    }

    public function testInvokesOnStatsOnError(): void
    {
        $req = new Request('GET', 'http://127.0.0.1:123');
        $gotStats = null;
        $handler = new StreamHandler();
        $promise = $handler($req, [
            'connect_timeout' => 0.001,
            'timeout' => 0.001,
            'on_stats' => static function (TransferStats $stats) use (&$gotStats): void {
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

    public function testStreamIgnoresZeroTimeout(): void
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

    public function testStreamAcceptsDisabledTransportSharingConstructorOption(): void
    {
        Server::flush();
        Server::enqueue([new Response(200)]);

        $handler = new StreamHandler(['transport_sharing' => TransportSharing::NONE]);
        $response = $handler(new Request('GET', Server::$url), [])->wait();

        self::assertSame(200, $response->getStatusCode());
    }

    public function testStreamAcceptsNullTransportSharingConstructorOption(): void
    {
        Server::flush();
        Server::enqueue([new Response(200)]);

        $handler = new StreamHandler(['transport_sharing' => null]);
        $response = $handler(new Request('GET', Server::$url), [])->wait();

        self::assertSame(200, $response->getStatusCode());
    }

    public function testStreamAcceptsPreferredTransportSharingConstructorOption(): void
    {
        Server::flush();
        Server::enqueue([new Response(200), new Response(200)]);

        $handler = new StreamHandler(['transport_sharing' => TransportSharing::HANDLER_PREFER]);
        $response = $handler(new Request('GET', Server::$url), [])->wait();

        self::assertSame(200, $response->getStatusCode());

        $handler = new StreamHandler(['transport_sharing' => TransportSharing::PERSISTENT_PREFER]);
        $response = $handler(new Request('GET', Server::$url), [])->wait();

        self::assertSame(200, $response->getStatusCode());
    }

    public function testStreamRejectsPersistentRequiredTransportSharingOption(): void
    {
        $handler = new StreamHandler(['transport_sharing' => TransportSharing::PERSISTENT_REQUIRE]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('transport_sharing');

        $handler(new Request('GET', Server::$url), [])->wait();
    }

    public function testStreamHandlerRequiredTransportSharingDependsOnSessionSupport(): void
    {
        if (StreamTlsSessionCache::isSupported()) {
            self::markTestSkipped('The OpenSSL session API is available.');
        }

        $handler = new StreamHandler(['transport_sharing' => TransportSharing::HANDLER_REQUIRE]);

        // Without the OpenSSL session API the stream handler shares nothing, so
        // a hard requirement cannot be satisfied.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('transport_sharing');

        $handler(new Request('GET', Server::$url), [])->wait();
    }

    public function testStreamHandlerRequiredTransportSharingRequiresHttps(): void
    {
        if (!StreamTlsSessionCache::isSupported()) {
            self::markTestSkipped('This test requires PHP 8.6+ with the OpenSSL session API.');
        }

        $handler = new StreamHandler(['transport_sharing' => TransportSharing::HANDLER_REQUIRE]);
        $request = new Request('GET', Server::$url);
        $called = false;

        try {
            $handler($request, [
                'on_stats' => static function () use (&$called): void {
                    $called = true;
                },
            ])->wait();

            self::fail('Expected RequestException');
        } catch (RequestException $e) {
            $exceptionRequest = $e->getRequest();
            self::assertStringContainsString('HTTPS', $e->getMessage());
            self::assertSame($request->getMethod(), $exceptionRequest->getMethod());
            self::assertSame((string) $request->getUri(), (string) $exceptionRequest->getUri());
        }

        self::assertFalse($called);
    }

    public function testStreamHandlerRequiredTransportSharingRejectsHttpRedirect(): void
    {
        if (!StreamTlsSessionCache::isSupported()) {
            self::markTestSkipped('This test requires PHP 8.6+ with the OpenSSL session API.');
        }

        $middleware = new RedirectMiddleware(new StreamHandler([
            'transport_sharing' => TransportSharing::HANDLER_REQUIRE,
        ]));
        $result = $middleware->checkRedirect(
            new Request('GET', 'https://example.com/start'),
            ['allow_redirects' => RedirectMiddleware::DEFAULT_SETTINGS],
            new Response(302, ['Location' => 'http://example.com/redirected'])
        );
        self::assertInstanceOf(PromiseInterface::class, $result);

        try {
            $result->wait();
            self::fail('Expected RequestException');
        } catch (RequestException $e) {
            self::assertStringContainsString('HTTPS', $e->getMessage());
            self::assertSame('GET', $e->getRequest()->getMethod());
            self::assertSame('http://example.com/redirected', (string) $e->getRequest()->getUri());
        }
    }

    /**
     * @dataProvider freshHandshakeSslContextProvider
     */
    public function testStreamHandlerRequiredTransportSharingRejectsFreshHandshakeSslContext(string $expectedContextOption, array $sslContext): void
    {
        if (!StreamTlsSessionCache::isSupported()) {
            self::markTestSkipped('This test requires PHP 8.6+ with the OpenSSL session API.');
        }

        $handler = new StreamHandler(['transport_sharing' => TransportSharing::HANDLER_REQUIRE]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('SSL context option "%s"', $expectedContextOption));

        $handler(new Request('GET', 'https://example.com/'), [
            'stream_context' => [
                'ssl' => $sslContext,
            ],
        ])->wait();
    }

    public static function freshHandshakeSslContextProvider(): iterable
    {
        yield 'capture peer cert' => ['capture_peer_cert', ['capture_peer_cert' => true]];
        yield 'capture peer cert chain' => ['capture_peer_cert_chain', ['capture_peer_cert_chain' => true]];
        yield 'no ticket' => ['no_ticket', ['no_ticket' => true]];
    }

    /**
     * @dataProvider pathTlsRequestOptionProvider
     */
    public function testStreamHandlerRequiredTransportSharingRejectsPathTlsRequestOptions(string $expectedContextOption, array $options): void
    {
        if (!StreamTlsSessionCache::isSupported()) {
            self::markTestSkipped('This test requires PHP 8.6+ with the OpenSSL session API.');
        }

        $handler = new StreamHandler(['transport_sharing' => TransportSharing::HANDLER_REQUIRE]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('SSL context option "%s"', $expectedContextOption));

        $handler(new Request('GET', 'https://example.com/'), $options)->wait();
    }

    public static function pathTlsRequestOptionProvider(): iterable
    {
        yield 'verify path' => ['cafile', ['verify' => __FILE__]];
        yield 'verify directory' => ['capath', ['verify' => __DIR__]];
        yield 'cert path' => ['local_cert', ['cert' => __FILE__]];
        yield 'ssl key path' => ['local_pk', ['ssl_key' => __FILE__]];
    }

    public function testStreamHandlerRequiredTransportSharingAcceptsDefaultHttpsContext(): void
    {
        if (!StreamTlsSessionCache::isSupported()) {
            self::markTestSkipped('This test requires PHP 8.6+ with the OpenSSL session API.');
        }

        $handler = new StreamHandler(['transport_sharing' => TransportSharing::HANDLER_REQUIRE]);

        // A connection failure, rather than an InvalidArgumentException, proves
        // the default SSL context passed the TLS session sharing safety checks.
        $this->expectException(ConnectException::class);

        $handler(new Request('GET', 'https://127.0.0.1:1/'), ['timeout' => 5])->wait();
    }

    public function testStreamHandlerRequiredTransportSharingRejectsTlsProxyTransports(): void
    {
        if (!StreamTlsSessionCache::isSupported()) {
            self::markTestSkipped('This test requires PHP 8.6+ with the OpenSSL session API.');
        }

        $handler = new StreamHandler(['transport_sharing' => TransportSharing::HANDLER_REQUIRE]);
        $request = new Request('GET', 'https://example.com/');
        $context = [
            'http' => ['proxy' => 'ssl://127.0.0.1:1'],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false],
        ];

        try {
            $this->invokeTlsSessionResumption($handler, $request, $context);
            self::fail('Expected RequestException');
        } catch (RequestException $e) {
            self::assertStringContainsString('the proxy uses a TLS stream transport', $e->getMessage());
            self::assertSame($request->getMethod(), $e->getRequest()->getMethod());
            self::assertSame((string) $request->getUri(), (string) $e->getRequest()->getUri());
        }
    }

    public function testStreamHandlerPreferredTransportSharingSkipsInvalidPeerFingerprint(): void
    {
        $handler = new StreamHandler(['transport_sharing' => TransportSharing::HANDLER_PREFER]);
        $fingerprint = ['sha256' => ['nested']];
        $context = [
            'http' => [],
            'ssl' => [
                'peer_name' => 'example.com',
                'peer_fingerprint' => $fingerprint,
            ],
        ];

        $commit = $this->invokeTlsSessionResumption(
            $handler,
            new Request('GET', 'https://example.com/'),
            $context,
            ['peer_fingerprint' => $fingerprint]
        );

        self::assertNull($commit);
        self::assertSame($fingerprint, $context['ssl']['peer_fingerprint']);
        self::assertArrayNotHasKey('session_data', $context['ssl']);
        self::assertArrayNotHasKey('session_new_cb', $context['ssl']);
    }

    public function testStreamHandlerRequiredTransportSharingRejectsInvalidPeerFingerprint(): void
    {
        $handler = new StreamHandler(['transport_sharing' => TransportSharing::HANDLER_REQUIRE]);
        $fingerprint = ['sha256' => ['nested']];
        $context = [
            'http' => [],
            'ssl' => [
                'peer_name' => 'example.com',
                'peer_fingerprint' => $fingerprint,
            ],
        ];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "transport_sharing" option requires stream handler TLS session sharing, but the SSL context option "peer_fingerprint" must be a string or a non-empty, flat array with string algorithm names and string fingerprints.');

        $this->invokeTlsSessionResumption(
            $handler,
            new Request('GET', 'https://example.com/'),
            $context,
            ['peer_fingerprint' => $fingerprint]
        );
    }

    public function testStreamHandlerPreferredTransportSharingSkipsTlsProxyTransports(): void
    {
        if (!StreamTlsSessionCache::isSupported()) {
            self::markTestSkipped('This test requires PHP 8.6+ with the OpenSSL session API.');
        }

        $handler = new StreamHandler(['transport_sharing' => TransportSharing::HANDLER_PREFER]);
        $context = [
            'http' => ['proxy' => 'ssl://127.0.0.1:1'],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false],
        ];

        $commit = $this->invokeTlsSessionResumption($handler, new Request('GET', 'https://example.com/'), $context);

        self::assertNull($commit);
        self::assertArrayNotHasKey('session_data', $context['ssl']);
        self::assertArrayNotHasKey('session_new_cb', $context['ssl']);
    }

    public function testStreamHandlerTransportSharingAllowsTcpProxyTransports(): void
    {
        if (!StreamTlsSessionCache::isSupported()) {
            self::markTestSkipped('This test requires PHP 8.6+ with the OpenSSL session API.');
        }

        $handler = new StreamHandler(['transport_sharing' => TransportSharing::HANDLER_PREFER]);
        $context = [
            'http' => ['proxy' => 'TcP://127.0.0.1:1'],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false],
        ];

        $commit = $this->invokeTlsSessionResumption($handler, new Request('GET', 'https://example.com/'), $context);

        self::assertInstanceOf(\Closure::class, $commit);
        self::assertArrayHasKey('session_new_cb', $context['ssl']);
    }

    public function testStreamHandlerTlsSessionResumptionInjectsAndStagesSessions(): void
    {
        $session = LoopbackTlsSession::capture(\STREAM_CRYPTO_METHOD_TLS_CLIENT, \STREAM_CRYPTO_METHOD_TLS_SERVER);
        if ($session->getProtocol() !== 'TLSv1.3') {
            self::markTestSkipped('This test requires a TLS 1.3 session.');
        }

        $handler = new StreamHandler(['transport_sharing' => TransportSharing::HANDLER_PREFER]);
        $context = [
            'http' => [],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false],
        ];

        $cacheMethod = new \ReflectionMethod(StreamHandler::class, 'sessionCache');
        if (\PHP_VERSION_ID < 80100) {
            $cacheMethod->setAccessible(true);
        }
        $cache = $cacheMethod->invoke($handler);
        self::assertInstanceOf(StreamTlsSessionCache::class, $cache);

        $key = StreamTlsSessionCache::peerKey('example.com', 443, $context['ssl']);
        $credentials = StreamTlsSessionCache::credentialFingerprint($context['ssl']);
        $cache->store($key, $credentials, $session);

        $commit = $this->invokeTlsSessionResumption($handler, new Request('GET', 'https://example.com/'), $context);
        self::assertInstanceOf(\Closure::class, $commit);

        // The cached session is injected for resumption and consumed on take.
        self::assertSame($session, $context['ssl']['session_data'] ?? null);
        self::assertNull($cache->find($key, $credentials));

        // Sessions captured before the stream opens are staged, not stored.
        $context['ssl']['session_new_cb'](null, $session);
        self::assertNull($cache->find($key, $credentials));

        // Committing after a successful open stores the staged session.
        $commit();
        self::assertSame($session, $cache->find($key, $credentials));
    }

    public function testStreamHandlerTlsSessionStagingIsBounded(): void
    {
        $session = LoopbackTlsSession::capture(\STREAM_CRYPTO_METHOD_TLS_CLIENT, \STREAM_CRYPTO_METHOD_TLS_SERVER);
        if ($session->getProtocol() !== 'TLSv1.3') {
            self::markTestSkipped('This test requires a TLS 1.3 session.');
        }

        $handler = new StreamHandler(['transport_sharing' => TransportSharing::HANDLER_PREFER]);
        $context = [
            'http' => [],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false],
        ];

        $cacheMethod = new \ReflectionMethod(StreamHandler::class, 'sessionCache');
        if (\PHP_VERSION_ID < 80100) {
            $cacheMethod->setAccessible(true);
        }
        $cache = $cacheMethod->invoke($handler);
        self::assertInstanceOf(StreamTlsSessionCache::class, $cache);

        $key = StreamTlsSessionCache::peerKey('example.com', 443, $context['ssl']);
        $credentials = StreamTlsSessionCache::credentialFingerprint($context['ssl']);

        $commit = $this->invokeTlsSessionResumption($handler, new Request('GET', 'https://example.com/'), $context);
        self::assertInstanceOf(\Closure::class, $commit);

        // A server can stream tickets while withholding response headers; only
        // as many staged sessions as the cache retains per peer are kept.
        for ($i = 0; $i < 5; ++$i) {
            $context['ssl']['session_new_cb'](null, $session);
        }

        $commit();

        // TLS 1.3 sessions are consumed on take, so exactly two were stored.
        self::assertNotNull($cache->find($key, $credentials));
        self::assertNotNull($cache->find($key, $credentials));
        self::assertNull($cache->find($key, $credentials));
    }

    public function testStreamHandlerTlsSessionSharingCapturesAndCommitsRealSession(): void
    {
        if (!StreamTlsSessionCache::isSupported()) {
            self::markTestSkipped('This test requires PHP 8.6+ with the OpenSSL session API.');
        }
        $this->skipIfTlsHttpServerIsUnavailable();

        LoopbackTlsSession::capture(
            \STREAM_CRYPTO_METHOD_TLS_CLIENT,
            \STREAM_CRYPTO_METHOD_TLS_SERVER
        );

        [$address, $certificate, $process, $pipes] = $this->startTlsHttpServer();

        try {
            $handler = new StreamHandler(['transport_sharing' => TransportSharing::HANDLER_PREFER]);
            $cacheMethod = new \ReflectionMethod(StreamHandler::class, 'sessionCache');
            if (\PHP_VERSION_ID < 80100) {
                $cacheMethod->setAccessible(true);
            }
            $cache = $cacheMethod->invoke($handler);
            self::assertInstanceOf(StreamTlsSessionCache::class, $cache);

            $sessionsProperty = new \ReflectionProperty(StreamTlsSessionCache::class, 'sessions');
            if (\PHP_VERSION_ID < 80100) {
                $sessionsProperty->setAccessible(true);
            }

            $options = ['verify' => false, 'timeout' => 10];
            $response = $handler(new Request('GET', "https://$address/"), $options)->wait();
            self::assertSame(200, $response->getStatusCode());
            self::assertSame('ok', (string) $response->getBody());

            // The handshake driven by the real transfer path captured and
            // committed sessions for exactly the peer key derived from this
            // request's host, port, and assembled TLS identity.
            [$host, $port] = \explode(':', $address);
            $expectedKey = StreamTlsSessionCache::peerKey($host, (int) $port, [
                'peer_name' => $host,
                'verify_peer' => false,
                'verify_peer_name' => false,
                'min_proto_version' => \STREAM_CRYPTO_PROTO_TLSv1_2,
            ]);

            $stored = $sessionsProperty->getValue($cache);
            self::assertSame([$expectedKey], \array_keys($stored));

            self::assertNotEmpty(\reset($stored));
        } finally {
            $this->stopTlsHttpServer($process, $pipes, $certificate);
        }
    }

    public function testStreamHandlerTlsSessionSharingResumesTls12SessionsAcrossConnections(): void
    {
        if (!StreamTlsSessionCache::isSupported()) {
            self::markTestSkipped('This test requires PHP 8.6+ with the OpenSSL session API.');
        }
        $this->skipIfTlsHttpServerIsUnavailable();

        $probe = LoopbackTlsSession::capture(
            \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
            \STREAM_CRYPTO_METHOD_TLSv1_2_SERVER
        );
        if ($probe->getProtocol() !== 'TLSv1.2') {
            self::markTestSkipped('This test requires a TLS 1.2 session.');
        }

        [$address, $certificate, $process, $pipes] = $this->startTlsHttpServer('tls1.2');

        try {
            $certificatePem = \file_get_contents($certificate);
            self::assertIsString($certificatePem);
            $fingerprint = \openssl_x509_fingerprint($certificatePem, 'sha256');
            self::assertIsString($fingerprint);

            $handler = new StreamHandler(['transport_sharing' => TransportSharing::HANDLER_PREFER]);
            $options = [
                'verify' => false,
                'timeout' => 10,
                'crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
                'crypto_method_max' => \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
                'stream_context' => [
                    'ssl' => [
                        'peer_fingerprint' => ['sha256' => $fingerprint],
                    ],
                ],
            ];

            $first = $handler(new Request('GET', "https://$address/"), $options)->wait();
            self::assertSame(200, $first->getStatusCode());
            self::assertSame('ok', (string) $first->getBody());
            self::assertSame('0', $first->getHeaderLine('X-TLS-Session-Reused'));

            // The second request opens a fresh connection (the handler sends
            // Connection: close) and resumes the committed session.
            $second = $handler(new Request('GET', "https://$address/"), $options)->wait();
            self::assertSame(200, $second->getStatusCode());
            self::assertSame('ok', (string) $second->getBody());
            self::assertSame('1', $second->getHeaderLine('X-TLS-Session-Reused'));
        } finally {
            $this->stopTlsHttpServer($process, $pipes, $certificate);
        }
    }

    public function testStreamHandlerTlsSessionSharingResumesTls13SessionsAcrossConnections(): void
    {
        if (!StreamTlsSessionCache::isSupported()) {
            self::markTestSkipped('This test requires PHP 8.6+ with the OpenSSL session API.');
        }
        $this->skipIfTlsHttpServerIsUnavailable();

        $probe = LoopbackTlsSession::capture(
            \STREAM_CRYPTO_METHOD_TLS_CLIENT,
            \STREAM_CRYPTO_METHOD_TLS_SERVER
        );
        if ($probe->getProtocol() !== 'TLSv1.3') {
            self::markTestSkipped('This test requires a TLS 1.3 session.');
        }

        [$address, $certificate, $process, $pipes] = $this->startTlsHttpServer();

        try {
            $handler = new StreamHandler(['transport_sharing' => TransportSharing::HANDLER_PREFER]);
            $cacheMethod = new \ReflectionMethod(StreamHandler::class, 'sessionCache');
            if (\PHP_VERSION_ID < 80100) {
                $cacheMethod->setAccessible(true);
            }
            $cache = $cacheMethod->invoke($handler);
            self::assertInstanceOf(StreamTlsSessionCache::class, $cache);

            $sessionsProperty = new \ReflectionProperty(StreamTlsSessionCache::class, 'sessions');
            if (\PHP_VERSION_ID < 80100) {
                $sessionsProperty->setAccessible(true);
            }

            $options = [
                'verify' => false,
                'timeout' => 10,
                'crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            ];

            $first = $handler(new Request('GET', "https://$address/"), $options)->wait();
            self::assertSame(200, $first->getStatusCode());
            // Fully consume the response so the post-handshake ticket records
            // that follow it have been processed before the next request.
            self::assertSame('ok', (string) $first->getBody());
            self::assertSame('0', $first->getHeaderLine('X-TLS-Session-Reused'));

            $second = $handler(new Request('GET', "https://$address/"), $options)->wait();
            self::assertSame(200, $second->getStatusCode());
            self::assertSame('ok', (string) $second->getBody());
            self::assertSame('1', $second->getHeaderLine('X-TLS-Session-Reused'));

            // The single-use ticket consumed by the second handshake was
            // replaced by tickets issued on the resumed connection.
            self::assertNotEmpty($sessionsProperty->getValue($cache));
        } finally {
            $this->stopTlsHttpServer($process, $pipes, $certificate);
        }
    }

    public function testStreamHandlerDoesNotCacheSessionFromFailedPeerFingerprintVerification(): void
    {
        if (!StreamTlsSessionCache::isSupported()) {
            self::markTestSkipped('This test requires PHP 8.6+ with the OpenSSL session API.');
        }
        $this->skipIfTlsHttpServerIsUnavailable();

        LoopbackTlsSession::capture(
            \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
            \STREAM_CRYPTO_METHOD_TLSv1_2_SERVER
        );

        [$address, $certificate, $process, $pipes] = $this->startTlsHttpServer('tls1.2');

        try {
            $handler = new StreamHandler(['transport_sharing' => TransportSharing::HANDLER_PREFER]);
            $cacheMethod = new \ReflectionMethod(StreamHandler::class, 'sessionCache');
            if (\PHP_VERSION_ID < 80100) {
                $cacheMethod->setAccessible(true);
            }
            $cache = $cacheMethod->invoke($handler);
            self::assertInstanceOf(StreamTlsSessionCache::class, $cache);

            $sessionsProperty = new \ReflectionProperty(StreamTlsSessionCache::class, 'sessions');
            if (\PHP_VERSION_ID < 80100) {
                $sessionsProperty->setAccessible(true);
            }

            $options = [
                'verify' => false,
                'timeout' => 10,
                'crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
                'crypto_method_max' => \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
            ];
            $response = $handler(new Request('GET', "https://$address/"), $options)->wait();
            self::assertSame(200, $response->getStatusCode());
            self::assertSame('ok', (string) $response->getBody());

            $stored = $sessionsProperty->getValue($cache);
            self::assertCount(1, $stored);

            $failedRequest = new Request('GET', "https://$address/");
            $failedOptions = $options;
            $failedOptions['stream_context'] = [
                'ssl' => [
                    'peer_fingerprint' => [
                        'sha256' => \str_repeat('0', 64),
                    ],
                ],
            ];

            try {
                $handler($failedRequest, $failedOptions)->wait();
                self::fail('Expected peer fingerprint verification to fail.');
            } catch (TlsException $e) {
                self::assertSame($failedRequest, $e->getRequest());
                self::assertStringContainsString('peer_fingerprint match failure', $e->getMessage());
            }

            self::assertSame($stored, $sessionsProperty->getValue($cache));
        } finally {
            $this->stopTlsHttpServer($process, $pipes, $certificate);
        }
    }

    /**
     * Reads the next bytes of a streamed body, retrying idle timeouts that
     * expire before they arrive.
     */
    private static function readAfterTimeouts(StreamInterface $body): string
    {
        for ($attempt = 0; $attempt < 10; ++$attempt) {
            try {
                $data = $body->read(8192);
                if ($data !== '') {
                    return $data;
                }
            } catch (Psr7\Exception\TimeoutException $e) {
            }
        }

        self::fail('Expected more of the streamed body');
    }

    private function invokeTlsSessionResumption(StreamHandler $handler, RequestInterface $request, array &$context, array $customSslContext = []): ?\Closure
    {
        $method = new \ReflectionMethod(StreamHandler::class, 'applyTlsSessionResumption');
        if (\PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        return $method->invokeArgs($handler, [$request, &$context, $customSslContext]);
    }

    /**
     * @dataProvider requestTransportSharingOptionProvider
     *
     * @param mixed $transportSharing
     */
    public function testStreamIgnoresRequestLevelTransportSharingOption($transportSharing): void
    {
        Server::flush();
        Server::enqueue([new Response(200)]);

        $handler = new StreamHandler();
        $response = $handler(new Request('GET', Server::$url), [
            'transport_sharing' => $transportSharing,
        ])->wait();

        self::assertSame(200, $response->getStatusCode());
    }

    public static function requestTransportSharingOptionProvider(): iterable
    {
        yield 'null' => [null];
        yield 'none' => [TransportSharing::NONE];
        yield 'handler prefer' => [TransportSharing::HANDLER_PREFER];
        yield 'handler require' => [TransportSharing::HANDLER_REQUIRE];
        yield 'persistent prefer' => [TransportSharing::PERSISTENT_PREFER];
        yield 'persistent require' => [TransportSharing::PERSISTENT_REQUIRE];
        yield 'invalid' => ['invalid'];
    }

    public function testStreamRejectsCurlOption(): void
    {
        $handler = new StreamHandler();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('curl');

        $handler(new Request('GET', Server::$url), [
            'curl' => [\CURLOPT_LOW_SPEED_LIMIT => 10],
        ])->wait();
    }

    public function testStreamHandlerDoesNotRejectDigestAuthOption(): void
    {
        Server::flush();
        Server::enqueue([new Response(200)]);

        $handler = new StreamHandler();

        $response = $handler(new Request('GET', Server::$url), [
            'auth' => ['user', 'pass', 'digest'],
        ])->wait();

        self::assertSame(200, $response->getStatusCode());
        self::assertFalse(Server::received()[0]->hasHeader('Authorization'));
    }

    public function testStreamRejectsExpectOptionWhenHeaderIsPresent(): void
    {
        $handler = new StreamHandler();
        $request = new Request('PUT', Server::$url, ['Expect' => '100-Continue'], 'test');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('expect');

        $handler($request, [
            'expect' => true,
        ])->wait();
    }

    /**
     * @dataProvider streamOptionProvider
     */
    public function testContentLengthZeroResponseBodyIsEmpty(bool $stream): void
    {
        Server::flush();
        Server::enqueueRawBytes("HTTP/1.1 200 OK\r\nContent-Length: 0\r\n\r\nhi there");
        $handler = new StreamHandler();
        $response = $handler(new Request('GET', Server::$url), ['stream' => $stream])->wait();

        self::assertSame('', (string) $response->getBody());
    }

    /**
     * @dataProvider streamOptionProvider
     */
    public function testResponseBodyStopsAtDeclaredContentLength(bool $stream): void
    {
        Server::flush();
        Server::enqueueRawBytes("HTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\nhello there");
        $handler = new StreamHandler();
        $response = $handler(new Request('GET', Server::$url), ['stream' => $stream])->wait();

        self::assertSame('hello', (string) $response->getBody());
    }

    public function testStreamedResponseBodyThrowsWhenShorterThanContentLength(): void
    {
        Server::flush();
        Server::enqueueRawBytes("HTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\nhel");
        $handler = new StreamHandler();
        $body = $handler(new Request('GET', Server::$url), ['stream' => true])->wait()->getBody();

        self::assertSame('hel', $body->read(5));
        self::assertFalse($body->eof());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Response body ended before the declared Content-Length was reached');

        $body->read(5);
    }

    public function testEndsStreamedBodyAtContentLengthWhileConnectionStaysOpen(): void
    {
        Server::flush();
        Server::enqueueRawByteParts([
            "HTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\nhel",
            200,
            'lo',
            5000,
        ]);
        $handler = new StreamHandler();
        $body = $handler(new Request('GET', Server::$url), [
            RequestOptions::READ_TIMEOUT => 1,
            RequestOptions::STREAM => true,
        ])->wait()->getBody();

        try {
            self::assertSame('hello', $body->getContents());
            self::assertTrue($body->eof());
        } finally {
            $body->close();
        }
    }

    public function testReadsStreamedBodyBytesThatArrivedWithTheHeaders(): void
    {
        Server::flush();
        Server::enqueueRawByteParts(["HTTP/1.1 200 OK\r\n\r\nhel", 3000, 'lo']);
        $handler = new StreamHandler();
        $body = $handler(new Request('GET', Server::$url), [
            RequestOptions::READ_TIMEOUT => 10,
            RequestOptions::STREAM => true,
        ])->wait()->getBody();

        try {
            self::assertSame('hel', $body->read(8192));
        } finally {
            $body->close();
        }
    }

    public static function streamOptionProvider(): iterable
    {
        yield 'buffered' => [false];
        yield 'streamed' => [true];
    }

    public function testHonorsReadTimeout(): void
    {
        Server::flush();
        $handler = new StreamHandler();
        $response = $handler(
            new Request('GET', Server::$url.'guzzle-server/read-timeout'),
            [
                RequestOptions::READ_TIMEOUT => 1.5,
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

    public function testReadsStreamedChunkedBodyIncrementally(): void
    {
        Server::flush();
        $handler = new StreamHandler();
        $response = $handler(
            new Request('GET', Server::$url.'guzzle-server/drip-timeout'),
            [RequestOptions::STREAM => true]
        )->wait();
        $body = $response->getBody();

        // The server sends one byte every 100ms, so a read that waits to fill
        // the requested length returns the whole body.
        $data = $body->read(8192);
        self::assertNotSame('', $data);
        self::assertLessThan(20, \strlen($data));

        self::assertSame(\str_repeat('.', 20), $data.$body->getContents());
    }

    public function testReadsStreamedChunkedBodyAsItArrivesWhileConnectionStaysOpen(): void
    {
        Server::flush();
        Server::enqueueRawByteParts([
            "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n1\r\na\r\n",
            1000,
            "1\r\nb\r\n0\r\n\r\n",
            5000,
        ]);
        $handler = new StreamHandler();
        $body = $handler(new Request('GET', Server::$url), [
            RequestOptions::READ_TIMEOUT => 0.5,
            RequestOptions::STREAM => true,
        ])->wait()->getBody();

        try {
            self::assertSame('a', $body->read(8192));

            try {
                $body->read(8192);
                self::fail('Expected TimeoutException');
            } catch (Psr7\Exception\TimeoutException $e) {
            }

            self::assertSame('b', self::readAfterTimeouts($body));
            self::assertTrue($body->eof());
        } finally {
            $body->close();
        }
    }

    public function testCompletesBufferedChunkedBodyWhileConnectionStaysOpen(): void
    {
        Server::flush();
        Server::enqueueRawByteParts([
            "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n1\r\na\r\n",
            200,
            "1\r\nb\r\n0\r\n\r\n",
            5000,
        ]);
        $handler = new StreamHandler();
        $response = $handler(new Request('GET', Server::$url), [RequestOptions::READ_TIMEOUT => 1])->wait();

        self::assertSame('ab', (string) $response->getBody());
    }

    public function testReadsStreamedChunkedTlsBodyAsItArrives(): void
    {
        $this->skipIfTlsHttpServerIsUnavailable();
        [$address, $certificate, $process, $pipes] = $this->startTlsHttpServer('chunked');
        $body = null;

        try {
            \fwrite($pipes[0], "\n");
            $handler = new StreamHandler();
            $response = $handler(new Request('GET', 'https://'.$address), [
                RequestOptions::READ_TIMEOUT => 0.2,
                RequestOptions::STREAM => true,
                RequestOptions::VERIFY => false,
            ])->wait();
            $body = $response->getBody();

            // The first chunk arrived with the headers, so reading it must not
            // wait for the idle timeout.
            self::assertSame('a', $body->read(8192));
            self::assertFalse($body->getMetadata('timed_out'));

            try {
                $body->read(8192);
                self::fail('Expected TimeoutException');
            } catch (Psr7\Exception\TimeoutException $e) {
            }

            // PHP's TLS streams keep reporting the earlier timeout, which must
            // not discard bytes that arrive later.
            \fwrite($pipes[0], "\n");
            self::assertSame('b', self::readAfterTimeouts($body));

            // The server keeps the connection open after the last chunk.
            \fwrite($pipes[0], "\n");
            self::assertSame('c', self::readAfterTimeouts($body));
            self::assertTrue($body->eof());
        } finally {
            if ($body !== null) {
                $body->close();
            }
            $this->stopTlsHttpServer($process, $pipes, $certificate);
        }
    }

    public function testCompletesBufferedChunkedTlsBodyWhileConnectionStaysOpen(): void
    {
        $this->skipIfTlsHttpServerIsUnavailable();
        [$address, $certificate, $process, $pipes] = $this->startTlsHttpServer('chunked');

        try {
            \fwrite($pipes[0], "\n\n\n");
            $handler = new StreamHandler();
            $response = $handler(new Request('GET', 'https://'.$address), [
                RequestOptions::READ_TIMEOUT => 2,
                RequestOptions::VERIFY => false,
            ])->wait();

            self::assertSame('abc', (string) $response->getBody());
        } finally {
            $this->stopTlsHttpServer($process, $pipes, $certificate);
        }
    }

    public function testThrowsResponseTimeoutExceptionWhenDrainingResponseBodyTimesOut(): void
    {
        Server::flush();
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url.'guzzle-server/read-timeout');
        $stats = null;
        $exception = null;

        try {
            $handler(
                $request,
                [
                    RequestOptions::READ_TIMEOUT => 1.5,
                    'on_stats' => static function (TransferStats $transferStats) use (&$stats): void {
                        $stats = $transferStats;
                    },
                ]
            )->wait();
            self::fail('Expected ResponseTimeoutException');
        } catch (ResponseTimeoutException $e) {
            $exception = $e;
            self::assertSame($request, $e->getRequest());
            self::assertSame(200, $e->getResponse()->getStatusCode());
            self::assertSame('Timed out while transferring the response body', $e->getMessage());
            self::assertInstanceOf(Psr7\Exception\TimeoutException::class, $e->getPrevious());
            self::assertNotInstanceOf(NetworkExceptionInterface::class, $e);
        }

        self::assertInstanceOf(TransferStats::class, $stats);
        self::assertTrue($stats->hasResponse());
        self::assertSame($exception->getResponse(), $stats->getResponse());
        self::assertSame($exception, $stats->getHandlerErrorData());
    }

    public function testThrowsResponseTimeoutExceptionWhenDrainingGzipBodyTimesOut(): void
    {
        Server::flush();
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url.'guzzle-server/read-timeout-gzip');
        $stats = null;
        $exception = null;

        try {
            $handler(
                $request,
                [
                    'decode_content' => true,
                    RequestOptions::READ_TIMEOUT => 1.5,
                    'on_stats' => static function (TransferStats $transferStats) use (&$stats): void {
                        $stats = $transferStats;
                    },
                ]
            )->wait();
            self::fail('Expected ResponseTimeoutException');
        } catch (ResponseTimeoutException $e) {
            $exception = $e;
            self::assertSame($request, $e->getRequest());
            self::assertSame(200, $e->getResponse()->getStatusCode());
            self::assertSame('Timed out while transferring the response body', $e->getMessage());
            self::assertInstanceOf(Psr7\Exception\TimeoutException::class, $e->getPrevious());
            self::assertNotInstanceOf(NetworkExceptionInterface::class, $e);
        }

        self::assertInstanceOf(TransferStats::class, $stats);
        self::assertTrue($stats->hasResponse());
        self::assertSame($exception->getResponse(), $stats->getResponse());
        self::assertSame($exception, $stats->getHandlerErrorData());
    }

    public function testTimeoutAbortsDrainingWhenResponseBodyArrivesSlowly(): void
    {
        Server::flush();
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url.'guzzle-server/drip-timeout');
        $stats = null;
        $exception = null;

        try {
            $handler(
                $request,
                [
                    RequestOptions::TIMEOUT => 1.5,
                    'on_stats' => static function (TransferStats $transferStats) use (&$stats): void {
                        $stats = $transferStats;
                    },
                ]
            )->wait();
            self::fail('Expected ResponseTimeoutException');
        } catch (ResponseTimeoutException $e) {
            $exception = $e;
            self::assertSame($request, $e->getRequest());
            self::assertSame(200, $e->getResponse()->getStatusCode());
            self::assertSame('Timed out while transferring the response body', $e->getMessage());
            self::assertInstanceOf(Psr7\Exception\TimeoutException::class, $e->getPrevious());
            self::assertNotInstanceOf(NetworkExceptionInterface::class, $e);
        }

        self::assertInstanceOf(TransferStats::class, $stats);
        self::assertTrue($stats->hasResponse());
        self::assertSame($exception->getResponse(), $stats->getResponse());
        self::assertSame($exception, $stats->getHandlerErrorData());
    }

    public function testTimeoutAbortsDrainingWhenReadTimeoutIsLonger(): void
    {
        Server::flush();
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url.'guzzle-server/drip-timeout');

        try {
            $handler(
                $request,
                [
                    RequestOptions::TIMEOUT => 1.5,
                    RequestOptions::READ_TIMEOUT => 10,
                ]
            )->wait();
            self::fail('Expected ResponseTimeoutException');
        } catch (ResponseTimeoutException $e) {
            self::assertSame($request, $e->getRequest());
            self::assertSame(200, $e->getResponse()->getStatusCode());
            self::assertSame('Timed out while transferring the response body', $e->getMessage());
        }
    }

    public function testReadTimeoutAbortsDrainingWhenBodyStallsWithinDeadline(): void
    {
        Server::flush();
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url.'guzzle-server/stall-brief');

        try {
            $handler(
                $request,
                [
                    RequestOptions::TIMEOUT => 10,
                    RequestOptions::READ_TIMEOUT => 1.0,
                ]
            )->wait();
            self::fail('Expected ResponseTimeoutException');
        } catch (ResponseTimeoutException $e) {
            self::assertSame($request, $e->getRequest());
            self::assertSame(200, $e->getResponse()->getStatusCode());
            self::assertSame('Timed out while transferring the response body', $e->getMessage());
            self::assertInstanceOf(Psr7\Exception\TimeoutException::class, $e->getPrevious());
        }
    }

    public function testTimeoutDoesNotCapStreamedBodyIdleTime(): void
    {
        Server::flush();
        $handler = new StreamHandler();
        $response = $handler(
            new Request('GET', Server::$url.'guzzle-server/stall-brief'),
            [
                RequestOptions::TIMEOUT => 1.0,
                RequestOptions::STREAM => true,
            ]
        )->wait();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('partial-rest', $response->getBody()->getContents());
    }

    public function testZeroReadTimeoutDisablesTheIdleTimeout(): void
    {
        Server::flush();
        $handler = new StreamHandler();
        $previous = \ini_set('default_socket_timeout', '1');

        try {
            $response = $handler(
                new Request('GET', Server::$url.'guzzle-server/stall-brief'),
                [RequestOptions::READ_TIMEOUT => 0]
            )->wait();
        } finally {
            if ($previous !== false) {
                \ini_set('default_socket_timeout', $previous);
            }
        }

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('partial-rest', (string) $response->getBody());
    }

    public function testUnsetTimeoutDoesNotInheritDefaultSocketTimeoutIniWhenBuffering(): void
    {
        Server::flush();
        $handler = new StreamHandler();
        $previous = \ini_set('default_socket_timeout', '1');

        try {
            $response = $handler(
                new Request('GET', Server::$url.'guzzle-server/stall-brief'),
                [RequestOptions::TIMEOUT => 0]
            )->wait();
        } finally {
            if ($previous !== false) {
                \ini_set('default_socket_timeout', $previous);
            }
        }

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('partial-rest', (string) $response->getBody());
    }

    public function testUnsetTimeoutDoesNotInheritDefaultSocketTimeoutIniWhenStreaming(): void
    {
        Server::flush();
        $handler = new StreamHandler();
        $previous = \ini_set('default_socket_timeout', '1');

        try {
            $response = $handler(
                new Request('GET', Server::$url.'guzzle-server/stall-brief'),
                [RequestOptions::STREAM => true]
            )->wait();
            $body = $response->getBody()->getContents();
        } finally {
            if ($previous !== false) {
                \ini_set('default_socket_timeout', $previous);
            }
        }

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('partial-rest', $body);
    }

    public function testTimeoutAbortsDrainingWhenGzipBodyArrivesSlowly(): void
    {
        Server::flush();
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url.'guzzle-server/drip-timeout-gzip');

        try {
            $handler(
                $request,
                [
                    'decode_content' => true,
                    RequestOptions::TIMEOUT => 1.5,
                ]
            )->wait();
            self::fail('Expected ResponseTimeoutException');
        } catch (ResponseTimeoutException $e) {
            self::assertSame($request, $e->getRequest());
            self::assertSame(200, $e->getResponse()->getStatusCode());
            self::assertSame('Timed out while transferring the response body', $e->getMessage());
            self::assertInstanceOf(Psr7\Exception\TimeoutException::class, $e->getPrevious());
        }
    }

    public function testTimeoutAbortsDrainingWhileStackedCodingsAreDecoded(): void
    {
        // The only transport read decodes to every byte that is left to drain.
        $body = \gzencode(\gzencode(\str_repeat('.', 16384)));
        Server::flush();
        Server::enqueue([new Response(200, ['Content-Encoding' => 'gzip, gzip', 'Content-Length' => (string) \strlen($body)], $body)]);
        $sink = FnStream::decorate(Psr7\Utils::streamFor(), [
            'write' => static function (string $string): int {
                // Windows can wake a little early.
                \usleep(1600000);

                return \strlen($string);
            },
        ]);

        $this->expectException(ResponseTimeoutException::class);
        $this->expectExceptionMessage('Timed out while transferring the response body');

        (new StreamHandler())(new Request('GET', Server::$url), [
            'decode_content' => true,
            'sink' => $sink,
            RequestOptions::TIMEOUT => 1.5,
        ])->wait();
    }

    public function testTimeoutDoesNotApplyToStreamedResponseBody(): void
    {
        Server::flush();
        $handler = new StreamHandler();
        $response = $handler(
            new Request('GET', Server::$url.'guzzle-server/drip-timeout'),
            [
                RequestOptions::TIMEOUT => 1.5,
                RequestOptions::STREAM => true,
            ]
        )->wait();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(\str_repeat('.', 20), $response->getBody()->getContents());
    }

    public function testTimeoutAllowsSlowResponseBodyToCompleteWithinDeadline(): void
    {
        Server::flush();
        $handler = new StreamHandler();
        $response = $handler(
            new Request('GET', Server::$url.'guzzle-server/drip-timeout'),
            [RequestOptions::TIMEOUT => 30]
        )->wait();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(\str_repeat('.', 20), (string) $response->getBody());
    }

    public function testTimeoutRejectsResponseWhenHeadersExceedDeadline(): void
    {
        Server::flush();
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url.'guzzle-server/drip-timeout-headers');
        $stats = null;
        $exception = null;

        try {
            $handler(
                $request,
                [
                    RequestOptions::TIMEOUT => 0.7,
                    'on_stats' => static function (TransferStats $transferStats) use (&$stats): void {
                        $stats = $transferStats;
                    },
                ]
            )->wait();
            self::fail('Expected ResponseTimeoutException');
        } catch (ResponseTimeoutException $e) {
            $exception = $e;
            self::assertSame($request, $e->getRequest());
            self::assertSame(200, $e->getResponse()->getStatusCode());
            self::assertSame('Timed out while receiving the response headers', $e->getMessage());
            self::assertNull($e->getPrevious());
            self::assertNotInstanceOf(NetworkExceptionInterface::class, $e);
            self::assertTrue($e->getResponse()->getBody()->isReadable());
        }

        self::assertInstanceOf(TransferStats::class, $stats);
        self::assertTrue($stats->hasResponse());
        self::assertSame($exception->getResponse(), $stats->getResponse());
        self::assertSame($exception, $stats->getHandlerErrorData());
    }

    public function testTimeoutRejectsStreamedResponseWhenHeadersExceedDeadline(): void
    {
        Server::flush();
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url.'guzzle-server/drip-timeout-headers');

        try {
            $handler(
                $request,
                [
                    RequestOptions::TIMEOUT => 0.7,
                    RequestOptions::STREAM => true,
                ]
            )->wait();
            self::fail('Expected ResponseTimeoutException');
        } catch (ResponseTimeoutException $e) {
            self::assertSame($request, $e->getRequest());
            self::assertSame(200, $e->getResponse()->getStatusCode());
            self::assertSame('Timed out while receiving the response headers', $e->getMessage());
            self::assertFalse($e->getResponse()->getBody()->isReadable());
        }
    }

    public function testTimeoutRejectsRequestWithoutResponse(): void
    {
        Server::flush();
        Server::enqueueRawByteParts([10000]);
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $start = Clock::now();

        try {
            $handler($request, [RequestOptions::TIMEOUT => 0.5])->wait();
            self::fail('Expected NetworkTimeoutException');
        } catch (NetworkTimeoutException $e) {
            self::assertSame($request, $e->getRequest());
            self::assertSame('Timed out while receiving the response headers', $e->getMessage());
            self::assertInstanceOf(\RuntimeException::class, $e->getPrevious());
        }

        // The server closes the connection after ten seconds.
        self::assertLessThan(5, Clock::now() - $start);
    }

    public function testReadTimeoutRejectsRequestWithoutResponseWithinDeadline(): void
    {
        Server::flush();
        Server::enqueueRawByteParts([10000]);
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);
        $start = Clock::now();

        try {
            $handler($request, [RequestOptions::TIMEOUT => 10, RequestOptions::READ_TIMEOUT => 0.5])->wait();
            self::fail('Expected NetworkException');
        } catch (NetworkException $e) {
            self::assertSame($request, $e->getRequest());
            self::assertStringContainsString('HTTP request failed!', $e->getMessage());
            // PHP does not report that the wait timed out.
            self::assertNotInstanceOf(NetworkTimeoutException::class, $e);
        }

        // The server closes the connection after ten seconds.
        self::assertLessThan(5, Clock::now() - $start);
    }

    /**
     * @dataProvider responseHeaderTimeoutProvider
     */
    public function testTimeoutRejectsInterimResponsesWithoutFinalResponse(string $option): void
    {
        Server::flush();
        Server::enqueueRawByteParts(["HTTP/1.1 103 Early Hints\r\n\r\nHTTP/1.1 103 Early Hints\r\n\r\n", 3000]);
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);

        try {
            $handler($request, [$option => 0.5])->wait();
            self::fail('Expected NetworkTimeoutException');
        } catch (NetworkTimeoutException $e) {
            self::assertSame($request, $e->getRequest());
            self::assertSame('Timed out while receiving the response headers', $e->getMessage());
        }
    }

    public static function responseHeaderTimeoutProvider(): iterable
    {
        yield 'timeout' => [RequestOptions::TIMEOUT];
        yield 'read_timeout' => [RequestOptions::READ_TIMEOUT];
    }

    public function testTimeoutRejectsRequestWhenInterimResponsesExceedDeadline(): void
    {
        Server::flush();
        $earlyHints = "HTTP/1.1 103 Early Hints\r\n\r\n";
        Server::enqueueRawByteParts([
            $earlyHints.$earlyHints,
            200,
            $earlyHints,
            200,
            $earlyHints,
            200,
            "HTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\nhello",
        ]);
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);

        try {
            $handler($request, [RequestOptions::TIMEOUT => 0.5])->wait();
            self::fail('Expected NetworkTimeoutException');
        } catch (NetworkTimeoutException $e) {
            self::assertSame($request, $e->getRequest());
            self::assertSame('Timed out while receiving the response headers', $e->getMessage());
        }
    }

    public function testTimeoutAllowsFinalResponseAfterSeveralInterimResponses(): void
    {
        Server::flush();
        Server::enqueueRawBytes("HTTP/1.1 103 Early Hints\r\n\r\nHTTP/1.1 103 Early Hints\r\n\r\nHTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\nhello");
        $handler = new StreamHandler();
        $response = $handler(new Request('GET', Server::$url), [RequestOptions::TIMEOUT => 30])->wait();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('hello', (string) $response->getBody());
    }

    public function testNestedRequestDoesNotClearResponseDeadline(): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url.'guzzle-server/drip-timeout-headers');
        $nestedResponse = null;

        try {
            $handler($request, [
                RequestOptions::TIMEOUT => 0.7,
                RequestOptions::STREAM => true,
                'progress' => static function () use ($handler, &$nestedResponse): void {
                    if ($nestedResponse === null) {
                        $nestedResponse = $handler(new Request('GET', Server::$url), [
                            RequestOptions::TIMEOUT => 0,
                        ])->wait();
                    }
                },
            ])->wait();
            self::fail('Expected ResponseTimeoutException');
        } catch (ResponseTimeoutException $e) {
            self::assertSame($request, $e->getRequest());
            self::assertSame('Timed out while receiving the response headers', $e->getMessage());
        }

        self::assertInstanceOf(ResponseInterface::class, $nestedResponse);
        self::assertSame('hi there', (string) $nestedResponse->getBody());
    }

    public function testHandlesGarbageHttpServerGracefully(): void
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
            self::assertMatchesRegularExpression('/refused/i', $e->getMessage());
        } catch (RequestException $e) {
            self::assertMatchesRegularExpression(
                '/HTTP invalid response format|An error was encountered while creating the response/',
                $e->getMessage()
            );
        }
    }

    public function testHandlesInvalidStatusCodeGracefully(): void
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
            self::assertNotInstanceOf(ResponseException::class, $e);
            self::assertInstanceOf(\RuntimeException::class, $e->getPrevious());
            self::assertInstanceOf(TransferStats::class, $stats);
            self::assertFalse($stats->hasResponse());
            self::assertNull($stats->getResponse());
            self::assertSame($e, $stats->getHandlerErrorData());
        }
    }

    /**
     * @dataProvider cutOffResponseHeadersProvider
     */
    public function testRejectsResponseHeadersCutOffByConnectionClose(string $bytes): void
    {
        Server::flush();
        Server::enqueueRawBytes($bytes);
        $handler = new StreamHandler();
        $request = new Request('GET', Server::$url);

        try {
            $handler($request, [])->wait();
            self::fail('Expected NetworkException');
        } catch (NetworkException $e) {
            self::assertSame($request, $e->getRequest());
            self::assertSame('The connection closed before a complete response header block was received', $e->getMessage());
            self::assertNotInstanceOf(ConnectException::class, $e);
            self::assertNotInstanceOf(NetworkTimeoutException::class, $e);
        }
    }

    public static function cutOffResponseHeadersProvider(): iterable
    {
        $earlyHints = "HTTP/1.1 103 Early Hints\r\n\r\n";

        yield 'inside a header line' => ["HTTP/1.1 200 OK\r\nFoo: Ba"];
        yield 'before the empty line' => ["HTTP/1.1 200 OK\r\nFoo: Bar\r\n"];
        yield 'after two interim responses' => [$earlyHints.$earlyHints];
        yield 'before the empty line, after two interim responses' => [$earlyHints.$earlyHints."HTTP/1.1 200 OK\r\nFoo: Bar\r\n"];
        yield 'inside the empty line, after two interim responses' => [$earlyHints.$earlyHints."HTTP/1.1 200 OK\r\nFoo: Bar\r\n\r"];
    }

    public function testRejectsNonHttpSchemes(): void
    {
        $handler = new StreamHandler();
        $body = FnStream::decorate(Psr7\Utils::streamFor('secret'), [
            'getSize' => static function (): ?int {
                return null;
            },
            '__toString' => static function (): string {
                self::fail('The body must not be consumed for an unsupported URI');
            },
            'read' => static function (): string {
                self::fail('The body must not be consumed for an unsupported URI');
            },
        ]);

        $this->expectException(RequestException::class);
        $this->expectExceptionMessage("The scheme 'file' is not supported.");

        $handler(
            new Request('GET', 'file:///etc/passwd', [], $body),
            [
                RequestOptions::STREAM => true,
            ]
        )->wait();
    }

    /**
     * @dataProvider uriMissingSchemeOrHostProvider
     */
    public function testRejectsRequestUriMissingSchemeOrHost(string $uri): void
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

    public function testResponseMessageIsBuiltViaResponseFactory(): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', 'http://example.com');
        $factory = new Psr17SpyFactory();

        $headers = [
            'HTTP/1.1 201 Created',
            'Foo: Bar',
        ];

        /** @var ResponseInterface $response */
        $response = $this->invokeStreamHandlerCreateResponse(
            $handler,
            $request,
            [RequestOptions::RESPONSE_FACTORY => $factory],
            Psr7\Utils::streamFor('body'),
            $headers
        )->wait();

        self::assertInstanceOf(SpyResponse::class, $response);
        self::assertSame(1, $factory->createResponseCalls);
        self::assertSame(201, $response->getStatusCode());
        self::assertSame('Created', $response->getReasonPhrase());
        self::assertSame('Bar', $response->getHeaderLine('Foo'));
        self::assertSame('1.1', $response->getProtocolVersion());
        self::assertSame('body', (string) $response->getBody());
    }

    public function testResponsePreservesMixedCaseDuplicateHeaders(): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', 'http://example.com');

        // Different-case duplicates are kept as separate keys by parseHeaders;
        // the response must merge them (withAddedHeader), not drop one.
        $headers = [
            'HTTP/1.1 200 OK',
            'Set-Cookie: a=1',
            'set-cookie: b=2',
        ];

        /** @var ResponseInterface $response */
        $response = $this->invokeStreamHandlerCreateResponse($handler, $request, [], Psr7\Utils::streamFor(''), $headers)->wait();

        self::assertSame(['a=1', 'b=2'], $response->getHeader('Set-Cookie'));
        self::assertSame('a=1, b=2', $response->getHeaderLine('Set-Cookie'));
    }

    public function testResponseAppliesDefaultReasonPhraseForAbsentReason(): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', 'http://example.com');

        /** @var ResponseInterface $ok */
        $ok = $this->invokeStreamHandlerCreateResponse($handler, $request, [], Psr7\Utils::streamFor(''), ['HTTP/1.1 200'])->wait();
        self::assertSame('OK', $ok->getReasonPhrase());

        $unknown = new StreamHandler();
        /** @var ResponseInterface $unknownResponse */
        $unknownResponse = $this->invokeStreamHandlerCreateResponse($unknown, $request, [], Psr7\Utils::streamFor(''), ['HTTP/1.1 599'])->wait();
        self::assertSame(599, $unknownResponse->getStatusCode());
        self::assertSame('', $unknownResponse->getReasonPhrase());
    }

    public function testResponsePreservesProtocolVersion(): void
    {
        $handler = new StreamHandler();
        $request = new Request('GET', 'http://example.com');

        /** @var ResponseInterface $response */
        $response = $this->invokeStreamHandlerCreateResponse($handler, $request, [], Psr7\Utils::streamFor(''), ['HTTP/1.0 200 OK'])->wait();

        self::assertSame('1.0', $response->getProtocolVersion());
    }

    public function testResponseBodyIsBuiltViaStreamFactory(): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $factory = new Psr17SpyFactory();

        $response = $handler(new Request('GET', Server::$url), [
            RequestOptions::STREAM_FACTORY => $factory,
            RequestOptions::RESPONSE_FACTORY => $factory,
        ])->wait();

        self::assertInstanceOf(SpyResponse::class, $response);
        self::assertInstanceOf(SpyStream::class, $response->getBody());
        self::assertSame('hi there', (string) $response->getBody());
        self::assertGreaterThanOrEqual(1, $factory->createStreamFromResourceCalls);
    }

    public function testStreamOptionBodyIsBuiltViaStreamFactory(): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $factory = new Psr17SpyFactory();

        $response = $handler(new Request('GET', Server::$url), [
            RequestOptions::STREAM => true,
            RequestOptions::STREAM_FACTORY => $factory,
            RequestOptions::RESPONSE_FACTORY => $factory,
        ])->wait();

        self::assertSame('hi there', (string) $response->getBody());
        // The stream option short-circuits sink creation, so only the body
        // source is wrapped by the stream factory, beneath Guzzle's decorators.
        self::assertSame(1, $factory->createStreamFromResourceCalls);
    }

    public function testDoesNotClassifyStreamFactoryFailureByItsMessage(): void
    {
        $previous = new \RuntimeException('Connection refused');
        $factory = $this->createMock(StreamFactoryInterface::class);
        $factory->method('createStreamFromResource')->willThrowException($previous);

        try {
            $this->getSendResult([RequestOptions::STREAM_FACTORY => $factory]);
            self::fail('Expected RequestException');
        } catch (RequestException $e) {
            self::assertSame('Connection refused', $e->getMessage());
            self::assertSame($previous, $e->getPrevious());
        }
    }

    public function testRedirectResponseBodyIsBuiltViaStreamFactory(): void
    {
        Server::flush();
        Server::enqueue([
            new Response(302, ['Location' => Server::$url, 'Content-Length' => '11'], 'redirecting'),
        ]);
        $handler = new StreamHandler();
        $factory = new Psr17SpyFactory();

        $response = $handler(new Request('GET', Server::$url), [
            RequestOptions::SINK => Psr7\Utils::streamFor(),
            RequestOptions::STREAM_FACTORY => $factory,
            '__guzzle_handles_redirects' => true,
        ])->wait();

        self::assertInstanceOf(SpyStream::class, $response->getBody());
        self::assertSame('redirecting', (string) $response->getBody());
    }

    public function testGzipDecodeRoutesBodySourceThroughStreamFactory(): void
    {
        $gzip = \gzencode('decoded');
        self::assertIsString($gzip);

        $resource = Psr7\Utils::tryFopen('php://temp', 'r+');
        \fwrite($resource, $gzip);
        \rewind($resource);

        $handler = new StreamHandler();
        $request = new Request('GET', 'http://example.com');
        $factory = new Psr17SpyFactory();

        $headers = [
            'HTTP/1.1 200 OK',
            'Content-Encoding: gzip',
        ];

        /** @var ResponseInterface $response */
        $response = $this->invokeStreamHandlerCreateResponse($handler, $request, [
            RequestOptions::STREAM => true,
            RequestOptions::DECODE_CONTENT => true,
            RequestOptions::STREAM_FACTORY => $factory,
        ], $resource, $headers)->wait();

        self::assertSame('decoded', (string) $response->getBody());
        // The transport resource is wrapped via the stream factory once, up
        // front; the decode path then layers its decoder over that stream.
        self::assertSame(1, $factory->createStreamFromResourceCalls);

        // A non-decoded streamed body source is wrapped exactly the same way.
        $plainResource = Psr7\Utils::tryFopen('php://temp', 'r+');
        \fwrite($plainResource, 'plain');
        \rewind($plainResource);

        $plainHandler = new StreamHandler();
        $plainFactory = new Psr17SpyFactory();

        /** @var ResponseInterface $plainResponse */
        $plainResponse = $this->invokeStreamHandlerCreateResponse($plainHandler, $request, [
            RequestOptions::STREAM => true,
            RequestOptions::STREAM_FACTORY => $plainFactory,
        ], $plainResource, ['HTTP/1.1 200 OK'])->wait();

        self::assertSame('plain', (string) $plainResponse->getBody());
        self::assertSame(1, $plainFactory->createStreamFromResourceCalls);
    }

    public function testCallerResourceSinkIsNotClosedWhenBodyClosesWithCustomStreamFactory(): void
    {
        $this->queueRes();
        $handler = new StreamHandler();
        $factory = new Psr17SpyFactory();
        $sink = Psr7\Utils::tryFopen('php://temp', 'r+');

        $response = $handler(new Request('GET', Server::$url), [
            RequestOptions::SINK => $sink,
            RequestOptions::STREAM_FACTORY => $factory,
            RequestOptions::RESPONSE_FACTORY => $factory,
        ])->wait();

        self::assertSame('hi there', (string) $response->getBody());
        self::assertGreaterThanOrEqual(1, $factory->createStreamFromResourceCalls);

        // Closing the response body must detach the caller's resource without
        // closing it (the FnStream close => detach contract).
        $response->getBody()->close();
        self::assertIsResource($sink);
        \fclose($sink);
    }

    public function testCallerOwnedWriteOnlyResourceSinkDoesNotUseStreamFactory(): void
    {
        $tmpfname = \tempnam(\sys_get_temp_dir(), 'guzzle-sink');
        self::assertIsString($tmpfname);
        $sink = null;

        try {
            $this->queueRes();
            $handler = new StreamHandler();
            $factory = new StrictReadableResourceStreamFactory();
            $sink = Psr7\Utils::tryFopen($tmpfname, 'w');

            $response = $handler(new Request('GET', Server::$url), [
                RequestOptions::SINK => $sink,
                RequestOptions::STREAM_FACTORY => $factory,
            ])->wait();

            self::assertSame(200, $response->getStatusCode());
            // Only the transport resource should go through the factory; the
            // caller-owned write-only sink must keep Guzzle's resource wrapper.
            self::assertSame(1, $factory->createStreamFromResourceCalls);
            $response->getBody()->close();
            self::assertIsResource($sink);
            \fclose($sink);
            $sink = null;
            self::assertSame('hi there', \file_get_contents($tmpfname));
        } finally {
            if (\is_resource($sink)) {
                \fclose($sink);
            }
            @\unlink($tmpfname);
        }
    }

    public function testFilePathSinkUsesLazyOpenStreamWithCustomStreamFactory(): void
    {
        $tmpfname = \tempnam(\sys_get_temp_dir(), 'guzzle-sink');
        self::assertIsString($tmpfname);

        $body = null;
        try {
            $this->queueRes();
            $handler = new StreamHandler();
            $factory = new Psr17SpyFactory();

            $response = $handler(new Request('GET', Server::$url), [
                RequestOptions::SINK => $tmpfname,
                RequestOptions::STREAM_FACTORY => $factory,
                RequestOptions::RESPONSE_FACTORY => $factory,
            ])->wait();

            $body = $response->getBody();
            // String path sinks keep lazy open semantics and must not be routed
            // through the stream factory.
            self::assertInstanceOf(Psr7\LazyOpenStream::class, $body);
            self::assertNotInstanceOf(SpyStream::class, $body);
            self::assertSame($tmpfname, $body->getMetadata('uri'));
            self::assertSame('hi there', (string) $body);
        } finally {
            if ($body !== null) {
                $body->close();
            }
            @\unlink($tmpfname);
        }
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

    private static function requestWithProtocolVersion(string $protocolVersion): RequestInterface
    {
        return new class($protocolVersion) extends Request {
            /** @var string */
            private $protocolVersion;

            public function __construct(string $protocolVersion)
            {
                parent::__construct('GET', Server::$url);

                $this->protocolVersion = $protocolVersion;
            }

            public function getProtocolVersion(): string
            {
                return $this->protocolVersion;
            }

            public function withProtocolVersion(string $version): MessageInterface
            {
                if ($this->protocolVersion === $version) {
                    return $this;
                }

                $new = clone $this;
                $new->protocolVersion = $version;

                return $new;
            }
        };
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

    private static function assertResponseContentLengthPlatformException(ResponseException $e): void
    {
        self::assertNotInstanceOf(ResponseTransferException::class, $e);
        self::assertSame('Content-Length exceeds the maximum integer size supported on this platform', $e->getMessage());
        self::assertInstanceOf(\OverflowException::class, $e->getPrevious());
    }

    /**
     * @param resource|StreamInterface $stream
     * @param list<string>             $headers
     */
    private function invokeStreamHandlerCreateResponse(StreamHandler $handler, RequestInterface $request, array $options, $stream, array $headers)
    {
        $method = new \ReflectionMethod(StreamHandler::class, 'createResponse');
        if (\PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $invokingStats = false;

        return $method->invokeArgs($handler, [$request, $options, $stream, 0, $headers, Clock::now(), null, &$invokingStats]);
    }

    public function testProtocolsOptionRejectsDisallowedStreamScheme(): void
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

    private function parseProxyResult(string $url): array
    {
        $method = new \ReflectionMethod(StreamHandler::class, 'parseProxy');
        if (\PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        return $method->invokeArgs(new StreamHandler(), [$url, ProxyOptions::proxyScheme($url)]);
    }

    private function getProxyContext(string $proxy, string $uri = 'http://example.com'): array
    {
        $handler = new StreamHandler();
        $request = new Request('GET', $uri);
        $context = ['http' => []];
        $method = new \ReflectionMethod(StreamHandler::class, 'applyProxy');
        if (\PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $method->invokeArgs($handler, [$request, &$context, $proxy]);

        return $context;
    }

    public function proxyParseProvider(): array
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
            'uppercase raw transport' => [
                'SSL://proxy.example.com:8125',
                ['proxy' => 'ssl://proxy.example.com:8125', 'auth' => null],
            ],
            'scheme-less host without port defaults to 1080' => [
                'proxy.example.com',
                ['proxy' => 'tcp://proxy.example.com:1080', 'auth' => null],
            ],
            'scheme-less credentials without port defaults to 1080' => [
                'user:pass@proxy.example.com',
                ['proxy' => 'tcp://proxy.example.com:1080', 'auth' => 'Basic '.\base64_encode('user:pass')],
            ],
            'explicit http without port defaults to 1080' => [
                'http://proxy.example.com',
                ['proxy' => 'tcp://proxy.example.com:1080', 'auth' => null],
            ],
        ];
    }

    /**
     * @dataProvider proxyParseProvider
     */
    public function testTranslatesProxyForStreamContext(string $url, array $expected): void
    {
        self::assertSame($expected, $this->parseProxyResult($url));
    }

    public function testAddsProxyAuthorizationHeaderForSchemeLessCredentials(): void
    {
        $context = $this->getProxyContext('user:pass@proxy.example.com:8125');

        self::assertSame('tcp://proxy.example.com:8125', $context['http']['proxy']);
        self::assertStringContainsString(
            'Proxy-Authorization: Basic '.\base64_encode('user:pass'),
            $context['http']['header']
        );
    }

    public function testRejectsANonPrintableAsciiUriHostBeforeOpeningAStream(): void
    {
        $handler = new StreamHandler();

        try {
            $handler(new UnvalidatedUriRequest(
                new Request('GET', 'http://localhost:1/'),
                new UnvalidatedUri('http', "local\u{200B}host", 1)
            ), [])->wait();
            self::fail('An exception was not thrown');
        } catch (RequestException $e) {
            self::assertNotInstanceOf(NetworkExceptionInterface::class, $e);
            self::assertStringContainsString('must contain only printable ASCII characters', $e->getMessage());
        }
    }

    public function testRejectsAPercentEncodedUriHostBeforeOpeningAStream(): void
    {
        $handler = new StreamHandler();

        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('must not contain a percent escape');

        $handler(new Request('GET', 'http://%65vil.test:1/'), [])->wait();
    }

    public function testRejectsANoncanonicalHostHeaderBeforeOpeningAStream(): void
    {
        $handler = new StreamHandler();
        $request = (new Request('GET', 'http://example.com:1/'))->withHeader('Host', "e\u{200B}vil.test");

        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('The request Host header');

        $handler($request, [])->wait();
    }

    public function testDoesNotTransferAForeignUriHostWithAnAuthorityDelimiter(): void
    {
        Server::flush();
        Server::enqueue([new Response(200)]);

        $handler = new StreamHandler();
        $request = new UnvalidatedUriRequest(
            new Request('GET', Server::$url),
            new UnvalidatedUri('http', 'blocked.example.com@127.0.0.1', Server::$port)
        );

        try {
            $handler($request, [])->wait();
            self::fail('An exception was not thrown');
        } catch (RequestException $e) {
            self::assertStringContainsString('must be a valid RFC 3986 host', $e->getMessage());
        }

        self::assertSame([], Server::received());
    }

    public function testRejectsNonHttpSchemesBeforeANoncanonicalHost(): void
    {
        $handler = new StreamHandler();

        $this->expectException(RequestException::class);
        $this->expectExceptionMessage("The scheme 'file' is not supported.");

        $handler(new UnvalidatedUriRequest(
            new Request('GET', 'file://placeholder.test/x'),
            new UnvalidatedUri('file', "e\u{200B}vil.test", null, '/x')
        ), [])->wait();
    }

    public function testRejectsAMissingHostBeforeANoncanonicalHostHeader(): void
    {
        $handler = new StreamHandler();
        $request = (new Request('GET', 'http:/generate_204'))->withHeader('Host', "e\u{200B}vil.test");

        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('URI must include a scheme and host');

        $handler($request, [])->wait();
    }

    public function testStillAcceptsANoncanonicalNumericHost(): void
    {
        // Numeric shorthand remains valid even where the platform resolver
        // cannot reach it, so assert only that validation did not reject it.
        Server::flush();
        Server::enqueue([new Response(200)]);

        $handler = new StreamHandler();
        $message = '';

        try {
            $handler(new Request('GET', 'http://127.1:'.Server::$port.'/'), [])->wait();
        } catch (TransferException $e) {
            // Resolver failure and host rejection use sibling exception types.
            $message = $e->getMessage();
        }

        self::assertStringNotContainsString('The request URI host', $message);
    }
}
