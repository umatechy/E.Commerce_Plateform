import { useRef, useState, type ReactNode } from 'react';
import { Head } from '@inertiajs/react';
import '@/lib/brandFonts';
import { useBrandMotion } from '@/lib/useBrandMotion';
import BrandLogo, { useBrand } from '@/Components/Brand';
import Icon, { type IconName } from '@/Components/ui/Icon';
import { FEATURE_LABELS } from '@/lib/labels';
import StoreRequestForm from '@/Components/Welcome/StoreRequestForm';
import { money } from '@/lib/money';

/**
 * UI-1 — the public home page of the platform's own host (signed-in users
 * get Pages/Dashboard instead, see routes/web.php): what the platform
 * does, how a store starts, the packages as Umar Techy priced them (from
 * the server; nothing here invents a price, a figure or a feature),
 * partners and answers to first questions.
 *
 * UT1: in the Umar Techy look of umartechy.com — deep-navy hero and bars
 * with a cyan glow line, Poppins headings over Inter text, blue-to-cyan
 * buttons that lift, cards whose glow follows the pointer, sections that
 * rise into view, and the team's WhatsApp always one tap away.
 */
type Plan = { code: string; name: string; price: { amount_minor: number; first_period_amount_minor?: number | null; currency: string; interval: string } | null; limits: Record<string, number | null>; features: string[]; services?: string[] };
type Props = { plans?: Plan[]; trialDays?: number; signupOpen?: boolean; contactWhatsapp?: string | null; businessCategories?: { value: string; label: string }[] };

type Feature = { icon: IconName; title: string; text: string; wide?: boolean; chips?: string[] };

const FEATURES: Feature[] = [
  { icon: 'wallet', title: 'Payments Pakistan uses', text: 'Take money the way your customers want to pay. Every payment goes straight to your own accounts.', wide: true, chips: ['Cash on delivery', 'JazzCash', 'Easypaisa', 'Bank transfer'] },
  { icon: 'truck', title: 'Shipping and COD collection', text: 'Zones, rates and tracked shipments, with the cash your courier collects followed to the rupee.' },
  { icon: 'language', title: 'Urdu and English shop', text: 'Customers shop in Urdu, right to left, or in English. Translate product and category names.' },
  { icon: 'palette', title: 'Themes you can make yours', text: 'Ready themes with your colours, fonts and home page sections. Preview before you publish.' },
  { icon: 'phone', title: 'Your shop as a phone app', text: 'Customers add your shop to their home screen and open it like an app — no app store needed.' },
  { icon: 'megaphone', title: 'Promotions and marketing', text: 'Bring customers back and reward the people who send them to you.', wide: true, chips: ['Coupons', 'Timed sales', 'Email campaigns', 'WhatsApp order updates', 'Affiliate program'] },
  { icon: 'chart', title: 'Reports that matter', text: 'Sales, products, payments and customers at a glance, in your store’s currency and time zone.', wide: true, chips: ['Sales by day', 'Best sellers', 'Payments', 'Customers'] },
  { icon: 'shieldCheck', title: 'Safe by design', text: 'Your store and your customers’ details are protected at every step.', wide: true, chips: ['Two-step sign-in', 'Encrypted details', 'Daily backups', 'Record of who did what'] },
];

const STEPS: { icon: IconName; title: string; text: string }[] = [
  { icon: 'store', title: 'Create your store', text: 'Your name, your store’s name and what you sell. Categories and filters can be set up for you.' },
  { icon: 'box', title: 'Add products and choose a look', text: 'Products with pictures, prices and stock; a theme with your logo and colours.' },
  { icon: 'cart', title: 'Start selling', text: 'Share your shop’s address, take orders on cash on delivery or online, and ship.' },
];

/** Phase S1: with sign-up closed, the Umar Techy team builds every store. */
const STEPS_BY_TEAM: { icon: IconName; title: string; text: string }[] = [
  { icon: 'chat', title: 'Tell us about your business', text: 'What you sell, your budget and your domain. We call you back.' },
  { icon: 'store', title: 'We build your store', text: 'Products, design and payments set up by our team, ready for you to check.' },
  { icon: 'globe', title: 'Your domain, your choice of hosting', text: 'Your store opens on your own domain — on Umar Techy hosting or on your own server.' },
];

const HIGHLIGHTS = ['Cash on delivery', 'JazzCash & Easypaisa', 'Urdu storefront', 'Installable app'];

/** The strip under the hero: true of every store (see FEATURES). */
const TRUST: { icon: IconName; text: string }[] = [
  { icon: 'wallet', text: 'Payments go straight to your accounts' },
  { icon: 'language', text: 'Urdu and English shop' },
  { icon: 'phone', text: 'Your shop as a phone app' },
  { icon: 'shieldCheck', text: 'Two-step sign-in, daily backups' },
];

/** Shown only when it is true of the prices on the page (see faqFor). */
const PRICING_FAQ = { q: 'How does payment for a package work?', a: 'You pay the package’s one-time price once; it includes your first year. From the second year your store renews every year at the yearly price shown with the package. You can move to a higher package from your store’s billing page.' };

