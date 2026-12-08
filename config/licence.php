<?php

declare(strict_types=1);

/*
 * ADR-006 §3.5 (Phase X4) — the licence of a store's own installation.
 *
 * A licence is a JSON document signed with Ed25519. Umar Techy signs it on
 * the platform with the PRIVATE key (LICENCE_SIGNING_KEY, only in the
 * platform's .env: never in Git, never in a release). Every installation
 * checks it, offline, with the PUBLIC keys below, which are part of the code.
 *
 * Setting the keys up (once, by the owner, on the platform server):
 *   php artisan licence:keygen
 * prints the private key for the platform's .env and the public key line to
 * add here; commit that line and release. No key is invented here: until it
 * is added, every installation says its licence cannot be checked yet.
 *
 * More than one public key may be listed, so a key can be replaced: sign
 * with the new one, keep the old one listed until every licence is reissued.
 */
return [
    // key ID (first 16 hex characters of the public key's SHA-256) => base64 public key
    'public_keys' => [
    ],

    // Platform only: base64 of the 64-byte Ed25519 secret key.
    'signing_key' => env('LICENCE_SIGNING_KEY'),

    // Where an installation keeps its licence (php artisan licence:install <file>).
    'path' => env('LICENCE_PATH', storage_path('app/private/licence.json')),
];
