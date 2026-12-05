<?php

/*
| SMS for one-time codes (Stage 9). The code is generated and checked by
| Laravel; the provider only delivers the text.
|
| Drivers:
|   iprogsms real SMS through iProgSMS (the user's choice, 2026-12-02; needs
|            an API token and credits; Smart/TNT need a custom sender name)
|   philsms  real SMS through PhilSMS (needs an approved sender ID and credits)
|   log      local development only: writes the text to storage/logs/sms.log;
|            refuses to send when APP_ENV=production
|   array    tests: keeps messages in memory
*/

return [
    'driver' => env('SMS_DRIVER', 'log'),

    'iprogsms' => [
        'base_url' => env('IPROGSMS_BASE_URL', 'https://www.iprogsms.com/api/v1'),
        // From the iProgSMS dashboard. Keep it in .env only.
        'token' => env('IPROGSMS_API_TOKEN'),
        // Optional: 0, 1 or 2 (iProgSMS's route choice; their default is 0).
        'sms_provider' => env('IPROGSMS_SMS_PROVIDER'),
        'timeout' => (int) env('IPROGSMS_TIMEOUT', 10),
    ],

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
    // iProgSMS: 1 credit = 1 SMS = ₱1.00 (2026-12-05). Used for the budget
    // and the admin's SMS page; set SMS_COST_PER_SMS_PHP only if the rate changes.
    'cost_per_sms_php' => (float) env('SMS_COST_PER_SMS_PHP', 1.00),

    // At most this many SMS (all purposes, all users) per hour, so a burst of
    // abuse cannot spend the month's budget at once (S9-1). 0 pauses SMS.
    'hourly_cap' => (int) env('SMS_HOURLY_CAP', 30),
];
