<?php

declare(strict_types=1);

namespace GuzzleHttp\Handler;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\InvalidArgumentException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use GuzzleHttp\Exception\ResponseTransferException;
use GuzzleHttp\Exception\TlsException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\HostIdentity;
use GuzzleHttp\Multiplexing;
use GuzzleHttp\NonSerializableTrait;
use GuzzleHttp\Promise as P;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\ProxyOptions;
use GuzzleHttp\Psr7;
use GuzzleHttp\Psr7\Exception\TimeoutException;
use GuzzleHttp\RedirectMiddleware;
use GuzzleHttp\RequestOptions;
use GuzzleHttp\TransferStats;
use GuzzleHttp\TransportSharing;
use Openssl\Session;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;

/**
 * HTTP handler that uses PHP's HTTP stream wrapper.
 */
final class StreamHandler
{
    use NonSerializableTrait;

    private const KNOWN_CONSTRUCTOR_OPTIONS = [
        'max_host_connections' => true,
        'max_total_connections' => true,
        'transport_sharing' => true,
    ];

    /**
     * Peers tracked by the TLS session cache, matching libcurl's share handle
     * TLS session cache (25 peers, up to 2 sessions each).
     */
    private const TLS_SESSION_CACHE_MAX_KEYS = 25;

    // Each phrase has a space, which Psr7\Uri keeps out of the URL PHP quotes.
    private const CONNECTION_ERRORS = [
        'php_network_getaddresses: ',
        'gethostbyname failed',
        'Unable to connect to',
        'Connection refused',
        'No connection could be made because the target machine actively refused it',
        'connection attempt failed',
        'connect() failed',
        'Network is unreachable',
        'No route to host',
        'Host is unreachable',
        'Host is down',
        'Cannot connect to HTTPS server through proxy',
        'Failed to enable crypto',
    ];

    // The connect() errors after which the next address is tried.
    private const ADDRESS_ERRORS = [
        'Connection refused',
        'No connection could be made because the target machine actively refused it',
        'Network is unreachable',
        'No route to host',
        'Host is unreachable',
        'Host is down',
    ];

    private const CONNECT_TIMEOUT_ERRORS = [
        'Connection timed out',
        'Operation timed out',
        'SSL: Handshake timed out',
        'did not properly respond after a period of time',
    ];

    // PHP's words for a refused TLS file or a peer that fails verification.
    private const TLS_ERRORS = [
        'Unable to set local cert chain file',
        'Unable to set private key file',
        'failed loading cafile stream',
        'no valid certs found cafile stream',
        'peer certificate',
        'Could not verify peer',
        'peer_fingerprint ',
    ];

    // PHP's frame for OpenSSL's error lines, with its line break escaped.
    private const OPENSSL_ERRORS_FRAME = 'OpenSSL Error messages:\x0A';

    private const NETWORK_ERRORS = [
        'HTTP request failed!',
        'SSL: Connection reset by peer',
        'SSL: Broken pipe',
        'unexpected eof while reading',
    ];

    // PHP's HTTP wrapper can collapse wrapper-level errors to OpenFailed.
    // These codes classify only errors delivered directly to the context
    // handler. NetworkRecvFailed is omitted because PHP currently emits it for
    // handshake-time certificate policy failures.
    private const STRUCTURED_NETWORK_ERROR_CODES = [
        'NetworkSendFailed',
    ];

    // SslNotSupported can be emitted directly by a transport that cannot
    // enable crypto. Standard ext-openssl proxy failures are normally
    // collapsed to OpenFailed and continue to use message classification.
    private const STRUCTURED_CONNECTION_ERROR_CODES = [
        'SslNotSupported',
    ];

    /**
     * Default idle timeout in milliseconds when the "read_timeout" option is
     * not set. Matches PHP's default_socket_timeout default, which the
     * handler never consults.
     */
    private const DEFAULT_IDLE_TIMEOUT_MS = 60000;

    /**
     * Milliseconds by which an open may end before the deadline and still
     * count as timed out, as PHP can end a wait slightly before its timeout.
     */
    private const TIMER_SLACK_MS = 50;

    /**
     * Maximum number of content codings to decode, as in libcurl 8.21.0 and
     * newer.
     */
    private const MAX_CONTENT_CODINGS = 5;

    /**
     * Number of transfers currently opening, which share the from ini setting.
     */
    private static int $fromBlankDepth = 0;

    /**
     * @var string|false
     */
    private static $fromToRestore = false;

    private string $transportSharingMode;

    private bool $connectionCapsConfigured = false;

    private ?StreamTlsSessionCache $sessionCache = null;

    /**
     * Accepts an associative array of options:
     *
     * - max_host_connections: Optional positive integer or null. A non-null
     *   value marks the handler as incompatible with enabled response
     *   streaming; the number is not used for stream-handler admission.
     * - max_total_connections: Optional positive integer or null. A non-null
     *   value marks the handler as incompatible with enabled response
     *   streaming; the number is not used for stream-handler admission.
     * - transport_sharing: Optional transport sharing mode.
     *
     * The stream handler cannot cap streamed connections, so a configured cap
     * marker rejects enabled response streaming ("stream" => true). Accepted
     * transfers are buffered and hold at most one connection per in-flight
     * call, but overlapping buffered calls are not collectively limited.
     *
     * @param array{max_host_connections?: mixed, max_total_connections?: mixed, transport_sharing?: mixed} $options Array of options to use with the handler
     */
    public function __construct(array $options = [])
    {
        foreach ($options as $name => $_) {
            if (!isset(self::KNOWN_CONSTRUCTOR_OPTIONS[$name])) {
                throw new InvalidArgumentException(\sprintf('Invalid StreamHandler constructor option "%s".', Psr7\DiagnosticValue::escape((string) $name)));
            }
        }

        $this->transportSharingMode = CurlShareHandleState::normalizeMode(
            $options['transport_sharing'] ?? null,
            'transport_sharing'
        );

        foreach (['max_host_connections', 'max_total_connections'] as $capOption) {
            $value = $options[$capOption] ?? null;
            if ($value === null) {
                continue;
            }

            if (!\is_int($value) || $value < 1) {
                throw new InvalidArgumentException(\sprintf('%s must be a positive integer.', $capOption));
            }

            $this->connectionCapsConfigured = true;
        }
    }

    /**
     * Sends an HTTP request.
     *
     * @param RequestInterface $request Request to send.
     * @param array            $options Request transfer options.
     *
     * @return PromiseInterface<ResponseInterface, mixed>
     */
    public function __invoke(
        #[\SensitiveParameter]
        RequestInterface $request,
        #[\SensitiveParameter]
        array $options
    ): PromiseInterface {
        try {
            return $this->transfer($request, $options);
        } catch (\Throwable $e) {
            /** @var PromiseInterface<ResponseInterface, mixed> */
            return P\Create::rejectionFor($e);
        }
    }

    /**
     * @return PromiseInterface<ResponseInterface, mixed>
     */
    private function transfer(
        #[\SensitiveParameter]
        RequestInterface $request,
        #[\SensitiveParameter]
        array $options
    ): PromiseInterface {
        // Sleep if there is a delay specified.
        if (isset($options['delay'])) {
            Clock::sleep((int) ($options['delay'] * 1000));
        }

        $multiplex = $options['multiplex'] ?? null;

        // Multiplexing::NONE is trivially satisfied: the stream handler sends
        // one HTTP/1.x request per connection and never multiplexes.
        if (null !== $multiplex && !\in_array($multiplex, [Multiplexing::NONE, Multiplexing::EAGER, Multiplexing::WAIT, Multiplexing::REQUIRE_EAGER, Multiplexing::REQUIRE_WAIT], true)) {
            throw new InvalidArgumentException(\sprintf(
                'The "multiplex" option must be null or a GuzzleHttp\\Multiplexing::* constant; received %s.',
                \get_debug_type($multiplex)
            ));
        }

        if (\in_array($multiplex, [Multiplexing::REQUIRE_EAGER, Multiplexing::REQUIRE_WAIT], true)) {
            throw new RequestException('The stream handler cannot guarantee a multiplexed protocol; required multiplexing needs a cURL handler.', $request);
        }

        if (1 !== \preg_match('/^[a-zA-Z0-9\'`#$%&*+.^_|~!-]+$/D', $request->getMethod())) {
            throw new RequestException('HTTP method must be a valid HTTP token.', $request);
        }

        $protocolVersion = $request->getProtocolVersion();

        if ('' === $protocolVersion) {
            throw new RequestException('HTTP protocol version must not be empty.', $request);
        }

        if (1 !== \preg_match('/^\d+(?:\.\d+)?$/D', $protocolVersion)) {
            throw new RequestException('HTTP protocol version must be a valid HTTP version number.', $request);
        }

        if ('1.0' !== $protocolVersion && '1.1' !== $protocolVersion) {
            throw new RequestException(sprintf('HTTP/%s is not supported by the stream handler.', $protocolVersion), $request);
        }

        if (isset($options['on_stats']) && !\is_callable($options['on_stats'])) {
            throw new InvalidArgumentException('on_stats must be callable');
        }

        $startTime = null;
        /** @var \Throwable|null $onStatsException Set by reference. */
        $onStatsException = null;
        if (isset($options['on_stats'])) {
            $startTime = Clock::now();
            $onStats = $options['on_stats'];
            $options['on_stats'] = static function (TransferStats $stats) use ($onStats, &$onStatsException): void {
                try {
                    $onStats($stats);
                } catch (\Throwable $e) {
                    $onStatsException = $e;

                    throw $e;
                }
            };
        }

        self::rejectUnsupportedRequestOptions($request, $options);
        $this->rejectStreamingWithConnectionCaps($options);
        $this->assertTransportSharingSupported();

        // The stream wrapper sends HEAD request bodies, unlike cURL's NOBODY
        // path, so validate their framing normally.
        $framing = RequestFraming::analyze($request->withoutHeader('Expect'));
        $request = $framing->request;
        $started = false;
        $stream = null;

        try {
            self::assertRequestUriSupported($request, $options);
            $body = $framing->materialize();
            if ($framing->contentLength === null && ($body !== '' || \in_array($request->getMethod(), ['PUT', 'POST'], true))) {
                $request = $request->withHeader('Content-Length', (string) \strlen($body));
            }

            $deadline = null;
            $headers = [];
            $stream = $this->createStream($request, $options, $body, $started, $deadline, $headers);

            return $this->createResponse(
                $request,
                $options,
                $stream,
                (int) \ftell($stream),
                $headers,
                $startTime,
                $deadline
            );
        } catch (\Throwable $e) {
            // The exception's trace would keep the connection open.
            if (\is_resource($stream)) {
                \fclose($stream);
            }

            if ($e === $onStatsException) {
                throw $e;
            }

            if (!$e instanceof TransferException && !$e instanceof \InvalidArgumentException && !$e instanceof \Error) {
                $e = new RequestException($e->getMessage(), $request, 0, $e);
            }

            if ($started) {
                $this->invokeStats($options, $request, $startTime, null, $e);
            }

            /** @var PromiseInterface<ResponseInterface, mixed> */
            return P\Create::rejectionFor($e);
        }
    }

