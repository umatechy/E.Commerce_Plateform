<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Bundles;

/**
 * ADR-006 §3.4 — a store bundle is always encrypted (XChaCha20-Poly1305,
 * libsodium secretstream), with a key made for that bundle alone. The key is
 * shown once to the person who exported it and is never stored with the
 * bundle, so a bundle file on its own reveals nothing (customers, payment
 * and courier credentials travel inside it).
 *
 * Changed, cut-off or wrongly keyed files fail authentication: nothing is
 * imported from them.
 */
final class BundleCipher
{
    private const MAGIC = "UTSB1\n";

    private const CHUNK = 65536;

    /** A new key, as the text shown to the team (base64url, 43 characters). */
    public static function newKey(): string
    {
        return rtrim(strtr(base64_encode(sodium_crypto_secretstream_xchacha20poly1305_keygen()), '+/', '-_'), '=');
    }

    public function encrypt(string $plainPath, string $encryptedPath, string $key): void
    {
        $in = $this->open($plainPath, 'rb');
        $out = $this->open($encryptedPath, 'wb');

        try {
            [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($this->decodeKey($key));
            fwrite($out, self::MAGIC.$header);

            do {
                $chunk = (string) fread($in, self::CHUNK);
                $final = feof($in);
                fwrite($out, sodium_crypto_secretstream_xchacha20poly1305_push(
                    $state, $chunk, '',
                    $final ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE,
                ));
            } while (! $final);
        } finally {
            fclose($in);
            fclose($out);
        }
    }

    public function decrypt(string $encryptedPath, string $plainPath, string $key): void
    {
        $in = $this->open($encryptedPath, 'rb');
        $out = $this->open($plainPath, 'wb');

        try {
            if (fread($in, strlen(self::MAGIC)) !== self::MAGIC) {
                throw new StoreBundleException('This file is not a store bundle.');
            }

            $header = (string) fread($in, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
            if (strlen($header) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES) {
                throw new StoreBundleException('The store bundle is cut off.');
            }

            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $this->decodeKey($key));
            $finished = false;

            while (! $finished) {
                $chunk = (string) fread($in, self::CHUNK + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES);
                $result = $chunk === '' ? false : sodium_crypto_secretstream_xchacha20poly1305_pull($state, $chunk);

                if ($result === false) {
                    throw new StoreBundleException('The store bundle could not be opened: the key is wrong, or the file was changed or cut off.');
                }

                [$plain, $tag] = $result;
                fwrite($out, $plain);
                $finished = $tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
            }
        } finally {
            fclose($in);
            fclose($out);
        }
    }

    private function decodeKey(string $key): string
    {
        $raw = base64_decode(strtr(trim($key), '-_', '+/'), true);

        if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES) {
            throw new StoreBundleException('The bundle key is not valid: copy it exactly as it was shown when the bundle was made.');
        }

        return $raw;
    }

    /** @return resource */
    private function open(string $path, string $mode)
    {
        return @fopen($path, $mode) ?: throw new StoreBundleException("The file {$path} could not be opened.");
    }
}
