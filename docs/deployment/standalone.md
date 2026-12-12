# A store on its own server (Standalone Edition)

For the Umar Techy team. The decision and its reasons are in
[ADR-006](../adr/ADR-006-standalone-edition.md); what each phase built is in
[standalone-edition.md](../architecture/standalone-edition.md).

One store runs on its own server — Umar Techy hosting or the customer's — on
its own domain. It runs **the same release** as the platform: nothing in a
customer's folder is edited code.

## What goes in the customer's folder

| File | From | Secret? |
|---|---|---|
| `umartechy-shop-<version>.zip` and its `.sha256` | `sh deploy/standalone/build-release.sh` (from a committed, tagged HEAD) | No |
| `install.sh`, `env.standalone.example` | Written beside the ZIP by the same script | No |
| `store-<id>-<slug>-<new|move>-<date>.utbundle` | Super Admin → the store → **Its own server** → Make the bundle | Encrypted |
| The bundle key (43 characters) | Shown **once** when the bundle is made | **Yes** — keep it in the team's password manager, never beside the file |
| `licence-store-<id>-<licence id>.json` | Super Admin → the store → **Licence** → Sign and download (or `php artisan licence:issue`) | No (signed, not secret) |
| `.env` | Made from `env.standalone.example` on the server | **Yes** — never in Git |

## The server

- PHP 8.3 with `bcmath ctype curl dom fileinfo gd intl mbstring openssl
  pdo_mysql sodium tokenizer xml zip`, and `proc_open` allowed. On Hostinger
  `sodium` is off by default: switch it on for the website (hPanel → PHP
  extensions). The bundle cannot be opened without it.
- MySQL 8 or MariaDB 11.8 (both are tested in CI), an **empty** database and
  its user.
- SSH and cron. FTP-only hosting is not supported.
- `mysqldump` and `mysql` (backups).
- The document root of **both** the shop domain and the admin address
  (`admin.<domain>`) set to `~/shop/current/public`.

## Install

