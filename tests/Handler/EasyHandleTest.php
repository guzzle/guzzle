<?php

declare(strict_types=1);

namespace GuzzleHttp\Tests\Handler;

use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Exception\ResponseTransferException;
use GuzzleHttp\Handler\EasyHandle;
use GuzzleHttp\Psr7;
use GuzzleHttp\RequestOptions;
use GuzzleHttp\Tests\Psr17SpyFactory;
use GuzzleHttp\Tests\SpyResponse;
use GuzzleHttp\Tests\SpyStream;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * @covers \GuzzleHttp\Handler\EasyHandle
 */
class EasyHandleTest extends TestCase
{
    public function testEnsuresHandleExists(): void
    {
        $easy = new EasyHandle();
        unset($easy->handle);

        $this->expectException(\BadMethodCallException::class);
        $this->expectExceptionMessage('The EasyHandle has been released');
        $easy->handle;
    }

    public function testEffectiveProxyDefaultsToNull(): void
    {
        $easy = new EasyHandle();

        self::assertNull($easy->effectiveProxy);
    }

    public function testCreateResponseIgnoresInterim1xxResponses(): void
    {
        $easy = self::createEasyHandle();
        $easy->sink = Psr7\Utils::streamFor('');
        $easy->headers = ['HTTP/1.1 103 Early Hints', 'Link: </style.css>; rel=preload'];

        $easy->createResponse();
        self::assertNull($easy->response, 'an interim 1xx must not be stored as the response');

        $easy->headers = ['HTTP/1.1 200 OK', 'Content-Length: 0'];
        $easy->createResponse();

        self::assertNotNull($easy->response);
        self::assertSame(200, $easy->response->getStatusCode());
    }

    public function testCreateResponseIgnores100Continue(): void
    {
        $easy = self::createEasyHandle();
        $easy->sink = Psr7\Utils::streamFor('');
        $easy->headers = ['HTTP/1.1 100 Continue'];

        $easy->createResponse();

        self::assertNull($easy->response);
    }

    public function testCreateResponsePreserves101SwitchingProtocols(): void
    {
        $easy = self::createEasyHandle();
        $easy->sink = Psr7\Utils::streamFor('');
        $easy->headers = ['HTTP/1.1 101 Switching Protocols', 'Upgrade: websocket', 'Connection: Upgrade'];

        $easy->createResponse();

        self::assertNotNull($easy->response, '101 is terminal and must be kept as a response');
        self::assertSame(101, $easy->response->getStatusCode());
    }

    public function testCreateResponseIgnores101OfCleartextHttp2Upgrade(): void
    {
        foreach (['Upgrade: h2c', 'upgrade: H2C'] as $upgrade) {
            $easy = self::createEasyHandle();
            $easy->requestsHttp2Upgrade = true;
            $easy->sink = Psr7\Utils::streamFor('');
            $easy->headers = ['HTTP/1.1 101 Switching Protocols', 'Connection: Upgrade', $upgrade];

            $easy->createResponse();

            self::assertNull($easy->response, 'the response only follows the 101 of the upgrade that libcurl requests');
        }
    }

    public function testCreateResponsePreserves101OfOtherUpgradeForCleartextHttp2Request(): void
    {
        foreach ([['Connection: Upgrade', 'Upgrade: websocket'], []] as $fields) {
            $easy = self::createEasyHandle();
            $easy->requestsHttp2Upgrade = true;
            $easy->sink = Psr7\Utils::streamFor('');
            $easy->headers = \array_merge(['HTTP/1.1 101 Switching Protocols'], $fields);

            $easy->createResponse();

            self::assertNotNull($easy->response, 'a 101 that does not switch to h2c is terminal');
            self::assertSame(101, $easy->response->getStatusCode());
        }
    }

    public function testCreateResponsePreserves101OfH2cUpgradeThatLibcurlDidNotRequest(): void
    {
        $easy = self::createEasyHandle();
        $easy->sink = Psr7\Utils::streamFor('');
        $easy->headers = ['HTTP/1.1 101 Switching Protocols', 'Connection: Upgrade', 'Upgrade: h2c'];

        $easy->createResponse();

        self::assertNotNull($easy->response, 'libcurl requests no upgrade for this handle, so the 101 is terminal');
        self::assertSame(101, $easy->response->getStatusCode());
    }

