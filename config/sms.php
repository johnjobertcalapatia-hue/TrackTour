<?php

/*
| SMS for one-time codes (Stage 9). The code is generated and checked by
| Laravel; the provider only delivers the text.
|
| Drivers:
|   philsms  real SMS through PhilSMS (needs an approved sender ID and credits)
|   log      local development only: writes the text to storage/logs/sms.log;
|            refuses to send when APP_ENV=production
|   array    tests: keeps messages in memory
*/

return [
    'driver' => env('SMS_DRIVER', 'log'),

    'philsms' => [
        'base_url' => env('PHILSMS_BASE_URL', 'https://app.philsms.com/api/v3'),
        // From the PhilSMS dashboard (Developers). Keep it in .env only.
        'token' => env('PHILSMS_API_TOKEN'),
        // Registered sender ID, at most 11 characters (approval takes 2–3 days).
        'sender_id' => env('PHILSMS_SENDER_ID'),
        'timeout' => (int) env('PHILSMS_TIMEOUT', 10),
    ],

    // Spending control: sends stop once this month's estimated spend would
    // pass the budget. Warnings are logged at 70% and 90%.
    'monthly_budget_php' => (float) env('SMS_MONTHLY_BUDGET_PHP', 300),
    'cost_per_sms_php' => (float) env('SMS_COST_PER_SMS_PHP', 0.35),

    // At most this many SMS (all purposes, all users) per hour, so a burst of
    // abuse cannot spend the month's budget at once (S9-1). 0 pauses SMS.
    'hourly_cap' => (int) env('SMS_HOURLY_CAP', 30),
];
