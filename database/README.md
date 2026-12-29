# `database/` — production schema and safe upgrades

| File | What it is |
| --- | --- |
| **`marvysocials.sql`** | The **complete database for a new installation**: full schema plus required roles, permissions, settings, payment methods, catalogues and migration bookkeeping; **no user accounts**. It is derived from `application/migrations/*.php` and `application/seeds/Core_seeder.php` by `php tools/build_production_sql.php`; never edit it by hand. |
| **`upgrade-042-deposit-currency.sql`** | A small, repeatable upgrade for an **existing installation** missing migration 042’s four payment settlement columns. It preserves users, balances, payments, settings, credentials, and all other live data. |
| **`upgrade-046-prestmit.sql`** | Existing installs at 044/045 → 046 (Prestmit gift-card sales). |
| **`upgrade-047-prestmit-payouts.sql`** | Existing installs at 046 → 047 (Prestmit bank payouts and treasury transfers). No-op at any other version; safe to rerun. |
| **`upgrade-048-number-claims.sql`** | Existing installs at 047 → 048 (unique number activation claims). No-op at any other version; safe to rerun. |
| **`upgrade-049-digital-product-download-link.sql`** | Existing installs at 048 → 049 (digital-product external download links). No-op at any other version; safe to rerun. |
| **`upgrade-050-marketplace-listing-images.sql`** | Existing installs at 049 → 050 (marketplace listing gallery images). No-op at any other version; safe to rerun. |
| **`upgrade-051-marketplace-listing-description-mediumtext.sql`** | Existing installs at 050 → 051 (longer marketplace listing descriptions). No-op at any other version; safe to rerun. |
| **`upgrade-052-user-payout-bank-details.sql`** | Existing installs at 051 → 052 (customer-saved payout bank details). No-op at any other version; safe to rerun. |
| **`upgrade-053-email-verification-tokens.sql`** | Existing installs at 052 → 053 (email-verification token columns, the sweep index, and the unverified-account deadline backfill). Until it runs, every emailed verification link fails with HTTP 500. No-op at any other version; safe to rerun. |
| **`upgrade-054-marketplace-order-po-number.sql`** | Existing installs at 053 → 054 (the purchase-order number column, its unique index, and the backfill for pre-existing orders). Until it runs, every marketplace order page fails with HTTP 500. No-op at any other version; safe to rerun. |
| **`upgrade-055-payout-bank-verification.sql`** | Existing installs at 054 → 055: bank verification review and history tables. No accounts are approved by this upgrade. |
| **`upgrade-056-bank-review-permission.sql`** | Existing installs at 055 → 056: add the bank-review permission without granting it to staff roles. |
| **`upgrade-057-payout-review-binding.sql`** | Existing installs at 056 → 057: nullable payout review-event bindings. |
| **`upgrade-058-shop-checkout-intents.sql`** | Existing installs at 057 → 058: encrypted checkout evidence; no orders or payments created. |
| **`upgrade-059-shop-order-manual-status.sql`** | Existing installs at 058 → 059: audited manual order classifications, separate from payment and fulfilment. |
| **`upgrade-060-shop-checkout-execution.sql`** | Existing installs at 059 → 060: durable checkout execution claims; the SQL itself moves no money. |
| **`upgrade-061-shipment-address-snapshot.sql`** | Existing installs at 060 → 061: encrypted snapshots for new shipment destinations; legacy destinations are not backfilled. |
| **`upgrade-062-customer-saved-addresses.sql`** | Existing installs at 061 → 062: customer address-book visibility without deleting shipment history. |
| **`upgrade-063-shipment-progress.sql`** | Existing installs at 062 → 063: expanded shipment progress and estimated delivery date. |
| **`upgrade-064-listing-soft-deletion.sql`** | Existing installs at 063 → 064: retain order history when listings are deleted. |
| **`upgrade-065-giftcard-payout-control.sql`** | Existing installs at 064 → 065: off-by-default gift-card bank payout control. |
| **`upgrade-066-standardvtu-services.sql`** | Existing installs at 065 → 066: inactive StandardVTU extended VTU catalogue rows (IBEDC, KEDCO, NABTEB, recharge PINs, data PINs, bulk SMS, SMM, betting, virtual cards). |
| **`upgrade-067-provider-services-cascade.sql`** | Existing installs at 066 → 067: cleans up orphaned vendor-synced rows across SMM services, VTU, virtual numbers, identity checks, and gift cards (without touching starter/manual rows), deactivates ones with history, and switches provider_id FKs to ON DELETE CASCADE. |
| **`upgrade-068-bestdata-catalogue-coverage.sql`** | Existing installs at 067 → 068: adds the bestdatanig catalogue networks that had no row here (Smile data, NBAIS), switches NABTEB on so its result-checker PINs can sync, and adds the Jos/Benin/Kaduna discos inactive. No schema DDL, nothing moves money, every added product stays inactive. |
| **`schema_verification.php`** | Read-only comparison of a live database with `marvysocials.sql`: every table, column/type, index, and foreign key. The same checks run in the browser at `/deploy-verify.php`. |
| `README.md` | This file. |