    public function testRedirectResponseBodyIsKeptOutOfSinkUntilNextResponse(): void
    {
        $sink = Psr7\Utils::streamFor('');
        $easy = self::createEasyHandle();
        $easy->sink = $sink;
        $easy->options = ['__guzzle_handles_redirects' => true];
        $easy->headers = ['HTTP/1.1 302 Found', 'location: /next'];
        $easy->createResponse();

        self::assertNotNull($easy->response);
        self::assertNotSame($sink, $easy->sink);
        self::assertSame($easy->sink, $easy->response->getBody());

        $easy->headers = ['HTTP/1.1 200 OK'];
        $easy->createResponse();

        self::assertNotNull($easy->response);
        self::assertSame($sink, $easy->sink);
        self::assertSame($sink, $easy->response->getBody());
    }

    public function testBodilessResponseIsKeptOutOfSink(): void
    {
        $responses = [
            ['HEAD', 'HTTP/1.1 200 OK'],
            ['GET', 'HTTP/1.1 101 Switching Protocols'],
            ['GET', 'HTTP/1.1 204 No Content'],
            ['GET', 'HTTP/1.1 304 Not Modified'],
            ['CONNECT', 'HTTP/1.1 200 OK'],
        ];

        foreach ($responses as [$method, $statusLine]) {
            $sink = Psr7\Utils::streamFor('');
            $easy = self::createEasyHandle();
            $easy->request = new Psr7\Request($method, 'http://example.com');
            $easy->sink = $sink;
            $easy->headers = [$statusLine];
            $easy->createResponse();

            self::assertNotNull($easy->response);
            self::assertNotSame($sink, $easy->sink, $method.' '.$statusLine);
            self::assertSame($easy->sink, $easy->response->getBody());
        }
    }

    public function testBodilessResponseIsKeptOutOfSinkUntilNextResponse(): void
    {
        $sink = Psr7\Utils::streamFor('');
        $easy = self::createEasyHandle();
        $easy->sink = $sink;
        $easy->headers = ['HTTP/1.1 101 Switching Protocols'];
        $easy->createResponse();

        self::assertNotSame($sink, $easy->sink);

        $easy->headers = ['HTTP/2 200'];
        $easy->createResponse();

        self::assertNotNull($easy->response);
        self::assertSame($sink, $easy->sink);
        self::assertSame($sink, $easy->response->getBody());
    }

    public function testInvalidResponseFramingSkipsDecodedHeaderRewrites(): void
    {
        $easy = self::createEasyHandle();
        $easy->sink = Psr7\Utils::streamFor('encoded');
        $easy->headers = [
            'HTTP/1.1 200 OK',
            'Content-Encoding: gzip',
            'Content-Length: 7',
            'Transfer-Encoding: chunked',
        ];
        $easy->options = ['decode_content' => true];

        $easy->createResponse();

        self::assertNotNull($easy->response);
        self::assertInstanceOf(ResponseTransferException::class, $easy->responseHeaderException);
        self::assertSame($easy->response, $easy->responseHeaderException->getResponse());
        self::assertSame('A response must not contain both Content-Length and Transfer-Encoding', $easy->responseHeaderException->getMessage());
        self::assertInstanceOf(\RuntimeException::class, $easy->responseHeaderException->getPrevious());
        self::assertSame('gzip', $easy->response->getHeaderLine('Content-Encoding'));
        self::assertSame('7', $easy->response->getHeaderLine('Content-Length'));
        self::assertSame('chunked', $easy->response->getHeaderLine('Transfer-Encoding'));
        self::assertFalse($easy->response->hasHeader('x-encoded-content-encoding'));
        self::assertFalse($easy->response->hasHeader('x-encoded-content-length'));
    }

    public function testCreateResponseStoresOverflowAsPlainResponseException(): void
    {
        $overflow = ((string) \PHP_INT_MAX).'0';
        $easy = self::createEasyHandle();
        $easy->sink = Psr7\Utils::streamFor('');
        $easy->headers = ['HTTP/1.1 200 OK', 'Content-Length: '.$overflow];

        $easy->createResponse();

        self::assertNotNull($easy->response);
        self::assertInstanceOf(ResponseException::class, $easy->responseHeaderException);
        self::assertNotInstanceOf(ResponseTransferException::class, $easy->responseHeaderException);
        self::assertInstanceOf(\OverflowException::class, $easy->responseHeaderException->getPrevious());
        self::assertSame($overflow, $easy->response->getHeaderLine('Content-Length'));
    }

