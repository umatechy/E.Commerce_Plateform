# Requirement Gap Matrix — Phases B0–B26 vs Source Specifications

Date: 2026-09-30 · Baseline: `main` at `dd5ad1a` (B26 merged) · Sources: [`docs/source/`](../source/README.md)

This is the Requirement Gap Matrix required by the Master Development Prompt §5.
It compares what phases B0–B26 built against the SRS v1.0 requirement IDs and
Module Blueprints 01–35. It is the first comparison made against the real
specification files. Earlier phases worked from chat copies, and until today no
repository document named Modules 01, 26 and 28.

## How to read this

**Status** is the state of the backend capability in the code:

| Mark | Meaning |
|---|---|
| ✅ | Implemented and covered by automated tests (per the phase checkpoint). Not yet verified in production. |
| 🟡 | Partly implemented. The gap column says what is missing. |
| ❌ | Not implemented. |
| ➖ | Not applicable yet (the capability it constrains does not exist). |
| ⚪ | Cannot be judged from the repository (needs a deployment, an audit or a business decision). |

**Priority** follows SRS §51 (P0 safety/security/core commerce, P1 production
commercial operation, P2 controlled rollout, P3 future). The priorities are
**proposed by this review**. The SRS does not assign priorities to individual
IDs, so the project owner should confirm them.

**Method and limits.** For this review I read the SRS in full, the section lists
of all 35 blueprints, every phase's "explicitly deferred" and "out of scope"
lists (`docs/development/bNN-inspection-findings.md`, `docs/checkpoints/`), and
probed the code (domains, models, 94 migrations, route files, schedules, UI
pages). It is a document-level and code-probe review. It is not a
section-by-section audit of every blueprint's 80–120 sections. That audit
belongs to the Step-1 inspection of each future phase. URS v1.0 and Technical
Architecture v1.0 arrived after this review was written and are now in
`docs/source/`. §5 records the owner's answers.

---

## 1. Headline findings

1. **6 of 35 modules have no implementation at all:** 18 Animation, 25 PWA, 26
   AI, 27 Marketplace, 28 Affiliate & Reseller, 35 Future Expansion Framework.
   Module 01 has no phase of its own. Its framework items are spread across
   other modules (see §2).
2. **Module 34 is only partly built.** Its name is *Help, Support &
   Documentation*. B26 built the ticket system (§16–23). The knowledge base,
   help center, contextual help, onboarding, release notes, changelog and
   troubleshooting framework (§6–15, §24–60; SRS SUP-001, SUP-005, SUP-006) do
   not exist. The B26 report calls the module "complete". That is true for
   tickets only.
3. **Most modules exist only as APIs. There is no admin UI for them.** Store
   admins get pages for Orders, Inventory, Billing, Store Health and Support
   only (`routes/web.php`). There are no pages for products, categories,
   customers, shipping, payments, promotions, marketing, SEO/content, theme,
   domains, settings, notifications, reports, backups, developer apps or staff.
   Super Admin has one page (support). Every blueprint lists "Admin
   Capabilities". A store owner cannot run a store without these screens.
   **Closed in B31 (gap G6):** the Store Admin and the Super Admin now have
   pages for every capability the API has. What the API itself lacks is listed
   in `docs/development/b31-inspection-findings.md` (customers first: gap G7).
   **Closed in B32 (gap G7):** customer list, detail, groups, tags, notes,
   blocking, import/export and guest conversion; most B31 items too
   (`docs/development/b32-inspection-findings.md` §4).
4. **Store staff cannot be managed.** There is no API or UI to invite staff,
   assign roles or remove members (Module 02 §18, §29; SRS STORE-007). Stores
   get three seeded roles (owner, manager, staff). The blueprint lists seven.
   Custom roles (§17) are not built.
5. ~~There is no tax calculation.~~ **Built in B46** (owner decision 1): a
   configurable tax engine with no built-in rate (classes, rates by country and
   region, inclusive/exclusive prices, exemptions, snapshots on orders). The
   store enters its own rates.
6. **No real payment or courier provider is integrated.** Only COD, bank
   transfer and mock gateways exist (SRS PAY-002, PAY-005; SHIP-007).
   JazzCash, Easypaisa and a Pakistani courier need live credentials and a
   provider choice.
7. **Security controls the SRS requires are missing:** MFA (AUTH-006, AUTH-007),
   stronger Super Admin authentication and step-up (AUTH-012, SA-004), request
   and correlation IDs (API-011), dependency scanning and CI security gates
   (SEC-013, SEC-014), and an incident-response runbook (SEC-015).
8. **Localization is not built:** no multi-language support and no RTL (SRS
   LOC-001, LOC-002, LOC-006). Urdu/RTL is named repeatedly in the blueprints.
   The `store.timezone` setting exists but no date logic reads it
   (DATA-010, LOC-004).
9. **Customer Management (Module 10) has large gaps:** no customer groups, tags,
   notes, blocking, merge, import or activity timeline (§24–33, §47–57), and no
   guest-to-account conversion (§9). B25 built the storefront account only.
10. **Operational gaps:** backups are created manually only, with no schedule
    (BKP-001). No restore rehearsal (BKP-007). Health checks raise no alerts
    (HEALTH-005). No end-to-end tests run in CI; Playwright is installed but has
    no tests (TEST-009). No OpenAPI documentation (API-012). No sandbox
    environment (API-017).

---

## 2. Module coverage (Blueprints 01–35)

