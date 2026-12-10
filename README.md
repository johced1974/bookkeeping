# Cass Bookkeeping

Multi-tenant Swedish bookkeeping (bokföring) platform, an alternative to Fortnox/Visma.
Plain PHP 8.2+ and MySQL/MariaDB, no build step, so it runs on ordinary shared hosting (one.com) at `https://www.cass.se/bookkeeping`.

## Phase 1 features

- **Multi-tenant**: each company (tenant) has its own books. Users can belong to several companies, with roles owner, bookkeeper and read-only.
- **Super admin** (`/admin`): all companies and users, suspend/activate companies, grant super admin, platform stats, database migrations.
- **Login with Auth0** (Universal Login, OIDC). Invitations by e-mail are claimed on first login.
- **Company info**: name, org.nr (validated), legal form, VAT number, address, bank details, VAT period, accounting method, K2/K3, fiscal year start.
- **Fiscal years**: calendar or non-calendar, up to 18 months; opening balances (IB), carry-over of closing balances (result goes to 2099), period locking and closing.
- **Chart of accounts**: BAS-based standard plan (≈200 accounts, Swedish + English names), each account can map to a momsdeklaration box.
- **Verifikat** with **autosave**: drafts autosave while typing; posting assigns a gapless number per series and year. Posted vouchers can be corrected while the period is open (every change is logged with before/after), or reversed with a correction voucher. Receipts/PDFs can be attached.
- **VAT report** (momsdeklaration boxes 05–62, whole kronor) per month/quarter/year, plus a one-click VAT settlement voucher (against 2650, rounding to 3740) that also locks the period.
- **Reports**: trial balance, general ledger, journal, income statement, balance sheet. All printable to PDF.
- **SIE4** import and export.
- **Audit trail** (behandlingshistorik) of every change.
- **REST API** for other systems (e.g. booking sites) to push verifikat, with per-company API keys and idempotent `external_id`.
- **Swedish and English** UI.
- **Invoicing**: products/services (price, VAT rate, sales account), customers (Swedish, EU reverse charge, export; invoice language), invoices with autosave, PDF (dompdf), e-mail (PHPMailer/SMTP) with a personal invoice link whose views/downloads are logged as delivery proof, payments and credit invoices. Booking follows the company's method: faktureringsmetoden books 1510/30xx/26xx on issue and 1930/1510 on payment; kontantmetoden books sales and VAT pro rata on payment.

Designed for later phases: the VAT boxes and saved VAT returns are ready for a Skatteverket export, and accounts have SRU codes for Bokslut/INK2.

## Structure

```
index.php, routes.php    Front controller and routes
src/Core                 Small framework: DB, router, auth (Auth0), tenant context, i18n, audit
src/Services             Bookkeeping logic (vouchers, years, VAT, reports, SIE, attachments, API keys)
src/Controllers          HTTP controllers
views/                   PHP templates
lang/sv.php, lang/en.php Translations
assets/                  CSS/JS (no build step)
database/migrations      SQL migrations (all tables prefixed bookkeeping_)
data/bas.php             Standard chart of accounts
tests/                   Test suite (php tests/run.php)
```

## Local development

```bash
composer install
cp config.example.php config.php   # set env=dev, dev_login=true, db settings
php bin/migrate.php
php -S localhost:8080 dev-router.php
# open http://localhost:8080/bookkeeping/
php tests/run.php                  # uses database bookkeeping_test (see tests/run.php)
```

## Deploying to one.com

1. Create a MySQL database in the one.com control panel (tables are prefixed `bookkeeping_`, so a shared database is fine).
2. Run `bin/build.sh` and upload `dist/bookkeeping.zip`; unzip so the files are in `<webroot>/bookkeeping/`.
3. Copy `config.example.php` to `config.php` on the server and fill in database and Auth0 settings. Put your e-mail in `super_admin_emails`.
4. Run the migrations: either `php bin/migrate.php` over SSH, or sign in as super admin and click **Update database** on `/admin`.
5. Make sure PHP 8.2 or newer is selected for the site.

`.htaccess` routes everything through `index.php` and blocks direct access to `src/`, `config.php`, `storage/` etc.

## Auth0 setup

Create a **Regular Web Application** in Auth0:

- Allowed Callback URLs: `https://www.cass.se/bookkeeping/callback`
- Allowed Logout URLs: `https://www.cass.se/bookkeeping/`
- Copy Domain, Client ID and Client Secret to `config.php`, and generate `cookie_secret` with `php -r "echo bin2hex(random_bytes(32));"`.

## API

Company owners create keys under **API keys**. Example:

```bash
curl -X POST https://www.cass.se/bookkeeping/api/v1/vouchers \
  -H "Authorization: Bearer bk_..." -H "Content-Type: application/json" \
  -d '{"source":"booking-app","external_id":"booking-10234","date":"2026-12-09",
       "description":"Bokning #10234","post":true,
       "rows":[{"account":1930,"debit":1250},{"account":3001,"credit":1000},{"account":2611,"credit":250}]}'
```

- `201` with the voucher (`number` e.g. `A17`). Retrying the same `source` + `external_id` returns `200` with `idempotent_replay: true` and never books twice.
- `"post": false` creates a draft for review.
- Optional `attachments: [{filename, content_base64}]`.
- `GET /api/v1/vouchers/{id}`, `GET /api/v1/vouchers?source=..&external_id=..`, `GET /api/v1/accounts`, `GET /api/v1/company`.

## Bookkeeping rules implemented (Bokföringslagen)

- Gapless numbering per series and fiscal year; posted vouchers can never be deleted.
- Changes to posted vouchers are logged with who, when and before/after; locked periods only allow correction by reversal.
- Attachments on posted vouchers cannot be removed.
- Money is stored as integer öre.

## Roadmap

- Phase 2: Skatteverket export of the VAT return, periodic summary (EU sales).
- Later: Bokslut, INK2/SRU, invoicing, bank file import.
