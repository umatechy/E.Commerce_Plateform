import { FEATURE_LABELS, USAGE_LABELS, labelFor } from '@/lib/labels';

/** ADR-006 §3.5 (Phase X4): what a licence says (the signed fields). */
export type LicenceAddon = { key: string; value: true | number | 'unlimited' };
export type LicenceFields = {
  format: number; licence_id: string; customer: string; store_id: number; store_name: string;
  domains: string[]; package: string; addons: LicenceAddon[]; updates_until: string | null; issued_at: string;
};

/** "Custom domain", "Products: 5,000", "Staff accounts: unlimited". */
export function addonText(addon: LicenceAddon): string {
  if (addon.value === true) return labelFor(FEATURE_LABELS, addon.key);
  const amount = addon.value === 'unlimited' ? 'unlimited' : addon.value.toLocaleString();

  return `${labelFor(USAGE_LABELS, addon.key)}: ${amount}`;
}

export function updatesText(updatesUntil: string | null): string {
  return updatesUntil === null ? 'Every release (bug and security fixes are free)' : `Releases up to ${updatesUntil}`;
}

/** ADR-006 §3.7 (Phase X5b): the Umar Techy team's access to this store (D3). */
export type SupportHistory = { from: string; until: string; ended: string | null; by: string | null };
export type SupportState = {
  available: boolean; email: string | null; on: boolean; until: string | null; durations: number[];
  account: 'ready' | 'invited' | null; last_seen_at: string | null; history: SupportHistory[]; can_change: boolean;
};

/** 24 → "24 hours", 72 → "3 days", 168 → "7 days". */
export function durationText(hours: number): string {
  if (hours % 24 === 0 && hours > 24) return `${hours / 24} days`;

  return hours === 1 ? '1 hour' : `${hours} hours`;
}

/** How a time of access ended, in words. */
export function endedText(ended: string | null): string {
  switch (ended) {
    case null: return 'Open now';
    case 'turned_off': return 'Turned off';
    case 'expired': return 'Time ran out';
    default: return 'Ended';
  }
}

/** ADR-006 §3.7 (Phase X5b): the daily health report to Umar Techy (D9). */
export type HealthReport = {
  format: number; sent_at: string; store_id: number; release: string | null; release_commit: string | null;
  php: string; database: string | null; licence_id: string | null; licence_status: string; overall: 'ok' | 'warning' | 'critical';
  checks: Record<string, string>; backup_last_verified_at: string | null; backup_age_hours: number | null;
  failed_jobs: number | null; outbox_pending: number | null; outbox_failed: number | null; log_errors_24h: number | null; disk_free_bytes: number | null;
};
export type HealthReportState = {
  consent: boolean; consent_changed_at: string | null; configured: boolean;
  last_report_at: string | null; last_report_result: 'sent' | 'failed' | null; last_report_error: string | null;
  preview: HealthReport; can_change: boolean;
};

export const OVERALL_TONE: Record<string, 'green' | 'amber' | 'red'> = { ok: 'green', warning: 'amber', critical: 'red' };
export const OVERALL_TEXT: Record<string, string> = { ok: 'All fine', warning: 'Needs a look', critical: 'Needs help now' };

/** The report's checks key ("payment_providers") as words ("Payment providers"). */
export function checkLabel(key: string): string {
  const words = key.replace(/_/g, ' ');

  return words.charAt(0).toUpperCase() + words.slice(1);
}