| # | Module | Phase | Status | Built | Main blueprint gaps |
|---|---|---|---|---|---|
| 01 | Complete Platform Structure | B0 (foundation) | 🟡 | Modular monolith, ADR-001–005, one codebase, entitlement tiers | Foundation map; its items live in other modules. Self-service onboarding flow §16 is only partly covered by B24's launch checklist |
| 02 | Authentication, Users, Roles & Permissions | B1 | 🟡 | Staff login/register, Sanctum, roles and permissions, policies, super-admin impersonation with reason | Staff invitation (§18), member management (§19, §29), custom roles (§17), 7 predefined roles (§6), MFA (§13), session/device management (§12), email verification for staff (§10), ownership transfer (§21) |
| 03 | Multi-Tenant & Store Management | B1, B44, B45, B51 | 🟡 | Tenant resolution, `BelongsToTenant`, store roles seeding, domain/slug routing; B44 stages and setup checklist; B51 lifecycle (suspend with reason, close, 90-day retention, archive, restore, legal hold, permanent deletion with backup and final check), read-only admin for non-operational stores, owner data export (§33–37, §40) | Ownership transfer (§28), cloning (§52), store import (§41) |
| 04 | Subscription, Packages & Entitlements | B2 | 🟡 | Packages, entitlements, usage counters, trial dates, subscription lifecycle | Add-ons (§23–24), promotional entitlements (§25), contract overrides (§27), package versioning (§19), threshold alerts (downgrade preview §22, §47: built in B47) (§42); Business/Premium numeric limits unset by design |
| 05 | Storefront | B24 | 🟡 | `/shop/{slug}` and custom domains, catalog, search, product pages, cart, guest checkout, SEO, launch flow; reviews and ratings (§27, §14, §55) and units sold on Business/Premium (owner decision 15) | Review images (§27), sort by rating (§19), review request emails (M15 §32), RTL/multi-language (§40–41) (B38 built storefront languages), collections (§16) built in B39, maintenance/coming-soon modes (§57–58), preview/publish of storefront config (§86–88), image renditions (§50), recommendations (§66), page CSP |
| 06 | Product & Catalog | B3 | 🟡 | Products, variants, statuses, visibility, images, slugs, SKUs | Per-category manual order (§94), variant generation (§10), versioning (§59), search index (§54–55), catalog events (§57). B39 built collections (§34), tags (§35), featured (§37), relationships (§38), bulk operations (§46–47, without stock reference) and duplication (§60); B40 built CSV import/export (§48–51); B43 built badges (§36), featured ranking and sort priority (§37, §93) |
| 07 | Category, Brand & Attribute | B3 | 🟡 | Category hierarchy, brands, attributes, values | Merge (§59–61), taxonomy redirects (§63–64), taxonomy import/export, connect external catalogue (§105, needs a provider), AI taxonomy (§102, Module 26). B45 built starter (category) templates (§20, §105–106) with Urdu text, Super Admin template management (§101) and store-to-template (Module 03 §52). B42 built attribute localization (§38). B41 built attribute groups/sets (§28, §44), colour type, product specifications (§41), category attributes and faceted filters (§18–19, §45–49) |
| 08 | Inventory & Stock | B4 (+B8), P4a | 🟡 | P4a: stock planning (reorder suggestions from sales), supplier receipts, transfers between locations (`inventory.advanced`). Warehouses, on-hand/reserved/available, reservations with expiry, movements ledger, fulfilment commit; returns into stock and a separate damaged balance (B33/B34, §46–47) | Transfers (§37–40), stock counts (§35–36), purchase receiving (§41), costing (open decision, §43), adjustment approval (§34), import/export, backorder/preorder |
| 09 | Order Management | B5 | 🟡 | Order engine, 17-state machine, snapshots, idempotency, timeline, cancellation | Returns workflow (§45–48), exchanges/replacements (§53–54), order edits/adjustments (§38–40), notes/tags/priority (§31–33), export (§66), outbound order webhooks exist via B18 |
| 10 | Customer Management | B5/B6/B25 | 🟡 | Store-scoped customers, registration/login, profile, address book, order history, password reset, erasure/export (B22) | Groups, tags, segments at Module 10 (§24–27), notes (§32), activity timeline (§33), blocking (§30–31), merge and duplicate detection (§56–57), import (§47–49), guest-to-account conversion (§9), email verification, email/phone change verification (§67) |
| 11 | Cart, Wishlist & Checkout | B6 | 🟡 | Cart, wishlist, one-shot checkout, server repricing, reservation, idempotency | Multi-step checkout session state machine (§42–45), multiple wishlists (tax §28: B46) (§65), cart merge rules for guest login (§22) to confirm |
| 12 | Payment Management & Gateways | B7, B48 | 🟡 | Provider abstraction, COD, bank transfer, mock redirect, webhooks (HMAC + event dedupe), refunds; B48: JazzCash and Easypaisa mobile-wallet adapters (not yet verified in their sandboxes; production closed until then), Test wallet, attempts, retry, unknown-state handling, reconciliation jobs (§53–55), limits (§37), store bank details and COD limits, timestamp replay window (§29), provider refunds where supported, findings — docs/architecture/b48-payment-gateways.md | Sandbox verification of the real adapters (owner credentials), cards (§22, provider not chosen), fees (§38), payment-method discounts (§39), split payments (§40), disputes (§52) |
| 13 | Shipping & Delivery | B8, B49 | 🟡 | Zones, methods, rates, pickup locations, shipments, tracking, mock courier webhooks; B49: courier contract + Test courier, "another courier", courier accounts, labels (§55–56, 4×6 PDF with Code 128), cancel before pickup with stock back (§72), tracking polling with back-off and signed notifications (§53–54), cash-on-delivery remittance (§41), returned to sender (§68–69), return parcels (§70); order reservations no longer expire (Module 08 §21) — docs/architecture/b49-courier-shipping.md | A real courier adapter (none verified), courier rate quotes (§38), pickup requests, shipping classes (§23), split-shipment allocation (§66), cutoff/holiday calendars (§36–37), configuration versioning (§80) |
| 14 | Discounts, Coupons & Promotions | B9 | 🟡 | Percentage/fixed/free-shipping promotions, coupons, targets, usage limits, order snapshots | Buy X Get Y (§13–14), tiered quantity (§12), customer group/segment/first-order (§17–20), payment-method discounts (§16), bulk codes (§49–51), preview/versioning (§59, §65–67) |
| 15 | Marketing & Customer Engagement | B10, P4b | 🟡 | P4b: automations — welcome, thank-you after delivery, win-back, birthday (`marketing.advanced`). Campaigns, whitelisted segments, email opt-in, abandoned-cart detection | SMS/WhatsApp/push channels (§22–26), other triggers (beyond the P4b four; post-purchase, win-back…, §29–44), send windows/frequency caps (§17, §50), approval/versioning (§68–69), attribution (§60–63), A/B testing (§64) |
| 16 | SEO & Content | B13 | 🟡 | SEO settings, metadata, canonicals, redirects, sitemap, robots, content pages, sanitization | Blog/articles (§22), landing pages and content blocks (§20–21), revisions/preview (§24–25), multilingual/hreflang (§27), custom head/scripts (§28), verification (§29), SEO diagnostics (§33) |
| 17 | Theme, Branding & Design System | B15 (+B31, B36, B59) | 🟡 | B59: theme and brand colours from the uploaded logo (accessible derived colours, button text and hover tokens; docs/architecture/b59-logo-colours.md). Theme library of 5 themes by package (B36: Classic, Minimal, Modern, Boutique, Bold), selection, inheritance platform → theme → store, tokens (colours, two self-hosted fonts, radius, shadow, density), layout (header, hero, cards, columns, width, sticky, footer), 15 section types with package rules and fixed/free order, draft/preview/publish/rollback, custom CSS, package fallback on downgrade | Dark mode (§32), RTL (§9, G11), logo/favicon upload with SVG sanitization (§7), scheduling (§39), immutable per-version theme records (§17), import/export (§43), custom components (§37), quick view and ratings on cards, product detail presentation settings (§27) — docs/development/b36-inspection-findings.md |
| 18 | Animation & Interaction | B36 | 🟡 | Motion tokens and 5 profiles (none, minimal, standard, premium, playful) with intensity, by package; hover lift/zoom/second image, press feedback, page entry, reveal on scroll with capped stagger, add-to-cart confirmation after the server; reduced motion always honoured | Scheduling (§39), carousel and gestures (§24–25), shared-element page transitions, animation analytics events (§46), separate motion revisions (motion is part of the theme publication) |
| 19 | Domain Management | B14, S2a | 🟡 | S2a: steps to live (TXT, A record, certificate), on-demand TLS check, public only on the store's own domain, launch requires it; the server side (S2b) is open. Platform subdomains, custom domains, DNS TXT verification, primary domain, SSL status field | Real SSL provisioning (§17–18), HTTP verification (§16), registrar/managed domains (§19), automated re-verification |
| 20 | Hosting & Infrastructure | B20, H1 | ✅ | H1: prepared for Hostinger shared hosting, unproven until the pilot (`docs/deployment/hostinger.md`). Health endpoint, Dockerfile/compose, Nginx/PHP-FPM/Supervisor templates, responsibility matrix | Actual provisioning is out of scope by design |
| 21 | Notifications & Communication | B11, B50 | 🟡 | Templates, messages, delivery attempts, suppressions, email channel, preferences/unsubscribe; B50: WhatsApp (Meta Cloud API) and SMS (Twilio, gated) adapters, order updates by channel, consent, signed delivery webhooks, STOP/START, daily limit, WhatsApp alerts | Push provider and device tokens (§20), a Pakistani SMS adapter, localization (§15), conversation inbox |
| 22 | Reports, Analytics & Dashboard | B12 | 🟡 | Store dashboard, reports, async CSV exports; P3: reports by package (`reports.advanced`), categories & brands report (§18), Premium Analytics — period comparison (§13), net sales (§15), new/returning, retention cohorts (§19), cart conversion (§21) | View/checkout funnel (no such events recorded yet, §21–22), scheduled/saved reports (§41–42), attribution/sessions (§51–52), analytics for modules not yet built |
| 23 | Backup, Restore & Data Protection | B19 | 🟡 | Backups, verification, expiry, protected restore jobs | Scheduled automatic backups, media/file backup, off-site/S3 adapter, restore rehearsal, RPO/RTO (business decision) |
| 24 | Store Health, Monitoring & Resource Usage | B21 | 🟡 | Per-store health snapshots, platform outbox/API monitoring | Alert delivery (HEALTH-005), storage/bandwidth usage, host metrics (out of scope) |
| 25 | PWA / Mobile Experience | B55 | 🟡 | Per-store manifest, scoped service worker (versioned, store-isolated caches; live data and private pages never cached; retires when the app is off or the shop not open), branded offline page, offline notice and online-only checkout, install offer (Android) and iPhone guidance, update prompt, phone tab bar, app icon in 192/512, Mobile app admin page with checks and counters, push subscription foundation (encrypted, store-scoped) and VAPID key command — docs/architecture/b55-pwa.md | Push delivery (Module 21 web push channel), app shortcuts beyond the manifest, offline wishlist, performance budget and web-vitals monitoring (§45–46), configuration versions with drafts (§80–81) |
| 26 | AI Features | — | ❌ | `ai.recommendations`/`ai.chatbot` entitlement flags only (unused) | Whole module |
| 27 | App / Plugin Marketplace & Integrations | B56, P4c | 🟡 | P4c: installing apps needs `integrations.advanced` (Business+). Registry of apps and versions (scopes, events, settings form, data use), two-person review checklist and publication, store catalog and installation with consent and step-up, OAuth authorization-code connection (one-time code, client secret, credentials made at exchange, shown once), scoped API key and webhooks per installation, schema-driven encrypted settings, update with re-consent, pause, uninstall (access ends at once), kill switch with exact resume, usage and health — docs/architecture/b56-marketplace.md | Paid apps and billing (§61–62), plugin code, storefront/checkout/admin UI extensions and extension jobs (§48–53), write scopes, developer portal and sandbox store (§69–70), signed packages (§22), app reviews and ratings (§67) |
| 28 | Affiliate & Reseller Program | B57, B58 | 🟡 | B57 store affiliate program (docs/architecture/b57-affiliates.md). B58 platform reseller program: tiers (partner price, first-invoice and renewal commission, renewal months, hold, store creation), invitation or application with approval, partner portal with two-step sign-in, sign-up link and stores created for clients (Module 03, client owns the store, idempotent), manual reassignment, partner price on every Umar Techy invoice and plan change, commissions from paid invoices with credit notes taken back, payouts per currency (full account after step-up, audited), termination — docs/architecture/b58-resellers.md | Sub-resellers and commission split (§31–32, "future"), wholesale billing to the reseller, time-bound delegated access inside client stores (§30), tiered or per-product affiliate rates, automatic payouts, tax on commissions, partner-audience help articles |
| 29 | Billing, Invoices & Renewals | B23 | 🟡 | Package prices, invoices, hourly renewal/dunning, manual payments, revenue summary; B47: plan changes with proration and preview (§47–49), account credit (§45–46), credit notes and refunds (§42–43), approval (§92), payment notices (§73–74, §79), PDF documents (§75–76), platform tax setting (§57) | Card gateway (B48), debit adjustments (§44), add-ons (§50), usage/overage billing (§52–54), statements (§77), reseller/domain/marketplace billing |
| 30 | Umar Techy Super Admin | B16, B29, B51, B52 | 🟡 | Dashboard, stores, users, packages, impersonation with reason, backups/health oversight; step-up (B29); store lifecycle control (B51); B52: platform roles with capabilities (§3), privileged sessions (§5), security operations, emergency controls and kill switch (§58–61, §128), incidents (§59, §87–88). Super Admin UI built in B31 | Feature flags (§22), platform announcements (§71), alert routing/thresholds on screen (§89), KYC (§93), platform terms (§94–95), IP/device restrictions |
| 31 | API & Developer Platform | B18, B53 | 🟡 | `/api/dev/v1`, applications, hashed API keys, 5 read-only scopes, rate limits, request log, signed webhooks; B53: one error shape, OpenAPI 3.1 + contract tests, webhook event catalog, Idempotency-Key, deterministic pages | Write scopes, OAuth (deferred by ADR-002), sandbox (§49), developer portal (§48), SDKs (§50), package API quotas |
| 32 | Security, Audit & Compliance | B22, B29, B52 | 🟡 | Hash-chained audit log, customer export/erasure, security headers, password policy; MFA and step-up (B29); B52: staff password change and recovery (§7), session listing/revocation and staff limits (§9, §65.4), security monitoring and alerts (§58–59), incidents (§60–64), security dashboard (§85), toolchain upgraded (§48) | Page CSP, WORM storage for audit heads, passkeys, data-classification register, secret scanning, Tailwind 4 (build-tool advisories) |
| 33 | System Settings & Configuration | B17 | 🟡 | Platform/store settings registry, validation, encrypted secrets, revisions/rollback | Feature flags (§16–17), most per-domain settings sections (§21–47), localization/multi-currency (§48–49), timezone consumption (§50), business hours, maintenance mode (§51–52) |
| 34 | Help, Support & Documentation | B26, B54 | 🟡 | Tickets (store, guest, customer, merchant→platform), SLA, internal notes. B54: knowledge base with revisions and two-person review, role-aware search and page help, error-code and troubleshooting articles (§24–25), setup checklist help links (§13–14), shoppers' help center in English and Urdu (§43), feedback and search analytics (§28–29), release notes (§31–32), documentation checks in CI (§57) — docs/architecture/b54-help-center.md | Support attachments (§49), status page and incident notices (§51), migration guides and SDK docs (no breaking change or SDK yet), AI-assisted support (§45, Module 26) |
| 35 | Future Expansion Framework | — | ❌ | Outbox and provider adapters partly serve its extension points | Extension-point registry (§5), feature flags (§10), custom fields (§17), governance (§50–53). Mostly architecture guidance, not a feature |

