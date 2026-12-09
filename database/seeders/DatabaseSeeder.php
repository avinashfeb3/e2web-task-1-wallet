<?php

namespace Database\Seeders;

use App\Models\User;
use App\Services\WalletService;
use App\Support\Money;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(WalletService $walletService): void
    {
        $demoUsers = [
            ['name' => 'Alice', 'email' => 'alice@example.com', 'initial' => '1000.00'],
            ['name' => 'Bob', 'email' => 'bob@example.com', 'initial' => '1000.00'],
            ['name' => 'Charlie', 'email' => 'charlie@example.com', 'initial' => '500.00'],
        ];

        foreach ($demoUsers as $data) {
            $user = User::query()->firstOrCreate(
                ['email' => $data['email']],
                [
                    'name' => $data['name'],
                    'password' => 'password',
                ],
            );

            $walletService->deposit(
                user: $user,
                amountMinor: Money::toMinor($data['initial']),
                idempotencyKey: "seed-initial-deposit-{$user->email}",
                description: 'Initial seeded balance',
            );
        }
    }
}