function faqFor(brandName: string, oneTime: boolean): { q: string; a: string }[] {
  return [
    { q: 'Do I need a website or a developer?', a: 'No. Your store gets its own address on the platform as soon as you create it. You can connect your own domain later.' },
    ...(oneTime ? [PRICING_FAQ] : []),
    { q: `Can the ${brandName} team set up my store for me?`, a: `Yes. The ${brandName} team, or one of our partners, can create your store and send you an invitation. You accept it, choose your password and the store is yours.` },
    { q: 'Which payments can my customers use?', a: 'Cash on delivery and bank transfer from the first day. JazzCash and Easypaisa go to your own merchant account once it is connected.' },
    { q: 'Can my customers shop in Urdu?', a: 'Yes. Your shop can be offered in Urdu and English; customers choose, and Urdu is shown right to left.' },
    { q: 'Who owns my store and my data?', a: 'You do. You can download your data at any time, and close or reopen your store yourself.' },
    { q: 'Is my account safe?', a: 'Store owners sign in with two-step sign-in. Sensitive changes ask for the password again, and every change is recorded.' },
  ];
}

/**
 * How each feature a package includes is described to a buyer. Keys are the
 * package features the server sends (only built ones); a key without copy
 * here falls back to its short admin label.
 */
const FEATURE_COPY: Record<string, string> = {
  'payment.cod': 'Cash on delivery, with collection tracked to the rupee',
  'payment.online': 'Online payments with JazzCash and Easypaisa, paid into your own merchant account',
  'payment.bank_transfer': 'Bank transfer with payment confirmation',
  'promotions.basic': 'Discount codes, coupons and timed sales',
  'reviews.product': 'Verified-buyer product reviews and star ratings',
  'pwa.enabled': 'Your shop as an installable app on customers’ phones',
  'domains.custom_domain': 'Connect your own domain name',
  'customers.advanced': 'Customer groups and tags, import and export, duplicate merging',
  'marketing.basic': 'Email campaigns and customer segments',
  'affiliate.programs': 'Your own affiliate program, with commissions and payouts',
  'reports.advanced': 'Advanced sales, product and customer reports',
  'inventory.multi_warehouse': 'Stock across multiple warehouses and locations',
  'custom_roles.enabled': 'Custom staff roles with fine-grained permissions',
  'themes.business': 'The Modern business theme',
  'themes.premium': 'Premium Boutique and Bold themes',
  'integrations.api': 'Developer API and webhooks for your own systems',
  'products.variants': 'Product variants such as sizes and colours',
  'wishlist.basic': 'Customer accounts with wishlists and order history',
  'seo.basic': 'Search-engine titles, descriptions and content pages',
  'products.units_sold': 'Units sold shown on product pages',
  'homepage.advanced_sections': 'Advanced home page sections',
  'animation.advanced': 'Smooth scroll and hover effects',
  'theme.custom_css': 'Custom CSS for your own design touches',
  'layout.advanced': 'Premium page layouts',
  'homepage.reorder': 'Arrange your home page sections freely',
  'animation.premium': 'Premium, playful animations',
};

/** The package's limits in buyer's words; a limit the package does not set is not capped by the platform. */
function limitLines(limits: Record<string, number | null>): string[] {
  const lines: string[] = [];
  const at = (key: string) => (key in limits ? limits[key] : undefined);
  const products = at('max_products');
  const staff = at('max_staff_accounts');
  const orders = at('max_monthly_orders');
  const storage = at('max_storage_gb');
  if (products !== undefined) lines.push(products === null ? 'Unlimited products' : `Up to ${products.toLocaleString()} products`);
  if (staff !== undefined) lines.push(staff === null ? 'Unlimited team members' : `${staff.toLocaleString()} team members`);
  if (orders !== undefined) lines.push(orders === null ? 'Unlimited orders' : `Up to ${orders.toLocaleString()} orders a month`);
  // Storage is named only where it is capped: an unlimited-storage promise is not ours to make.
  if (typeof storage === 'number') lines.push(`${storage.toLocaleString()} GB of storage for pictures and files`);

  return lines;
}

const INTERVAL_WORDS: Record<string, string> = { monthly: '/ month', yearly: '/ year', one_time: 'one-time payment' };

const PERIOD_WORDS: Record<string, string> = { monthly: 'month', yearly: 'year' };

/** A package's features are shown up to this many, then behind "Show all". */
const FEATURES_SHOWN = 7;

const hasOneTime = (plan: Plan) => plan.price?.first_period_amount_minor !== null && plan.price?.first_period_amount_minor !== undefined;

function Price({ plan, dark }: { plan: Plan; dark: boolean }) {
  const strong = dark ? 'text-white' : 'text-ut-navy';
  const soft = dark ? 'text-[#a9bcd6]' : 'text-ut-muted';
  if (!plan.price) return <p className={`text-sm ${soft}`}>Price on request</p>;
  const { first_period_amount_minor: once, amount_minor: renewal, currency, interval } = plan.price;
  const period = PERIOD_WORDS[interval] ?? interval;

  // A one-time price that includes the first period, then the renewal price.
  if (once !== null && once !== undefined) {
    return (
      <div>
        <p className="flex flex-wrap items-baseline gap-x-2">
          <span className={`font-display text-4xl font-extrabold tracking-tight ${strong}`}>{money(once, currency)}</span>
          <span className={`text-sm font-medium ${soft}`}>one-time payment</span>
        </p>
        <p className={`mt-3 rounded-[10px] px-3 py-2 text-sm ${dark ? 'bg-white/10 text-[#cfe6ff]' : 'bg-brand-50 text-ut-navy'}`}>Includes the first {period}, then {money(renewal, currency)} / {period} renewal</p>
      </div>
    );
  }

  return (
    <p className="flex flex-wrap items-baseline gap-x-2">
      <span className={`font-display text-4xl font-extrabold tracking-tight ${strong}`}>{money(plan.price.amount_minor, plan.price.currency)}</span>
      <span className={`text-sm font-medium ${soft}`}>{INTERVAL_WORDS[plan.price.interval] ?? `/ ${plan.price.interval}`}</span>
    </p>
  );
}

