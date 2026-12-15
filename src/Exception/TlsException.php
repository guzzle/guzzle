<?php

declare(strict_types=1);

namespace GuzzleHttp\Exception;

/**
 * Exception thrown when TLS refuses the connection: the local TLS configuration
 * cannot be used, the peer fails verification, or either side rejects the
 * handshake. Retrying does not help until the configuration or the server
 * changes. A handshake cut by the network is a ConnectException.
 */
class TlsException extends RequestException
{
}
