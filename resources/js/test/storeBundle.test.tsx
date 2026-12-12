import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import StoreBundleCard, { type BundleExport } from '@/Components/SuperAdmin/StoreBundleCard';
import { clearToasts } from '@/Components/ui/toast';
import { json, owner, routeFetch, setPage } from '@/test/inertiaMock';

vi.mock('@inertiajs/react', async () => (await import('@/test/inertiaMock')).inertiaMock);

/** ADR-006 (X2; D-open-1, owner 2026-12-08): a moved store's copy on the platform is kept 30 days. */
afterEach(() => {
  cleanup();
  clearToasts();
  vi.unstubAllGlobals();
});

const exported: BundleExport = {
  id: 'B1', mode: 'move', file_name: 'store.utbundle', size_bytes: 2048, sha256: 'a'.repeat(64), rows: 120, files: 4, release: '1.1.0',
  created_by: 'Asad', created_at: '2026-12-12T10:00:00Z', download_count: 0, last_downloaded_at: null, expires_at: '2026-12-19T10:00:00Z', available: true,
};

const bundles = (canMove: boolean) => ({
  readiness: { ready: true, checks: [{ key: 'subscription', required: false, done: false, message: 'Subscription: ended when the store was closed here. On its own server the licence decides its package.' }] },
  can_move: canMove, keep_days: 7, moved_keep_days: 30, exports: [],
});

describe('Super Admin → its own server', () => {
  beforeEach(() => setPage({ ...owner, user: { ...owner.user!, is_platform_staff: true }, platform_capabilities: ['view', 'stores'] }, '/super-admin/stores/5'));

  it('says how long a moved store stays here, and shows the date after the move bundle is made', async () => {
    let sent: unknown = null;
    vi.stubGlobal('fetch', routeFetch({
      '/super-admin/stores/5/bundles': () => json(200, { data: bundles(true) }),
      'POST /super-admin/stores/5/bundles': (_url, init) => {
        sent = JSON.parse(String(init.body));

        return json(201, { data: { export: exported, key: 'k'.repeat(43), missing_files: [], kept_until: '2027-01-11T10:00:00Z' } });
      },
    }));
    render(<StoreBundleCard storeId="5" />);

    expect(await screen.findByText('Its copy here is then kept 30 days, then archived.')).toBeTruthy();
    // A store closed for the move: the ended subscription is advised, not blocking.
    expect(screen.getByText(/On its own server the licence decides its package/)).toBeTruthy();

    fireEvent.click(screen.getByRole('radio', { name: /Move a running store/ }));
    fireEvent.click(screen.getByRole('button', { name: /Make the bundle/ }));
    const dialog = await screen.findByRole('dialog');
    expect(sent).toEqual({ mode: 'move' });
    expect(within(dialog).getByText(/copy on the platform is kept until/).textContent).toContain('1/11/27');
  });

  it('does not offer the move, nor promise the 30 days, while the store is open here', async () => {
    vi.stubGlobal('fetch', routeFetch({ '/super-admin/stores/5/bundles': () => json(200, { data: bundles(false) }) }));
    render(<StoreBundleCard storeId="5" />);

    expect(await screen.findByText('The store is still open here. Close it under Store life first.')).toBeTruthy();
    expect(screen.queryByText(/kept 30 days/)).toBeNull();
    expect((screen.getByRole('radio', { name: /Move a running store/ }) as HTMLInputElement).disabled).toBe(true);
  });
});
