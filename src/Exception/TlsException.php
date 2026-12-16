<?php

declare(strict_types=1);

namespace GuzzleHttp\Exception;

/**
 * Exception thrown when TLS refuses the connection, so that a retry does not
 * help until the configuration or the server changes.
 */
class TlsException extends RequestException
{
}
