<?php

namespace App\Support\Hge\Extraction;

/**
 * An AI request that did not give a usable answer. `httpCode` is null when no
 * response came back at all (a dropped connection or a timeout); `timedOut` is
 * a connected request that ran out of time, which is told apart from one that
 * never got through; `retryable` is false for an error no other key can fix.
 */
class AiRequestFailed extends \RuntimeException
{
    public function __construct(string $message, public readonly ?int $httpCode = null, public readonly bool $timedOut = false, public readonly bool $retryable = true)
    {
        parent::__construct($message);
    }
}
