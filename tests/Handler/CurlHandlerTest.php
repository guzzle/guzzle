<?php

declare(strict_types=1);

namespace GuzzleHttp\Tests\Handler;

use GuzzleHttp\Exception\InvalidArgumentException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ResponseTransferException;
use GuzzleHttp\Exception\TlsException;
use GuzzleHttp\Handler\Clock;
use GuzzleHttp\Handler\CurlFactory;
use GuzzleHttp\Handler\CurlFactoryInterface;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Handler\CurlShareHandleState;
use GuzzleHttp\Handler\CurlVersion;
use GuzzleHttp\Handler\EasyHandle;
use GuzzleHttp\Multiplexing;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\RequestOptions;
use GuzzleHttp\Server\Server;
use GuzzleHttp\Tests\Psr17SpyFactory;
use GuzzleHttp\Tests\SpyResponse;
use GuzzleHttp\Tests\SpyStream;
use GuzzleHttp\Tests\StrictReadableResourceStreamFactory;
use GuzzleHttp\Tests\UnvalidatedUri;
use GuzzleHttp\Tests\UnvalidatedUriRequest;
use GuzzleHttp\TransportSharing;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * @covers \GuzzleHttp\Handler\CurlHandler
 */
class CurlHandlerTest extends TestCase
{
    use TlsHttpServerFixtureTrait;

    protected function getHandler(array $options = []): CurlHandler
    {
        return new CurlHandler($options);
    }

    public function testAllowsMultiplexNoneRequests(): void
    {
        Server::flush();
        Server::enqueue([new Response()]);
        $handler = new CurlHandler();
        $response = $handler(new Request('GET', Server::$url, [], null, '1.1'), ['multiplex' => Multiplexing::NONE])->wait();

        self::assertSame(200, $response->getStatusCode());
    }

    public function testAllowsMultiplexNoneRequestsForHttp2(): void
    {
        if (!CurlVersion::supportsHttp2()) {
            self::markTestSkipped('HTTP/2 support is unavailable.');
        }

        // One half of the default stack's sync/async fork: CurlHandler
        // satisfies Multiplexing::NONE for any protocol version, while
        // CurlMultiHandlerTest pins the asynchronous HTTP/2 rejection.
        Server::flush();
        Server::enqueue([new Response()]);
        $handler = new CurlHandler();
        $response = $handler(new Request('GET', Server::$url, [], null, '2.0'), ['multiplex' => Multiplexing::NONE])->wait();

        self::assertSame(200, $response->getStatusCode());
    }

    public function testAllowsMultiplexNoneRequestsWithPersistentTransportSharing(): void
    {
        self::skipIfCurlShareIsUnavailable();

        // A blocking transfer runs alone, and even under persistent sharing
        // an in-use connection cannot be joined from another multi handle.
        Server::flush();
        Server::enqueue([new Response()]);
        $handler = new CurlHandler([
            'transport_sharing' => TransportSharing::PERSISTENT_PREFER,
        ]);
        $response = $handler(new Request('GET', Server::$url, [], null, '1.1'), ['multiplex' => Multiplexing::NONE])->wait();

        self::assertSame(200, $response->getStatusCode());
    }

    public function testCreatesCurlErrors(): void
    {
        $handler = new CurlHandler();
        $request = new Request('GET', 'http://localhost:123');

        $this->expectException(NetworkException::class);
        $this->expectExceptionMessage('cURL');
        $handler($request, ['timeout' => 0.001, 'connect_timeout' => 0.001])->wait();
    }

    public function testCryptoGroupsFailTheHandshakeWithoutACommonGroup(): void
    {
        if (!CurlVersion::supportsTlsGroups()) {
            self::markTestSkipped('TLS groups are not supported by this cURL installation.');
        }
        $this->skipIfTlsHttpServerIsUnavailable();
        [$address, $certificate, $process, $pipes] = $this->startTlsHttpServer(null, 'P-256');

        try {
            $handler = new CurlHandler();
            $request = new Request('GET', "https://$address/");
            $options = [RequestOptions::TIMEOUT => 10, RequestOptions::VERIFY => false];

            $response = $handler($request, $options + [RequestOptions::CRYPTO_GROUPS => ['secp384r1', 'secp256r1']])->wait();
            self::assertSame('ok', (string) $response->getBody());

            $this->expectException(TlsException::class);
            $this->expectExceptionMessage('cURL error 35');
            $handler($request, $options + [RequestOptions::CRYPTO_GROUPS => ['secp384r1']])->wait();
        } finally {
            $this->stopTlsHttpServer($process, $pipes, $certificate);
        }
    }

