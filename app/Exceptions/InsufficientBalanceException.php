<?php

namespace App\Exceptions;

class InsufficientBalanceException extends WalletException
{
    public function __construct(string $message = 'Insufficient wallet balance.')
    {
        parent::__construct($message, 422);
    }
}
