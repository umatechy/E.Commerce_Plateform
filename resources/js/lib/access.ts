import { usePage } from '@inertiajs/react';
import { DEFAULT_CURRENCY, SUPPORTED_CURRENCIES } from './money';

/**
 * What the signed-in user may open, as the server shared it with the
 * page (HandleInertiaRequests + AdminShellProps).
 *
 * This shapes the screen only: which menu entries and buttons appear.
 * It is never the security boundary. A hidden button changes nothing
 * about what the API allows; every call is authorized again server-side.
 */
export type AuthProps = {
  user: { id: string; name: string; email: string; is_platform_staff?: boolean; mfa_enabled?: boolean; preferences?: { theme?: string; language?: string; mode?: string; saved_views?: Partial<Record<'orders' | 'products' | 'customers', { name: string; query: string }[]>> } } | null;
  activeStore: { id: number; name: string; slug: string; status?: string; retention_ends_at?: string | null } | null;
  timezone?: string | null;
  mfa_enrollment_required?: boolean;
  permissions?: string[];
  is_owner?: boolean;
  features?: Record<string, boolean>;
  package?: { code: string; name: string } | null;
  stores?: { id: number; name: string }[];
  currency?: string | null;
  /** The currencies the platform offers (owner decision 2026-10-03). */
  currencies?: string[];
  /** Phase B52: the platform role's name and what it may do (Super Admin). */
  platform_role?: string | null;
  platform_capabilities?: string[];
  /** Phase B54: a release newer than the user has seen ("What's new"). */
  help_unseen_release?: string | null;
  /** Phase B58: this account runs an Umar Techy partner (reseller) account. */
  is_reseller?: boolean;
  /** ADR-006: the SaaS ("platform") or a store's own installation ("single"). */
  edition?: 'platform' | 'single';
  /** ADR-006 (Phase X4): on a store's own server, why its licence is not valid; null when it is. */
  licence_problem?: { code: string; message: string } | null;
};

export type Access = {
  /** True when the user holds the permission (or any of them). Store Owners hold all. */
  can: (permission: string | string[]) => boolean;
  /** true: included in the package. false: not included. undefined: the package does not mention it. */
  feature: (key: string) => boolean | undefined;
  isOwner: boolean;
  isPlatformStaff: boolean;
  /** Phase B52: whether the platform role has this capability (e.g. "security", "billing"). */
  platformCan: (capability: string) => boolean;
  platformRole: string | null;
  hasStore: boolean;
  locked: boolean;
  packageName: string | null;
  currency: string;
  /** The currencies a store may choose, the store currency first. */
  currencies: string[];
  timezone: string;
  /** Phase B58: show the partner portal. */
  isReseller: boolean;
  /** ADR-006: the Standalone Edition — one store, no Umar Techy billing, platform pages or partners. */
  singleStore: boolean;
};

export function accessFrom(auth: AuthProps): Access {
  const permissions = new Set(auth.permissions ?? []);
  const isOwner = auth.is_owner === true;

  return {
    can: (permission) => isOwner || (Array.isArray(permission) ? permission : [permission]).some((key) => permissions.has(key)),
    feature: (key) => auth.features?.[key],
    isOwner,
    isPlatformStaff: auth.user?.is_platform_staff === true,
    platformCan: (capability) => (auth.platform_capabilities ?? []).includes(capability),
    platformRole: auth.platform_role ?? null,
    hasStore: auth.activeStore !== null && auth.activeStore !== undefined,
    locked: auth.mfa_enrollment_required === true,
    packageName: auth.package?.name ?? null,
    // Pakistan first (owner decision 2026-10-03).
    currency: auth.currency ?? DEFAULT_CURRENCY,
    currencies: (auth.currencies?.length ? auth.currencies : [...SUPPORTED_CURRENCIES]),
    timezone: auth.timezone ?? 'UTC',
    isReseller: auth.is_reseller === true,
    singleStore: auth.edition === 'single',
  };
}

export function useAuth(): AuthProps {
  return usePage<{ auth: AuthProps }>().props.auth;
}

export function useAccess(): Access {
  return accessFrom(useAuth());
}
