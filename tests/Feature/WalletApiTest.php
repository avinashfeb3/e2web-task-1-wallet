<?php

use App\Enums\EntryType;
use App\Enums\LedgerCategory;
use App\Models\LedgerEntry;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('registers a new user and creates a zero-balance wallet', function () {
    $response = $this->postJson('/api/register', [
        'name' => 'Alice',
        'email' => 'alice@example.com',
        'password' => 'secret123',
    ]);

    $response->assertCreated()
        ->assertJsonPath('user.email', 'alice@example.com')
        ->assertJsonPath('wallet.balance', '0.00');

    $this->assertDatabaseHas('wallets', [
        'user_id' => $response->json('user.id'),
        'balance' => 0,
    ]);
});

it('rejects unauthenticated requests to wallet endpoints', function (string $method, string $uri) {
    $this->json($method, $uri)->assertUnauthorized();
})->with([
    ['GET', '/api/wallet'],
    ['POST', '/api/wallet/deposit'],
    ['POST', '/api/wallet/transfer'],
    ['GET', '/api/wallet/history'],
]);

it('authenticates with HTTP Basic Auth and returns wallet summary', function () {
    $user = User::factory()->create([
        'email' => 'alice@example.com',
        'password' => 'password123',
    ]);

    $this->withBasicAuth('alice@example.com', 'password123')
        ->getJson('/api/wallet')
        ->assertOk()
        ->assertJsonPath('user_id', $user->id)
        ->assertJsonPath('balance', '0.00');
});

it('deposits funds and records a credit ledger entry', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)
        ->withHeader('Idempotency-Key', 'dep-001')
        ->postJson('/api/wallet/deposit', [
            'amount' => '250.75',
            'description' => 'Top up',
        ]);

    $response->assertCreated()
        ->assertHeader('Idempotency-Replayed', 'false')
        ->assertJsonPath('amount', '250.75')
        ->assertJsonPath('balance', '250.75');

    $wallet = Wallet::query()->where('user_id', $user->id)->firstOrFail();
    expect($wallet->balance)->toBe(25075);

    $this->assertDatabaseHas('ledger_entries', [
        'wallet_id' => $wallet->id,
        'entry_type' => EntryType::Credit->value,
        'category' => LedgerCategory::Deposit->value,
        'amount' => 25075,
        'balance_after' => 25075,
    ]);
});

