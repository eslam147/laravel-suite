<?php

return [
    'currency' => env('SUITE_CURRENCY', 'EGP'),

    'modules' => [
        'accounting' => true,
        'education' => true,
        'schedules' => true,
        'analytics' => true,
    ],

    'accounting' => [
        'default_cash_account_code' => '1000',
        'default_receivable_account_code' => '1100',
        'default_revenue_account_code' => '4000',
        'default_expense_account_code' => '5000',
    ],
];
