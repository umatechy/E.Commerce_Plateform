<?php

declare(strict_types=1);

namespace App\Domain\SuperAdmin\Http\Controllers;

use App\Domain\Licensing\Models\StoreLicence;
use App\Domain\Licensing\Services\LicenceIssuer;
use App\Domain\Standalone\Models\Installation;
use App\Domain\Standalone\Models\InstallationEvent;
use App\Domain\Standalone\Models\InstallationFee;
use App\Domain\Standalone\Models\InstallationReport;
use App\Domain\Standalone\Services\InstallationRegister;
use App\Domain\Tenancy\Models\Store;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * ADR-006 §3.8 (Phase X6) — Super Admin → Installations: every store that
 * runs on its own server, and on a store's page its register entry, what
 * the team did there, and its fees.
 *
 * Reading needs "view"; the register needs "stores"; fees need "billing"
 * (PlatformRoles::ROUTES). Settling a fee needs step-up.
 */
final class SuperAdminInstallationController
{
    public function __construct(
        private readonly InstallationRegister $register,
        private readonly LicenceIssuer $issuer,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(Installation::STATUSES)],
            'hosting' => ['nullable', Rule::in(Installation::HOSTING)],
            'attention' => ['nullable', Rule::in(['problem', 'fees_due'])],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $all = Installation::query()->with('store:id,name')->orderBy('customer_name')->get();
        $storeIds = $all->pluck('store_id')->all();
        $reports = $this->latestReports($storeIds);
        $licences = $this->latestLicences($storeIds);
        $due = InstallationFee::query()->whereIn('store_id', $storeIds)->where('status', 'due')
            ->selectRaw('store_id, currency, SUM(amount_minor) AS total')->groupBy('store_id', 'currency')->get()->groupBy('store_id');

        $rows = $all->map(fn (Installation $i) => [
            ...$this->summary($i),
            'report' => $this->reportSummary($reports->get($i->store_id)),
            'licence' => $this->licenceSummary($licences->get($i->store_id)),
            'problem' => $this->register->problem($i)['state'] ?? null,
            'fees_due' => ($due->get($i->store_id) ?? collect())->map(fn ($r) => ['currency' => $r->currency, 'amount_minor' => (int) $r->total])->values(),
        ]);

        $q = mb_strtolower(trim((string) ($filters['q'] ?? '')));
        $shown = $rows->filter(fn (array $r) => ($filters['status'] ?? null) === null || $r['status'] === $filters['status'])
            ->filter(fn (array $r) => ($filters['hosting'] ?? null) === null || $r['hosting'] === $filters['hosting'])
            ->filter(fn (array $r) => match ($filters['attention'] ?? null) {
                'problem' => $r['problem'] !== null,
                'fees_due' => $r['fees_due']->isNotEmpty(),
                default => true,
            })
            ->filter(fn (array $r) => $q === '' || str_contains(mb_strtolower($r['customer_name'].' '.$r['shop_domain'].' '.$r['store_name']), $q))
            ->values();