function Line({ children, strong = false, dark = false }: { children: string; strong?: boolean; dark?: boolean }) {
  return (
    <li className="flex gap-3">
      <span className={`mt-0.5 flex h-5 w-5 flex-none items-center justify-center rounded-full ${dark ? 'bg-ut-cyan/15 text-ut-cyan' : 'bg-brand-50 text-ut-blue-text'}`}><Icon name="check" size={12} strokeWidth={3} /></span>
      <span className={strong ? `font-semibold ${dark ? 'text-white' : 'text-ut-navy'}` : ''}>{children}</span>
    </li>
  );
}

function PlanCard({ plan, previous, highlighted, signupOpen, onAsk }: { plan: Plan; previous: Plan | null; highlighted: boolean; signupOpen: boolean; onAsk: (code: string) => void }) {
  const [all, setAll] = useState(false);
  // A higher package lists what it adds to the one before it.
  const added = previous ? plan.features.filter((key) => !previous.features.includes(key)) : plan.features;
  const shown = all ? added : added.slice(0, FEATURES_SHOWN);
  const dark = highlighted;
  const button = `ut-btn mt-7 px-4 py-3 text-sm ${dark ? 'ut-btn-primary' : 'ut-btn-navy'}`;

  return (
    <article className={`ut-card flex flex-col rounded-[18px] p-8 ${dark ? 'ut-card-dark bg-ut-navy text-[#c6d3e6] shadow-[0_40px_80px_-40px_rgba(36,184,255,0.6)] ring-1 ring-ut-cyan/40 lg:-my-4 lg:py-12' : 'border border-ut-border bg-white text-ut-muted'}`}>
      {dark && (
        <div aria-hidden="true" className="pointer-events-none absolute inset-0 -z-10 overflow-hidden rounded-[18px]">
          <div className="absolute -right-24 -top-24 h-64 w-64 rounded-full bg-ut-cyan/25 blur-3xl" />
          <div className="absolute -bottom-28 -left-20 h-56 w-56 rounded-full bg-ut-blue/20 blur-3xl" />
        </div>
      )}
      <div className="relative flex flex-1 flex-col">
        <div className="flex items-center justify-between gap-3">
          <h3 className={`text-xl font-bold ${dark ? 'text-white' : 'text-ut-navy'}`}>{plan.name}</h3>
          {highlighted && <span className="rounded-full bg-gradient-to-r from-ut-blue to-ut-cyan px-3 py-1 font-display text-xs font-semibold text-white shadow-[0_8px_18px_-8px_rgba(36,184,255,0.8)]">Best for growing stores</span>}
        </div>
        <div className="mt-5"><Price plan={plan} dark={dark} /></div>
        {signupOpen && (
          <a href="/register" className={button}>
            Start with {plan.name}<Icon name="arrowRight" size={16} />
          </a>
        )}
        {!signupOpen && (
          <a href="#contact" onClick={() => onAsk(plan.code)} className={button}>
            Ask for {plan.name}<Icon name="arrowRight" size={16} />
          </a>
        )}
        <ul className={`mt-8 space-y-3 border-b pb-6 text-sm ${dark ? 'border-white/10' : 'border-ut-border'}`}>
          {limitLines(plan.limits).map((line) => <Line key={line} strong dark={dark}>{line}</Line>)}
        </ul>
        <div className="mt-6 flex-1">
          {previous && <p className={`mb-4 font-display text-xs font-semibold uppercase tracking-[0.12em] ${dark ? 'text-ut-cyan' : 'text-ut-blue-text'}`}>Everything in {previous.name}, plus:</p>}
          <ul className="space-y-3 text-sm">
            {shown.map((key) => <Line key={key} dark={dark}>{FEATURE_COPY[key] ?? FEATURE_LABELS[key] ?? key}</Line>)}
          </ul>
          {added.length > FEATURES_SHOWN && (
            <button type="button" onClick={() => setAll((a) => !a)} aria-expanded={all} className={`mt-4 inline-flex items-center gap-1 rounded text-sm font-semibold focus:outline-none focus-visible:underline ${dark ? 'text-ut-cyan hover:text-white' : 'text-ut-blue-text hover:text-ut-navy'}`}>
              {all ? 'Show fewer' : `Show all ${added.length} features`}
              <Icon name="chevronDown" size={16} className={`transition-transform motion-reduce:transition-none ${all ? 'rotate-180' : ''}`} />
            </button>
          )}
          {/* P1: what Umar Techy does for the store, next to what the software does. */}
          {(plan.services ?? []).length > 0 && (
            <div className={`mt-6 rounded-[14px] p-4 ${dark ? 'bg-white/5 ring-1 ring-white/10' : 'bg-ut-gray ring-1 ring-ut-border'}`}>
              <p className={`flex items-center gap-1.5 font-display text-xs font-semibold uppercase tracking-[0.12em] ${dark ? 'text-ut-cyan' : 'text-ut-blue-text'}`}><Icon name="sparkles" size={14} />Services included</p>
              <ul className="mt-3 space-y-2 text-sm">
                {(plan.services ?? []).map((service) => (
                  <li key={service} className="flex gap-2.5">
                    <span aria-hidden="true" className={`mt-1.5 h-1.5 w-1.5 flex-none rounded-full ${dark ? 'bg-ut-cyan' : 'bg-ut-blue'}`} />
                    <span className={dark ? 'text-[#dce7f5]' : 'text-ut-ink'}>{service}</span>
                  </li>
                ))}
              </ul>
            </div>
          )}
        </div>
      </div>
    </article>
  );
}

