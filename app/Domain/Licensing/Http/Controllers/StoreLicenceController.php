<?php

declare(strict_types=1);

namespace App\Domain\Licensing\Http\Controllers;

use App\Domain\Compliance\Services\AuditLogger;
use App\Domain\Licensing\Console\LicenceStatusCommand;
use App\Domain\Licensing\Services\InstalledLicence;
use App\Domain\Licensing\Services\LicensedEntitlements;
use App\Domain\Licensing\Support\LicenceCheck;
use App\Domain\Settings\Policies\SettingPolicy;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\Support\Edition;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ADR-006 §3.5 (Phase X4) — Settings → Licence, on a store's own server
 * only: the licence and what it gives, and putting a new licence file in
 * place (owner or settings.manage, with step-up). On the platform the
 * screen does not exist.
 */
final class StoreLicenceController
{
    public function __construct(
        private readonly InstalledLicence $installed,
        private readonly LicensedEntitlements $entitlements,
    ) {}

    public function show(Request $request): JsonResponse
    {
        if (! Edition::isSingleStore()) {
            return $this->notHere();
        }
        abort_unless(app(SettingPolicy::class)->viewStore($request->user()), 403);

        return response()->json(['data' => $this->present($this->installed->check() ?? LicenceCheck::missing(), $request)]);
    }

    public function store(Request $request, AuditLogger $audit): JsonResponse
    {
        if (! Edition::isSingleStore()) {
            return $this->notHere();
        }
        abort_unless(app(SettingPolicy::class)->manageStore($request->user()), 403);
        $request->validate(['file' => ['required', 'file', 'max:64']]);

        $check = $this->installed->install((string) file_get_contents($request->file('file')->getRealPath()));
        if (! $check->valid) {
            return response()->json(['message' => $check->message, 'code' => 'licence_'.$check->code], 422);
        }
        $store = Store::query()->withoutGlobalScopes()->find(Edition::storeId());
        $audit->record('store.licence_installed', ['licence' => $check->licence?->licenceId, 'package' => $check->licence?->package], $store, Edition::storeId());

        return response()->json(['data' => $this->present($check, $request)]);
    }

    /** @return array<string, mixed> */
    private function present(LicenceCheck $check, Request $request): array
    {
        $current = $check->valid ? $this->entitlements->current(Edition::storeId()) : null;

        return [
            ...$check->toArray(),
            'warnings' => $check->licence !== null ? LicenceStatusCommand::warnings($check->licence) : [],
            'package_name' => $current['package']->name ?? null,
            'package_known' => $check->licence === null || $this->entitlements->knowsPackage($check->licence),
            'release' => config('edition.release'),
            'can_install' => app(SettingPolicy::class)->manageStore($request->user()),
        ];
    }

    private function notHere(): JsonResponse
    {
        return response()->json(['message' => 'Not available in this edition.', 'code' => 'not_in_this_edition'], 404);
    }
}
