<?php

namespace App\Http\Controllers\Api;

use App\Enums\EntryType;
use App\Http\Controllers\Controller;
use App\Http\Requests\DepositRequest;
use App\Http\Requests\HistoryRequest;
use App\Http\Requests\TransferRequest;
use App\Http\Resources\LedgerEntryResource;
use App\Models\User;
use App\Services\WalletService;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class WalletController extends Controller
{
    public function show(Request $request, WalletService $walletService): JsonResponse
    {
        $wallet = $walletService->getOrCreateWallet($request->user());

        return response()->json([
            'wallet_id' => $wallet->id,
            'user_id' => $wallet->user_id,
            'balance' => Money::toMajor($wallet->balance),
            'currency' => $wallet->currency,
        ]);
    }

    public function deposit(DepositRequest $request, WalletService $walletService): JsonResponse
    {
        $validated = $request->validated();

        $result = $walletService->deposit(
            user: $request->user(),
            amountMinor: Money::toMinor($validated['amount']),
            idempotencyKey: $validated['idempotency_key'],
            description: $validated['description'] ?? null,
        );

        return response()
            ->json($result->data, $result->statusCode)
            ->header('Idempotency-Replayed', $result->replayed ? 'true' : 'false');
    }

    public function transfer(TransferRequest $request, WalletService $walletService): JsonResponse
    {
        $validated = $request->validated();
        $recipient = User::query()->findOrFail($validated['to_user_id']);

        $result = $walletService->transfer(
            sender: $request->user(),
            recipient: $recipient,
            amountMinor: Money::toMinor($validated['amount']),
            idempotencyKey: $validated['idempotency_key'],
            description: $validated['description'] ?? null,
        );

        return response()
            ->json($result->data, $result->statusCode)
            ->header('Idempotency-Replayed', $result->replayed ? 'true' : 'false');
    }

    public function history(HistoryRequest $request, WalletService $walletService): AnonymousResourceCollection
    {
        $validated = $request->validated();
        $perPage = (int) ($validated['per_page'] ?? 15);
        $entryType = isset($validated['entry_type'])
            ? EntryType::from($validated['entry_type'])
            : null;

        $entries = $walletService->history($request->user(), $perPage, $entryType);

        return LedgerEntryResource::collection($entries);
    }
}
