<?php

declare(strict_types=1);

namespace GuzzleHttp\Handler;

use GuzzleHttp\Exception\InvalidArgumentException;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Exception\ResponseTransferException;
use GuzzleHttp\NonSerializableTrait;
use GuzzleHttp\Psr7\DiagnosticValue;
use GuzzleHttp\Psr7\Exception\TimeoutException;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\RedirectMiddleware;
use GuzzleHttp\RequestOptions;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;

/**
 * Represents a cURL easy handle and the data it populates.
 *
 * @internal
 */
final class EasyHandle
{
    use NonSerializableTrait;

    /**
     * @var \CurlHandle cURL handle
     */
    public $handle;

    public StreamInterface $sink;

    /**
     * @var StreamInterface|null Configured sink while a response that cannot
     *                           have a body, or the body of a redirect
     *                           response, is kept out of it
     */
    private ?StreamInterface $configuredSink = null;

    public RequestInterface $request;

    /**
     * @var list<string> Received HTTP headers so far
     */
    public array $headers = [];

    /**
     * @var list<string> Valid trailer lines, retained only when an
     *                   on_trailers callback is configured
     */
    public array $trailers = [];

    /**
     * @var bool Whether this handle was configured with CURLOPT_PIPEWAIT
     */
    public bool $usesPipewait = false;

    /**
     * @var bool Whether this handle was configured for libcurl's cleartext
     *           HTTP/2 upgrade
     */
    public bool $requestsHttp2Upgrade = false;

    /**
     * @var bool Whether this handle was configured to send a request body
     */
    public bool $sendsBody = false;

    /**
     * @var bool Whether processMessages() settled the deferred promise, which
     *           a rewind retry settles with a still-pending promise
     */
    public bool $deferredSettled = false;

    /**
     * @var ResponseInterface|null Received response (if any)
     */
    public ?ResponseInterface $response = null;

    /**
     * @var ResponseInterface|null Response cleared by a later header block
     *                             (if any)
     */
    public ?ResponseInterface $clearedResponse = null;

    /**
     * @var float|null libcurl's redirect time when the response's header block
     *                 ended, which a custom handle factory may not record
     */
    public ?float $responseAttempt = null;

    /**
     * @var array Request options
     */
    public array $options = [];

    /**
     * @var int cURL error number (if any)
     */
    public int $errno = 0;

    /**
     * @var bool Whether a throwable escaped curl_exec() during the transfer
     */
    public bool $interrupted = false;

    /**
     * @var string|null Effective CURLOPT_PROXY value the handle was created with (if any)
     */
    public ?string $effectiveProxy = null;

    /**
     * Proxy tunnel or SOCKS proxy section signature for connection-reuse
     * isolation, or null when the request does not require sectioning.
     */
    public ?string $proxyTunnelSignature = null;

    /**
     * @var \Throwable|null Exception during on_headers (if any)
     */
    public ?\Throwable $onHeadersException = null;

    /**
     * @var \Throwable|null Exception during progress callback (if any)
     */
    public ?\Throwable $progressException = null;

    /**
     * @var bool Whether the progress callback requested abort
     */
    public bool $progressAborted = false;

    /**
     * @var \Throwable|null Exception during createResponse (if any)
     */
    public ?\Throwable $createResponseException = null;

    /**
     * @var ResponseException|null Response header failure, if any.
     */
    public ?ResponseException $responseHeaderException = null;

    /**
     * @var TimeoutException|null Exception during request body read timeout.
     */
    public ?TimeoutException $bodyReadTimeoutException = null;

    /**
     * @var TimeoutException|null Exception during request body rewind timeout.
     */
    public ?TimeoutException $bodyRewindTimeoutException = null;

    /**
     * @var \Throwable|null Exception during request body rewind.
     */
    public ?\Throwable $bodyRewindException = null;

    /**
     * @var bool Whether libcurl resent the request body without rewinding it.
     */
    public bool $bodyRewindSkipped = false;

    /**
     * @var \Throwable|null Exception during request body read.
     */
    public ?\Throwable $bodyReadException = null;

    /**
     * @var bool Whether libcurl read from the request body and may still want
     *           to rewind it.
     */
    public bool $bodyRewindPending = false;

    /**
     * @var TimeoutException|null Exception during response sink write timeout.
     */
    public ?TimeoutException $sinkWriteTimeoutException = null;

    /**
     * @var \Throwable|null Exception during response sink write.
     */
    public ?\Throwable $sinkWriteException = null;

    /**
     * @var bool Whether the response sink accepted a different byte count.
     */
    public bool $sinkWriteIncomplete = false;

    /**
     * @var int Number of response body bytes accepted by the sink.
     */
    public int $responseBodyBytes = 0;

    /**
     * @var \OverflowException|null Unrepresentable response body size or byte count.
     */
    public ?\OverflowException $responseBodySizeException = null;