---

## 3. SRS requirement matrix

"API only" meant the capability worked through the API but had no admin screen (finding 3). Since B31 (gap G6) these have screens; the rows below say so.

### 3.1 Multi-tenant (MT)

| ID | Status | Evidence / gap | Pri |
|---|---|---|---|
| MT-001 | ✅ | `Tenancy\Store`, ADR-001 | P0 |
| MT-002 | ✅ | One store = one tenant; stable `stores.id` (ADR-001/003) | P0 |
| MT-003 | ✅ | As above | P0 |
| MT-004 | ✅ | Owner via `store_user` + owner role | P0 |
| MT-005 | ✅ | `BelongsToTenant` global scope | P0 |
| MT-006 | ✅ | `ResolveTenantContext` on every request | P0 |
| MT-007 | ✅ | Outbox/jobs carry `store_id` | P0 |
| MT-008 | ✅ | Tenant-prefixed cache keys (ADR-001) | P0 |
| MT-009 | ➖ | No search index; queries are tenant-scoped | P0 |
| MT-010 | 🟡 | Product images only; no general tenant media/file policy | P0 |
| MT-011 | ✅ | Report and customer exports scoped | P0 |
| MT-012 | ✅ | Reports scoped + permission-checked | P0 |
| MT-013 | ✅ | Webhooks resolve store by per-store secret | P0 |
| MT-014 | ✅ | Super Admin impersonation with reason + audit | P0 |
| MT-015 | ✅ | Package change keeps store and data | P0 |
| MT-016 | ✅ | Suspension is non-destructive | P0 |
| MT-017 | ✅ | B51: closure → 90-day retention → archive → approved deletion (cooling period, verified backup, purge by StoreDataMap, final check) | P1 |
| MT-018 | ✅ | `docs/testing/tenant-isolation-tests.md`, per-domain isolation tests | P0 |

