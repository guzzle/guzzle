<?php

declare(strict_types=1);

namespace GuzzleHttp\Handler;

/**
 * Carries what a "progress" callback threw, as its previous exception, from
 * PHP's stream notification to the stream handler.
 *
 * @internal
 */
final class ProgressCallbackException extends \RuntimeException
{
    public function __construct(\Exception $thrown)
    {
        parent::__construct($thrown->getMessage(), 0, $thrown);
    }
}
