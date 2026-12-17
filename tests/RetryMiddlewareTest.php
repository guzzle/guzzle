<?php

declare(strict_types=1);

namespace GuzzleHttp\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\InvalidArgumentException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Exception\ResponseTransferException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\State;
use GuzzleHttp\Promise\Utils;
use GuzzleHttp\Psr7;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

class RetryMiddlewareTest extends TestCase
{
    public function testRetriesWhenDeciderReturnsTrue(): void
    {
        $delayCalls = 0;
        $calls = [];
        $decider = static function (...$args) use (&$calls): bool {
            $calls[] = $args;

            return \count($calls) < 3;
        };
        $delay = static function (int $retries, ?ResponseInterface $response, RequestInterface $request) use (&$delayCalls): int {
            ++$delayCalls;
            self::assertSame($retries, $delayCalls);
            self::assertInstanceOf(Response::class, $response);
            self::assertInstanceOf(Request::class, $request);

            return 1;
        };
        $m = Middleware::retry($decider, $delay);
        $h = new MockHandler([new Response(200), new Response(201), new Response(202)]);
        $f = $m($h);
        $c = new Client(['handler' => $f]);
        $p = $c->sendAsync(new Request('GET', 'http://test.com'), []);
        $p->wait();
        self::assertCount(3, $calls);
        self::assertSame(2, $delayCalls);
        self::assertSame(202, $p->wait()->getStatusCode());
    }

    public function testRetriesWithOneArgumentDelayCallable(): void
    {
        $delayCalls = [];
        $decider = static function (int $retries): bool {
            return $retries < 1;
        };
        $delay = static function (int $retries) use (&$delayCalls): int {
            $delayCalls[] = $retries;

            return 1;
        };

        $m = Middleware::retry($decider, $delay);
        $h = new MockHandler([new Response(200), new Response(201)]);
        $c = new Client(['handler' => $m($h)]);

        self::assertSame(201, $c->send(new Request('GET', 'http://test.com'))->getStatusCode());
        self::assertSame([1], $delayCalls);
    }

    public function testRetriesWithTwoArgumentDelayCallableReceivesResponse(): void
    {
        $delayArgs = [];
        $decider = static function (int $retries): bool {
            return $retries < 1;
        };
        $delay = static function (int $retries, ?ResponseInterface $response) use (&$delayArgs): int {
            $delayArgs = [$retries, $response];

            return 1;
        };

        $m = Middleware::retry($decider, $delay);
        $h = new MockHandler([new Response(200), new Response(201)]);
        $c = new Client(['handler' => $m($h)]);

        self::assertSame(201, $c->send(new Request('GET', 'http://test.com'))->getStatusCode());
        self::assertSame(1, $delayArgs[0]);
        self::assertInstanceOf(Response::class, $delayArgs[1]);
        self::assertSame(200, $delayArgs[1]->getStatusCode());
    }

    public function testRetriesWithVariadicDelayCallableReceivesContext(): void
    {
        $delayArgs = [];
        $decider = static function (int $retries): bool {
            return $retries < 1;
        };
        $delay = static function (...$args) use (&$delayArgs): int {
            $delayArgs = $args;

            return 1;
        };

        $m = Middleware::retry($decider, $delay);
        $h = new MockHandler([new Response(200), new Response(201)]);
        $c = new Client(['handler' => $m($h)]);

        $c->send(new Request('GET', 'http://test.com'));

        self::assertCount(3, $delayArgs);
        self::assertSame(1, $delayArgs[0]);
        self::assertInstanceOf(Response::class, $delayArgs[1]);
        self::assertInstanceOf(Request::class, $delayArgs[2]);
    }

    public function testDoesNotRetryWhenDeciderReturnsFalse(): void
    {
        $decider = static function (): bool {
            return false;
        };
        $m = Middleware::retry($decider);
        $h = new MockHandler([new Response(200)]);
        $c = new Client(['handler' => $m($h)]);
        $p = $c->sendAsync(new Request('GET', 'http://test.com'), []);
        self::assertSame(200, $p->wait()->getStatusCode());
    }