1. On the server, make `~/shop/shared/.env` from `env.standalone.example`. Fill
   every `CHANGE`:
   - `PLATFORM_MODE=single`, `PLATFORM_STORE_ID` = the ID shown when the bundle
     was made (the store keeps its ID).
   - `APP_URL=https://admin.<domain>`; `APP_KEY` from
     `php artisan key:generate --show` (run on the server, paste nowhere else).
   - The database, the store's mailbox, `BACKUP_ENCRYPTION_KEY`, and where
     backups go (decision D10: the customer's storage on their hosting,
     Umar Techy's on Umar Techy hosting).
   - If the shell's `php` is not 8.3, write the 8.3 path to `~/shop/shared/php-bin`.
2. Copy the ZIP, its `.sha256`, `install.sh` and the bundle to the server.
3. Run, and type the bundle key when asked (it is not shown):

   ```
   sh install.sh umartechy-shop-<version>.zip store-<id>-….utbundle licence-store-<id>-….json
   ```

   The licence file is optional here: without it the shop runs on the package
   it came with, and the admin shows a warning until the licence is in place
   (`php artisan licence:install <file>` or Settings → Licence).

   It checks the PHP version and extensions and the ZIP's checksum, unpacks
   the release into `~/shop/releases/<version>`, links the shared `.env` and
   storage, then runs `php artisan store:install`:

   | Step | What it does |
   |---|---|
   | 1 Edition and key | `PLATFORM_MODE=single`, the store's ID, `APP_KEY` |
   | 2 Database | Reachable, and holds no store yet |
   | 3 Tables and reference data | Migrations; permissions, packages, themes, help |
   | 4 Hosting check | `hosting:preflight`: nothing required may be missing |
   | 5 Store | The bundle, decrypted and checked, loaded in one go; files restored |
   | 6 Ready | The shop and admin addresses, and what is left by hand |

   Then it caches the configuration and switches `~/shop/current` to the new
   release. Nothing is live before that last step. It stops at the first
   problem and says what to fix; run it again after fixing.
4. By hand, as step 6 lists:
   - DNS at the registrar: the shop domain and `admin.<domain>` to this
     server; a certificate for both (the hosting panel).
   - One cron entry, every minute: `sh ~/shop/current/deploy/hostinger/cron.sh`.
   - The team signs in at `https://admin.<domain>/login` with their own email
     and password and sets up two-step sign-in again (it does not move
     between servers).

A second run on an installed server is refused: new releases go through the
update script (Phase X5).

## The customer's folder in VS Code (Phase X5)

Make it once per customer, from this repository:

```
sh deploy/standalone/new-customer.sh ../customers/<customer>
```

It copies the scripts (`remote.sh`, `server.sh`, `install.sh`, `update.sh`),
`.vscode/tasks.json`, `customer.env.example`, a README and a `.gitignore`
(customer.env and bundles are never committed), plus the newest release from
`build/releases/`. Running it again refreshes the scripts and never touches
`customer.env`, the release, the bundle or the licence already there.

In the folder, copy `customer.env.example` to `customer.env`: SSH host, user
and port, the shop's domain, the server's IPv4, the DKIM selector(s). Sign in
to the server with an SSH key; no password is written anywhere. On Windows the
tasks run with Git for Windows (sh, ssh, scp).

**Terminal → Run Task…**:

| Task | What it does on the server |
|---|---|
| 1. Check the hosting | Before install: PHP 8.3, its extensions, `mysqldump`/`mysql`, disk. After: `hosting:preflight` |
| 2. Set up the server settings (.env) | Makes `~/shop/shared/.env` from the example (first time) and opens it; lists the `CHANGE` left |
| 3. Install the store (first time) | Copies the newest ZIP, bundle and licence; runs `install.sh` (the bundle key is typed there); removes the bundle from the server |
| 4. Check domain and email | `domains:check-dns`: the shop, `www` and admin addresses point to this server; SPF, DKIM, DMARC, MX |
| Install the licence | The newest `licence-*.json` → `licence:install` |
| Update to the newest release | The newest ZIP → `update.sh` |
| Roll back (code only) / with the database | `rollback.sh` / `rollback.sh --with-database` |
| Status | Live release, releases kept, disk, licence |
| Show recent errors | The last 150 lines of the error log |
| Open a terminal on the server | SSH into `~/shop` |

## Updating

`update.sh <zip>` (the task "Update to the newest release"):

1. Checks the ZIP's checksum and PHP, unpacks it next to the live release, and
   lets the **new** release read the licence (`licence:status --for-update`).
   A missing or invalid licence, or one whose "updates until" is older than
   the release, stops the update and removes the unpacked folder; the live
   release is unchanged. `FORCE_UPDATE=1` goes on anyway. Use it only for a
   security fix the owner agreed to; it says so on screen.
2. `hosting:preflight` on the new release.
3. Writes the database to `~/shop/shared/updates/before-<release>-<time>.sql`
   (`store:db-snapshot`; the last three are kept).
4. Maintenance mode for the migrations only, then caches, the switch of
   `current`, queue restart, and the shop opens again. If anything fails
   before the switch, the live release stays and the shop is opened again.
5. Keeps the live release, the one before and one more.

### Product pictures after an update (Phase X7)

Since X7, pictures are stored light (WebP, with smaller copies for phones).
Pictures stored before stay as they were until converted. Once the update is
checked, run the task **Optimize product pictures (after the update is
checked)**. It removes the old picture files, so "Roll back with the
database" is no longer possible for that update afterwards (code-only
rollback still is); it asks for `IMAGES` to be typed. It is safe to run again.
A first install does it by itself.

## Rolling back

- `rollback.sh` (code only, the usual case): the release before goes live
  again. Migrations only add, so the older release runs on the newer
  database. Running it again goes forward.
