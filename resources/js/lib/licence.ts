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
