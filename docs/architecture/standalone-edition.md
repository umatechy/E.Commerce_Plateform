# Standalone Edition — how it is built

The decision and the owner's choices are in
[ADR-006](../adr/ADR-006-standalone-edition.md). This page records what each
phase built, for the team that runs installations.

| Phase | State |
|---|---|
| X0 ADR | Done (2026-12-06) |
| X1 Single-store mode | Done (2026-12-06) |
| X2 Store bundle | Next |
| X3 Release ZIP and installer | — |
| X4 Licence and add-ons | — |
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
