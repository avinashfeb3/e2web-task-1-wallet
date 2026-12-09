<?php

namespace App\Http\Resources;

use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LedgerEntryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $counterpartyUser = $this->counterpartyWallet?->user;

        return [
            'id' => $this->id,
            'reference' => $this->transaction?->reference,
            'entry_type' => $this->entry_type->value,
            'category' => $this->category->value,
            'amount' => Money::toMajor($this->amount),
            'balance_after' => Money::toMajor($this->balance_after),
            'description' => $this->transaction?->description,
            'counterparty' => $counterpartyUser ? [
                'user_id' => $counterpartyUser->id,
                'name' => $counterpartyUser->name,
                'email' => $counterpartyUser->email,
            ] : null,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
