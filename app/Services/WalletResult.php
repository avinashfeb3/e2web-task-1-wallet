<?php

namespace App\Services;

final readonly class WalletResult
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public array $data,
        public int $statusCode = 201,
        public bool $replayed = false,
    ) {}
}
