<?php

namespace App\PhoneAuth\Exceptions;

use RuntimeException;

/**
 * Too many codes asked for: by this number recently, or from this IP address this hour.
 */
class OtpThrottledException extends RuntimeException
{
    public function __construct(public readonly int $retryAfterSeconds, string $message)
    {
        parent::__construct($message);
    }
}
