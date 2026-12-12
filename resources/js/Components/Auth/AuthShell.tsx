import type { ReactNode } from 'react';
import { Head } from '@inertiajs/react';
import BrandLogo, { useBrand } from '@/Components/Brand';
import Icon, { type IconName } from '@/Components/ui/Icon';
import '@/lib/brandFonts';

/**
 * UI-1 — the frame of every sign-in page (sign in, two-step code, create a
 * store, forgot and reset password, invitations): the brand and what the
 * platform does on one side, the form on a card on the other. On a phone
 * the brand sits above the form.
 *
 * UT1: in the Umar Techy look of umartechy.com — the navy hero with blue
 * and cyan light and the full logo beside the form, Poppins headings,
 * blue-to-cyan buttons.
 */
const POINTS: { icon: IconName; title: string; text: string }[] = [
  { icon: 'wallet', title: 'Get paid your way', text: 'Cash on delivery, bank transfer, JazzCash and Easypaisa.' },
  { icon: 'language', title: 'Urdu and English', text: 'A shop your customers read in their language, right to left too.' },
  { icon: 'phone', title: 'Your shop as an app', text: 'Customers add it to their home screen, no app store needed.' },
  { icon: 'shieldCheck', title: 'Safe by design', text: 'Two-step sign-in, encrypted details and a full audit trail.' },
];

/** A faint grid behind the navy side. */
const GRID = {
  backgroundImage: 'linear-gradient(rgba(255,255,255,0.045) 1px, transparent 1px), linear-gradient(90deg, rgba(255,255,255,0.045) 1px, transparent 1px)',
  backgroundSize: '48px 48px',
};

export default function AuthShell({ title, subtitle, children, footer, wide = false }: { title: string; subtitle?: ReactNode; children: ReactNode; footer?: ReactNode; wide?: boolean }) {
  const brand = useBrand();

  return (
    <div className="ut-site flex min-h-screen bg-ut-gray">
      <Head title={`${title} · ${brand.name}`} />
      <aside className="ut-hero relative isolate hidden w-[44%] max-w-xl flex-col justify-between overflow-hidden p-10 text-white lg:flex">
        <div aria-hidden="true" className="pointer-events-none absolute inset-0 -z-10 [mask-image:radial-gradient(ellipse_at_top_left,black_20%,transparent_70%)]" style={GRID} />
        <div aria-hidden="true" className="pointer-events-none absolute -right-24 -top-24 -z-10 h-80 w-80 rounded-full bg-ut-cyan/20 blur-3xl" />
        <div aria-hidden="true" className="pointer-events-none absolute -bottom-32 -left-20 -z-10 h-96 w-96 rounded-full bg-ut-blue/20 blur-3xl" />
        <div aria-hidden="true" className="ut-nav pointer-events-none absolute inset-x-0 top-0 h-px bg-transparent shadow-none" />
        <a href="/" className="relative w-fit rounded focus:outline-none focus-visible:ring-2 focus-visible:ring-ut-cyan">
          <BrandLogo tone="light" size={38} />
        </a>
        <div className="relative motion-safe:animate-fade-in-up">
          <h2 className="max-w-md text-3xl font-extrabold leading-tight">Everything you need to sell online, <span className="ut-grad-text">in one place.</span></h2>
          <ul className="mt-8 space-y-5">
            {POINTS.map((p) => (
              <li key={p.title} className="group flex gap-4">
                <span className="flex h-10 w-10 flex-none items-center justify-center rounded-[12px] bg-ut-cyan/10 text-ut-cyan ring-1 ring-ut-cyan/30 transition-transform duration-300 group-hover:-rotate-6 group-hover:scale-110 motion-reduce:transition-none">
                  <Icon name={p.icon} />
                </span>
                <span>
                  <span className="block font-display font-semibold">{p.title}</span>
                  <span className="block text-sm text-[#a9bcd6]">{p.text}</span>
                </span>
              </li>
            ))}
          </ul>
        </div>
        <p className="relative text-xs text-[#8ea3be]">© {new Date().getFullYear()} {brand.name}</p>
      </aside>

      <main className="flex flex-1 flex-col items-center justify-center px-4 py-10 sm:px-6">
        <a href="/" className="mb-8 rounded focus:outline-none focus-visible:ring-2 focus-visible:ring-ut-blue lg:hidden">
          <BrandLogo />
        </a>
        <div className={`w-full ${wide ? 'max-w-lg' : 'max-w-md'}`}>
          <div className="rounded-[18px] border border-ut-border bg-white p-6 shadow-[0_18px_48px_-24px_rgba(11,31,58,0.45)] motion-safe:animate-fade-in-up sm:p-8">
            <h1 className="text-2xl font-bold text-ut-navy">{title}</h1>
            {subtitle && <div className="mt-2 text-sm text-ut-muted">{subtitle}</div>}
            <div className="mt-6">{children}</div>
          </div>
          {footer && <div className="mt-6 text-center text-sm text-ut-muted">{footer}</div>}
        </div>
      </main>
    </div>
  );
}

/** The input style of the sign-in pages. */
export const authInput = 'mt-1.5 block w-full rounded-[10px] border border-ut-border bg-white px-3.5 py-2.5 text-ut-ink shadow-sm transition-[border-color,box-shadow] placeholder:text-slate-400 hover:border-slate-300 focus:border-ut-blue focus:outline-none focus:ring-4 focus:ring-ut-blue/15 aria-[invalid=true]:border-red-400 motion-reduce:transition-none';
export const authButton = 'ut-btn ut-btn-primary w-full px-4 py-2.5 active:translate-y-0 disabled:cursor-not-allowed disabled:opacity-60';
export const authLink = 'font-medium text-ut-blue-text hover:text-ut-navy hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-ut-blue rounded';

export function FieldError({ id, message }: { id?: string; message?: string | null }) {
  if (!message) return null;

  return <p id={id} role="alert" className="mt-1.5 text-sm text-red-600">{message}</p>;
}

export function FormAlert({ tone = 'error', children }: { tone?: 'error' | 'info'; children: ReactNode }) {
  return (
    <p role={tone === 'error' ? 'alert' : 'status'} className={`rounded-lg border px-3.5 py-2.5 text-sm ${tone === 'error' ? 'border-red-200 bg-red-50 text-red-800' : 'border-amber-200 bg-amber-50 text-amber-900'}`}>
      {children}
    </p>
  );
}

export function Spinner() {
  return <span aria-hidden="true" className="h-4 w-4 animate-spin rounded-full border-2 border-white/40 border-t-white motion-reduce:animate-none" />;
}
