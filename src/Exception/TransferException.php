<?php

declare(strict_types=1);

namespace GuzzleHttp\Exception;

use Psr\Http\Message\RequestInterface;

/**
 * Base exception for transfer failures.
 */
class TransferException extends \RuntimeException implements GuzzleException
{
    public function __construct(
        string $message,
        private RequestInterface $request,
        int $code = 0,
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * Get the request that caused the exception.
     */
    public function getRequest(): RequestInterface
    {
        return $this->request;
    }
}
