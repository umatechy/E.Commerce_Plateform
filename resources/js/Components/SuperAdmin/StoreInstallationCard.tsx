import { FormEvent, useState } from 'react';
import Button from '@/Components/ui/Button';
import Badge from '@/Components/ui/Badge';
import Dialog, { ConfirmDialog } from '@/Components/ui/Dialog';
import Icon from '@/Components/ui/Icon';
import DataTable, { type Column } from '@/Components/ui/DataTable';
import { CheckboxField, FormError, SelectField, TextAreaField, TextField } from '@/Components/ui/Form';
import { Card, Details, QueryState } from '@/Components/ui/Page';
import { useApi } from '@/lib/useApi';
import { useAccess } from '@/lib/access';
import { useAction, useForm } from '@/lib/useForm';
import { adminFetch, idempotencyKey } from '@/lib/adminApi';
import { formatDate, formatDateTime } from '@/lib/datetime';
import { money, toMinor } from '@/lib/money';
import { OVERALL_TEXT, OVERALL_TONE, updatesText } from '@/lib/licence';
import {
  EVENT_LABEL, FEE_KIND_LABEL, FEE_STATUS, HOSTING_LABEL, STATUS_LABEL, totalDue,
  type Hosting, type InstallationEvent, type InstallationFee, type StoreInstallation,
} from '@/lib/installations';

/**
 * ADR-006 §3.8 (Phase X6) — Super Admin → a store → Installation: the
 * store's entry in the Installations register. What the team did on its
 * server (decision D6: the team does every update), the newest health
 * report beside it, and the fees (decision D7: the one-time fee and paid
 * changes; bug and security fixes are free). The register is "stores";
 * fees are "billing"; the server checks both.
 */
type Dialogs = 'register' | 'edit' | 'record' | 'fee' | 'retire' | { paid: InstallationFee } | { waive: InstallationFee } | null;

