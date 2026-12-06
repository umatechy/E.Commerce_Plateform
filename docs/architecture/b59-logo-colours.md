# B59 — Theme and brand colours from the logo

Sources: Module 17 §4 (tokens, `color.primary_foreground`), §5 (colour
system: "the system should generate accessible derived variants", contrast,
hover and focus states, warnings), §6 (brand identity: logo, brand colours),
§7 (logo and media rules: no cross-tenant media). Owner request of
2026-12-06: after the logo is uploaded, a button "Get theme and brand
colours" that takes the colours from the logo, suggests the theme that suits
it, and suggests every colour the storefront uses (primary and secondary
buttons, hover, background and the rest).

## 1. What the owner sees

Theme → **Branding**, under the logo:

1. Upload the logo (JPG or PNG, as before).
2. **Get theme and brand colours**. The server reads the logo and answers:
   - **Colours in your logo**: up to six, largest first, named (orange,
     navy…), with their share; the brand colour is marked.
   - **Theme that suits it**: the themes scored against the logo, each with a
     reason in plain words. The suggestion is the best theme the package
     includes; a better one outside the package is shown, marked with its
     package, and cannot be chosen.
   - **Brand colours**: three complete sets — *Clean* (white background),
     *Soft* (a light tint of the brand colour), *Deep* (the logo's darkest
     colour on buttons, the bright one on links) — each with a small shop
     preview (header, product, link, button, the button pointed at, a
     secondary button), every colour with its hex, and the contrast check.
3. **Use ⟨theme⟩ with these colours** or **Use the colours only**. The
   choice goes into the draft like any other change: the colours can be
   changed under "Colours and type", previewed, then published.

"Colours and type" points to this when the owner is unsure which colours to
use.

## 2. How the colours are found (`LogoColours`)

- Only a logo **uploaded to this store** is read: its file comes from the
  store's own disk (`StoreMediaService::ownsPath`). Nothing is fetched from
  an address, so no other site is contacted and no other store's file can be
  read. A pasted address answers 422 `logo_not_uploaded`.
- The image is shrunk to at most 96 px a side by nearest neighbour (real
  pixels only, no blended edge colours). Pixels half or more see-through are
  skipped.
- A plain white, black or grey that fills most of the border is the
  background and is set aside. A **coloured** border (a badge logo) is part
  of the brand and stays.
- Colours closer than ΔE 14 (CIELAB) are one colour; a colour must cover 3 %
  of the logo to count.

## 3. How the colour sets are made (`BrandPaletteAdvisor`)

- **Brand colour**: the most visible colourful one (share × colourfulness).
  A black-and-white logo gives a calm, neutral set.
- **Buttons** (`primary`) keep the brand colour with white text when white
  reads at 4.5:1; a light brand colour (yellow, light green, orange) keeps
  its colour with **dark button text** (`primary_foreground`); otherwise the
  colour is made a shade darker and the screen says so.
- **Pointed at** (`primary_hover`): a little darker (or lighter, when that
  keeps the text readable).
- **Links** (`accent`) and `secondary`: the logo's second colour (hue at
  least 25° away), darkened until it reads on the background and panels.
- **Background, panels, borders, text, muted text**: the brand hue, very
  light or very dark. Text reaches 7:1 on panels, muted text 4.5:1.
- **Success, warning, error** stay the accessible colours every theme uses.

Every set is checked (button text on the button and on its hover colour,
text on background and panels, muted text, links); the tests try ten brand
colours from yellow to near-white and require AA everywhere.

**Theme fit** uses the brand colour's character: black and white → Minimal;
warm earthy tones (brown, gold) → Boutique; bright warm or many colours →
Bold; cool blues, teals, purples → Modern; Classic is the safe choice for
any logo.

## 4. New colour tokens, used by the storefront

| Token | Meaning | When the store sets none |
|---|---|---|
| `primary_foreground` | Text on primary buttons, the announcement bar and the coloured header | White (as before) |
| `primary_hover` | A primary button pointed at | The primary colour 15 % darker (CSS `color-mix`) |

Both are ordinary colour tokens (`ThemeOptions::COLOR_TOKENS`): validated as
hex, saved in the draft, editable under "Colours and type". Tailwind:
`text-sf-on-primary`, `sf-on-primary-muted`, `sf-on-primary-line`,
`sf-on-primary-wash`, `sf-primary-hover`; every `bg-sf-primary` element now
uses `text-sf-on-primary` instead of white.

## 5. Bugs fixed on the way

- The full-bleed hero's button was white with primary-coloured text (2.8:1
  on an orange brand) and its text was always white on the brand colour.
  The button is now white with dark text, the text follows
  `primary_foreground`, and with dark button text the hero fades to the
  hover shade instead of the accent, so the text stays readable.
- The promotional banner's white button had the same primary-on-white text.
- The contrast warning under "Colours" assumed white button text; it now
  checks the button text colour that is set.

## 6. API

`POST /api/v1/store/theme/logo-colours` `{ "logo_url": "/storage/stores/…/media/….png" }`
(theme editors, `theme.manage`; 20 a minute). Answers `colours`,
`background`, `brand`, `monochrome`, `palettes[]` (key, name, description,
tokens, adjusted, checks), `themes[]` (key, name, tier, included, score,
reason), `recommended_theme`. Nothing is saved.

## 7. Tests

`tests/Feature/Theme/LogoColoursTest.php` (colour arithmetic and names;
colours found, white background set aside, see-through logo, coloured badge;
every set readable for ten brand colours; theme fit and the package;
the endpoint and saving the colours in the draft; other store's file,
outside address, permission) and `resources/js/test/logoBrandAdvisor.test.tsx`
(which logos can be read; the suggestion, the theme outside the package,
applying theme and colours or colours only).

## 8. Not built

- An SVG logo cannot be read (uploads are JPG and PNG only, Module 17 §7).
- Dark-mode colours (Module 17 "mode-specific values") — the storefront has
  one light mode.
- Fonts are not suggested from the logo; the theme's own fonts are used.