- `rollback.sh --with-database`: also puts back the database from before the
  update (`store:db-restore`, every table dropped first). **Orders and changes
  made since the update are lost.** It asks for `ROLLBACK` to be typed (or
  `YES=1`). The snapshot is used once: going forward again never puts it back.

## The licence

- Once, before the first licence: the owner runs `php artisan licence:keygen`
  on the platform server (see docs/architecture/standalone-edition.md, X4).
  A release built before the public key was added cannot check licences.
- A new add-on or package for a customer is a **new licence file**: issue it in
  Super Admin, then `php artisan licence:install <file>` on their server (or
  the customer chooses it in Settings → Licence). Nothing else changes; the
  store's data stays.
- `php artisan licence:status` shows what the licence gives and anything that
  does not match (the release, the domain).

## Support access and the health report (Phase X5b)

Set both in the server's `shared/.env` when installing (`server.sh env`), then
`php artisan config:cache` (update.sh does it too):

| Setting | Value |
|---|---|
| `STANDALONE_SUPPORT_EMAIL` | The team's support address for this customer. The owner lets this account in. |
| `STANDALONE_REPORT_URL` | `https://<platform admin domain>/api/v1/public/installation-reports` |

- **Support access**:
  1. The owner turns it on in Settings → Licence & support, for 24 hours,
     3 days or 7 days.
  2. The first time, an invitation goes to the support address. Accept it and
     set the account's password and two-step sign-in. After that, the same
     account is simply made active again.
  3. It ends by itself, and the team is signed out.

  Never ask the customer for their password.
- **Health report**: off until the owner agrees on the same page. Then it goes
  daily at 06:15 UTC, and Super Admin → the store → Licence shows the newest
  one. It needs a valid licence. If it says "Not sent", the server shows why
  (`php artisan standalone:health-report --show` prints the report without
  sending it).

## The Installations register (Phase X6)

Super Admin → **Installations** lists every store on its own server. Keep it
true, because it is how the team knows which server runs what:

1. When a server is being prepared, open the store in Super Admin, then
   **Installation → Add to the register**. Fill in the customer, domain, admin
   address, hosting and the hosting company. Never write a password here.
2. After `install`, `update` or `rollback`, use **Record what was done**, with
   the release now on the server.
3. When the owner agrees to the health report, tick **Expects a daily health
   report**. An alert then comes if it says critical or stops.
4. Billing staff add the **one-time fee** and any **paid change** there, then
   record each one paid (with its reference) or waive it. Updates with fixes
   are free, so they are not fees.

## Moving a running store

Make a **move** bundle only after the store is closed on the platform (Super
Admin → the store → Store life), so nothing is ordered there while it moves.
The import opens it again on its own server, with its customers, orders and
history.

The platform then keeps the store's closed copy **30 days** (owner's decision,
2026-12-08), then archives it. If the move does not go ahead, reopen the store
on the platform within those 30 days.

## Tested

CI job `standalone-install` (MySQL 8.0 and MariaDB 11.8) runs
`deploy/standalone/install-test.sh` on every push: it builds the release,
exports a store with its own domain from a platform database, installs it
with `install.sh` on an empty database, serves it, and checks the shop on its
domain, the admin sign-in, that Super Admin and sign-up answer 404, and that
a second install is refused. Since X5 it also updates and rolls back: an update
without a valid licence is stopped, `FORCE_UPDATE=1` updates, a change made
after the update is undone by `rollback.sh --with-database`, rolling back
again goes forward, and `server.sh status` and `domains:check-dns` answer.
A developer can run it locally (it uses only the
databases `ut_x3_platform` and `ut_x3_shop`):

```
ALLOW_DIRTY=1 DB_HOST=127.0.0.1 DB_USERNAME=root sh deploy/standalone/install-test.sh
```

Every push also checks the storefront speed budget (`npm run budget`, Phase
X7): what each storefront page downloads, gzip, against
`scripts/storefront-budget.json`.
