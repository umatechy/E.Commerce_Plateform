<?php

declare(strict_types=1);

namespace App\Domain\Standalone\Services;

use App\Domain\Licensing\Services\InstalledLicence;
use App\Domain\Monitoring\Services\StoreHealthService;
use App\Domain\Standalone\Models\StandaloneInstallation;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\Support\Edition;
use App\Domain\Tenancy\Support\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-006 §3.7 (Phase X5b; decision D9) — on a store's own server, the daily
 * health report to Umar Techy, ONLY when the owner agreed to it. It says how
 * the installation runs and nothing about the shop's customers:
 *
 *   release, PHP and database versions, the licence's ID and state, each
 *   health check's state (ok / warning / critical, no messages), the age of
 *   the last verified backup, waiting and failed background work, errors in
 *   the log over 24 hours, free disk space.
 *
 * No names, emails, addresses, orders or amounts. The owner sees exactly
 * this, before agreeing, in Settings → Licence & support.
 */
final class HealthReporter
{
    public const FORMAT = 1;

    public function __construct(
        private readonly StoreHealthService $health,
        private readonly InstalledLicence $licence,
        private readonly TenantContext $tenant,
    ) {}

    /** @return array<string, mixed> */
    public function build(): array
    {
        $storeId = Edition::storeId();
        $this->tenant->resolveToStore($storeId);
        $store = Store::query()->withoutGlobalScopes()->findOrFail($storeId);
        $health = $this->health->evaluate($store);
        $check = $this->licence->check();
        $lastBackup = DB::table('backups')->where('status', 'verified')->max('verified_at');

        return [
            'format' => self::FORMAT,
            'sent_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'store_id' => $storeId,
            'release' => config('edition.release'),
            'release_commit' => is_file(base_path('RELEASE_COMMIT')) ? trim((string) file_get_contents(base_path('RELEASE_COMMIT'))) : null,
            'php' => PHP_VERSION,
            'database' => $this->databaseVersion(),
            'licence_id' => $check?->licence?->licenceId,
            'licence_status' => $check?->code,
            'overall' => $health->overall->value,
            'checks' => collect($health->checks)->mapWithKeys(fn ($c) => [$c->key => $c->status->value])->all(),
            'backup_last_verified_at' => $lastBackup !== null ? Carbon::parse($lastBackup)->utc()->format('Y-m-d\TH:i:s\Z') : null,
            'backup_age_hours' => $lastBackup !== null ? (int) Carbon::parse($lastBackup)->diffInHours(now(), true) : null,
            'failed_jobs' => Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0,
            'outbox_pending' => DB::table('outbox_events')->where('status', 'pending')->count(),
            'outbox_failed' => DB::table('outbox_events')->where('status', 'failed')->count(),
            'log_errors_24h' => $this->logErrors(),
            'disk_free_bytes' => ($free = @disk_free_space(storage_path())) !== false ? (int) $free : null,
        ];
    }

    /**
     * Sends today's report, if the owner agreed and the server knows where.
     *
     * @return array{result: string, message: string} result: sent | failed | skipped
     */
    public function send(): array
    {
        $installation = StandaloneInstallation::forStore(Edition::storeId());
        if (! $installation->health_report_consent) {
            return ['result' => 'skipped', 'message' => 'The owner has not agreed to the health report.'];
        }
        $url = (string) config('edition.report_url');
        if ($url === '' || ! str_starts_with($url, 'https://')) {
            return ['result' => 'skipped', 'message' => 'No report address on this server (STANDALONE_REPORT_URL, https only).'];
        }
        $path = $this->licence->path();
        if ($this->licence->valid() === null || ! is_file($path)) {
            return $this->record($installation, 'failed', 'The licence is missing or not valid, so the report cannot say which installation it is.');
        }

        try {
            $response = Http::timeout(15)->connectTimeout(5)->acceptJson()->asJson()
                ->post($url, ['licence' => json_decode((string) file_get_contents($path), true), 'report' => $this->build()]);
        } catch (\Throwable $e) {
            return $this->record($installation, 'failed', 'Umar Techy could not be reached: '.mb_substr($e->getMessage(), 0, 180));
        }

        return $response->successful()
            ? $this->record($installation, 'sent', 'Sent.')
            : $this->record($installation, 'failed', 'Umar Techy answered '.$response->status().': '.mb_substr((string) ($response->json('message') ?? ''), 0, 180));
    }

    /** @return array{result: string, message: string} */
    private function record(StandaloneInstallation $installation, string $result, string $message): array
    {
        $installation->update(['last_report_at' => now(), 'last_report_result' => $result, 'last_report_error' => $result === 'sent' ? null : mb_substr($message, 0, 255)]);

        return ['result' => $result, 'message' => $message];
    }

    private function databaseVersion(): ?string
    {
        try {
            $version = (string) (DB::selectOne('select version() as v')->v ?? '');
        } catch (\Throwable) {
            return null;
        }

        return (str_contains(strtolower($version), 'mariadb') ? 'MariaDB ' : 'MySQL ').(preg_match('/^\d+\.\d+(\.\d+)?/', $version, $m) ? $m[0] : $version);
    }

    /** ERROR and worse lines in the last day of the log (its last 2 MB). */
    private function logErrors(): ?int
    {
        $file = storage_path('logs/laravel.log');
        if (! is_file($file)) {
            return 0;
        }
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return null;
        }
        $size = (int) filesize($file);
        fseek($handle, max(0, $size - 2 * 1024 * 1024));
        $text = (string) stream_get_contents($handle);
        fclose($handle);

        $since = now()->subDay();
        $count = 0;
        if (preg_match_all('/^\[(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2})[^\]]*\] \w+\.(ERROR|CRITICAL|ALERT|EMERGENCY):/m', $text, $matches)) {
            foreach ($matches[1] as $at) {
                if (Carbon::parse($at)->greaterThanOrEqualTo($since)) {
                    $count++;
                }
            }
        }

        return $count;
    }
}