    public function testRejectsNonIntegerRetriesOption(): void
    {
        $decider = static function (int $retries): bool {
            return false;
        };
        $m = Middleware::retry($decider);
        $h = new MockHandler([new Response(200)]);
        $c = new Client(['handler' => $m($h)]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Passing string to request option "retries" is invalid; expected int.');

        $c->send(new Request('GET', 'http://test.com'), ['retries' => '0']);
    }

    public function testCanRetryExceptions(): void
    {
        $calls = [];
        $decider = static function (...$args) use (&$calls): bool {
            $calls[] = $args;

            return $args[3] instanceof \Exception;
        };
        $m = Middleware::retry($decider);
        $h = new MockHandler([new \Exception(), new Response(201)]);
        $c = new Client(['handler' => $m($h)]);
        $p = $c->sendAsync(new Request('GET', 'http://test.com'), []);
        self::assertSame(201, $p->wait()->getStatusCode());
        self::assertCount(2, $calls);
        self::assertSame(0, $calls[0][0]);
        self::assertNull($calls[0][2]);
        self::assertInstanceOf('Exception', $calls[0][3]);
        self::assertSame(1, $calls[1][0]);
        self::assertInstanceOf(Response::class, $calls[1][2]);
        self::assertNull($calls[1][3]);
    }

    /**
     * @dataProvider unretriedReasonProvider
     */
    public function testDoesNotOfferBugsAndInvalidOptionsToTheDecider(\Throwable $reason): void
    {
        $called = false;
        $decider = static function () use (&$called): bool {
            $called = true;

            return false;
        };
        $m = Middleware::retry($decider);
        $h = new MockHandler([$reason]);
        $c = new Client(['handler' => $m($h)]);

        try {
            $c->send(new Request('GET', 'http://test.com'));
            self::fail('Expected the rejection reason');
        } catch (\Throwable $e) {
            self::assertSame($reason, $e);
        }

        self::assertFalse($called);
    }

    public static function unretriedReasonProvider(): iterable
    {
        yield 'error' => [new \Error('bug')];
        yield 'invalid option' => [new InvalidArgumentException('invalid option')];
    }

    /**
     * @dataProvider readNonSeekableBodyProvider
     */
    public function testFailsInsteadOfRetryingWhenAttemptReadNonSeekableBody(StreamInterface $body): void
    {
        $deciderCalls = 0;
        $delayCalls = 0;
        $decider = static function (int $retries) use (&$deciderCalls): bool {
            ++$deciderCalls;

            return 0 === $retries;
        };
        $delay = static function () use (&$delayCalls): int {
            ++$delayCalls;

            return 0;
        };
        $m = Middleware::retry($decider, $delay);
        $h = new MockHandler([
            static function (RequestInterface $request): ResponseInterface {
                $request->getBody()->getContents();

                return new Response(503);
            },
            new Response(200),
        ]);
        $request = new Request('PUT', 'http://test.com', [], $body);

        try {
            $m($h)($request, [])->wait();
            self::fail('Expected ResponseException');
        } catch (ResponseException $e) {
            self::assertSame(ResponseException::class, \get_class($e));
            self::assertSame('Retry failed because the request body could not be rewound', $e->getMessage());
            self::assertSame($request, $e->getRequest());
            self::assertSame(503, $e->getResponse()->getStatusCode());
            self::assertNull($e->getPrevious());
        }

        self::assertSame(1, $deciderCalls);
        self::assertSame(0, $delayCalls);
        self::assertCount(1, $h);
    }

    public static function readNonSeekableBodyProvider(): iterable
    {
        yield 'reports its position' => [new Psr7\NoSeekStream(Psr7\Utils::streamFor('payload'))];
        yield 'reports no position, then 0 after its only byte' => [self::pipeLikeBody('a')];
    }

    /**
     * @dataProvider reasonWithoutResponseProvider
     */
    public function testFailsWithReasonAsPreviousWhenAttemptReadNonSeekableBody(mixed $reason, ?\Throwable $previous): void
    {
        $decider = static function (int $retries): bool {
            return 0 === $retries;
        };
        $delay = static function (): int {
            return 0;
        };
        $m = Middleware::retry($decider, $delay);
        $h = new MockHandler([
            static function (RequestInterface $request) use ($reason): PromiseInterface {
                $request->getBody()->read(1);

                return Create::rejectionFor($reason);
            },
            new Response(200),
        ]);
        $request = new Request('PUT', 'http://test.com', [], new Psr7\NoSeekStream(Psr7\Utils::streamFor('payload')));

        try {
            $m($h)($request, [])->wait();
            self::fail('Expected RequestException');
        } catch (RequestException $e) {
            self::assertSame(RequestException::class, \get_class($e));
            self::assertSame('Retry failed because the request body could not be rewound', $e->getMessage());
            self::assertSame($request, $e->getRequest());
            self::assertSame(0, $e->getCode());
            self::assertSame($previous, $e->getPrevious());
        }

        self::assertCount(1, $h);
    }

    public static function reasonWithoutResponseProvider(): iterable
    {
        $request = new Request('PUT', 'http://test.com');
        $networkError = new NetworkException('Connection reset by peer', $request);

        yield 'network error' => [$networkError, $networkError];
        yield 'not an exception' => ['Connection reset by peer', null];
    }

    public function testFailsWithResponseOfTransferErrorWhenAttemptReadNonSeekableBody(): void
    {
        $decider = static function (int $retries): bool {
            return 0 === $retries;
        };
        $delay = static function (): int {
            return 0;
        };
        $m = Middleware::retry($decider, $delay);
        $request = new Request('PUT', 'http://test.com', [], new Psr7\NoSeekStream(Psr7\Utils::streamFor('payload')));
        $reason = new ResponseTransferException('Response body was cut off', new Request('PUT', 'http://test.com'), new Response(200));
        $h = new MockHandler([
            static function (RequestInterface $request) use ($reason): PromiseInterface {
                $request->getBody()->getContents();

                return Create::rejectionFor($reason);
            },
            new Response(200),
        ]);

        try {
            $m($h)($request, [])->wait();
            self::fail('Expected ResponseException');
        } catch (ResponseException $e) {
            self::assertSame(ResponseException::class, \get_class($e));
            self::assertSame('Retry failed because the request body could not be rewound', $e->getMessage());
            self::assertSame($request, $e->getRequest());
            self::assertSame($reason->getResponse(), $e->getResponse());
            self::assertSame($reason, $e->getPrevious());
        }

        self::assertCount(1, $h);
    }

    public function testRetriesSeekableBodyThatAttemptRead(): void
    {
        $bodies = [];
        $decider = static function (int $retries): bool {
            return 0 === $retries;
        };
        $delay = static function (): int {
            return 0;
        };
        $m = Middleware::retry($decider, $delay);
        $h = new MockHandler([
            static function (RequestInterface $request) use (&$bodies): ResponseInterface {
                $bodies[] = (string) $request->getBody();

                return new Response(503);
            },
            static function (RequestInterface $request) use (&$bodies): ResponseInterface {
                $bodies[] = (string) $request->getBody();

                return new Response(200);
            },
        ]);

        $response = $m($h)(new Request('PUT', 'http://test.com', [], 'payload'), [])->wait();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['payload', 'payload'], $bodies);
    }

