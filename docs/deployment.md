# Deployment

Operational runbook for the **container / self-managed server** deployment,
where a terminal exists and CI drives releases.

> **Deploying on shared hosting (cPanel)? Read
> [cpanel-deployment.md](cpanel-deployment.md) instead.** That path needs no
> terminal at all: upload the package, create the database, import
> `database/marvysocials.sql` through phpMyAdmin, edit `.env`, open the domain.
> The commands on this page are conveniences for maintainers, not requirements
> for an install.

Everything here is CLI-only by design — there are no web-triggered migrations,
seeds or cron endpoints (§66). The one browser-facing exception is `/setup`,
which creates a first administrator only when no staff exists and a valid
`VP_SETUP_TOKEN` is submitted over HTTPS. It never replaces existing users,
migrates, or seeds anything.

> MarvySocials is a traditional PHP MVC application built on CodeIgniter 3.x
> with MySQL/MariaDB, served through PHP-FPM and Nginx. Redis provides
> supplementary caching/background processing where enabled. Node.js/npm is
> used only for optional frontend asset compilation (Tailwind CSS) and is not
> part of the application's backend architecture or runtime.

## Requirements

- PHP 8.1+ with `mysqli`, `mbstring`, `curl`, `openssl`, `bcmath`, `json`
  (plus `redis`, `gd`, `intl`, `zip` for the full feature set)
- Composer (application dependencies)
- PHP-FPM behind Nginx (see `docker/nginx.conf` for the reference config)
- MySQL 8.0 or MariaDB 10.6+
- Redis (optional — sessions and cache fall back to files/database)
- Node.js/npm only if you want to rebuild the Tailwind CSS bundle locally; the
  committed `assets/css/design-system.css` keeps the panel usable without it

## First deploy

```bash
git clone <repo> && cd marvysocials
composer install --no-dev --optimize-autoloader

cp .env.example .env
$EDITOR .env                       # see "Required settings" below

php index.php migrate              # apply migrations through the current version
php index.php seed core            # roles, permissions, settings
php index.php deploy check         # verify before serving traffic
```

`deploy storage` is no longer a step: the runtime directories ship in the tree
and `Env::ensure_writable_paths()` recreates any that are missing on the first
request. The command still exists for hosts where the web user may not create
directories.

Alternatively — and this is what shared hosting does — skip `migrate`/`seed`
entirely and import the one complete database file:

```bash
mysql -u user -p dbname < database/marvysocials.sql   # or phpMyAdmin → Import
```

It contains the schema, migration bookkeeping (so a later `migrate` applies
only what came afterwards) and core seed data, but no user accounts. Create
the first administrator using the HTTPS `/setup` flow and a private
`VP_SETUP_TOKEN`. Regenerate the SQL after any migration or seeder change:

```bash
php tools/build_production_sql.php          # writes database/marvysocials.sql
php tools/build_production_sql.php --check  # CI: fails when it is stale
python3 tools/validate_production_sql.py    # completeness + consistency
```

## Building the cPanel package

```bash
bash tools/build_deployment_package.sh      # -> application-deployment.zip
bash tools/verify_deployment_package.sh application-deployment.zip
                                            # verifies this exact archive in
                                            # a scratch "account"
```

The zip carries CodeIgniter, the compiled CSS, the pre-created writable
directories and `database/marvysocials.sql`, so the destination host needs
neither Composer nor npm. The active CI workflow builds and verifies the
production archive after its PHP and Docker jobs pass; on main-branch pushes it
uploads an Actions artifact with the commit and checksum. This does not deploy
the site. See [the Actions guide](github-actions/README.md) for download and
existing-install upgrade precautions; the separate release workflow is optional.

`deploy check` exits non-zero if anything is unsafe, so it can gate a release:

```bash
php index.php deploy check || exit 1
```

## Required settings

| Variable | Why it matters |
| --- | --- |
| `ENCRYPTION_KEY` | Encrypts provider API keys and TOTP secrets at rest. **The app refuses to boot in production** if this is unset, shorter than 32 characters, or still the `.env.example` placeholder. Generate with `openssl rand -base64 32`. |
| `APP_URL` | Must be `https://` in production — session cookies are `Secure`, so logins silently fail over plain http. |
| `DB_PASSWORD` | Preflight fails production on the shipped default. |
| `APP_ENV` | `production` enables the strict checks, HSTS and secure cookies. |

Rotating `ENCRYPTION_KEY` invalidates every stored provider key and MFA secret.
There is no re-encryption path yet — providers must be re-keyed and users must
re-enrol MFA.

### Booleans in `.env`

`1`, `true`, `yes`, `on` are true; **everything else is false**, including the
literal `false`. This is read through `env_bool()` rather than a `(bool)` cast,
because `getenv()` returns strings and every non-empty string is truthy in PHP
— `HTTP_ALLOW_PRIVATE_HOSTS=false` used to *disable* SSRF protection.

## Workers

Ten cron jobs do all the asynchronous work. Without them, drip-feed orders
never advance, subscriptions never renew, payouts never pay and queued email
never sends.

```bash
crontab cron/crontab.example       # bare metal
docker compose up -d cron          # containers (dedicated worker service)
```

Each job takes an exclusive `flock` so a slow run is skipped rather than
overlapped. Run history:

```bash
php index.php cron status          # last 20 job_runs
```

| Job | Schedule |
| --- | --- |
| `dripfeed` | every minute |
| `order_status` | every 2 minutes |
| `subscriptions`, `provider_health`, `refill_status`, `payment_reconciliation`, `email_queue` | every 5 minutes |
| `affiliate_payouts` | every 10 minutes |
| `analytics` | hourly |
| `provider_sync` | hourly |

