<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Sandbox currency and limits
    |--------------------------------------------------------------------------
    |
    | The pilot is TZS-only. Amounts are integer whole shillings; no fraction is
    | ever represented.
    |
    */

    'currency' => 'TZS',

    'protected_payment' => [
        'min_amount' => 1_000,
        'max_amount' => 5_000_000,
        'max_open_per_buyer' => 10,

        // Disclosed before acceptance; all values are basis points of the gross amount.
        'fee_policy' => [
            'version' => 'FEE-POLICY-v3.1',
            'platform_fee_bps' => 300,
            'partner_fee_bps' => 200,
            'tax_bps' => 100,
        ],

        // Funding window opens when both parties accept, and closes 24 hours later.
        'funding_window_hours' => 24,
        // How long the buyer has to confirm delivery after it is recorded.
        'acceptance_window_days' => 7,

        // Releases at or above this amount require a PIN when the account has one.
        'step_up_threshold' => 500_000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Identity review
    |--------------------------------------------------------------------------
    |
    | Auto-verification exists for local sandbox runs only. Production accounts
    | stay PENDING until an operations user reviews them.
    |
    */

    'kyc' => [
        'auto_verify' => (bool) env('KYC_AUTO_VERIFY', false),
    ],

];