/** A section's heading as umartechy.com sets it: a small spaced eyebrow, a Poppins title, a muted line. */
function SectionHead({ eyebrow, title, children, dark = false, align = 'center' }: { eyebrow: string; title: string; children?: ReactNode; dark?: boolean; align?: 'center' | 'left' }) {
  return (
    <div data-reveal="" className={`max-w-2xl ${align === 'center' ? 'mx-auto text-center' : ''}`}>
      <p className={`font-display text-xs font-semibold uppercase tracking-[0.16em] ${dark ? 'text-ut-cyan' : 'text-ut-blue-text'}`}>{eyebrow}</p>
      <h2 className={`mt-3 text-3xl font-bold leading-[1.12] sm:text-[2.6rem] ${dark ? 'text-white' : 'text-ut-navy'}`}>{title}</h2>
      {children && <p className={`mt-4 text-[1.05rem] leading-relaxed ${dark ? 'text-[#9fb3cf]' : 'text-ut-muted'}`}>{children}</p>}
    </div>
  );
}

/** A faint grid behind the navy sections. */
const GRID = {
  backgroundImage: 'linear-gradient(rgba(255,255,255,0.045) 1px, transparent 1px), linear-gradient(90deg, rgba(255,255,255,0.045) 1px, transparent 1px)',
  backgroundSize: '48px 48px',
};

/** The team's WhatsApp (digits with the country code, from Platform settings), written for people: +92 313 7031998. */
function whatsappLabel(digits: string): string {
  return digits.startsWith('92') && digits.length === 12 ? `+92 ${digits.slice(2, 5)} ${digits.slice(5)}` : `+${digits}`;
}

const WRAP = 'mx-auto w-full max-w-[1180px] px-5';

