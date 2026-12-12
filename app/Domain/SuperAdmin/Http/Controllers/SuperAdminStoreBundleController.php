<?php

declare(strict_types=1);

namespace App\Domain\SuperAdmin\Http\Controllers;

use App\Domain\Compliance\Services\AuditLogger;
use App\Domain\SuperAdmin\Support\PlatformRoles;
use App\Domain\Tenancy\Bundles\StoreBundleException;
use App\Domain\Tenancy\Bundles\StoreBundleExporter;
use App\Domain\Tenancy\Bundles\StoreBundleReadiness;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\Models\StoreBundleExport;
use App\Domain\Tenancy\Services\StoreLifecycleService;
use App\Domain\Tenancy\Support\StoreBundleMap;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * ADR-006 §3.4 (Phase X2) — Super Admin → a store → "Its own server": is the
 * store ready to leave the platform, make its bundle (the key is in this one
 * answer and nowhere else), download it, remove it early. Reading needs
 * "view"; making, downloading and removing need "stores"; making and
 * removing also step-up (routes/api_v1.php).
 */
final class SuperAdminStoreBundleController
{
    public function __construct(
        private readonly StoreBundleReadiness $readiness,
        private readonly StoreBundleExporter $exporter,
        private readonly AuditLogger $audit,
        private readonly StoreLifecycleService $lifecycle,
    ) {}

    public function show(Store $store): JsonResponse
    {
        $exports = StoreBundleExport::query()->where('store_id', $store->id)->with('creator:id,name')->latest('id')->limit(20)->get();

        return response()->json(['data' => [
            'readiness' => $this->readiness->check($store),
            // A running store moves only after it is closed here (Module 20 §51).
            'can_move' => ! $store->isOperational(),
            'keep_days' => StoreBundleExport::KEEP_DAYS,
            'moved_keep_days' => StoreLifecycleService::MOVED_RETENTION_DAYS,
            'exports' => $exports->map(fn (StoreBundleExport $e) => $this->present($e))->values(),
        ]]);
    }

    public function store(Request $request, Store $store): JsonResponse
    {
        $mode = $request->validate(['mode' => ['required', Rule::in([StoreBundleMap::MODE_NEW, StoreBundleMap::MODE_MOVE])]])['mode'];
        @set_time_limit(600);

        try {
            $result = $this->exporter->export($store, $mode, StoreBundleExport::directory());
        } catch (StoreBundleException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'bundle_not_possible'], 422);
        }

        $export = StoreBundleExport::query()->create([
            'store_id' => $store->id,
            'mode' => $mode,
            'file_name' => basename($result['path']),
            'size_bytes' => (int) filesize($result['path']),
            'sha256' => (string) hash_file('sha256', $result['path']),
            'row_count' => array_sum(array_column($result['manifest']['tables'], 'rows')),
            'file_count' => count($result['manifest']['files']),
            'release' => $result['manifest']['release'],
            'created_by_user_id' => $request->user()->id,
            'expires_at' => now()->addDays(StoreBundleExport::KEEP_DAYS),
        ]);
        $this->audit->record('super_admin.store.bundle_exported', ['mode' => $mode, 'export' => $export->public_id, 'rows' => $export->row_count, 'files' => $export->file_count], $store, $store->id);
        // ADR-006 D-open-1: the store now lives on its own server; its copy here is kept MOVED_RETENTION_DAYS.
        $shortened = $mode === StoreBundleMap::MODE_MOVE && $this->lifecycle->keepAfterMove($store, $request->user());

        return response()->json(['data' => [
            'export' => $this->present($export->load('creator:id,name')),
            // Shown this once. It is not stored: without it the file cannot be opened.
            'key' => $result['key'],
            'missing_files' => $result['manifest']['missing_files'],
            'kept_until' => $shortened ? $store->refresh()->retention_ends_at?->toIso8601String() : null,
        ]], 201);
    }

    public function download(Request $request, Store $store, string $export): BinaryFileResponse|JsonResponse
    {
        if (! PlatformRoles::can($request->user()->platform_role, 'stores')) {
            return response()->json(['message' => 'Your platform role may not download store bundles.', 'code' => 'platform_role_forbidden', 'capability' => 'stores'], 403);
        }
        $record = $this->find($store, $export);
        if (! $record->available()) {
            return response()->json(['message' => 'This bundle is no longer kept. Make a new one.', 'code' => 'bundle_removed'], 410);
        }

        $record->forceFill(['download_count' => $record->download_count + 1, 'last_downloaded_at' => now()])->save();
        $this->audit->record('super_admin.store.bundle_downloaded', ['export' => $record->public_id], $store, $store->id);

        return response()->download($record->path(), $record->file_name, ['Content-Type' => 'application/octet-stream', 'Cache-Control' => 'no-store']);
    }

    public function destroy(Store $store, string $export): JsonResponse
    {
        $record = $this->find($store, $export);
        if (is_file($record->path())) {
            @unlink($record->path());
        }
        $record->forceFill(['file_removed_at' => $record->file_removed_at ?? now()])->save();
        $this->audit->record('super_admin.store.bundle_removed', ['export' => $record->public_id], $store, $store->id);

        return response()->json(['data' => $this->present($record->load('creator:id,name'))]);
    }

    private function find(Store $store, string $export): StoreBundleExport
    {
        return StoreBundleExport::query()->where('store_id', $store->id)->where('public_id', $export)->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function present(StoreBundleExport $e): array
    {
        return [
            'id' => $e->public_id,
            'mode' => $e->mode,
            'file_name' => $e->file_name,
            'size_bytes' => $e->size_bytes,
            'sha256' => $e->sha256,
            'rows' => $e->row_count,
            'files' => $e->file_count,
            'release' => $e->release,
            'created_by' => $e->creator?->name,
            'created_at' => $e->created_at?->toIso8601String(),
            'download_count' => $e->download_count,
            'last_downloaded_at' => $e->last_downloaded_at?->toIso8601String(),
            'expires_at' => $e->expires_at->toIso8601String(),
            'available' => $e->available(),
        ];
    }
}
