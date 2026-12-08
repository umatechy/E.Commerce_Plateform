import { FormEvent, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import AdminPage from '@/Components/AdminPage';
import Button from '@/Components/ui/Button';
import Badge from '@/Components/ui/Badge';
import Icon from '@/Components/ui/Icon';
import { FormError } from '@/Components/ui/Form';
import { Card, Details, QueryState } from '@/Components/ui/Page';
import { toast } from '@/Components/ui/toast';
import { useApi } from '@/lib/useApi';
import { adminErrorMessage, adminFetch, wasCancelled } from '@/lib/adminApi';
import { formatDateTime } from '@/lib/datetime';
import { addonText, updatesText, type LicenceFields } from '@/lib/licence';
import { HealthReportCard, SupportAccessCard } from '@/Components/Standalone/LicenceSupport';

/**
 * ADR-006 §3.5 (Phase X4) — Settings → Licence, on a store's own server.
 * The licence from Umar Techy: whether it is valid, the package and add-ons
 * it gives, its domains, and putting a new licence file in place. A missing
 * or invalid licence never closes the shop: the store keeps the package it
 * came with until the licence is fixed.
 *
 * Phase X5b (§3.7) adds the owner's two decisions about Umar Techy: letting
 * the team in for a set time (D3) and the daily health report (D9).
 */
type Info = {
  valid: boolean; code: string; message: string; licence: LicenceFields | null;
  warnings: string[]; package_name: string | null; package_known: boolean; release: string | null; can_install: boolean;
};

export default function Licence() {
  const state = useApi<{ data: Info }>('/store/licence');

  return (
    <AdminPage title="Licence & support" description="Your licence from Umar Techy for this store’s own server, and how the team helps you.">
      <QueryState state={state} lines={6}>
        {({ data }) => (
          <div className="space-y-6">
            <Status info={data} />
            {data.can_install && <Install onDone={state.reload} />}
          </div>
        )}
      </QueryState>
      <div className="mt-6 grid gap-6 xl:grid-cols-2">
        <SupportAccessCard />
        <HealthReportCard />
      </div>
    </AdminPage>
  );
}

function Status({ info }: { info: Info }) {
  const licence = info.licence;

  if (!info.valid) {
    return (
      <Card>
        <div className="flex gap-3">
          <Icon name="alert" size={22} className="mt-0.5 flex-none text-amber-600" />
          <div className="space-y-2 text-sm text-slate-700">
            <p className="text-base font-semibold text-slate-900">{info.code === 'missing' ? 'No licence yet' : 'The licence is not valid'}</p>
            <p>{info.message}</p>
            <p>The shop keeps running and keeps the package it came with. When Umar Techy sends the licence file, put it in place below.</p>
          </div>
        </div>
      </Card>
    );
  }

  return (
    <Card title={<span className="flex items-center gap-2"><Icon name="shieldCheck" size={20} className="text-emerald-600" />The licence is valid</span>} actions={<Badge tone="green">Valid</Badge>}>
      {licence && (
        <div className="space-y-5">
          <Details
            items={[
              { label: 'Licensed to', value: licence.customer },
              { label: 'Store', value: licence.store_name },
              { label: 'Package', value: info.package_name ?? licence.package },
              { label: 'Updates', value: updatesText(licence.updates_until) },
              { label: 'Domains', value: licence.domains.length > 0 ? licence.domains.join(', ') : 'None named' },
              { label: 'Issued', value: formatDateTime(licence.issued_at, 'UTC') },
            ]}
          />
          <section aria-labelledby="licence-addons">
            <h3 id="licence-addons" className="text-xs font-medium uppercase tracking-wide text-slate-500">Add-ons</h3>
            {licence.addons.length === 0 ? (
              <p className="mt-1 text-sm text-slate-700">None: everything in the package.</p>
            ) : (
              <ul className="mt-2 flex flex-wrap gap-2">
                {licence.addons.map((a) => (
                  <li key={a.key} className="inline-flex items-center gap-1.5 rounded-full bg-teal-50 px-3 py-1 text-sm text-teal-900 ring-1 ring-inset ring-teal-200">
                    <Icon name="plus" size={13} />{addonText(a)}
                  </li>
                ))}
              </ul>
            )}
          </section>
          {!info.package_known && <p className="rounded-md bg-amber-50 p-3 text-sm text-amber-900">This release does not have the package “{licence.package}” yet, so the store keeps the package it came with. Ask Umar Techy for the newer release.</p>}
          {info.warnings.map((w) => <p key={w} className="flex gap-2 rounded-md bg-amber-50 p-3 text-sm text-amber-900"><Icon name="alert" size={16} className="mt-0.5 flex-none" />{w}</p>)}
          <p className="text-xs text-slate-500">Licence {licence.licence_id}{info.release ? ` · this release ${info.release}` : ''}. Bug and security fixes are free; new features come as add-ons to the licence.</p>
        </div>
      )}
    </Card>
  );
}

function Install({ onDone }: { onDone: () => void }) {
  const file = useRef<HTMLInputElement>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function submit(event: FormEvent) {
    event.preventDefault();
    const chosen = file.current?.files?.[0];
    if (!chosen) {
      setError('Choose the licence file first (a .json file from Umar Techy).');

      return;
    }
    setBusy(true);
    setError(null);
    const body = new FormData();
    body.append('file', chosen);
    try {
      await adminFetch('/store/licence', { method: 'POST', body });
      toast.success('The licence is in place.');
      if (file.current) file.current.value = '';
      onDone();
      router.reload(); // the warning at the top of the admin goes away
    } catch (e) {
      if (!wasCancelled(e)) setError(adminErrorMessage(e));
    } finally {
      setBusy(false);
    }
  }

  return (
    <Card title="Put a new licence in place" description="When Umar Techy sends a new licence (a new add-on, a new domain), choose its file here. It is checked first; a file that is not this store’s is refused and the licence in place stays.">
      <form onSubmit={submit} className="space-y-4" noValidate>
        <FormError message={error} />
        <div>
          <label htmlFor="licence-file" className="block text-sm font-medium text-slate-800">Licence file</label>
          <input
            id="licence-file" ref={file} type="file" accept=".json,application/json"
            className="mt-1 block w-full text-sm text-slate-700 file:mr-3 file:rounded-md file:border-0 file:bg-slate-100 file:px-3 file:py-2 file:text-sm file:font-medium file:text-slate-800 hover:file:bg-slate-200"
          />
          <p className="mt-1 text-xs text-slate-500">You will be asked for your password and two-step code.</p>
        </div>
        <Button type="submit" variant="primary" busy={busy}>Check and install</Button>
      </form>
    </Card>
  );
}
