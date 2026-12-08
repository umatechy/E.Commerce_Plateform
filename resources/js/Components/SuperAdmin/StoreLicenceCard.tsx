import { FormEvent, useMemo, useState } from 'react';
import Button from '@/Components/ui/Button';
import Badge from '@/Components/ui/Badge';
import Dialog from '@/Components/ui/Dialog';
import Icon from '@/Components/ui/Icon';
import DataTable, { type Column } from '@/Components/ui/DataTable';
import { CheckboxField, FormError, SelectField, TextAreaField, TextField } from '@/Components/ui/Form';
import { Card, QueryState } from '@/Components/ui/Page';
import { toast } from '@/Components/ui/toast';
import { useApi } from '@/lib/useApi';
import { useAccess } from '@/lib/access';
import { useAction } from '@/lib/useForm';
import { adminErrorMessage, adminFetch, wasCancelled } from '@/lib/adminApi';
import { downloadFile } from '@/lib/download';
import { formatDateTime } from '@/lib/datetime';
import { FEATURE_LABELS, USAGE_LABELS, labelFor } from '@/lib/labels';
import { addonText, updatesText, type HealthReport, type LicenceAddon } from '@/lib/licence';
import { ReportSummary } from '@/Components/Standalone/LicenceSupport';

/**
 * ADR-006 §3.5 (Phase X4; decisions D7, D12) — Super Admin → a store →
 * Licence. The team issues the signed licence the store's own server checks
 * offline: the package, add-ons sold on top (features, higher limits) and
 * the store's domains. Bug and security fixes need no licence change; a new
 * feature sold later is a new licence with the add-on. The server checks the
 * platform role and step-up; the signing key never reaches the browser.
 */
type Given = boolean | number | 'unlimited' | null;
type Pkg = { code: string; name: string; is_active: boolean; gives: Record<string, Given> };
type CatalogueItem = { key: string; type: 'feature' | 'usage_limit'; period: string | null };
export type IssuedLicence = {
  id: string; customer: string; package: string; addons: LicenceAddon[]; domains: string[]; updates_until: string | null;
  key_id: string; file_name: string; download_count: number; issued_by: string | null; issued_at: string;
};
type Licences = {
  can_sign: boolean; public_keys: number;
  defaults: { customer: string; package: string | null; domains: string[] };
  packages: Pkg[]; addons: CatalogueItem[]; licences: IssuedLicence[];
  /** Phase X5b: the installation's newest health report (only when its owner agreed, D9). */
  report: (Partial<HealthReport> & { received_at: string; overall: string }) | null;
};

