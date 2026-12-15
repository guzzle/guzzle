<?php

declare(strict_types=1);

namespace GuzzleHttp\Exception;

/**
 * Exception thrown when connection establishment fails and a retry may succeed
 * or the cause is unknown, including a TLS handshake that is cut.
 */
class ConnectException extends NetworkException
{
}
