<?php

declare(strict_types=1);

namespace App\Domain\Standalone\Services;

use App\Domain\Compliance\Services\AuditLogger;
use App\Domain\Identity\Models\InvitationStatus;
use App\Domain\Identity\Models\MembershipStatus;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\StoreInvitation;
use App\Domain\Identity\Models\StoreMembership;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\StoreTeamService;
use App\Domain\Identity\Services\UserSessions;
use App\Domain\Standalone\Models\SupportAccessGrant;
use App\Domain\Tenancy\Support\Edition;
use App\Domain\Tenancy\Support\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * ADR-006 §3.7 (Phase X5b; decision D3) — on a store's own server the
 * platform's staff pages do not exist, so the Umar Techy team helps through
 * the store's own admin, with an account the OWNER lets in and out:
 *
 * - On: the team's address (STANDALONE_SUPPORT_EMAIL) joins the team as
 *   Administrator, until a time the owner picks. The first time it gets the
 *   usual invitation email (it sets its password and two-step sign-in);
 *   later it is simply active again. It takes no seat of the package.
 * - Off, or the time is up (support-access:expire): the membership is
 *   suspended, the account's sessions end, an open invitation is revoked.
 *
 * Everything the team does is in the store's audit log under its account.
 */
final class SupportAccess
{
    public const ROLE = 'administrator';

    /** The lengths the owner can pick, in hours. */
    public const DURATIONS = [24, 72, 168];

    public function __construct(
        private readonly StoreTeamService $team,
        private readonly UserSessions $sessions,
        private readonly AuditLogger $audit,
        private readonly TenantContext $tenant,
    ) {}

    public function email(): ?string
    {
        $email = Str::lower(trim((string) config('edition.support_email')));

        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null;
    }

    public function current(int $storeId): ?SupportAccessGrant
    {
        return SupportAccessGrant::query()->where('store_id', $storeId)->whereNull('ended_at')->where('expires_at', '>', now())->latest('id')->first();
    }

    /** @return array<string, mixed> what the owner's screen shows */
    public function state(int $storeId): array
    {
        $grant = $this->current($storeId);
        $email = $this->email();
        $member = $email === null ? null : $this->membership($email);
        $last = SupportAccessGrant::query()->where('store_id', $storeId)->with('grantedBy:id,name')->latest('id')->limit(5)->get();

        return [
            'available' => Edition::isSingleStore() && $email !== null,
            'email' => $email,
            'on' => $grant !== null,
            'until' => $grant?->expires_at->toIso8601String(),
            'durations' => self::DURATIONS,
            // Whether the team has its account yet, or an invitation is waiting.
            'account' => $member !== null ? 'ready' : ($grant !== null ? 'invited' : null),
            // When the team's account was last in the admin (its newest session).
            'last_seen_at' => ($seen = $member === null ? null : DB::table('user_sessions')->where('user_id', $member->user_id)->max('last_seen_at')) === null
                ? null : Carbon::parse((string) $seen, 'UTC')->toIso8601String(),
            'history' => $last->map(fn (SupportAccessGrant $g) => [
                'from' => $g->created_at->toIso8601String(),
                'until' => ($g->ended_at ?? $g->expires_at)->toIso8601String(),
                'ended' => $g->ended_reason ?? ($g->isOpen() ? null : 'expired'),
                'by' => $g->grantedBy?->name,
            ])->values()->all(),
        ];
    }

    /**
     * Lets the team in (or longer, when it is already in).
     *
     * @throws \DomainException with a message for the owner
     */
    public function grant(User $owner, int $hours): SupportAccessGrant
    {
        $storeId = $this->storeId();
        $email = $this->email() ?? throw new \DomainException('Support access is not set up on this server (STANDALONE_SUPPORT_EMAIL). Ask the Umar Techy team.');
        if (! in_array($hours, self::DURATIONS, true)) {
            throw new \DomainException('Choose how long the team may stay.');
        }
        if (Str::lower($owner->email) === $email) {
            throw new \DomainException('The support account cannot let itself in.');
        }
        $role = Role::query()->where('slug', self::ROLE)->firstOrFail();

        return DB::transaction(function () use ($owner, $hours, $storeId, $email, $role) {
            $grant = $this->current($storeId);
            if ($grant !== null) {
                $grant->update(['expires_at' => now()->addHours($hours)]);
                $this->audit->record('store.support_access_extended', ['email' => $email, 'until' => $grant->expires_at->toIso8601String()], $grant, $storeId, $owner);

                return $grant;
            }

            $grant = SupportAccessGrant::query()->create(['store_id' => $storeId, 'email' => $email, 'granted_by_user_id' => $owner->id, 'expires_at' => now()->addHours($hours)]);
            $member = $this->membership($email);
            if ($member !== null) {
                $member->update(['status' => MembershipStatus::Active, 'role_id' => $role->id, 'status_changed_at' => now(), 'status_changed_by_user_id' => $owner->id]);
            } elseif (! StoreInvitation::query()->where('pending_email', $email)->exists()) {
                $this->team->invite($owner, $email, $role, takesSeat: false);
            }
            $this->audit->record('store.support_access_granted', ['email' => $email, 'until' => $grant->expires_at->toIso8601String()], $grant, $storeId, $owner);

            return $grant;
        });
    }

    /** The owner turns it off, or its time is up. */
    public function end(SupportAccessGrant $grant, string $reason, ?User $by = null): void
    {
        DB::transaction(function () use ($grant, $reason, $by) {
            $grant->update(['ended_at' => now(), 'ended_reason' => $reason, 'ended_by_user_id' => $by?->id]);
            $member = $this->membership($grant->email);
            if ($member !== null && $member->status === MembershipStatus::Active) {
                $member->update(['status' => MembershipStatus::Suspended, 'status_changed_at' => now(), 'status_changed_by_user_id' => $by?->id]);
            }
            StoreInvitation::query()->where('pending_email', $grant->email)->where('status', InvitationStatus::Pending)
                ->update(['status' => InvitationStatus::Revoked->value, 'pending_email' => null, 'revoked_at' => now(), 'revoked_by_user_id' => $by?->id]);
            if ($member?->user !== null) {
                $this->sessions->revokeAll($member->user, 'support_access_ended', $by);
            }
            $this->audit->record($reason === 'expired' ? 'store.support_access_expired' : 'store.support_access_ended', ['email' => $grant->email], $grant, $grant->store_id, $by);
        });
    }

    /** Ends what has run out (scheduled; Standalone Edition). @return int how many */
    public function expire(): int
    {
        $count = 0;
        SupportAccessGrant::query()->whereNull('ended_at')->where('expires_at', '<=', now())->orderBy('id')->each(function (SupportAccessGrant $grant) use (&$count) {
            $this->tenant->resolveToStore($grant->store_id);
            $this->end($grant, 'expired');
            $count++;
        });

        return $count;
    }

    private function membership(string $email): ?StoreMembership
    {
        return StoreMembership::query()->whereHas('user', fn ($q) => $q->where('email', $email))->with('user')->first();
    }

    private function storeId(): int
    {
        if (! Edition::isSingleStore()) {
            throw new \DomainException('Support access is for a store\'s own server. On the platform, Umar Techy staff use Super Admin.');
        }

        return Edition::storeId();
    }
}
