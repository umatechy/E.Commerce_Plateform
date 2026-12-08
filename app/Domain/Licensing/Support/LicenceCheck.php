<?php

declare(strict_types=1);

namespace App\Domain\Licensing\Support;

/**
 * The outcome of checking an installation's licence. `code` is for screens
 * and scripts: valid, missing, invalid, no_public_key, unknown_key,
 * bad_signature, other_store.
 */
final class LicenceCheck
{
    private function __construct(
        public readonly bool $valid,
        public readonly string $code,
        public readonly string $message,
        public readonly ?Licence $licence,
    ) {}

    public static function valid(Licence $licence): self
    {
        return new self(true, 'valid', 'The licence is valid.', $licence);
    }

    public static function missing(): self
    {
        return new self(false, 'missing', 'This installation has no licence yet. Ask the Umar Techy team for it.', null);
    }

    public static function invalid(string $message, string $code = 'invalid', ?Licence $licence = null): self
    {
        return new self(false, $code, $message, $licence);
    }

    /** @return array{valid: bool, code: string, message: string, licence: array<string, mixed>|null} */
    public function toArray(): array
    {
        return ['valid' => $this->valid, 'code' => $this->code, 'message' => $this->message, 'licence' => $this->licence?->toArray()];
    }
}