    private static function isConnectTimeoutError(string $message): bool
    {
        foreach (self::CONNECT_TIMEOUT_ERRORS as $timeoutError) {
            if (Psr7\Utils::caselessContains($message, $timeoutError)) {
                return true;
            }
        }

        return false;
    }

    private static function isTlsError(string $message): bool
    {
        // Leave out the file path that follows each message.
        $warnings = '';
        foreach (\explode('[message] ', $message) as $warning) {
            $warnings .= (string) \strstr($warning, '; [file] ', true);
        }

        // An alert that arrives after the handshake fails the request instead.
        if (
            !Psr7\Utils::caselessContains($warnings, 'Failed to enable crypto')
            && !Psr7\Utils::caselessContains($warnings, 'Cannot connect to HTTPS server through proxy')
        ) {
            return false;
        }

        foreach (self::TLS_ERRORS as $tlsError) {
            if (Psr7\Utils::caselessContains($warnings, $tlsError)) {
                return true;
            }
        }

        $line = \strstr($warnings, self::OPENSSL_ERRORS_FRAME);

        return $line !== false && OpenSslError::isRepeating(\substr($line, \strlen(self::OPENSSL_ERRORS_FRAME)));
    }

    private static function isConnectionError(string $message): bool
    {
        foreach (self::CONNECTION_ERRORS as $connectionError) {
            if (Psr7\Utils::caselessContains($message, $connectionError)) {
                return true;
            }
        }

        return false;
    }

    private static function isAddressError(string $message): bool
    {
        // Reported on its own, the connect failed and nothing was sent.
        if (\substr_count($message, '[message]') !== 1) {
            return false;
        }

        // PHP 8.5 and older quote the URL in front of the reason, and the file
        // path follows it.
        $reason = \substr($message, (int) \strrpos($message, 'open stream: '));
        $reason = (string) \strstr($reason, '; [file] ', true);

        foreach (self::ADDRESS_ERRORS as $addressError) {
            if (Psr7\Utils::caselessContains($reason, $addressError)) {
                return true;
            }
        }

        return false;
    }

    private static function isSendError(string $message): bool
    {
        // A failed write ("Send of N bytes failed ...") implies an established connection.
        return Psr7\Utils::caselessContains($message, 'bytes failed with errno=');
    }

    private static function isNetworkError(string $message): bool
    {
        foreach (self::NETWORK_ERRORS as $networkError) {
            if (Psr7\Utils::caselessContains($message, $networkError)) {
                return true;
            }
        }

        return false;
    }

    private static function isNoResponseError(string $message): bool
    {
        // Reported on its own, PHP names no cause for the missing response.
        return \substr_count($message, '[message]') === 1 && Psr7\Utils::caselessContains($message, 'HTTP request failed!');
    }

    /**
     * @param string[] $streamErrorCodes
     */
    private static function createStreamFailureException(
        #[\SensitiveParameter]
        string $message,
        #[\SensitiveParameter]
        RequestInterface $request,
        #[\SensitiveParameter]
        \Exception $previous,
        array $streamErrorCodes
    ): TransferException {
        if (self::isSendError($message) || self::hasStreamErrorCode($streamErrorCodes, self::STRUCTURED_NETWORK_ERROR_CODES)) {
            return self::isConnectTimeoutError($message)
                ? new NetworkTimeoutException($message, $request, $previous)
                : new NetworkException($message, $request, $previous);
        }

        if (self::isConnectTimeoutError($message)) {
            return new ConnectTimeoutException($message, $request, $previous);
        }

        if (self::isTlsError($message)) {
            return new TlsException($message, $request, 0, $previous);
        }

        if (self::hasStreamErrorCode($streamErrorCodes, self::STRUCTURED_CONNECTION_ERROR_CODES) || self::isConnectionError($message)) {
            return new ConnectException($message, $request, $previous);
        }

        if (self::isNetworkError($message)) {
            return new NetworkException($message, $request, $previous);
        }

        return new RequestException($message, $request, 0, $previous);
    }

    /**
     * @param string[] $streamErrorCodes
     * @param string[] $codes
     */
    private static function hasStreamErrorCode(array $streamErrorCodes, array $codes): bool
    {
        foreach ($streamErrorCodes as $streamErrorCode) {
            foreach ($codes as $code) {
                if ($streamErrorCode === $code) {
                    return true;
                }
            }
        }

        return false;
    }

    private function invokeStats(
        #[\SensitiveParameter]
        array $options,
        #[\SensitiveParameter]
        RequestInterface $request,
        ?float $startTime,
        #[\SensitiveParameter]
        ?ResponseInterface $response = null,
        #[\SensitiveParameter]
        ?\Throwable $error = null
    ): void {
        if (isset($options['on_stats'])) {
            $stats = new TransferStats($request, $response, Clock::now() - $startTime, $error, []);
            ($options['on_stats'])($stats);
        }
    }

    /**
     * @param resource $stream
     *
     * @return PromiseInterface<ResponseInterface, mixed>
     */
    private function createResponse(
        #[\SensitiveParameter]
        RequestInterface $request,
        #[\SensitiveParameter]
        array $options,
        $stream,
        int $offset,
        #[\SensitiveParameter]
        array $hdrs,
        ?float $startTime,
        ?float $deadline
    ): PromiseInterface {
        try {
            [$ver, $status, $reason, $headers] = HeaderProcessor::parseHeaders($hdrs);
        } catch (\Throwable $e) {
            // The exception's trace would keep the connection open.
            \fclose($stream);

            return $this->rejectResponseCreation($options, $request, $startTime, $e);
        }

        $canHaveBody = HeaderProcessor::responseCanHaveBody($request->getMethod(), $status);
        $framingFailure = null;
        $declaredLength = null;
        $chunked = false;
        try {
            $declaredLength = HeaderProcessor::validateResponseFraming($request->getMethod(), $status, $headers);
            $chunked = $canHaveBody && HeaderProcessor::parseTransferEncoding($headers);
            if (empty($options['stream'])) {
                HeaderProcessor::assertContentLengthWithinPlatformLimit($declaredLength);
            }
        } catch (\RuntimeException $e) {
            $framingFailure = $e;
        }

        if ($chunked) {
            HeaderProcessor::removeHeader('Transfer-Encoding', $headers);
        }

        $streamFactory = self::requireStreamFactory($options[RequestOptions::STREAM_FACTORY] ?? new Psr7\HttpFactory());
        $responseFactory = self::requireResponseFactory($options[RequestOptions::RESPONSE_FACTORY] ?? new Psr7\HttpFactory());

        // Wrap the transport resource with the configured stream factory, and
        // decorate buffered transfers with the deadline source before framing
        // and optional content decoding layer on top, so every read that pulls
        // from the transport observes the deadline.
        $resource = $stream;
        $stream = $streamFactory->createStreamFromResource($stream);
        if ($framingFailure === null && $deadline !== null && empty($options['stream'])) {
            $stream = self::createDeadlineSource($stream, $resource, $deadline, $options);
        }
        if ($chunked || !empty($options['stream'])) {
            $stream = new TransportStream($stream, $offset);
        }
        if ($chunked) {
            $stream = new ChunkedBodyStream($stream);
        } elseif (!empty($options['stream'])) {
            $length = HeaderProcessor::contentLengthToInt($declaredLength);
            if ($length !== null) {
                $stream = new DeclaredLengthStream($stream, $length);
            }
        }

        if ($framingFailure === null && $canHaveBody) {
            [$stream, $headers, $declaredLength] = self::checkDecode($options, $headers, $stream, $declaredLength, $deadline);
        }

        if ($framingFailure !== null || !$canHaveBody) {
            $sink = $streamFactory->createStream('');
        } elseif (RedirectMiddleware::handlesResponse($options, $status, $headers)) {
            $sink = $this->createSink($stream, ['sink' => null] + $options);
        } else {
            $sink = $this->createSink($stream, $options);
        }

        try {
            $response = $responseFactory->createResponse($status, $reason ?? '')->withProtocolVersion($ver);
            foreach ($headers as $name => $value) {
                $response = $response->withAddedHeader((string) $name, $value);
            }
            $response = $response->withBody($sink);
        } catch (\Throwable $e) {
            try {
                $stream->close();
            } catch (\Exception $closeFailure) {
                // Best-effort release; a failing transport close must not
                // mask the rejection.
            }

            return $this->rejectResponseCreation($options, $request, $startTime, $e);
        }

        if ($framingFailure !== null) {
            try {
                $stream->close();
            } catch (\Exception $e) {
                // Best-effort release; a failing transport close must not
                // mask the framing rejection.
            }

            $reason = $framingFailure instanceof \OverflowException
                ? new ResponseException($framingFailure->getMessage(), $request, $response, $framingFailure)
                : new ResponseTransferException($framingFailure->getMessage(), $request, $response, $framingFailure);
            $this->invokeStats($options, $request, $startTime, $response, $reason);

            /** @var PromiseInterface<ResponseInterface, mixed> */
            return P\Create::rejectionFor($reason);
        }

        // The header phase inside fopen() can only bound the time between
        // packets, so a header block that trickled in past the deadline is
        // rejected here, once it is complete. The transport is closed so a
        // streamed response cannot hold the connection open through the
        // rejection.
        if ($deadline !== null && Clock::now() >= $deadline) {
            try {
                $stream->close();
            } catch (\Exception $e) {
                // Best-effort release; a failing transport close must not
                // mask the timeout rejection.
            }

            $reason = new ResponseTimeoutException('Timed out while receiving the response headers', $request, $response);
            $this->invokeStats($options, $request, $startTime, $response, $reason);

            /** @var PromiseInterface<ResponseInterface, mixed> */
            return P\Create::rejectionFor($reason);
        }

        if (isset($options['on_headers'])) {
            try {
                $options['on_headers']($response, $request);
            } catch (\Throwable $e) {
                try {
                    $stream->close();
                } catch (\Exception $closeFailure) {
                    // Best-effort release; a failing transport close must
                    // not mask the callback failure.
                }

                // A streamed body is the transport and can no longer be read.
                if ($sink === $stream) {
                    $response = $response->withBody($streamFactory->createStream(''));
                }

                $reason = $e instanceof \Error ? $e : new ResponseException('An error was encountered during the on_headers event', $request, $response, $e);
                $this->invokeStats($options, $request, $startTime, $response, $reason);

                /** @var PromiseInterface<ResponseInterface, mixed> */
                return P\Create::rejectionFor($reason);
            }
        }

        if (!$canHaveBody) {
            // RFC 9110 / RFC 9112 section 6.3: octets after the header section
            // of a HEAD, 1xx, 204, 304, or CONNECT-2xx response are not part
            // of this response's body. Never read them, and release the
            // transport as soon as the headers are complete.
            try {
                $stream->close();
            } catch (\Exception $e) {
                // Best-effort release; a failing transport close must not fail
                // a fully received no-content response.
            }
        } elseif ($sink !== $stream) {
            try {
                $this->drain($request, $response, $stream, $sink, $declaredLength);
            } catch (\Throwable $e) {
                // PSR-7 wraps what a read throws.
                for ($previous = $e->getPrevious(); $previous !== null; $previous = $previous->getPrevious()) {
                    if ($previous instanceof ProgressCallbackException) {
                        $e = new ResponseException('An error was encountered during the progress event', $request, $response, $previous->getPrevious());

                        break;
                    }
                }

                $this->invokeStats($options, $request, $startTime, $response, $e);

                /** @var PromiseInterface<ResponseInterface, mixed> */
                return P\Create::rejectionFor($e);
            }
        }

        $this->invokeStats($options, $request, $startTime, $response, null);

        /** @var PromiseInterface<ResponseInterface, mixed> */
        return P\Create::promiseFor($response);
    }

