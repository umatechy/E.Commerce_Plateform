import { useState } from 'react';
import Button from '@/Components/ui/Button';
import Badge from '@/Components/ui/Badge';
import Icon from '@/Components/ui/Icon';
import { SwitchField } from '@/Components/ui/Form';
import { Card, Details, QueryState } from '@/Components/ui/Page';
import { toast } from '@/Components/ui/toast';
import { useApi } from '@/lib/useApi';
import { adminErrorMessage, adminFetch, wasCancelled } from '@/lib/adminApi';
import { formatDateTime } from '@/lib/datetime';
import { formatBytes } from '@/lib/backups';
import {
  checkLabel, durationText, endedText, OVERALL_TEXT, OVERALL_TONE,
  type HealthReport, type HealthReportState, type SupportState,
} from '@/lib/licence';

/**
 * ADR-006 §3.7 (Phase X5b) — the owner lets the Umar Techy team into this
 * store's admin for a set time (D3). The team signs in with its own
 * account (never the owner's password), takes no seat, and is signed out
 * when the time runs out or the owner turns it off. Everything it does is
 * in the audit log under its own name.
 */
export function SupportAccessCard() {
  const state = useApi<{ data: SupportState }>('/store/support-access');

  return (
    <QueryState state={state} lines={4}>
      {({ data }) => <SupportAccessView support={data} onChange={(next) => state.setData({ data: next })} />}
    </QueryState>
  );
}

export function SupportAccessView({ support, onChange }: { support: SupportState; onChange: (next: SupportState) => void }) {
  const [hours, setHours] = useState<number>(support.durations[0] ?? 24);
  const [busy, setBusy] = useState<'on' | 'off' | null>(null);
  const [error, setError] = useState<string | null>(null);

  async function change(kind: 'on' | 'off') {
    setBusy(kind);
    setError(null);
    try {
      const body = await adminFetch<{ data: SupportState }>('/store/support-access', kind === 'on' ? { method: 'POST', body: { hours } } : { method: 'DELETE' });
      onChange(body.data);
      toast.success(kind === 'off' ? 'Support access is off. The team was signed out.' : support.on ? 'Support access is longer now.' : 'The Umar Techy team can sign in now.');
    } catch (e) {
      if (!wasCancelled(e)) setError(adminErrorMessage(e));
    } finally {
      setBusy(null);
    }
  }

  return (
    <Card
      title={<span className="flex items-center gap-2"><Icon name="lifebuoy" size={20} className="text-teal-600" />Support access for Umar Techy</span>}
      description="When you need help, let the Umar Techy team sign in to this admin for a set time. They use their own account, never your password. It ends by itself."
      actions={support.on ? <Badge tone="green">On</Badge> : <Badge>Off</Badge>}
    >
      <div className="space-y-5">
        {!support.available ? (
          <p className="rounded-md bg-slate-50 p-3 text-sm text-slate-700">Support access is not set up on this server yet. The Umar Techy team sets it up when they install or update the store.</p>
        ) : support.on ? (
          <div className="rounded-lg border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-950" role="status">
            <p className="font-semibold">The team can sign in until {support.until ? formatDateTime(support.until) : '—'}.</p>
            <p className="mt-1">
              {support.account === 'ready'
                ? <>Their account <span className="font-medium">{support.email}</span> is active as Administrator.</>
                : <>An invitation went to <span className="font-medium">{support.email}</span>. They sign in from it as Administrator.</>}
              {' '}{support.last_seen_at ? `Last in the admin: ${formatDateTime(support.last_seen_at)}.` : 'They have not signed in yet.'}
            </p>
          </div>
        ) : (
          <ul className="grid gap-2 text-sm text-slate-700 sm:grid-cols-3">
            {[
              ['clock', 'Ends by itself after the time you choose.'],
              ['users', 'Takes no staff seat from your package.'],
              ['file', 'Every change they make is in the audit log.'],
            ].map(([icon, text]) => (
              <li key={text} className="flex gap-2 rounded-md bg-slate-50 p-3"><Icon name={icon as 'clock'} size={16} className="mt-0.5 flex-none text-slate-500" />{text}</li>
            ))}
          </ul>
        )}

        {error && <p className="rounded-md bg-red-50 p-3 text-sm text-red-800" role="alert">{error}</p>}

        {support.available && (support.can_change ? (
          <div className="space-y-3">
            <fieldset>
              <legend className="text-sm font-medium text-slate-800">{support.on ? 'Make it longer: from now, for' : 'How long may the team stay?'}</legend>
              <div className="mt-2 flex flex-wrap gap-2">
                {support.durations.map((h) => (
                  <label key={h} className={`cursor-pointer rounded-full px-4 py-1.5 text-sm ring-1 ring-inset transition-colors has-[:focus-visible]:outline has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-brand-600 ${hours === h ? 'bg-brand-600 text-white ring-brand-600' : 'bg-white text-slate-700 ring-slate-300 hover:bg-slate-50'}`}>
                    <input type="radio" name="support-hours" value={h} checked={hours === h} onChange={() => setHours(h)} className="sr-only" />
                    {durationText(h)}
                  </label>
                ))}
              </div>
            </fieldset>
            <div className="flex flex-wrap items-center gap-3">
              <Button variant="primary" busy={busy === 'on'} disabled={busy !== null} onClick={() => change('on')}>{support.on ? 'Make it longer' : 'Let the team in'}</Button>
              {support.on && <Button variant="danger" busy={busy === 'off'} disabled={busy !== null} onClick={() => change('off')}>Turn off now</Button>}
              {!support.on && <span className="text-xs text-slate-500">You will be asked for your password and two-step code.</span>}
            </div>
          </div>
        ) : (
          <p className="text-sm text-slate-600">Only the store owner can turn support access on or off.</p>
        ))}

        {support.history.length > 0 && (
          <section aria-labelledby="support-history">
            <h3 id="support-history" className="text-xs font-medium uppercase tracking-wide text-slate-500">Recent access</h3>
            <ul className="mt-2 divide-y divide-slate-100 text-sm">
              {support.history.map((h) => (
                <li key={h.from} className="flex flex-wrap items-center justify-between gap-2 py-2">
                  <span className="text-slate-700">{formatDateTime(h.from)} → {formatDateTime(h.until)}{h.by ? <span className="text-slate-500"> · by {h.by}</span> : null}</span>
                  <Badge tone={h.ended === null ? 'green' : 'neutral'}>{endedText(h.ended)}</Badge>
                </li>
              ))}
            </ul>
          </section>
        )}
      </div>
    </Card>
  );
}

