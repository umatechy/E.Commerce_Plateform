import { useState } from 'react';
import Button from '@/Components/ui/Button';
import Badge from '@/Components/ui/Badge';
import Dialog from '@/Components/ui/Dialog';
import Icon from '@/Components/ui/Icon';
import DataTable, { type Column } from '@/Components/ui/DataTable';
import { CheckboxField } from '@/Components/ui/Form';
import { Card, QueryState } from '@/Components/ui/Page';
import { toast } from '@/Components/ui/toast';
import { useApi } from '@/lib/useApi';
import { useAccess } from '@/lib/access';
import { useAction } from '@/lib/useForm';
import { adminFetch, adminErrorMessage } from '@/lib/adminApi';
import { downloadFile } from '@/lib/download';
import { formatDate, formatDateTime } from '@/lib/datetime';
import { formatBytes } from '@/lib/backups';

/**
 * ADR-006 §3.4 (Phase X2) — Super Admin → a store → "Its own server". The
 * team sees whether the store is ready to leave the platform, makes its
 * bundle (new store, or a running store moved), copies the key that is
 * shown this once, and downloads the encrypted file. The server checks the
 * platform role, step-up and readiness on every call.
 */
type Check = { key: string; required: boolean; done: boolean; message: string };
export type BundleExport = {
  id: string; mode: 'new' | 'move'; file_name: string; size_bytes: number; sha256: string; rows: number; files: number; release: string | null;
  created_by: string | null; created_at: string; download_count: number; last_downloaded_at: string | null; expires_at: string; available: boolean;
};
type Bundles = { readiness: { ready: boolean; checks: Check[] }; can_move: boolean; keep_days: number; moved_keep_days: number; exports: BundleExport[] };
type Made = { export: BundleExport; key: string; missing_files: string[]; kept_until: string | null };

const MODES = {
  new: { title: 'New store', text: 'Catalogue, pictures, look, settings, payment and delivery setup, and the team. No customers or orders: the store starts fresh on its own server.' },
  move: { title: 'Move a running store', text: 'Everything, with its customers, orders, returns and history. Close it here first, so nothing is ordered on the platform while it moves.' },
} as const;

export default function StoreBundleCard({ storeId }: { storeId: string }) {
  const base = `/super-admin/stores/${storeId}/bundles`;
  const state = useApi<{ data: Bundles }>(base);
  const access = useAccess();
  const canMake = access.platformCan('stores');
  const [mode, setMode] = useState<'new' | 'move'>('new');
  const [made, setMade] = useState<Made | null>(null);
  const { busy, run } = useAction();

  const download = (exp: BundleExport) =>
    run(`download:${exp.id}`, () => downloadFile(`${base}/${exp.id}/download`, {}, exp.file_name, 600000)).then(() => state.reload());

  const columns: Column<BundleExport>[] = [
    { key: 'made', header: 'Made', priority: true, render: (e) => <span>{formatDateTime(e.created_at, 'UTC')}<span className="block text-xs text-slate-500">{e.created_by ?? 'Umar Techy team'}</span></span> },
    { key: 'mode', header: 'Kind', render: (e) => <Badge tone={e.mode === 'move' ? 'amber' : 'blue'}>{MODES[e.mode].title}</Badge> },
    { key: 'size', header: 'Size', render: (e) => <span>{formatBytes(e.size_bytes)}<span className="block text-xs text-slate-500">{e.rows.toLocaleString()} rows, {e.files} files</span></span> },
    {
      key: 'kept', header: 'File', render: (e) => (e.available ? <span className="text-sm">Kept until {formatDate(e.expires_at, 'UTC')}{e.download_count > 0 && <span className="block text-xs text-slate-500">Downloaded {e.download_count}×</span>}</span> : <Badge tone="neutral">Removed</Badge>),
    },
    {
      key: 'actions', header: 'Actions', srOnlyHeader: true, align: 'right', priority: true,
      render: (e) => e.available && canMake && (
        <span className="flex justify-end gap-2">
          <Button size="sm" busy={busy === `download:${e.id}`} onClick={() => download(e)}>Download</Button>
          <Button size="sm" variant="ghost" busy={busy === `remove:${e.id}`} onClick={() => run(`remove:${e.id}`, () => adminFetch(`${base}/${e.id}`, { method: 'DELETE' }), { success: 'The bundle file is removed.' }).then((r) => r !== undefined && state.reload())}>Remove</Button>
        </span>
      ),
    },
  ];

  return (
    <QueryState state={state} lines={4}>
      {({ data }) => {
        const open = data.readiness.checks.filter((c) => c.required && !c.done);
        const blocked = !data.readiness.ready || (mode === 'move' && !data.can_move);

        return (
          <Card title="Its own server" description="Package this store for Umar Techy hosting or the customer’s own hosting. The file is encrypted; its key is shown once, when it is made.">
            <div className="grid gap-6 lg:grid-cols-2">
              <section aria-labelledby="bundle-ready">
                <h3 id="bundle-ready" className="flex items-center gap-2 text-sm font-semibold text-slate-900">
                  {data.readiness.ready ? <Icon name="checkCircle" size={18} className="text-emerald-600" /> : <Icon name="alert" size={18} className="text-amber-600" />}
                  {data.readiness.ready ? 'Ready to leave the platform' : `Not ready yet: ${open.length} step${open.length === 1 ? '' : 's'} left`}
                </h3>
                <ul className="mt-3 space-y-2">
                  {data.readiness.checks.map((c) => (
                    <li key={c.key} className="flex items-start gap-2 text-sm">
                      <span className={`mt-0.5 inline-flex h-5 w-5 flex-none items-center justify-center rounded-full ${c.done ? 'bg-emerald-100 text-emerald-700' : c.required ? 'bg-amber-100 text-amber-700' : 'bg-slate-100 text-slate-500'}`}>
                        <Icon name={c.done ? 'check' : c.required ? 'x' : 'question'} size={12} />
                        <span className="sr-only">{c.done ? 'Done' : 'Not done'}</span>
                      </span>
                      <span className={c.done ? 'text-slate-600' : 'text-slate-900'}>
                        {c.message} {!c.required && <span className="text-xs text-slate-500">(advised)</span>}
                      </span>
                    </li>
                  ))}
                </ul>
              </section>

              <section aria-labelledby="bundle-make">
                <h3 id="bundle-make" className="text-sm font-semibold text-slate-900">What goes in the bundle</h3>
                <div role="radiogroup" aria-labelledby="bundle-make" className="mt-3 space-y-2">
                  {(Object.keys(MODES) as ('new' | 'move')[]).map((key) => {
                    const disabled = key === 'move' && !data.can_move;
                    return (
                      <label key={key} className={`flex cursor-pointer gap-3 rounded-xl border p-3 transition-colors ${mode === key ? 'border-brand-400 bg-brand-50' : 'border-slate-200 hover:border-slate-300'} ${disabled ? 'cursor-not-allowed opacity-60' : ''}`}>
                        <input type="radio" name="bundle-mode" className="mt-1" checked={mode === key} disabled={disabled} onChange={() => setMode(key)} />
                        <span>
                          <span className="block text-sm font-semibold text-slate-900">{MODES[key].title}</span>
                          <span className="block text-sm text-slate-600">{MODES[key].text}</span>
                          {disabled && <span className="mt-1 block text-xs font-medium text-amber-700">The store is still open here. Close it under Store life first.</span>}
                          {key === 'move' && !disabled && <span className="mt-1 block text-xs text-slate-500">Its copy here is then kept {data.moved_keep_days} days, then archived.</span>}
                        </span>
                      </label>
                    );
                  })}
                </div>
                {canMake ? (
                  <Button
                    variant="primary"
                    className="mt-4"
                    disabled={blocked}
                    busy={busy === 'make'}
                    onClick={() =>
                      run('make', () => adminFetch<{ data: Made }>(base, { method: 'POST', body: { mode }, timeoutMs: 600000 }), { onError: (message) => toast.error(message) }).then((result) => {
                        if (result) {
                          setMade(result.data);
                          state.reload();
                        }
                      })
                    }
                  >
                    <Icon name="database" size={16} /> Make the bundle
                  </Button>
                ) : (
                  <p className="mt-4 text-sm text-slate-600">Your platform role may look, not make bundles.</p>
                )}
                <p className="mt-2 text-xs text-slate-500">You will be asked for your password. Bundle files are kept {data.keep_days} days, then removed.</p>
              </section>
            </div>

            {data.exports.length > 0 && (
              <div className="mt-6">
                <DataTable caption="Bundles made for this store" columns={columns} rows={data.exports} rowKey={(e) => e.id} empty={null} />
              </div>
            )}

            {made && <KeyDialog made={made} onDownload={() => download(made.export)} downloading={busy === `download:${made.export.id}`} onClose={() => setMade(null)} />}
          </Card>
        );
      }}
    </QueryState>
  );
}