    /**
     * @return PromiseInterface<ResponseInterface, mixed>
     */
    private function rejectResponseCreation(
        #[\SensitiveParameter]
        array $options,
        #[\SensitiveParameter]
        RequestInterface $request,
        ?float $startTime,
        #[\SensitiveParameter]
        \Throwable $previous
    ): PromiseInterface {
        $reason = match (true) {
            $previous instanceof \Error => $previous,
            default => new RequestException(
                'An error was encountered while creating the response',
                $request,
                0,
                $previous
            ),
        };

        $this->invokeStats($options, $request, $startTime, null, $reason);

        /** @var PromiseInterface<ResponseInterface, mixed> */
        return P\Create::rejectionFor($reason);
    }

    private function createSink(
        StreamInterface $stream,
        #[\SensitiveParameter]
        array $options
    ): StreamInterface {
        if (!empty($options['stream'])) {
            return $stream;
        }

        $streamFactory = self::requireStreamFactory($options[RequestOptions::STREAM_FACTORY] ?? new Psr7\HttpFactory());
        $hasSink = isset($options['sink']);
        $sink = $hasSink ? $options['sink'] : Psr7\Utils::tryFopen('php://temp', 'r+');

        if ($hasSink && \is_resource($sink)) {
            return self::streamForResourceSink(Psr7\Utils::streamFor($sink));
        }

        if (\is_string($sink)) {
            return new Psr7\LazyOpenStream($sink, 'w+');
        }

        if (!\is_resource($sink)) {
            return Psr7\Utils::streamFor($sink);
        }

        return $streamFactory->createStreamFromResource($sink);
    }

    /**
     * Decorates a caller-owned sink stream so that closing the response body
     * detaches Guzzle's wrapper without closing the original PHP resource.
     */
    private static function streamForResourceSink(StreamInterface $stream): StreamInterface
    {
        return Psr7\FnStream::decorate($stream, [
            'close' => static function () use ($stream): void {
                $stream->detach();
            },
        ]);
    }

    private static function requireStreamFactory(mixed $factory): StreamFactoryInterface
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
     * @return array{0: StreamInterface, 1: array, 2: ?string}
     */
    private static function checkDecode(
        #[\SensitiveParameter]
        array $options,
        array $headers,
        StreamInterface $stream,
        ?string $declaredLength,
        ?float $deadline
    ): array {
        // Automatically decode responses when instructed.
        if (isset($options['decode_content']) && $options['decode_content'] !== false) {
            $codings = HeaderProcessor::parseContentEncoding($headers);
            if ($codings !== [] && \count($codings) <= self::MAX_CONTENT_CODINGS && \array_diff($codings, ['gzip', 'x-gzip', 'deflate']) === []) {
                $length = HeaderProcessor::contentLengthToInt($declaredLength);
                if (empty($options['stream']) && $length !== null) {
                    // drain() cannot check a length that counts encoded bytes.
                    $stream = new DeclaredLengthStream($stream, $length);
                    $declaredLength = null;
                }

                // The last coding listed was applied last.
                foreach (\array_reverse($codings) as $coding) {
                    $stream = new InflateBodyStream($stream, $coding === 'deflate');

                    if ($deadline !== null && empty($options['stream'])) {
                        // One transport read can decode to gigabytes.
                        $stream = new DeadlineSourceStream($stream, $deadline, null);
                    }
                }

                $headers['x-encoded-content-encoding'] = HeaderProcessor::removeHeader('Content-Encoding', $headers);

                // The decoded length cannot be known without inflating the
                // stream, so keep the original length for inspection and
                // drop the now-unknown Content-Length header.
                $encodedContentLength = HeaderProcessor::removeHeader('Content-Length', $headers);
                if ($encodedContentLength !== []) {
                    $headers['x-encoded-content-length'] = $encodedContentLength;
                }
            }
        }

        return [$stream, $headers, $declaredLength];
    }

    /**
     * Drains the source stream into the "sink" client option.
     *
     * @throws \RuntimeException when the sink option is invalid.
     */
    private function drain(
        #[\SensitiveParameter]
        RequestInterface $request,
        #[\SensitiveParameter]
        ResponseInterface $response,
        StreamInterface $source,
        StreamInterface $sink,
        ?string $declaredResponseBodyLength
    ): StreamInterface {
        try {
            // Buffered paths reject unrepresentable lengths before draining.
            $declaredLength = HeaderProcessor::contentLengthToInt($declaredResponseBodyLength);

            try {
                $target = $this->createResponseSink($request, $response, $sink);
                // If a content-length header is provided, then stop reading once
                // that number of bytes has been read. This can prevent infinitely
                // reading from a stream when dealing with servers that do not
                // honor Connection: Close headers.
                $copied = Psr7\Utils::copyToStream($source, $target, $declaredLength ?? -1);
            } catch (ResponseException $e) {
                throw $e;
            } catch (TimeoutException $e) {
                throw new ResponseTimeoutException(
                    'Timed out while transferring the response body',
                    $request,
                    $response,
                    $e
                );
            } catch (\OverflowException $e) {
                throw new ResponseException($e->getMessage(), $request, $response, $e);
            } catch (\Exception $e) {
                // Any other response-body transfer failure surfaces as a
                // ResponseTransferException carrying the response.
                throw new ResponseTransferException(
                    $e->getMessage() !== '' ? $e->getMessage() : 'Failed while transferring the response body',
                    $request,
                    $response,
                    $e
                );
            }

            if ($declaredLength !== null && $copied < $declaredLength) {
                throw new ResponseTransferException(
                    'Response body ended before the declared Content-Length was reached',
                    $request,
                    $response
                );
            }

            try {
                if ($sink->isSeekable()) {
                    $sink->rewind();
                }
            } catch (\Exception $e) {
                throw new ResponseException(
                    $e->getMessage() !== '' ? $e->getMessage() : 'Failed to rewind the response body',
                    $request,
                    $response,
                    $e
                );
            }

            return $sink;
        } finally {
            try {
                $source->close();
            } catch (\Exception $e) {
                // Best-effort cleanup after the response body has been received.
            }
        }
    }

    private function createResponseSink(
        RequestInterface $request,
        ResponseInterface $response,
        StreamInterface $sink
    ): StreamInterface {
        return Psr7\FnStream::decorate($sink, [
            'close' => static function (): void {
            },
            'write' => static function (string $data) use ($request, $response, $sink): int {
                try {
                    $written = $sink->write($data);
                } catch (TimeoutException $e) {
                    throw new ResponseException(
                        'Timed out while writing the response body',
                        $request,
                        $response,
                        $e
                    );
                } catch (\Exception $e) {
                    throw new ResponseException(
                        $e->getMessage() !== '' ? $e->getMessage() : 'Failed to write the response body',
                        $request,
                        $response,
                        $e
                    );
                }

                if ($written <= 0) {
                    throw new ResponseException('Unable to write to stream', $request, $response);
                }

                return $written;
            },
            'getMetadata' => static function (?string $key = null) use ($sink) {
                // Force timed_out to false so Utils::writeAll() can't reclassify a sink-write
                // failure as a transport timeout. Sink write failures are ResponseException;
                // source-read timeouts are ResponseTimeoutException.
                if ($key === 'timed_out') {
                    return false;
                }

                return $sink->getMetadata($key);
            },
        ]);
    }

    /**
     * Decorates the transport stream so each buffered-body read observes the
     * remaining wall-clock budget of the "timeout" request option, bounded by
     * the "read_timeout" idle timeout when that is shorter. The transport is
     * switched to non-blocking mode because a blocking read waits for data up
     * to the transport's own timeout, which would keep the deadline from being
     * enforced while the server stalls.
     *
     * @param resource $resource
     */
    private static function createDeadlineSource(
        StreamInterface $stream,
        $resource,
        float $deadline,
        #[\SensitiveParameter]
        array $options
    ): StreamInterface {
        $idleTimeout = isset($options['read_timeout'])
            ? Timeout::toMilliseconds($options['read_timeout'], 'read_timeout')
            : self::DEFAULT_IDLE_TIMEOUT_MS;

        \stream_set_blocking($resource, false);

        return new DeadlineSourceStream($stream, $deadline, $idleTimeout > 0 ? $idleTimeout / 1000 : null);
    }

    /**
     * Create a resource and check to ensure it was created successfully
     *
     * @param callable(): (resource|false) $callback Callable that returns a stream resource, or false when resource creation fails.
     *
     * @return resource
     *
     * @throws \RuntimeException when the callback returns false or resource creation emits an error.
     */
    private function createResource(
        callable $callback,
        #[\SensitiveParameter]
        ?UriInterface $diagnosticUri = null
    ) {
        $scope = new Psr7\ErrorScope();
        $resource = $scope->run($callback);

        if (!$resource) {
            $details = [];
            foreach ($scope->getErrors() as $err) {
                foreach ($err as $key => $value) {
                    $rendered = $key === 'message' && $diagnosticUri !== null
                        ? UriDiagnostic::redactInMessage((string) $value, $diagnosticUri)
                        : Psr7\DiagnosticValue::escape((string) $value);
                    $details[] = \sprintf('[%s] %s', $key, $rendered);
                }
            }

            $message = 'Error creating resource';
            if ($details !== []) {
                $message .= ': '.\implode('; ', $details);
            }

            throw new \RuntimeException($message);
        }

        return $resource;
    }