    public function testBodilessResponseIgnoresInvalidFramingAndClearsEarlierFailure(): void
    {
        $easy = self::createEasyHandle();
        $easy->sink = Psr7\Utils::streamFor('');
        $easy->headers = ['HTTP/1.1 200 OK', 'Content-Length: bad'];
        $easy->createResponse();
        self::assertInstanceOf(ResponseTransferException::class, $easy->responseHeaderException);

        $easy->request = new Psr7\Request('HEAD', 'http://example.com');
        $easy->headers = [
            'HTTP/1.1 200 OK',
            'Content-Length: bad',
            'Transfer-Encoding: chunked',
        ];
        $easy->createResponse();

        self::assertNotNull($easy->response);
        self::assertNull($easy->responseHeaderException);
        self::assertSame('bad', $easy->response->getHeaderLine('Content-Length'));
        self::assertSame('chunked', $easy->response->getHeaderLine('Transfer-Encoding'));
    }

    public function testIdentityBeforeChunkedKeepsTransferEncoding(): void
    {
        $easy = self::createEasyHandle();
        $easy->sink = Psr7\Utils::streamFor('');
        $easy->headers = ['HTTP/1.1 200 OK', 'Transfer-Encoding: identity, chunked'];

        $easy->createResponse();

        self::assertNotNull($easy->response);
        self::assertNull($easy->responseHeaderException);
        self::assertSame('identity, chunked', $easy->response->getHeaderLine('Transfer-Encoding'));
    }

    public function testBodilessResponseKeepsCodingHeaders(): void
    {
        $responses = [
            ['HEAD', 'HTTP/1.1 200 OK'],
            ['GET', 'HTTP/1.1 101 Switching Protocols'],
            ['GET', 'HTTP/1.1 204 No Content'],
            ['GET', 'HTTP/1.1 304 Not Modified'],
            ['CONNECT', 'HTTP/1.1 200 OK'],
        ];

        foreach ($responses as [$method, $statusLine]) {
            $easy = self::createEasyHandle();
            $easy->request = new Psr7\Request($method, 'http://example.com');
            $easy->sink = Psr7\Utils::streamFor('');
            $easy->headers = [$statusLine, 'Content-Encoding: gzip', 'Content-Length: 7', 'Transfer-Encoding: chunked'];
            $easy->options = ['decode_content' => true];
            $easy->createResponse();

            self::assertNotNull($easy->response);
            self::assertNull($easy->responseHeaderException);
            self::assertSame('gzip', $easy->response->getHeaderLine('Content-Encoding'), $method.' '.$statusLine);
            self::assertSame('7', $easy->response->getHeaderLine('Content-Length'));
            self::assertSame('chunked', $easy->response->getHeaderLine('Transfer-Encoding'));
            self::assertFalse($easy->response->hasHeader('x-encoded-content-encoding'));
        }
    }

    public function testDecodedContentLengthIsOmittedWhenSinkHasContent(): void
    {
        $easy = self::createEasyHandle();
        $easy->headers = [
            'HTTP/1.1 200 OK',
            'Content-Encoding: gzip',
            'Content-Length: 3',
        ];
        $easy->options = ['decode_content' => true];
        $easy->sink = Psr7\Utils::streamFor('previous');

        $easy->createResponse();

        self::assertNotNull($easy->response);
        self::assertFalse($easy->response->hasHeader('Content-Encoding'));
        self::assertFalse($easy->response->hasHeader('Content-Length'));
        self::assertSame('gzip', $easy->response->getHeaderLine('x-encoded-content-encoding'));
        self::assertSame('3', $easy->response->getHeaderLine('x-encoded-content-length'));
    }

    public function testDecodedContentLengthCombinesMixedCaseFields(): void
    {
        $easy = self::createEasyHandle();
        $easy->headers = [
            'HTTP/1.1 200 OK',
            'Content-Encoding: gzip',
            'Content-Length: 3',
            'content-length: 3',
        ];
        $easy->options = ['decode_content' => true];
        $easy->sink = Psr7\Utils::streamFor('decoded');

        $easy->createResponse();

        self::assertNotNull($easy->response);
        self::assertFalse($easy->response->hasHeader('Content-Length'));
        self::assertSame(['3', '3'], $easy->response->getHeader('x-encoded-content-length'));
    }

