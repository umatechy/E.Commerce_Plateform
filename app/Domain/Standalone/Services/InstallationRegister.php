<?php

declare(strict_types=1);

namespace App\Domain\Standalone\Services;

use App\Domain\Compliance\Services\AuditLogger;
use App\Domain\Events\Support\RecordsOutboxEvents;
use App\Domain\Identity\Models\User;
use App\Domain\Licensing\Models\StoreLicence;
use App\Domain\Standalone\Models\Installation;
use App\Domain\Standalone\Models\InstallationEvent;
use App\Domain\Standalone\Models\InstallationFee;
use App\Domain\Standalone\Models\InstallationReport;
use App\Domain\Tenancy\Models\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * ADR-006 §3.8 (Phase X6) — the platform's register of the stores that run
 * on their own servers: who the customer is, where it runs, what the team
 * last put there (decision D6: the team does every update), the newest
 * health report, and the fees (decision D7).
 *
 * The release and dates come from what the team records. A health report
 * is the installation's own word and is shown beside them, never instead.
 */
final class InstallationRegister
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly RecordsOutboxEvents $outbox,
    ) {}

    /** @param array<string, mixed> $details */
    public function register(Store $store, array $details, User $actor): Installation
    {
        if (Installation::query()->where('store_id', $store->id)->exists()) {
            throw new \DomainException('This store is already in the register.');
        }

        return DB::transaction(function () use ($store, $details, $actor) {
            $installation = Installation::query()->create([...$this->clean($details), 'store_id' => $store->id, 'status' => 'preparing', 'created_by_user_id' => $actor->id]);
            $this->audit->record('super_admin.installation.registered', ['customer' => $installation->customer_name, 'domain' => $installation->shop_domain, 'hosting' => $installation->hosting], $installation, $store->id, $actor);

            return $installation;
        });
    }

    /** @param array<string, mixed> $details */
    public function change(Installation $installation, array $details, User $actor): Installation
    {
        $installation->fill($this->clean($details));
        $changed = array_keys($installation->getDirty());
        if ($changed !== []) {
            DB::transaction(function () use ($installation, $changed, $actor) {
                $installation->save();
                $this->audit->record('super_admin.installation.changed', ['fields' => $changed], $installation, $installation->store_id, $actor);
            });
        }

        return $installation;
    }

    /**
     * Records what the team did on the server. Installing makes it live;
     * an update or a rollback sets the release now running there.
     */
    public function record(Installation $installation, string $kind, ?string $release, ?string $note, Carbon $when, User $actor): InstallationEvent
    {
        if (! in_array($kind, InstallationEvent::KINDS, true)) {
            throw new \DomainException('Choose what was done.');
        }
        if ($kind !== 'note' && ($release === null || $release === '')) {
            throw new \DomainException('Give the release that is on the server now.');
        }
        if ($kind === 'note' && ($note === null || trim($note) === '')) {
            throw new \DomainException('Write the note.');
        }
        if ($installation->status === 'retired') {
            throw new \DomainException('This installation is retired. Bring it back first.');
        }

        return DB::transaction(function () use ($installation, $kind, $release, $note, $when, $actor) {
            $event = InstallationEvent::query()->create([
                'installation_id' => $installation->id, 'store_id' => $installation->store_id, 'kind' => $kind,
                'release' => $kind === 'note' ? null : $release, 'note' => $note === null ? null : mb_substr(trim($note), 0, 500),
                'happened_at' => $when, 'recorded_by_user_id' => $actor->id,
            ]);
            match ($kind) {
                'installed' => $installation->forceFill(['status' => 'live', 'release' => $release, 'installed_at' => $installation->installed_at ?? $when, 'last_update_at' => $when])->save(),
                'updated', 'rolled_back' => $installation->forceFill(['status' => 'live', 'release' => $release, 'last_update_at' => $when])->save(),
                default => null,
            };
            $this->audit->record("super_admin.installation.{$kind}", array_filter(['release' => $event->release, 'note' => $event->note]), $installation, $installation->store_id, $actor);

            return $event;
        });
    }

    public function retire(Installation $installation, bool $retired, User $actor): Installation
    {
        if (($installation->status === 'retired') === $retired) {
            return $installation;
        }
        DB::transaction(function () use ($installation, $retired, $actor) {
            $installation->forceFill($retired
                ? ['status' => 'retired', 'retired_at' => now(), 'expects_reports' => false]
                : ['status' => $installation->installed_at === null ? 'preparing' : 'live', 'retired_at' => null])->save();
            $this->audit->record($retired ? 'super_admin.installation.retired' : 'super_admin.installation.restored', [], $installation, $installation->store_id, $actor);
        });

        return $installation;
    }

    public function addFee(Installation $installation, string $kind, string $description, int $amountMinor, ?string $dueOn, User $actor): InstallationFee
    {
        if (! in_array($kind, InstallationFee::KINDS, true)) {
            throw new \DomainException('A fee is the one-time fee or a change the customer asked for. Bug and security fixes are free.');
        }
        if ($amountMinor <= 0) {
            throw new \DomainException('The amount must be more than zero.');
        }
        if ($kind === 'one_time' && $installation->fees()->where('kind', 'one_time')->where('status', '!=', 'waived')->exists()) {
            throw new \DomainException('The one-time fee is already recorded. Waive it first to record it again.');
        }

        return DB::transaction(function () use ($installation, $kind, $description, $amountMinor, $dueOn, $actor) {
            $fee = InstallationFee::query()->create([
                'installation_id' => $installation->id, 'store_id' => $installation->store_id, 'kind' => $kind,
                'description' => trim($description), 'amount_minor' => $amountMinor, 'currency' => $this->currency(),
                'status' => 'due', 'due_on' => $dueOn, 'recorded_by_user_id' => $actor->id,
            ]);
            $this->audit->record('super_admin.installation.fee_added', ['fee' => $fee->public_id, 'kind' => $kind, 'amount_minor' => $amountMinor, 'currency' => $fee->currency], $installation, $installation->store_id, $actor);

            return $fee;
        });
    }

    /** Marks a due fee paid (with the payment's reference) or waived. */
    public function settle(InstallationFee $fee, string $status, ?string $reference, User $actor): InstallationFee
    {
        if (! in_array($status, ['paid', 'waived'], true)) {
            throw new \DomainException('A fee is settled as paid or waived.');
        }
        if ($fee->status !== 'due') {
            throw new \DomainException('This fee is already '.$fee->status.'.');
        }
        if ($status === 'paid' && ($reference === null || trim($reference) === '')) {
            throw new \DomainException('Give the payment’s reference (bank transfer, receipt number).');
        }

        DB::transaction(function () use ($fee, $status, $reference, $actor) {
            $fee->forceFill([
                'status' => $status, 'paid_at' => $status === 'paid' ? now() : null,
                'reference' => $reference === null ? null : mb_substr(trim($reference), 0, 120), 'settled_by_user_id' => $actor->id,
            ])->save();
            $this->audit->record("super_admin.installation.fee_{$status}", ['fee' => $fee->public_id, 'amount_minor' => $fee->amount_minor, 'currency' => $fee->currency], $fee, $fee->store_id, $actor);
        });

        return $fee;
    }

    /**
     * Daily: an alert for each live installation whose newest report says
     * critical, or that expects reports and sent none for two days. One
     * alert a day per installation at most.
     *
     * @return int alerts raised
     */
    public function watch(): int
    {
        $raised = 0;
        $today = now('UTC')->toDateString();
        Installation::query()->where('status', 'live')->where('expects_reports', true)
            ->where(fn ($q) => $q->whereNull('last_alert_on')->orWhere('last_alert_on', '<', $today))
            ->with('store:id,name')->orderBy('id')
            ->each(function (Installation $installation) use (&$raised, $today) {
                $problem = $this->problem($installation);
                if ($problem === null) {
                    return;
                }
                DB::transaction(function () use ($installation, $problem, $today) {
                    $installation->forceFill(['last_alert_on' => $today])->save();
                    $this->outbox->recordEventFor(null, 'installation.alert', [
                        'summary' => $problem['summary'],
                        'what' => "{$installation->customer_name} — {$installation->shop_domain} (store {$installation->store_id}, release ".($installation->release ?? 'unknown').')',
                        'reason' => $problem['reason'],
                        'action' => $problem['action'],
                        'reference' => "installation:{$installation->public_id}:{$today}",
                    ], "installation-alert:{$installation->id}:{$today}");
                });
                $raised++;
            });

        return $raised;
    }

    /** @return ?array{state: string, summary: string, reason: string, action: string} */
    public function problem(Installation $installation): ?array
    {
        if ($installation->status !== 'live' || ! $installation->expects_reports) {
            return null;
        }
        $report = $this->latestReport($installation->store_id);
        $since = $report->received_at ?? $installation->installed_at ?? $installation->created_at;
        if ($since->lt(now()->subHours(Installation::SILENT_AFTER_HOURS))) {
            return [
                'state' => 'silent',
                'summary' => 'A store’s own server stopped sending its health report',
                'reason' => 'No report since '.($report === null ? 'it was installed' : $report->received_at->toIso8601String()).'.',
                'action' => 'Check the server (server.sh status, then standalone:health-report). The owner may also have turned the report off: ask them.',
            ];
        }
        if ($report !== null && $report->overall_status === 'critical') {
            $failing = array_keys(array_filter((array) ($report->payload['checks'] ?? []), fn ($s) => $s === 'critical'));

            return [
                'state' => 'critical',
                'summary' => 'A store’s own server reports a critical problem',
                'reason' => 'Critical: '.($failing === [] ? 'overall' : implode(', ', $failing)).'.',
                'action' => 'Open Super Admin → the store → Installation, read the report, then fix it on the server (support access if the admin is needed).',
            ];
        }

        return null;
    }

    public function latestReport(int $storeId): ?InstallationReport
    {
        return InstallationReport::query()->where('store_id', $storeId)->latest('received_at')->first();
    }

    public function latestLicence(int $storeId): ?StoreLicence
    {
        return StoreLicence::query()->where('store_id', $storeId)->latest('id')->first();
    }

    public function currency(): string
    {
        return strtoupper((string) config('billing.currency', 'PKR'));
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    private function clean(array $details): array
    {
        $allowed = array_intersect_key($details, array_flip(['customer_name', 'shop_domain', 'admin_url', 'hosting', 'hosting_provider', 'expects_reports', 'notes']));
        if (isset($allowed['shop_domain'])) {
            $allowed['shop_domain'] = strtolower(trim((string) preg_replace('#^https?://#i', '', (string) $allowed['shop_domain']), " /\t\n"));
        }
        foreach (['admin_url', 'hosting_provider', 'notes'] as $optional) {
            if (array_key_exists($optional, $allowed) && trim((string) $allowed[$optional]) === '') {
                $allowed[$optional] = null;
            }
        }

        return $allowed;
    }
}
