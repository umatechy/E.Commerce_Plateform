import { Link } from '@inertiajs/react';
import AdminPage from '@/Components/AdminPage';
import Badge from '@/Components/ui/Badge';
import { FOCUS_RING } from '@/Components/ui/Button';
import DataTable, { type Column } from '@/Components/ui/DataTable';
import { SelectField } from '@/Components/ui/Form';
import { FilterBar, SearchField } from '@/Components/ui/Filters';
import { EmptyPanel, StatCard } from '@/Components/ui/Page';
import { useApi } from '@/lib/useApi';
import { useUrlState } from '@/lib/useUrlState';
import { formatDate } from '@/lib/datetime';
import { money } from '@/lib/money';
import { OVERALL_TEXT, OVERALL_TONE } from '@/lib/licence';
import { HOSTING_LABEL, PROBLEM_LABEL, STATUS_LABEL, isBehind, type InstallationRow } from '@/lib/installations';

/**
 * ADR-006 §3.8 (Phase X6) — Super Admin → Installations: every store that
 * runs on its own server, at a glance. Which release each runs (the team
 * does every update, decision D6), its newest health report, and fees still
 * due (decision D7). A store is added from its own page.
 */
type Meta = { counts: { live: number; preparing: number; problem: number; fees_due: number }; releases: string[] };

export default function Installations() {
  const [filters, setFilters] = useUrlState({ q: '', status: '', hosting: '', attention: '' });
  const state = useApi<{ data: InstallationRow[]; meta: Meta }>('/super-admin/installations', filters);
  const meta = state.data?.meta;
  const newest = meta?.releases[0] ?? null;
  const filtered = filters.q !== '' || filters.status !== '' || filters.hosting !== '' || filters.attention !== '';

  const columns: Column<InstallationRow>[] = [
    {
      key: 'customer', header: 'Customer', priority: true,
      render: (r) => (
        <div>
          <Link href={`/super-admin/stores/${r.store_id}`} className={`rounded font-medium text-brand-700 hover:underline ${FOCUS_RING}`}>{r.customer_name}</Link>
          <p className="text-xs text-slate-500">{r.shop_domain}{r.store_name && r.store_name !== r.customer_name ? ` · ${r.store_name}` : ''}</p>
        </div>
      ),
    },
    { key: 'status', header: 'Status', render: (r) => <Badge tone={STATUS_LABEL[r.status][1]}>{STATUS_LABEL[r.status][0]}</Badge> },
    { key: 'hosting', header: 'Hosting', render: (r) => <span className="text-sm">{HOSTING_LABEL[r.hosting]}{r.hosting_provider && <span className="block text-xs text-slate-500">{r.hosting_provider}</span>}</span> },
    {
      key: 'release', header: 'Release',
      render: (r) => (
        <span className="text-sm">
          <span className="font-mono">{r.release ?? '—'}</span>
          {isBehind(r.release, newest) && <span className="block text-xs text-amber-800">Behind {newest}</span>}
          {r.last_update_at && <span className="block text-xs text-slate-500">{formatDate(r.last_update_at, 'UTC')}</span>}
        </span>
      ),
    },
    {
      key: 'report', header: 'Health report',
      render: (r) => r.problem
        ? <Badge tone={r.problem === 'critical' ? 'red' : 'amber'}>{PROBLEM_LABEL[r.problem]}</Badge>
        : r.report
          ? <span className="text-sm"><Badge tone={OVERALL_TONE[r.report.overall] ?? 'neutral'}>{OVERALL_TEXT[r.report.overall] ?? r.report.overall}</Badge><span className="block text-xs text-slate-500">{formatDate(r.report.received_at, 'UTC')}</span></span>
          : <span className="text-sm text-slate-500">{r.expects_reports ? 'None yet' : 'Not agreed'}</span>,
    },
    {
      key: 'fees', header: 'Fees due', align: 'right',
      render: (r) => r.fees_due.length > 0
        ? <span className="text-sm font-medium tabular-nums text-amber-900">{r.fees_due.map((d) => money(d.amount_minor, d.currency)).join(' + ')}</span>
        : <span className="text-sm text-slate-500">None</span>,
    },
  ];

  return (
    <AdminPage title="Installations" description="Stores that run on their own server: where, which release, their health report and fees. Add a store from its own page. Dates are UTC.">
      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <StatCard label="Live" value={meta ? meta.counts.live : null} icon="monitor" />
        <StatCard label="Being prepared" value={meta ? meta.counts.preparing : null} icon="clock" />
        <StatCard label="Need attention" value={meta ? meta.counts.problem : null} icon="alert" hint="Report critical, or stopped reporting" />
        <StatCard label="With fees due" value={meta ? meta.counts.fees_due : null} icon="receipt" />
      </div>
      {newest && <p className="mt-3 text-sm text-slate-600">Newest release on any server: <span className="font-mono">{newest}</span>.</p>}

      <div className="mt-4">
        <FilterBar>
          <SearchField label="Search" placeholder="Customer, domain or store" value={filters.q} onChange={(q) => setFilters({ q })} />
          <div className="w-40">
            <SelectField label="Status" value={filters.status} onChange={(status) => setFilters({ status })} placeholder="Any" options={(['live', 'preparing', 'retired'] as const).map((s) => ({ value: s, label: STATUS_LABEL[s][0] }))} />
          </div>
          <div className="w-52">
            <SelectField label="Hosting" value={filters.hosting} onChange={(hosting) => setFilters({ hosting })} placeholder="Any" options={[{ value: 'customer', label: HOSTING_LABEL.customer }, { value: 'umar_techy', label: HOSTING_LABEL.umar_techy }]} />
          </div>
          <div className="w-48">
            <SelectField label="Show" value={filters.attention} onChange={(attention) => setFilters({ attention })} placeholder="Everything" options={[{ value: 'problem', label: 'Needs attention' }, { value: 'fees_due', label: 'Fees due' }]} />
          </div>
        </FilterBar>
      </div>
      <DataTable
        caption="Installations" columns={columns} rows={state.data?.data ?? null} rowKey={(r) => r.id}
        loading={state.loading} error={state.error} onRetry={state.reload}
        empty={<EmptyPanel icon="monitor" title={filtered ? 'No installation matches' : 'No installation yet'} description={filtered ? undefined : 'Open a store (Stores → the store) and add it to the register when its own server is being prepared.'} />}
      />
    </AdminPage>
  );
}
