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
| X4 Licence and add-ons | Done (2026-12-07) |
| X5a Update, roll back, domain and email check, VS Code tasks | Done (2026-12-08) |
| X5b Health report (with consent), support access | Done (2026-12-08) |
| X6 Installations register and fees | Done (2026-12-08) |
| X7 Speed | Done (2026-12-08) |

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

- Entitlements came from the store's subscription row; since X4 a valid
  licence decides them in `single` (see X4).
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

### A moved store's copy on the platform (D-open-1, owner 2026-12-08)

Making a **move** bundle (Super Admin or `stores:export --mode=move`) calls
`StoreLifecycleService::keepAfterMove`: the closed store's retention period
becomes 30 days from now (`MOVED_RETENTION_DAYS`), then `stores:lifecycle`
archives it as for any closed store. It only shortens, never lengthens; a store
on legal hold, or not closed, keeps its period. No retention reminder is sent
to the owner, whose shop is open on its own server. The store's history shows
"Moved to its own server" and the audit log `store.moved`. Until the 30 days
end, the store can still be reopened on the platform if the move does not go
ahead. Archiving removes nothing; deletion still needs its own approval.

Bug found and fixed with it: closing a store cancels its subscription, so the
readiness check "subscription" blocked every move bundle from Super Admin. For
a store closed here that check is now advised, not required (on its own
server the licence decides its package).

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
- ~~Entitlements from a signed licence instead of the subscription row~~ (done in X4).

## X4 — licence and add-ons

Decisions D5, D7 and D12; ADR-006 §3.5 (with its "As built" notes).

### The keys

The owner runs `php artisan licence:keygen` once on the **platform** server. It
prints two lines and writes nothing:

- `LICENCE_SIGNING_KEY=…` goes in the platform's `.env` only: never in Git, a
  release or a chat. Keep a copy with the platform's other secrets.
- `'<key id>' => '<public key>'` goes in `config/licence.php` under
  `public_keys`, is committed and released.

No key is in the code until the owner adds one. Until then every installation
says its licence "cannot be checked yet" (code `no_public_key`), and Super
Admin says so too. To replace a key: `licence:keygen --force`, sign with the
new key, keep the old public key listed until every licence has been reissued.

### The file

```json
{ "licence": { "format": 1, "licence_id": "<ULID>", "customer": "…", "store_id": 12,
               "store_name": "…", "domains": ["alitraders.pk"], "package": "business",
               "addons": [{ "key": "loyalty.points", "value": true }, { "key": "max_products", "value": 5000 }],
               "updates_until": null, "issued_at": "2026-12-07T10:00:00Z" },
  "key_id": "<16 hex>", "signature": "<base64 Ed25519>" }
```

The signature covers the `licence` object as canonical JSON: keys sorted, no
escaped slashes or Unicode (`Licence::canonical`). It holds no secret and no
personal data.

### Issuing (platform)

- Super Admin → the store → **Licence**: package, extra features, higher
  limits, domains, optional "updates until". It shows what the package
  already gives: a feature it has cannot be ticked, and a limit it does not
  set (no limit) cannot be raised. **Sign and download** asks for step-up,
  keeps the signed file in `store_licences` (so it can be downloaded again)
  and writes `super_admin.store.licence_issued` to the audit log. Reading
  needs the `view` capability; issuing and downloading need `stores`.
- The same from the command line, for the team's tasks:
  `php artisan licence:issue <store> --package=business --addon=loyalty.points --addon=max_products=5000 --domain=alitraders.pk --out=licence.json`.
- `LicenceIssuer` refuses a package that does not exist, an add-on that is not
  an entitlement (or a feature not built yet), a number for a feature, a
  limit below 1, a key listed twice, a host name that is not one, and more
  than 10 domains.

### Checking (the store's own server)

- `InstalledLicence` reads `config('licence.path')`
  (`storage/app/private/licence.json`). It checks the signature against the
  public keys in the code, then that the store ID is this installation's.
  The answer is kept until the file changes. There is no call home.