    public function testProxyTlsVerifiesAnHttpsProxy(): void
    {
        if (!CurlVersion::supportsHttpsProxy() || !CurlVersion::supportsProxyTlsReuseMatching()) {
            self::markTestSkipped('HTTP requests through an HTTPS proxy with proxy TLS settings are not supported by this cURL installation.');
        }
        $this->skipIfTlsHttpServerIsUnavailable();
        [$address, $certificate, $process, $pipes] = $this->startTlsHttpServer();

        try {
            $handler = new CurlHandler();
            $request = new Request('GET', 'http://example.com/');
            $options = [RequestOptions::PROXY => "https://$address", RequestOptions::TIMEOUT => 10];

            $response = $handler($request, $options + [RequestOptions::PROXY_TLS => ['verify' => $certificate]])->wait();
            self::assertSame('ok', (string) $response->getBody());

            $this->expectException(TlsException::class);
            $this->expectExceptionMessage('cURL error 60');
            $handler($request, $options + [RequestOptions::VERIFY => $certificate])->wait();
        } finally {
            $this->stopTlsHttpServer($process, $pipes, $certificate);
        }
    }

    public function testRedactsUserInfoInErrors(): void
    {
        $handler = new CurlHandler();
        $request = new Request('GET', 'http://my_user:secretPass@localhost:123');

        try {
            $handler($request, ['timeout' => 0.001, 'connect_timeout' => 0.001])->wait();
            $this->fail('Must throw an Exception.');
        } catch (\Throwable $e) {
            $this->assertStringNotContainsString('secretPass', $e->getMessage());
        }
    }

    public function testResponseMessageAndBodyAreBuiltViaConfiguredFactories(): void
    {
        Server::flush();
        Server::enqueue([new Response(200, ['Foo' => 'Bar'], 'hi there')]);
        $handler = new CurlHandler();
        $factory = new Psr17SpyFactory();

        $response = $handler(new Request('GET', Server::$url), [
            RequestOptions::STREAM_FACTORY => $factory,
            RequestOptions::RESPONSE_FACTORY => $factory,
        ])->wait();

        self::assertInstanceOf(SpyResponse::class, $response);
        self::assertInstanceOf(SpyStream::class, $response->getBody());
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Bar', $response->getHeaderLine('Foo'));
        self::assertSame('hi there', (string) $response->getBody());
        self::assertSame(1, $factory->createResponseCalls);
        self::assertGreaterThanOrEqual(1, $factory->createStreamFromResourceCalls);
    }

