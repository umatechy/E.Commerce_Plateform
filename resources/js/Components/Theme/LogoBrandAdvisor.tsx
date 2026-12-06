import { useEffect, useState } from 'react';
import Button from '@/Components/ui/Button';
import Badge from '@/Components/ui/Badge';
import Icon from '@/Components/ui/Icon';
import { toast } from '@/Components/ui/toast';
import { useAction } from '@/lib/useForm';
import { adminFetch } from '@/lib/adminApi';

/**
 * Phase B59 (Module 17 §5–6) — "Get theme and brand colours", under the logo.
 * The server reads the colours of the uploaded logo and answers the theme that
 * suits them and three complete colour sets (buttons, their text and hover,
 * links, background, panels, text, borders), each checked for contrast. The
 * owner picks one; it goes into the draft like any other change, so it can
 * be adjusted under "Colours and type", previewed and published.
 */
export type LogoColour = { hex: string; share: number; neutral: boolean; name: string };
export type Palette = {
  key: string; name: string; description: string; tokens: Record<string, string>; adjusted: boolean;
  checks: { label: string; ratio: number; pass: boolean }[];
};
export type ThemeFit = { key: string; name: string; tier: 'basic' | 'business' | 'premium'; included: boolean; score: number; reason: string };
export type Advice = { colours: LogoColour[]; background: string | null; brand: string; monochrome: boolean; palettes: Palette[]; themes: ThemeFit[]; recommended_theme: string | null };

/** Only a logo uploaded to the store can be read (never an outside address). */
export const isUploadedLogo = (url: string) => /^(https?:\/\/[^/]+)?\/storage\/stores\/[0-9A-Za-z]{26}\/media\/[0-9a-z]{26}\.(jpg|png)$/.test(url);

const TIER = { basic: 'Basic', business: 'Business', premium: 'Premium' } as const;

const SWATCHES: [string, string][] = [
  ['primary', 'Buttons'], ['primary_foreground', 'Button text'], ['primary_hover', 'Button, pointed at'], ['accent', 'Links'], ['secondary', 'Secondary'],
  ['background', 'Background'], ['surface', 'Panels'], ['text', 'Text'], ['muted', 'Muted text'], ['border', 'Borders'],
];