    /**
     * @dataProvider unreadNonSeekableBodyProvider
     */
    public function testRetriesNonSeekableBodyThatAttemptDidNotRead(StreamInterface $body, object $failure, string $expected): void
    {
        $sent = null;
        $decider = static function (int $retries): bool {
            return 0 === $retries;
        };
        $delay = static function (): int {
            return 0;
        };
        $m = Middleware::retry($decider, $delay);
        $h = new MockHandler([
            $failure,
            static function (RequestInterface $request) use (&$sent): ResponseInterface {
                $sent = $request->getBody()->getContents();

                return new Response(200);
            },
        ]);

        $response = $m($h)(new Request('PUT', 'http://test.com', [], $body), [])->wait();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($expected, $sent);
    }

    public static function unreadNonSeekableBodyProvider(): iterable
    {
        $positioned = new Psr7\NoSeekStream(Psr7\Utils::streamFor('payload'));
        $positioned->read(2);

        yield 'positioned' => [$positioned, new Response(503), 'yload'];
        yield 'reports no position until read' => [self::pipeLikeBody('payload'), new Response(503), 'payload'];
        yield 'cannot say whether it is seekable' => [
            new Psr7\FnStream(['getContents' => static function (): string {
                return 'payload';
            }]),
            new Response(503),
            'payload',
        ];
        yield 'after a transfer error' => [
            new Psr7\NoSeekStream(Psr7\Utils::streamFor('payload')),
            new ConnectException('Connection refused', new Request('PUT', 'http://test.com')),
            'payload',
        ];
    }

    /**
     * Reports its position as a proc_open() pipe does: none until the first
     * byte is read, then one less than the bytes read.
     */
    private static function pipeLikeBody(string $contents): StreamInterface
    {
        $stream = new Psr7\NoSeekStream(Psr7\Utils::streamFor($contents));

        return Psr7\FnStream::decorate($stream, [
            'tell' => static function () use ($stream): int {
                if ($stream->tell() === 0) {
                    throw new \RuntimeException('Unable to determine stream position');
                }

                return $stream->tell() - 1;
            },
        ]);
    }

    public function testCancellingRequestPromiseCancelsRetryInFlight(): void
    {
        $cancelled = false;
        $retry = new Promise(null, static function () use (&$cancelled): void {
            $cancelled = true;
        });
        $decider = static function (int $retries): bool {
            return 0 === $retries;
        };
        $delay = static function (): int {
            return 0;
        };
        $m = Middleware::retry($decider, $delay);
        $h = new MockHandler([new Response(503), $retry]);
        $c = new Client(['handler' => $m($h)]);
        $p = $c->sendAsync(new Request('GET', 'http://test.com'), []);
        Utils::queue()->run();
        $p->cancel();

        self::assertTrue($cancelled);
        self::assertTrue(State::isRejected($p));
    }

    public function testUsesDefaultExponentialDelay(): void
    {
        $responses = [new Response(500), new Response(500), new Response(200)];
        $delays = [];
        $handler = static function (RequestInterface $request, array $options) use (&$responses, &$delays): PromiseInterface {
            if (isset($options['delay'])) {
                $delays[] = $options['delay'];
            }

            return Create::promiseFor(\array_shift($responses));
        };
        $decider = static function (int $retries): bool {
            return $retries < 2;
        };

        $m = Middleware::retry($decider);
        $p = $m($handler)(new Request('GET', 'http://test.com'), []);

        self::assertSame(200, $p->wait()->getStatusCode());
        self::assertSame([1000, 2000], $delays);
    }
}
