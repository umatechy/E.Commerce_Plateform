<?php

declare(strict_types=1);

namespace App\Domain\Licensing\Services;

use App\Domain\Licensing\Support\Licence;

/**
 * ADR-006 §3.5 (Phase X4) — Umar Techy signs a licence on the platform, with
 * the private key from LICENCE_SIGNING_KEY. The key never leaves the
 * platform's .env; this class never prints or logs it.
 */
final class LicenceSigner
{
    public function configured(): bool
    {
        return $this->secretKey() !== null;
    }

    /** The ID of the key licences are signed with: the first 16 hex characters of its public key's SHA-256. */
    public static function keyId(string $publicKey): string
    {
        return substr(hash('sha256', $publicKey), 0, 16);
    }

    /**
     * @return array{licence: array<string, mixed>, key_id: string, signature: string} the licence file's content
     *
     * @throws \RuntimeException when the platform has no signing key
     */
    public function sign(Licence $licence): array
    {
        $secret = $this->secretKey() ?? throw new \RuntimeException('Licences cannot be signed: LICENCE_SIGNING_KEY is not set on the platform (php artisan licence:keygen).');
        $fields = $licence->toArray();
        $signature = sodium_crypto_sign_detached(Licence::canonical($fields), $secret);

        return [
            'licence' => $fields,
            'key_id' => self::keyId(sodium_crypto_sign_publickey_from_secretkey($secret)),
            'signature' => base64_encode($signature),
        ];
    }

    private function secretKey(): ?string
    {
        $configured = (string) config('licence.signing_key');
        if ($configured === '') {
            return null;
        }
        $secret = base64_decode($configured, true);

        return $secret !== false && strlen($secret) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES ? $secret : null;
    }
}