    public function testDecodedContentEncodingCombinesMixedCaseFields(): void
    {
        $easy = self::createEasyHandle();
        $easy->headers = [
            'HTTP/1.1 200 OK',
            'Content-Encoding: gzip',
            'content-encoding: identity',
        ];
        $easy->options = ['decode_content' => true];
        $easy->sink = Psr7\Utils::streamFor('decoded');

        $easy->createResponse();

        self::assertNotNull($easy->response);
        self::assertFalse($easy->response->hasHeader('Content-Encoding'));
        self::assertSame(['gzip', 'identity'], $easy->response->getHeader('x-encoded-content-encoding'));
    }

    public function testZeroStringDecodeContentPreservesEncodedHeaders(): void
    {
        $easy = self::createEasyHandle();
        $easy->headers = [
            'HTTP/1.1 200 OK',
            'Content-Encoding: gzip',
            'Content-Length: 4',
        ];
        $easy->sink = Psr7\Utils::streamFor('decoded');
        $easy->options = ['decode_content' => '0'];

        $easy->createResponse();

        self::assertNotNull($easy->response);
        self::assertSame('gzip', $easy->response->getHeaderLine('x-encoded-content-encoding'));
        self::assertSame('4', $easy->response->getHeaderLine('x-encoded-content-length'));
        self::assertFalse($easy->response->hasHeader('content-encoding'));
    }

    public function testCreateResponseIsBuiltViaConfiguredResponseFactory(): void
    {
        $factory = new Psr17SpyFactory();
        $easy = self::createEasyHandle();
        $easy->sink = Psr7\Utils::streamFor('hi');
        $easy->headers = ['HTTP/1.1 200 OK', 'Foo: Bar'];
        $easy->options = [RequestOptions::RESPONSE_FACTORY => $factory];

        $easy->createResponse();

        self::assertInstanceOf(SpyResponse::class, $easy->response);
        self::assertSame(1, $factory->createResponseCalls);
        self::assertSame(200, $easy->response->getStatusCode());
        self::assertSame('Bar', $easy->response->getHeaderLine('Foo'));
        self::assertSame('hi', (string) $easy->response->getBody());
    }

    public function testRedirectResponseBodyIsBuiltViaConfiguredStreamFactory(): void
    {
        $factory = new Psr17SpyFactory();
        $easy = self::createEasyHandle();
        $easy->sink = Psr7\Utils::streamFor('');
        $easy->headers = ['HTTP/1.1 302 Found', 'Location: /next'];
        $easy->options = ['__guzzle_handles_redirects' => true, RequestOptions::STREAM_FACTORY => $factory];

        $easy->createResponse();

        self::assertNotNull($easy->response);
        self::assertInstanceOf(SpyStream::class, $easy->response->getBody());
        self::assertSame(1, $factory->createStreamFromResourceCalls);
    }

    public function testCreateResponsePreservesMixedCaseDuplicateHeaders(): void
    {
        $easy = self::createEasyHandle();
        $easy->sink = Psr7\Utils::streamFor('');
        $easy->headers = ['HTTP/1.1 200 OK', 'Set-Cookie: a=1', 'set-cookie: b=2'];

        $easy->createResponse();

        self::assertNotNull($easy->response);
        self::assertSame(['a=1', 'b=2'], $easy->response->getHeader('Set-Cookie'));
    }

    public function testCreateResponsePropagatesResponseFactoryExceptions(): void
    {
        $easy = self::createEasyHandle();
        $easy->sink = Psr7\Utils::streamFor('');
        $easy->headers = ['HTTP/1.1 200 OK'];
        $easy->options = [
            RequestOptions::RESPONSE_FACTORY => new class implements ResponseFactoryInterface {
                public function createResponse(int $code = 200, string $reasonPhrase = ''): ResponseInterface
                {
                    throw new \RuntimeException('factory failed');
                }
            },
        ];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('factory failed');

        $easy->createResponse();
    }

    public function testCreateResponseRejectsInvalidResponseFactory(): void
    {
        $easy = self::createEasyHandle();
        $easy->sink = Psr7\Utils::streamFor('');
        $easy->headers = ['HTTP/1.1 200 OK'];
        $easy->options = [RequestOptions::RESPONSE_FACTORY => new \stdClass()];

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('response_factory must be an instance of Psr\\Http\\Message\\ResponseFactoryInterface');

        $easy->createResponse();
    }

    private static function createEasyHandle(): EasyHandle
    {
        $easy = new EasyHandle();
        $easy->request = new Psr7\Request('GET', 'http://example.com');

        return $easy;
    }
}
