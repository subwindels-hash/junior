# Deploying Windels Social Panel on cPanel

**Upload the files → create the database → import one SQL file → edit `.env` →
open the domain.** That is the whole process. No Terminal, no SSH, no Composer,
no Node.js, no migration command, no seed command, no installer script.

The numbered installation steps below are for a new database or a move to a
new hosting account. **Do not import the complete new-install SQL over a live
database that already contains customers or transactions.** Existing-install
updates use the included release-specific upgrade files described below.

### Updating an existing installation

1. Export a complete database backup in phpMyAdmin. Pause application requests
   and workers on **every** node while upgrading; do not mix old and new
   number-purchase code against the same database.
2. Upload/extract the updated application package on every node, preserving
   the current `.env`, user uploads, and storage data.
3. Check the single `version` row in the existing database's `migrations`
   table. The preferred upgrade is `php index.php migrate latest` if you have
   CLI access. For a phpMyAdmin-only upgrade starting at version 044 or later,
   import these files **in order**, only when their starting version applies:
   - 044 or 045 → `database/upgrade-046-prestmit.sql` → 046
   - 046 → `database/upgrade-047-prestmit-payouts.sql` → 047
   - 047 → `database/upgrade-048-number-claims.sql` → 048
   - 048 → `database/upgrade-049-digital-product-download-link.sql` → 049
   - 049 → `database/upgrade-050-marketplace-listing-images.sql` → 050
   - 050 → `database/upgrade-051-marketplace-listing-description-mediumtext.sql` → 051
   - 051 → `database/upgrade-052-user-payout-bank-details.sql` → 052
     (adds five nullable `users` columns for the customer-saved payout account;
     until it runs the Payout account page explains that the upgrade is pending)
   - 052 → `database/upgrade-053-email-verification-tokens.sql` → 053
     (adds the six verification/legal-hold `users` columns, the sweep index and
     the unverified-account deadline backfill; until it runs every emailed
     verification link fails with HTTP 500)
   - 053 → `database/upgrade-054-marketplace-order-po-number.sql` → 054
     (adds and backfills the purchase-order number)
   - 054 → `database/upgrade-055-payout-bank-verification.sql` → 055
     (adds bank review storage; it does not itself approve or block accounts)
   - 055 → `database/upgrade-056-bank-review-permission.sql` → 056
     (adds the bank-review permission without granting it to staff roles)
   - 056 → `database/upgrade-057-payout-review-binding.sql` → 057
     (adds nullable payout review-event bindings; no legacy payout is approved)
   - 057 → `database/upgrade-058-shop-checkout-intents.sql` → 058
     (records encrypted checkout evidence; it does not create or repair orders)
   - 058 → `database/upgrade-059-shop-order-manual-status.sql` → 059
     (adds independent manual classifications and their audit history)
   - 059 → `database/upgrade-060-shop-checkout-execution.sql` → 060
   - 060 → `database/upgrade-061-shipment-address-snapshot.sql` → 061
   - 061 → `database/upgrade-062-customer-saved-addresses.sql` → 062
   - 062 → `database/upgrade-063-shipment-progress.sql` → 063
   - 063 → `database/upgrade-064-listing-soft-deletion.sql` → 064
   - 064 → `database/upgrade-065-giftcard-payout-control.sql` → 065
     (adds durable claims for eligible checkout execution; it moves no money during migration)
   - 065 → `database/upgrade-066-standardvtu-services.sql` → 066
     (adds inactive StandardVTU extended VTU catalogue rows; no schema DDL and no money moves)
   - 066 → `database/upgrade-067-provider-services-cascade.sql` → 067
     (cleans up orphaned vendor-synced rows across SMM services, VTU, virtual numbers, identity checks, and gift cards; deactivates ones with history; switches provider_id FKs to ON DELETE CASCADE)
   - 067 → `database/upgrade-068-bestdata-catalogue-coverage.sql` → 068
     (adds the bestdatanig catalogue networks that had no row here — Smile data, NBAIS — and switches on NABTEB so its PINs can sync; every added product stays inactive)

   Read each file's result and confirm the resulting migration version before
   proceeding; an out-of-sequence script deliberately does nothing. Older
   databases must first apply every missing migration through 044 (prefer the
   CLI migration runner). The separate `database/upgrade-042-deposit-currency.sql` is
   only a repair for migration 042, not a replacement for intervening
   migrations. Do not import the fresh-install SQL over a live database.