/**
 * ADR-006 §3.7 (Phase X5b, D9) — the daily health report to Umar Techy,
 * only with the owner's consent. The owner sees exactly what would be sent
 * before agreeing; it has no customers, orders, names or addresses.
 */
export function HealthReportCard() {
  const state = useApi<{ data: HealthReportState }>('/store/health-report');

  return (
    <QueryState state={state} lines={4}>
      {({ data }) => <HealthReportView report={data} onChange={(next) => state.setData({ data: next })} onSent={state.reload} />}
    </QueryState>
  );
}

export function HealthReportView({ report, onChange, onSent }: { report: HealthReportState; onChange: (next: HealthReportState) => void; onSent: () => void }) {
  const [busy, setBusy] = useState<'consent' | 'send' | null>(null);
  const [error, setError] = useState<string | null>(null);

  async function setConsent(consent: boolean) {
    setBusy('consent');
    setError(null);
    try {
      const body = await adminFetch<{ data: HealthReportState }>('/store/health-report', { method: 'PUT', body: { consent } });
      onChange(body.data);
      toast.success(consent ? 'Thank you. The health report goes once a day.' : 'The health report is stopped. Nothing more is sent.');
    } catch (e) {
      if (!wasCancelled(e)) setError(adminErrorMessage(e));
    } finally {
      setBusy(null);
    }
  }

  async function sendNow() {
    setBusy('send');
    setError(null);
    try {
      await adminFetch('/store/health-report/send', { method: 'POST' });
      toast.success('The report was sent to Umar Techy.');
    } catch (e) {
      if (!wasCancelled(e)) setError(adminErrorMessage(e));
    } finally {
      setBusy(null);
      onSent();
    }
  }

  return (
    <Card
      title={<span className="flex items-center gap-2"><Icon name="activity" size={20} className="text-teal-600" />Health report to Umar Techy</span>}
      description="Once a day this server can tell Umar Techy how it is doing, so the team sees a problem (a failed backup, a full disk) early. It never has your customers, orders, names or addresses. Nothing is sent unless you agree."
      actions={report.consent ? <Badge tone="green">On</Badge> : <Badge>Off</Badge>}
    >
      <div className="space-y-5">
        <SwitchField
          label="Send the daily health report"
          hint={report.can_change ? (report.consent_changed_at ? `Last changed ${formatDateTime(report.consent_changed_at)}.` : 'You can stop it at any time.') : 'Only the store owner decides this.'}
          checked={report.consent}
          disabled={!report.can_change || busy !== null}
          onChange={setConsent}
        />
        {!report.configured && (
          <p className="flex gap-2 rounded-md bg-amber-50 p-3 text-sm text-amber-900"><Icon name="alert" size={16} className="mt-0.5 flex-none" />This server has no report address yet, so nothing can be sent even when this is on. The Umar Techy team sets it.</p>
        )}
        {error && <p className="rounded-md bg-red-50 p-3 text-sm text-red-800" role="alert">{error}</p>}

        {report.last_report_at && (
          <div className="flex flex-wrap items-center gap-2 text-sm">
            <span className="text-slate-600">Last report:</span>
            <span className="text-slate-800">{formatDateTime(report.last_report_at)}</span>
            <Badge tone={report.last_report_result === 'sent' ? 'green' : 'red'}>{report.last_report_result === 'sent' ? 'Sent' : 'Not sent'}</Badge>
            {report.last_report_error && <span className="w-full text-xs text-red-700">{report.last_report_error}</span>}
          </div>
        )}
        {report.consent && report.configured && report.can_change && (
          <Button variant="secondary" busy={busy === 'send'} disabled={busy !== null} onClick={sendNow}>Send now</Button>
        )}

        <details className="group rounded-lg border border-slate-200">
          <summary className="flex cursor-pointer items-center justify-between gap-2 px-4 py-3 text-sm font-medium text-slate-800">
            What is sent (today’s report)
            <Icon name="chevronDown" size={16} className="text-slate-500 transition-transform group-open:rotate-180 motion-reduce:transition-none" />
          </summary>
          <div className="space-y-4 border-t border-slate-200 p-4">
            <ReportSummary report={report.preview} />
            <details>
              <summary className="cursor-pointer text-xs font-medium text-slate-600">Show the exact data</summary>
              <pre className="mt-2 max-h-72 overflow-auto rounded-md bg-slate-900 p-3 text-xs leading-relaxed text-slate-100">{JSON.stringify(report.preview, null, 2)}</pre>
            </details>
          </div>
        </details>
      </div>
    </Card>
  );
}

