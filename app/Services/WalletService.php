<?php

namespace App\Services;

use App\Enums\EntryType;
use App\Enums\LedgerCategory;
use App\Enums\TransactionType;
use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\InsufficientBalanceException;
use App\Exceptions\WalletException;
use App\Models\IdempotencyKey;
use App\Models\LedgerEntry;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Support\Money;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class WalletService
{
    public function getOrCreateWallet(User $user): Wallet
    {
        try {
            return Wallet::query()->firstOrCreate(
                ['user_id' => $user->id],
                [
                    'balance' => 0,
                    'currency' => config('wallet.currency', 'INR'),
                    'is_system' => false,
                ],
            );
        } catch (UniqueConstraintViolationException) {
            return Wallet::query()->where('user_id', $user->id)->firstOrFail();
        }
    }

    public function getOrCreateSystemFeeWallet(): Wallet
    {
        $email = (string) config('wallet.system_fee_email', 'fees@wallet.local');

        try {
            $systemUser = User::query()->firstOrCreate(
                ['email' => $email],
                [
                    'name' => 'System Fee Account',
                    'password' => Hash::make(Str::random(32)),
                ],
            );
        } catch (UniqueConstraintViolationException) {
            $systemUser = User::query()->where('email', $email)->firstOrFail();
        }

        try {
            return Wallet::query()->firstOrCreate(
                ['user_id' => $systemUser->id],
                [
                    'balance' => 0,
                    'currency' => config('wallet.currency', 'INR'),
                    'is_system' => true,
                ],
            );
        } catch (UniqueConstraintViolationException) {
            return Wallet::query()->where('user_id', $systemUser->id)->firstOrFail();
        }
    }

    /**
     * Transfer charge calculation is kept in one isolated method so fee rules
     * (flat, percentage, tiered, capped, etc.) can be changed in seconds.
     */
    public function calculateTransferFee(int $amountMinor): int
    {
        $type = (string) config('wallet.transfer_fee.type', 'none');

        return match ($type) {
            'flat' => max(0, (int) config('wallet.transfer_fee.flat_amount', 0)),
            'percentage' => max(
                0,
                (int) round($amountMinor * ((float) config('wallet.transfer_fee.percentage', 0) / 100)),
            ),
            default => 0,
        };
    }

    public function deposit(
        User $user,
        int $amountMinor,
        string $idempotencyKey,
        ?string $description = null,
    ): WalletResult {
        if ($amountMinor <= 0) {
            throw new WalletException('Deposit amount must be greater than zero.');
        }

        $wallet = $this->getOrCreateWallet($user);
        $requestHash = $this->hashRequest([
            'amount' => $amountMinor,
            'description' => $description,
        ]);

        try {
            return DB::transaction(function () use ($user, $wallet, $amountMinor, $idempotencyKey, $description, $requestHash): WalletResult {
                // 1. Lock the wallet row so concurrent updates serialize cleanly.
                $lockedWallet = Wallet::query()
                    ->whereKey($wallet->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                // 2. Check idempotency key after acquiring the wallet lock.
                //    A plain read here avoids InnoDB gap locks on idempotency_keys while still
                //    seeing any committed retry (snapshot starts after the wallet lock is granted).
                $existing = $this->findIdempotencyKey($user->id, 'deposit', $idempotencyKey);
                if ($existing !== null) {
                    return $this->replayIdempotencyKey($existing, $requestHash);
                }

                // 3. Update wallet balance.
                $lockedWallet->balance += $amountMinor;
                $lockedWallet->save();

                // 4. Create transaction & immutable credit ledger entry.
                $transaction = WalletTransaction::query()->create([
                    'reference' => (string) Str::uuid(),
                    'type' => TransactionType::Deposit,
                    'amount' => $amountMinor,
                    'fee' => 0,
                    'description' => $description ?? 'Wallet deposit',
                ]);

                LedgerEntry::query()->create([
                    'wallet_id' => $lockedWallet->id,
                    'wallet_transaction_id' => $transaction->id,
                    'entry_type' => EntryType::Credit,
                    'category' => LedgerCategory::Deposit,
                    'amount' => $amountMinor,
                    'balance_after' => $lockedWallet->balance,
                ]);

                $responseBody = [
                    'reference' => $transaction->reference,
                    'type' => $transaction->type->value,
                    'amount' => Money::toMajor($amountMinor),
                    'balance' => Money::toMajor($lockedWallet->balance),
                    'currency' => $lockedWallet->currency,
                    'description' => $transaction->description,
                    'created_at' => $transaction->created_at?->toIso8601String(),
                ];

                // 5. Persist idempotency record atomically with the balance update.
                IdempotencyKey::query()->create([
                    'user_id' => $user->id,
                    'endpoint' => 'deposit',
                    'key' => $idempotencyKey,
                    'request_hash' => $requestHash,
                    'response_status' => 201,
                    'response_body' => $responseBody,
                ]);

                return new WalletResult($responseBody, 201, replayed: false);
            }, attempts: 5);
        } catch (UniqueConstraintViolationException) {
            // Two identical retries raced concurrently; replay the committed response.
            $existing = $this->findIdempotencyKey($user->id, 'deposit', $idempotencyKey);
            if ($existing !== null) {
                return $this->replayIdempotencyKey($existing, $requestHash);
            }

            throw new WalletException('Could not process deposit due to a concurrent conflict.', 409);
        }
    }

    public function transfer(
        User $sender,
        User $recipient,
        int $amountMinor,
        string $idempotencyKey,
        ?string $description = null,
    ): WalletResult {
        if ($amountMinor <= 0) {
            throw new WalletException('Transfer amount must be greater than zero.');
        }

        if ($sender->id === $recipient->id) {
            throw new WalletException('You cannot transfer money to your own wallet.');
        }

        $feeMinor = $this->calculateTransferFee($amountMinor);

        // Ensure all participating wallets exist before starting the locked transaction.
        $senderWallet = $this->getOrCreateWallet($sender);
        $recipientWallet = $this->getOrCreateWallet($recipient);
        $feeWallet = $feeMinor > 0 ? $this->getOrCreateSystemFeeWallet() : null;

        $requestHash = $this->hashRequest([
            'to_user_id' => $recipient->id,
            'amount' => $amountMinor,
            'description' => $description,
        ]);

        try {
            return DB::transaction(function () use (
                $sender,
                $recipient,
                $senderWallet,
                $recipientWallet,
                $feeWallet,
                $amountMinor,
                $feeMinor,
                $idempotencyKey,
                $description,
                $requestHash,
            ): WalletResult {
                // 1. DEADLOCK PREVENTION: Always lock all involved wallets in ascending ID order.
                //    When A->B and B->A run at the same time, both acquire min(A,B) first, then max(A,B).
                $walletIds = [$senderWallet->id, $recipientWallet->id];
                if ($feeWallet !== null) {
                    $walletIds[] = $feeWallet->id;
                }
                $walletIds = array_values(array_unique($walletIds));
                sort($walletIds);

                $lockedWallets = Wallet::query()
                    ->whereIn('id', $walletIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                    
                $lockedSender = $lockedWallets->get($senderWallet->id);
                $lockedRecipient = $lockedWallets->get($recipientWallet->id);
                $lockedFeeWallet = $feeWallet !== null ? $lockedWallets->get($feeWallet->id) : null;

                // 2. IDEMPOTENCY CHECK: Check BEFORE balance check so retries after a successful
                //    deduction replay the original success response instead of failing.
                $existing = $this->findIdempotencyKey($sender->id, 'transfer', $idempotencyKey);
                if ($existing !== null) {
                    return $this->replayIdempotencyKey($existing, $requestHash);
                }

                // 3. NO NEGATIVE BALANCE: Verify funds while holding the exclusive row lock.
                $totalDebit = $amountMinor + $feeMinor;
                if ($lockedSender->balance < $totalDebit) {
                    throw new InsufficientBalanceException;
                }

                // 4. Update balances on locked rows.
                $senderBalanceAfterPrincipal = $lockedSender->balance - $amountMinor;
                $lockedSender->balance = $senderBalanceAfterPrincipal - $feeMinor;
                $lockedSender->save();

                $lockedRecipient->balance += $amountMinor;
                $lockedRecipient->save();

                if ($lockedFeeWallet !== null && $feeMinor > 0) {
                    $lockedFeeWallet->balance += $feeMinor;
                    $lockedFeeWallet->save();
                }

                // 5. Create transaction header.
                $transaction = WalletTransaction::query()->create([
                    'reference' => (string) Str::uuid(),
                    'type' => TransactionType::Transfer,
                    'amount' => $amountMinor,
                    'fee' => $feeMinor,
                    'description' => $description ?? "Transfer to {$recipient->name}",
                ]);

                // 6. Write balanced double-entry ledger rows (every debit has a matching credit).
                LedgerEntry::query()->create([
                    'wallet_id' => $lockedSender->id,
                    'wallet_transaction_id' => $transaction->id,
                    'entry_type' => EntryType::Debit,
                    'category' => LedgerCategory::TransferOut,
                    'amount' => $amountMinor,
                    'balance_after' => $senderBalanceAfterPrincipal,
                    'counterparty_wallet_id' => $lockedRecipient->id,
                ]);

                LedgerEntry::query()->create([
                    'wallet_id' => $lockedRecipient->id,
                    'wallet_transaction_id' => $transaction->id,
                    'entry_type' => EntryType::Credit,
                    'category' => LedgerCategory::TransferIn,
                    'amount' => $amountMinor,
                    'balance_after' => $lockedRecipient->balance,
                    'counterparty_wallet_id' => $lockedSender->id,
                ]);

                if ($lockedFeeWallet !== null && $feeMinor > 0) {
                    LedgerEntry::query()->create([
                        'wallet_id' => $lockedSender->id,
                        'wallet_transaction_id' => $transaction->id,
                        'entry_type' => EntryType::Debit,
                        'category' => LedgerCategory::TransferFee,
                        'amount' => $feeMinor,
                        'balance_after' => $lockedSender->balance,
                        'counterparty_wallet_id' => $lockedFeeWallet->id,
                    ]);

                    LedgerEntry::query()->create([
                        'wallet_id' => $lockedFeeWallet->id,
                        'wallet_transaction_id' => $transaction->id,
                        'entry_type' => EntryType::Credit,
                        'category' => LedgerCategory::FeeIncome,
                        'amount' => $feeMinor,
                        'balance_after' => $lockedFeeWallet->balance,
                        'counterparty_wallet_id' => $lockedSender->id,
                    ]);
                }

                $responseBody = [
                    'reference' => $transaction->reference,
                    'type' => $transaction->type->value,
                    'from_user_id' => $sender->id,
                    'to_user_id' => $recipient->id,
                    'amount' => Money::toMajor($amountMinor),
                    'fee' => Money::toMajor($feeMinor),
                    'total_debited' => Money::toMajor($totalDebit),
                    'balance' => Money::toMajor($lockedSender->balance),
                    'currency' => $lockedSender->currency,
                    'description' => $transaction->description,
                    'created_at' => $transaction->created_at?->toIso8601String(),
                ];

                // 7. Save idempotency key inside the same transaction.
                IdempotencyKey::query()->create([
                    'user_id' => $sender->id,
                    'endpoint' => 'transfer',
                    'key' => $idempotencyKey,
                    'request_hash' => $requestHash,
                    'response_status' => 201,
                    'response_body' => $responseBody,
                ]);

                return new WalletResult($responseBody, 201, replayed: false);
            }, attempts: 5);
        } catch (UniqueConstraintViolationException) {
            $existing = $this->findIdempotencyKey($sender->id, 'transfer', $idempotencyKey);
            if ($existing !== null) {
                return $this->replayIdempotencyKey($existing, $requestHash);
            }

            throw new WalletException('Could not process transfer due to a concurrent conflict.', 409);
        }
    }

    public function history(User $user, int $perPage = 15, ?EntryType $entryType = null): LengthAwarePaginator
    {
        $wallet = $this->getOrCreateWallet($user);

        return LedgerEntry::query()
            ->whereBelongsTo($wallet)
            ->when($entryType !== null, fn ($query) => $query->where('entry_type', $entryType))
            ->with(['transaction', 'counterpartyWallet.user:id,name,email'])
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    private function findIdempotencyKey(int $userId, string $endpoint, string $key): ?IdempotencyKey
    {
        return IdempotencyKey::query()
            ->where('user_id', $userId)
            ->where('endpoint', $endpoint)
            ->where('key', $key)
            ->first();
    }

    private function replayIdempotencyKey(IdempotencyKey $existing, string $requestHash): WalletResult
    {
        if (! hash_equals($existing->request_hash, $requestHash)) {
            throw new IdempotencyConflictException;
        }

        return new WalletResult(
            data: $existing->response_body,
            statusCode: $existing->response_status,
            replayed: true,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function hashRequest(array $payload): string
    {
        return hash('sha256', (string) json_encode($payload));
    }
}