4. Optionally import `database/upgrade-branding-windels-social-panel.sql` to
   refresh legacy default name and colour values while preserving custom ones.
5. Open `/deploy-verify.php`; confirm every schema check passes, then delete the
   verifier. Resume requests and workers only after the database and every
   application node are upgraded.

The version-specific scripts are repeatable after interruption; MySQL DDL can
commit independently, so always inspect the result. Backups and a staging
rehearsal are essential.

---

## What you need

| | |
| --- | --- |
| Hosting | cPanel with PHP **8.1+** and MySQL 5.7+ / MariaDB 10.4+ |
| PHP extensions | `mysqli`, `mbstring`, `openssl`, `curl`, `json`, `bcmath` (cPanel → Select PHP Version → Extensions) |
| The package | `application-deployment.zip` — from the successful **main push** CI run's GitHub Actions artifact, or built locally with `bash tools/build_deployment_package.sh`. The Actions download is an outer archive containing the deployment ZIP, source commit and checksum; select the run for the commit you intend to deploy. The package is not committed to git. It contains the application, framework, assets and versioned database upgrade files. |

The framework is inside the package, so `composer install` is not required on
the destination host; the CSS is pre-built, so `npm install` is not required
there either. The CI artifact includes production Composer dependencies. A
local build made without Composer uses a fallback autoloader and omits optional
packages such as Redis/S3 dependencies. **Do not overwrite an existing full
`vendor/` installation with a fallback build** if the site relies on those
features. Build with production dependencies installed and rehearse the upgrade
on staging first.

---

## 1. Upload

1. **cPanel → File Manager**.
2. Open the directory your domain serves — usually `public_html`, or
   `public_html/subdomain` for an addon/subdomain.
3. **Upload** `application-deployment.zip`.
4. Select it → **Extract**.
5. Check that `index.php` sits *directly* in that directory, next to
   `application/`, `system/` and `assets/`. If the extract created an extra
   folder level, select everything inside it and **Move** it up one level.

Delete the zip when you are done.

---

## 2. Create the database

**cPanel → MySQL® Databases**:

1. **Create New Database** — e.g. `panel`. cPanel prefixes it with your account
   name, so the real name becomes something like `myaccount_panel`.
2. **Add New User** — e.g. `panel`, with a long random password. Real name:
   `myaccount_panel`.
3. **Add User To Database** → tick **ALL PRIVILEGES** → *Make Changes*.

Write down the three prefixed values: **database name**, **user name**,
**password**. They go into `.env` in step 4.

---

## 3. Import the database

**cPanel → phpMyAdmin**:

1. Select the database you just created in the left-hand list.
2. Open the **Import** tab.
3. **Choose file** → `database/marvysocials.sql` from the extracted package
   (download it from File Manager first if your browser needs a local copy).
4. Press **Go**.

That single file creates everything: all tables, columns, indexes and foreign
keys, the migration bookkeeping, roles, permissions, application settings,
feature flags, payment methods, email templates, FAQs, currencies, the VTU /
numbers / identity / gift card catalogues and marketplace categories. It
contains no user accounts; create the first administrator in step 6.

**There is no migration step and no seed step afterwards.** The database is
finished when the import finishes.

> If phpMyAdmin refuses the upload because the file is larger than the host's
> limit, compress it first (`marvysocials.sql.zip`) — phpMyAdmin imports zipped
> SQL directly.

---

## 4. Configure `.env`

In **File Manager**, copy `.env.example` to `.env` (right-click → Copy, then
Rename), then right-click `.env` → **Edit** and set:

```ini
CI_ENV=production

VP_BASE_URL=https://yourdomain.com

VP_DB_HOST=localhost
VP_DB_PORT=3306
VP_DB_NAME=myaccount_panel
VP_DB_USER=myaccount_panel
VP_DB_PASS=the-password-you-set

VP_ENCRYPTION_KEY=32-or-more-random-characters
VP_AUTH_SECRET=another-32-or-more-random-characters
```

Save.

* `VP_ENCRYPTION_KEY` protects provider API keys, TOTP secrets and gift card
  codes stored in the database. The panel refuses to start in production while
  it is empty, shorter than 32 characters, or still an example value.
* `VP_AUTH_SECRET` signs password-reset and email-verification links and
  session tokens.
* Generate them anywhere that produces long random strings — a password
  manager is fine. If you have a shell handy, `openssl rand -base64 32`.

Optional, and all documented inline in `.env.example`: mail transport
(`VP_MAIL_*`), payment gateway keys, fulfilment provider credentials, Redis,
S3 storage, session/cache tuning.

---

## 5. Verify the deployment (one page, in the browser)

Visit `https://yourdomain.com/deploy-verify.php`.

It checks, and names the exact fix for anything red:

- PHP version and required extensions (`mysqli`, `mbstring`, `curl`,
  `openssl`, `bcmath`, `json` + recommended ones)
- the CodeIgniter system path — resolved automatically from `system/` or
  `vendor/codeigniter/framework/system`, whichever the upload produced
- `vendor/autoload.php` (bundled fallback or full composer install)
- writable runtime directories (with real write probes, not guesses)
- `.env` — required values present, secrets non-default, https base URL
- database credentials **and a live connection**, including whether the
  `marvysocials.sql` import actually ran (table count)

**Delete `deploy-verify.php` when everything is green** — File Manager →
right-click → Delete. (Or set `VP_VERIFY_DISABLE=1` in `.env` to disable it
without deleting.) It can also run from a shell: `php deploy-verify.php`
exits 0/1, so monitoring can gate on it.

---

## 6. Open the site

Visit `https://yourdomain.com`.

The homepage should render. For a **new empty database**, create the first
administrator as follows:

1. Generate a high-entropy secret (for example, 32 random bytes encoded as
   hex) and set `VP_SETUP_TOKEN` in the server's `.env`. Keep it private.
   Enforce HTTPS at the web server or trusted edge before entering it.
   The app accepts forwarded HTTPS headers without authenticating the proxy;
   restrict origin access to the trusted proxy and make that proxy strip and
   replace client-supplied forwarding headers. Do not expose the origin over
   untrusted plaintext HTTP.
2. Visit `https://yourdomain.com/setup`. Enter the token in the form, together
   with the new administrator's username, email and password (12 characters
   minimum). Never put the token in a URL.
3. Remove `VP_SETUP_TOKEN` from `.env` after successful setup and sign in at
   `https://yourdomain.com/admin/login`.

The setup form creates a Super Admin only when no staff account exists. It
does not modify existing administrators. The staff count is the only gate, so
if every staff account is ever removed the form reopens for the operator who
holds `VP_SETUP_TOKEN`; a previously completed setup does not lock you out.
If one exists, use staff sign-in or `/forgot-password` instead. The database
import contains no default accounts. **Older releases shipped publicly known
passwords**: if you imported an older release, immediately rotate those
credentials or disable the unused accounts; this update will not do so for you.
Do not import a fresh database over existing production data.

---

## Folder permissions

The application creates its own runtime directories on the first request, and
the package already contains them. You only need this section if something is
not writable — the deployment checks and the error log will say so.

**cPanel → File Manager → select the folder → Permissions:**

| Folder | What is in it | Permissions |
| --- | --- | --- |
| `storage/logs/` | application log | 755 (or 775) |
| `storage/cache/` | cached settings and templates | 755 (or 775) |
| `storage/cache/sessions/` | logged-in sessions | 755 (or 775) |
| `assets/uploads/` | uploaded images and PDFs | 755 (or 775) |
| `application/cache/` | CodeIgniter cache | 755 (or 775) |

