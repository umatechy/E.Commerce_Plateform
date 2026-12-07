# Standalone Edition — how it is built

The decision and the owner's choices are in
[ADR-006](../adr/ADR-006-standalone-edition.md). This page records what each
phase built, for the team that runs installations.

| Phase | State |
|---|---|
| X0 ADR | Done (2026-12-06) |
| X1 Single-store mode | Done (2026-12-06) |
| X2 Store bundle | Done (2026-12-06) |
| X3 Release ZIP and installer | Done (2026-12-07) |
| X4 Licence and add-ons | Next |
| X5 Deploy, update, roll back from VS Code; health report | — |
| X6 Installations register | — |
| X7 Speed | — |

## X1 — single-store mode

### Switching it on

```
PLATFORM_MODE=single
PLATFORM_STORE_ID=<the store's ID on the platform>
APP_URL=https://admin.<customer-domain>
```

`App\Domain\Tenancy\Support\Edition` is the only place that reads the edition.
An unknown `PLATFORM_MODE` throws; `single` without a store ID throws when the
store is asked for. The store keeps its platform ID (Module 20 §50), so no ID
is assumed.

### Addresses

| What | Where |
|---|---|
| Admin | `APP_URL`, e.g. `https://admin.example.com`. Signed out, `/` opens the sign-in page (no platform home page, no sign-up link). |
| Shop | The store's own domain (`example.com`), from its Active domain record, exactly as on the platform. |

### What is not there

`EnforceEdition` (global middleware) answers **404** for the paths in
`Edition::platformOnlyPaths()`, before authentication or any controller.
API answers carry `"code": "not_in_this_edition"`.

| Surface | API (`/api/v1/…`) | Admin page |
|---|---|---|
| Super Admin | `super-admin/*` | `/super-admin/*` |
| Sign-up | `auth/register` | `/register` |
| Store requests | `public/store-requests` | (platform home page) |
| Certificates on Umar Techy's proxy | `public/tls-allowed` | — |
| Partners (resellers) | `partner/*` | `/partners`, `/partner/*` |
| Store switching | `store/switch` | — |
| Umar Techy billing | `billing/*` | `/billing` |
| App marketplace | `apps/*` | `/apps` |

Admin pages are matched only on the admin host, so the shop's own pages on the
store's domain are never caught.

Schedules that do not run (`routes/console.php`, `->when($platformOnly)`):
`billing:run`, `stores:lifecycle`, `resellers:follow-up`,
`store-health:snapshot`, `domains:check-connections`. Everything the store
needs keeps running (outbox, queue, backups, payments, shipping, marketing,
loyalty, affiliates, support).

### What the screen does

- The shared Inertia prop `auth.edition` is `platform` or `single`;
  `access.singleStore` reads it.
- The menu leaves out Package & billing, Apps, the platform sections and the
  partner portal (`NavItem.platformEdition`).
- A package limit says "ask the Umar Techy team: it comes as an update to your
  licence" instead of linking to billing.
- The setup checklist has no "first payment to Umar Techy" step
  (`StorefrontSetupService::launchRequiresPayment()` is false).
- Close store says what is true for an own installation: no billing, the data
  stays on the store's server, removal is done by the team on request.

### Tests

`tests/Feature/Tenancy/StandaloneEditionTest.php` (both editions: every
platform path is 404 in `single` and still there in `platform`; the store's own
API works; the admin host opens on sign-in; schedules; the checklist) and
`resources/js/lib/adminNav.test.ts` (the menu in both editions).

### Left for later phases

- Entitlements still come from the store's subscription row; X4 makes the
  licence their source in `single`.
- Platform staff cannot sign in to a standalone admin's platform pages (they do
  not exist); the support account the customer switches on (decision D3) comes
  with X5.

## X2 — store bundle

A store bundle is one encrypted file that carries a store from the platform to
its own installation.

### Two kinds

| Kind | What goes in | When |
|---|---|---|
| New store (`new`) | Catalogue, pictures, theme and pages, settings, payment, delivery and tax setup, roles and team. No customers, orders, carts, reviews or history; counters (coupon uses, ratings, reserved stock) start at zero. | A store the team prepared, opening for the first time on its own server. |
| Move a running store (`move`) | Everything the store has, with customers, orders, returns, support tickets, audit log and files. | A store already selling on the platform. It must be **closed on the platform first** (Module 20 §51), so nothing is ordered while it moves. |

`App\Domain\Tenancy\Support\StoreBundleMap` lists every store table as
configuration, operational (move only) or excluded; a test fails when a table
is added and not placed. Platform-only rows (Umar Techy invoices and their
payments, platform support desk tickets) never leave.

### Ready to leave the platform

`StoreBundleReadiness` checks what the store needs to open on its own: business
details, products, categories, branding, payment methods, policies, a
subscription (package), and a custom domain. Delivery, a warehouse and SEO are
advised, not required. A bundle is refused while a required step is open.

### The file

- A zip — `manifest.json` (format, release, store, mode, migrations, tables
  with row counts and SHA-256, files) + `data/<table>.jsonl` +
  `files/<disk>/<path>` — encrypted with libsodium secretstream
  (XChaCha20-Poly1305). A changed byte or a wrong key is refused.
