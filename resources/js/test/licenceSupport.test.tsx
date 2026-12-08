import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { HealthReportCard, SupportAccessCard } from '@/Components/Standalone/LicenceSupport';
import StoreLicenceCard from '@/Components/SuperAdmin/StoreLicenceCard';
import { clearToasts } from '@/Components/ui/toast';
import { durationText, endedText, type HealthReport, type HealthReportState, type SupportState } from '@/lib/licence';
import type { AuthProps } from '@/lib/access';
import { json, owner, routeFetch, setPage } from '@/test/inertiaMock';

vi.mock('@inertiajs/react', async () => (await import('@/test/inertiaMock')).inertiaMock);

const OFF: SupportState = {
  available: true, email: 'support@umartechy.example', on: false, until: null, durations: [24, 72, 168],
  account: null, last_seen_at: null, history: [], can_change: true,
};
const ON: SupportState = {
  ...OFF, on: true, until: '2026-12-11T10:00:00Z', account: 'invited',
  history: [{ from: '2026-12-08T10:00:00Z', until: '2026-12-11T10:00:00Z', ended: null, by: 'Ali' }],
};
const PREVIEW: HealthReport = {
  format: 1, sent_at: '2026-12-08T06:15:00Z', store_id: 7, release: 'v1.2.0', release_commit: 'abc1234', php: '8.3.35', database: 'MySQL 8.0.40',
  licence_id: '01JLICENCE00000000000000AB', licence_status: 'valid', overall: 'warning', checks: { backups: 'warning', domains: 'ok' },
  backup_last_verified_at: null, backup_age_hours: 30, failed_jobs: 2, outbox_pending: 0, outbox_failed: 0, log_errors_24h: 4, disk_free_bytes: 5 * 1024 ** 3,
};
const REPORT: HealthReportState = {
  consent: false, consent_changed_at: null, configured: true, last_report_at: null, last_report_result: null, last_report_error: null, preview: PREVIEW, can_change: true,
};

beforeEach(() => setPage(owner, '/settings/licence'));
afterEach(() => {
  cleanup();
  clearToasts();
  vi.unstubAllGlobals();
});

describe('Licence & support → support access for Umar Techy (Phase X5b, D3)', () => {
  it('says the times the way people read them', () => {
    expect([24, 72, 168].map(durationText)).toEqual(['24 hours', '3 days', '7 days']);
    expect(endedText('turned_off')).toBe('Turned off');
    expect(endedText('expired')).toBe('Time ran out');
    expect(endedText(null)).toBe('Open now');
  });

  it('lets the owner choose how long, then turn it off', async () => {
    const sent: unknown[] = [];
    vi.stubGlobal('fetch', routeFetch({
      '/store/support-access': () => json(200, { data: OFF }),
      'POST /store/support-access': (_url, init) => {
        sent.push(JSON.parse(String(init.body)));

        return json(200, { data: ON });
      },
      'DELETE /store/support-access': () => json(200, { data: { ...OFF, history: [{ ...ON.history[0], ended: 'turned_off' }] } }),
    }));
    render(<SupportAccessCard />);

    fireEvent.click(await screen.findByRole('radio', { name: '3 days' }));
    fireEvent.click(screen.getByRole('button', { name: 'Let the team in' }));
    expect(await screen.findByText(/The team can sign in until/)).toBeTruthy();
    expect(sent).toEqual([{ hours: 72 }]);
    expect(screen.getByText(/An invitation went to/)).toBeTruthy();
    expect(screen.getByText('Open now')).toBeTruthy();

    fireEvent.click(screen.getByRole('button', { name: 'Turn off now' }));
    expect(await screen.findByText('Turned off')).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Let the team in' })).toBeTruthy();
  });

  it('only shows the state to someone who is not the owner, and explains a server without the set-up', async () => {
    vi.stubGlobal('fetch', routeFetch({ '/store/support-access': () => json(200, { data: { ...ON, can_change: false } }) }));
    render(<SupportAccessCard />);
    expect(await screen.findByText(/Only the store owner can turn support access/)).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Turn off now' })).toBeNull();
    cleanup();

    vi.stubGlobal('fetch', routeFetch({ '/store/support-access': () => json(200, { data: { ...OFF, available: false, email: null } }) }));
    render(<SupportAccessCard />);
    expect(await screen.findByText(/not set up on this server yet/)).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Let the team in' })).toBeNull();
  });
});