Files 644, directories 755. Some hosts run PHP as a different user than the one
that owns the files; those need 775 on the five folders above. Nothing needs
777, and nothing needs `chmod`, `chown` or `find` from a shell.

Each of those directories ships with its own `.htaccess`, so logs, caches and
sessions are not readable over HTTP even though they sit inside the document
root. `assets/uploads/` is deliberately different: it is served to browsers,
but with PHP execution switched off.

---

## Migrating an existing panel to a new cPanel account

Same five steps, with two differences.

**Export from the old account:**

1. **File Manager** → select the application folder → **Compress** → download
   the zip. (Or reuse `application-deployment.zip` — the files are the same;
   only `.env`, `assets/uploads/` and the database carry your data.)
2. **phpMyAdmin** → select the old database → **Export** → *Quick*, format
   **SQL** → Go. Save the `.sql` file.
3. Open the old `.env` and copy the values of `VP_ENCRYPTION_KEY` (or
   `ENCRYPTION_KEY`) and `VP_AUTH_SECRET` (or `APP_KEY`).

**On the new account:**

4. Upload and extract the files (step 1), and upload the contents of
   `assets/uploads/` if you compressed the app without them.
5. Create the new database and user (step 2).
6. Import **your exported dump**, not `database/marvysocials.sql` — your dump
   already contains the schema *and* your live data.
7. Edit `.env` (step 4) with the **new** database name/user/password and the
   new domain, and paste the **old** `VP_ENCRYPTION_KEY` and `VP_AUTH_SECRET`
   back in unchanged.
8. Open the domain. Existing users, including the administrator, log in with
   the passwords they already had.

> **The secrets must travel with the database.** Provider API keys, TOTP
> secrets and gift card codes are encrypted at rest with `VP_ENCRYPTION_KEY`.
> Generate a new key on the new server and those rows become undecryptable —
> the panel will run, but every stored provider credential has to be re-entered
> and every user with two-factor authentication has to re-enrol.

Nothing about a migration requires new secrets, a new installer run, or a
terminal.

---

## Background jobs (recommended)

Drip-feed orders, subscription renewals, provider status polling, payment
reconciliation, email delivery and automatic display-currency rates all run as
background jobs. The panel also has a built-in site-traffic auto-run heartbeat:
if cron has not been installed yet, ordinary page loads run due jobs a few at a
time so an active site keeps moving. A real crontab is still recommended because
it runs on schedule even when nobody visits.

**cPanel → Cron Jobs** → *Add New Cron Job*. The easiest path is to copy the
current block from **Admin → System → Cron jobs**, which is generated from the
same schedule table the app uses. If you add jobs manually, add **every** line
below (adjust the PHP path and the application path to your account — cPanel
shows the correct `php` binary under *Select PHP Version*). Gift-card sales are
only settled and paid by the `giftcard_sales` job, so do not skip it:

| Common settings | Command |
| --- | --- |
| Once per minute | `cd /home/myaccount/public_html && /usr/local/bin/php index.php cron dripfeed >/dev/null 2>&1` |
| Once per minute | `cd /home/myaccount/public_html && /usr/local/bin/php index.php cron numbers_status >/dev/null 2>&1` |
| Once per minute | `cd /home/myaccount/public_html && /usr/local/bin/php index.php cron email_queue >/dev/null 2>&1` — sends queued email |
| Every 2 minutes | `cd /home/myaccount/public_html && /usr/local/bin/php index.php cron vtu_status >/dev/null 2>&1` |
| Every 2 minutes | `cd /home/myaccount/public_html && /usr/local/bin/php index.php cron giftcard_codes >/dev/null 2>&1` — delivers bought gift-card codes |
| Every 2 minutes | `cd /home/myaccount/public_html && /usr/local/bin/php index.php cron giftcard_sales >/dev/null 2>&1` — settles gift-card sales and bank payouts |
| Every 2 minutes | `cd /home/myaccount/public_html && /usr/local/bin/php index.php cron order_status >/dev/null 2>&1` |
| Every 2 minutes | `cd /home/myaccount/public_html && /usr/local/bin/php index.php cron inbox_poll >/dev/null 2>&1` |
| Every 5 minutes | `cd /home/myaccount/public_html && /usr/local/bin/php index.php cron marketplace_release >/dev/null 2>&1` |
| Every 5 minutes | `cd /home/myaccount/public_html && /usr/local/bin/php index.php cron subscriptions >/dev/null 2>&1` |
| Every 5 minutes | `cd /home/myaccount/public_html && /usr/local/bin/php index.php cron provider_health >/dev/null 2>&1` |
| Every 5 minutes | `cd /home/myaccount/public_html && /usr/local/bin/php index.php cron refill_status >/dev/null 2>&1` |
| Every 5 minutes | `cd /home/myaccount/public_html && /usr/local/bin/php index.php cron payment_reconciliation >/dev/null 2>&1` |
| Every 5 minutes | `cd /home/myaccount/public_html && /usr/local/bin/php index.php cron fundsvera_expire >/dev/null 2>&1` |
| Every 10 minutes | `cd /home/myaccount/public_html && /usr/local/bin/php index.php cron service_recovery >/dev/null 2>&1` |
| Every 10 minutes | `cd /home/myaccount/public_html && /usr/local/bin/php index.php cron earnings_release >/dev/null 2>&1` — makes referral earnings withdrawable |
| Every 10 minutes | `cd /home/myaccount/public_html && /usr/local/bin/php index.php cron affiliate_payouts >/dev/null 2>&1` |
| Every 15 minutes | `cd /home/myaccount/public_html && /usr/local/bin/php index.php cron pin_rotation >/dev/null 2>&1` |
| Hourly | `cd /home/myaccount/public_html && /usr/local/bin/php index.php cron currency_rates >/dev/null 2>&1` |
| Hourly | `cd /home/myaccount/public_html && /usr/local/bin/php index.php cron analytics >/dev/null 2>&1` |
| Hourly | `cd /home/myaccount/public_html && /usr/local/bin/php index.php cron provider_sync >/dev/null 2>&1` |
| Daily at 03:30 | `cd /home/myaccount/public_html && /usr/local/bin/php index.php cron identity_purge >/dev/null 2>&1` |
| Daily at 04:15 | `cd /home/myaccount/public_html && /usr/local/bin/php index.php cron unverified_purge >/dev/null 2>&1` |

`cron/crontab.example` in the package lists every available job with its
recommended schedule, and `php index.php cron` prints the same list.

If a host cannot run a PHP command but can call a URL from a scheduler, set
`VP_CURRENCY_RATE_WEBHOOK_SECRET` and call
`https://yourdomain.com/webhook/currency-rates?secret=...` for the currency
rate refresh only. That endpoint is optional, signed, and runs the same locked
`currency_rates` worker as the crontab/Admin button.

This is the only place a PHP command line appears anywhere in this document,
it is entered through a cPanel form rather than a terminal, and the panel
serves traffic correctly without it because the auto-run heartbeat is on by
default.

---

## Troubleshooting