    /**
     * @param string[] $headers
     *
     * @return resource
     */
    private function createStream(
        #[\SensitiveParameter]
        RequestInterface $request,
        #[\SensitiveParameter]
        array $options,
        #[\SensitiveParameter]
        string $body,
        bool &$started,
        ?float &$deadline,
        #[\SensitiveParameter]
        array &$headers
    ) {
        // Ensure SSL is verified by default
        if (!isset($options['verify'])) {
            $options['verify'] = true;
        }

        $params = [];
        $context = $this->getDefaultContext($request, $body);
        $customSslContext = [];

        if (isset($options['on_headers']) && !\is_callable($options['on_headers'])) {
            throw new InvalidArgumentException('on_headers must be callable');
        }

        $idleTimeout = isset($options['read_timeout'])
            ? Timeout::toMilliseconds($options['read_timeout'], 'read_timeout')
            : self::DEFAULT_IDLE_TIMEOUT_MS;

        $timeout = isset($options['timeout'])
            ? Timeout::toMilliseconds($options['timeout'], 'timeout')
            : 0;

        self::assertTlsVersionRangeForOptions($request, $options);

        $wrapProgressFailures = true;
        $this->applyHandlerOptions($request, $context, $options, $params, $wrapProgressFailures);

        // Resolve the proxy unconditionally (option first, then environment),
        // so an env-configured proxy applies even when no proxy option is set.
        $this->applyProxy($request, $context, $options['proxy'] ?? null);
        $this->applyProxyTls($request, $context, $options);

        self::rejectCryptoGroups($request, $options);

        if (isset($options['stream_context'])) {
            $streamContext = $options['stream_context'];
            if (!\is_array($streamContext)) {
                throw new InvalidArgumentException('stream_context must be an array');
            }
            self::rejectConflictingStreamContextOptions($streamContext);
            self::rejectUnsupportedStreamContextOptions($streamContext);
            $context = \array_replace_recursive($context, $streamContext);

            $sslContext = $streamContext['ssl'] ?? null;
            if (\is_array($sslContext)) {
                $customSslContext = $sslContext;
            }
        }

        $this->addDefaultTlsMinimum($request, $context);
        $this->addProxyTlsMaximum($request, $context);

        $commitTlsSessions = $this->applyTlsSessionResumption($request, $context, $customSslContext);

        $started = true;
        // With "request_fulluri" PHP sends the URI as it is given.
        $uri = $this->resolveHost($request)->withUserInfo('');
        if ($uri->getPath() === '') {
            $uri = $uri->withPath('/');
        }

        // PHP connects to the proxy when there is one.
        $matched = \preg_match('~^(.+://)(\[.+\]|[^:/]+)(.*)$~D', $context['http']['proxy'] ?? '', $match);
        if ($matched === false) {
            throw new \RuntimeException('Unable to read the proxy host: '.\preg_last_error_msg());
        }
        $proxy = $matched === 1 ? $match : null;
        // Without sockets only DNS could be asked, which does not know a proxy
        // named in the hosts file.
        $addresses = $proxy !== null && 'v6' === ($options['force_ip_resolve'] ?? null) && !\function_exists('socket_addrinfo_lookup')
            ? []
            : self::resolveAddresses($request, $options, $proxy[2] ?? $uri->getHost());

        while (true) {
            $address = \array_shift($addresses);
            if ($address !== null && $proxy !== null) {
                $context['http']['proxy'] = $proxy[1].$address.$proxy[3];
                // PHP would check a TLS proxy against the address.
                if ('https' !== $uri->getScheme()) {
                    $context['ssl']['peer_name'] = \rtrim($proxy[2], '.');
                }
            } elseif ($address !== null) {
                $uri = $uri->withHost($address);
            }

            $resource = $this->openStream($request, $uri, $context, $params, $idleTimeout, $timeout, $deadline, $headers, $addresses !== []);
            if ($resource !== null) {
                break;
            }

            // Like PHP's own loop, the next address gets what is left.
            if ($deadline !== null) {
                $timeout = \max(1, (int) (($deadline - Clock::now()) * 1000));
            }
        }

        // The caller reads a streamed body and gets what the callback throws.
        $wrapProgressFailures = empty($options['stream']);

        if ($commitTlsSessions !== null) {
            $commitTlsSessions();
        }

        return $resource;
    }

    /**
     * Opens the stream and reads the response headers. Returns null when PHP
     * could not connect and another address is left to try.
     *
     * @param string[] $headers
     *
     * @return resource|null
     */
    private function openStream(
        #[\SensitiveParameter]
        RequestInterface $request,
        #[\SensitiveParameter]
        UriInterface $uri,
        #[\SensitiveParameter]
        array $context,
        array $params,
        int $idleTimeout,
        int $timeout,
        ?float &$deadline,
        #[\SensitiveParameter]
        array &$headers,
        bool $hasNextAddress
    ) {
        // The context timeout governs connecting and the header-phase packet
        // gaps: the idle timeout, tightened to the deadline when that is
        // lower. It is always set so default_socket_timeout is never consulted.
        if ($timeout > 0 && ($idleTimeout <= 0 || $timeout < $idleTimeout)) {
            $context['http']['timeout'] = $timeout / 1000;
        } elseif ($idleTimeout > 0) {
            $context['http']['timeout'] = $idleTimeout / 1000;
        } else {
            // PHP only tries one address with -1, but Windows limits the value.
            $context['http']['timeout'] = \PHP_OS_FAMILY === 'Windows' ? -1 : 31536000;
        }

        $streamErrorCodes = [];
        $captureStreamErrors = true;
        $this->addStructuredStreamErrorHandler($context, $streamErrorCodes, $captureStreamErrors);

        $contextResource = $this->createResource(
            static function () use ($context, $params) {
                return \stream_context_create($context, $params);
            }
        );

        $failedToOpen = false;

        try {
            $resource = $this->createResource(function () use ($uri, $contextResource, $idleTimeout, $timeout, &$deadline, &$headers, $request, &$failedToOpen) {
                $deadline ??= $timeout > 0 ? Clock::now() + $timeout / 1000 : null;

                // Blank the from ini setting for the transfer so ambient
                // configuration cannot leak into a From header; the wrapper
                // cannot omit the header, so a configured ini sends it empty.
                // An empty setting is left alone, as blanking an unset one adds
                // the header. Overlapping transfers share the setting, so only
                // the first one saves it and only the last one restores it.
                $blankFrom = \function_exists('ini_set');
                if ($blankFrom) {
                    $iniFrom = \ini_get('from') !== '' ? \ini_set('from', '') : false;
                    if (self::$fromBlankDepth++ === 0) {
                        self::$fromToRestore = $iniFrom;
                    }
                }
                try {
                    $resource = @\fopen((string) $uri->withFragment(''), 'r', false, $contextResource);
                } finally {
                    if ($blankFrom && --self::$fromBlankDepth === 0 && self::$fromToRestore !== false) {
                        \ini_set('from', self::$fromToRestore);
                    }
                }

                if (false === $resource) {
                    $failedToOpen = true;

                    return false;
                }

                // PHP's HTTP wrapper takes the end of the stream for the end of
                // the header block.
                if (\stream_get_meta_data($resource)['eof']) {
                    throw new NetworkException('The connection closed before a complete response header block was received', $request);
                }

                // Any further header blocks are read under the context timeout.
                try {
                    $headers = self::readResponseHeaders($request, $resource, $deadline);
                } catch (\Throwable $e) {
                    // The exception's trace would keep the connection open.
                    \fclose($resource);

                    throw $e;
                }

                // Arm reads with the idle timeout, replacing the context
                // value the deadline may have tightened; -1 disables it.
                if ($idleTimeout > 0) {
                    $sec = \intdiv($idleTimeout, 1000);
                    $usec = ($idleTimeout % 1000) * 1000;
                    \stream_set_timeout($resource, $sec, $usec);
                } else {
                    \stream_set_timeout($resource, -1);
                }

                return $resource;
            }, $uri);
        } catch (ProgressCallbackException $e) {
            throw new RequestException('An error was encountered during the progress event', $request, 0, $e->getPrevious());
        } catch (TransferException $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            // PHP does not say why no response came, so only the deadline can
            // make it a timeout.
            if (
                self::isNoResponseError($e->getMessage())
                && $deadline !== null
                && Clock::now() >= $deadline - self::TIMER_SLACK_MS / 1000
            ) {
                throw new NetworkTimeoutException('Timed out while receiving the response headers', $request, $e);
            }

            // What a callback throws during the open is not a failed connect, and
            // no address is tried past the deadline.
            if ($hasNextAddress && $failedToOpen && self::isAddressError($e->getMessage()) && ($deadline === null || Clock::now() < $deadline)) {
                return null;
            }

            throw self::createStreamFailureException($e->getMessage(), $request, $e, $streamErrorCodes);
        } finally {
            $captureStreamErrors = false;
        }

        return $resource;
    }

    /**
     * Returns the header lines of the response. PHP's HTTP wrapper skips only
     * the first interim response, so the ones that follow it are read past
     * here.
     *
     * @param resource $stream
     *
     * @return string[]
     *
     * @throws NetworkException when no complete final response follows.
     */
    private static function readResponseHeaders(
        #[\SensitiveParameter]
        RequestInterface $request,
        $stream,
        ?float $deadline
    ): array {
        $block = \stream_get_meta_data($stream)['wrapper_data'];
        /** @var string[] $block */
        $block = \is_array($block) ? $block : [];

        while (true) {
            try {
                [, $status] = HeaderProcessor::parseHeaders($block);
            } catch (\RuntimeException $e) {
                // Left for createResponse() to reject.
                return $block;
            }

            if ($status >= 200 || $status === 101) {
                return $block;
            }

            $block = [];
            do {
                // stream_get_line() ignores auto_detect_line_endings and
                // consumes the line feed without returning it, so only the
                // position tells a complete line from the stream's last bytes.
                $position = (int) \ftell($stream);
                $line = $deadline === null || Clock::now() < $deadline ? \stream_get_line($stream, \PHP_INT_MAX, "\n") : false;
                if ($line === false || \ftell($stream) !== $position + \strlen($line) + 1) {
                    throw \stream_get_meta_data($stream)['eof']
                        ? new NetworkException('The connection closed before a complete response header block was received', $request)
                        : new NetworkTimeoutException('Timed out while receiving the response headers', $request);
                }

                // Only the line ending is removed: the header parser reads
                // leading whitespace as a fold, and a stray CR stays visible.
                if (\substr($line, -1) === "\r") {
                    $line = \substr($line, 0, -1);
                }
                if ($line !== '') {
                    $block[] = $line;
                }
            } while ($line !== '' || $block === []);
        }
    }

