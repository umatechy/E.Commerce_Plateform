<?php

declare(strict_types=1);

namespace App\Domain\Licensing\Console;

use App\Domain\Licensing\Services\LicenceSigner;
use App\Domain\Tenancy\Support\Edition;
use Illuminate\Console\Command;

/**
 * ADR-006 §3.5 (Phase X4) — once, by the owner, on the platform server: make
 * the licence signing key pair. The private key goes in the platform's .env
 * only (never in Git, a release or a chat); the public key line goes in
 * config/licence.php, is committed and released, so installations can check
 * licences. Nothing is written by this command.
 */
final class LicenceKeygenCommand extends Command
{
    protected $signature = 'licence:keygen {--force : Make a new pair even though LICENCE_SIGNING_KEY is set (replacing a key)}';

    protected $description = 'Make the Ed25519 key pair licences are signed with (platform, once)';

    public function handle(LicenceSigner $signer): int
    {
        if (Edition::isSingleStore()) {
            $this->error('Licences are signed on the Umar Techy platform, not on a store\'s own server.');

            return self::FAILURE;
        }
        if ($signer->configured() && ! $this->option('force')) {
            $this->error('This platform already signs licences (LICENCE_SIGNING_KEY is set). To replace the key, run with --force and keep the old public key listed until every licence is reissued.');

            return self::FAILURE;
        }

        $pair = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($pair);
        $public = sodium_crypto_sign_publickey($pair);
        $keyId = LicenceSigner::keyId($public);

        $this->line('1. In the PLATFORM\'s .env only (keep it secret, never in Git, never in a release):');
        $this->newLine();
        $this->line('   LICENCE_SIGNING_KEY='.base64_encode($secret));
        $this->newLine();
        $this->line('2. In config/licence.php, under \'public_keys\' (commit it and release):');
        $this->newLine();
        $this->line("        '{$keyId}' => '".base64_encode($public)."',");
        $this->newLine();
        $this->line('3. php artisan config:cache on the platform. Keep a copy of the private key with the platform\'s other secrets: without it no licence can be issued.');
        sodium_memzero($secret);
        sodium_memzero($pair);

        return self::SUCCESS;
    }
}