| Symptom | Cause | Fix |
| --- | --- | --- |
| “CodeIgniter framework files are missing” / “system folder path does not appear to be set correctly” | The upload was cut short — `system/` (and/or `vendor/`) is incomplete | Re-upload the zip and re-extract. The package ships the framework as ordinary files in **both** auto-detected locations, so no symlink or `composer install` is ever needed. `/deploy-verify.php` confirms the fix. |
| “The panel is not configured yet” | `.env` missing a required value | The page names it. Edit `.env` in File Manager. |
| Blank page / HTTP 500 | Usually a permissions problem | Set the five folders above to 755/775; check `storage/logs/log-*.php`. |
| “Unable to connect to your database server” | Wrong `VP_DB_*` values, or the user is not assigned to the database | cPanel → MySQL Databases → *Add User To Database* → ALL PRIVILEGES. |
| Homepage loads but every link 404s | `.htaccess` was not extracted (File Manager hides dotfiles by default) | File Manager → Settings → *Show Hidden Files*, confirm `.htaccess` exists next to `index.php`. |
| Login form reloads without an error | Session cookies are `Secure` but the site is on plain http | Install the free certificate in cPanel → SSL/TLS Status, then set `VP_BASE_URL=https://…`. |
| Admin login works but every `/admin` page bounces to Security | `admin_mfa_required` is on and the account has no authenticator yet | Turn the setting off in Admin → Settings, or update `admin_mfa_required=0` in the `settings` table. |
| Provider keys stopped working after a move | `VP_ENCRYPTION_KEY` changed | Restore the old key in `.env`. |
| Uploaded images 404 | `assets/uploads/` missing or not writable | Create it in File Manager and set 755/775. |
| A CSS/JS fix shipped but the browser (or a shared host's cache) still shows the old design — e.g. cards still lift and tilt on hover | Static assets are cached hard | Not usually needed: `assets/css/*.css` and `assets/js/*.js` are linked through `marvy_asset_url()`, which appends `?v=<file mtime>`, so a replaced file gets a new URL automatically. Keep file timestamps when copying (do not force them all to one date) and clear the CDN/host page cache once. A hard reload (Ctrl/Cmd+Shift+R) clears the old copy from the browser. |

The application log is `storage/logs/log-YYYY-MM-DD.php`, readable from File
Manager.

---

## What each file in the package is for

```
application-deployment.zip
├── index.php                 front controller — reads .env, boots the app
├── .htaccess                 clean URLs + denies application/, system/, database/, dotfiles
├── .env.example              copy to .env and edit; the only configuration
├── deploy-verify.php         browser diagnostics — delete after a green report
├── README-DEPLOYMENT.txt     this guide, condensed to one screen
├── application/              controllers, models, views, libraries, config
├── system/                   CodeIgniter 3.1.13, REAL files (no symlink — works everywhere)
├── vendor/                   codeigniter/framework + fallback autoloader;
│   │                         full composer dependencies when built after composer install
│   └── codeigniter/framework/system/   ← the second path index.php auto-detects
├── assets/                   css, js, images, uploads/ (writable)
├── storage/                  logs/ and cache/ (writable, pre-guarded)
├── cron/                     crontab example for cPanel → Cron Jobs
└── database/
    ├── marvysocials.sql           new-install schema + core data, no accounts
    ├── upgrade-046-prestmit.sql
    ├── upgrade-047-prestmit-payouts.sql
    ├── upgrade-048-number-claims.sql
    ├── upgrade-049-digital-product-download-link.sql
    ├── upgrade-050-marketplace-listing-images.sql
    ├── upgrade-051-marketplace-listing-description-mediumtext.sql
    ├── upgrade-052-user-payout-bank-details.sql
    └── upgrade-053-email-verification-tokens.sql
```

`index.php` auto-detects the framework in `system/` first and
`vendor/codeigniter/framework/system` second — both always exist in the
package, as ordinary files, so no composer install and no symlink support is
needed at the destination. The remaining composer packages (S3 storage,
Redis, payment SDKs) stay optional feature flags: the request path never
requires them.

---

## For maintainers: rebuilding the package

The zip is a build artifact, not a tracked file. A successful main-branch CI
push publishes it under GitHub Actions → CI → the run → Artifacts; the optional
release workflow is separate and must be activated before it can publish a
release. After changing application code, a migration or the core seed, rebuild it:

```bash
php tools/build_production_sql.php          # regenerate database/marvysocials.sql
bash tools/build_deployment_package.sh      # regenerate application-deployment.zip
bash tools/verify_deployment_package.sh application-deployment.zip  # verify this exact archive
```

When a local zip exists, `CpanelDeploymentTest` fails if it no longer matches the tree:
its staleness check compares every packaged application file (views, layouts,
assets, config, controllers, models, libraries, database dump, runtime
guards) hash-for-hash against the working tree, not just `marvysocials.sql` and
`index.php`. CI runs all three of the above plus a real MySQL import of
`database/marvysocials.sql`.