### 3.2 Identity & authentication (AUTH)

| ID | Status | Evidence / gap | Pri |
|---|---|---|---|
| AUTH-001 | ✅ | Staff and customer registration | P0 |
| AUTH-002 | 🟡 | No customer email verification flow (B25 out of scope) | P1 |
| AUTH-003 | ✅ | Laravel hashing | P0 |
| AUTH-004 | ✅ | Staff and customer reset tokens | P0 |
| AUTH-005 | ✅ | B52: sessions listed per device, one or all others signed out; ended on password change/reset, MFA reset, deactivation; staff idle and absolute limits | P1 |
| AUTH-006 | ✅ | TOTP MFA for staff accounts; mandatory for platform staff and Store Owners, optional for store staff (B29, gap G2) | P1 |
| AUTH-007 | ✅ | Single-use recovery codes, stored hashed; server-side emergency reset, audited (B29) | P1 |
| AUTH-008 | ✅ | Login throttling | P0 |
| AUTH-009 | ✅ | `RecordAuthenticationEvents` → audit log | P0 |
| AUTH-010 | ✅ | Secrets not logged (B22 review) | P0 |
| AUTH-011 | 🟡 | API keys only; OAuth deferred by ADR-002 | P2 |
| AUTH-012 | ✅ | MFA mandatory for platform staff on every Super Admin route; step-up for sensitive actions (B29) | P0 |

### 3.3 Roles & authorization (RBAC)

| ID | Status | Evidence / gap | Pri |
|---|---|---|---|
| RBAC-001 | ✅ | `roles`, `permission_role` | P0 |
| RBAC-002 | 🟡 | 59 permissions; no complete permission catalog/matrix (Module 02 §16, §49) | P1 |
| RBAC-003 | ✅ | Policies on every controller | P0 |
| RBAC-004 | ✅ | `BaseTenantPolicy` object checks | P0 |
| RBAC-005 | 🟡 | Ad hoc (e.g. cost hidden from storefront); no general mechanism | P2 |
| RBAC-006 | ✅ | Membership required per store | P0 |
| RBAC-007 | ✅ | `X-Store-Slug` validated against membership | P0 |
| RBAC-008 | ✅ | Entitlement and permission checked separately | P0 |
| RBAC-009 | ➖ | No feature flags exist | P0 |
| RBAC-010 | ✅ | Audit log (B22) | P0 |

### 3.4 Store management (STORE)

