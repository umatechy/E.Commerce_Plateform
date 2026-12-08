/**
 * UI-18 — which language the admin is shown in, without the Urdu texts.
 *
 * Kept apart from lib/adminI18n (which holds the whole Urdu dictionary) so
 * that code every page loads, such as lib/datetime, can ask for the
 * language without putting the admin's dictionary in front of storefront
 * shoppers (ADR-006 §3.9, Phase X7: the storefront stays light).
 */
export type AdminLanguage = 'en' | 'ur';

const KEY = 'ut.admin-language';
const listeners = new Set<() => void>();
let current: AdminLanguage | null = null;

export function readAdminLanguage(): AdminLanguage {
  if (current !== null) return current;
  try {
    current = window.localStorage.getItem(KEY) === 'ur' ? 'ur' : 'en';
  } catch {
    current = 'en';
  }

  return current;
}

/** The admin language outside React (e.g. lib/datetime). */
export function currentAdminLanguage(): AdminLanguage {
  return typeof window === 'undefined' ? 'en' : readAdminLanguage();
}

/** Keeps the language on this browser and tells whoever listens. */
export function storeAdminLanguage(language: AdminLanguage): void {
  current = language;
  try {
    window.localStorage.setItem(KEY, language);
  } catch {
    // Storage blocked: the language still applies for this visit.
  }
  listeners.forEach((listener) => listener());
}

export function onAdminLanguageChange(listener: () => void): () => void {
  listeners.add(listener);

  return () => listeners.delete(listener);
}

/** For tests: read the language from storage again. */
export function forgetAdminLanguage(): void {
  current = null;
}