    /**
     * @param string[] $streamErrorCodes
     */
    private function addStructuredStreamErrorHandler(
        #[\SensitiveParameter]
        array &$context,
        array &$streamErrorCodes,
        bool &$captureStreamErrors
    ): void {
        if (!self::supportsStructuredStreamErrors()) {
            return;
        }

        if (!isset($context['stream']) || !\is_array($context['stream'])) {
            $context['stream'] = [];
        }

        $context['stream']['error_mode'] = \StreamErrorMode::Error;
        $context['stream']['error_store'] = \StreamErrorStore::None;
        /** @param \StreamError[] $errors */
        $context['stream']['error_handler'] = static function (
            #[\SensitiveParameter]
            array $errors
        ) use (&$streamErrorCodes, &$captureStreamErrors): void {
            if (!$captureStreamErrors) {
                return;
            }

            foreach ($errors as $error) {
                $name = $error->code->name;
                if (!\in_array($name, $streamErrorCodes, true)) {
                    $streamErrorCodes[] = $name;
                }
            }
        };
    }

    private static function supportsStructuredStreamErrors(): bool
    {
        // Any PHP 8.6 build qualifies, including pre-release and nightly
        // builds; the class check keeps unstable builds that do not carry
        // the final API fail-closed.
        return \PHP_VERSION_ID >= 80600 && \class_exists(\StreamError::class, false);
    }

    private static function assertRequestUriSupported(
        #[\SensitiveParameter]
        RequestInterface $request,
        #[\SensitiveParameter]
        array $options
    ): void {
        $uri = $request->getUri();
        $scheme = $uri->getScheme();
        if ($scheme === '') {
            throw new RequestException(
                'URI must include a scheme and host. Use an absolute URI, a network-path reference starting with //, or configure a base_uri.',
                $request
            );
        }

        if (!\in_array($scheme, ['http', 'https'], true)) {
            throw new RequestException(\sprintf("The scheme '%s' is not supported.", Psr7\DiagnosticValue::escape($scheme)), $request);
        }

        $protocols = Protocols::normalize($options['protocols'] ?? ['http', 'https']);
        if (!\in_array($scheme, $protocols, true)) {
            throw new RequestException(\sprintf('The scheme "%s" is not allowed by the protocols request option.', Psr7\DiagnosticValue::escape($scheme)), $request);
        }

        if ($uri->getHost() === '') {
            throw new RequestException(
                'URI must include a scheme and host. Use an absolute URI, a network-path reference starting with //, or configure a base_uri.',
                $request
            );
        }

        HostValidator::assertRequestHost($request);
    }

    private function applyHandlerOptions(
        #[\SensitiveParameter]
        RequestInterface $request,
        #[\SensitiveParameter]
        array &$context,
        #[\SensitiveParameter]
        array $options,
        array &$params,
        bool &$wrapProgressFailures
    ): void {
        foreach ($options as $key => $value) {
            if ($key === 'crypto_method') {
                $this->applyCryptoMethodOption($request, $context, $value);
            } elseif ($key === 'crypto_method_max') {
                $this->applyCryptoMethodMaxOption($context, $value);
            } elseif ($key === 'verify') {
                $this->applyVerifyOption($context, $value);
            } elseif ($key === 'cert') {
                $this->applyCertOption($context, $value);
            } elseif ($key === 'cert_type') {
                $this->applyCertTypeOption($value);
            } elseif ($key === 'ssl_key') {
                $this->applySslKeyOption($context, $value);
            } elseif ($key === 'ssl_key_type') {
                $this->applySslKeyTypeOption($value);
            } elseif ($key === 'progress') {
                $this->applyProgressOption($value, $params, $wrapProgressFailures);
            } elseif ($key === 'debug') {
                $this->applyDebugOption($request, $value, $params);
            }
        }
    }

    private function resolveHost(
        #[\SensitiveParameter]
        RequestInterface $request
    ): UriInterface {
        $uri = $request->getUri();

        $host = $uri->getHost();

        // Fold a numeric IPv4 spelling to the dotted quad libcurl connects
        // to, rather than leaving it to the platform resolver: macOS reads
        // the zero-padded 0177 as decimal 177 where glibc, musl and FreeBSD
        // read octal 127. The Host header is serialized from the request and
        // stays as written; the TLS peer name follows the same fold.
        $canonicalHost = self::canonicalConnectionHost($host);
        if ($canonicalHost !== $host) {
            $uri = $uri->withHost($canonicalHost);
        }

        return $uri;
    }

    /**
     * Returns the addresses the system resolver has for the host in the family
     * the "force_ip_resolve" option names, and none when no family is forced
     * or the host is an IP address.
     *
     * @return string[]
     */
    private static function resolveAddresses(
        #[\SensitiveParameter]
        RequestInterface $request,
        #[\SensitiveParameter]
        array $options,
        string $host
    ): array {
        $hostForIpCheck = \str_starts_with($host, '[') && \str_ends_with($host, ']')
            ? \substr($host, 1, -1)
            : self::canonicalConnectionHost($host);
        if (!isset($options['force_ip_resolve']) || \filter_var($hostForIpCheck, \FILTER_VALIDATE_IP)) {
            return [];
        }

        if ('v4' === $options['force_ip_resolve']) {
            $addresses = (new Psr7\ErrorScope())->run(static function () use ($host) {
                return gethostbynamel($host);
            });
            if (!$addresses) {
                throw new ConnectException(\sprintf("Could not resolve IPv4 address for host '%s'", Psr7\DiagnosticValue::escape($host)), $request);
            }

            return $addresses;
        }
        if ('v6' === $options['force_ip_resolve']) {
            $addresses = [];
            if (\function_exists('socket_addrinfo_lookup')) {
                // PHP 7.4 does not accept null for the service.
                foreach (\socket_addrinfo_lookup($host, '0', ['ai_family' => \AF_INET6, 'ai_socktype' => \SOCK_STREAM]) ?: [] as $info) {
                    $addresses[] = '['.\socket_addrinfo_explain($info)['ai_addr']['sin6_addr'].']';
                }
            } else {
                $records = (new Psr7\ErrorScope())->run(static function () use ($host) {
                    return \dns_get_record($host, \DNS_AAAA);
                });
                foreach ($records ?: [] as $record) {
                    if (isset($record['ipv6'])) {
                        $addresses[] = '['.$record['ipv6'].']';
                    }
                }
            }
            if ($addresses === []) {
                throw new ConnectException(\sprintf("Could not resolve IPv6 address for host '%s'", Psr7\DiagnosticValue::escape($host)), $request);
            }

            return $addresses;
        }

        return [];
    }

    /**
     * Returns a numeric IPv4 spelling folded to the dotted quad libcurl's
     * ipv4_normalize() produces, and every other host unchanged.
     */
    private static function canonicalConnectionHost(string $host): string
    {
        $binary = HostIdentity::numericIpv4ToBinary($host);
        if ($binary === null) {
            return $host;
        }

        return (string) \inet_ntop($binary);
    }

    private function addDefaultTlsMinimum(RequestInterface $request, array &$context): void
    {
        if ('https' !== $request->getUri()->getScheme() || !isset($context['ssl']) || !\is_array($context['ssl'])) {
            return;
        }

        if (
            \array_key_exists('crypto_method', $context['ssl'])
            || \array_key_exists('min_proto_version', $context['ssl'])
        ) {
            return;
        }

        $context['ssl']['min_proto_version'] = \STREAM_CRYPTO_PROTO_TLSv1_2;
    }

    private function addProxyTlsMaximum(
        #[\SensitiveParameter]
        RequestInterface $request,
        #[\SensitiveParameter]
        array &$context
    ): void {
        if ('https' !== $request->getUri()->getScheme() || !isset($context['ssl']) || !\is_array($context['ssl'])) {
            return;
        }

        // PHP cannot tunnel through a TLS proxy, and would apply the maximum
        // to the handshake with it.
        $proxy = $context['http']['proxy'] ?? null;
        if (!\is_string($proxy) || ProxyOptions::proxyScheme($proxy) !== 'tcp') {
            return;
        }

        if (
            \array_key_exists('crypto_method', $context['ssl'])
            || \array_key_exists('max_proto_version', $context['ssl'])
        ) {
            return;
        }

        // PHP caps a proxy tunnel at TLS 1.2 by default.
        $context['ssl']['max_proto_version'] = \STREAM_CRYPTO_PROTO_TLSv1_3;
    }

