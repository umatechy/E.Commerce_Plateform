<?php

declare(strict_types=1);

/*
 * ADR-006 — which edition this installation runs.
 *
 * - platform: the multi-tenant SaaS (default).
 * - single:   the Standalone Edition — one store, on Umar Techy's or the
 *             customer's own server. The store keeps the ID it had on the
 *             platform (Module 20 §50), so that ID is configured here.
 */
return [
    'mode' => env('PLATFORM_MODE', 'platform'),

    'store_id' => env('PLATFORM_STORE_ID'),

    // The release this installation runs: APP_RELEASE, else the RELEASE file a release ZIP carries
    // (deploy/standalone/build-release.sh, e.g. v1.1.0-rc.4-27-g5e9234e). Recorded in store bundles.
    // ADR-006 §3.7 (Phase X5b), a store's own server only. The Umar Techy team's
    // address that the customer lets in, when they switch support access on
    // (decision D3). Set by the team in the server's .env; nothing is assumed.
    'support_email' => env('STANDALONE_SUPPORT_EMAIL'),

    // Where the daily health report goes, only with the customer's consent
    // (decision D9): the platform's POST /api/v1/public/installation-reports.
    'report_url' => env('STANDALONE_REPORT_URL'),

    'release' => env('APP_RELEASE') ?: (is_file(base_path('RELEASE')) ? trim((string) file_get_contents(base_path('RELEASE'))) : null),
];