- With a valid licence, `EntitlementService` (and the admin's menu, and the
  usage page) use the licence's package with its add-ons
  (`LicensedEntitlements`):
  - a feature add-on turns the feature on;
  - a limit add-on raises the package's limit and never lowers it;
    `unlimited` removes it;
  - a limit the package does not set stays unlimited.
- Without a valid licence (missing, changed by hand, another store's, a key
  this release does not know) the store keeps the package it came with. The
  admin shows a warning on every page. **The shop never closes because of the
  licence.**
- Putting a licence in place: `sh install.sh <zip> <bundle> licence.json`
  on the first install, `php artisan licence:install <file>`, or the admin's
  **Settings → Licence** (owner or `settings.manage`, step-up). An invalid
  file is refused and the licence already there stays.
- `php artisan licence:status` (`--json` for scripts) shows the licence and
  exits 1 when it is not valid. The X5 update task reads it. It warns when
  the release is newer than "updates until", or the shop's address is not one
  of the licence's domains. Neither warning makes the licence invalid.

### What a licence is not

PHP is readable source, so a determined customer can change the code that
checks the licence. The licence stops casual misuse. The contract (D5) and
the team's updates (D6) do the rest. Public keys are read only from the code,
never from `.env`, so a customer cannot list their own key and sign their own
licence.

### Tests

- `tests/Feature/Licensing/LicenceTest.php`:
  - signing and checking, including a changed file, an unknown key, no key
    and another store's licence;
  - canonical JSON, and "updates until";
  - the issuer's refusals;
  - entitlements from the licence, with add-ons that raise and never lower;
  - the platform ignores licence files;
  - the four commands;
  - the Super Admin API with roles, the audit log and the key never stored;
  - the store's Settings → Licence API, the admin menu and the warning.
- `resources/js/test/storeLicence.test.tsx`: the issue dialog sends only what
  the package does not already give, then downloads the file.
- `resources/js/lib/adminNav.test.ts`: the Licence page exists only in `single`.

## X5a — update, roll back, domain and email check, VS Code tasks

ADR-006 §3.6; the team guide is docs/deployment/standalone.md (the tables of
tasks and steps are there, not repeated here).

### On the server (in the release)

- `deploy/standalone/update.sh` and `rollback.sh`: the same release layout as
  install.sh (`releases/<name>`, `shared/`, `current`). The live release
  changes only at the last step.
- `php artisan store:db-snapshot <file>` writes the database before an update
  (MysqldumpStrategy: `--single-transaction`, credentials through a temporary
  defaults file, the "Dump completed" marker checked). `store:db-restore
  <file> --force` drops every table, then loads the file. That way a table a
  newer release created does not stay behind and break the next migration.
  It refuses a file without the completion marker, and both commands refuse
  the platform.
- `licence:status --for-update` also exits 1 when the release is newer than
  the licence's "updates until"; update.sh reads it.
- `php artisan domains:check-dns [domain] --ip= --admin= --dkim-selector=* --json`
  (`DomainDnsCheck`):
  - A records of the shop, `www` and the admin address (the shop and admin are
    required);
  - SPF: one record, not `+all`; it is required when `MAIL_FROM_ADDRESS` is on
    this domain;
  - DKIM at `<selector>._domainkey`, only when a selector is given;
  - DMARC with its policy;
  - MX.

  It exits 1 when a required row fails. Without a domain it takes the store's
  primary own domain. MX lookups are behind `MxResolverContract`, beside
  `DnsResolverContract`, so that contract's fakes stay unchanged.

### On the team's computer

- `deploy/standalone/new-customer.sh <folder>` makes or refreshes a customer's
  folder from `deploy/standalone/team/`: `remote.sh`, `server.sh`,
  `tasks.json`, `customer.env.example`, README.
- `remote.sh <action>` copies the scripts (and the ZIP, bundle or licence an
  action needs) to `~/<shop>-upload/` with scp, then runs `server.sh <action>`
  there over `ssh -t`, so the bundle key and the rollback confirmation are
  typed on the server. It refuses a `customer.env` still holding `CHANGE`.
  After an install it deletes the bundle from the server.