export default function StoreInstallationCard({ storeId }: { storeId: string }) {
  const base = `/super-admin/stores/${storeId}/installation`;
  const state = useApi<{ data: StoreInstallation }>(base);
  const access = useAccess();
  const canStores = access.platformCan('stores');
  const canBilling = access.platformCan('billing');
  const [dialog, setDialog] = useState<Dialogs>(null);
  const { busy, run } = useAction();
  const done = (next?: { data: StoreInstallation }) => {
    if (next) state.setData(next);
    setDialog(null);
  };

  return (
    <QueryState state={state} lines={3}>
      {({ data }) => {
        const i = data.installation;
        if (i === null) {
          return (
            <Card title="Installation" icon="monitor" description="The register of stores that run on their own server: where it runs, what the team put there, and its fees.">
              <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-dashed border-slate-300 p-4">
                <p className="text-sm text-slate-600">This store is not in the Installations register. Add it when its own server is being prepared.</p>
                {canStores && <Button variant="primary" onClick={() => setDialog('register')}><Icon name="plus" size={16} /> Add to the register</Button>}
              </div>
              {dialog === 'register' && <DetailsDialog base={base} data={data} onClose={() => setDialog(null)} onDone={done} />}
            </Card>
          );
        }
        const [statusText, statusTone] = STATUS_LABEL[i.status];
        const reported = data.report?.release ?? null;
        const due = totalDue(data.fees);
        const eventColumns = feeColumns(canBilling && i.status !== 'retired', (fee, kind) => setDialog(kind === 'paid' ? { paid: fee } : { waive: fee }));

        return (
          <Card
            title={<span className="flex items-center gap-2">Installation <Badge tone={statusTone}>{statusText}</Badge></span>}
            icon="monitor"
            description={`${HOSTING_LABEL[i.hosting]}${i.hosting_provider ? ` · ${i.hosting_provider}` : ''}`}
            actions={canStores && (
              <>
                {i.status !== 'retired' && <Button size="sm" variant="primary" onClick={() => setDialog('record')}>Record what was done</Button>}
                <Button size="sm" onClick={() => setDialog('edit')}>Edit</Button>
              </>
            )}
          >
            <div className="space-y-6">
              {i.problem && (
                <div className={`flex gap-3 rounded-lg p-4 text-sm ${i.problem.state === 'critical' ? 'bg-red-50 text-red-900' : 'bg-amber-50 text-amber-900'}`} role="status">
                  <Icon name="alert" size={18} className="mt-0.5 flex-none" />
                  <div className="space-y-1">
                    <p className="font-semibold">{i.problem.summary}</p>
                    <p>{i.problem.reason}</p>
                    <p>{i.problem.action}</p>
                  </div>
                </div>
              )}

              <Details
                items={[
                  { label: 'Customer', value: i.customer_name },
                  { label: 'Shop', value: <a className="text-brand-700 underline" href={`https://${i.shop_domain}`} target="_blank" rel="noreferrer noopener">{i.shop_domain}</a> },
                  { label: 'Admin', value: i.admin_url ? <a className="text-brand-700 underline" href={i.admin_url} target="_blank" rel="noreferrer noopener">{i.admin_url.replace(/^https:\/\//, '')}</a> : '—' },
                  {
                    label: 'Release on the server', value: (
                      <span>
                        <span className="font-mono">{i.release ?? '—'}</span>
                        {reported && reported !== i.release && <span className="block text-xs text-amber-800">Its last report says {reported}: record the update or check the server.</span>}
                      </span>
                    ),
                  },
                  { label: 'Installed', value: i.installed_at ? formatDate(i.installed_at, 'UTC') : 'Not yet' },
                  { label: 'Last update', value: i.last_update_at ? formatDateTime(i.last_update_at, 'UTC') : '—' },
                  { label: 'Licence', value: data.licence ? `${data.licence.package}${data.licence.addons > 0 ? ` + ${data.licence.addons} add-on${data.licence.addons === 1 ? '' : 's'}` : ''} · ${updatesText(data.licence.updates_until)}` : 'None issued' },
                  {
                    label: 'Health report', value: data.report
                      ? <span className="inline-flex flex-wrap items-center gap-2"><Badge tone={OVERALL_TONE[data.report.overall] ?? 'neutral'}>{OVERALL_TEXT[data.report.overall] ?? data.report.overall}</Badge><span className="text-xs text-slate-500">{formatDateTime(data.report.received_at, 'UTC')} UTC</span></span>
                      : i.expects_reports ? 'Expected daily; none yet' : 'Not sent (the owner has not agreed)',
                  },
                ]}
              />
              {i.notes && <p className="whitespace-pre-line rounded-md bg-slate-50 p-3 text-sm text-slate-700">{i.notes}</p>}

              <section aria-labelledby="installation-history">
                <h3 id="installation-history" className="text-sm font-semibold text-slate-900">What the team did</h3>
                {data.events.length === 0 ? (
                  <p className="mt-1 text-sm text-slate-600">Nothing recorded yet. Record the install when the store goes live on its server.</p>
                ) : (
                  <ol className="mt-3 space-y-3 border-s border-slate-200 ps-4">
                    {data.events.map((e) => <EventItem key={e.id} event={e} />)}
                  </ol>
                )}
              </section>

              <section aria-labelledby="installation-fees" className="space-y-3">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <h3 id="installation-fees" className="text-sm font-semibold text-slate-900">Fees</h3>
                  {canBilling && i.status !== 'retired' && <Button size="sm" onClick={() => setDialog('fee')}><Icon name="plus" size={14} /> Add a fee</Button>}
                </div>
                <p className="text-xs text-slate-500">The one-time fee and changes the customer asked for. Bug and security fixes are free, so an update is never a fee by itself.</p>
                {data.fees.length > 0 ? (
                  <>
                    <DataTable caption="Fees of this installation" columns={eventColumns} rows={data.fees} rowKey={(f) => f.id} empty={null} />
                    {due.length > 0 && <p className="text-sm font-medium text-amber-900">Due: {due.map((d) => money(d.amount_minor, d.currency)).join(' + ')}</p>}
                  </>
                ) : (
                  <p className="text-sm text-slate-600">No fee recorded.</p>
                )}
              </section>

              {canStores && (
                <div className="border-t border-slate-200 pt-4">
                  {i.status === 'retired'
                    ? <Button size="sm" busy={busy === 'restore'} onClick={() => run('restore', () => adminFetch<{ data: StoreInstallation }>(`${base}/reinstate`, { method: 'POST' }), { success: 'Back in the register.' }).then((r) => r && done(r))}>Bring back</Button>
                    : <Button size="sm" variant="ghost" onClick={() => setDialog('retire')}>Retire this installation</Button>}
                </div>
              )}
            </div>

            {dialog === 'edit' && <DetailsDialog base={base} data={data} onClose={() => setDialog(null)} onDone={done} />}
            {dialog === 'record' && <RecordDialog base={base} current={i.release} onClose={() => setDialog(null)} onDone={done} />}
            {dialog === 'fee' && <FeeDialog base={base} currency={data.currency} hasOneTime={data.fees.some((f) => f.kind === 'one_time' && f.status !== 'waived')} onClose={() => setDialog(null)} onDone={done} />}
            {dialog !== null && typeof dialog === 'object' && 'paid' in dialog && <PaidDialog base={base} fee={dialog.paid} onClose={() => setDialog(null)} onDone={done} />}
            <ConfirmDialog
              open={dialog !== null && typeof dialog === 'object' && 'waive' in dialog}
              title="Waive this fee?" confirmLabel="Waive" variant="danger" busy={busy === 'waive'}
              onClose={() => setDialog(null)}
              onConfirm={() => {
                if (dialog === null || typeof dialog !== 'object' || !('waive' in dialog)) return;
                void run('waive', () => adminFetch<{ data: StoreInstallation }>(`${base}/fees/${dialog.waive.id}/waive`, { method: 'POST', headers: { 'Idempotency-Key': idempotencyKey() } }), { success: 'The fee is waived.' }).then((r) => r && done(r));
              }}
            >
              {dialog !== null && typeof dialog === 'object' && 'waive' in dialog && <p>{dialog.waive.description}: {money(dialog.waive.amount_minor, dialog.waive.currency)}. The customer will not be asked for it.</p>}
            </ConfirmDialog>
            <ConfirmDialog
              open={dialog === 'retire'} title="Retire this installation?" confirmLabel="Retire" variant="danger" busy={busy === 'retire'}
              onClose={() => setDialog(null)}
              onConfirm={() => void run('retire', () => adminFetch<{ data: StoreInstallation }>(`${base}/retire`, { method: 'POST' }), { success: 'Retired.' }).then((r) => r && done(r))}
            >
              <p>For a store that no longer runs on its own server. Its history and fees stay; no more alerts come for it. It can be brought back.</p>
            </ConfirmDialog>
          </Card>
        );
      }}
    </QueryState>
  );
}

function EventItem({ event }: { event: InstallationEvent }) {
  const dot = event.kind === 'rolled_back' ? 'bg-amber-500' : event.kind === 'note' ? 'bg-slate-400' : 'bg-emerald-500';

  return (
    <li className="relative">
      <span aria-hidden="true" className={`absolute -start-[21px] top-1.5 h-2.5 w-2.5 rounded-full ring-2 ring-white ${dot}`} />
      <p className="text-sm text-slate-900">
        <span className="font-medium">{EVENT_LABEL[event.kind]}</span>
        {event.release && <> · <span className="font-mono">{event.release}</span></>}
      </p>
      {event.note && <p className="text-sm text-slate-700">{event.note}</p>}
      <p className="text-xs text-slate-500">{formatDateTime(event.happened_at, 'UTC')} UTC{event.by ? ` · ${event.by}` : ''}</p>
    </li>
  );
}

function feeColumns(canSettle: boolean, settle: (fee: InstallationFee, kind: 'paid' | 'waive') => void): Column<InstallationFee>[] {
  return [
    { key: 'what', header: 'Fee', priority: true, render: (f) => <span className="text-sm"><span className="font-medium text-slate-900">{f.description}</span><span className="block text-xs text-slate-500">{FEE_KIND_LABEL[f.kind]}{f.due_on ? ` · due ${formatDate(f.due_on, 'UTC')}` : ''}</span></span> },
    { key: 'amount', header: 'Amount', align: 'right', render: (f) => <span className="tabular-nums">{money(f.amount_minor, f.currency)}</span> },
    {
      key: 'status', header: 'Status', render: (f) => (
        <span className="text-sm">
          <Badge tone={FEE_STATUS[f.status][1]}>{FEE_STATUS[f.status][0]}</Badge>
          {f.reference && <span className="block text-xs text-slate-500">{f.reference}{f.paid_at ? ` · ${formatDate(f.paid_at, 'UTC')}` : ''}</span>}
        </span>
      ),
    },
    {
      key: 'actions', header: 'Actions', srOnlyHeader: true, align: 'right', priority: true,
      render: (f) => canSettle && f.status === 'due' && (
        <span className="inline-flex gap-2">
          <Button size="sm" onClick={() => settle(f, 'paid')}>Paid</Button>
          <Button size="sm" variant="ghost" onClick={() => settle(f, 'waive')}>Waive</Button>
        </span>
      ),
    },
  ];
}

type DetailValues = { customer_name: string; shop_domain: string; admin_url: string; hosting: Hosting; hosting_provider: string; expects_reports: boolean; notes: string };

function DetailsDialog({ base, data, onClose, onDone }: { base: string; data: StoreInstallation; onClose: () => void; onDone: (next: { data: StoreInstallation }) => void }) {
  const current = data.installation;
  const form = useForm<DetailValues>({
    customer_name: current?.customer_name ?? data.defaults.customer_name,
    shop_domain: current?.shop_domain ?? data.defaults.shop_domain,
    admin_url: current?.admin_url ?? (data.defaults.shop_domain ? `https://admin.${data.defaults.shop_domain}` : ''),
    hosting: current?.hosting ?? 'customer',
    hosting_provider: current?.hosting_provider ?? '',
    expects_reports: current?.expects_reports ?? false,
    notes: current?.notes ?? '',
  });

  async function save(event: FormEvent) {
    event.preventDefault();
    const body = { ...form.values, admin_url: form.values.admin_url.trim() || null, hosting_provider: form.values.hosting_provider.trim() || null, notes: form.values.notes.trim() || null };
    const saved = await form.submit(() => adminFetch<{ data: StoreInstallation }>(base, { method: current ? 'PUT' : 'POST', body }), current ? 'Saved.' : 'Added to the register.');
    if (saved !== undefined) onDone(saved);
  }

  return (
    <Dialog open title={current ? 'Edit the installation' : 'Add to the Installations register'} description="Where the store runs. Never write a password or key here: the team keeps those in the customer’s folder." onClose={onClose} busy={form.busy}>
      <form onSubmit={save} className="space-y-4" noValidate>
        <FormError message={form.formError} />
        <TextField label="Customer" value={form.values.customer_name} onChange={(v) => form.set('customer_name', v)} error={form.errors.customer_name} required maxLength={160} data-autofocus />
        <TextField label="Shop domain" value={form.values.shop_domain} onChange={(v) => form.set('shop_domain', v)} error={form.errors.shop_domain} required maxLength={190} hint="Without https:// — for example alitraders.pk" />
        <TextField label="Admin address" optional type="url" value={form.values.admin_url} onChange={(v) => form.set('admin_url', v)} error={form.errors.admin_url} maxLength={255} hint="https only — usually https://admin.<domain>" />
        <div className="grid gap-4 sm:grid-cols-2">
          <SelectField label="Hosting" value={form.values.hosting} onChange={(v) => form.set('hosting', v as Hosting)} error={form.errors.hosting} options={[{ value: 'customer', label: HOSTING_LABEL.customer }, { value: 'umar_techy', label: HOSTING_LABEL.umar_techy }]} />
          <TextField label="Hosting company" optional value={form.values.hosting_provider} onChange={(v) => form.set('hosting_provider', v)} error={form.errors.hosting_provider} maxLength={80} hint="For example Hostinger" />
        </div>
        <CheckboxField label="Expects a daily health report" hint="Tick when the owner has agreed to the report on their server. An alert comes when it says critical or stops." checked={form.values.expects_reports} onChange={(v) => form.set('expects_reports', v)} />
        <TextAreaField label="Notes for the team" optional value={form.values.notes} onChange={(v) => form.set('notes', v)} error={form.errors.notes} rows={3} maxLength={2000} />
        <div className="flex justify-end gap-2">
          <Button onClick={onClose} disabled={form.busy}>Cancel</Button>
          <Button type="submit" variant="primary" busy={form.busy}>{current ? 'Save' : 'Add'}</Button>
        </div>
      </form>
    </Dialog>
  );
}

function RecordDialog({ base, current, onClose, onDone }: { base: string; current: string | null; onClose: () => void; onDone: (next: { data: StoreInstallation }) => void }) {
  const form = useForm<{ kind: InstallationEvent['kind']; release: string; note: string; day: string }>({ kind: current ? 'updated' : 'installed', release: '', note: '', day: '' });
  const needsRelease = form.values.kind !== 'note';

  async function save(event: FormEvent) {
    event.preventDefault();
    const body = { kind: form.values.kind, release: needsRelease ? form.values.release.trim() : null, note: form.values.note.trim() || null, happened_at: form.values.day || null };
    const saved = await form.submit(() => adminFetch<{ data: StoreInstallation }>(`${base}/events`, { method: 'POST', body }), 'Recorded.');
    if (saved !== undefined) onDone(saved);
  }

  return (
    <Dialog open title="Record what was done" description={current ? `The server runs ${current} now.` : 'Nothing is installed yet.'} onClose={onClose} busy={form.busy}>
      <form onSubmit={save} className="space-y-4" noValidate>
        <FormError message={form.formError} />
        <SelectField
          label="What was done" value={form.values.kind} onChange={(v) => form.set('kind', v as InstallationEvent['kind'])}
          options={(['installed', 'updated', 'rolled_back', 'note'] as const).map((k) => ({ value: k, label: EVENT_LABEL[k] }))}
        />
        {needsRelease && <TextField label="Release on the server now" value={form.values.release} onChange={(v) => form.set('release', v)} error={form.errors.release} required maxLength={40} placeholder="v1.2.0" hint={form.values.kind === 'rolled_back' ? 'The release it went back to.' : 'As in the release ZIP’s name.'} />}
        <TextAreaField label="Note" optional={needsRelease} value={form.values.note} onChange={(v) => form.set('note', v)} error={form.errors.note} rows={3} maxLength={500} />
        <TextField label="Day" optional type="date" value={form.values.day} onChange={(v) => form.set('day', v)} error={form.errors.happened_at} hint="Leave empty for now." />
        <div className="flex justify-end gap-2">
          <Button onClick={onClose} disabled={form.busy}>Cancel</Button>
          <Button type="submit" variant="primary" busy={form.busy}>Record</Button>
        </div>
      </form>
    </Dialog>
  );
}

function FeeDialog({ base, currency, hasOneTime, onClose, onDone }: { base: string; currency: string; hasOneTime: boolean; onClose: () => void; onDone: (next: { data: StoreInstallation }) => void }) {
  const form = useForm<{ kind: InstallationFee['kind']; description: string; amount: string; due_on: string }>({ kind: hasOneTime ? 'change' : 'one_time', description: '', amount: '', due_on: '' });
  const [key] = useState(() => idempotencyKey());

  async function save(event: FormEvent) {
    event.preventDefault();
    const minor = toMinor(form.values.amount, currency);
    if (minor === null || minor <= 0) {
      form.setFormError('Give the amount, more than zero (for example 150000 or 1,500.50).');

      return;
    }
    const body = { kind: form.values.kind, description: form.values.description.trim(), amount_minor: minor, due_on: form.values.due_on || null };
    const saved = await form.submit(() => adminFetch<{ data: StoreInstallation }>(`${base}/fees`, { method: 'POST', body, headers: { 'Idempotency-Key': key } }), 'Fee added.');
    if (saved !== undefined) onDone(saved);
  }

  return (
    <Dialog open title="Add a fee" description="As agreed with the customer. Bug and security fixes are free." onClose={onClose} busy={form.busy}>
      <form onSubmit={save} className="space-y-4" noValidate>
        <FormError message={form.formError} />
        <SelectField
          label="Kind" value={form.values.kind} onChange={(v) => form.set('kind', v as InstallationFee['kind'])}
          options={[{ value: 'one_time', label: FEE_KIND_LABEL.one_time, disabled: hasOneTime }, { value: 'change', label: FEE_KIND_LABEL.change }]}
          hint={hasOneTime ? 'The one-time fee is already recorded.' : undefined}
        />
        <TextField label="What it is for" value={form.values.description} onChange={(v) => form.set('description', v)} error={form.errors.description} required maxLength={200} placeholder={form.values.kind === 'one_time' ? 'Store set-up and installation' : 'Wholesale price lists (add-on)'} />
        <div className="grid gap-4 sm:grid-cols-2">
          <TextField label={`Amount (${currency})`} inputMode="decimal" value={form.values.amount} onChange={(v) => form.set('amount', v)} error={form.errors.amount_minor} required />
          <TextField label="Due on" optional type="date" value={form.values.due_on} onChange={(v) => form.set('due_on', v)} error={form.errors.due_on} />
        </div>
        <div className="flex justify-end gap-2">
          <Button onClick={onClose} disabled={form.busy}>Cancel</Button>
          <Button type="submit" variant="primary" busy={form.busy}>Add fee</Button>
        </div>
      </form>
    </Dialog>
  );
}

function PaidDialog({ base, fee, onClose, onDone }: { base: string; fee: InstallationFee; onClose: () => void; onDone: (next: { data: StoreInstallation }) => void }) {
  const form = useForm({ reference: '' });
  const [key] = useState(() => idempotencyKey());

  async function save(event: FormEvent) {
    event.preventDefault();
    const saved = await form.submit(() => adminFetch<{ data: StoreInstallation }>(`${base}/fees/${fee.id}/paid`, { method: 'POST', body: form.values, headers: { 'Idempotency-Key': key } }), 'Recorded as paid.');
    if (saved !== undefined) onDone(saved);
  }

  return (
    <Dialog open title="Record the payment" description={`${fee.description}: ${money(fee.amount_minor, fee.currency)}`} onClose={onClose} busy={form.busy}>
      <form onSubmit={save} className="space-y-4" noValidate>
        <FormError message={form.formError} />
        <TextField label="Payment reference" value={form.values.reference} onChange={(v) => form.set('reference', v)} error={form.errors.reference} required maxLength={120} hint="The bank transfer or receipt number, as received." data-autofocus />
        <p className="text-xs text-slate-500">You will be asked for your password and two-step code.</p>
        <div className="flex justify-end gap-2">
          <Button onClick={onClose} disabled={form.busy}>Cancel</Button>
          <Button type="submit" variant="primary" busy={form.busy} disabled={form.values.reference.trim().length < 3}>Record as paid</Button>
        </div>
      </form>
    </Dialog>
  );
}