export default function Welcome({ plans = [], trialDays = 14, signupOpen = true, contactWhatsapp = null, businessCategories = [] }: Props) {
  const brand = useBrand();
  const root = useRef<HTMLDivElement>(null);
  useBrandMotion(root);
  const [menu, setMenu] = useState(false);
  // Phase S1: sign-up closed — every call to action leads to "Ask for your store".
  const cta = signupOpen ? { href: '/register', label: 'Create your store' } : { href: '#contact', label: 'Ask for your store' };
  const [asked, setAsked] = useState('');
  const middle = plans.length >= 3 ? Math.floor(plans.length / 2) : -1;
  const nav = [['#features', 'Features'], ['#how', 'How it works'], ['#pricing', 'Pricing'], ...(signupOpen ? [] : [['#contact', 'Contact']]), ['/partners', 'Partners']];
  const steps = signupOpen ? STEPS : STEPS_BY_TEAM;
  const oneTime = plans.some(hasOneTime);
  const faq = faqFor(brand.name, oneTime);
  const trial = signupOpen && trialDays > 0;
  const waDigits = (contactWhatsapp ?? '').replace(/\D/g, '');
  const wa = waDigits ? `https://wa.me/${waDigits}` : null;

  return (
    <div ref={root} className="ut-site min-h-screen bg-white">
      <Head title={`${brand.name} — your online store, ready to sell`} />
      <a href="#main" className="sr-only focus:not-sr-only focus:fixed focus:left-2 focus:top-2 focus:z-50 focus:rounded focus:bg-white focus:px-3 focus:py-2 focus:shadow">Skip to content</a>

      <header className="ut-nav sticky top-0 z-40 text-white">
        <div className={`${WRAP} flex h-[68px] items-center justify-between gap-4`}>
          <a href="/" className="flex-none rounded focus:outline-none focus-visible:ring-2 focus-visible:ring-ut-cyan"><BrandLogo size={34} tone="light" /></a>
          <nav aria-label="Main" className="hidden flex-1 items-center gap-1 pl-4 font-display text-[0.9rem] font-medium text-[#cdd8e8] md:flex">
            {nav.map(([href, label]) => <a key={href} href={href} className="ut-navlink rounded-[10px] px-3 py-2 focus:outline-none">{label}</a>)}
          </nav>
          <div className="hidden items-center gap-2.5 md:flex">
            <a href="/login" className="ut-btn ut-btn-ondark px-4 py-2 text-sm">Sign in</a>
            {wa && <a href={wa} target="_blank" rel="noopener noreferrer" aria-label="Chat with us on WhatsApp" className="ut-btn ut-btn-whatsapp hidden px-4 py-2 text-sm lg:inline-flex"><Icon name="chat" size={16} />WhatsApp</a>}
            <a href={cta.href} className="ut-btn ut-btn-primary px-4 py-2 text-sm">{cta.label}</a>
          </div>
          <button type="button" onClick={() => setMenu((m) => !m)} aria-expanded={menu} aria-controls="mobile-menu" aria-label="Menu" className="rounded-[10px] border border-white/20 p-2 text-white hover:bg-white/10 md:hidden">
            <Icon name={menu ? 'x' : 'menu'} size={22} />
          </button>
        </div>
        {menu && (
          <nav id="mobile-menu" aria-label="Main" className="border-t border-white/10 bg-ut-navy-900 px-5 pb-4 pt-3 font-display md:hidden">
            {nav.map(([href, label]) => <a key={href} href={href} onClick={() => setMenu(false)} className="block rounded-[10px] px-3 py-3 font-medium text-[#cdd8e8] hover:bg-white/10 hover:text-white">{label}</a>)}
            <div className="mt-2 grid grid-cols-2 gap-2">
              <a href="/login" className="ut-btn ut-btn-ondark px-3 py-2.5">Sign in</a>
              <a href={cta.href} onClick={() => setMenu(false)} className="ut-btn ut-btn-primary px-3 py-2.5">{signupOpen ? 'Create store' : 'Ask for a store'}</a>
            </div>
          </nav>
        )}
      </header>

      <main id="main">
        {/* Hero */}
        <section className="ut-hero relative isolate overflow-hidden text-[#eaf1fb]">
          <div aria-hidden="true" className="pointer-events-none absolute inset-0 -z-10 [mask-image:radial-gradient(ellipse_at_top,black_25%,transparent_70%)]" style={GRID} />
          <div className={`${WRAP} flex flex-col items-center pt-12 text-center sm:pt-16`}>
            <p className="inline-flex items-center gap-2 rounded-full border border-ut-green/30 bg-ut-green/10 px-3.5 py-1.5 font-display text-xs font-medium tracking-[0.04em] text-[#bfe9d2]">
              <span aria-hidden="true" className="ut-dot" />Made for sellers in Pakistan
            </p>
            <h1 className="mt-5 max-w-[17em] text-4xl font-extrabold leading-[1.1] tracking-[-0.02em] text-white sm:text-5xl lg:text-[3.4rem]">
              Your online store,<br /><span className="ut-grad-text">ready to sell.</span>
            </h1>
            <p className="mt-5 max-w-2xl text-base leading-relaxed text-[#b9c8dd] sm:text-lg">
              Create your shop, add your products and take orders with cash on delivery, JazzCash or Easypaisa — in Urdu and English, on every phone.
            </p>
            <div className="mt-8 flex flex-wrap justify-center gap-3">
              <a href={cta.href} className="ut-btn ut-btn-primary px-6 py-3.5">
                {cta.label}<Icon name="arrowRight" size={18} />
              </a>
              <a href="#pricing" className="ut-btn ut-btn-ondark px-6 py-3.5">See pricing</a>
            </div>
            {trial && <p className="mt-4 text-sm text-[#93aaca]">Free {trialDays}-day trial. No card needed.</p>}
            <ul className="mt-6 flex flex-wrap justify-center gap-x-6 gap-y-2 font-display text-sm font-medium text-[#dce7f5]">
              {HIGHLIGHTS.map((t) => (
                <li key={t} className="flex items-center gap-1.5"><Icon name="check" size={16} strokeWidth={3} className="text-ut-green" />{t}</li>
              ))}
            </ul>
          </div>
          <div className={`${WRAP} relative max-w-3xl pb-20 pt-14 sm:pb-24`}>
            <div aria-hidden="true" className="pointer-events-none absolute bottom-6 left-1/2 h-36 w-[72%] -translate-x-1/2 rounded-full bg-[radial-gradient(closest-side,rgba(36,184,255,0.38),rgba(45,140,255,0.12)_55%,transparent)] blur-[18px]" />
            <div className="ut-float"><HeroPreview /></div>
          </div>
        </section>

        {/* Trust strip */}
        <div className="border-t border-white/5 bg-ut-navy-900">
          <ul className={`${WRAP} grid grid-cols-1 gap-x-8 gap-y-3 py-5 text-sm font-medium text-[#c6d3e6] sm:grid-cols-2 lg:grid-cols-4`}>
            {TRUST.map((t) => <li key={t.text} className="flex items-center gap-2.5"><Icon name={t.icon} size={18} className="flex-none text-ut-cyan" />{t.text}</li>)}
          </ul>
        </div>

        {/* Features */}
        <section id="features" className="scroll-mt-20 py-16 sm:py-24">
          <div className={WRAP}>
            <SectionHead eyebrow="Features" title="Everything a store needs, in one place">From the first product to the last delivery: no plugins to hunt for, no developer to call.</SectionHead>
            <div className="mt-12 grid gap-5 sm:mt-14 sm:grid-cols-2 lg:grid-cols-4">
              {FEATURES.map((f, i) => (
                <div key={f.title} data-reveal={String((i % 4) * 70)} className={`ut-card rounded-[14px] border border-ut-border bg-white p-6 ${f.wide ? 'sm:col-span-2' : ''}`}>
                  <span className="ut-icon flex h-12 w-12 items-center justify-center rounded-[12px] bg-gradient-to-br from-ut-blue to-ut-cyan text-white shadow-[0_10px_22px_-10px_rgba(45,140,255,0.8)]"><Icon name={f.icon} size={22} /></span>
                  <h3 className="mt-5 text-[1.08rem] font-bold text-ut-navy">{f.title}</h3>
                  <p className="mt-2 text-sm leading-relaxed text-ut-muted">{f.text}</p>
                  {f.chips && (
                    <ul className="mt-5 flex flex-wrap gap-2">
                      {f.chips.map((c) => <li key={c} className="rounded-full border border-ut-border bg-ut-gray px-3 py-1 text-xs font-medium text-ut-ink">{c}</li>)}
                    </ul>
                  )}
                </div>
              ))}
            </div>
          </div>
        </section>

        {/* How it works */}
        <section id="how" className="ut-why relative isolate scroll-mt-20 overflow-hidden py-16 text-[#dce7f5] sm:py-24">
          <div aria-hidden="true" className="pointer-events-none absolute inset-0 -z-10 [mask-image:radial-gradient(ellipse_at_center,black_20%,transparent_75%)]" style={GRID} />
          <div className={WRAP}>
            <SectionHead dark eyebrow="How it works" title={signupOpen ? 'Start selling in three steps' : 'Your store, built by our team'}>{signupOpen ? 'No code to write, no developer to hire.' : 'You talk to us; we set everything up and hand you a store ready to sell.'}</SectionHead>
            <ol className="mt-12 grid gap-5 sm:mt-14 md:grid-cols-3">
              {steps.map((s, i) => (
                <li key={s.title} data-reveal={String(i * 90)} className="ut-card ut-card-dark rounded-[14px] border border-white/10 bg-white/[0.04] p-6">
                  <div className="flex items-center justify-between">
                    <span className="ut-icon flex h-12 w-12 items-center justify-center rounded-[12px] bg-ut-cyan/10 text-ut-cyan ring-1 ring-ut-cyan/30"><Icon name={s.icon} size={22} /></span>
                    <span className="font-display text-sm font-bold text-ut-cyan">{String(i + 1).padStart(2, '0')}</span>
                  </div>
                  <h3 className="mt-5 text-[1.05rem] font-bold text-white">{s.title}</h3>
                  <p className="mt-2 text-sm leading-relaxed text-[#a9bcd6]">{s.text}</p>
                </li>
              ))}
            </ol>
          </div>
        </section>

        {/* Pricing */}
        <section id="pricing" className="scroll-mt-20 bg-ut-gray py-16 sm:py-24">
          <div className={WRAP}>
            <SectionHead eyebrow="Pricing" title="A package for every stage">
              {oneTime
                ? 'Pay once to set up your store, renew each year to keep it running. Start small and move up when you grow.'
                : 'Start small and move up when you grow. Change your package any time from your store’s billing page.'}
            </SectionHead>
            {(oneTime || trial) && (
              <ul className="mx-auto mt-8 flex max-w-3xl flex-wrap justify-center gap-x-6 gap-y-2 text-sm font-medium text-ut-ink">
                {oneTime && <li className="flex items-center gap-1.5"><Icon name="checkCircle" size={16} className="text-ut-blue-text" />One-time price includes the first year</li>}
                {oneTime && <li className="flex items-center gap-1.5"><Icon name="checkCircle" size={16} className="text-ut-blue-text" />Simple yearly renewal</li>}
                {trial && <li className="flex items-center gap-1.5"><Icon name="checkCircle" size={16} className="text-ut-blue-text" />Try it free for {trialDays} days</li>}
              </ul>
            )}
            {plans.length === 0 ? (
              <p className="mt-12 text-center text-ut-muted">Packages are being prepared. Contact us for a price.</p>
            ) : (
              <div className={`mx-auto mt-14 grid items-start gap-6 ${plans.length >= 3 ? 'lg:grid-cols-3' : 'max-w-3xl md:grid-cols-2'}`}>
                {plans.map((p, i) => (
                  <div key={p.code} data-reveal={String(i * 90)}>
                    <PlanCard plan={p} previous={i > 0 ? plans[i - 1] : null} highlighted={i === middle} signupOpen={signupOpen} onAsk={setAsked} />
                  </div>
                ))}
              </div>
            )}
          </div>
        </section>

        {/* Phase S1: ask for a store (sign-up closed) */}
        {!signupOpen && (
          <section id="contact" className="scroll-mt-20 py-16 sm:py-24">
            <div className={`${WRAP} grid gap-12 lg:grid-cols-[1fr_1.6fr]`}>
              <div data-reveal="">
                <p className="font-display text-xs font-semibold uppercase tracking-[0.16em] text-ut-blue-text">Contact</p>
                <h2 className="mt-3 text-3xl font-bold leading-[1.12] text-ut-navy sm:text-[2.6rem]">Ask for your store</h2>
                <p className="mt-4 text-[1.05rem] leading-relaxed text-ut-muted">Tell us what you sell. Our team builds your store, connects your own domain and runs it on our hosting — or installs it on your server.</p>
                <ul className="mt-8 space-y-3 text-sm text-ut-ink">
                  {['We call you back, usually within a day', 'Your store opens on your own domain', 'Umar Techy hosting, or your own server'].map((t) => (
                    <li key={t} className="flex items-center gap-2"><Icon name="checkCircle" size={17} className="text-emerald-600" />{t}</li>
                  ))}
                </ul>
                {wa && (
                  <p className="mt-8 rounded-[14px] border border-ut-border bg-ut-gray px-4 py-3 text-sm text-ut-ink">
                    Prefer to talk? WhatsApp us at <a href={wa} target="_blank" rel="noopener noreferrer" className="font-semibold text-ut-blue-text hover:underline">{whatsappLabel(waDigits)}</a>
                  </p>
                )}
              </div>
              <div data-reveal="90">
                <StoreRequestForm plans={plans.map((p) => ({ code: p.code, name: p.name }))} categories={businessCategories} whatsapp={contactWhatsapp} packageCode={asked} />
              </div>
            </div>
          </section>
        )}

        {/* Partners */}
        <section className="relative isolate overflow-hidden bg-[linear-gradient(120deg,#1a64d6,#0e78ba)] text-white">
          <div aria-hidden="true" className="pointer-events-none absolute inset-0 -z-10 opacity-70" style={GRID} />
          <div aria-hidden="true" className="pointer-events-none absolute -right-20 -top-24 -z-10 h-72 w-72 rounded-full bg-ut-cyan/40 blur-3xl" />
          <div data-reveal="" className={`${WRAP} flex flex-col items-start justify-between gap-6 py-14 md:flex-row md:items-center`}>
            <div className="flex gap-5">
              <span className="hidden h-14 w-14 flex-none items-center justify-center rounded-[14px] bg-white/15 ring-1 ring-white/25 sm:flex"><Icon name="handshake" size={28} /></span>
              <div>
                <h2 className="text-2xl font-extrabold sm:text-3xl">Set up stores for your clients?</h2>
                <p className="mt-2 max-w-xl text-white">Agencies and consultants can become {brand.name} partners: your clients get a partner price, you earn on what they pay.</p>
              </div>
            </div>
            <a href="/partners" className="ut-btn ut-btn-white flex-none px-6 py-3">
              Become a partner<Icon name="arrowRight" size={18} />
            </a>
          </div>
        </section>

        {/* FAQ */}
        <section id="faq" className="scroll-mt-20 bg-ut-gray py-16 sm:py-24">
          <div className={`${WRAP} grid gap-10 lg:grid-cols-[1fr_1.6fr]`}>
            <SectionHead align="left" eyebrow="FAQ" title="Questions">What sellers usually ask before they open their store.</SectionHead>
            <div className="space-y-3">
              {faq.map((f, i) => (
                <details key={f.q} data-reveal={String(i * 50)} className="group rounded-[14px] border border-ut-border bg-white px-6 py-5 transition-[border-color,box-shadow] hover:border-ut-blue-text/40 open:border-ut-blue-text/50 open:shadow-[0_6px_20px_-12px_rgba(11,31,58,0.35)] motion-reduce:transition-none [&_summary::-webkit-details-marker]:hidden">
                  <summary className="flex cursor-pointer list-none items-center justify-between gap-4 font-display font-semibold text-ut-navy">
                    {f.q}
                    <span aria-hidden="true" className="flex h-7 w-7 flex-none items-center justify-center rounded-full bg-ut-gray text-ut-muted transition-transform duration-300 group-open:rotate-45 group-open:bg-gradient-to-br group-open:from-ut-blue group-open:to-ut-cyan group-open:text-white motion-reduce:transition-none">+</span>
                  </summary>
                  <p className="mt-3 text-sm leading-relaxed text-ut-muted">{f.a}</p>
                </details>
              ))}
            </div>
          </div>
        </section>

        {/* Final call */}
        <section className="py-16 sm:py-24">
          <div className={WRAP}>
            <div data-reveal="" className="ut-hero relative isolate overflow-hidden rounded-[18px] px-6 py-16 text-center text-white sm:py-20">
              <div aria-hidden="true" className="pointer-events-none absolute inset-0 -z-10 [mask-image:radial-gradient(ellipse_at_center,black_20%,transparent_70%)]" style={GRID} />
              <h2 className="text-3xl font-extrabold sm:text-[2.7rem]">Ready to open your <span className="ut-grad-text">shop?</span></h2>
              <p className="mx-auto mt-4 max-w-lg text-lg text-[#b9c8dd]">{signupOpen ? 'It takes a few minutes, and you can change everything later.' : 'Tell us what you sell — our team builds your store and hands it to you ready to sell.'}</p>
              <div className="mt-9 flex flex-wrap justify-center gap-3">
                <a href={cta.href} className="ut-btn ut-btn-primary px-7 py-3.5">
                  {cta.label}<Icon name="arrowRight" size={18} />
                </a>
                {wa && <a href={wa} target="_blank" rel="noopener noreferrer" aria-label="WhatsApp the Umar Techy team" className="ut-btn ut-btn-ondark px-7 py-3.5"><Icon name="chat" size={18} />WhatsApp</a>}
              </div>
              {trial && <p className="mt-4 text-sm text-[#93aaca]">Free {trialDays}-day trial, then the package you choose.</p>}
            </div>
          </div>
        </section>
      </main>

      <footer className="bg-ut-navy-900 text-[#9fb3cf]">
        <div className={`${WRAP} grid gap-10 pb-7 pt-14 sm:grid-cols-2 lg:grid-cols-[1.4fr_1fr_1fr_1.2fr]`}>
          <div>
            <BrandLogo size={36} tone="light" />
            <p className="mt-4 max-w-[30ch] text-sm leading-relaxed text-[#8ea3be]">Online stores for sellers in Pakistan — payments, shipping and an Urdu storefront in one place.</p>
          </div>
          <FooterLinks title="Product" links={[['#features', 'Features'], ['#how', 'How it works'], ['#pricing', 'Pricing']]} />
          <FooterLinks title="Company" links={[['/partners', 'Partners'], ['#faq', 'Questions']]} />
          <FooterLinks
            title="Account"
            links={[['/login', 'Sign in'], signupOpen ? ['/register', 'Create your store'] : ['#contact', 'Ask for your store']]}
            extra={wa ? <li><a href={wa} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-2 text-[#cfe0f7] transition-colors hover:text-ut-cyan"><Icon name="chat" size={15} />{whatsappLabel(waDigits)}</a></li> : null}
          />
        </div>
        <p className={`${WRAP} border-t border-white/10 py-5 text-center text-xs text-[#8ea3be]`}>© {new Date().getFullYear()} {brand.name}. All rights reserved.</p>
      </footer>

      {/* The team's WhatsApp, one tap away (as on umartechy.com). */}
      {wa && (
        <a href={wa} target="_blank" rel="noopener noreferrer" aria-label="Chat on WhatsApp" className="ut-wa-float fixed bottom-5 right-5 z-40 flex h-14 w-14 items-center justify-center rounded-full bg-[#16a34a] text-white focus:outline-none focus-visible:ring-4 focus-visible:ring-[#16a34a]/40">
          <Icon name="chat" size={26} />
        </a>
      )}
    </div>
  );
}

function FooterLinks({ title, links, extra = null }: { title: string; links: string[][]; extra?: ReactNode }) {
  return (
    <nav aria-label={title}>
      <p className="font-display text-xs font-semibold uppercase tracking-[0.1em] text-white">{title}</p>
      <ul className="mt-4 space-y-2.5 text-sm">
        {links.map(([href, label]) => <li key={href}><a href={href} className="transition-colors hover:text-ut-cyan">{label}</a></li>)}
        {extra}
      </ul>
    </nav>
  );
}

/** An illustration of the admin and a shop on a phone (shapes and words, no real or invented figures). */
function HeroPreview() {
  return (
    <div aria-hidden="true" className="relative mx-auto w-full max-w-2xl">
      {/* The admin window, framed like the screens on umartechy.com. */}
      <div className="relative overflow-hidden rounded-[18px] border border-ut-cyan/50 bg-white shadow-[0_50px_90px_-30px_rgba(0,0,0,0.85),0_0_70px_-12px_rgba(36,184,255,0.55)]">
        <div className="flex h-[30px] items-center gap-1.5 border-b border-white/10 bg-[linear-gradient(180deg,#14294b,#0e2040)] px-3">
          <span className="h-[9px] w-[9px] rounded-full bg-[#ff5f57]" /><span className="h-[9px] w-[9px] rounded-full bg-[#febc2e]" /><span className="h-[9px] w-[9px] rounded-full bg-[#28c840]" />
          <span className="ml-auto font-display text-[0.68rem] font-semibold tracking-[0.02em] text-[#9fb6d6]">Store admin · Dashboard</span>
        </div>
        <div className="grid grid-cols-[6.5rem_1fr] text-left">
          <div className="space-y-1.5 border-r border-slate-100 bg-[#f7f9fc] p-3">
            {['Dashboard', 'Orders', 'Products', 'Customers', 'Reports'].map((l, i) => (
              <div key={l} className={`rounded-md px-2 py-1.5 text-[11px] font-medium ${i === 0 ? 'bg-brand-50 text-ut-blue-text' : 'text-slate-500'}`}>{l}</div>
            ))}
          </div>
          <div className="space-y-3 p-4 pr-16 sm:pr-28">
            <div className="grid grid-cols-3 gap-2">
              {['Sales', 'Orders', 'Visitors'].map((l, i) => (
                <div key={l} className="rounded-lg border border-slate-100 p-2">
                  <div className="text-[10px] uppercase text-slate-400">{l}</div>
                  <div className={`mt-1.5 h-2.5 rounded ${['w-3/4 bg-gradient-to-r from-ut-blue to-ut-cyan', 'w-1/2 bg-[#a5dcff]', 'w-2/3 bg-slate-200'][i]}`} />
                </div>
              ))}
            </div>
            <div className="rounded-lg border border-slate-100 p-3">
              <svg viewBox="0 0 200 60" className="h-20 w-full">
                <defs>
                  <linearGradient id="hero-area" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stopColor="#2D8CFF" stopOpacity="0.35" /><stop offset="1" stopColor="#24B8FF" stopOpacity="0" /></linearGradient>
                  <linearGradient id="hero-line" x1="0" y1="0" x2="1" y2="0"><stop offset="0" stopColor="#2D8CFF" /><stop offset="1" stopColor="#24B8FF" /></linearGradient>
                </defs>
                <path d="M0 48 L25 40 L50 44 L75 30 L100 34 L125 20 L150 24 L175 12 L200 16 L200 60 L0 60 Z" fill="url(#hero-area)" />
                <path d="M0 48 L25 40 L50 44 L75 30 L100 34 L125 20 L150 24 L175 12 L200 16" fill="none" stroke="url(#hero-line)" strokeWidth="2" />
              </svg>
            </div>
            {['Delivered', 'Confirmed', 'Shipped'].map((s, i) => (
              <div key={s} className="flex items-center gap-3 rounded-lg border border-slate-100 px-3 py-2">
                <div className="h-2 w-16 rounded bg-slate-200" />
                <span className={`rounded-full px-2 py-0.5 text-[10px] font-semibold ${['bg-emerald-50 text-emerald-700', 'bg-brand-50 text-ut-blue-text', 'bg-amber-50 text-amber-700'][i]}`}>{s}</span>
              </div>
            ))}
          </div>
        </div>
      </div>
      {/* The shop on a phone */}
      <div className="absolute -bottom-10 -right-2 w-32 rounded-[1.6rem] border-4 border-[#14294b] bg-white p-2 shadow-[0_30px_60px_-20px_rgba(0,0,0,0.7)] sm:-right-6 sm:w-40">
        <div className="mx-auto mb-2 h-1 w-10 rounded-full bg-slate-200" />
        <div className="flex items-center justify-between px-1">
          <span className="h-2 w-10 rounded bg-brand-200" />
          <span className="rounded bg-slate-100 px-1 text-[8px] font-semibold text-slate-600">اردو</span>
        </div>
        <div className="mt-2 grid grid-cols-2 gap-1.5">
          {['from-brand-100 to-[#a5dcff]', 'from-amber-100 to-rose-200', 'from-emerald-100 to-teal-200', 'from-sky-100 to-brand-200'].map((g) => (
            <div key={g}>
              <div className={`aspect-square rounded-md bg-gradient-to-br ${g}`} />
              <div className="mt-1 h-1.5 w-3/4 rounded bg-slate-200" />
            </div>
          ))}
        </div>
        <div className="mt-2 rounded-md bg-gradient-to-r from-ut-blue to-ut-cyan py-1 text-center text-[8px] font-semibold text-white">Add to cart</div>
      </div>
      {/* Cash on delivery note */}
      <div className="absolute -bottom-6 -left-6 hidden rounded-[14px] border border-ut-border bg-white p-3 text-left shadow-xl sm:block">
        <div className="flex items-center gap-2.5">
          <span className="flex h-9 w-9 items-center justify-center rounded-full bg-emerald-50 text-emerald-600"><Icon name="cash" size={18} /></span>
          <div><div className="text-xs font-semibold text-ut-navy">Cash on delivery</div><div className="text-[11px] text-ut-muted">collected and recorded</div></div>
        </div>
      </div>
    </div>
  );
}
