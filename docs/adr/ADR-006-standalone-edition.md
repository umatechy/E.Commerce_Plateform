# ADR-006 — Standalone Edition: a store exported and run on its own server

| | |
|---|---|
| Status | **ACCEPTED** (owner decisions 2026-10-30, 2026-10-31 and 2026-12-06) |
| Date | 2026-12-06 |
| Resolves | How Module 04 §51 "Customer-hosted stores", Module 20 §50 "Hosting plan integration" and §51 "Hosting migration" are built; S4 of `docs/architecture/store-requests-and-hosting-plan.md` |
| Phases | X0 (this record) to X7 |

## 1. Context

The platform is one multi-tenant SaaS (Project Bible, SRS §52, Technical
Architecture §6). The blueprints already allow a store to run on hosting the
customer provides (Module 04 §51) and require that a store keeps its Store ID
and its data when its hosting changes (Module 20 §50–51).

The owner's business plan is that the Umar Techy team prepares each store
completely (package, brand colours, theme, settings, products), and the
software then produces the whole store as one package that the team deploys,
from VS Code, to Umar Techy's hosting or to the customer's own hosting, on the
customer's own domain.

This ADR keeps the SaaS exactly as it is and adds that second way of running a
store. It does not weaken tenant isolation: a standalone installation holds one
store, and the tenant rules of ADR-001 still apply inside it.

## 2. Owner decisions

| # | Date | Decision |
|---|---|---|
| D1 | 2026-10-30 | The platform is closed to the public; the team creates every store. |
| D2 | 2026-10-30 | Hosting is the customer's choice: Umar Techy hosting or the customer's own server. A store on its own server is paid first, without a trial, and stays connected to Umar Techy for its licence and updates. |
| D3 | 2026-10-30 | After a store moves, the team can still change it through its admin, with a support account the customer switches on or off. |
| D4 | 2026-12-06 | **Both models stay**: the SaaS and the Standalone Edition, from one codebase. |
| D5 | 2026-12-06 | Code on a customer's server is given **under licence**; it is not the customer's. |
| D6 | 2026-12-06 | **The Umar Techy team does every update.** |
| D7 | 2026-12-06 | **One-time fee.** Bug fixes and security fixes are **free**. A new feature or a change the customer asks for is **paid**. No monthly or yearly fee. (This replaces the open question "yearly fee for B1 updates" of 2026-10-31.) |
| D8 | 2026-12-06 | The export offers both: a **new store** (catalogue and settings) and a **running store moved** with all its data. |
| D9 | 2026-12-06 | A **health report** (version, backup state, errors) goes to Umar Techy, only with the customer's consent. |
| D10 | 2026-12-06 | **Backups** of a store on the customer's hosting go to the customer's storage; of a store on Umar Techy hosting, to Umar Techy's storage. |
| D11 | 2026-12-06 | The software stays **light, easy to use and fast**; shoppers reach the store quickly. |
| D12 | 2026-12-06 | A feature one customer asks for is built in the main codebase and delivered as an **add-on in the licence**, by an update. No new ZIP; the store's data stays. |

D-open-1, answered by the owner on 2026-12-08: after a running store is moved
to its own server, the platform keeps its closed copy **30 days**, then
archives it. This is an exception, for a moved store only, to the 90-day
baseline of owner decision 5 (docs/source/decisions): the store and all its
data now run on its own server, so the platform copy is a duplicate. A store
on legal hold keeps its full period. Archiving removes nothing; deletion
still needs its own approval (Module 03 §37).

## 3. Decision

### 3.1 One codebase, two editions

`PLATFORM_MODE` selects the edition at run time:

- `platform` (default): the SaaS, unchanged.
- `single`: one store, `PLATFORM_STORE_ID`, which keeps the ID it had on the
  platform (Module 20 §50).

The same release artifact runs both. **No per-customer code**: a customer's
folder holds a release of a version, the store's licence and its `.env`, never
edited source. Anything that differs between stores is data (settings, theme,
licence add-ons). This is what keeps updates possible for every customer.

### 3.2 Addresses

- The **storefront** is served on the store's own domain (`example.com`),
  resolved exactly as on the platform: the domain record, Active.
- The **admin** is served at `APP_URL`, a subdomain of the same domain
  (`admin.example.com`), as the platform admin is served at its own host.

So the storefront/admin split of routes/web.php needs no change, and no admin
URL collides with a storefront URL.

### 3.3 What `single` switches off

Off in code (routes answer 404, schedules do not run, menus do not show them),
not just hidden:

- Super Admin (pages and `/api/v1/super-admin/*`), platform staff sign-in.
- Self sign-up, store requests, the public platform home page (the admin host
  opens on the sign-in page), partner/reseller pages and portal.
- Umar Techy billing for the store (`/billing*`, subscription invoices, plan
  change) and the schedules `billing:run`, `stores:lifecycle`,
  `resellers:follow-up`, `store-health:snapshot`.
- Store switching and store creation.
- Domain checks against Umar Techy's server address
  (`domains:check-connections`); the installer sets the domain live.
- The app marketplace (its registry lives on the platform).

The subscription is not billed in `single`: what the store may use comes from
its licence (3.5).

### 3.4 Store bundle

`stores:export` (platform) writes a versioned bundle; `stores:import`
(standalone installer) reads it.

- `manifest.json`: bundle format version, application version, store ID,
  package, mode (`new` | `move`), creation time, and a SHA-256 for every file.
