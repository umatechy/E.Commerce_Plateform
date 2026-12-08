# Customer folder

One folder per customer, opened in VS Code. **Terminal → Run Task…** runs
everything on the customer's server over SSH. The team guide is
`docs/deployment/standalone.md` in the Umar Techy repository.

## What is here

| File | What it is | Secret? |
|---|---|---|
| `customer.env` | The server's SSH address, the shop's domain (from `customer.env.example`) | No (no password: use an SSH key) |
| `umartechy-shop-<version>.zip` + `.sha256` | The release | No |
| `*.utbundle` | The store (Super Admin → the store → Its own server) | Encrypted. Removed from the server after the install |
| `licence-store-<id>-….json` | The licence (Super Admin → the store → Licence) | No (signed) |
| `remote.sh`, `server.sh`, `install.sh`, `update.sh`, `env.standalone.example` | The scripts the tasks run | No |
| `.vscode/tasks.json` | The tasks | No |

**Never in this folder:** the bundle key (the team's password manager), the
server's `.env` (it lives on the server only), passwords.

## First install

1. **1. Check the hosting**: PHP 8.3 and its extensions, `mysqldump`, disk space.
2. **2. Set up the server settings (.env)**: opens `~/shop/shared/.env` on the
   server (made from the example the first time). Fill in every `CHANGE`.
3. **3. Install the store (first time)**: asks for the bundle key on the server.
4. **4. Check domain and email**: the shop and admin addresses point here; SPF,
   DKIM, DMARC and MX for email.

## Later

- A new release: put the new ZIP (+ `.sha256`) here, then **Update to the newest
  release**. It stops if the licence is not valid, writes the database first,
  and keeps the shop open except for a few seconds.
- Something wrong after an update: **Roll back (code only)**. Only if the
  update broke the data: **Roll back with the database** (orders since the
  update are lost; it asks first).
- A new add-on or package: put the new licence file here, then **Install the licence**.

Refresh the scripts in this folder when a release changes them:
`sh deploy/standalone/new-customer.sh <this folder>` in the Umar Techy repository.