    /**
     * Wires PHP 8.6+ TLS session resumption into the SSL context. Preferred
     * sharing modes fall back to no sharing when a request cannot safely use
     * Guzzle-managed sessions; HANDLER_REQUIRE fails loudly instead.
     *
     * New sessions are held temporarily and committed only after the HTTPS
     * stream opens successfully. If PHP rejects peer verification or another
     * stream-open step fails, any session reported during that attempt is
     * discarded.
     *
     * @param array $customSslContext User-supplied stream_context['ssl']
     *                                values.
     */
    private function applyTlsSessionResumption(
        #[\SensitiveParameter]
        RequestInterface $request,
        #[\SensitiveParameter]
        array &$context,
        #[\SensitiveParameter]
        array $customSslContext = []
    ): ?\Closure {
        if (!$this->transportSharingRequested()) {
            return null;
        }

        $uri = $request->getUri();

        if ('https' !== $uri->getScheme()) {
            $this->failRequiredTlsSharingForRequest($request, 'handler-lifetime TLS session sharing only applies to HTTPS requests.');

            return null;
        }

        $host = $uri->getHost();

        // PHP opens a proxy transport with the full stream context, so a TLS
        // proxy handshake would consume origin-keyed session state; only a
        // tcp:// proxy keeps TLS on the origin leg alone.
        $proxy = $context['http']['proxy'] ?? null;
        if (\is_string($proxy) && ProxyOptions::proxyScheme($proxy) !== 'tcp') {
            $this->failRequiredTlsSharingForRequest($request, 'the proxy uses a TLS stream transport, which would mix proxy and origin TLS session state.');

            return null;
        }

        if (!isset($context['ssl']) || !\is_array($context['ssl'])) {
            $this->failRequiredTlsSharingForConfiguration('the final stream SSL context is not an array.');

            return null;
        }

        $unsupported = StreamTlsSessionCache::unsupportedContextReason($context['ssl'], $customSslContext);
        if ($unsupported !== null) {
            $this->failRequiredTlsSharingForConfiguration($unsupported);

            return null;
        }

        $cache = $this->sessionCache();
        if ($cache === null) {
            $this->failRequiredTlsSharingForConfiguration('PHP 8.6+ with the OpenSSL session API is required.');

            return null;
        }

        $key = StreamTlsSessionCache::peerKey(self::canonicalConnectionHost($host), $uri->getPort() ?? 443, $context['ssl']);
        $credentials = StreamTlsSessionCache::credentialFingerprint($context['ssl']);

        $session = $cache->find($key, $credentials);
        if ($session !== null) {
            $context['ssl']['session_data'] = $session;
        }

        // Sessions captured before the stream opens are staged so handshakes
        // that fail PHP's peer verification policy are never cached.
        $accepted = false;
        $staged = [];

        $context['ssl']['session_new_cb'] = static function (
            #[\SensitiveParameter]
            $stream,
            #[\SensitiveParameter]
            Session $session
        ) use ($cache, $key, $credentials, &$accepted, &$staged): void {
            if ($accepted) {
                $cache->store($key, $credentials, $session);

                return;
            }

            // A server can stream session tickets while withholding response
            // headers; keep only as many staged sessions as the cache retains.
            if (\count($staged) >= StreamTlsSessionCache::MAX_SESSIONS_PER_KEY) {
                \array_shift($staged);
            }

            $staged[] = $session;
        };

        return static function () use ($cache, $key, $credentials, &$accepted, &$staged): void {
            $accepted = true;

            foreach ($staged as $session) {
                $cache->store($key, $credentials, $session);
            }

            $staged = [];
        };
    }

    private function transportSharingRequested(): bool
    {
        return $this->transportSharingMode !== TransportSharing::NONE
            && $this->transportSharingMode !== TransportSharing::PERSISTENT_REQUIRE;
    }

    private function transportSharingRequired(): bool
    {
        return $this->transportSharingMode === TransportSharing::HANDLER_REQUIRE;
    }

    private function failRequiredTlsSharingForRequest(
        #[\SensitiveParameter]
        RequestInterface $request,
        string $reason
    ): void {
        if ($this->transportSharingRequired()) {
            throw new RequestException('The "transport_sharing" option requires stream handler TLS session sharing, but '.$reason, $request);
        }
    }

    private function failRequiredTlsSharingForConfiguration(string $reason): void
    {
        if ($this->transportSharingRequired()) {
            throw new InvalidArgumentException('The "transport_sharing" option requires stream handler TLS session sharing, but '.$reason);
        }
    }

    /**
     * Returns this handler's TLS session cache, or null when the configured
     * sharing mode shares nothing or the OpenSSL session API is unavailable.
     * Persistent (process-wide) sharing is a cURL-only feature, so
     * PERSISTENT_PREFER degrades to this per-handler cache while
     * PERSISTENT_REQUIRE is rejected before sharing applies.
     */
    private function sessionCache(): ?StreamTlsSessionCache
    {
        if (!$this->transportSharingRequested() || !StreamTlsSessionCache::isSupported()) {
            return null;
        }

        return $this->sessionCache ?? ($this->sessionCache = new StreamTlsSessionCache(self::TLS_SESSION_CACHE_MAX_KEYS));
    }

    private function getDefaultContext(
        #[\SensitiveParameter]
        RequestInterface $request,
        #[\SensitiveParameter]
        string $body
    ): array {
        $headers = '';
        foreach ($request->getHeaders() as $name => $value) {
            // The first-class Proxy-Authorization field never enters the
            // stream context header block: PHP streams have no proxy-only
            // header channel, so applyProxy() rejects the field when a proxy
            // is selected and it is omitted on direct and bypassed routes.
            if (Psr7\Utils::caselessEquals((string) $name, 'Proxy-Authorization')) {
                continue;
            }

            foreach ($value as $val) {
                $val = (string) $val;
                if (\strpbrk("$name$val", "\r\n\0") !== false) {
                    throw new RequestException('Request header fields must not contain a carriage return, line feed or NUL byte.', $request);
                }

                if (1 !== \preg_match('/^[a-zA-Z0-9\'`#$%&*+.^_|~!-]+$/D', (string) $name)) {
                    throw new RequestException('Request header names must be valid HTTP tokens.', $request);
                }

                $headers .= "$name: $val\r\n";
            }
        }

        $userInfo = $request->getUri()->getUserInfo();
        if ($userInfo !== '' && !$request->hasHeader('Authorization')) {
            $credentials = \strpos($userInfo, ':') === false ? $userInfo.':' : $userInfo;
            $headers .= 'Authorization: Basic '.\base64_encode(\rawurldecode($credentials))."\r\n";
        }

        // HTTP/1.1 streams using the PHP stream wrapper require a
        // Connection: close header
        if ($request->getProtocolVersion() === '1.1' && !$request->hasHeader('Connection')) {
            $headers .= "Connection: close\r\n";
        }

        $context = [
            'http' => [
                'auto_decode' => false,
                'method' => $request->getMethod(),
                'header' => $headers,
                'protocol_version' => $request->getProtocolVersion(),
                'ignore_errors' => true,
                'follow_location' => 0,
            ],
            'ssl' => [],
        ];

        // An "http" request has no TLS peer but a proxy, which PHP checks
        // against the proxy's own host name.
        if ('https' === $request->getUri()->getScheme()) {
            $host = self::canonicalConnectionHost($request->getUri()->getHost());
            // PHP takes an IPv6 peer name without brackets.
            if (\str_starts_with($host, '[') && \str_ends_with($host, ']') && \filter_var(\substr($host, 1, -1), \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6)) {
                $host = \substr($host, 1, -1);
            }
            $context['ssl']['peer_name'] = $host;
        }

        // An empty context user_agent stops the HTTP stream wrapper from
        // appending a User-Agent header from the user_agent ini setting, so a
        // request without the header sends none, like the cURL handlers.
        if (!$request->hasHeader('User-Agent')) {
            $context['http']['user_agent'] = '';
        }

        if ('' !== $body) {
            $context['http']['content'] = $body;
            // Prevent the HTTP handler from adding a Content-Type header.
            if (!$request->hasHeader('Content-Type')) {
                $context['http']['header'] .= "Content-Type:\r\n";
            }
        }

        $context['http']['header'] = \rtrim($context['http']['header'], "\r\n");

        return $context;
    }

    private function assertTransportSharingSupported(): void
    {
        // The stream handler cannot pool live connections or share state across
        // handler instances; persistent sharing is cURL-only.
        if ($this->transportSharingMode === TransportSharing::PERSISTENT_REQUIRE) {
            throw new InvalidArgumentException('The "transport_sharing" option requires persistent transport sharing, which is only available through cURL share handles. The stream handler can only share handler-lifetime TLS sessions.');
        }

        // Handler-scoped sharing needs the PHP 8.6+ OpenSSL session API.
        if ($this->transportSharingMode === TransportSharing::HANDLER_REQUIRE && !StreamTlsSessionCache::isSupported()) {
            throw new InvalidArgumentException('The "transport_sharing" option requires handler-lifetime transport sharing, but the stream handler only supports it through TLS session resumption on PHP 8.6+ with the OpenSSL session API.');
        }
    }

    private static function rejectUnsupportedRequestOptions(
        #[\SensitiveParameter]
        RequestInterface $request,
        #[\SensitiveParameter]
        array $options
    ): void {
        if (
            \array_key_exists('curl', $options)
            && $options['curl'] !== null
            && $options['curl'] !== []
        ) {
            throw new InvalidArgumentException('Passing the "curl" request option to the stream handler is not supported because the stream handler ignores cURL options.');
        }

        if (\array_key_exists('expect', $options) && $options['expect'] !== false && $request->hasHeader('Expect')) {
            throw new InvalidArgumentException('Passing the "expect" request option to the stream handler is not supported when it adds an Expect header because the stream handler does not support Expect: 100-Continue.');
        }

        if (isset($options['on_trailers'])) {
            throw new InvalidArgumentException('Passing the "on_trailers" request option to the stream handler is not supported because the stream handler cannot observe trailers.');
        }
    }

    private function rejectStreamingWithConnectionCaps(
        #[\SensitiveParameter]
        array $options
    ): void {
        if ($this->connectionCapsConfigured && !empty($options['stream'])) {
            throw new InvalidArgumentException('Enabling the "stream" request option on a stream handler configured with the "max_host_connections" or "max_total_connections" option is not supported because streamed connections cannot be capped.');
        }
    }

    private static function rejectConflictingStreamContextOptions(
        #[\SensitiveParameter]
        array $streamContext
    ): void {
        $conflictingOptions = self::conflictingStreamContextOptions();

        foreach ($streamContext as $wrapper => $contextOptions) {
            if (!\is_string($wrapper) || !isset($conflictingOptions[$wrapper]) || !\is_array($contextOptions)) {
                continue;
            }

            foreach ($contextOptions as $option => $_) {
                if (!\is_string($option) || !\array_key_exists($option, $conflictingOptions[$wrapper])) {
                    continue;
                }

                $replacement = $conflictingOptions[$wrapper][$option];
                throw new InvalidArgumentException(\sprintf(
                    'Passing stream_context.%s.%s in the "stream_context" request option is not supported because it conflicts with Guzzle-managed request handling. Use %s instead.',
                    Psr7\DiagnosticValue::escape($wrapper),
                    Psr7\DiagnosticValue::escape($option),
                    $replacement
                ));
            }
        }
    }

    private static function rejectUnsupportedStreamContextOptions(
        #[\SensitiveParameter]
        array $streamContext
    ): void {
        $unsupportedOptions = self::unsupportedStreamContextOptions($streamContext);
        if ($unsupportedOptions === []) {
            return;
        }

        throw new InvalidArgumentException(\sprintf(
            'Passing PHP stream context options outside the built-in stream handler allow-list to the "stream_context" request option is not supported. Unsupported option%s: %s.',
            \count($unsupportedOptions) === 1 ? '' : 's',
            \implode(', ', $unsupportedOptions)
        ));
    }