/** The report in words; also on Super Admin beside the store's licence. */
export function ReportSummary({ report }: { report: Partial<HealthReport> & { overall?: string } }) {
  const count = (n: number | null | undefined) => (n === null || n === undefined ? '—' : n.toLocaleString());
  const checks = Object.entries(report.checks ?? {});

  return (
    <div className="space-y-4">
      <Details
        items={[
          { label: 'Overall', value: report.overall ? <Badge tone={OVERALL_TONE[report.overall] ?? 'neutral'}>{OVERALL_TEXT[report.overall] ?? report.overall}</Badge> : '—' },
          ...(report.release !== undefined ? [{ label: 'Release', value: report.release ?? '—' }] : []),
          ...(report.php !== undefined ? [{ label: 'PHP', value: report.php }] : []),
          ...(report.database !== undefined ? [{ label: 'Database', value: report.database ?? '—' }] : []),
          ...(report.licence_status !== undefined ? [{ label: 'Licence', value: checkLabel(report.licence_status) }] : []),
          { label: 'Last backup', value: report.backup_age_hours === null || report.backup_age_hours === undefined ? 'None checked yet' : `${report.backup_age_hours.toLocaleString()} hours ago` },
          { label: 'Failed jobs', value: count(report.failed_jobs) },
          { label: 'Errors in the log (24 h)', value: count(report.log_errors_24h) },
          { label: 'Free disk', value: formatBytes(report.disk_free_bytes ?? null) },
        ]}
      />
      {checks.length > 0 && (
        <ul className="flex flex-wrap gap-2" aria-label="Checks">
          {checks.map(([key, status]) => (
            <li key={key}><Badge tone={OVERALL_TONE[status] ?? 'neutral'}>{checkLabel(key)}: {OVERALL_TEXT[status] ?? status}</Badge></li>
          ))}
        </ul>
      )}
    </div>
  );
}
