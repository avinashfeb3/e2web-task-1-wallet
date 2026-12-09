<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('wallet_id')->constrained()->cascadeOnDelete();
            $table->foreignId('wallet_transaction_id')->constrained()->cascadeOnDelete();
            $table->string('entry_type', 10); // credit, debit
            $table->string('category', 30); // deposit, transfer_out, transfer_in, transfer_fee, fee_income
            $table->unsignedBigInteger('amount'); // always positive minor units
            $table->unsignedBigInteger('balance_after'); // wallet balance snapshot after this entry
            $table->foreignId('counterparty_wallet_id')->nullable()->constrained('wallets')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            // Supports fast paginated history queries ordered newest-first per wallet.
            $table->index(['wallet_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_entries');
    }
};
