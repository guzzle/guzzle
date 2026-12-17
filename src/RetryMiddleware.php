<?php

declare(strict_types=1);

namespace GuzzleHttp;

use GuzzleHttp\Exception\InvalidArgumentException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Promise as P;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Middleware that retries requests based on the boolean result of
 * invoking the provided "decider" function.
 *
 * The decider is not asked about an \Error or a
 * GuzzleHttp\Exception\InvalidArgumentException.
 *
 * When the failed attempt has moved the position of a request body that is not
 * seekable, the request fails with a RequestException instead of being retried.
 *
 * @final
 */
class RetryMiddleware
{
    use NonSerializableTrait;

    /**
     * @var callable(RequestInterface, array<array-key, mixed>): PromiseInterface<ResponseInterface, mixed>
     */
    private $nextHandler;

    /**
     * @var callable(int, RequestInterface, ResponseInterface|null, mixed): bool
     */
    private $decider;

    /**
     * @var callable(int, ResponseInterface|null, RequestInterface): int
     */
    private $delay;

    /**
     * @param callable(int, RequestInterface, ResponseInterface|null, mixed): bool                            $decider     Function that accepts the number of retries,
     *                                                                                                                     a request, [response], and [rejection reason]
     *                                                                                                                     and returns true if the request is to be retried.
     * @param callable(RequestInterface, array<array-key, mixed>): PromiseInterface<ResponseInterface, mixed> $nextHandler Next handler to invoke.
     * @param (callable(int, ResponseInterface|null, RequestInterface): int)|null                             $delay       Function that returns the number of milliseconds to delay.
     */
    public function __construct(callable $decider, callable $nextHandler, ?callable $delay = null)
    {
        $this->decider = $decider;
        $this->nextHandler = $nextHandler;
        $this->delay = $delay ?: static function (int $retries): int {
            return (int) ((2 ** ($retries - 1)) * 1000);
        };
    }

    /**
     * @return PromiseInterface<ResponseInterface, mixed>
     */
    public function __invoke(
        #[\SensitiveParameter]
        RequestInterface $request,
        #[\SensitiveParameter]
        array $options
    ): PromiseInterface {
        if (!isset($options['retries'])) {
            $options['retries'] = 0;
        } elseif (!\is_int($options['retries'])) {
            throw new \InvalidArgumentException('retries must be an integer');
        }

        $bodyPosition = self::bodyPosition($request);

        /** @var PromiseInterface<ResponseInterface, mixed> */
        return ($this->nextHandler)($request, $options)
            ->then(
                $this->onFulfilled($request, $options, $bodyPosition),
                $this->onRejected($request, $options, $bodyPosition)
            );
    }

    /**
     * Execute fulfilled closure
     */
    private function onFulfilled(RequestInterface $request, array $options, ?int $bodyPosition): callable
    {
        return function (
            #[\SensitiveParameter]
            $value
        ) use ($request, $options, $bodyPosition) {
            if (!($this->decider)(
                $options['retries'],
                $request,
                $value,
                null
            )) {
                return $value;
            }

            return $this->doRetry($request, $options, $bodyPosition, $value);
        };
    }

    /**
     * Execute rejected closure
     */
    private function onRejected(RequestInterface $req, array $options, ?int $bodyPosition): callable
    {
        return function (
            #[\SensitiveParameter]
            mixed $reason
        ) use ($req, $options, $bodyPosition): PromiseInterface {
            if ($reason instanceof \Error || $reason instanceof InvalidArgumentException || !($this->decider)(
                $options['retries'],
                $req,
                null,
                $reason
            )) {
                return P\Create::rejectionFor($reason);
            }

            /** @var PromiseInterface<mixed, mixed> */
            return $this->doRetry($req, $options, $bodyPosition, null, $reason);
        };
    }

    /**
     * Position of a non-seekable request body, if it reports one.
     */
    private static function bodyPosition(
        #[\SensitiveParameter]
        RequestInterface $request
    ): ?int {
        $body = $request->getBody();

        try {
            return $body->isSeekable() ? null : $body->tell();
        } catch (\Exception $e) {
            // A proc_open() pipe has no position until its first byte is read.
            return null;
        }
    }

    /**
     * @return PromiseInterface<ResponseInterface, mixed>
     *
     * @throws RequestException when the body cannot be rewound
     */
    private function doRetry(
        #[\SensitiveParameter]
        RequestInterface $request,
        #[\SensitiveParameter]
        array $options,
        ?int $bodyPosition,
        #[\SensitiveParameter]
        ?ResponseInterface $response,
        #[\SensitiveParameter]
        mixed $reason = null
    ): PromiseInterface {
        if (self::bodyPosition($request) !== $bodyPosition) {
            $message = 'Retry failed because the request body could not be rewound';

            if ($reason instanceof ResponseException) {
                throw new ResponseException($message, $request, $reason->getResponse(), $reason);
            }

            if ($response !== null) {
                throw new ResponseException($message, $request, $response);
            }

            throw new RequestException($message, $request, 0, $reason instanceof \Exception ? $reason : null);
        }

        ++$options['retries'];
        $options['delay'] = ($this->delay)($options['retries'], $response, $request);

        return $this($request, $options);
    }
}
