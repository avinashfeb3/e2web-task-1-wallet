<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\WalletController;
use Illuminate\Support\Facades\Route;

Route::post('/register', [AuthController::class, 'register'])->name('api.register');

Route::middleware('auth.api.basic')->prefix('wallet')->name('api.wallet.')->group(function () {
    Route::get('/', [WalletController::class, 'show'])->name('show');
    Route::post('/deposit', [WalletController::class, 'deposit'])->name('deposit');
    Route::post('/transfer', [WalletController::class, 'transfer'])->name('transfer');
    Route::get('/history', [WalletController::class, 'history'])->name('history');
});