    /**
     * @return string[]
     */
    private static function unsupportedStreamContextOptions(array $streamContext): array
    {
        $supportedOptions = self::supportedStreamContextOptions();
        $conflictingOptions = self::conflictingStreamContextOptions();
        $unsupportedOptions = [];

        foreach ($streamContext as $wrapper => $contextOptions) {
            if (!\is_string($wrapper) || !isset($supportedOptions[$wrapper])) {
                if (\is_array($contextOptions)) {
                    foreach ($contextOptions as $option => $_) {
                        if (\is_string($wrapper) && \is_string($option) && isset($conflictingOptions[$wrapper]) && \array_key_exists($option, $conflictingOptions[$wrapper])) {
                            continue;
                        }

                        $unsupportedOptions[] = \sprintf('stream_context.%s.%s', Psr7\DiagnosticValue::escape((string) $wrapper), Psr7\DiagnosticValue::escape((string) $option));
                    }
                } else {
                    $unsupportedOptions[] = \sprintf('stream_context.%s', Psr7\DiagnosticValue::escape((string) $wrapper));
                }

                continue;
            }

            if (!\is_array($contextOptions)) {
                $unsupportedOptions[] = \sprintf('stream_context.%s', Psr7\DiagnosticValue::escape($wrapper));

                continue;
            }

            foreach ($contextOptions as $option => $_) {
                if (\is_string($option) && isset($conflictingOptions[$wrapper]) && \array_key_exists($option, $conflictingOptions[$wrapper])) {
                    continue;
                }

                if (!\is_string($option) || !\array_key_exists($option, $supportedOptions[$wrapper])) {
                    $unsupportedOptions[] = \sprintf('stream_context.%s.%s', Psr7\DiagnosticValue::escape($wrapper), Psr7\DiagnosticValue::escape((string) $option));
                }
            }
        }

        return $unsupportedOptions;
    }

    /**
     * @return array<string, array<string, true>>
     */
    private static function supportedStreamContextOptions(): array
    {
        return [
            'http' => [
                'request_fulluri' => true,
            ],
            'socket' => [
                'bindto' => true,
                'tcp_nodelay' => true,
            ],
            'ssl' => [
                'SNI_enabled' => true,
                'capture_peer_cert' => true,
                'capture_peer_cert_chain' => true,
                'ciphers' => true,
                'disable_compression' => true,
                'no_ticket' => true,
                'peer_fingerprint' => true,
                'security_level' => true,
                'verify_depth' => true,
            ],
        ];
    }

    /**
     * @return array<string, array<string, string>>
     */
    private static function conflictingStreamContextOptions(): array
    {
        return [
            'http' => [
                'auto_decode' => 'Guzzle response framing and decoding',
                'content' => 'the request body',
                'follow_location' => 'the "allow_redirects" request option',
                'header' => 'the request headers',
                'max_redirects' => 'the "allow_redirects" request option',
                'method' => 'the request method',
                'protocol_version' => 'the request protocol version',
                'proxy' => 'the "proxy" request option',
                'timeout' => 'the "timeout" and "read_timeout" request options',
            ],
            'ssl' => [
                'allow_self_signed' => 'the "verify" request option',
                'cafile' => 'the "verify" request option',
                'capath' => 'the "verify" request option',
                'crypto_method' => 'the "crypto_method" request option',
                'local_cert' => 'the "cert" request option',
                'local_pk' => 'the "ssl_key" request option',
                'max_proto_version' => 'the "crypto_method_max" request option',
                'min_proto_version' => 'the "crypto_method" request option',
                'passphrase' => 'the "cert" or "ssl_key" request option',
                'peer_name' => 'the request URI or the "proxy" request option',
                'verify_peer' => 'the "verify" request option',
                'verify_peer_name' => 'the "verify" request option',
            ],
            'stream' => [
                'error_handler' => 'Guzzle stream error handling',
                'error_mode' => 'Guzzle stream error handling',
                'error_store' => 'Guzzle stream error handling',
            ],
        ];
    }

    /**
     * @param mixed $value as passed via Request transfer options.
     *
     * @return array{0: string, 1: string|null}
     */
    private static function normalizeTlsFileOption(
        string $option,
        #[\SensitiveParameter]
        mixed $value
    ): array {
        $passphrase = null;

        if (\is_array($value)) {
            if (!isset($value[0]) || !\is_string($value[0])) {
                throw new InvalidArgumentException(\sprintf('Invalid %s request option', $option));
            }
            if (isset($value[1])) {
                if (!\is_string($value[1])) {
                    throw new InvalidArgumentException(\sprintf('Invalid %s request option', $option));
                }
                $passphrase = $value[1];
            }
            $value = $value[0];
        }

        if (!\is_string($value)) {
            throw new InvalidArgumentException(\sprintf('Invalid %s request option', $option));
        }

        return [$value, $passphrase];
    }

    private static function setTlsPassphrase(
        #[\SensitiveParameter]
        array &$options,
        #[\SensitiveParameter]
        ?string $passphrase,
        string $option
    ): void {
        if ($passphrase === null) {
            return;
        }

        if (isset($options['ssl']['passphrase']) && $options['ssl']['passphrase'] !== $passphrase) {
            throw new InvalidArgumentException(\sprintf('Cannot use different passphrases for cert and ssl_key with the stream handler; %s conflicts with an existing TLS passphrase.', $option));
        }

        $options['ssl']['passphrase'] = $passphrase;
    }

    /**
     * @param mixed $value as passed via Request transfer options.
     */
    private static function assertStreamTlsType(string $option, mixed $value): void
    {
        if (!\is_string($value) || $value === '') {
            throw new InvalidArgumentException(\sprintf('%s must be a non-empty string', $option));
        }

        if (Psr7\Utils::asciiToUpper($value) !== 'PEM') {
            throw new InvalidArgumentException(\sprintf('The stream handler only supports "PEM" for the %s request option.', $option));
        }
    }

    /**
     * @param mixed $value as passed via Request transfer options.
     */
    private function applyProxy(
        #[\SensitiveParameter]
        RequestInterface $request,
        #[\SensitiveParameter]
        array &$context,
        #[\SensitiveParameter]
        mixed $value
    ): void {
        $proxy = ProxyEnv::resolveProxySelection($request->getUri(), $value);
        $proxyUri = $proxy->getProxy();
        if ($proxyUri === null) {
            return;
        }

        // Validate the whole proxy authority up front (ProxyOptions leans on
        // Psr7\Rfc3986), so a malformed proxy fails the same way on every
        // handler. PHP's HTTP stream wrapper can only carry HTTP over a
        // TCP-family socket, so reject any scheme it can never execute instead
        // of letting PHP fail with a misleading "unable to find the socket
        // transport" error. The supported set is a scheme-less value, http, or
        // a TCP-family transport (tcp://, ssl://, tls://, tlsv1.*) the build has.
        $scheme = ProxyOptions::proxyScheme($proxyUri);

        if ($scheme === 'https') {
            throw new InvalidArgumentException('HTTPS proxies are not supported by the stream handler.');
        }

        if (\in_array($scheme, ['socks4', 'socks4a', 'socks5', 'socks5h'], true)) {
            throw new InvalidArgumentException('SOCKS proxies are not supported by the stream handler.');
        }

        // Only http or a TCP-family raw transport (tcp, ssl, tls, tlsv1.*) can
        // carry HTTP through the stream wrapper; udp/unix/udg/ftp/ws and typos
        // cannot on any build, so reject them as a caller error rather than
        // install an unusable proxy.
        if ($scheme !== 'http' && !self::isRawTransportName($scheme)) {
            throw new InvalidArgumentException(\sprintf('The "%s" proxy scheme is not supported by the stream handler.', Psr7\DiagnosticValue::escape($scheme)));
        }

        // PHP reads the credentials of a raw transport as its host and port.
        if ($scheme !== 'http' && \strpos($proxyUri, '@') !== false) {
            throw new InvalidArgumentException(\sprintf('The "%s" proxy transport does not support credentials in the proxy URL.', Psr7\DiagnosticValue::escape($scheme)));
        }

        // A recognized SSL/TLS transport may still be absent from this build
        // (tls:// without OpenSSL, tlsv1.3:// on OpenSSL < 1.1.1); that is
        // build-specific, so it is a RequestException, distinct from the caller
        // error above. http maps to tcp and tcp is always registered, so only
        // the SSL/TLS family reaches the stream_get_transports() lookup.
        if (!\in_array($scheme, ['http', 'tcp'], true) && !\in_array($scheme, \stream_get_transports(), true)) {
            throw new RequestException(\sprintf('The "%s" proxy transport is not available in this PHP build.', Psr7\DiagnosticValue::escape($scheme)), $request);
        }

        // PHP cannot tunnel through a TLS proxy.
        if ('https' === $request->getUri()->getScheme() && !\in_array($scheme, ['http', 'tcp'], true)) {
            throw new RequestException(\sprintf('HTTPS requests through the "%s" proxy transport are not supported by the stream handler.', Psr7\DiagnosticValue::escape($scheme)), $request);
        }

        $parsed = $this->parseProxy($proxyUri, $scheme);

        // PHP streams do not expose separate proxy and origin header lists;
        // the wrapper's CONNECT handling copies one textual match out of a
        // generic user-header buffer and forwards the rest to the tunneled
        // origin, so arbitrary first-class Proxy-Authorization values cannot
        // be routed safely. Fail closed before any stream is created.
        if ($request->hasHeader('Proxy-Authorization')) {
            throw new InvalidArgumentException('Proxy-Authorization request headers are not supported through the stream handler; configure credentials in the proxy URI or use a cURL handler.');
        }

        $context['http']['proxy'] = $parsed['proxy'];
        // The target of an "https" request goes to the origin, not to the proxy.
        $context['http']['request_fulluri'] = 'http' === $request->getUri()->getScheme();

        if ($parsed['auth']) {
            if (!isset($context['http']['header'])) {
                $context['http']['header'] = '';
            }
            // PHP only strips this line from a tunneled request if it is first.
            $context['http']['header'] = "Proxy-Authorization: {$parsed['auth']}\r\n".$context['http']['header'];
        }
    }

    /**
     * PHP has one TLS configuration for a request, which an "http" request uses
     * for the connection to a TLS proxy.
     */
    private function applyProxyTls(
        #[\SensitiveParameter]
        RequestInterface $request,
        #[\SensitiveParameter]
        array &$context,
        #[\SensitiveParameter]
        array $options
    ): void {
        $proxyTls = ProxyTls::normalize($options['proxy_tls'] ?? []);

        $proxy = $context['http']['proxy'] ?? null;
        if (
            'https' === $request->getUri()->getScheme()
            || !\is_string($proxy)
            || ProxyOptions::proxyScheme($proxy) === 'tcp'
        ) {
            return;
        }

        // The other TLS request options are meant for the origin.
        $context['ssl'] = [];
        $this->applyVerifyOption($context, $proxyTls['verify'] ?? true);

        // A transport such as tlsv1.1:// names its own version.
        if (!\str_starts_with($proxy, 'tlsv')) {
            $context['ssl']['min_proto_version'] = \STREAM_CRYPTO_PROTO_TLSv1_2;
        }
    }