- The key (43 characters) is shown **once**, when the bundle is made, and is
  stored nowhere. Keep it apart from the file.
- Encrypted columns (provider credentials, MFA secrets) are decrypted for the
  bundle and encrypted again with the new installation's `APP_KEY` on import.
- Permissions, themes and packages are carried by their natural key, not their
  platform ID. The store keeps its platform ID (Module 20 §50).
- Platform staff in the store's team become an "Umar Techy team" placeholder
  with no password; the store's own members keep their password, and two-step
  sign-in is set up again on the new server.

### Making one

Super Admin → a store → **Its own server** (role with the `stores`
capability, password step-up). The card shows readiness, the two kinds, and the
bundles made (kept `StoreBundleExport::KEEP_DAYS` = 7 days, then removed by
`stores:prune-bundles`; the record stays). Making, downloading and removing are
audited (`super_admin.store.bundle_*`).

From the command line:

```
php artisan stores:export <store> --mode=new|move [--out=DIR] [--check]
php artisan stores:import <file> [--key=...]     # on the store's own installation
```

### Importing

`stores:import` runs on an installation with `PLATFORM_MODE=single`,
`PLATFORM_STORE_ID` = the bundle's store, all migrations run and no store yet.
It checks the manifest, every checksum and the migrations, loads the rows in
one go, restores files, and opens the store (Active if it had opened before,
otherwise Setup), with its domain Active.

### Tests

`tests/Feature/Tenancy/StoreBundleTest.php`: every table placed; a store not
ready is refused; a running store moved with a new `APP_KEY` arrives whole
(orders, customers, credentials readable, members can sign in); a new store
carries no customers or orders and its counters are zero; a wrong key or a
changed byte is refused; a bundle for another store is refused; the Super Admin
API (roles, step-up, key once, download, remove); pruning; the commands.

### Open

- How long the platform keeps a moved store's data after the move (30 days
  proposed, owner to confirm). Until then the closed store follows the normal
  closure timeline.

## X3 — release ZIP, installer, install test

How the team uses it: [docs/deployment/standalone.md](../deployment/standalone.md).

### The release

`deploy/standalone/build-release.sh` builds `umartechy-shop-<version>.zip`
from a committed HEAD: the code without tests, docs and CI files, production
PHP packages, the built storefront and admin, and two marker files —
`RELEASE` (`git describe`, e.g. `v1.1.0-rc.4-27-g5e9234e`) and
`RELEASE_COMMIT`. Beside it: a `.sha256`, `install.sh` and
`env.standalone.example`. One release serves the platform and every store.

`config('edition.release')` reads `APP_RELEASE`, else the `RELEASE` file, so
every store bundle records the release that made it.

ZIPs are packed and unpacked with PHP's `ZipArchive`
(`deploy/standalone/release-zip.php`), not `zip`/`unzip`, which shared
hosting and Windows often lack. Unpacking refuses absolute paths and `..`.

### The installer

`install.sh` on the server (first install only — refused when a release is
already live): checks PHP 8.3 and the `zip`, `sodium` and `pdo_mysql`
extensions and the ZIP's checksum; unpacks into `~/shop/releases/<version>`;
links the shared `.env`, storage and `public/storage`; runs
`php artisan store:install`; caches; then switches `~/shop/current`. Nothing
is live before the switch. The same layout as the Hostinger pilot
(`deploy/hostinger/activate.sh`), so the X5 update script serves both.

`store:install` (`InstallStoreCommand`), six steps, stopping at the first
problem with what to fix: edition and key → database reachable and without a
store → migrations and reference data (`db:seed`) → `hosting:preflight` →
the bundle (key from `--key`, `STORE_BUNDLE_KEY`, or asked without echo) →
the shop and admin addresses and what is left by hand (DNS, certificate,
cron, two-step sign-in).

`hosting:preflight` now counts MariaDB 11.8 or newer as tested (CI proves it);
an older MariaDB is a warning, not a stop (`HostingPreflight::judgeDatabase`).

### The install test (CI)

Job `standalone-install`, on MySQL 8.0 and MariaDB 11.8, runs
`deploy/standalone/install-test.sh`:

1. build the release ZIP;
2. on a platform database: a demo store with its own domain, exported as a
   `new` bundle;
3. on a second, empty database: `install.sh` with the ZIP and the bundle,
   as on a customer's server (the hosting check runs for real);
4. served by PHP: the shop answers on its own domain with its name; the admin
   sign-in answers; the admin home goes to sign-in; Super Admin and sign-up
   answer 404 `not_in_this_edition`; the shop database has the products and
   no customers; a second install is refused.

`tests/Feature/Tenancy/InstallStoreCommandTest.php` covers the refusals
(platform edition, no bundle, no `APP_KEY`, a server that already holds a
store).

### Left for later phases

- Updating and rolling back a live store, and the VS Code tasks that call
  these scripts (X5).
- Entitlements from a signed licence instead of the subscription row (X4).