export default function StoreLicenceCard({ storeId }: { storeId: string }) {
  const base = `/super-admin/stores/${storeId}/licences`;
  const state = useApi<{ data: Licences }>(base);
  const canIssue = useAccess().platformCan('stores');
  const [issuing, setIssuing] = useState(false);
  const { busy, run } = useAction();

  const download = (l: IssuedLicence) => run(`download:${l.id}`, () => downloadFile(`${base}/${l.id}/download`, {}, l.file_name)).then(() => state.reload());

  return (
    <QueryState state={state} lines={3}>
      {({ data }) => {
        const packageName = (code: string) => data.packages.find((p) => p.code === code)?.name ?? code;
        const columns: Column<IssuedLicence>[] = [
          { key: 'issued', header: 'Issued', priority: true, render: (l) => <span>{formatDateTime(l.issued_at, 'UTC')}<span className="block text-xs text-slate-500">{l.issued_by ?? 'Umar Techy team (command line)'}</span></span> },
          {
            key: 'gives', header: 'Gives', render: (l) => (
              <span className="text-sm">
                <span className="font-medium text-slate-900">{packageName(l.package)}</span>
                {l.addons.length > 0 && <span className="block text-xs text-slate-600">+ {l.addons.map(addonText).join(', ')}</span>}
              </span>
            ),
          },
          { key: 'domains', header: 'Domains', render: (l) => <span className="text-sm">{l.domains.length > 0 ? l.domains.join(', ') : <span className="text-slate-500">None named</span>}</span> },
          {
            key: 'actions', header: 'Actions', srOnlyHeader: true, align: 'right', priority: true,
            render: (l) => canIssue && <Button size="sm" busy={busy === `download:${l.id}`} onClick={() => download(l)}>Download</Button>,
          },
        ];

        return (
          <Card
            title="Licence"
            icon="shieldCheck"
            description="The signed licence the store’s own server checks, offline: its package, add-ons sold on top, and its domains. Fixes need no new licence; a feature sold later does."
            actions={canIssue && data.can_sign ? <Button variant="primary" onClick={() => setIssuing(true)}><Icon name="plus" size={16} /> Issue a licence</Button> : undefined}
          >
            <div className="space-y-4">
              {!data.can_sign && (
                <p className="flex gap-2 rounded-lg bg-amber-50 p-3 text-sm text-amber-900">
                  <Icon name="alert" size={16} className="mt-0.5 flex-none" />
                  <span>Licences cannot be signed yet: the platform has no signing key. The owner runs <code className="font-mono">php artisan licence:keygen</code> once on the platform server, puts the private key in its .env and the public key in config/licence.php.</span>
                </p>
              )}
              {data.can_sign && data.public_keys === 0 && (
                <p className="flex gap-2 rounded-lg bg-amber-50 p-3 text-sm text-amber-900">
                  <Icon name="alert" size={16} className="mt-0.5 flex-none" />
                  <span>The release has no public key yet (config/licence.php), so installations cannot check a licence. Add the key line from <code className="font-mono">licence:keygen</code> and release.</span>
                </p>
              )}
              {data.licences.length > 0 ? (
                <>
                  <p className="flex items-center gap-2 text-sm text-slate-700">
                    <Badge tone="green">Latest</Badge>
                    {packageName(data.licences[0].package)}{data.licences[0].addons.length > 0 ? ` + ${data.licences[0].addons.length} add-on${data.licences[0].addons.length === 1 ? '' : 's'}` : ''} · {updatesText(data.licences[0].updates_until)}
                  </p>
                  <DataTable caption="Licences issued for this store" columns={columns} rows={data.licences} rowKey={(l) => l.id} empty={null} />
                </>
              ) : (
                <p className="text-sm text-slate-600">No licence issued yet. Issue one when the store goes to its own server; send the file with the release.</p>
              )}
              <section aria-labelledby="installation-report" className="border-t border-slate-200 pt-4">
                <h3 id="installation-report" className="flex items-center gap-2 text-sm font-semibold text-slate-900"><Icon name="activity" size={16} className="text-teal-600" />Health report from the installation</h3>
                {data.report ? (
                  <div className="mt-3 space-y-3">
                    <p className="text-xs text-slate-500">Received {formatDateTime(data.report.received_at, 'UTC')} (UTC). Sent by the store’s own server, identified by its licence.</p>
                    <ReportSummary report={data.report} />
                  </div>
                ) : (
                  <p className="mt-1 text-sm text-slate-600">No report yet. The store’s owner turns the daily health report on in Licence &amp; support on their server.</p>
                )}
              </section>
            </div>
            {issuing && <IssueDialog base={base} data={data} onClose={() => setIssuing(false)} onIssued={(l) => { setIssuing(false); state.reload(); download(l); }} />}
          </Card>
        );
      }}
    </QueryState>
  );
}

type LimitDraft = { amount: string; unlimited: boolean };

