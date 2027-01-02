<?php

return [

    'auth' => getenv('AUTH_SERVICE'),
    'auth-secret' => getenv('AUTH_SERVICE_SECRET'),
    'car' => getenv('CAR_SERVICE'),
    'car-secret' => getenv('CAR_SERVICE_SECRET'),
    'loan' => getenv('LOAN_SERVICE'),
    'loan-secret' => getenv('LOAN_SERVICE_SECRET'),
    'store' => getenv('STORE_SERVICE'),
    'store-secret' => getenv('STORE_SERVICE_SECRET'),
    'messaging' => getenv('MESSAGING_SERVICE'),
    'messaging-secret' => getenv('MESSAGING_SERVICE_SECRET'),
    'upload' => getenv('UPLOAD_SERVICE'),
    'upload-secret' => getenv('UPLOAD_SERVICE_SECRET'),
    'transaction' => getenv('TRANSACTION_SERVICE'),
    'transaction-secret' => getenv('TRANSACTION_SERVICE_SECRET'),
    'vendor' => getenv('VENDOR_SERVICE'),
    'vendor-secret' => getenv('VENDOR_SERVICE_SECRET'),
    'service_name' => getenv('SERVICE_NAME'),
    'slack_webhook' => getenv('SLACK_WEBHOOK'),
    // Errors to #dev-error-alerts (S20-5275). Never active in production, testing or local.
    'error_alerts' => [
        'enabled' => env('SLACK_ERROR_ALERTS_ENABLED', true),
        'window' => 3600,    // seconds between two posts of the same error
        'per_minute' => 10,  // most posts a service makes in one minute
    ],
    'external_api_key' => getenv('EXTERNAL_API_KEY'),
];