export default function LogoBrandAdvisor({ logoUrl, canEdit, onApply }: { logoUrl: string; canEdit: boolean; onApply: (theme: string | null, tokens: Record<string, string>) => void }) {
  const [advice, setAdvice] = useState<Advice | null>(null);
  const [palette, setPalette] = useState('clean');
  const [themeKey, setThemeKey] = useState<string | null>(null);
  const { busy, run } = useAction();
  const readable = isUploadedLogo(logoUrl);

  // A new logo: the old suggestions no longer belong to it.
  useEffect(() => setAdvice(null), [logoUrl]);

  if (!logoUrl) {
    return <p className="text-sm text-slate-600">Upload your logo, then press “Get theme and brand colours” to get a theme and every storefront colour matched to it.</p>;
  }

  const get = () =>
    run('advise', () => adminFetch<{ data: Advice }>('/store/theme/logo-colours', { method: 'POST', body: { logo_url: logoUrl } })).then((result) => {
      if (result) {
        setAdvice(result.data);
        setPalette('clean');
        setThemeKey(result.data.recommended_theme);
      }
    });

  const chosen = advice?.palettes.find((p) => p.key === palette) ?? advice?.palettes[0] ?? null;
  const theme = advice?.themes.find((t) => t.key === themeKey) ?? null;
  const best = advice?.themes[0] ?? null;

  return (
    <div className="rounded-2xl border border-brand-100 bg-gradient-to-br from-brand-50/70 to-white p-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="min-w-0">
          <p className="flex items-center gap-2 text-sm font-semibold text-slate-900"><Icon name="sparkles" size={16} className="text-brand-600" /> Colours from your logo</p>
          <p className="mt-0.5 text-sm text-slate-600">
            {readable ? 'Get a theme and every storefront colour — buttons, hover, links, background, text — matched to your logo.' : 'Colours are read only from a logo uploaded here. Choose the file instead of pasting an address.'}
          </p>
        </div>
        <Button variant={advice ? 'secondary' : 'primary'} disabled={!canEdit || !readable} busy={busy === 'advise'} busyLabel="Reading your logo…" onClick={() => void get()}>
          <Icon name="palette" size={16} /> {advice ? 'Read again' : 'Get theme and brand colours'}
        </Button>
      </div>

      {advice && chosen && (
        <div className="mt-5 space-y-6" aria-live="polite">
          <section aria-labelledby="logo-colours">
            <h4 id="logo-colours" className="text-xs font-semibold uppercase tracking-wide text-slate-500">Colours in your logo</h4>
            <ul className="mt-2 flex flex-wrap gap-3">
              {advice.colours.map((c) => (
                <li key={c.hex} className="flex items-center gap-2 rounded-full border border-slate-200 bg-white py-1 pe-3 ps-1 text-sm">
                  <span className="h-7 w-7 rounded-full border border-black/10" style={{ background: c.hex }} aria-hidden="true" />
                  <span className="capitalize text-slate-900">{c.name}</span>
                  <span className="font-mono text-xs text-slate-500">{c.hex}</span>
                  <span className="text-xs text-slate-500">{Math.round(c.share * 100)}%</span>
                  {c.hex === advice.brand && <Badge tone="blue">Brand colour</Badge>}
                </li>
              ))}
            </ul>
            {advice.monochrome && <p className="mt-2 text-sm text-slate-600">Your logo is black, white or grey, so the suggestions keep the storefront calm and let the logo lead.</p>}
          </section>

          <section aria-labelledby="logo-theme">
            <h4 id="logo-theme" className="text-xs font-semibold uppercase tracking-wide text-slate-500">Theme that suits it</h4>
            <div role="radiogroup" aria-labelledby="logo-theme" className="mt-2 grid gap-2 md:grid-cols-2">
              {advice.themes.slice(0, 4).map((t) => (
                <label key={t.key} className={`flex gap-3 rounded-xl border bg-white p-3 text-sm transition-colors ${themeKey === t.key ? 'border-brand-500 ring-1 ring-brand-500' : 'border-slate-200 hover:border-slate-300'} ${t.included ? 'cursor-pointer' : 'cursor-not-allowed opacity-70'}`}>
                  <input type="radio" name="logo-theme" className="mt-1" checked={themeKey === t.key} disabled={!t.included || !canEdit} onChange={() => setThemeKey(t.key)} />
                  <span className="min-w-0">
                    <span className="flex flex-wrap items-center gap-2 font-semibold text-slate-900">
                      {t.name}
                      {t.key === advice.recommended_theme && <Badge tone="green">Suggested</Badge>}
                      {!t.included && <Badge tone="neutral">{TIER[t.tier]} package</Badge>}
                    </span>
                    <span className="mt-0.5 block text-slate-600">{t.reason}</span>
                  </span>
                </label>
              ))}
            </div>
            {best && !best.included && (
              <p className="mt-2 text-sm text-slate-600">
                <strong>{best.name}</strong> would suit your logo best; it comes with the {TIER[best.tier]} package.
              </p>
            )}
          </section>

          <section aria-labelledby="logo-palette">
            <h4 id="logo-palette" className="text-xs font-semibold uppercase tracking-wide text-slate-500">Brand colours</h4>
            <div role="radiogroup" aria-labelledby="logo-palette" className="mt-2 grid gap-3 lg:grid-cols-3">
              {advice.palettes.map((p) => (
                <label key={p.key} className={`block cursor-pointer rounded-xl border bg-white p-3 transition-colors ${palette === p.key ? 'border-brand-500 ring-1 ring-brand-500' : 'border-slate-200 hover:border-slate-300'}`}>
                  <span className="flex items-center gap-2">
                    <input type="radio" name="logo-palette" checked={palette === p.key} disabled={!canEdit} onChange={() => setPalette(p.key)} />
                    <span className="text-sm font-semibold text-slate-900">{p.name}</span>
                  </span>
                  <span className="mt-1 block text-xs text-slate-600">{p.description}</span>
                  <PalettePreview tokens={p.tokens} />
                </label>
              ))}
            </div>

            <div className="mt-3 rounded-xl border border-slate-200 bg-white p-3">
              <p className="text-sm font-semibold text-slate-900">{chosen.name}: every colour</p>
              <ul className="mt-2 grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-5">
                {SWATCHES.map(([key, label]) => (
                  <li key={key} className="flex items-center gap-2 text-xs">
                    <span className="h-6 w-6 flex-none rounded-md border border-black/10" style={{ background: chosen.tokens[key] }} aria-hidden="true" />
                    <span className="min-w-0">
                      <span className="block truncate text-slate-700">{label}</span>
                      <span className="font-mono text-slate-500">{chosen.tokens[key]}</span>
                    </span>
                  </li>
                ))}
              </ul>
              <p className={`mt-3 flex items-start gap-2 text-sm ${chosen.checks.every((c) => c.pass) ? 'text-emerald-800' : 'text-amber-900'}`}>
                <Icon name={chosen.checks.every((c) => c.pass) ? 'checkCircle' : 'alert'} size={16} className="mt-0.5 flex-none" />
                <span>
                  {chosen.checks.every((c) => c.pass)
                    ? `All text is easy to read (contrast 4.5:1 or more; the lowest is ${Math.min(...chosen.checks.map((c) => c.ratio)).toFixed(1)}:1).`
                    : `Hard to read: ${chosen.checks.filter((c) => !c.pass).map((c) => `${c.label.toLowerCase()} (${c.ratio.toFixed(1)}:1)`).join(', ')}.`}
                  {chosen.adjusted && ' The button colour is a shade darker than the logo so its text can be read.'}
                </span>
              </p>
            </div>
          </section>

          <div className="flex flex-wrap items-center gap-2 border-t border-slate-200 pt-4">
            <Button
              variant="primary"
              disabled={!canEdit || !theme?.included}
              onClick={() => {
                onApply(theme?.key ?? null, chosen.tokens);
                toast.success(`${theme?.name ?? 'The theme'} with the ${chosen.name} colours is in your draft. Save, preview, then publish.`);
              }}
            >
              <Icon name="check" size={16} /> Use {theme?.name ?? 'theme'} with these colours
            </Button>
            <Button
              disabled={!canEdit}
              onClick={() => {
                onApply(null, chosen.tokens);
                toast.success(`The ${chosen.name} colours are in your draft. Your theme stays.`);
              }}
            >
              Use the colours only
            </Button>
            <p className="text-xs text-slate-500">Goes into your draft: change any colour under “Colours and type”. Customers see it after you publish.</p>
          </div>
        </div>
      )}
    </div>
  );
}