| ID | Status | Evidence / gap | Pri |
|---|---|---|---|
| STORE-001 | ✅ | Registration creates a store | P0 |
| STORE-002 | ✅ | `StoreObserver` seeds roles/defaults | P0 |
| STORE-003 | ✅ | B51: operational states incl. deleting/deleted, moves only through StoreLifecycleService (subscription states stay billing's, see b44/b51 docs) | P1 |
| STORE-004 | 🟡 | Name/slug only; business identity fields minimal | P1 |
| STORE-005 | ✅ | `store_settings` | P0 |
| STORE-006 | ✅ | Storefront/theme settings, with admin pages since B31 | P1 |
| STORE-007 | ✅ | Invitations, role changes, suspend/reactivate/remove (B27, gap G1) | P0 |
| STORE-008 | ✅ | Explicit store header + membership | P0 |
| STORE-009 | ✅ | B51: owner closes/reopens (name + step-up), Super Admin lifecycle control | P1 |

### 3.5 Packages & entitlements (PKG)

| ID | Status | Evidence / gap | Pri |
|---|---|---|---|
| PKG-001 | ✅ | `PackageSeeder` | P0 |
| PKG-002 | ✅ | Central `packages` table | P0 |
| PKG-003 | ✅ | `package_entitlements` | P0 |
| PKG-004 | ✅ | `UsageCounter`, enforcement columns | P0 |
| PKG-005 | ✅ | `EntitlementService` | P0 |
| PKG-006 | ✅ | Store/data unchanged on change | P0 |
| PKG-007 | 🟡 | New usage blocked; no over-limit detection/preview on downgrade | P1 |
| PKG-008 | ✅ | `trial_ends_at`, `trialing` status | P1 |
| PKG-009 | ✅ | Lifecycle + dunning (B23) | P1 |
| PKG-010 | 🟡 | `feature_not_entitled` error only; no decision trace | P2 |

### 3.6 Storefront (SF)

| ID | Status | Evidence / gap | Pri |
|---|---|---|---|
| SF-001–012 | ✅ | B24/B25 storefront, search, account, SEO, branding | P0/P1 |
| SF-013 | 🟡 | One theme only | P1 |
| SF-014 | ⚪ | No accessibility audit/tests | P1 |
| SF-015 | ⚪ | Not specifically tested | P1 |

### 3.7 Catalog (CAT) and taxonomy (TAX)

| ID | Status | Evidence / gap | Pri |
|---|---|---|---|
| CAT-001 | ✅ | API and admin pages (B31). B31 also fixed the seeder: `products.basic` was never seeded, so no real store could create a product | P0 |
| CAT-002–012 | ✅ | SKUs, pricing, images, variants, categories, brands, attributes, status, slugs, snapshots | P0 |
| TAX-001–007 | ✅ | Hierarchy, slugs, brands, attributes; admin pages since B31 | P0 |

### 3.8 Inventory (INV)

| ID | Status | Evidence / gap | Pri |
|---|---|---|---|
| INV-001–009 | ✅ | B4/B8 engine, reservations, ledger, low-stock threshold, concurrency tests | P0 |

### 3.9 Orders (ORD) and customers (CUS)

| ID | Status | Evidence / gap | Pri |
|---|---|---|---|
| ORD-001–007 | ✅ | B5 engine, state machine, snapshots, outbox | P0 |
| ORD-008 | ✅ | B33: returns with their own states, item-level quantities, inspection (stock in / damaged / rejected), server-computed refunds, replacement and exchange orders; separate permissions for managing, approving and refunding | P1 |
| ORD-009–010 | ✅ | Idempotency; coordinated checkout | P0 |
| CUS-001–007 | ✅ | Store-scoped customers, account, export/erasure; B32: status/blocking, groups, tags, notes, import/export, email verification, guest order linking, admin screens, explicit merge (M10 §56); groups/tags/import/export/merge are Business+ (owner decision 10) | P0 |

### 3.10 Cart & checkout (CHK)

| ID | Status | Evidence / gap | Pri |
|---|---|---|---|
| CHK-001–006 | ✅ | Server validation, repricing, promotions, shipping | P0 |
| CHK-007 | ✅ | B46: TaxService/TaxCalculator on every order (storefront, staff, replacement) and the checkout summary; rates and settings are the store’s own, none seeded | — |
| CHK-008–012 | ✅ | Server totals, webhook-verified payment, idempotency | P0 |

### 3.11 Payments (PAY), shipping (SHIP), promotions (PROMO), marketing (MKT)

| ID | Status | Evidence / gap | Pri |
|---|---|---|---|
| PAY-001 | ✅ | `PaymentGatewayContract` | P0 |
| PAY-002 | 🟡 | COD, bank transfer, JazzCash, Easypaisa (B48; real adapters await sandbox verification) | P1 |
| PAY-003–004 | ✅ | COD; payment attempts | P0 |
| PAY-005 | 🟡 | B48: paid only on the provider's word, read server to server (inquiry); proven with the Test wallet and faked provider HTTP, real providers after sandbox checks | P0 |
| PAY-006–007 | ✅ | HMAC + event-ID dedupe | P0 |
| PAY-008 | ✅ | Dedupe by event ID; signed timestamp window (B48, `payments.webhook_tolerance_seconds`) | P0 |
| PAY-009–011 | ✅ | No card data; no false paid; refund policy | P0 |
| SHIP-001–006, 008 | ✅ | Zones, rates, free shipping, tracking history | P0 |
| SHIP-007 | 🟡 | B49: full courier contract and engine, Test courier, another courier with typed tracking; real couriers await a verified API/sandbox | P1 |
| PROMO-001–007 | ✅ | B9; admin pages since B31 | P0 |
| MKT-001–005 | ✅ | Email only (see Module 15 gaps) | P1 |
| Loyalty (M10 §45, M15 §45, M14 §76) | ✅ | Phase P2 (Premium, `loyalty.points`): points ledger, order awards (pending → earned, refunds take back), tiers, birthday and repeat-purchase rewards, expiry, redemption into store credit; see `docs/architecture/packages-value-plan.md` | P2 |

### 3.12 SEO (SEO), theme (THEME), animation (ANIM), domains (DOM), hosting (HOST)

| ID | Status | Evidence / gap | Pri |
|---|---|---|---|
| SEO-001–007 | ✅ | B13 + `HtmlSanitizer` | P1 |
| THEME-001 | 🟡 | One theme | P1 |
| THEME-002–005 | ✅ | B15 | P1 |
| THEME-006 | ⚪ | Not audited | P1 |
| ANIM-001–004 | ❌ | Module 18 not built | P2 |
| DOM-001–004, 006 | ✅ | B14 | P1 |
| DOM-005 | 🟡 | SSL status field only | P1 |
| HOST-001–005 | ✅ | B20 templates, env config | P1 |

### 3.13 Notifications (NOTIF), analytics (AN), backup (BKP), health (HEALTH)

| ID | Status | Evidence / gap | Pri |
|---|---|---|---|
| NOTIF-001–002, 005–008 | ✅ | B11; email (live mail delivery not yet verified) | P1 |
| NOTIF-003 | ❌ | Push is a stub | P2 |
| NOTIF-004 | 🟡 | B50: SMS/WhatsApp built (Meta, Twilio gated, Test messenger); live check with real accounts is an owner input | P1 |
| AN-001–007 | ✅ | B12 + B16 platform dashboard | P1 |
| BKP-001 | ✅ | Daily and monthly scheduled platform backups (B30, gap G4) | P0 |
| BKP-002–006 | ✅ | Expiry, verification, restricted, protected restore, docs | P0 |
| BKP-007 | ✅ | Weekly restore rehearsal into a throw-away database (B30). A production restore has not been executed | P1 |
| HEALTH-001–002, 004, 006 | ✅ | B20/B21 | P1 |
| HEALTH-003 | 🟡 | No storage/bandwidth metering | P2 |
| HEALTH-005 | 🟡 | Critical email alerts for backup and restore conditions (B30); security conditions alert since B52 (SecurityMonitor). Store-health conditions do not alert yet | P1 |

### 3.14 PWA, AI, marketplace (APP), affiliate (AFF)

| ID | Status | Evidence / gap | Pri |
|---|---|---|---|
| PWA-001, 003 | ✅ | B55: installable where the package and the store allow it; cache policy per resource type | P2 |
| PWA-002 | ✅ | Responsive storefront | P1 |
| PWA-004–005 | ✅ | B55: offline never places orders or changes stock; checkout and cart need the server; API and Inertia data are never cached | P0 |
| AI-001–002, 007–008 | ❌ | Module 26 not built | P2 |
| AI-003–006 | ➖ | Constraints; must hold once AI exists | P0 when built |
| APP-001–004, 006–007 | ✅ | B18 developer applications, scopes, revocation, request log | P2 |
| APP-005 | ✅ | B56: installation checks package, platform version and permissions; the owner agrees to each permission | P2 |
| AFF-001–005 | ✅ | AFF-001 referral attribution (B57 store links and coupons; B58 partner sign-up link), AFF-002 configurable rules (B57 versions; B58 tiers copied per store), AFF-003 auditable commissions (snapshots, audit events), AFF-004 reseller provisioning through an authorized, idempotent workflow (B58), AFF-005 partners see only their own data (B57 portal, B58 partner portal) | P2 |

### 3.15 Billing (BILL), Super Admin (SA), API (API)

| ID | Status | Evidence / gap | Pri |
|---|---|---|---|
| BILL-001–004, 007–008 | ✅ | B23 | P0 |
| BILL-005 | ➖ | No billing gateway, so no billing webhooks | P1 |
| BILL-006 | ✅ | Voids, credit notes and refunds with approval (B47) | — |
| SA-001–003 | ✅ | B16; Super Admin pages since B31 | P0 |
| SA-004 | ✅ | Reason required; step-up re-authentication on impersonation and 13 other actions (B29) | P0 |
| SA-005 | 🟡 | No mass-action safeguards (no bulk actions yet) | P1 |
| SA-006 | 🟡 | B52: `platform:staff` (server only, operator, reason, typed confirmation, audited and alerted) restores platform access when nobody can sign in; `mfa:emergency-reset` (B29). No separate break-glass account | P2 |
| API-001–005, 008–009, 013–014, 016 | ✅ | Versioned routes, auth, tenant, rate limits, pagination, allowlists, signed webhooks with retries, key rotation | P0 |
| API-006 | 🟡 | Per-key rate limits; no package API quotas | P1 |
| API-007 | ✅ | Checkout/order idempotency fields; B53: `Idempotency-Key` header on retry-sensitive writes (replay, reuse refused, 24 h) | P1 |
| API-010 | ✅ | B53: every `/api` error `{code,message,details,requestId}` (NormalizeApiErrors); no debug data outside local | P1 |
| API-011 | ✅ | `X-Request-Id` on every response, in logs and audit entries (B29) | P1 |
| API-012 | ✅ | B53: OpenAPI 3.1 of the developer API and webhooks, generated from routes, checked and linted in CI, served at /api/dev/v1/openapi.json | P1 |
| API-015 | 🟡 | Attempt ledger; dead-letter semantics to confirm | P1 |
| API-017 | ❌ | No sandbox | P2 |

### 3.16 Security (SEC), configuration (CFG), support (SUP)

| ID | Status | Evidence / gap | Pri |
|---|---|---|---|
| SEC-001–003, 006–012 | ✅ | B22, encrypted settings, validated uploads, rate limits, audit | P0 |
| SEC-004 | ⚪ | HTTPS is a deployment concern (Nginx template redirects) | P0 |
| SEC-005 | 🟡 | No data-classification register | P1 |
| SEC-013 | ✅ | `composer audit` and `npm audit` in CI (B29). B52: Vite 8 / Vitest 5, 0 critical; CI fails on critical tooling advisories; Tailwind 3 high advisories reported until Tailwind 4 | P0 |
| SEC-014 | 🟡 | Dependency gate added (B29). No secret scanning or static security analysis | P0 |
| SEC-015 | ✅ | `docs/security/incident-response-runbook.md` (B29). Contacts to be filled by the owner | P1 |
| CFG-001–004, 006–009 | ✅ | B17 | P1 |
| CFG-005 | ❌ | No feature flags | P2 |
| SUP-001 | ✅ | B54: help center architecture (docs/architecture/b54-help-center.md) | P1 |
| SUP-002–004 | ✅ | B26 | P1 |
| SUP-005–006 | ✅ | B54: articles carry the product version they describe; release notes per version | P2 |
| SUP-007 | ✅ | B54: troubleshooting articles in the §24 framework, checked against routes, the OpenAPI description and the webhook catalog | P2 |

### 3.17 Data, NFR, performance, reliability, localization, accessibility, audit

| ID | Status | Evidence / gap | Pri |
|---|---|---|---|
| DATA-001–006, 008–009 | ✅ | ADR-003, FKs, snapshots, retention for erasure | P0 |
| DATA-007 | ➖ | No import workflows exist | P1 |
| DATA-010 | ✅ | Money in minor units; store timezone consumed through `StoreClock` (B28, gap G5) | P0 |
| NFR-001–003, 005–006, 008, 010–012 | ✅ | Modular monolith, tests, outbox | P1 |
| NFR-004, 009 | ⚪ | Deployment-dependent | P1 |
| NFR-007 | 🟡 | No image renditions, no page CSP | P1 |
| PERF-001–003 | ⚪ | No systematic query review recorded | P1 |
| PERF-004 | 🟡 | Lazy loading; no renditions | P1 |
| PERF-005–006 | ✅ | Tenant cache, queued jobs | P1 |
| PERF-007 | 🟡 | Usage counters; no storage/bandwidth | P2 |
| PERF-008 | ❌ | No APM/latency monitoring | P1 |
| REL-001–007 | ✅ | Transactions, idempotency, outbox dead-letter, health checks, docs | P0 |
| LOC-001–002, 006 | ✅ | B38: English and Urdu storefronts, store-chosen languages, Urdu interface, translated catalog and theme texts with fallback, RTL with self-hosted Nastaliq, hreflang (checkpoint-b38). Not yet: admin and emails in Urdu | P1 |
| LOC-003 | ➖ | — | — |
| LOC-004 | ✅ | Timezone (B28); storefront dates in the store language (B38) | P1 |
| LOC-005 | ✅ | Store currency | P1 |
| A11Y-001–004, 006 | ⚪ | No accessibility audit | P1 |
| A11Y-005 | ➖ | No animations yet | P1 |
| AUD-001–006 | ✅ | Hash-chained audit log (WORM storage pending) | P0 |

### 3.18 Development, deployment, testing (DEV, DEP, TEST)

| ID | Status | Evidence / gap | Pri |
|---|---|---|---|
| DEV-001 | 🟡 | Specs were not in the repo until today (fixed in `docs/source/`) | P0 |
| DEV-002–010 | ✅ | Per-phase inspection, checkpoints, reviews | P0 |
| DEP-001 | 🟡 | Documented; no staging environment exists | P1 |
| DEP-002 | ✅ | `.env`, secrets out of Git | P0 |
| DEP-003–008 | ⚪ | No production deployment yet | P1 |
| TEST-001–008, 012 | ✅ | 876 backend + 32 frontend tests, CI green on PR #2 | P0 |
| TEST-009 | ✅ | B53: Playwright journeys in CI (guest checkout, customer account, owner with two-step sign-in, developer API) | P1 |
| TEST-010 | ⚪ | No pre-release security test run | P0 |
| TEST-011 | ✅ | Restore rehearsal: scheduled, on demand, and run against real MySQL in CI (B30) | P1 |

---

## 4. Gap register (actionable items)

Items are grouped so each group can become one phase. Tests follow the
existing pattern: feature tests plus tenant-isolation tests for every endpoint.

| # | Gap | Sources | Risk if left | Proposed action | Pri | Depends on |
|---|---|---|---|---|---|---|
| G1 | ✅ **Closed in B27** (checkpoint-b27). Store staff management (invite, roles, remove, 7 predefined roles, custom roles) | STORE-007, RBAC-002, M02 §6, §17–19, §29 | A store cannot add its team | Build invitations, membership API + UI, role catalog | P0 | — |
| G2 | ✅ **Closed in B29** (checkpoint-b29; open findings in docs/security/b29-security-baseline.md). Security baseline: MFA, Super Admin step-up, request IDs, dependency scanning in CI, incident runbook | AUTH-006/007/012, SA-004, API-011, SEC-013/014/015, M32 §8, M30 §6 | Account takeover of privileged users; blind operations | MFA (TOTP) + recovery codes, re-auth for sensitive actions, correlation-ID middleware, `composer audit`/`npm audit` CI step, runbook | P0 | — |
| G3 | ✅ **Done in B46** (checkpoint-b46; docs/architecture/b46-tax-engine.md). Tax calculation | CHK-007, M11 §28 | Incorrect totals if tax applies | Configurable engine, no seeded rates (owner decision 1). Left: tax on platform subscription invoices (B47), tax reports | P0 | — |
| G4 | ✅ **Closed in B30** (checkpoint-b30; limitations listed there). Scheduled backups + restore rehearsal + alerting | BKP-001/007, HEALTH-005, TEST-011 | Data loss; failures go unnoticed | Schedule backups, rehearsal command, alert channel for critical health | P0 | Alert channel choice |
| G5 | ✅ **Closed in B28** (checkpoint-b28). Store timezone consumption | DATA-010, LOC-004, M33 §50 | Wrong dates for scheduled promos/campaigns/SLA | Wire `store.timezone` into B10/B12/B13/B26 date logic | P0 | — |
| G6 | ✅ **Closed in B31** (checkpoint-b31; matrix in docs/architecture/b31-admin-ui.md §6; open items in docs/development/b31-inspection-findings.md). Admin UI for API-only modules | Admin Capabilities in M06–M17, M19, M21–M23, M29–M31, M33 | Owners cannot operate the store | UI phases, highest value first: catalog, customers, shipping/payments settings, promotions, SEO/content, theme, domains, settings | P1 | G1 |
| G7 | ✅ **Closed in B32** (checkpoint-b32; docs/architecture/b32-customers.md; follow-up: customer merge built, customer features mapped to packages per owner decision 10 — docs/development/b32-inspection-findings.md §3, §6). Module 10 completion (groups, tags, notes, blocking, merge, import, guest conversion, email verification) | M10 §9, §24–33, §47–57, AUTH-002 | Blocks targeted promotions (M14 §17–20) and marketing | Complete Module 10 | P1 | — |
| G8 | ✅ **Closed in B33** (checkpoint-b33; docs/architecture/b33-returns.md; B34 added request photos, guest returns by emailed link, store credit and the damaged-stock balance — checkpoint-b34; B35 added store credit expiry (off until the owner sets a policy), credit on staff orders and photos in the privacy export — checkpoint-b35; still not built: courier return labels and gateway refunds (G9). Returns, exchanges, refunds flow | ORD-008, M09 §45–54, M13 §70 | Manual handling only | Return request → inspection → refund/restock | P1 | — |
| G9 | 🟡 **Payments built in B48** (checkpoint-b48; docs/architecture/b48-payment-gateways.md): JazzCash and Easypaisa adapters behind one contract, online payment engine, reconciliation, settings and screens; production closed until each adapter is checked in its sandbox with real credentials (owner input). **Shipping built in B49** (checkpoint-b49; docs/architecture/b49-courier-shipping.md): courier contract and engine (booking, labels, cancel, tracking with back-off, signed notifications), Test courier, "another courier" with typed tracking numbers and the store's tracking link, cash-on-delivery remittance, returned-to-sender restock, return parcels. No real courier is coded: none publishes an API guide or sandbox openly (owner decision 2; owner input: a courier's merchant API and sandbox credentials). Real payment and courier providers | PAY-002/005, SHIP-007, M12 §20–21 | Online payment not possible | **Owner decision**: providers and merchant credentials; then adapters | P1 | Owner decision |
| G10 | 🟡 **SMS and WhatsApp built in B50** (checkpoint-b50; docs/architecture/b50-whatsapp-sms.md): Meta WhatsApp Cloud API and Twilio SMS adapters (Twilio sandbox-only until Umar Techy opens it), order updates by channel with consent, signed delivery webhooks, STOP/START, daily limit, WhatsApp critical alerts, store and Super Admin screens. Left: push (NOTIF-003), a Pakistani SMS provider, a live check with real accounts (owner input). Real SMS/WhatsApp/push providers | NOTIF-003/004, M21 §18–20 | WhatsApp is central for the Pakistan market (M01 §14) | **Owner decision**: provider; then adapters | P1 | Owner decision |
| G11 | ✅ **Closed for storefronts in B38** (checkpoint-b38; not built: admin/emails in Urdu, per-language SEO fields — docs/architecture/b38-localization.md §10). Localization + RTL (Urdu) | LOC-001/002/006, M05 §40–41, M17 §9 | Cannot serve Urdu storefronts | i18n framework, RTL-aware components | P1 | — |
| G12 | ✅ **Closed in B54** (checkpoint-b54; docs/architecture/b54-help-center.md): knowledge base, admin and storefront help centers, page help, release notes, documentation CI. Left: attachments, status page. Module 34 documentation side | SUP-001/005/006, M34 §6–15, §31–34, §43 | No self-help for merchants | Knowledge base, help center, release notes | P1 | — |
| G13 | ✅ **Closed in B53** (checkpoint-b53; docs/architecture/b53-api-quality.md): one error shape, OpenAPI + contract tests + CI checks, webhook event catalog, Idempotency-Key, deterministic pages, Playwright E2E in CI. Left: portal/sandbox/SDKs, spec for first-party APIs. API contract quality: error shape, OpenAPI, E2E tests | API-010/012, TEST-009, Master Prompt §15 | Integrators break; regressions reach users | Standard error envelope, OpenAPI generation, Playwright journeys in CI | P1 | G2 (request IDs) |
| G14 | ✅ **Closed in B51** (checkpoint-b51; docs/architecture/b51-store-lifecycle.md): owner closure and reopening, platform suspension with reasons, 90-day retention (owner decision 5), reminders and automatic archiving, restore, legal hold, permanent deletion (cooling period, verified backup, purge of classified tables, final check, records kept), read-only admin, closed storefront, data export. Store lifecycle states + closure/retention workflow | STORE-003/009, MT-017, M03 §7–8, §35–37 | Undefined behavior on cancellation/deletion | Add missing states and a retention-safe deletion workflow | P1 | Retention period decision |
| G15 | 🟡 **Part 1 done in B39** (checkpoint-b39; docs/architecture/b39-collections-merchandising.md): collections, tags, featured, related products, duplication, bulk changes, promotions on a collection. B40 added CSV import/export (checkpoint-b40); B41 attribute sets, specifications and faceted category filters (checkpoint-b41). B42 attribute translations and attributes in the CSV (checkpoint-b42). B43 badges and featured ranking (checkpoint-b43). Still open: category templates, per-category manual order. Catalog/taxonomy depth: collections, import/export, bulk ops, tags, attribute sets, filters | M05 §16, M06 §34–51, M07 §18–19, §44–47 | Onboarding existing merchants is slow | Collections first (also unblocks M14 §9), then import/export | P1 | — |
| G16 | 🟡 **Built in B55** (checkpoint-b55; docs/architecture/b55-pwa.md): installable store apps, offline-safe caching, install and update experience, phone navigation. Left: push delivery (needs Module 21 web push and the platform's VAPID keys), web-vitals monitoring. Module 25 PWA | PWA-001/003, M25 | Mobile install/offline missing | Build per blueprint (after G11 and G6 theme) | P2 | G11 |
| G17 | ✅ **Core built in B36** (checkpoint-b36; open items in docs/development/b36-inspection-findings.md). Module 18 Animation | ANIM-001–004, M18 | Visual polish only | Build per blueprint | P2 | M17 |
| G18 | Module 26 AI | AI-001–008, M26 | Premium feature missing (M04 §8) | Provider choice, then build with M26 safety layers | P2 | Owner decision on provider |
| G19 | 🟡 **Built in B56** (checkpoint-b56; docs/architecture/b56-marketplace.md): app registry, review, store installation and OAuth-style connection, kill switch. Left: paid apps, UI extensions, developer portal. Module 27 Marketplace | APP-005, M27 | No extension ecosystem | Build on B18 | P2 | G13 |
| G20 | ✅ **Built in B57 and B58** (checkpoint-b57, checkpoint-b58): store affiliate program and platform reseller program. Left (future in the blueprint or owner decisions): sub-resellers, wholesale billing, delegated access. Module 28 Affiliate & Reseller | AFF-001–005, M28 | No partner growth channel | Build per blueprint | P2 | G7, M29 extensions |
| G21 | 🟡 **Mostly done in B47** (checkpoint-b47; docs/architecture/b47-billing-completion.md): proration, plan change preview, account credit, credit notes/refunds with approval, payment notices, PDF. Left: add-ons, usage billing. B48: invoices can be paid from JazzCash/Easypaisa into Umar Techy's account (cards wait for a card provider). Billing depth: proration, refunds/credit notes, add-ons, PDF, card gateway | BILL-006, M29 §42–54, §75 | Manual finance work | Extend B23 | P2 | G9 |
| G22 | Feature flags + Module 35 extension points | CFG-005, M33 §16–17, M35 §5, §10 | Risky rollouts | Feature-flag service distinct from entitlements | P2 | — |
| G23 | ✅ **Done in B44 + B45** (checkpoint-b44, checkpoint-b45; docs/architecture/b44-store-onboarding.md, b45-starter-templates.md): one provisioning service, staff-created stores with owner invitation, sign-up switch, live-after-payment, stage, setup checklist; starter templates for all 14 business categories (sign-up, staff creation, Categories page; add-only). Left for later phases: trial abuse controls, ownership transfer, closure (B51). Store onboarding: platform-assisted and self-service creation (owner decision 13), sign-up switch, live-after-payment rule, business-category starter templates, lifecycle states ONBOARDING/TRIAL/GRACE_PERIOD | M03 §5–8, §24, §57–58; M07 §20, §105–106; M01 §16 | Umar Techy cannot run a managed service; stores go live unpaid | One StoreCreationService for both flows; Super Admin create-store + owner invitation; platform settings; industry templates | P0 | — |
| G24 | ✅ **Built in X0–X7** (ADR-006, 2026-12-06 to 2026-12-08; not yet run on a customer server); phases X1–X7 (docs/architecture/standalone-edition.md). X1 done: `PLATFORM_MODE=single`. X2 done: encrypted store bundle (new store / move a running store), Super Admin "Its own server", `stores:export` / `stores:import`. X3 done: release ZIP, `install.sh` + `store:install`, CI install test on MySQL 8 and MariaDB 11.8 (docs/deployment/standalone.md). X4 done: Ed25519-signed licence (package + add-ons, D12), Super Admin → Licence, `licence:keygen/issue/install/status`, Settings → Licence and an admin warning; the shop never closes over the licence. X5a done: `update.sh`/`rollback.sh` (database snapshot, licence check), `domains:check-dns` (A records, SPF/DKIM/DMARC/MX), customer folder with VS Code tasks (`new-customer.sh`, `remote.sh`). X5b done: support access the owner turns on for a set time (D3, Administrator, no seat, signed out at the end) and the daily health report only with the owner's consent (D9), received on the platform with the licence and shown in Super Admin. X6 done: Super Admin → Installations register (release, health report, licence, fees due) with the team's record of installs, updates and rollbacks, fees under D7 (one-time and paid changes, never an update), and a daily critical alert when a server reports critical or stops reporting. X7 done: storefront speed budget in CI (`npm run budget`), product pictures stored at most 2048 px as WebP with 320/640/1024 px copies as `srcset`, `images:optimize` for older pictures. All phases X0–X7 built. Standalone Edition: a store exported as a bundle and run on Umar Techy's or the customer's own server, on its own domain, under a signed licence, updated by the team | M04 §51, M20 §50–51, HOST | A customer who wants the store on their own hosting cannot be served | `PLATFORM_MODE=single`, store bundle export/import, installer, licence with add-ons, update/rollback scripts, Installations register, speed budget | P1 | G23, S2a, H1 |

## 5. Owner decisions (answered 2026-09-30)

The owner answered every question the same day. The full text is in
[`docs/source/decisions/2026-09-30-project-decisions.txt`](../source/decisions/2026-09-30-project-decisions.txt).

| # | Question | Answer | Effect |
|---|---|---|---|
| 1 | URS and Technical Architecture | Supplied; stored in `docs/source/urs/` and `docs/source/technical-architecture/` | Traceability chain complete |
| 2 | Tax policy (G3) | Configurable per store and jurisdiction: inclusive/exclusive pricing, tax classes, rates, regions. **No hardcoded rate.** Pakistan rates are configured later, once confirmed legally | G3 builds the engine with **no seeded rates** |
| 3 | Payment and courier (G9) | JazzCash, Easypaisa, and a card provider, all behind adapters. No fake credentials; sandbox credentials come from the providers and stay outside Git. Courier chosen during implementation from real API/sandbox availability | G9 waits for sandbox credentials |
| 4 | SMS/WhatsApp (G10) | WhatsApp: Meta WhatsApp Business Cloud API. SMS: abstraction; Twilio or a Pakistan-local provider after verification | G10 can build the Meta adapter shape; no live calls without credentials |
| 5 | Alert channel (G4) | Email mandatory; WhatsApp configurable; Slack future-ready | G4 builds email alerts + channel abstraction |
| 6 | Retention, RPO/RTO (G4, G14) | Closed/suspended stores: 90 days. Backups: daily 30 days, monthly 12 months, plus pre-change backups. RPO 24 h, RTO 4 h are **targets** until tested | G4 retention policy; G14 closure workflow |
| 7 | Inventory costing | **None** in the initial system; FIFO/WAC only via a future approved requirement | B4's open decision closed; nothing to build |
| 8 | AI provider (G18) | OpenAI behind a provider abstraction; Module 26 must first define features, models, privacy, entitlements, limits, costs, audit, fallback | G18 starts with that definition |
| 9 | Priorities | **Approved** as proposed | — |
| 10 | Customer features by package (asked in B32, answered 2026-10-03 in the session) | Module 10 §87 mapping: Basic keeps accounts, profiles, addresses, search, notes, blocking, privacy; **groups, tags, CSV import/export and merge are Business and Premium** (`customers.advanced`). **No "Maximum Customers" limit** for now | Seeder + migration `2028_05_01_000003`; enforced in the customer API |
| 11 | Customer merge (Module 10 §56, reserved in B32) | Build it | Built in B32 follow-up (`CustomerMerger`) |
| 12 | Currency (answered 2026-10-03 in the session) | Pakistan first: default **PKR (Rs.)**; the platform also offers USD, EUR, GBP, AED, SAR for later use; nothing converted | `Currencies`, migration `2028_05_01_000005`, `docs/development/b32-currency-pakistan-first.md` |
| 13 | Store creation model (asked and answered 2026-10-04 in the session) | **Both** models of Module 03 §5, through one store-creation service: (A) Umar Techy staff create a store for a customer (business category and package by the customer's budget; the owner is invited by email); (B) customers sign up and create their own store. Platform settings decide whether public sign-up is open and whether a store may go live only after its first payment (not during the trial) | Gap G23; next phase |
| 14 | Fonts (asked and answered 2026-10-07 in the session) | Storefronts use **sans-serif fonts only** (Inter, Roboto, Poppins, Montserrat, DM Sans, system-ui). Serif fonts were removed from the font list, Boutique moved to Poppins/DM Sans, stored configurations migrated. Urdu keeps Noto Nastaliq (Urdu script) | Done (B46 follow-up) |
| 15 | Ratings, units sold, button motion (2026-10-07) | Business and Premium product pages show **ratings** (reviews from verified buyers, moderated by the store) and **units sold**; Premium buttons rise slightly on hover | Done (B46 follow-up) |
| 16 | Super admins (asked in B52, answered 2026-10-14 in the session) | **Two** super admins: umartechy01@gmail.com and callmodeai@gmail.com. Every other platform staff member gets a narrower role (B52 roles) | Granted with `php artisan platform:staff <email> super_admin` once each account exists on the server (sign-up or invitation); both must set up two-step sign-in at their first sign-in. Local: umartechy01@gmail.com granted 2026-10-14; callmodeai@gmail.com has no local account |

## 6. Recommended order

This follows the Master Prompt §40 dependency order, adjusted for what exists:

1. **G1 + G2 + G5 + G4.** P0 gaps that need no business decision: staff
   management, security baseline, timezone wiring, scheduled backups and alerts.
2. **G3 and G9–G10** as soon as the owner's decisions arrive.
3. **G6 admin UI** (done, B31), **G7** (Module 10, done, B32), then **G8**
   (returns) and **G15** (catalog depth). This is the minimum a merchant needs
   to run a store without the API. **G8** (returns, done, B33; completed in B34). Owner moved Modules 17/18 (themes, animation) before G15 on 2026-10-04: done in B36. G15 part 1 done in B39, import/export in B40, attributes and filters in B41, attribute translations and CSV attributes in B42, badges and featured ranking in B43.
4. **G11 localization**, then **G12, G13, G14**.
5. **New modules in blueprint order:** G17 (Module 18), G16 (Module 25),
   G18 (Module 26), G19 (Module 27), G20 (Module 28), then G21 and G22.

Before each phase, read that module's full blueprint (`docs/source/module-blueprints/`)
and do a section-by-section inspection. This matrix is the starting point, not a
substitute for that inspection.
