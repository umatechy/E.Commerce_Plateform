import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import Installations from '@/Pages/SuperAdmin/Installations';
import StoreInstallationCard from '@/Components/SuperAdmin/StoreInstallationCard';
import { clearToasts } from '@/Components/ui/toast';
import { isBehind, totalDue, type InstallationFee, type InstallationRow, type StoreInstallation } from '@/lib/installations';
import type { AuthProps } from '@/lib/access';
import { json, owner, routeFetch, setPage } from '@/test/inertiaMock';

vi.mock('@inertiajs/react', async () => (await import('@/test/inertiaMock')).inertiaMock);

const staff = (capabilities: string[]): AuthProps => ({ ...owner, user: { ...owner.user!, is_platform_staff: true }, platform_capabilities: ['view', ...capabilities] });

const ROW: InstallationRow = {
  id: '01JINSTALL0000000000000001', store_id: 7, store_name: 'Ali Traders', customer_name: 'Ali Traders', shop_domain: 'alitraders.pk', admin_url: 'https://admin.alitraders.pk',
  hosting: 'customer', hosting_provider: 'Hostinger', status: 'live', release: 'v1.1.0', installed_at: '2026-11-01T10:00:00Z', last_update_at: '2026-11-20T10:00:00Z',
  retired_at: null, expects_reports: true, report: { received_at: '2026-12-08T06:16:00Z', overall: 'critical' }, licence: null, problem: 'critical',
  fees_due: [{ currency: 'PKR', amount_minor: 15000000 }],
};
const FEE: InstallationFee = {
  id: '01JFEE00000000000000000001', kind: 'one_time', description: 'Store set-up and installation', amount_minor: 15000000, currency: 'PKR', status: 'due',
  due_on: '2026-12-31', paid_at: null, reference: null, recorded_by: 'GM', created_at: '2026-12-01T10:00:00Z',
};
const BASE = '/super-admin/stores/7/installation';
const EMPTY: StoreInstallation = { installation: null, defaults: { customer_name: 'Ali Traders', shop_domain: 'alitraders.pk' }, report: null, licence: null, events: [], fees: [], currency: 'PKR' };
const LIVE: StoreInstallation = {
  ...EMPTY,
  installation: { ...ROW, notes: null, created_by: 'GM', problem: { state: 'critical', summary: 'A store’s own server reports a critical problem', reason: 'Critical: disk.', action: 'Open the store.' } },
  report: { received_at: '2026-12-08T06:16:00Z', overall: 'critical', release: 'v1.2.0' },
  events: [{ id: 1, kind: 'installed', release: 'v1.1.0', note: null, happened_at: '2026-11-01T10:00:00Z', by: 'GM' }],
  fees: [FEE],
};

afterEach(() => {
  cleanup();
  clearToasts();
  vi.unstubAllGlobals();
});

describe('Installations register helpers (Phase X6)', () => {
  it('knows when a server is behind and adds up what is due', () => {
    expect(isBehind('v1.9.0', 'v1.10.0')).toBe(true);
    expect(isBehind('v1.10.0', 'v1.10.0')).toBe(false);
    expect(isBehind(null, 'v1.10.0')).toBe(false);
    expect(totalDue([FEE, { ...FEE, id: 'b', amount_minor: 500 }, { ...FEE, id: 'c', status: 'paid' }, { ...FEE, id: 'd', currency: 'USD', amount_minor: 100 }]))
      .toEqual([{ currency: 'PKR', amount_minor: 15000500 }, { currency: 'USD', amount_minor: 100 }]);
  });
});

describe('Super Admin → Installations (Phase X6)', () => {
  beforeEach(() => setPage(staff(['stores']), '/super-admin/installations'));

  it('lists each server with its release, report and fees due, and filters', async () => {
    const asked: string[] = [];
    vi.stubGlobal('fetch', routeFetch({
      '/super-admin/installations': (url) => {
        asked.push(url.search);

        return json(200, {
          data: [ROW, { ...ROW, id: '01JINSTALL0000000000000002', store_id: 8, customer_name: 'Sara Fabrics', shop_domain: 'sarafabrics.com', release: 'v1.2.0', problem: null, report: null, expects_reports: false, fees_due: [] }],
          meta: { counts: { live: 2, preparing: 0, problem: 1, fees_due: 1 }, releases: ['v1.2.0', 'v1.1.0'] },
        });
      },
    }));
    render(<Installations />);

    const table = await screen.findByRole('table', { name: 'Installations' });
    const ali = within(table).getByRole('link', { name: 'Ali Traders' }).closest('tr')!;
    expect(within(ali).getByText('Behind v1.2.0')).toBeTruthy();
    expect(within(ali).getByText('Reports critical')).toBeTruthy();
    expect(within(ali).getByText(/150,000/)).toBeTruthy();
    const sara = within(table).getByRole('link', { name: 'Sara Fabrics' }).closest('tr')!;
    expect(within(sara).getByText('Not agreed')).toBeTruthy();
    expect(within(sara).queryByText(/Behind/)).toBeNull();

    fireEvent.change(screen.getByLabelText('Show'), { target: { value: 'problem' } });
    await waitFor(() => expect(asked.at(-1)).toContain('attention=problem'));
  });
});