## New installation on cPanel

1. Create a database and database user with **ALL PRIVILEGES** under cPanel → MySQL Databases.
2. In phpMyAdmin, select the empty database and import `marvysocials.sql`.
3. Configure `.env` and open `/deploy-verify.php`.
4. When every check passes, delete `deploy-verify.php`.

Create the first administrator through `/setup` over HTTPS with a private,
high-entropy `VP_SETUP_TOKEN`; remove the token after setup. See
`docs/cpanel-deployment.md` for the steps and proxy-security requirements.

## Existing installations: upgrade to migration 060

Back up first and pause requests and workers on all nodes. Do not import the
new-install SQL over live data. Prefer `php index.php migrate latest`. For a
phpMyAdmin-only upgrade at version 044 or later, import 046 (from 044/045),
047 (from 046), 048 (from 047), 049 (from 048), 050 (from 049), 051 (from
050), 052 (from 051), `upgrade-053-email-verification-tokens.sql` (from
052), `upgrade-054-marketplace-order-po-number.sql` (from 053), and
`upgrade-055-payout-bank-verification.sql` (from 054), and
`upgrade-056-bank-review-permission.sql` (from 055), and
`upgrade-057-payout-review-binding.sql` (from 056), and
`upgrade-058-shop-checkout-intents.sql` (from 057), and
`upgrade-059-shop-order-manual-status.sql` (from 058), and
`upgrade-060-shop-checkout-execution.sql` (from 059), and
`upgrade-061-shipment-address-snapshot.sql` (from 060), and
`upgrade-062-customer-saved-addresses.sql` (from 061), and
`upgrade-063-shipment-progress.sql` (from 062), and
`upgrade-064-listing-soft-deletion.sql` (from 063), and
`upgrade-065-giftcard-payout-control.sql` (from 064), and
`upgrade-066-standardvtu-services.sql` (from 065), and
`upgrade-067-provider-services-cascade.sql` (from 066), and
`upgrade-068-bestdata-catalogue-coverage.sql` (from 067) in order
as needed. Check the resulting migration version after each
import; out-of-order scripts deliberately do nothing. Older databases must
apply every missing migration through 044 first. Update all application
nodes before resuming purchases or workers. Rehearse the upgrade against a
backed-up staging copy.

## Existing installations: migration 042 repair

Do **not** import the full `marvysocials.sql` over a live database. It is a
new-install database and includes seed records; it is not a general-purpose
upgrade script.

1. Export a complete backup in phpMyAdmin.
2. Upload/extract the updated application package, retaining the existing
   `.env`, user uploads, and storage data.
3. Select the existing database in phpMyAdmin and import
   `upgrade-042-deposit-currency.sql`.
4. Open `/deploy-verify.php`. Confirm the schema is healthy, then delete the
   verifier.

The 042 repair can be run more than once. It adds each missing column only
when necessary, backfills old payments without changing what customers paid,
and advances the migration version without moving a database already beyond
version 42 backwards. It does not apply missing migrations before or after
042, so do not use it to skip intervening schema upgrades.

## Development / CI

```bash
php tools/build_production_sql.php           # regenerate the new-install SQL
php tools/build_production_sql.php --check   # fail if it is stale
php tools/verify_database.php                # static code/schema audit
python3 tools/validate_production_sql.py     # deep SQL lint (sqlglot required)
bash tools/build_deployment_package.sh       # rebuild deployment artifact
```