    /**
     * Whether the scheme is a TCP-family transport name that can carry HTTP
     * for a proxy (tcp, ssl, tls, tlsv1.*), regardless of build support.
     */
    private static function isRawTransportName(string $scheme): bool
    {
        return \in_array($scheme, ['tcp', 'ssl', 'tls'], true)
            || \preg_match('/^tlsv\d+(?:\.\d+)?$/D', $scheme) === 1;
    }

    /**
     * Parses the given proxy URL to make it compatible with the format PHP's
     * stream context expects.
     */
    private function parseProxy(
        #[\SensitiveParameter]
        string $url,
        string $scheme
    ): array {
        // applyProxy() has already validated the scheme, so only an http
        // proxy needs translating to the tcp:// form the wrapper expects; a
        // port-less proxy defaults to 1080 to match libcurl's HTTP default.
        if ($scheme !== 'http') {
            // PHP looks a transport up by its lower-case name.
            return [
                'proxy' => $scheme.\substr($url, \strlen($scheme)),
                'auth' => null,
            ];
        }

        $parsed = \parse_url(\strpos($url, '://') === false ? 'http://'.$url : $url);
        if (\is_array($parsed) && isset($parsed['host'])) {
            $port = $parsed['port'] ?? 1080;
            // Each part is percent-decoded on its own, to match libcurl.
            $user = \rawurldecode($parsed['user'] ?? '');
            $pass = \rawurldecode($parsed['pass'] ?? '');
            $auth = ($user !== '' || $pass !== '') ? 'Basic '.\base64_encode("{$user}:{$pass}") : null;

            return [
                'proxy' => "tcp://{$parsed['host']}:{$port}",
                'auth' => $auth,
            ];
        }

        // parse_url() refuses a port of more than five characters.
        throw new InvalidArgumentException('Invalid proxy URL.');
    }

    /**
     * @param mixed $value as passed via Request transfer options.
     */
    private function applyCryptoMethodOption(
        #[\SensitiveParameter]
        RequestInterface $request,
        #[\SensitiveParameter]
        array &$context,
        mixed $value
    ): void {
        // PHP lowers a TLS 1.3 minimum to TLS 1.2 when built without TLS 1.3.
        if (
            $value === \STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT
            && 'https' === $request->getUri()->getScheme()
            && !TlsVersion::streamSupportsTls13()
        ) {
            throw new RequestException('Invalid crypto_method request option: TLS 1.3 not supported by your version of PHP', $request);
        }

        $context['ssl']['min_proto_version'] = TlsVersion::streamProtocolVersion('crypto_method', $value);
    }

    /**
     * @param mixed $value as passed via Request transfer options.
     */
    private function applyCryptoMethodMaxOption(
        #[\SensitiveParameter]
        array &$context,
        mixed $value
    ): void {
        $context['ssl']['max_proto_version'] = TlsVersion::streamProtocolVersion('crypto_method_max', $value);
    }

    /**
     * PHP cannot restrict the groups of a TLS handshake, and ignores stream
     * context options it does not know.
     */
    private static function rejectCryptoGroups(
        #[\SensitiveParameter]
        RequestInterface $request,
        #[\SensitiveParameter]
        array $options
    ): void {
        if (!isset($options['crypto_groups'])) {
            return;
        }

        TlsGroups::normalize($options['crypto_groups']);
        TlsGroups::assertRange($options['crypto_method_max'] ?? null);

        if ('https' === $request->getUri()->getScheme()) {
            throw new RequestException('Invalid crypto_groups request option: TLS groups not supported by the stream handler', $request);
        }
    }

    private static function assertTlsVersionRangeForOptions(
        #[\SensitiveParameter]
        RequestInterface $request,
        #[\SensitiveParameter]
        array $options
    ): void {
        if (!isset($options['crypto_method_max'])) {
            return;
        }

        $cryptoMethod = $options['crypto_method'] ?? null;
        if ($cryptoMethod === null && 'https' === $request->getUri()->getScheme()) {
            $cryptoMethod = \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
        }

        TlsVersion::assertRange($cryptoMethod, $options['crypto_method_max']);
    }

    /**
     * @param mixed $value as passed via Request transfer options.
     */
    private function applyVerifyOption(
        #[\SensitiveParameter]
        array &$context,
        mixed $value
    ): void {
        if ($value === false) {
            $context['ssl']['verify_peer'] = false;
            $context['ssl']['verify_peer_name'] = false;

            return;
        }

        if (\is_string($value)) {
            if (\is_dir($value)) {
                $context['ssl']['capath'] = $value;
            } else {
                $context['ssl']['cafile'] = $value;
                // Otherwise PHP also trusts the directory in openssl.capath.
                $context['ssl']['capath'] = \PATH_SEPARATOR;
            }
            if (!\file_exists($value)) {
                throw new InvalidArgumentException(\sprintf('SSL CA bundle not found: %s', Psr7\DiagnosticValue::escape(Psr7\UriRedactor::redactUserInfoInFilename($value, $value))));
            }
        } elseif ($value !== true) {
            throw new InvalidArgumentException('Invalid verify request option');
        }

        $context['ssl']['verify_peer'] = true;
        $context['ssl']['verify_peer_name'] = true;
        $context['ssl']['allow_self_signed'] = false;
    }

    /**
     * @param mixed $value as passed via Request transfer options.
     */
    private function applyCertOption(
        #[\SensitiveParameter]
        array &$context,
        #[\SensitiveParameter]
        mixed $value
    ): void {
        [$value, $passphrase] = self::normalizeTlsFileOption('cert', $value);

        if (!\file_exists($value)) {
            throw new InvalidArgumentException(\sprintf('SSL certificate not found: %s', Psr7\DiagnosticValue::escape($value)));
        }

        self::setTlsPassphrase($context, $passphrase, 'cert');
        $context['ssl']['local_cert'] = $value;
    }

    /**
     * @param mixed $value as passed via Request transfer options.
     */
    private function applyCertTypeOption(mixed $value): void
    {
        self::assertStreamTlsType('cert_type', $value);
    }

    /**
     * @param mixed $value as passed via Request transfer options.
     */
    private function applySslKeyOption(
        #[\SensitiveParameter]
        array &$context,
        #[\SensitiveParameter]
        mixed $value
    ): void {
        [$value, $passphrase] = self::normalizeTlsFileOption('ssl_key', $value);

        if (!\file_exists($value)) {
            throw new InvalidArgumentException(\sprintf('SSL private key not found: %s', Psr7\DiagnosticValue::escape($value)));
        }

        self::setTlsPassphrase($context, $passphrase, 'ssl_key');
        $context['ssl']['local_pk'] = $value;
    }

    /**
     * @param mixed $value as passed via Request transfer options.
     */
    private function applySslKeyTypeOption(mixed $value): void
    {
        self::assertStreamTlsType('ssl_key_type', $value);
    }

    /**
     * @param mixed $value as passed via Request transfer options.
     */
    private function applyProgressOption(mixed $value, array &$params, bool &$wrapProgressFailures): void
    {
        if (!\is_callable($value)) {
            throw new InvalidArgumentException('progress client option must be callable');
        }

        self::addNotification(
            $params,
            static function ($code, $a, $b, $c, $transferred, $total) use ($value, &$wrapProgressFailures): void {
                if ($code == \STREAM_NOTIFY_PROGRESS) {
                    $total = TransferByteCounter::progressValueToInt($total);
                    $transferred = TransferByteCounter::progressValueToInt($transferred);

                    try {
                        // The upload progress cannot be determined. Use 0 for cURL compatibility:
                        // https://curl.se/libcurl/c/CURLOPT_PROGRESSFUNCTION.html
                        $value($total, $transferred, 0, 0);
                    } catch (\Exception $e) {
                        throw $wrapProgressFailures ? new ProgressCallbackException($e) : $e;
                    }
                }
            }
        );
    }

    /**
     * @param mixed $value as passed via Request transfer options.
     */
    private function applyDebugOption(
        #[\SensitiveParameter]
        RequestInterface $request,
        mixed $value,
        array &$params
    ): void {
        if (!$value) {
            return;
        }

        static $map = [
            \STREAM_NOTIFY_CONNECT => 'CONNECT',
            \STREAM_NOTIFY_AUTH_REQUIRED => 'AUTH_REQUIRED',
            \STREAM_NOTIFY_AUTH_RESULT => 'AUTH_RESULT',
            \STREAM_NOTIFY_MIME_TYPE_IS => 'MIME_TYPE_IS',
            \STREAM_NOTIFY_FILE_SIZE_IS => 'FILE_SIZE_IS',
            \STREAM_NOTIFY_REDIRECTED => 'REDIRECTED',
            \STREAM_NOTIFY_PROGRESS => 'PROGRESS',
            \STREAM_NOTIFY_FAILURE => 'FAILURE',
            \STREAM_NOTIFY_COMPLETED => 'COMPLETED',
            \STREAM_NOTIFY_RESOLVE => 'RESOLVE',
        ];
        static $args = ['severity', 'message', 'message_code', 'bytes_transferred', 'bytes_max'];

        $value = DebugResource::from($value);
        $ident = $request->getMethod().' '.Psr7\UriRedactor::redactUserInfo($request->getUri()->withFragment(''));
        self::addNotification(
            $params,
            static function (int $code, ...$passed) use ($ident, $value, $map, $args): void {
                \fprintf($value, '<%s> [%s] ', $ident, $map[$code]);
                foreach (\array_filter($passed) as $i => $v) {
                    \fwrite($value, $args[$i].': "'.$v.'" ');
                }
                \fwrite($value, "\n");
            }
        );
    }

    private static function addNotification(array &$params, callable $notify): void
    {
        // Wrap the existing function if needed.
        if (!isset($params['notification'])) {
            $params['notification'] = $notify;
        } else {
            $params['notification'] = self::callArray([
                $params['notification'],
                $notify,
            ]);
        }
    }

    private static function callArray(array $functions): callable
    {
        return static function (...$args) use ($functions): void {
            foreach ($functions as $fn) {
                $fn(...$args);
            }
        };
    }
}