function KeyDialog({ made, onDownload, downloading, onClose }: { made: Made; onDownload: () => void; downloading: boolean; onClose: () => void }) {
  const [saved, setSaved] = useState(false);
  const copy = async () => {
    try {
      await navigator.clipboard.writeText(made.key);
      toast.success('Key copied.');
    } catch (error) {
      toast.error(adminErrorMessage(error));
    }
  };

  return (
    <Dialog open title="The bundle is ready" description="Copy the key now. It is shown this once and stored nowhere: without it the bundle cannot be opened." onClose={() => saved && onClose()}>
      <div className="space-y-4">
        <div>
          <p className="text-xs font-semibold uppercase tracking-wide text-slate-500">Bundle key</p>
          <div className="mt-1 flex items-center gap-2 rounded-xl border border-slate-200 bg-slate-50 p-3">
            <code className="min-w-0 flex-1 break-all font-mono text-sm text-slate-900">{made.key}</code>
            <Button size="sm" onClick={copy}>Copy</Button>
          </div>
          <p className="mt-2 text-xs text-slate-600">Keep the key apart from the file — for example in the team’s password manager, under the customer’s name.</p>
        </div>
        <p className="text-sm text-slate-700">
          <strong>{MODES[made.export.mode].title}</strong>: {made.export.rows.toLocaleString()} rows and {made.export.files} files, {formatBytes(made.export.size_bytes)}.
        </p>
        {made.kept_until && (
          <p className="rounded-lg bg-slate-50 p-3 text-sm text-slate-700">The store’s copy on the platform is kept until {formatDate(made.kept_until, 'UTC')}, then archived. It can still be reopened here until then if the move does not go ahead.</p>
        )}
        {made.missing_files.length > 0 && (
          <p className="rounded-lg bg-amber-50 p-3 text-sm text-amber-900">{made.missing_files.length} file(s) were missing on the platform and are not in the bundle.</p>
        )}
        <CheckboxField label="I have saved the key" checked={saved} onChange={setSaved} />
        <div className="flex flex-wrap justify-end gap-2">
          <Button busy={downloading} onClick={onDownload}>Download the bundle</Button>
          <Button variant="primary" disabled={!saved} onClick={onClose}>Done</Button>
        </div>
      </div>
    </Dialog>
  );
}
