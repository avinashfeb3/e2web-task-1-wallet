<?php

namespace App\Exceptions;

class IdempotencyConflictException extends WalletException
{
    public function __construct(
        string $message = 'Idempotency-Key was already used with different request parameters.',
    ) {
        parent::__construct($message, 409);
    }
}
