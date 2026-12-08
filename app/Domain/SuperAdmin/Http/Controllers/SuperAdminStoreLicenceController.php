<?php

declare(strict_types=1);

namespace App\Domain\SuperAdmin\Http\Controllers;

use App\Domain\Compliance\Services\AuditLogger;
use App\Domain\Licensing\Models\StoreLicence;
use App\Domain\Licensing\Services\LicenceIssuer;
use App\Domain\Licensing\Services\LicenceSigner;
use App\Domain\Packages\Models\EntitlementType;
use App\Domain\Packages\Models\Package;
use App\Domain\SuperAdmin\Support\PlatformRoles;
use App\Domain\Tenancy\Models\Store;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * ADR-006 §3.5 (Phase X4) — Super Admin → a store → "Its own server" →
 * Licence: the licences issued for the store, issuing a new one (step-up)
 * and downloading one again. Reading needs "view"; issuing and downloading
 * need "stores" (routes/api_v1.php).
 */
final class SuperAdminStoreLicenceController
{
    public function __construct(
        private readonly LicenceIssuer $issuer,
        private readonly LicenceSigner $signer,
        private readonly AuditLogger $audit,
    ) {}

    public function show(Store $store): JsonResponse
    {
        $licences = StoreLicence::query()->where('store_id', $store->id)->with('issuer:id,name')->latest('id')->limit(20)->get();

        return response()->json(['data' => [
            'can_sign' => $this->signer->configured(),
            // Installations check with the keys in the release: without one, no licence can be checked there.
            'public_keys' => count((array) config('licence.public_keys', [])),
            'defaults' => [
                'customer' => $store->name,
                'package' => $store->currentSubscription()->withoutTenantScope()->with('package')->first()?->package?->code,
                'domains' => $this->issuer->storeDomains($store),
            ],
            // With what each package gives, so the screen shows what an add-on adds on top.
            'packages' => Package::query()->with('entitlements')->orderBy('id')->get()->map(fn (Package $p) => [
                'code' => $p->code, 'name' => $p->name, 'is_active' => (bool) $p->is_active,
                'gives' => $p->entitlements->mapWithKeys(fn ($e) => [$e->key => $e->type === EntitlementType::Feature
                    ? (bool) $e->boolean_value
                    : ($e->is_unlimited ? 'unlimited' : $e->limit_value)])->all(),
            ])->values(),
            'addons' => $this->issuer->addonCatalogue(),
            'licences' => $licences->map(fn (StoreLicence $l) => $this->present($l))->values(),
            // Phase X5b: the newest health report the store's own server sent (with its owner's consent).
            'report' => ($report = \App\Domain\Standalone\Models\InstallationReport::query()->where('store_id', $store->id)->latest('received_at')->first()) === null ? null : [
                'received_at' => $report->received_at->toIso8601String(),
                'release' => $report->release,
                'overall' => $report->overall_status,
                ...array_intersect_key($report->payload, array_flip(['licence_status', 'php', 'database', 'backup_age_hours', 'failed_jobs', 'outbox_failed', 'log_errors_24h', 'disk_free_bytes', 'checks'])),
            ],
        ]]);
    }

    public function store(Request $request, Store $store): JsonResponse
    {
        $input = $request->validate([
            'customer' => ['required', 'string', 'max:190'],
            'package' => ['required', 'string', 'max:64'],
            'addons' => ['present', 'array', 'max:100'],
            'addons.*.key' => ['required', 'string', 'max:100'],
            'addons.*.value' => ['required'],
            'domains' => ['present', 'array', 'max:10'],
            'domains.*' => ['string', 'max:253'],
            'updates_until' => ['nullable', 'string', 'max:16'],
        ]);

        try {
            $record = $this->issuer->issue($store, $input['customer'], $input['package'], $input['addons'], $input['domains'], $input['updates_until'] ?? null, $request->user());
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'licence_not_valid'], 422);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'licence_signing_not_set_up'], 409);
        }

        return response()->json(['data' => $this->present($record->load('issuer:id,name'))], 201);
    }

    public function download(Request $request, Store $store, string $licence): Response|JsonResponse
    {
        if (! PlatformRoles::can($request->user()->platform_role, 'stores')) {
            return response()->json(['message' => 'Your platform role may not download licences.', 'code' => 'platform_role_forbidden', 'capability' => 'stores'], 403);
        }
        $record = StoreLicence::query()->where('store_id', $store->id)->where('public_id', $licence)->firstOrFail();
        $record->increment('download_count');
        $this->audit->record('super_admin.store.licence_downloaded', ['licence' => $record->public_id], $store, $store->id);

        return response($record->document, 200, [
            'Content-Type' => 'application/json',
            'Content-Disposition' => 'attachment; filename="'.$record->fileName().'"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** @return array<string, mixed> */
    private function present(StoreLicence $l): array
    {
        return [
            'id' => $l->public_id,
            'customer' => $l->customer,
            'package' => $l->package,
            'addons' => $l->addons,
            'domains' => $l->domains,
            'updates_until' => $l->updates_until,
            'key_id' => $l->key_id,
            'file_name' => $l->fileName(),
            'download_count' => $l->download_count,
            'issued_by' => $l->issuer?->name,
            'issued_at' => $l->created_at->toIso8601String(),
        ];
    }
}
