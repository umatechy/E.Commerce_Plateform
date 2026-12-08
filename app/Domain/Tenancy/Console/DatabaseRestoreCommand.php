<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Console;

use App\Domain\DataProtection\Services\DumpStrategies\MysqlClient;
use App\Domain\Tenancy\Support\Edition;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-006 §3.6 (Phase X5) — `rollback.sh --with-database`: put back the
 * database written by `store:db-snapshot` before an update. Every table is
 * dropped first, so tables a newer release made do not stay behind (the
 * next update would fail on them). Orders placed after the snapshot are
 * lost: the script says so and asks before it runs this.
 */
final class DatabaseRestoreCommand extends Command
{
    protected $signature = 'store:db-restore {file : The SQL file from store:db-snapshot} {--force : Do it (nothing is asked)}';

    protected $description = 'Put back the database from before an update (Standalone Edition)';

    public function handle(MysqlClient $mysql): int
    {
        if (! Edition::isSingleStore()) {
            $this->error('Only on a store\'s own server (PLATFORM_MODE=single).');

            return self::FAILURE;
        }
        $file = (string) $this->argument('file');
        if (! is_file($file) || ! $this->isFinishedDump($file)) {
            $this->error("No complete database file at {$file}.");

            return self::FAILURE;
        }
        if (! $this->option('force')) {
            $this->error('This replaces the whole database. Run it with --force (rollback.sh asks first).');

            return self::FAILURE;
        }

        try {
            Schema::dropAllTables();
            $mysql->import($mysql->database(), $file, 'The database could not be put back');
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("Database put back from {$file}.");

        return self::SUCCESS;
    }

    /** The file mysqldump finished writing (its last line says so). */
    private function isFinishedDump(string $file): bool
    {
        $handle = fopen($file, 'rb');
        if ($handle === false) {
            return false;
        }
        fseek($handle, -min(512, (int) filesize($file)), SEEK_END);
        $tail = (string) stream_get_contents($handle);
        fclose($handle);

        return str_contains($tail, '-- Dump completed');
    }
}
