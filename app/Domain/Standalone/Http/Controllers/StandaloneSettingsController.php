<?php

declare(strict_types=1);

namespace App\Domain\Standalone\Http\Controllers;

use App\Domain\Compliance\Services\AuditLogger;
use App\Domain\Identity\Models\StoreMembership;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Support\SystemRoles;
use App\Domain\Settings\Policies\SettingPolicy;
use App\Domain\Standalone\Models\StandaloneInstallation;
use App\Domain\Standalone\Services\HealthReporter;
use App\Domain\Standalone\Services\SupportAccess;
use App\Domain\Tenancy\Support\Edition;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ADR-006 §3.7 (Phase X5b) — Settings → Licence & support, on a store's own
 * server only. Seeing needs settings.view; the decisions are the OWNER's:
 * letting the Umar Techy team in (D3, with step-up) and the health report
 * (D9). On the platform these screens do not exist.
 */
final class StandaloneSettingsController
{
    public function __construct(
        private readonly SupportAccess $support,
        private readonly HealthReporter $reporter,
        private readonly AuditLogger $audit,
    ) {}

    public function support(Request $request): JsonResponse
    {
        if ($refused = $this->refuse($request, false)) {
            return $refused;
        }

        return response()->json(['data' => [...$this->support->state(Edition::storeId()), 'can_change' => $this->isOwner($request->user())]]);
    }

    public function grantSupport(Request $request): JsonResponse
    {
        if ($refused = $this->refuse($request, true)) {
            return $refused;
        }
        $hours = (int) $request->validate(['hours' => ['required', 'integer']])['hours'];

        try {
            $this->support->grant($request->user(), $hours);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'support_access_not_possible'], 422);
        }

        return $this->support($request);
    }

    public function endSupport(Request $request): JsonResponse
    {
        if ($refused = $this->refuse($request, true)) {
            return $refused;
        }
        $grant = $this->support->current(Edition::storeId());
        if ($grant !== null) {
            $this->support->end($grant, 'turned_off', $request->user());
        }

        return $this->support($request);
    }

    public function healthReport(Request $request): JsonResponse
    {
        if ($refused = $this->refuse($request, false)) {
            return $refused;
        }
        $installation = StandaloneInstallation::forStore(Edition::storeId());

        return response()->json(['data' => [
            'consent' => $installation->health_report_consent,
            'consent_changed_at' => $installation->consent_changed_at?->toIso8601String(),
            // Without an address on the server nothing can be sent, whatever the owner chooses.
            'configured' => str_starts_with((string) config('edition.report_url'), 'https://'),
            'last_report_at' => $installation->last_report_at?->toIso8601String(),
            'last_report_result' => $installation->last_report_result,
            'last_report_error' => $installation->last_report_error,
            // Exactly what would be sent today.
            'preview' => $this->reporter->build(),
            'can_change' => $this->isOwner($request->user()),
        ]]);
    }

    public function setHealthReport(Request $request): JsonResponse
    {
        if ($refused = $this->refuse($request, true)) {
            return $refused;
        }
        $consent = (bool) $request->validate(['consent' => ['required', 'boolean']])['consent'];
        $installation = StandaloneInstallation::forStore(Edition::storeId());
        if ($installation->health_report_consent !== $consent) {
            $installation->update(['health_report_consent' => $consent, 'consent_changed_at' => now(), 'consent_changed_by_user_id' => $request->user()->id]);
            $this->audit->record($consent ? 'store.health_report_agreed' : 'store.health_report_stopped', [], $installation, Edition::storeId());
        }

        return $this->healthReport($request);
    }

    public function sendHealthReport(Request $request): JsonResponse
    {
        if ($refused = $this->refuse($request, true)) {
            return $refused;
        }
        $sent = $this->reporter->send();

        // The message also at the top, where the admin shows an error.
        return response()->json(['message' => $sent['message'], 'data' => $sent], $sent['result'] === 'sent' ? 200 : 422);
    }

    private function refuse(Request $request, bool $ownerOnly): ?JsonResponse
    {
        if (! Edition::isSingleStore()) {
            return response()->json(['message' => 'Not available in this edition.', 'code' => 'not_in_this_edition'], 404);
        }
        $user = $request->user();
        $allowed = $ownerOnly ? $this->isOwner($user) : app(SettingPolicy::class)->viewStore($user);

        return $allowed ? null : response()->json(['message' => $ownerOnly ? 'Only the store owner decides this.' : 'You may not see this.', 'code' => 'owner_only'], 403);
    }

    private function isOwner(User $user): bool
    {
        return StoreMembership::query()->where('store_id', Edition::storeId())->where('user_id', $user->id)->where('status', 'active')
            ->whereHas('role', fn ($r) => $r->where('slug', SystemRoles::OWNER))->exists();
    }
}