    public function testCallerOwnedWriteOnlyResourceSinkDoesNotUseStreamFactory(): void
    {
        $tmpfname = \tempnam(\sys_get_temp_dir(), 'guzzle-sink');
        self::assertIsString($tmpfname);
        $sink = null;

        try {
            Server::flush();
            Server::enqueue([new Response(200, [], 'hi there')]);
            $handler = new CurlHandler();
            $factory = new StrictReadableResourceStreamFactory();
            $sink = Psr7\Utils::tryFopen($tmpfname, 'w');

            $response = $handler(new Request('GET', Server::$url), [
                RequestOptions::SINK => $sink,
                RequestOptions::STREAM_FACTORY => $factory,
            ])->wait();

            self::assertSame(200, $response->getStatusCode());
            self::assertSame(0, $factory->createStreamFromResourceCalls);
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

    public function testReusesHandles(): void
    {
        Server::flush();
        $response = new Response(200);
        Server::enqueue([$response, $response]);
        $a = new CurlHandler();
        $request = new Request('GET', Server::$url);
        self::assertInstanceOf(FulfilledPromise::class, $a($request, []));
        self::assertInstanceOf(FulfilledPromise::class, $a($request, []));
    }

    /**
     * @dataProvider maxIdleHandlesProvider
     */
    public function testMaxIdleHandlesControlsRetention(array $options, int $expected): void
    {
        if (isset($options['transport_sharing'])) {
            self::skipIfCurlShareIsUnavailable();
        }

        $handler = new CurlHandler($options);
        $factory = self::readFactory($handler);
        $easyHandles = [];
        for ($i = 0; $i <= $expected; ++$i) {
            $easyHandles[] = $factory->create(new Request('GET', Server::$url), []);
        }

        foreach ($easyHandles as $easy) {
            $factory->release($easy);
        }

        self::assertCount($expected, self::readIdleHandles($factory));
    }

    public static function maxIdleHandlesProvider(): iterable
    {
        yield 'default' => [[], 3];
        yield 'null' => [['max_idle_handles' => null], 3];
        yield 'disabled' => [['max_idle_handles' => 0], 0];
        yield 'increased' => [['max_idle_handles' => 4], 4];
        yield 'shared' => [['max_idle_handles' => 4, 'transport_sharing' => TransportSharing::HANDLER_PREFER], 4];
    }

    public function testClosePreventsReuse(): void
    {
        $handler = new CurlHandler();
        $handler->close();

        $this->expectException(\BadMethodCallException::class);
        $this->expectExceptionMessage('Cannot use the cURL handler after it has been closed.');

        $handler(new Request('GET', Server::$url), []);
    }

    public function testRejectsUnknownConstructorOption(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid CurlHandler constructor option "unknown".');

        new CurlHandler(['unknown' => true]);
    }

    /**
     * @dataProvider invalidMaxIdleHandlesProvider
     *
     * @param mixed $value
     */
    public function testRejectsInvalidMaxIdleHandles($value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('max_idle_handles must be a non-negative integer.');

        new CurlHandler(['max_idle_handles' => $value]);
    }

    public static function invalidMaxIdleHandlesProvider(): iterable
    {
        yield 'negative' => [-1];
        yield 'float' => [1.0];
        yield 'string' => ['1'];
    }

    public function testCloseClosesInternallyCreatedFactory(): void
    {
        $handler = new CurlHandler();
        $factory = self::readFactory($handler);

        $handler->close();

        $this->expectException(\BadMethodCallException::class);
        $this->expectExceptionMessage('Cannot use the cURL factory after it has been closed.');

        $factory->create(new Request('GET', Server::$url), []);
    }

    public function testCloseDoesNotCloseInjectedFactory(): void
    {
        $factory = new class implements CurlFactoryInterface {
            /** @var bool */
            public $closeCalled = false;

            public function create(RequestInterface $request, array $options): EasyHandle
            {
                throw new \BadMethodCallException('Unexpected create call.');
            }

            public function release(EasyHandle $easy): void
            {
                throw new \BadMethodCallException('Unexpected release call.');
            }

            public function close(): void
            {
                $this->closeCalled = true;
            }
        };
        $handler = new CurlHandler(['handle_factory' => $factory]);

        $handler->close();

        self::assertFalse($factory->closeCalled);
    }

    public function testDoesSleep(): void
    {
        $response = new Response(200);
        Server::enqueue([$response]);
        $a = new CurlHandler();
        $request = new Request('GET', Server::$url);
        $s = Clock::now();
        $a($request, ['delay' => 0.1])->wait();
        self::assertGreaterThan(0.0001, Clock::now() - $s);
    }

    public function testTransportSharingOptionAppliesCurlShare(): void
    {
        self::skipIfCurlShareIsUnavailable();

        $_SERVER['curl_test'] = true;
        unset($_SERVER['_curl'], $_SERVER['_curl_share'], $_SERVER['_curl_share_init_count']);
        Server::flush();
        Server::enqueue([new Response(200)]);

        try {
            $handler = new CurlHandler([
                'transport_sharing' => TransportSharing::HANDLER_PREFER,
            ]);

            $handler(new Request('GET', Server::$url), [])->wait();

            self::assertArrayHasKey(\CURLOPT_SHARE, $_SERVER['_curl']);
            self::assertHandlerShareWasCreated();
        } finally {
            unset($_SERVER['curl_test'], $_SERVER['_curl'], $_SERVER['_curl_share'], $_SERVER['_curl_share_init_count']);
        }
    }

    public function testTransportSharingPassesShareStateToFactory(): void
    {
        self::skipIfCurlShareIsUnavailable();

        $handler = new CurlHandler([
            'transport_sharing' => TransportSharing::HANDLER_PREFER,
        ]);

        $factory = \Closure::bind(static function (CurlHandler $handler) {
            return $handler->factory;
        }, null, CurlHandler::class)($handler);

        $opaque = \Closure::bind(static function (CurlFactory $factory): bool {
            return $factory->opaqueShareConnectionCache;
        }, null, CurlFactory::class)($factory);

        self::assertFalse($opaque);
    }

    public function testPersistentPreferTransportSharingOptionAppliesCurlShare(): void
    {
        self::skipIfCurlShareIsUnavailable();

        $_SERVER['curl_test'] = true;
        unset(
            $_SERVER['_curl'],
            $_SERVER['_curl_share'],
            $_SERVER['_curl_share_init_count'],
            $_SERVER['_curl_share_init_persistent_count'],
            $_SERVER['_curl_share_persistent_options']
        );
        Server::flush();
        Server::enqueue([new Response(200)]);

        try {
            $handler = new CurlHandler([
                'transport_sharing' => TransportSharing::PERSISTENT_PREFER,
            ]);

            $handler(new Request('GET', Server::$url), [])->wait();

            self::assertArrayHasKey(\CURLOPT_SHARE, $_SERVER['_curl']);
            self::assertPersistentPreferShareWasCreated();
        } finally {
            unset(
                $_SERVER['curl_test'],
                $_SERVER['_curl'],
                $_SERVER['_curl_share'],
                $_SERVER['_curl_share_init_count'],
                $_SERVER['_curl_share_init_persistent_count'],
                $_SERVER['_curl_share_persistent_options']
            );
        }
    }

    /**
     * @dataProvider preferredTransportSharingModeProvider
     */
    public function testPreferredTransportSharingCanBeUsedWithCustomFactory(string $transportSharing): void
    {
        $handler = new CurlHandler([
            'handle_factory' => new CurlFactory(0),
            'transport_sharing' => $transportSharing,
        ]);

        self::assertInstanceOf(CurlHandler::class, $handler);
    }

    public static function preferredTransportSharingModeProvider(): iterable
    {
        yield 'handler prefer' => [TransportSharing::HANDLER_PREFER];
        yield 'persistent prefer' => [TransportSharing::PERSISTENT_PREFER];
    }

    /**
     * @dataProvider strictTransportSharingModeProvider
     */
    public function testRequiredTransportSharingCannotBeUsedWithCustomFactory(string $transportSharing): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('handle_factory');

        new CurlHandler([
            'handle_factory' => new CurlFactory(0),
            'transport_sharing' => $transportSharing,
        ]);
    }

    public static function strictTransportSharingModeProvider(): iterable
    {
        yield 'handler require' => [TransportSharing::HANDLER_REQUIRE];
        yield 'persistent require' => [TransportSharing::PERSISTENT_REQUIRE];
    }

    public function testDisabledTransportSharingCanBeUsedWithCustomFactory(): void
    {
        $handler = new CurlHandler([
            'handle_factory' => new CurlFactory(0),
            'transport_sharing' => TransportSharing::NONE,
        ]);

        self::assertInstanceOf(CurlHandler::class, $handler);
    }

    public function testMaxIdleHandlesCannotBeUsedWithCustomFactory(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "max_idle_handles" CurlHandler option cannot be combined with a custom "handle_factory". Configure idle handle retention on the factory instead.');

        new CurlHandler([
            'handle_factory' => new CurlFactory(0),
            'max_idle_handles' => 4,
        ]);
    }

    public function testNullMaxIdleHandlesCanBeUsedWithCustomFactory(): void
    {
        $handler = new CurlHandler([
            'handle_factory' => new CurlFactory(0),
            'max_idle_handles' => null,
        ]);

        self::assertInstanceOf(CurlHandler::class, $handler);
    }

    public function testCloseReleasesShareHandleState(): void
    {
        self::skipIfCurlShareIsUnavailable();

        $handler = new CurlHandler([
            'transport_sharing' => TransportSharing::HANDLER_PREFER,
        ]);

        self::assertNotNull(self::readShareHandleState($handler));

        $handler->close();

        self::assertNull(self::readShareHandleState($handler));
    }

    public function testUsesContentLengthWhenOverInMemorySize(): void
    {
        Server::flush();
        Server::enqueue([new Response()]);
        $stream = Psr7\Utils::streamFor(\str_repeat('.', 1000000));
        $handler = new CurlHandler();
        $request = new Request(
            'PUT',
            Server::$url,
            ['Content-Length' => '1000000'],
            $stream
        );
        $handler($request, [])->wait();
        $received = Server::received()[0];
        self::assertEquals(1000000, $received->getHeaderLine('Content-Length'));
        self::assertFalse($received->hasHeader('Transfer-Encoding'));
    }

    /**
     * @dataProvider acceptedTransferEncodingProvider
     */
    public function testAcceptsResponseTransferEncodings(string $transferEncodingHeaders, string $wireBody, string $expectedBody, string $expectedHeader): void
    {
        Server::flush();
        Server::enqueueRawBytes("HTTP/1.1 200 OK\r\n{$transferEncodingHeaders}\r\n\r\n{$wireBody}");
        $handler = new CurlHandler();
        $response = $handler(new Request('GET', Server::$url), ['decode_content' => true])->wait();

        self::assertSame($expectedHeader, $response->getHeaderLine('Transfer-Encoding'));
        self::assertSame($expectedBody, (string) $response->getBody());
    }

    public static function acceptedTransferEncodingProvider(): iterable
    {
        $chunked = "3\r\nabc\r\n0\r\n\r\n";
        yield 'mixed case chunked' => ['Transfer-Encoding: ChUnKeD', $chunked, 'abc', ''];
        yield 'split identity and chunked in two casings' => ["Transfer-Encoding: identity\r\ntransfer-encoding: chunked", $chunked, 'abc', ''];
        yield 'identity only' => ['Transfer-Encoding: identity', 'abc', 'abc', 'identity'];
    }

    /**
     * @dataProvider unsupportedTransferEncodingProvider
     */
    public function testRejectsUnsupportedResponseTransferEncodings(string $transferEncoding, string $expectedMessage): void
    {
        Server::flush();
        Server::enqueueRawBytes("HTTP/1.1 200 OK\r\nTransfer-Encoding: {$transferEncoding}\r\n\r\n3\r\nabc\r\n0\r\n\r\n");
        $handler = new CurlHandler();

        try {
            $handler(new Request('GET', Server::$url), [])->wait();
            self::fail('Expected RequestException');
        } catch (ResponseTransferException $e) {
            self::assertSame($expectedMessage, $e->getMessage());
        } catch (RequestException $e) {
            // libcurl 8.14 and newer reject the header before Guzzle sees it.
            self::assertStringStartsWith('cURL error 61: ', $e->getMessage());
        }
    }

    public static function unsupportedTransferEncodingProvider(): iterable
    {
        yield 'coding before chunked' => ['gzip, chunked', 'Invalid Transfer-Encoding response header: unsupported transfer coding "gzip"'];
        yield 'coding after chunked' => ['chunked, gzip', 'Invalid Transfer-Encoding response header: chunked is not the final transfer coding'];
    }

    private static function readFactory(CurlHandler $handler): CurlFactory
    {
        $readFactory = \Closure::bind(static function (CurlHandler $handler): CurlFactory {
            return $handler->factory;
        }, null, CurlHandler::class);

        $factory = $readFactory($handler);
        self::assertInstanceOf(CurlFactory::class, $factory);

        return $factory;
    }

    private static function readIdleHandles(CurlFactory $factory): array
    {
        $readIdleHandles = \Closure::bind(static function (CurlFactory $factory): array {
            return $factory->handles;
        }, null, CurlFactory::class);

        return $readIdleHandles($factory);
    }

    private static function readShareHandleState(CurlHandler $handler): ?CurlShareHandleState
    {
        $readShareHandleState = \Closure::bind(static function (CurlHandler $handler): ?CurlShareHandleState {
            return $handler->shareHandleState;
        }, null, CurlHandler::class);

        return $readShareHandleState($handler);
    }

    private static function skipIfCurlShareIsUnavailable(): void
    {
        if (
            !\function_exists('curl_share_init')
            || !\function_exists('curl_share_setopt')
            || !\defined('CURLOPT_SHARE')
            || !CurlVersion::supportsCurlHandler()
        ) {
            self::markTestSkipped('cURL share handles are unavailable.');
        }
    }

    private static function assertPersistentPreferShareWasCreated(): void
    {
        if (
            CurlVersion::supportsConnectionSharing()
            && CurlVersion::supportsSslSessionSharing()
            && \function_exists('curl_share_init_persistent')
            && \class_exists('CurlSharePersistentHandle')
            && \defined('CURL_LOCK_DATA_DNS')
            && \defined('CURL_LOCK_DATA_CONNECT')
            && \defined('CURL_LOCK_DATA_SSL_SESSION')
        ) {
            self::assertSame(1, $_SERVER['_curl_share_init_persistent_count']);
            self::assertSame([
                \CURL_LOCK_DATA_DNS,
                \CURL_LOCK_DATA_CONNECT,
                \CURL_LOCK_DATA_SSL_SESSION,
            ], $_SERVER['_curl_share_persistent_options']);

            return;
        }

        self::assertHandlerShareWasCreated();
    }

    public function testRejectsNativePhpUnserialization(): void
    {
        $class = CurlHandler::class;

        try {
            \unserialize(\sprintf('O:%d:"%s":0:{}', \strlen($class), $class), ['allowed_classes' => [$class]]);
            self::fail('Expected unserialization to fail.');
        } catch (\LogicException $e) {
            self::assertSame($class.' should never be unserialized', $e->getMessage());
        }
    }

    public function testDoesNotTransferANoncanonicalUriHost(): void
    {
        Server::flush();
        Server::enqueue([new Response(200)]);
        $handler = $this->getHandler();

        try {
            $handler(new Request('GET', 'http://127.0.0.%31:'.Server::$port.'/'), [])->wait();
            self::fail('An exception was not thrown');
        } catch (RequestException $e) {
            self::assertStringContainsString('must not contain a percent escape', $e->getMessage());
        }

        self::assertSame([], Server::received());
    }

    public function testDoesNotTransferANonPrintableAsciiUriHost(): void
    {
        Server::flush();
        Server::enqueue([new Response(200)]);
        $handler = $this->getHandler();
        $request = new UnvalidatedUriRequest(
            new Request('GET', Server::$url),
            new UnvalidatedUri('http', "\u{FF11}\u{FF12}\u{FF17}\u{3002}\u{FF10}\u{3002}\u{FF10}\u{3002}\u{FF11}", Server::$port)
        );

        try {
            $handler($request, [])->wait();
            self::fail('An exception was not thrown');
        } catch (RequestException $e) {
            self::assertStringContainsString('must contain only printable ASCII characters', $e->getMessage());
        }

        self::assertSame([], Server::received());
    }

    /**
     * @dataProvider foldedTrailingRootDotHostProvider
     */
    public function testDoesNotTransferANumericIpv4UriHostWithATrailingRootDot(string $host): void
    {
        Server::flush();
        Server::enqueue([new Response(200)]);
        $handler = $this->getHandler();

        try {
            $handler(new Request('GET', 'http://'.$host.':'.Server::$port.'/'), [])->wait();
            self::fail('An exception was not thrown');
        } catch (RequestException $e) {
            self::assertStringContainsString('must not be written as one to four decimal, octal or hexadecimal parts', $e->getMessage());
        }

        self::assertSame([], Server::received());
    }

    public static function foldedTrailingRootDotHostProvider(): iterable
    {
        yield 'loopback' => ['127.0.0.1.'];
        yield 'shortened' => ['127.1.'];
        yield 'integer' => ['2130706433.'];
        yield 'hexadecimal' => ['0x7f000001.'];
        yield 'octal' => ['0177.0.0.1.'];
        yield 'zero padded' => ['127.000.000.001.'];
        yield 'zero padded octet' => ['127.0.0.01.'];
    }

    public function testRejectsANoncanonicalHostHeaderWithoutConnecting(): void
    {
        Server::flush();
        Server::enqueue([new Response(200)]);
        $handler = $this->getHandler();
        $request = (new Request('GET', Server::$url))->withHeader('Host', "e\u{200B}vil.test");

        try {
            $handler($request, [])->wait();
            self::fail('An exception was not thrown');
        } catch (RequestException $e) {
            self::assertStringContainsString('The request Host header', $e->getMessage());
        }

        self::assertSame([], Server::received());
    }

    public function testRejectsANoncanonicalUriHostWithACustomHandleFactory(): void
    {
        $factory = $this->createMock(CurlFactoryInterface::class);
        $factory->expects(self::never())->method('create');

        $handler = $this->getHandler(['handle_factory' => $factory]);

        $promise = $handler(new Request('GET', 'http://%65vil.test:1/'), []);

        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('must not contain a percent escape');

        $promise->wait();
    }

    public function testRejectsWithAnErrorFromTheHandleFactory(): void
    {
        $error = new \Error('factory bug');
        $factory = $this->createMock(CurlFactoryInterface::class);
        $factory->method('create')->willThrowException($error);

        $promise = $this->getHandler(['handle_factory' => $factory])(new Request('GET', Server::$url), []);

        try {
            $promise->wait();
            self::fail('Expected Error');
        } catch (\Error $e) {
            self::assertSame($error, $e);
        }
    }

    public function testRejectsAForeignUriHostWithAnAuthorityDelimiterWithoutConnecting(): void
    {
        Server::flush();
        Server::enqueue([new Response(200)]);
        $handler = $this->getHandler();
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

    public function testRejectsANoncanonicalHostBeforeAnUnsupportedScheme(): void
    {
        $handler = $this->getHandler();

        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('must contain only printable ASCII characters');

        $handler(new UnvalidatedUriRequest(
            new Request('GET', 'file://placeholder.test/x'),
            new UnvalidatedUri('file', "e\u{200B}vil.test", null, '/x')
        ), [])->wait();
    }

    public function testStillTransfersANoncanonicalNumericHost(): void
    {
        self::skipIfCurlDoesNotFoldNumericHosts();

        Server::flush();
        Server::enqueue([new Response(200)]);
        $handler = $this->getHandler();

        $response = $handler(new Request('GET', 'http://127.1:'.Server::$port.'/'), [])->wait();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('127.1:'.Server::$port, Server::received()[0]->getHeaderLine('Host'));
    }

    private static function assertHandlerShareWasCreated(): void
    {
        $locks = [\CURL_LOCK_DATA_DNS];
        if (CurlVersion::supportsSslSessionSharing()) {
            $locks[] = \CURL_LOCK_DATA_SSL_SESSION;
        }

        self::assertSame(1, $_SERVER['_curl_share_init_count']);
        self::assertSame($locks, $_SERVER['_curl_share'][\CURLSHOPT_SHARE]);
    }

    /**
     * Older libcurl delegates numeric shorthand to the platform resolver,
     * which rejects it on Windows. Validation is covered separately.
     */
    private static function skipIfCurlDoesNotFoldNumericHosts(): void
    {
        $version = \curl_version();

        if (!\is_array($version) || $version['version_number'] < 0x074D00) {
            self::markTestSkipped('libcurl does not fold numeric IPv4 hosts before 7.77.0.');
        }
    }
}
