import { usePage } from '@inertiajs/react';

/**
 * UI-1 — the platform's name and logo. Both come from Super Admin →
 * Platform settings (platform.brand_name, platform.logo_url), shared with
 * every page as `brand`; without a logo address the built-in Umar Techy
 * mark below is drawn.
 */
export type Brand = { name: string; logo_url: string | null };

const FALLBACK: Brand = { name: 'Umar Techy', logo_url: null };

export function useBrand(): Brand {
  const props = usePage<{ brand?: Partial<Brand> }>().props;

  return { name: props.brand?.name || FALLBACK.name, logo_url: props.brand?.logo_url ?? null };
}

/**
 * UT1 — the built-in mark: the Umar Techy infinity of umartechy.com
 * (public/brand/ut-mark.webp, transparent, for light and dark backgrounds).
 */
export function BrandMark({ size = 36, className = '' }: { size?: number; className?: string }) {
  return <img src="/brand/ut-mark.webp" alt="" aria-hidden="true" width={size} height={size} style={{ width: size, height: size }} className={`flex-none object-contain ${className}`} />;
}

/**
 * The logo with the platform's name. `tone="light"` on dark backgrounds.
 * An uploaded logo replaces mark and name together (it usually holds both).
 * On a dark background the platform named Umar Techy shows the full logo of
 * umartechy.com (mark and wordmark, silver and blue, made for dark bars);
 * elsewhere the mark and the name.
 */
export default function BrandLogo({ size = 36, tone = 'dark', showName = true, className = '' }: { size?: number; tone?: 'dark' | 'light'; showName?: boolean; className?: string }) {
  const brand = useBrand();

  if (brand.logo_url) {
    return <img src={brand.logo_url} alt={brand.name} style={{ height: size }} className={`w-auto ${className}`} />;
  }

  if (tone === 'light' && showName && brand.name === FALLBACK.name) {
    // The logo file is 428 x 88; drawn a little taller than the mark alone so the wordmark reads.
    const height = Math.round(size * 1.15);

    return <img src="/brand/ut-logo.webp" alt={brand.name} width={Math.round((height * 428) / 88)} height={height} style={{ height }} className={`w-auto ${className}`} />;
  }

  return (
    <span className={`inline-flex items-center gap-2.5 ${className}`}>
      <BrandMark size={size} />
      {showName && (
        <span className={`font-display text-lg font-bold tracking-tight ${tone === 'light' ? 'text-white' : 'text-slate-900'}`}>{brand.name}</span>
      )}
    </span>
  );
}