describe('Licence & support → health report (Phase X5b, D9)', () => {
  it('shows what would be sent before the owner agrees, and sends only after', async () => {
    const consent: unknown[] = [];
    vi.stubGlobal('fetch', routeFetch({
      '/store/health-report': () => json(200, { data: REPORT }),
      'PUT /store/health-report': (_url, init) => {
        consent.push(JSON.parse(String(init.body)));

        return json(200, { data: { ...REPORT, consent: true, consent_changed_at: '2026-12-08T10:00:00Z' } });
      },
      'POST /store/health-report/send': () => json(422, { message: 'Umar Techy could not be reached: timeout', data: { result: 'failed' } }),
    }));
    render(<HealthReportCard />);

    const toggle = await screen.findByRole('switch', { name: 'Send the daily health report' });
    expect(screen.queryByRole('button', { name: 'Send now' })).toBeNull();
    fireEvent.click(screen.getByText(/What is sent/));
    expect(screen.getByText('Needs a look')).toBeTruthy();
    expect(screen.getByText('30 hours ago')).toBeTruthy();
    expect(screen.getByText('5.0 GB')).toBeTruthy();

    fireEvent.click(toggle);
    await waitFor(() => expect(consent).toEqual([{ consent: true }]));
    fireEvent.click(await screen.findByRole('button', { name: 'Send now' }));
    expect(await screen.findByRole('alert')).toHaveProperty('textContent', 'Umar Techy could not be reached: timeout');
  });

  it('tells a manager that the owner decides, and warns when the server has no report address', async () => {
    vi.stubGlobal('fetch', routeFetch({ '/store/health-report': () => json(200, { data: { ...REPORT, can_change: false, configured: false } }) }));
    render(<HealthReportCard />);
    const toggle = (await screen.findByRole('switch', { name: 'Send the daily health report' })) as HTMLInputElement;
    expect(toggle.disabled).toBe(true);
    expect(screen.getByText('Only the store owner decides this.')).toBeTruthy();
    expect(screen.getByText(/no report address yet/)).toBeTruthy();
  });
});

describe('Super Admin → a store → Licence → health report (Phase X5b)', () => {
  const admin: AuthProps = { ...owner, user: { ...owner.user!, is_platform_staff: true }, platform_capabilities: ['view', 'stores'] };
  const BASE = '/super-admin/stores/7/licences';
  const DATA = { can_sign: true, public_keys: 1, defaults: { customer: 'Ali Traders', package: 'basic', domains: [] }, packages: [], addons: [], licences: [] };

  it('shows the newest report beside the licence, or says there is none yet', async () => {
    setPage(admin, '/super-admin/stores/7');
    vi.stubGlobal('fetch', routeFetch({ [BASE]: () => json(200, { data: { ...DATA, report: { received_at: '2026-12-08T06:16:00Z', release: 'v1.2.0', overall: 'critical', failed_jobs: 9, checks: { disk: 'critical' } } } }) }));
    render(<StoreLicenceCard storeId="7" />);
    const section = (await screen.findByText('Health report from the installation')).closest('section')!;
    expect(within(section).getByText('Needs help now')).toBeTruthy();
    expect(within(section).getByText('9')).toBeTruthy();
    expect(within(section).getByText('Disk: Needs help now')).toBeTruthy();
    cleanup();

    vi.stubGlobal('fetch', routeFetch({ [BASE]: () => json(200, { data: { ...DATA, report: null } }) }));
    render(<StoreLicenceCard storeId="7" />);
    expect(await screen.findByText(/No report yet/)).toBeTruthy();
  });
});
