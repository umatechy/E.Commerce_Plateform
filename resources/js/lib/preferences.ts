/**
 * UI-20 — the admin theme colour and language follow the user to every
 * device: a change is saved with the account (PUT /api/v1/auth/preferences)
 * as well as on this browser. Saving is best effort; the change already
 * applies here even when the request fails (for example signed out).
 */
export type AdminPreferences = { theme?: string; language?: string; mode?: string; saved_views?: Record<string, { name: string; query: string }[]> };

export function savePreference(preference: AdminPreferences): void {
  // Loaded when first needed: the theme is applied on every page, the
  // storefront included, which never saves a preference (Phase X7).
  import('./adminApi')
    .then(({ adminFetch }) => adminFetch('/auth/preferences', { method: 'PUT', body: preference }))
    .catch(() => undefined);
}