/** A small shop card in the palette's colours: what a customer would see. */
export function PalettePreview({ tokens }: { tokens: Record<string, string> }) {
  return (
    <span className="mt-3 block overflow-hidden rounded-lg border" style={{ background: tokens.background, borderColor: tokens.border, color: tokens.text }} aria-hidden="true">
      <span className="flex items-center justify-between px-3 py-2 text-xs font-semibold" style={{ background: tokens.surface, borderBottom: `1px solid ${tokens.border}` }}>
        <span>Your shop</span>
        <span style={{ color: tokens.accent }}>Sale</span>
      </span>
      <span className="block space-y-1 px-3 py-3">
        <span className="block text-sm font-semibold">Product name</span>
        <span className="block text-xs" style={{ color: tokens.muted }}>In stock · free delivery</span>
        <span className="block text-xs underline" style={{ color: tokens.accent }}>View details</span>
        <span className="flex flex-wrap gap-1.5 pt-1.5">
          <span className="rounded-md px-2.5 py-1 text-xs font-semibold" style={{ background: tokens.primary, color: tokens.primary_foreground }}>Add to cart</span>
          <span className="rounded-md px-2.5 py-1 text-xs font-semibold" style={{ background: tokens.primary_hover, color: tokens.primary_foreground }}>Pointed at</span>
          <span className="rounded-md border px-2.5 py-1 text-xs" style={{ borderColor: tokens.secondary, color: tokens.secondary }}>Secondary</span>
        </span>
      </span>
    </span>
  );
}