describe('Super Admin → a store → Installation (Phase X6)', () => {
  it('adds the store to the register from what the platform knows', async () => {
    setPage(staff(['stores']), '/super-admin/stores/7');
    let sent: Record<string, unknown> | null = null;
    vi.stubGlobal('fetch', routeFetch({
      [BASE]: () => json(200, { data: EMPTY }),
      [`POST ${BASE}`]: (_url, init) => {
        sent = JSON.parse(String(init.body));

        return json(201, { data: { ...LIVE, installation: { ...LIVE.installation!, status: 'preparing', problem: null }, fees: [], events: [] } });
      },
    }));
    render(<StoreInstallationCard storeId="7" />);
    fireEvent.click(await screen.findByRole('button', { name: /Add to the register/ }));
    const dialog = await screen.findByRole('dialog');
    expect((within(dialog).getByLabelText('Shop domain') as HTMLInputElement).value).toBe('alitraders.pk');
    fireEvent.change(within(dialog).getByLabelText(/Hosting company/), { target: { value: 'Hostinger' } });
    fireEvent.click(within(dialog).getByRole('button', { name: 'Add' }));
    await waitFor(() => expect(sent).not.toBeNull());
    expect(sent).toMatchObject({ customer_name: 'Ali Traders', shop_domain: 'alitraders.pk', admin_url: 'https://admin.alitraders.pk', hosting: 'customer', hosting_provider: 'Hostinger', expects_reports: false, notes: null });
    expect(await screen.findByText('Preparing')).toBeTruthy();
  });

  it('shows the problem, the history and the fees, and records a payment with its reference', async () => {
    setPage(staff(['stores', 'billing']), '/super-admin/stores/7');
    let paid: Record<string, unknown> | null = null;
    vi.stubGlobal('fetch', routeFetch({
      [BASE]: () => json(200, { data: LIVE }),
      [`POST ${BASE}/fees/${FEE.id}/paid`]: (_url, init) => {
        paid = JSON.parse(String(init.body));

        return json(200, { data: { ...LIVE, fees: [{ ...FEE, status: 'paid', reference: 'HBL 88213', paid_at: '2026-12-08T10:00:00Z' }] } });
      },
    }));
    render(<StoreInstallationCard storeId="7" />);

    expect(await screen.findByText('A store’s own server reports a critical problem')).toBeTruthy();
    expect(screen.getByText(/Its last report says v1.2.0/)).toBeTruthy();
    expect(screen.getAllByText('Installed')).toHaveLength(2); // the detail and the event
    expect(screen.getByText(/Due: /)).toBeTruthy();

    fireEvent.click(screen.getByRole('button', { name: 'Paid' }));
    const dialog = await screen.findByRole('dialog');
    const record = within(dialog).getByRole('button', { name: 'Record as paid' }) as HTMLButtonElement;
    expect(record.disabled).toBe(true);
    fireEvent.change(within(dialog).getByLabelText('Payment reference'), { target: { value: 'HBL 88213' } });
    fireEvent.click(record);
    await waitFor(() => expect(paid).toEqual({ reference: 'HBL 88213' }));
    expect(await screen.findByText(/^HBL 88213 · /)).toBeTruthy();
  });

  it('shows the register but no buttons to someone who may only look', async () => {
    setPage(staff([]), '/super-admin/stores/7');
    vi.stubGlobal('fetch', routeFetch({ [BASE]: () => json(200, { data: LIVE }) }));
    render(<StoreInstallationCard storeId="7" />);
    await screen.findByText('What the team did');
    expect(screen.queryByRole('button', { name: /Record what was done/ })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Paid' })).toBeNull();
    expect(screen.queryByRole('button', { name: /Add a fee/ })).toBeNull();
  });
});