### Tests

- `tests/Feature/Domains/DomainDnsCheckTest.php`:
  - a domain set up well;
  - addresses pointing elsewhere;
  - no server address given;
  - SPF problems (two records, `+all`, bare `all`), DKIM, DMARC and MX;
  - the command in both editions;
  - the database commands' refusals.
- `LicenceTest`: `--for-update` past "updates until".
- `deploy/standalone/install-test.sh` (CI, MySQL and MariaDB):
  - update without a licence is refused;
  - forced update;
  - rollback with the database undoes a change;
  - rolling back twice goes forward;
  - the snapshot is not used twice;
  - `server.sh status` and `domains:check-dns`.

## X5b — support access and the health report

ADR-006 §3.7 and decisions D3 and D9. Both live on the store's own server, in
Settings → **Licence & support**, and the decisions are the **owner's**:
someone with `settings.view` sees the state, and only the owner changes it.
On the platform the screens and API answer 404 (`not_in_this_edition`).

### Support access (D3)

- The team's address comes from `STANDALONE_SUPPORT_EMAIL` in the server's
  .env, set by the team. Without it the switch is off and says why.
- Turning it on (owner, step-up) creates a `support_access_grants` row for 24
  hours, 3 days or 7 days (`SupportAccess::DURATIONS`). The team gets the
  **Administrator** role, never Owner:
  - first time: an invitation through the normal team flow
    (`StoreTeamService::invite(..., takesSeat: false)`);
  - later: its suspended membership is made active again.
- Turning it on while it is on makes it longer, counted from now. It does not
  add a second grant.
- The support account takes **no seat**. `seatsUsed()` leaves out that
  address in single mode, for members and open invitations.
- Access ends when the owner turns it off, or when the time runs out
  (`support-access:expire` runs every 5 minutes). When it ends, the membership is suspended, an open invitation is revoked,
  and every session of the account is revoked (`UserSessions::revokeAll`).
- Audit events:
  - `store.support_access_granted`, `store.support_access_extended`;
  - `store.support_access_ended`, `store.support_access_expired`.

  The team's own actions are logged under its own account.
- The card shows:
  - the end time;
  - whether the account is ready or invited;
  - when the team was last in the admin (its newest session);
  - the last five grants.

### Health report (D9)

- Off until the owner agrees. The consent is kept in `standalone_installations`
  (who changed it, when), not in the settings registry, because anyone with
  `settings.manage` may change registry keys. Audit events:
  `store.health_report_agreed` and `store.health_report_stopped`.
- `HealthReporter::build()` gathers the following:

  | Kind | Fields |
  |---|---|
  | Release | release and commit |
  | Software | PHP and database versions |
  | Licence | licence id and its state |
  | Health | the overall result and each check's result (Module 24 `HealthCheckRunner`) |
  | Backups | last verified backup and its age |
  | Queues | failed jobs, waiting and failed outbox messages |
  | Errors | errors in the log over 24 hours |
  | Disk | free disk |

  It has no names, emails, addresses, domains, customers, orders or store
  content. A test checks the owner's and staff's emails, the store name and
  the domain are not in it.
- The owner sees the exact data before agreeing ("What is sent").
- `standalone:health-report` runs daily at 06:15 UTC. "Send now" is throttled
  to 3 in 10 minutes. It sends only when all of these hold:
  - the owner agreed;
  - `STANDALONE_REPORT_URL` is an https address;
  - the licence is valid.

  It POSTs `{licence, report}` and records the result (sent or failed, with
  the error) on the server.
- **Platform**: `POST /api/v1/public/installation-reports`:
  - no session; throttled to 30 a minute; body at most 32 KB;
  - platform only: a store's own server answers 404.

  The licence is checked with the platform's own public keys and must be for
  `report.store_id`, and that store must exist on the platform. Only the known
  fields are kept (`installation_reports`); unknown keys and malformed check
  names are dropped. A licence is not secret, so a report is the
  installation's own word. It is shown as such, and nothing acts on it by
  itself.
