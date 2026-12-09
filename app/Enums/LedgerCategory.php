<?php

namespace App\Enums;

enum LedgerCategory: string
{
    case Deposit = 'deposit';
    case TransferOut = 'transfer_out';
    case TransferIn = 'transfer_in';
    case TransferFee = 'transfer_fee';
    case FeeIncome = 'fee_income';
}
