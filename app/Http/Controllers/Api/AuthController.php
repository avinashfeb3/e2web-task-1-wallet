<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\RegisterRequest;
use App\Models\User;
use App\Services\WalletService;
use App\Support\Money;
use Illuminate\Http\JsonResponse;

class AuthController extends Controller
{
    public function register(RegisterRequest $request, WalletService $walletService): JsonResponse
    {
        $validated = $request->validated();

        $user = User::query()->create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => $validated['password'],
        ]);

        $wallet = $walletService->getOrCreateWallet($user);

        return response()->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ],
            'wallet' => [
                'id' => $wallet->id,
                'balance' => Money::toMajor($wallet->balance),
                'currency' => $wallet->currency,
            ],
        ], 201);
    }
}