- Super Admin → the store → Licence shows the newest report.
  `installations:prune-reports` (daily, platform) keeps 180 days.

### Data

- New tables: `support_access_grants`, `standalone_installations`,
  `installation_reports`.
- They are never in a store bundle (`StoreBundleMap::EXCLUDED`). A moved
  store starts with no grants and no consent.
- Closing a store keeps the grants, as part of the access record
  (`StoreDataMap` RETAIN). It removes the consent and the reports (PURGE).

### Tests

`tests/Feature/Standalone/SupportAndHealthReportTest.php`:

- support access:
  - on, off, on again, longer;
  - owner only;
  - invitation, then reactivation;
  - expiry signs the team out;
  - no seat;
  - a server without the address;
  - the platform answers 404.
- the health report:
  - nothing is sent without consent;
  - the preview has no personal data;
  - sent with consent, and a failure is recorded;
  - building on a fresh server.
- the platform side:
  - a report is accepted with a valid licence;
  - a changed licence, another store's id and a bad status are refused;
  - only known fields are kept;
  - Super Admin sees the newest report;
  - pruning;
  - a store's own server answers 404.

`resources/js/test/licenceSupport.test.tsx` covers both cards and the Super
Admin view. `StepUpTest` covers `POST /store/support-access`.

## X6 — the Installations register and fees

ADR-006 §3.8, decisions D2, D6 and D7. Platform only: Super Admin →
**Installations** (the list), and on a store's page the **Installation**
card.

### What it records

| Table | Holds |
|---|---|
| `installations` | One row per store on its own server: customer, shop domain, admin address (https), hosting (Umar Techy's or the customer's, and the company), status (`preparing`, `live`, `retired`), the release the team last put there, installed and last-update times, whether a daily report is expected, and notes. |
| `installation_events` | What the team did: installed, updated or rolled back (each with the release now on the server), or a note. |
| `installation_fees` | The one-time fee and paid changes. Amount in minor units, in `billing.currency`. Status `due`, `paid` (with the payment's reference) or `waived`. |

- No password, key or SSH detail of the server is kept. The form says so;
  those stay in the customer's folder.
- Fees follow D7:
  - there are only two kinds, the one-time fee and a paid change;
  - an update is never a fee by itself;
  - one one-time fee per installation (unless it was waived);
  - amounts are as agreed with the customer, and no tax is worked out here.
- The release and dates are the team's record (D6). The newest health report
  is shown beside them. When its release differs, the card says so, so a
  missed record is noticed.

### Who may do what

| Action | Needs |
|---|---|
| Read the list and a store's entry | `view` |
| Add, edit, record what was done, retire (step-up), bring back | `stores` |
| Add a fee; record it paid or waive it (step-up, Idempotency-Key) | `billing` |

These are set in `PlatformRoles::ROUTES`. Every change is audited
(`super_admin.installation.*`) under the store's id.

### Alerts

`installations:watch` runs daily at 09:00 UTC, after the servers' 06:15
reports. For every live installation that expects reports, it raises an
alert when:

- its newest report says **critical** (the failing checks are named), or
- no report has come for `Installation::SILENT_AFTER_HOURS` (48).

At most one alert is raised per installation per day (`last_alert_on`). It is
an outbox event `installation.alert`, handled by `CriticalAlertNotifier` like
every other critical alert: email, WhatsApp when set up, the log and the
audit. What to do is in docs/security/incident-response-runbook.md,
"Installation alert".

### Data

- Never in a store bundle (`StoreBundleMap::EXCLUDED`).
- Kept when a store is closed (`StoreDataMap` RETAIN): the fees are
  financial records.

### Tests

- `tests/Feature/Standalone/InstallationRegisterTest.php`:
  - adding a store, its domain and admin checks;
  - recording installed, updated, rolled back and a note;
  - retire and bring back;
  - fees under D7: no update fee, one one-time fee, paid needs a reference,
    waive;
  - the roles (`stores`, `billing`, read-only);
  - the list with its filters and counts;
  - the alerts and their once-a-day limit;
  - 404 on a store's own server.
- `resources/js/test/installations.test.tsx`: the list, adding a store,
  recording a payment, and reading only.

## X7 — speed (D11)

ADR-006 §3.9. Two things a shopper feels: how much JavaScript a storefront
page downloads, and how heavy its product pictures are.

### Storefront JavaScript budget

- `scripts/storefront-budget.mjs` (`npm run budget`) reads
  `public/build/manifest.json` after `npm run build` and adds up, gzip, what a
  browser downloads for each storefront page: the entry, the page's chunk and
  every chunk they import statically. It fails when a page, the entry or the
  CSS is over `scripts/storefront-budget.json`.
- The budget (KB, gzip): Home, Catalog and Cart 160, Product 162, Checkout
  166, the entry 120, CSS 20. Measured after X7: Home 150, Product 153,
  Checkout 157, CSS 17. Raise a number only on purpose, in its own commit,
  saying why.
- CI step "Storefront speed budget" runs it after the build on every push.
- Made lighter for it (about 16 KB gzip off every storefront page): the admin
  language store moved to `resources/js/lib/adminLanguage.ts`, so
  `datetime.ts` (used by the storefront) no longer pulls in the admin
  dictionary; `preferences.ts` loads the admin API only when it saves a
  preference. What is left in the entry is the framework (React DOM,
  Inertia, axios).

### Product pictures

- On upload, after the existing check and re-encode (`ImageReencoder`),
  `App\Support\ImageOptimizer` (GD):
  - keeps the picture no larger than `storefront.images.stored_max_dimension`
    (2048 px on its longest side);
  - writes WebP when the server's GD can (`STOREFRONT_IMAGE_WEBP`, on by
    default), otherwise JPEG or PNG as before; a PNG with transparency keeps
    it;
  - writes smaller copies at `storefront.images.widths` (320, 640, 1024),
    only those narrower than the picture, named `<name>-<width>w.<ext>`.
