<?php

namespace App\Orders\Exceptions;

use DomainException;

class OrderTransitionException extends DomainException
{
    public function __construct(
        string $message,
        public readonly string $errorCode = 'invalid_state',
        public readonly int $httpStatus = 409,
    ) {
        parent::__construct($message);
    }
}
