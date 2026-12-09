<?php

namespace App\Console\Commands;

use App\Enums\EntryType;
use App\Enums\TransactionType;
use App\Models\LedgerEntry;
use App\Models\User;
use App\Models\Wallet;
use App\Services\WalletService;
use App\Support\Money;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

class WalletStressTestCommand extends Command
{
    protected $signature = 'wallet:stress-test
                            {--transfers=5000 : Total number of transfers to run in parallel}
                            {--workers=20 : Number of concurrent worker processes}
                            {--users=10 : Number of test users to create (minimum 4)}
                            {--initial-balance=10000 : Initial deposit per normal user (major units)}';

    protected $description = 'Run parallel wallet transfers and verify balances, ledger integrity, and zero deadlocks';

    public function handle(WalletService $walletService): int
    {
        $totalTransfers = max(1, (int) $this->option('transfers'));
        $workerCount = max(1, min($totalTransfers, (int) $this->option('workers')));
        $userCount = max(4, (int) $this->option('users'));
        $initialBalanceMinor = Money::toMinor((string) $this->option('initial-balance'));
        $lowBalanceMinor = Money::toMinor('50.00'); // Intentionally small to stress non-negative balance guard

        $runId = Str::lower(Str::random(8));
        $startedAt = microtime(true);

        $this->info("Starting wallet stress test [run={$runId}]");
        $this->line("Transfers: {$totalTransfers} | Workers: {$workerCount} | Users: {$userCount}");

        // Snapshot system fee wallet before the run so conservation holds even if fees are enabled.
        $feeWallet = $walletService->getOrCreateSystemFeeWallet();
        $feeBalanceBefore = (int) $feeWallet->fresh()->balance;

        // 1. Seed isolated users and initial deposits via WalletService so ledger matches from start.
        $users = [];
        $walletIds = [];
        $initialTotalMinor = 0;

        for ($i = 0; $i < $userCount; $i++) {
            $user = User::query()->create([
                'name' => "Stress User {$i} ({$runId})",
                'email' => "stress-{$runId}-{$i}@stress.local",
                'password' => 'password',
            ]);

            $depositMinor = ($i === 2) ? $lowBalanceMinor : $initialBalanceMinor;

            $walletService->deposit(
                user: $user,
                amountMinor: $depositMinor,
                idempotencyKey: "stress-init-{$runId}-{$i}",
                description: "Stress test initial deposit ({$runId})",
            );

            $wallet = $walletService->getOrCreateWallet($user);
            $users[] = $user;
            $walletIds[] = $wallet->id;
            $initialTotalMinor += $depositMinor;
        }

        $userIdsCsv = implode(',', array_map(fn (User $u) => $u->id, $users));
        $lastTransactionIdBefore = (int) LedgerEntry::query()->max('wallet_transaction_id');

        $this->line('Initial deposited total: '.Money::toMajor($initialTotalMinor));
        $this->line("Launching {$workerCount} parallel worker processes...");

        // 2. Spawn all worker processes concurrently.
        $basePerWorker = intdiv($totalTransfers, $workerCount);
        $remainder = $totalTransfers % $workerCount;
        $processes = [];

        for ($w = 0; $w < $workerCount; $w++) {
            $count = $basePerWorker + ($w < $remainder ? 1 : 0);

            $process = new Process([
                PHP_BINARY,
                base_path('artisan'),
                'wallet:stress-worker',
                "--user-ids={$userIdsCsv}",
                "--count={$count}",
                "--worker-index={$w}",
                "--run-id={$runId}",
            ], base_path());

            $process->setTimeout(600);
            $process->start();
            $processes[$w] = $process;
        }

        // 3. Wait for all workers and aggregate results.
        $totals = [
            'attempted' => 0,
            'succeeded' => 0,
            'replayed' => 0,
            'insufficient_balance' => 0,
            'deadlocks' => 0,
            'errors' => 0,
        ];
        $errorSamples = [];

        foreach ($processes as $w => $process) {
            $process->wait();

            if (! $process->isSuccessful()) {
                $totals['errors']++;
                $errorSamples[] = "Worker #{$w} exited with code {$process->getExitCode()}: ".trim($process->getErrorOutput() ?: $process->getOutput());

                continue;
            }

            $outputLines = array_filter(array_map('trim', explode("\n", trim($process->getOutput()))));
            $lastLine = end($outputLines);
            $workerStats = json_decode((string) $lastLine, true);

            if (! is_array($workerStats)) {
                $totals['errors']++;
                $errorSamples[] = "Worker #{$w} returned invalid JSON: {$lastLine}";

                continue;
            }

            foreach (array_keys($totals) as $key) {
                $totals[$key] += (int) ($workerStats[$key] ?? 0);
            }

            foreach ($workerStats['error_samples'] ?? [] as $sample) {
                if (count($errorSamples) < 10) {
                    $errorSamples[] = "Worker #{$w}: {$sample}";
                }
            }
        }

        $elapsed = round(microtime(true) - $startedAt, 2);
        $throughput = $elapsed > 0 ? round($totals['attempted'] / $elapsed, 1) : 0;

        // 4. Financial integrity audit.
        $stressWallets = Wallet::query()->whereIn('id', $walletIds)->get();
        $actualUsersTotalMinor = (int) $stressWallets->sum('balance');
        $feeBalanceAfter = (int) $feeWallet->fresh()->balance;
        $feeCollectedMinor = $feeBalanceAfter - $feeBalanceBefore;

        $expectedTotalMinor = $initialTotalMinor;
        $actualTotalMinor = $actualUsersTotalMinor + $feeCollectedMinor;
        $totalMatches = ($expectedTotalMinor === $actualTotalMinor);

        $negativeWalletCount = $stressWallets->filter(fn (Wallet $w) => $w->balance < 0)->count();
        $minBalanceMinor = (int) $stressWallets->min('balance');

        // Reconcile every participating wallet against its ledger entries (SUM(credit) - SUM(debit) == balance).
        $auditWalletIds = array_values(array_unique([...$walletIds, $feeWallet->id]));
        $ledgerAggregates = LedgerEntry::query()
            ->whereIn('wallet_id', $auditWalletIds)
            ->selectRaw('wallet_id')
            ->selectRaw('SUM(CASE WHEN entry_type = ? THEN amount ELSE 0 END) as total_credits', [EntryType::Credit->value])
            ->selectRaw('SUM(CASE WHEN entry_type = ? THEN amount ELSE 0 END) as total_debits', [EntryType::Debit->value])
            ->groupBy('wallet_id')
            ->get()
            ->keyBy('wallet_id');

        $ledgerMismatches = 0;
        $allAuditedWallets = Wallet::query()->whereIn('id', $auditWalletIds)->get();
        foreach ($allAuditedWallets as $wallet) {
            $agg = $ledgerAggregates->get($wallet->id);
            $netFromLedger = (int) ($agg->total_credits ?? 0) - (int) ($agg->total_debits ?? 0);
            if ($netFromLedger !== (int) $wallet->balance) {
                $ledgerMismatches++;
            }
        }

        // Verify double-entry symmetry across all transfer transactions created during this run.
        $transferTotals = LedgerEntry::query()
            ->join('wallet_transactions', 'wallet_transactions.id', '=', 'ledger_entries.wallet_transaction_id')
            ->where('wallet_transactions.id', '>', $lastTransactionIdBefore)
            ->where('wallet_transactions.type', TransactionType::Transfer->value)
            ->whereIn('ledger_entries.wallet_id', $auditWalletIds)
            ->selectRaw('SUM(CASE WHEN ledger_entries.entry_type = ? THEN ledger_entries.amount ELSE 0 END) as transfer_credits', [EntryType::Credit->value])
            ->selectRaw('SUM(CASE WHEN ledger_entries.entry_type = ? THEN ledger_entries.amount ELSE 0 END) as transfer_debits', [EntryType::Debit->value])
            ->first();

        $transferCredits = (int) ($transferTotals->transfer_credits ?? 0);
        $transferDebits = (int) ($transferTotals->transfer_debits ?? 0);
        $doubleEntryMatches = ($transferCredits === $transferDebits);

        // 5. Render summary report.
        $this->newLine();
        $this->info('=== Wallet Stress Test Report ===');
        $this->table(
            ['Metric', 'Value'],
            [
                ['Duration', "{$elapsed}s ({$throughput} transfers/sec)"],
                ['Transfers Attempted', (string) $totals['attempted']],
                ['Transfers Succeeded (New)', (string) $totals['succeeded']],
                ['Idempotent Replays', (string) $totals['replayed']],
                ['Rejected (Insufficient Balance)', (string) $totals['insufficient_balance']],
                ['Deadlocks', (string) $totals['deadlocks']],
                ['Unexpected Errors', (string) $totals['errors']],
                ['Expected Total Balance', Money::toMajor($expectedTotalMinor)],
                ['Actual Total Balance (Users + Fees)', Money::toMajor($actualTotalMinor)],
                ['Fees Collected', Money::toMajor($feeCollectedMinor)],
                ['Lowest User Wallet Balance', Money::toMajor($minBalanceMinor)],
                ['Transfer Ledger Debits vs Credits', Money::toMajor($transferDebits).' vs '.Money::toMajor($transferCredits)],
            ],
        );

        $checks = [
            'Total Balance Conservation' => $totalMatches,
            'Zero Negative Balances' => $negativeWalletCount === 0,
            'Ledger Matches Every Wallet Balance' => $ledgerMismatches === 0,
            'Double-Entry Transfer Debits == Credits' => $doubleEntryMatches,
            'Zero Deadlocks' => $totals['deadlocks'] === 0,
            'Zero Unexpected Errors' => $totals['errors'] === 0,
        ];

        foreach ($checks as $label => $passed) {
            if ($passed) {
                $this->info("[PASS] {$label}");
            } else {
                $this->error("[FAIL] {$label}");
            }
        }

        if ($errorSamples !== []) {
            $this->newLine();
            $this->error('Error samples:');
            foreach ($errorSamples as $sample) {
                $this->line(" - {$sample}");
            }
        }

        $allPassed = ! in_array(false, $checks, true);

        $this->newLine();
        if ($allPassed) {
            $this->info('RESULT: ALL CHECKS PASSED — Totals match exactly!');

            return self::SUCCESS;
        }

        $this->error('RESULT: INTEGRITY CHECK FAILED!');

        return self::FAILURE;
    }
}
