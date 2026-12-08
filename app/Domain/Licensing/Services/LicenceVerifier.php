<?php

declare(strict_types=1);

namespace App\Domain\Licensing\Services;

use App\Domain\Licensing\Support\Licence;
use App\Domain\Licensing\Support\LicenceCheck;

/**
 * ADR-006 §3.5 (Phase X4) — an installation checks its licence offline: the
 * signature against the public keys in the code (config/licence.php), then
 * that it is this store's. No call home.
 */
final class LicenceVerifier
{
    /**
     * @param  string  $json  the licence file's content
     * @param  int  $storeId  the store this installation serves
     */
    public function verify(string $json, int $storeId): LicenceCheck
    {
        $document = json_decode($json, true);
        if (! is_array($document) || ! is_array($document['licence'] ?? null) || ! is_string($document['signature'] ?? null) || ! is_string($document['key_id'] ?? null)) {
            return LicenceCheck::invalid('The licence file is not a licence.');
        }

        $keys = (array) config('licence.public_keys', []);
        if ($keys === []) {
            return LicenceCheck::invalid('This release has no Umar Techy licence key yet, so no licence can be checked. Ask the Umar Techy team for a release with the key.', 'no_public_key');
        }
        $public = isset($keys[$document['key_id']]) ? base64_decode((string) $keys[$document['key_id']], true) : false;
        if ($public === false || strlen($public) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return LicenceCheck::invalid('The licence was signed with a key this release does not know. Ask the Umar Techy team for a new licence or a newer release.', 'unknown_key');
        }
        $signature = base64_decode($document['signature'], true);
        if ($signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || ! sodium_crypto_sign_verify_detached($signature, Licence::canonical($document['licence']), $public)) {
            return LicenceCheck::invalid('The licence has been changed or is not from Umar Techy: its signature does not match.', 'bad_signature');
        }

        try {
            $licence = Licence::fromArray($document['licence']);
        } catch (\InvalidArgumentException $e) {
            return LicenceCheck::invalid($e->getMessage());
        }
        if ($licence->storeId !== $storeId) {
            return LicenceCheck::invalid("This licence is for store {$licence->storeId}, not this store ({$storeId}).", 'other_store', $licence);
        }

        return LicenceCheck::valid($licence);
    }
}