- One file per table, rows of that store only, from `StoreDataMap` (the same map
  that purges a store, so a table added later is not forgotten).
- The store's media files.
- **No secrets**: no `APP_KEY`, no passwords, no payment or courier credentials
  (they are encrypted with the platform's key and are re-entered on the new
  server with `set-secret.sh`; owner decision: no invented credentials).
- `move` holds customers and orders: the bundle is encrypted and the key is
  shown once, never stored with it.
- Export is refused until the store's readiness checks pass (products, logo,
  policies, tax, payment and delivery methods, domain).

### 3.5 Licence

A JSON document signed with Ed25519 (libsodium). The private key stays with
Umar Techy (Super Admin, never in Git, never in a release); the public key is in
the code. Fields: licence ID, customer, store ID, domain(s), package, add-ons,
"updates up to" version, issue date.

- Checked offline at boot and daily; no call home needed.
- Package and add-ons from the licence decide entitlements in `single`.
- An upgrade (Basic → Business) or an add-on is a **new licence file**, not a
  new ZIP.
- An invalid or missing licence shows a warning in the admin and blocks
  updates. **The storefront never goes down** because of the licence: buyers
  are not punished for a licence problem.
- PHP is readable source; the licence stops casual misuse, the contract and
  the update channel do the rest. No code obfuscation (it breaks on shared
  hosting).

As built (Phase X4, 2026-12-07):

- "Updates up to" is optional and normally empty. Under D7 bug and security
  fixes are free and features come as add-ons (D12), so a licence does not
  need to end its updates. It can still name a release line (e.g. `1.4`)
  when a contract says so; `licence:status` then warns about a newer release.
- The check runs when the licence is used (entitlements, the admin warning,
  `licence:status`), not on a timer. The result is kept until the file
  changes. No call home.
- An add-on raises a limit and never lowers one. A limit the package does not
  set means no limit, so an add-on cannot lower it either.
- When the licence names a package the release does not have, the store
  keeps the package it came with (its subscription row).
- "Blocks updates" is done by the update task (X5): it reads
  `php artisan licence:status` (exit 1 when the licence is not valid).
- Public keys come only from the code (`config/licence.php`), never from
  `.env`. Otherwise a customer could add their own key and sign their own
  licence.

### 3.6 Deploying and updating

Per customer, a folder with VS Code tasks that call scripts in the release:
check hosting (`hosting:preflight`), install, update, roll back, check domain
(DNS, certificate, SPF/DKIM).

- Every update: backup first, maintenance mode, new release, migrations,
  health check; on failure, roll back to the previous release.
- **Migrations only add** (expand first, remove later in a following release),
  so an update never loses a store's data.
- Supported hosting: SSH and cron required, and `hosting:preflight` must pass.
  FTP-only hosting is not supported.
- DNS at the customer's registrar and the hosting panel's certificate are set
  by hand; the scripts check them and print the exact records.

### 3.7 Health report and backups

- The health report is off until the customer consents. It sends the version,
  licence ID, last good backup, queue and error counts — no personal data, no
  store content.
- Backups use the existing backup subsystem (Module 23) with the store's own
  storage settings (D10).
- Built in X5b (2026-12-08). The owner gives consent in Settings → Licence &
  support and sees the exact data first. The report also carries the PHP and
  database versions and the free disk, none of it personal. It is identified
  by the store's licence, and the platform keeps it 180 days. The support
  account (D3) is let in by the owner for a set time, as Administrator, takes
  no seat, and is signed out when the time ends
  (docs/architecture/standalone-edition.md, X5b).

### 3.8 The platform side

Super Admin keeps an **Installations** register: customer, domain, hosting,
version, licence, last update, last health report, and the fees (one-time,
paid changes). After a `move` the platform copy is closed (D-open-1 for how
long it is kept).

Built in X6 (2026-12-08): Super Admin → Installations, and an Installation
card on each store's page. A daily `installations:watch` sends a critical
alert when a report says critical or stops for 48 hours. Fees are the
one-time fee and paid changes only, so an update is never charged (D7)
(docs/architecture/standalone-edition.md, X6).

### 3.9 Speed (D11)

A performance budget is checked in CI: storefront JavaScript size, product
images resized on upload (WebP), first page under 2.5 s on a mobile connection
as the target. The `single` edition loads only what the licence includes.

Built in X7 (2026-12-08): `npm run budget` checks each storefront page's
JavaScript and CSS (gzip) in CI; product pictures are stored at most 2048 px,
as WebP where GD can, with 320/640/1024 px copies sent as `srcset`;
`images:optimize` converts pictures stored before
(docs/architecture/standalone-edition.md, X7).

## 4. Phases

| Phase | Builds |
|---|---|
| X0 | This ADR |
| X1 | `PLATFORM_MODE=single`: platform surfaces off, tests for both editions |
| X2 | Store bundle: readiness checks, export (`new`, `move`), import |
| X3 | Release ZIP for a customer, installer, CI test that installs a bundle on an empty database (MySQL and MariaDB) |
| X4 | Licence: signing on the platform, checking in the store, add-ons |
| X5 | VS Code tasks: install, update, roll back, domain and email checks; health report |
| X6 | Installations register and fees on the platform |
| X7 | Speed: image resizing, storefront budget in CI |

## 5. Consequences

- Every bug fix is released once and deployed to each installation by the team
  (D6); the Installations register and the update script keep that manageable.
- Tests run in both editions from X1 on.
- A store moved to its own server no longer reaches Umar Techy's central alerts
  unless its health report is on.
