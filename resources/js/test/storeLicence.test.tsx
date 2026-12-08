import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import StoreLicenceCard from '@/Components/SuperAdmin/StoreLicenceCard';
import { clearToasts } from '@/Components/ui/toast';
import { addonText } from '@/lib/licence';
import type { AuthProps } from '@/lib/access';
import { json, owner, routeFetch, setPage } from '@/test/inertiaMock';

vi.mock('@inertiajs/react', async () => (await import('@/test/inertiaMock')).inertiaMock);
const downloads = vi.hoisted(() => vi.fn(async () => undefined));
vi.mock('@/lib/download', () => ({ downloadFile: downloads }));

const BASE = '/super-admin/stores/7/licences';
const DATA = {
  can_sign: true, public_keys: 1,
  defaults: { customer: 'Ali Traders', package: 'basic', domains: ['alitraders.pk'] },
  packages: [
    { code: 'basic', name: 'Basic', is_active: true, gives: { 'loyalty.points': false, 'reports.advanced': false, max_products: 500 } },
    { code: 'business', name: 'Business', is_active: true, gives: { 'loyalty.points': false, 'reports.advanced': true } },
  ],
  addons: [
    { key: 'loyalty.points', type: 'feature', period: null },
    { key: 'reports.advanced', type: 'feature', period: null },
    { key: 'max_products', type: 'usage_limit', period: 'persistent' },
  ],
  licences: [],
};

const admin: AuthProps = { ...owner, user: { ...owner.user!, is_platform_staff: true }, platform_capabilities: ['view', 'stores'] };

beforeEach(() => setPage(admin, '/super-admin/stores/7'));
afterEach(() => {
  cleanup();
  clearToasts();
  vi.unstubAllGlobals();
  downloads.mockClear();
});

describe('Super Admin → a store → Licence (Phase X4)', () => {
  it('names add-ons the way people read them', () => {
    expect(addonText({ key: 'max_products', value: 5000 })).toMatch(/5,000$/);
    expect(addonText({ key: 'max_products', value: 'unlimited' })).toMatch(/unlimited$/);
  });

  it('says why no licence can be signed yet', async () => {
    vi.stubGlobal('fetch', routeFetch({ [BASE]: () => json(200, { data: { ...DATA, can_sign: false } }) }));
    render(<StoreLicenceCard storeId="7" />);
    await screen.findByText(/the platform has no signing key/);
    expect(screen.queryByRole('button', { name: /Issue a licence/ })).toBeNull();
  });

  it('issues only what the package does not already give, then downloads the file', async () => {
    let sent: Record<string, unknown> | null = null;
    vi.stubGlobal('fetch', routeFetch({
      [BASE]: () => json(200, { data: DATA }),
      [`POST ${BASE}`]: (_url, init) => {
        sent = JSON.parse(String(init.body));

        return json(201, { data: { id: '01JLICENCE00000000000000AB', customer: 'Ali Traders', package: 'business', addons: [], domains: ['alitraders.pk'], updates_until: null, key_id: 'abc', file_name: 'licence.json', download_count: 0, issued_by: 'GM', issued_at: '2026-12-07T10:00:00Z' } });
      },
    }));
    render(<StoreLicenceCard storeId="7" />);
    fireEvent.click(await screen.findByRole('button', { name: /Issue a licence/ }));
    const dialog = await screen.findByRole('dialog');

    // Basic: loyalty is an extra feature; 5,000 products raises the limit.
    fireEvent.click(within(dialog).getByRole('checkbox', { name: /Loyalty/i }));
    fireEvent.change(within(dialog).getByLabelText('New limit'), { target: { value: '5000' } });
    expect(within(dialog).getByText(/Basic \+ .*5,000/)).toBeTruthy();

    // Business already has advanced reports and sets no product limit: neither can be added.
    fireEvent.change(within(dialog).getByLabelText('Package'), { target: { value: 'business' } });
    expect((within(dialog).getByRole('checkbox', { name: /report/i }) as HTMLInputElement).disabled).toBe(true);
    expect((within(dialog).getByLabelText('New limit') as HTMLInputElement).disabled).toBe(true);

    fireEvent.click(within(dialog).getByRole('button', { name: /Sign and download/ }));
    await waitFor(() => expect(sent).not.toBeNull());
    expect(sent).toEqual({ customer: 'Ali Traders', package: 'business', addons: [{ key: 'loyalty.points', value: true }], updates_until: null, domains: ['alitraders.pk'] });
    await waitFor(() => expect(downloads).toHaveBeenCalledWith(`${BASE}/01JLICENCE00000000000000AB/download`, {}, 'licence.json'));
  });

  it('refuses a limit that is not a whole number before asking the server', async () => {
    const fetch = routeFetch({ [BASE]: () => json(200, { data: DATA }) });
    vi.stubGlobal('fetch', fetch);
    render(<StoreLicenceCard storeId="7" />);
    fireEvent.click(await screen.findByRole('button', { name: /Issue a licence/ }));
    const dialog = await screen.findByRole('dialog');
    fireEvent.change(within(dialog).getByLabelText('New limit'), { target: { value: '12.5' } });
    fireEvent.click(within(dialog).getByRole('button', { name: /Sign and download/ }));
    expect(await within(dialog).findByText(/Give a whole number from 1/)).toBeTruthy();
    expect(fetch).toHaveBeenCalledTimes(1); // only the first load
  });
});
