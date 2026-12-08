import type { Tone } from '@/Components/ui/Badge';
import type { HealthReport } from '@/lib/licence';

/** ADR-006 §3.8 (Phase X6): the Installations register on the platform. */
export type Hosting = 'umar_techy' | 'customer';
export type InstallationStatus = 'preparing' | 'live' | 'retired';
export type ReportSummary = Partial<HealthReport> & { received_at: string; overall: string };
export type LicenceSummary = { id: string; package: string; addons: number; updates_until: string | null; issued_at: string };
export type Money = { currency: string; amount_minor: number };

export type InstallationSummary = {
  id: string; store_id: number; store_name: string; customer_name: string; shop_domain: string; admin_url: string | null;
  hosting: Hosting; hosting_provider: string | null; status: InstallationStatus; release: string | null;
  installed_at: string | null; last_update_at: string | null; retired_at: string | null; expects_reports: boolean;
};
export type InstallationRow = InstallationSummary & {
  report: ReportSummary | null; licence: LicenceSummary | null; problem: 'critical' | 'silent' | null; fees_due: Money[];
};
export type InstallationProblem = { state: 'critical' | 'silent'; summary: string; reason: string; action: string };
export type InstallationEvent = { id: number; kind: 'installed' | 'updated' | 'rolled_back' | 'note'; release: string | null; note: string | null; happened_at: string; by: string | null };
export type InstallationFee = {
  id: string; kind: 'one_time' | 'change'; description: string; amount_minor: number; currency: string; status: 'due' | 'paid' | 'waived';
  due_on: string | null; paid_at: string | null; reference: string | null; recorded_by: string | null; created_at: string;
};
export type StoreInstallation = {
  installation: (InstallationSummary & { notes: string | null; created_by: string | null; problem: InstallationProblem | null }) | null;
  defaults: { customer_name: string; shop_domain: string };
  report: ReportSummary | null; licence: LicenceSummary | null;
  events: InstallationEvent[]; fees: InstallationFee[]; currency: string;
};

export const HOSTING_LABEL: Record<Hosting, string> = { umar_techy: 'Umar Techy hosting', customer: 'Customer’s own hosting' };
export const STATUS_LABEL: Record<InstallationStatus, [string, Tone]> = { preparing: ['Preparing', 'blue'], live: ['Live', 'green'], retired: ['Retired', 'neutral'] };
export const EVENT_LABEL: Record<InstallationEvent['kind'], string> = { installed: 'Installed', updated: 'Updated', rolled_back: 'Rolled back', note: 'Note' };
export const FEE_KIND_LABEL: Record<InstallationFee['kind'], string> = { one_time: 'One-time fee', change: 'Paid change' };
export const FEE_STATUS: Record<InstallationFee['status'], [string, Tone]> = { due: ['Due', 'amber'], paid: ['Paid', 'green'], waived: ['Waived', 'neutral'] };
export const PROBLEM_LABEL: Record<'critical' | 'silent', string> = { critical: 'Reports critical', silent: 'Stopped reporting' };

/** "v1.2.0" when every installation runs the newest release a register shows, or how far behind one is. */
export function isBehind(release: string | null, newest: string | null): boolean {
  if (release === null || newest === null) return false;

  return release.localeCompare(newest, undefined, { numeric: true }) < 0;
}

/** Due fees, added up per currency. */
export function totalDue(fees: InstallationFee[]): Money[] {
  const sums = new Map<string, number>();
  fees.filter((f) => f.status === 'due').forEach((f) => sums.set(f.currency, (sums.get(f.currency) ?? 0) + f.amount_minor));

  return [...sums].map(([currency, amount_minor]) => ({ currency, amount_minor }));
}
