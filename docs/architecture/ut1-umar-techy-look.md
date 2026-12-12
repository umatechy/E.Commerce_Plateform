# UT1 — the Umar Techy look on the platform's own pages

Owner request (2026-12-12): the platform should look and move like
umartechy.com. The source of the look is the umartechy.com WordPress theme
(`D:\Projects\umartechy.com`, version 0.28.0, `assets/css/site.css`), the
same version that is live.

## What it covers

| Where | What changed |
|---|---|
| Home page (`Pages/Welcome.tsx`) | Deep-navy bar with a cyan glow line, a centred navy hero with blue and cyan light, a green "live" badge, gradient headline text, a trust strip, white and gray bands, a navy "How it works", a blue partner band, navy footer, and a floating WhatsApp button |
| Sign-in pages (`Components/Auth/AuthShell.tsx`, all of `Pages/Auth/*`) | Navy side with the full logo, Poppins headings, blue-to-cyan buttons, blue focus rings |
| Store request form, partner page | The same inputs, buttons and cards |
| Admin | New colour theme **Umar Techy** (`data-admin-theme="umartechy"`), the default. A colour someone already chose (Indigo, Emerald, Slate) stays |
| Logo and icons | The infinity mark of umartechy.com replaces the old bag mark. The admin app's manifest icons, favicon and theme colour (`#081627`) changed too |

Storefronts are **not** affected. A store keeps its own theme, fonts, colours
and favicon (Module 17/18).

## Brand tokens (from site.css)

| Token | Value | Use |
|---|---|---|
| navy / navy-900 / navy-800 | `#0B1F3A` / `#081627` / `#0d2546` | Bars, hero, dark sections, footer |
| blue | `#2D8CFF` | Buttons, lines, icons (3.3:1 on white: not for small text) |
| blue-text | `#1a64d6` | Blue text on white or gray (5.5:1) |
| cyan | `#24B8FF` | Accents and text on navy |
| green | `#22C55E` | The live dot, checks on navy |
| gray / border / muted / ink | `#F4F6F9` / `#E4E9F0` / `#5B6B82` / `#0F1E33` | Bands, lines, secondary text, body text |
| Fonts | Poppins 500–800 for headings, Inter 400–700 for text | Self-hosted from `@fontsource` (`lib/brandFonts.ts`); no font service |
| Corners | 10 / 14 / 18 px | Inputs / cards / large panels |

Tailwind colours: `ut-*` (tailwind.config.ts), fonts `font-display` and
`font-ut`. The admin theme's `brand-*` scale: 500 = `#2D8CFF`, 600 =
`#1a64d6` (white text on it 5.5:1), 900/950 = the navy.

## Motion and hover (as on umartechy.com)

All in `resources/css/app.css` ("UT1"), in the components layer so a utility
on the same element still wins. The script is `lib/useBrandMotion.ts`.

- **Menu links:** a blue-to-cyan underline grows from the middle with a soft glow; the link lifts 1px.
- **Buttons:** the primary button is a blue-to-cyan gradient that lifts 2px and gets a stronger glow.
- **Cards:** lift 3px. Their border turns blue, and a soft blue glow follows the pointer (`--mx`, `--my`). The icon tile tilts a little.
- **Hero:** the live dot pulses, and the admin picture floats gently above a cyan floor glow.
- **Scroll:** sections and cards rise into view with a short stagger (`data-reveal="<ms>"`).
- **FAQ:** the plus turns into a cross on a gradient.

Rules:

- Motion changes transform and opacity only.
- Nothing is hidden before JavaScript runs. An element is marked `.ut-reveal-pending` only when it is below the fold and an observer is ready to show it.
- `prefers-reduced-motion` turns every animation and transition off and shows everything in place.

## WhatsApp

`platform.contact_whatsapp` (Super Admin settings, digits with the country
code) adds three things: a WhatsApp button in the bar on wide screens, a
floating button, and the number in the contact section and the footer. With
no number set, none of them are shown.

## Assets

`public/brand/`:

| File | What |
|---|---|
| `ut-logo.webp` | The full logo, 428×88. The site's own file, made for dark backgrounds |
| `ut-mark.webp` | The infinity mark alone, transparent, cut from the logo |
| `ut-icon-192.png`, `ut-icon-512.png`, `ut-apple-touch.png`, `ut-favicon-48.png` | The mark on white, cut from the site's 512px site icon |

`BrandLogo` shows the full logo only on a dark background and only while the
platform's name is Umar Techy. A logo uploaded in Platform settings still
replaces it everywhere.