## Health checks

| Endpoint | Meaning | Wire it to |
| --- | --- | --- |
| `GET /health/live` | the process is up; touches no dependency | container liveness probe / restart policy |
| `GET /health/ready` | database reachable, schema at the expected version, log directory writable, Redis reachable if present | load balancer / readiness probe |

Keep these distinct. A liveness probe that checks the database turns a brief
database blip into a restart loop. Readiness returns `200` or `503` and never
includes exception text — it is unauthenticated.

An instance whose schema version does not match the code reports **unready**:
serving requests against an unexpected schema corrupts data quietly.

## Storage

| Path | Contents |
| --- | --- |
| `storage/logs/` | application and cron logs |
| `storage/cache/sessions/` | file-based sessions (unused when `SESS_DRIVER=redis`) |
| `application/cache/` | CI cache |

Tracked as empty directories with `.gitignore` files, because CI3 silently
discards log output when `log_path` does not exist. They must be writable by
the PHP-FPM user:

```bash
chown -R www-data:www-data storage application/cache
```

## Upgrades

```bash
php index.php deploy check         # confirm current state is sane
git pull
composer install --no-dev --optimize-autoloader
php index.php migrate              # forward-only
php index.php deploy check
# restart php-fpm (opcache runs with validate_timestamps=0)
```

Migrations are forward-only in production. `migrate fresh` drops every table
and refuses to run under `APP_ENV=production` without `--force`.

## Backups

Nothing here is automated yet — wire these into whatever scheduler you use.

```bash
# Database (the only stateful component; --single-transaction avoids locking)
mysqldump --single-transaction --quick --routines \
  -h "$DB_HOST" -u "$DB_USER" -p"$DB_PASSWORD" "$DB_NAME" \
  | gzip > "backup-$(date -u +%F-%H%M).sql.gz"

# Restore
gunzip -c backup-2026-08-17-0300.sql.gz | mysql -h "$DB_HOST" -u "$DB_USER" -p "$DB_NAME"
```

Also back up `.env` — specifically `ENCRYPTION_KEY`. A database backup restored
without the matching key leaves every provider credential and MFA secret
undecryptable.

Uploads live in S3-compatible storage (`STORAGE_*`); use the provider's own
versioning or replication. Verify restores periodically against a scratch
database — an untested backup is a hypothesis.

## TLS

Terminate TLS at the web server, reverse proxy or load balancer and enforce
HTTPS before the application receives credentials. The application recognizes
forwarded HTTPS headers without authenticating the sender. If TLS terminates
upstream, restrict origin access to trusted proxies and make the proxy strip
and replace all client-supplied HTTPS/forwarding headers (including
`X-Forwarded-Proto`, `X-Forwarded-Ssl` and `CF-Visitor`). Do not expose the
origin over untrusted plaintext HTTP; a spoofed header can otherwise make the
application treat a plaintext request as secure. Verify redirects, HSTS and
secure cookies on the deployed host.

`docker/nginx/nginx.conf` is an HTTP-only development config. For production
use `docker/nginx/nginx.prod.conf` (wired by `docker-compose.production.yml`):
TLS 1.2/1.3, HSTS, HTTP→HTTPS redirect, certificate material bind-mounted from
`docker/nginx/certs/` (or terminate at an upstream load balancer and forward
`X-Forwarded-Proto`).

## Production compose

`docker-compose.production.yml` is the shipped production stack. It differs
from the development compose in that every credential is `${VAR:?}`-required
(compose refuses to boot with empty secrets), MailHog and MinIO are absent
(real SMTP and managed object storage instead), MySQL/Redis publish no host
ports, Redis enforces `--requirepass`, JSON logs rotate, and `APP_ENV` /
`CI_ENV` are pinned to `production` so `deploy check` applies its strictest
rules before php-fpm starts. Boot order:

```bash
docker compose -f docker-compose.production.yml up -d
docker compose -f docker-compose.production.yml exec app php index.php migrate
docker compose -f docker-compose.production.yml exec app php index.php seed core
curl -fsS https://<host>/health/ready    # must answer ready
```

Backups / PITR / restore rehearsal: **docs/backups.md**.

## Webhooks

Payment webhooks are excluded from CSRF (`webhook/.+`) because they arrive
server-to-server. Every handler verifies the provider signature and stores the
event idempotently, so replays are inert. Point each gateway at
`https://<host>/webhook/<gateway>` and set the corresponding `*_WEBHOOK_SECRET`.

## Preflight reference

`php index.php deploy check` reports `OK` / `WARN` / `FAIL`; only `FAIL` exits
non-zero.

| Check | Fails when |
| --- | --- |
| `encryption_key` | unset, too short, or a known placeholder (production only) |
| `php_version` | older than 8.1 |
| `ext:*` | a required extension is missing |
| `writable:*` | a runtime directory is missing or read-only |
| `https` | `APP_URL` is unset, or not https in production |
| `db_password` | a known default in production |
| `schema` | migrations table missing, or version ≠ code's expectation |
| `debug` | `APP_DEBUG` on in production (warning) |
| `demo_mode` | `DEMO_MODE` on in production (warning) |
| `mock_providers` | an ACTIVE provider row uses an offline MOCK adapter (production failure) |
| `db_connectivity` | MySQL does not answer `SELECT 1` |
| `secure_cookies` | session cookies are not `HttpOnly`/`Secure`/`SameSite` |
| `required_secrets` | `APP_KEY`/`ENCRYPTION_KEY`, `DB_NAME` or `DB_USER` missing |
| `environment_consistency` | `CI_ENV` and `APP_ENV` disagree |
