<?php

declare(strict_types=1);

namespace App\Domain\Standalone\Http\Controllers;

use App\Domain\Licensing\Services\LicenceVerifier;
use App\Domain\Standalone\Models\InstallationReport;
use App\Domain\Tenancy\Models\Store;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ADR-006 §3.7 (Phase X5b; decision D9) — on the platform: a store's own
 * server sends its health report here, once a day, only with its owner's
 * consent. It names itself with its licence (signed by Umar Techy, checked
 * here like on the installation). The licence is not a secret, so a report
 * proves little: it is shown to the team as the installation's word, never
 * acted on automatically. Only the fields below are kept, with their types.
 */
final class InstallationReportController
{
    private const MAX_BYTES = 32 * 1024;

    public function store(Request $request, LicenceVerifier $verifier): JsonResponse
    {
        if (strlen((string) $request->getContent()) > self::MAX_BYTES) {
            return response()->json(['message' => 'The report is too large.', 'code' => 'report_too_large'], 413);
        }
        $input = $request->validate([
            'licence' => ['required', 'array'],
            'report' => ['required', 'array'],
            'report.format' => ['required', 'integer', 'in:1'],
            'report.store_id' => ['required', 'integer'],
            'report.release' => ['nullable', 'string', 'max:64'],
            'report.release_commit' => ['nullable', 'string', 'max:64'],
            'report.php' => ['nullable', 'string', 'max:32'],
            'report.database' => ['nullable', 'string', 'max:64'],
            'report.licence_status' => ['nullable', 'string', 'max:32'],
            'report.overall' => ['required', 'string', 'in:ok,warning,critical'],
            'report.checks' => ['present', 'array', 'max:40'],
            'report.checks.*' => ['string', 'in:ok,warning,critical'],
            'report.backup_last_verified_at' => ['nullable', 'date'],
            'report.backup_age_hours' => ['nullable', 'integer', 'min:0'],
            'report.failed_jobs' => ['nullable', 'integer', 'min:0'],
            'report.outbox_pending' => ['nullable', 'integer', 'min:0'],
            'report.outbox_failed' => ['nullable', 'integer', 'min:0'],
            'report.log_errors_24h' => ['nullable', 'integer', 'min:0'],
            'report.disk_free_bytes' => ['nullable', 'integer', 'min:0'],
            'report.sent_at' => ['nullable', 'date'],
        ]);

        $storeId = (int) $input['report']['store_id'];
        $check = $verifier->verify((string) json_encode($input['licence']), $storeId);
        if (! $check->valid || $check->licence === null) {
            return response()->json(['message' => 'The licence does not name this installation: '.$check->message, 'code' => 'licence_'.$check->code], 422);
        }
        if (! Store::query()->withoutGlobalScopes()->whereKey($storeId)->exists()) {
            return response()->json(['message' => 'Umar Techy does not know this store.', 'code' => 'unknown_store'], 422);
        }

        $report = $input['report'];
        $checks = array_filter((array) $report['checks'], fn ($v, $k) => is_string($k) && preg_match('/^[a-z_]{1,40}$/', $k), ARRAY_FILTER_USE_BOTH);
        InstallationReport::query()->create([
            'store_id' => $storeId,
            'licence_id' => $check->licence->licenceId,
            'release' => $report['release'] ?? null,
            'overall_status' => $report['overall'],
            'payload' => [...array_intersect_key($report, array_flip([
                'format', 'release', 'release_commit', 'php', 'database', 'licence_status', 'overall', 'backup_last_verified_at',
                'backup_age_hours', 'failed_jobs', 'outbox_pending', 'outbox_failed', 'log_errors_24h', 'disk_free_bytes', 'sent_at',
            ])), 'checks' => $checks],
            'received_at' => now(),
        ]);

        return response()->json(['data' => ['received' => true]], 202);
    }
}
