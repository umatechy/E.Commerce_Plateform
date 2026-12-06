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

    // The release this installation runs (set by deploy/hostinger/build-release.sh); recorded in store bundles.
    'release' => env('APP_RELEASE'),
];
