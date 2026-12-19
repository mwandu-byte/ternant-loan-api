<?php

/*
 * Connection to the CareSmart billing hub (subscription status, invoices,
 * suspension). Each business is one subscriber at the hub. Disabled by
 * default so local development and tests are not affected.
 *
 * The env names are the ones the hub prints when it creates an
 * application's credentials: keep them exactly.
 */
return [
    'enabled' => (bool) env('BILLING_HUB_ENABLED', false),

    // e.g. https://finance.example.com/api/v1
    'url' => rtrim((string) env('BILLING_HUB_URL', ''), '/'),
    'key' => env('BILLING_APP_KEY'),
    'secret' => env('BILLING_APP_SECRET'),

    // external_ref at the hub is "{prefix}-{business id}" (e.g. sloan-12).
    // Keep it different per deployment that shares the hub application.
    'tenant_prefix' => env('BILLING_TENANT_PREFIX', 'sloan'),

    // Only needed when the hub sells several plans for this system.
    'plan' => env('BILLING_PLAN'),

    // How long a fetched status is trusted before asking the hub again
    // (webhooks update it immediately).
    'refresh_minutes' => (int) env('BILLING_REFRESH_MINUTES', 15),

    // Max clock difference accepted on incoming webhooks (seconds).
    'signature_tolerance' => 300,
];