    /**
     * Attach a response to the easy handle based on the received headers.
     *
     * @throws \RuntimeException if no headers have been received or the first
     *                           header line is invalid.
     */
    public function createResponse(): void
    {
        $this->response = null;
        $this->responseBodyBytes = 0;
        $this->responseBodySizeException = null;
        $this->responseHeaderException = null;

        if ($this->configuredSink !== null) {
            $this->sink = $this->configuredSink;
            $this->configuredSink = null;
        }

        [$ver, $status, $reason, $headers] = HeaderProcessor::parseHeaders($this->headers);
        $normalizedKeys = HeaderProcessor::normalizeHeaderKeys($headers);

        // Non-101 informational responses precede the final response. Do not
        // expose them as the response for a transfer that ends before the final
        // response arrives. 101 switches protocol and is kept as terminal,
        // unless it switches to h2c, the upgrade that libcurl itself requests
        // for this handle: the response only follows that 101. libcurl can
        // fall back to HTTP/1.1 within a transfer, where a 101 is terminal.
        $upgradesToHttp2 = $this->requestsHttp2Upgrade
            && isset($normalizedKeys['upgrade'])
            && Utils::caselessContains(\implode(',', $headers[$normalizedKeys['upgrade']]), 'h2c');
        if ($status < 200 && ($status !== 101 || $upgradesToHttp2)) {
            return;
        }

        $canHaveBody = HeaderProcessor::responseCanHaveBody($this->request->getMethod(), $status);
        $framingFailure = null;
        try {
            $declaredLength = HeaderProcessor::validateResponseFraming($this->request->getMethod(), $status, $headers);
            HeaderProcessor::assertContentLengthWithinPlatformLimit($declaredLength);
        } catch (\RuntimeException $e) {
            $framingFailure = $e;
        }

        // libcurl removes the chunked transfer coding from the body, but 8.1.0
        // to 8.13.0 only where it is the first coding on a line.
        if ($framingFailure === null && $canHaveBody && \preg_grep('/^Transfer-Encod[Ii]ng:[ \t,]*chunked/i', $this->headers)) {
            HeaderProcessor::removeHeader('Transfer-Encoding', $headers);
        }

        $decodeContent = $this->options['decode_content'] ?? false;
        if ($framingFailure === null && $canHaveBody && $decodeContent !== false && isset($normalizedKeys['content-encoding'])) {
            $headers['x-encoded-content-encoding'] = HeaderProcessor::removeHeader('Content-Encoding', $headers);
            $encodedContentLength = HeaderProcessor::removeHeader('Content-Length', $headers);
            if ($encodedContentLength !== []) {
                $headers['x-encoded-content-length'] = $encodedContentLength;
            }
        }

        // Attach a response to the easy handle with the parsed headers. Any
        // exception propagates to the caller (CurlFactory), which records it as
        // the createResponseException — do not catch it here.
        $responseFactory = self::requireResponseFactory($this->options[RequestOptions::RESPONSE_FACTORY] ?? new HttpFactory());
        $response = $responseFactory->createResponse($status, $reason ?? '')->withProtocolVersion($ver);
        foreach ($headers as $name => $value) {
            $response = $response->withAddedHeader((string) $name, $value);
        }

        if (!$canHaveBody || RedirectMiddleware::handlesResponse($this->options, $status, $headers)) {
            $streamFactory = self::requireStreamFactory($this->options[RequestOptions::STREAM_FACTORY] ?? new HttpFactory());
            $this->configuredSink = $this->sink;
            $this->sink = $streamFactory->createStreamFromResource(Utils::tryFopen('php://temp', 'w+'));
        }

        $this->response = $response->withBody($this->sink);

        if ($framingFailure instanceof \OverflowException) {
            $this->responseHeaderException = new ResponseException(
                $framingFailure->getMessage(),
                $this->request,
                $this->response,
                $framingFailure
            );
        } elseif ($framingFailure !== null) {
            $this->responseHeaderException = new ResponseTransferException(
                $framingFailure->getMessage(),
                $this->request,
                $this->response,
                $framingFailure
            );
        }
    }

    private static function requireResponseFactory(mixed $factory): ResponseFactoryInterface
    {
        if (!$factory instanceof ResponseFactoryInterface) {
            throw new InvalidArgumentException(\sprintf(
                '%s must be an instance of %s',
                RequestOptions::RESPONSE_FACTORY,
                ResponseFactoryInterface::class
            ));
        }

        return $factory;
    }

    /**
     * @param mixed $factory
     */
    private static function requireStreamFactory($factory): StreamFactoryInterface
    {
        if (!$factory instanceof StreamFactoryInterface) {
            throw new InvalidArgumentException(\sprintf(
                '%s must be an instance of %s',
                RequestOptions::STREAM_FACTORY,
                StreamFactoryInterface::class
            ));
        }

        return $factory;
    }

    /**
     * @throws \BadMethodCallException
     */
    public function __get(string $name): void
    {
        $msg = $name === 'handle'
            ? 'The EasyHandle has been released'
            : \sprintf('Invalid property: %s', DiagnosticValue::escape($name));

        throw new \BadMethodCallException($msg);
    }
}