function IssueDialog({ base, data, onClose, onIssued }: { base: string; data: Licences; onClose: () => void; onIssued: (l: IssuedLicence) => void }) {
  const last = data.licences[0];
  const [customer, setCustomer] = useState(last?.customer ?? data.defaults.customer);
  const [pkg, setPkg] = useState(last?.package ?? data.defaults.package ?? data.packages[0]?.code ?? '');
  const [domains, setDomains] = useState((last?.domains ?? data.defaults.domains).join('\n'));
  const [updatesUntil, setUpdatesUntil] = useState(last?.updates_until ?? '');
  const [features, setFeatures] = useState<Set<string>>(() => new Set((last?.addons ?? []).filter((a) => a.value === true).map((a) => a.key)));
  const [limits, setLimits] = useState<Record<string, LimitDraft>>(() =>
    Object.fromEntries((last?.addons ?? []).filter((a) => a.value !== true).map((a) => [a.key, { amount: a.value === 'unlimited' ? '' : String(a.value), unlimited: a.value === 'unlimited' }])),
  );
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  const gives = useMemo(() => data.packages.find((p) => p.code === pkg)?.gives ?? {}, [data.packages, pkg]);
  const featureItems = data.addons.filter((a) => a.type === 'feature');
  const limitItems = data.addons.filter((a) => a.type === 'usage_limit');

  const addons = (): LicenceAddon[] => [
    ...[...features].filter((key) => gives[key] !== true).map((key) => ({ key, value: true as const })),
    // Only limits the package sets: one it does not set is no limit, nothing to raise.
    ...Object.entries(limits).filter(([key]) => typeof gives[key] === 'number').flatMap(([key, d]): LicenceAddon[] => (d.unlimited ? [{ key, value: 'unlimited' }] : d.amount.trim() !== '' ? [{ key, value: Number(d.amount) }] : [])),
  ];

  async function submit(event: FormEvent) {
    event.preventDefault();
    const bad = Object.entries(limits).filter(([key]) => typeof gives[key] === 'number').filter(([, d]) => !d.unlimited && d.amount.trim() !== '' && !/^[1-9]\d*$/.test(d.amount.trim()));
    if (bad.length > 0) {
      setError(`Give a whole number from 1 for: ${bad.map(([k]) => labelFor(USAGE_LABELS, k)).join(', ')} — or leave it empty.`);

      return;
    }
    setBusy(true);
    setError(null);
    try {
      const body = {
        customer, package: pkg, addons: addons(), updates_until: updatesUntil.trim() || null,
        domains: domains.split(/[\s,]+/).map((d) => d.trim()).filter(Boolean),
      };
      const made = await adminFetch<{ data: IssuedLicence }>(base, { method: 'POST', body });
      toast.success('The licence is issued. Its file is downloading.');
      onIssued(made.data);
    } catch (e) {
      if (!wasCancelled(e)) setError(adminErrorMessage(e));
    } finally {
      setBusy(false);
    }
  }

  const givenText = (value: Given) => (typeof value === 'number' ? value.toLocaleString() : 'no limit'); // a limit the package does not set is no limit

  return (
    <Dialog open side wide title="Issue a licence" description="Signed now and kept here, so it can be downloaded again. You will be asked for your password." onClose={onClose} busy={busy}>
      <form onSubmit={submit} className="space-y-5" noValidate>
        <FormError message={error} />
        <TextField label="Licensed to" hint="The customer’s business name, as on the invoice." value={customer} onChange={setCustomer} required maxLength={190} data-autofocus />
        <SelectField label="Package" value={pkg} onChange={setPkg} options={data.packages.map((p) => ({ value: p.code, label: p.is_active ? p.name : `${p.name} (no longer offered)` }))} />
        <TextAreaField label="Domains" hint="One per line: the shop’s own addresses. The server warns when its address is not listed." rows={2} value={domains} onChange={setDomains} />

        <fieldset>
          <legend className="text-sm font-semibold text-slate-900">Extra features</legend>
          <p className="text-xs text-slate-500">Sold on top of the package. Those the package already has are ticked and cannot be added.</p>
          <div className="mt-2 grid gap-1 sm:grid-cols-2">
            {featureItems.map((f) => {
              const included = gives[f.key] === true;
              return (
                <CheckboxField
                  key={f.key}
                  label={labelFor(FEATURE_LABELS, f.key)}
                  hint={included ? 'In the package' : undefined}
                  disabled={included}
                  checked={included || features.has(f.key)}
                  onChange={(on) => setFeatures((s) => { const next = new Set(s); if (on) next.add(f.key); else next.delete(f.key); return next; })}
                />
              );
            })}
          </div>
        </fieldset>

        <fieldset>
          <legend className="text-sm font-semibold text-slate-900">Higher limits</legend>
          <p className="text-xs text-slate-500">Leave empty to keep the package’s limit. A limit only goes up, never down.</p>
          <div className="mt-2 space-y-2">
            {limitItems.map((l) => {
              const d = limits[l.key] ?? { amount: '', unlimited: false };
              const set = (patch: Partial<LimitDraft>) => setLimits((all) => ({ ...all, [l.key]: { ...d, ...patch } }));
              const noLimit = typeof gives[l.key] !== 'number';
              return (
                <div key={l.key} className="grid items-end gap-3 rounded-lg border border-slate-200 p-3 sm:grid-cols-[1fr_9rem_auto]">
                  <p className="text-sm text-slate-900">
                    {labelFor(USAGE_LABELS, l.key)}{l.period ? <span className="text-slate-500"> (per {l.period})</span> : null}
                    <span className="block text-xs text-slate-500">Package: {givenText(gives[l.key] ?? null)}</span>
                  </p>
                  <TextField label="New limit" inputMode="numeric" value={noLimit ? '' : d.amount} disabled={noLimit || d.unlimited} onChange={(amount) => set({ amount })} />
                  <CheckboxField label="Unlimited" checked={noLimit || d.unlimited} disabled={noLimit} onChange={(unlimited) => set({ unlimited })} />
                </div>
              );
            })}
          </div>
        </fieldset>

        <TextField label="Updates until" optional hint="Leave empty: every release may be installed (bug and security fixes are free). Or a release line such as 1.4." value={updatesUntil} onChange={setUpdatesUntil} maxLength={16} />

        <div className="rounded-lg bg-slate-50 p-3 text-sm text-slate-700">
          <p className="font-medium text-slate-900">The licence will give</p>
          <p>{data.packages.find((p) => p.code === pkg)?.name ?? pkg}{addons().length > 0 ? ` + ${addons().map(addonText).join(', ')}` : ', nothing extra'}</p>
        </div>

        <div className="flex justify-end gap-2">
          <Button type="button" onClick={onClose} disabled={busy}>Cancel</Button>
          <Button type="submit" variant="primary" busy={busy}><Icon name="shieldCheck" size={16} /> Sign and download</Button>
        </div>
      </form>
    </Dialog>
  );
}