it('requires the Idempotency-Key header on deposit and transfer', function () {
    $alice = User::factory()->create();
    $bob = User::factory()->create();

    $this->actingAs($alice)
        ->postJson('/api/wallet/deposit', ['amount' => '100.00'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['idempotency_key']);

    $this->actingAs($alice)
        ->postJson('/api/wallet/transfer', [
            'to_user_id' => $bob->id,
            'amount' => '10.00',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['idempotency_key']);
});

it('replays duplicate deposit retries without crediting twice and rejects mismatched payloads', function () {
    $user = User::factory()->create();

    $first = $this->actingAs($user)
        ->withHeader('Idempotency-Key', 'dep-retry-1')
        ->postJson('/api/wallet/deposit', ['amount' => '100.00']);

    $retry = $this->actingAs($user)
        ->withHeader('Idempotency-Key', 'dep-retry-1')
        ->postJson('/api/wallet/deposit', ['amount' => '100.00']);

    $conflict = $this->actingAs($user)
        ->withHeader('Idempotency-Key', 'dep-retry-1')
        ->postJson('/api/wallet/deposit', ['amount' => '200.00']);

    $first->assertCreated()->assertHeader('Idempotency-Replayed', 'false');
    $retry->assertCreated()
        ->assertHeader('Idempotency-Replayed', 'true')
        ->assertJsonPath('reference', $first->json('reference'))
        ->assertJsonPath('balance', '100.00');
    $conflict->assertConflict();

    $wallet = Wallet::query()->where('user_id', $user->id)->firstOrFail();
    expect($wallet->balance)->toBe(10000);
    expect(LedgerEntry::query()->where('wallet_id', $wallet->id)->count())->toBe(1);
});

it('transfers money with balanced debit and credit ledger entries', function () {
    $alice = User::factory()->create();
    $bob = User::factory()->create();

    $this->actingAs($alice)
        ->withHeader('Idempotency-Key', 'dep-alice-1')
        ->postJson('/api/wallet/deposit', ['amount' => '500.00'])
        ->assertCreated();

    $transfer = $this->actingAs($alice)
        ->withHeader('Idempotency-Key', 'trf-001')
        ->postJson('/api/wallet/transfer', [
            'to_user_id' => $bob->id,
            'amount' => '125.50',
            'description' => 'Dinner split',
        ]);

    $transfer->assertCreated()
        ->assertHeader('Idempotency-Replayed', 'false')
        ->assertJsonPath('amount', '125.50')
        ->assertJsonPath('fee', '0.00')
        ->assertJsonPath('balance', '374.50');

    $aliceWallet = Wallet::query()->where('user_id', $alice->id)->firstOrFail();
    $bobWallet = Wallet::query()->where('user_id', $bob->id)->firstOrFail();

    expect($aliceWallet->balance)->toBe(37450);
    expect($bobWallet->balance)->toBe(12550);

    $this->assertDatabaseHas('ledger_entries', [
        'wallet_id' => $aliceWallet->id,
        'entry_type' => EntryType::Debit->value,
        'category' => LedgerCategory::TransferOut->value,
        'amount' => 12550,
        'balance_after' => 37450,
        'counterparty_wallet_id' => $bobWallet->id,
    ]);

    $this->assertDatabaseHas('ledger_entries', [
        'wallet_id' => $bobWallet->id,
        'entry_type' => EntryType::Credit->value,
        'category' => LedgerCategory::TransferIn->value,
        'amount' => 12550,
        'balance_after' => 12550,
        'counterparty_wallet_id' => $aliceWallet->id,
    ]);
});

it('prevents negative balances and self-transfers', function () {
    $alice = User::factory()->create();
    $bob = User::factory()->create();

    $this->actingAs($alice)
        ->withHeader('Idempotency-Key', 'dep-small')
        ->postJson('/api/wallet/deposit', ['amount' => '50.00'])
        ->assertCreated();

    $this->actingAs($alice)
        ->withHeader('Idempotency-Key', 'trf-too-much')
        ->postJson('/api/wallet/transfer', [
            'to_user_id' => $bob->id,
            'amount' => '50.01',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Insufficient wallet balance.');

    $this->actingAs($alice)
        ->withHeader('Idempotency-Key', 'trf-self')
        ->postJson('/api/wallet/transfer', [
            'to_user_id' => $alice->id,
            'amount' => '10.00',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'You cannot transfer money to your own wallet.');

    expect(Wallet::query()->where('user_id', $alice->id)->firstOrFail()->balance)->toBe(5000);
});

it('replays transfer retry even when remaining balance is below the original amount', function () {
    $alice = User::factory()->create();
    $bob = User::factory()->create();

    $this->actingAs($alice)
        ->withHeader('Idempotency-Key', 'dep-100')
        ->postJson('/api/wallet/deposit', ['amount' => '100.00'])
        ->assertCreated();

    $first = $this->actingAs($alice)
        ->withHeader('Idempotency-Key', 'trf-retry-80')
        ->postJson('/api/wallet/transfer', [
            'to_user_id' => $bob->id,
            'amount' => '80.00',
        ]);

    // Alice only has 20.00 left, yet retrying the exact same key must return 201 (not 422) and not double-charge.
    $retry = $this->actingAs($alice)
        ->withHeader('Idempotency-Key', 'trf-retry-80')
        ->postJson('/api/wallet/transfer', [
            'to_user_id' => $bob->id,
            'amount' => '80.00',
        ]);

    $first->assertCreated()->assertHeader('Idempotency-Replayed', 'false');
    $retry->assertCreated()
        ->assertHeader('Idempotency-Replayed', 'true')
        ->assertJsonPath('reference', $first->json('reference'))
        ->assertJsonPath('balance', '20.00');

    expect(Wallet::query()->where('user_id', $alice->id)->firstOrFail()->balance)->toBe(2000);
    expect(Wallet::query()->where('user_id', $bob->id)->firstOrFail()->balance)->toBe(8000);
});

it('applies configurable transfer fees and credits the system fee wallet with balanced ledger entries', function () {
    config()->set('wallet.transfer_fee.type', 'percentage');
    config()->set('wallet.transfer_fee.percentage', 2.0);

    $alice = User::factory()->create();
    $bob = User::factory()->create();

    $this->actingAs($alice)
        ->withHeader('Idempotency-Key', 'dep-fee-test')
        ->postJson('/api/wallet/deposit', ['amount' => '200.00'])
        ->assertCreated();

    $response = $this->actingAs($alice)
        ->withHeader('Idempotency-Key', 'trf-fee-1')
        ->postJson('/api/wallet/transfer', [
            'to_user_id' => $bob->id,
            'amount' => '100.00',
        ]);

    $response->assertCreated()
        ->assertJsonPath('amount', '100.00')
        ->assertJsonPath('fee', '2.00')
        ->assertJsonPath('total_debited', '102.00')
        ->assertJsonPath('balance', '98.00');

    $aliceWallet = Wallet::query()->where('user_id', $alice->id)->firstOrFail();
    $bobWallet = Wallet::query()->where('user_id', $bob->id)->firstOrFail();
    $feeWallet = Wallet::query()->where('is_system', true)->firstOrFail();

    expect($aliceWallet->balance)->toBe(9800);
    expect($bobWallet->balance)->toBe(10000);
    expect($feeWallet->balance)->toBe(200);
    // Total money conserved: 98.00 + 100.00 + 2.00 == 200.00
    expect($aliceWallet->balance + $bobWallet->balance + $feeWallet->balance)->toBe(20000);
});

it('returns paginated ledger history in newest-first order with optional entry_type filter', function () {
    $alice = User::factory()->create(['name' => 'Alice']);
    $bob = User::factory()->create(['name' => 'Bob']);

    $this->actingAs($alice)
        ->withHeader('Idempotency-Key', 'h-dep-1')
        ->postJson('/api/wallet/deposit', ['amount' => '300.00'])
        ->assertCreated();

    $this->actingAs($alice)
        ->withHeader('Idempotency-Key', 'h-trf-1')
        ->postJson('/api/wallet/transfer', ['to_user_id' => $bob->id, 'amount' => '40.00'])
        ->assertCreated();

    $this->actingAs($alice)
        ->withHeader('Idempotency-Key', 'h-trf-2')
        ->postJson('/api/wallet/transfer', ['to_user_id' => $bob->id, 'amount' => '60.00'])
        ->assertCreated();

    $page1 = $this->actingAs($alice)
        ->getJson('/api/wallet/history?per_page=2');

    $page1->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.total', 3)
        ->assertJsonPath('meta.per_page', 2)
        ->assertJsonPath('data.0.amount', '60.00')
        ->assertJsonPath('data.0.entry_type', 'debit')
        ->assertJsonPath('data.0.counterparty.name', 'Bob')
        ->assertJsonPath('data.1.amount', '40.00');

    $debitsOnly = $this->actingAs($alice)
        ->getJson('/api/wallet/history?entry_type=debit');

    $debitsOnly->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.total', 2);
});
