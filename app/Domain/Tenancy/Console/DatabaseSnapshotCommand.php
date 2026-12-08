<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Console;

use App\Domain\DataProtection\Services\DumpStrategies\MysqldumpStrategy;
use App\Domain\Tenancy\Support\Edition;
use Illuminate\Console\Command;

/**
 * ADR-006 §3.6 (Phase X5) — on a store's own server, the database as it is
 * right before an update (update.sh), so `rollback.sh --with-database` can
 * put it back. Not a backup: it stays on the server, next to the releases,
 * and only the last few are kept. Backups are Module 23's.
 */
final class DatabaseSnapshotCommand extends Command
{
    protected $signature = 'store:db-snapshot {file : Where to write the SQL file}';

    protected $description = 'Write the database to a file before an update (Standalone Edition)';

    public function handle(MysqldumpStrategy $dump): int
    {
        if (! Edition::isSingleStore()) {
            $this->error('Only on a store\'s own server (PLATFORM_MODE=single). The platform uses its backups.');

            return self::FAILURE;
        }
        $file = (string) $this->argument('file');
        if (! is_dir(dirname($file))) {
            mkdir(dirname($file), 0700, true);
        }

        try {
            $tmp = $dump->dump();
        } catch (\Throwable $e) {
            $this->error('The database could not be written: '.$e->getMessage());

            return self::FAILURE;
        }
        if (! @rename($tmp, $file)) {
            copy($tmp, $file);
            @unlink($tmp);
        }
        @chmod($file, 0600);
        $this->info('Database written: '.$file.' ('.number_format((int) filesize($file) / 1048576, 1).' MB)');

        return self::SUCCESS;
    }
}