- `product_images.sizes` (JSON, width → path) lists the copies. `null` means a
  picture stored before X7.
- The storefront sends `srcset` with each picture; the product page and the
  product card give `sizes`, so a phone downloads the 320 or 640 copy. The
  product page's main picture is `fetchpriority="high"`. The cart, wishlist
  and admin thumbnails use the 320 copy.
- Removing a picture removes its copies; duplicating a product copies them; a
  store bundle carries them (`StoreDataMap::FILE_SETS`), so a moved store
  keeps them.
- `php artisan images:optimize [--store=] [--limit=]` makes pictures stored
  before X7 light. Safe to run again and to stop: the new files are written,
  the row points to them, then the old file is removed. A picture whose file
  is missing is skipped and counted.
  - `install.sh` runs it on a first install.
  - After an update, the team runs the task **Optimize product pictures
    (after the update is checked)** (`server.sh images`). Because the old
    files go, it ends "Roll back with the database" for that update (code-only
    rollback still works); it asks for `IMAGES` to be typed (or `YES=1`).
  - On the platform: run `php artisan images:optimize` once after deploying
    X7.
- `hosting:preflight` shows "GD writes WebP" (not required: without it
  pictures stay JPEG/PNG, still resized).

### Tests

- `tests/Feature/Storefront/ProductImageSizesTest.php`: a large upload stored
  at 2048 px as WebP with its copies and `srcset`; a small transparent PNG;
  no WebP on the server; duplicating copies the files; `images:optimize`
  converts an old picture, removes its old file and skips it the next time.
- `ProductImageTest` (WebP stored), `StoreBundleTest` (copies travel in the
  bundle).
- `resources/js/test/theme.test.tsx`: the product card gives `srcset` and
  `sizes` only for a picture that has copies.
- CI: the storefront budget.