        return response()->json([
            'data' => $shown,
            'meta' => [
                'counts' => [
                    'live' => $rows->where('status', 'live')->count(),
                    'preparing' => $rows->where('status', 'preparing')->count(),
                    'problem' => $rows->whereNotNull('problem')->count(),
                    'fees_due' => $rows->filter(fn ($r) => $r['fees_due']->isNotEmpty())->count(),
                ],
                // The release most installations should move to: the newest any of them runs.
                'releases' => $rows->pluck('release')->filter()->unique()->sortDesc(SORT_NATURAL)->values(),
            ],
        ]);
    }

    public function show(Store $store): JsonResponse
    {
        $installation = Installation::query()->where('store_id', $store->id)->first();
        $licence = $this->register->latestLicence($store->id);

        return response()->json(['data' => [
            'installation' => $installation === null ? null : [
                ...$this->summary($installation),
                'notes' => $installation->notes,
                'created_by' => $installation->creator?->name,
                'problem' => $this->register->problem($installation),
            ],
            // To start the entry from what the platform already knows.
            'defaults' => [
                'customer_name' => $licence->customer ?? $store->name,
                'shop_domain' => $this->issuer->storeDomains($store)[0] ?? '',
            ],
            'report' => $this->reportSummary($this->register->latestReport($store->id)),
            'licence' => $this->licenceSummary($licence),
            'events' => $installation === null ? [] : $installation->events()->with('recorder:id,name')->orderByDesc('happened_at')->orderByDesc('id')->limit(50)->get()
                ->map(fn (InstallationEvent $e) => [
                    'id' => $e->id, 'kind' => $e->kind, 'release' => $e->release, 'note' => $e->note,
                    'happened_at' => $e->happened_at->toIso8601String(), 'by' => $e->recorder?->name,
                ])->values(),
            'fees' => $installation === null ? [] : $installation->fees()->with('recorder:id,name')->latest('id')->get()->map(fn (InstallationFee $f) => $this->fee($f))->values(),
            'currency' => $this->register->currency(),
        ]]);
    }

    public function store(Request $request, Store $store): JsonResponse
    {
        try {
            $this->register->register($store, $this->details($request, true), $request->user());
        } catch (\DomainException $e) {
            return $this->refused($e, 'installation_exists', 409);
        }

        return $this->show($store)->setStatusCode(201);
    }

    public function update(Request $request, Store $store): JsonResponse
    {
        $this->register->change($this->find($store), $this->details($request, false), $request->user());

        return $this->show($store);
    }

    public function record(Request $request, Store $store): JsonResponse
    {
        $input = $request->validate([
            'kind' => ['required', Rule::in(InstallationEvent::KINDS)],
            'release' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9][A-Za-z0-9._+-]*$/'],
            'note' => ['nullable', 'string', 'max:500'],
            'happened_at' => ['nullable', 'date', 'before_or_equal:now'],
        ]);
        try {
            $this->register->record($this->find($store), $input['kind'], $input['release'] ?? null, $input['note'] ?? null,
                isset($input['happened_at']) ? Carbon::parse($input['happened_at']) : now(), $request->user());
        } catch (\DomainException $e) {
            return $this->refused($e, 'installation_event_refused');
        }

        return $this->show($store);
    }

    public function retire(Request $request, Store $store): JsonResponse
    {
        $this->register->retire($this->find($store), true, $request->user());

        return $this->show($store);
    }

    public function reinstate(Request $request, Store $store): JsonResponse
    {
        $this->register->retire($this->find($store), false, $request->user());

        return $this->show($store);
    }

    public function addFee(Request $request, Store $store): JsonResponse
    {
        $input = $request->validate([
            'kind' => ['required', 'string', 'max:16'],
            'description' => ['required', 'string', 'max:200'],
            'amount_minor' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'due_on' => ['nullable', 'date_format:Y-m-d'],
        ]);
        try {
            $this->register->addFee($this->find($store), $input['kind'], $input['description'], (int) $input['amount_minor'], $input['due_on'] ?? null, $request->user());
        } catch (\DomainException $e) {
            return $this->refused($e, 'installation_fee_refused');
        }

        return $this->show($store)->setStatusCode(201);
    }

    public function settleFee(Request $request, Store $store, string $fee, string $outcome): JsonResponse
    {
        $input = $request->validate(['reference' => ['nullable', 'string', 'max:120']]);
        $record = InstallationFee::query()->where('store_id', $store->id)->where('public_id', $fee)->firstOrFail();
        try {
            $this->register->settle($record, $outcome === 'paid' ? 'paid' : 'waived', $input['reference'] ?? null, $request->user());
        } catch (\DomainException $e) {
            return $this->refused($e, 'installation_fee_refused');
        }

        return $this->show($store);
    }

    /** @return array<string, mixed> */
    private function details(Request $request, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'customer_name' => [$required, 'string', 'max:160'],
            // A host name only: the shop's own domain, without https:// or a path.
            'shop_domain' => [$required, 'string', 'max:190', 'regex:/^(https?:\/\/)?([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\/?$/i'],
            'admin_url' => ['nullable', 'string', 'max:255', 'url:https'],
            'hosting' => [$required, Rule::in(Installation::HOSTING)],
            'hosting_provider' => ['nullable', 'string', 'max:80'],
            'expects_reports' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
    }

    private function find(Store $store): Installation
    {
        return Installation::query()->where('store_id', $store->id)->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function summary(Installation $i): array
    {
        return [
            'id' => $i->public_id, 'store_id' => $i->store_id, 'store_name' => $i->store->name ?? '',
            'customer_name' => $i->customer_name, 'shop_domain' => $i->shop_domain, 'admin_url' => $i->admin_url,
            'hosting' => $i->hosting, 'hosting_provider' => $i->hosting_provider, 'status' => $i->status, 'release' => $i->release,
            'installed_at' => $i->installed_at?->toIso8601String(), 'last_update_at' => $i->last_update_at?->toIso8601String(),
            'retired_at' => $i->retired_at?->toIso8601String(), 'expects_reports' => $i->expects_reports,
        ];
    }

    /** @return ?array<string, mixed> */
    private function reportSummary(?InstallationReport $report): ?array
    {
        return $report === null ? null : [
            'received_at' => $report->received_at->toIso8601String(),
            'release' => $report->release,
            'overall' => $report->overall_status,
            ...array_intersect_key($report->payload, array_flip(['licence_status', 'php', 'database', 'backup_age_hours', 'failed_jobs', 'outbox_failed', 'log_errors_24h', 'disk_free_bytes', 'checks'])),
        ];
    }

    /** @return ?array<string, mixed> */
    private function licenceSummary(?StoreLicence $licence): ?array
    {
        return $licence === null ? null : [
            'id' => $licence->public_id, 'package' => $licence->package, 'addons' => count($licence->addons),
            'updates_until' => $licence->updates_until, 'issued_at' => $licence->created_at->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function fee(InstallationFee $f): array
    {
        return [
            'id' => $f->public_id, 'kind' => $f->kind, 'description' => $f->description, 'amount_minor' => $f->amount_minor,
            'currency' => $f->currency, 'status' => $f->status, 'due_on' => $f->due_on?->toDateString(),
            'paid_at' => $f->paid_at?->toIso8601String(), 'reference' => $f->reference,
            'recorded_by' => $f->recorder?->name, 'created_at' => $f->created_at->toIso8601String(),
        ];
    }

    /**
     * The newest report of each store (by id: reports are only ever added).
     *
     * @param  list<int>  $storeIds
     * @return Collection<array-key, InstallationReport>
     */
    private function latestReports(array $storeIds): Collection
    {
        return InstallationReport::query()
            ->whereIn('id', InstallationReport::query()->whereIn('store_id', $storeIds)->selectRaw('MAX(id)')->groupBy('store_id'))
            ->get()->keyBy('store_id');
    }

    /**
     * The newest licence of each store.
     *
     * @param  list<int>  $storeIds
     * @return Collection<array-key, StoreLicence>
     */
    private function latestLicences(array $storeIds): Collection
    {
        return StoreLicence::query()
            ->whereIn('id', StoreLicence::query()->whereIn('store_id', $storeIds)->selectRaw('MAX(id)')->groupBy('store_id'))
            ->get()->keyBy('store_id');
    }

    private function refused(\DomainException $e, string $code, int $status = 422): JsonResponse
    {
        return response()->json(['message' => $e->getMessage(), 'code' => $code], $status);
    }
}
