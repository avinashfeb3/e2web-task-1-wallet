<?php

namespace App\Console\Commands;

use App\Exceptions\InsufficientBalanceException;
use App\Models\User;
use App\Services\WalletService;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Throwable;

class WalletStressWorkerCommand extends Command
{
    protected $hidden = true;

    protected $signature = 'wallet:stress-worker
                            {--user-ids= : Comma-separated test user IDs}
                            {--count=250 : Number of transfers for this worker}
                            {--worker-index=0 : Zero-based worker index}
                            {--run-id= : Unique stress run identifier}';

    protected $description = 'Internal parallel worker used by wallet:stress-test';

    public function handle(WalletService $walletService): int
    {
        $userIds = array_values(array_filter(array_map('intval', explode(',', (string) $this->option('user-ids')))));
        $count = max(1, (int) $this->option('count'));
        $workerIndex = (int) $this->option('worker-index');
        $runId = (string) $this->option('run-id');

        $users = User::query()
            ->whereIn('id', $userIds)
            ->orderBy('id')
            ->get()
            ->values();

        $userCount = $users->count();

        $stats = [
            'attempted' => 0,
            'succeeded' => 0,
            'replayed' => 0,
            'insufficient_balance' => 0,
            'deadlocks' => 0,
            'errors' => 0,
            'error_samples' => [],
        ];

        $lastReplayable = null;

        for ($i = 0; $i < $count; $i++) {
            $stats['attempted']++;

            // Mix 4 realistic stress patterns across the 5,000 parallel transfers:
            // 1. Every 25th call replays the previous transfer with the exact same Idempotency-Key & payload.
            if ($lastReplayable !== null && $i % 25 === 0) {
                [$sender, $recipient, $amountMinor, $idempotencyKey, $description] = $lastReplayable;
                $lastReplayable = null;
            } elseif ($i % 5 === 0) {
                // 2. Opposite-direction pair (A -> B on even workers, B -> A on odd workers) to stress deadlock prevention.
                $sender = ($workerIndex % 2 === 0) ? $users[0] : $users[1];
                $recipient = ($workerIndex % 2 === 0) ? $users[1] : $users[0];
                $amountMinor = random_int(100, 1500);
                $idempotencyKey = "stress-{$runId}-w{$workerIndex}-i{$i}";
                $description = "Stress transfer #{$i}";
            } elseif ($i % 10 === 0) {
                // 3. Hammer the low-balance user (#2) concurrently to stress non-negative balance protection.
                $sender = $users[2];
                $recipient = $users[3];
                $amountMinor = 1000; // 10.00
                $idempotencyKey = "stress-{$runId}-w{$workerIndex}-i{$i}";
                $description = "Stress transfer #{$i}";
            } else {
                // 4. Random transfer between any two distinct users.
                $senderIdx = random_int(0, $userCount - 1);
                $recipientIdx = random_int(0, $userCount - 2);
                if ($recipientIdx >= $senderIdx) {
                    $recipientIdx++;
                }
                $sender = $users[$senderIdx];
                $recipient = $users[$recipientIdx];
                $amountMinor = random_int(100, 2500); // 1.00 - 25.00
                $idempotencyKey = "stress-{$runId}-w{$workerIndex}-i{$i}";
                $description = "Stress transfer #{$i}";
            }

            try {
                $result = $walletService->transfer(
                    sender: $sender,
                    recipient: $recipient,
                    amountMinor: $amountMinor,
                    idempotencyKey: $idempotencyKey,
                    description: $description,
                );

                if ($result->replayed) {
                    $stats['replayed']++;
                } else {
                    $stats['succeeded']++;
                    if (($i + 1) % 25 === 0) {
                        $lastReplayable = [$sender, $recipient, $amountMinor, $idempotencyKey, $description];
                    }
                }
            } catch (InsufficientBalanceException) {
                $stats['insufficient_balance']++;
            } catch (QueryException $e) {
                $message = $e->getMessage();
                if (str_contains($message, '1213') || str_contains(strtolower($message), 'deadlock')) {
                    $stats['deadlocks']++;
                } else {
                    $stats['errors']++;
                }

                if (count($stats['error_samples']) < 3) {
                    $stats['error_samples'][] = $message;
                }
            } catch (Throwable $e) {
                $stats['errors']++;
                if (count($stats['error_samples']) < 3) {
                    $stats['error_samples'][] = $e->getMessage();
                }
            }
        }

        $this->line((string) json_encode($stats));

        return self::SUCCESS;
    }
}
