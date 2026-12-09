<?php

return [
    'currency' => env('WALLET_CURRENCY', 'INR'),

    /*
    |--------------------------------------------------------------------------
    | Transfer Fee Configuration
    |--------------------------------------------------------------------------
    |
    | Supported types:
    | - 'none'       : No transfer charge (default)
    | - 'flat'       : Fixed fee in minor units (e.g. 500 = 5.00)
    | - 'percentage' : Percentage of transfer amount (e.g. 1.5 = 1.5%)
    |
    */
    'transfer_fee' => [
        'type' => env('WALLET_TRANSFER_FEE_TYPE', 'none'),
        'flat_amount' => (int) env('WALLET_TRANSFER_FEE_FLAT', 0),
        'percentage' => (float) env('WALLET_TRANSFER_FEE_PERCENTAGE', 0),
    ],

    // Email of the system user whose wallet receives collected transfer fees.
    'system_fee_email' => env('WALLET_SYSTEM_FEE_EMAIL', 'fees@wallet.local'),
];
