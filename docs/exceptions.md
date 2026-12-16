# Exceptions

When a transfer fails, first ask whether Guzzle has a response object yet. The
answer determines which branch below to catch: `NetworkException` for
no-response network failures, `ResponseException` for failures with a response,
and `RequestException` for other request failures. Transfer-level failures after
response headers are received use `ResponseTransferException`. Use
`TransferException` or `GuzzleException` only when one catch block should handle
every Guzzle transfer failure.

```
. \RuntimeException
└── TransferException (implements GuzzleException)
    ├── HandlerClosedException
    ├── NetworkException (implements NetworkExceptionInterface)
    │   ├── ConnectException
    │   │   └── ConnectTimeoutException
    │   └── NetworkTimeoutException
    └── RequestException (implements RequestExceptionInterface)
        ├── ResponseException
        │   ├── BadResponseException
        │   │   ├── ClientException
        │   │   └── ServerException
        │   ├── ResponseTransferException
        │   │   └── ResponseTimeoutException
        │   └── TooManyRedirectsException
        └── TlsException
```

If a network problem prevents Guzzle from receiving a response, it throws
`NetworkException`. This covers transport failures while opening the connection
or moving bytes over the network. When the handler can determine a more specific
failure, Guzzle uses a more specific subtype such as `ConnectException`,
`ConnectTimeoutException`, or `NetworkTimeoutException`.

Whether a retry can help separates `ConnectException` from `TlsException`:

| Failure | Class | Retry? |
| --- | --- | --- |
| A name that does not resolve, a refused or unreachable address, a TLS handshake that is cut | `ConnectException` | It may help, or the handler cannot tell |
| A certificate, key, CA file or cipher list that the TLS library refuses, a server certificate that fails verification, a TLS handshake that either side rejects | `TlsException` | No, until the configuration or that server changes |
| A rejected TLS handshake that the handler cannot recognize, as with libcurl built on a TLS library outside the OpenSSL family, or a cipher list that the TLS library refuses in the stream handler unless PHP reports it | `ConnectException` | It may not help |

A `TlsException` about the server's certificate or handshake reports only the
server that answered; behind a load balancer whose members differ, another
attempt can reach a different server. A TLS failure after the handshake, as when
a TLS 1.3 server demands a client certificate, is a `NetworkException`.

If Guzzle has parsed response headers into a response object, later failures use
`ResponseException`. This is the only branch that exposes `getResponse()`.
Transfer failures after headers use `ResponseTransferException`, with response
timeouts as `ResponseTimeoutException`. Local response failures, such as a sink
write, failed sink rewind, or response length that cannot be represented on the
current platform, stay plain `ResponseException`. With Guzzle request methods,
middleware can also turn completed responses into exceptions: `http_errors`
turns 4xx responses into `ClientException` and 5xx responses into
`ServerException`, and redirect middleware can throw
`TooManyRedirectsException`. `Client::sendRequest()` follows PSR-18 and returns
redirect, 4xx, and 5xx responses normally instead.

The [Timeout phases](request-options.md#timeout-phases) table shows which
exception each timeout produces at each phase of a request sent by the built-in
handlers.

All `TransferException` instances expose `getRequest()`. If a non-network
request failure occurs before Guzzle has a response object, it throws
`RequestException`. This includes invalid or handler-unsupported HTTP protocol
versions, malformed response data that cannot be parsed into a PSR-7 response,
no-response transfers aborted by application code, and, as `TlsException`,
connections that TLS refuses. `RequestException` does not expose
`getResponse()`. When handling these cases separately, catch no-response
transport failures first, response-aware failures second, and other request
failures last.

```php
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Exception\ResponseTransferException;
use GuzzleHttp\Psr7\Message;

try {
    $client->request('GET', 'https://github.com/_abc_123_404');
} catch (NetworkException $e) {
    echo Message::toString($e->getRequest());
} catch (ResponseTransferException $e) {
    echo Message::toString($e->getRequest());
    echo Message::toString($e->getResponse());
} catch (ResponseException $e) {
    echo Message::toString($e->getRequest());
    echo Message::toString($e->getResponse());
} catch (RequestException $e) {
    echo Message::toString($e->getRequest());
}
```

An `\Error` from your own callback, stream, or factory is a bug and not a
request failure. The built-in handlers reject the request promise with it as it
is, so catching Guzzle exceptions does not cover it.

`HandlerClosedException` sits outside the request/response lifecycle. It is used
when a built-in handler rejects a transfer because the handler was closed
before the transfer completed. For example, pending `CurlMultiHandler`
transfers are rejected with this exception when `CurlMultiHandler::close()` is
called.

## Related

- [Quick Start](quick-start.md)
- [Request Options](request-options.md)
- [Exception guidelines (contributor reference)](contributing/exception-guidelines.md)
