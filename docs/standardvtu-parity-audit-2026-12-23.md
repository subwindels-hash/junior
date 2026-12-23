# StandardVTU API — documentation-to-code parity audit (2026-12-23)

Scope: every service in the StandardVTU Developer API documentation
(`https://standardvtu.com.ng/developer-api.php`, as supplied), audited
against this codebase. The complaint that triggered the audit — "only
Airtime and Data were deployed" — is **no longer true of the code**: all
fourteen documented services are implemented end to end (form → service →
wallet/ledger → adapter → history → admin queue → reconciliation). The
audit below records, per endpoint, where it lives and what proves it, the
gaps this pass found and closed, and the items that **cannot** be closed
from code alone and need the operator's live StandardVTU account.

## Endpoint parity

Auth is `Authorization: Token <secret>` everywhere, sent only by
`StandardVtuNgAdapter` from the encrypted provider row; no secret is ever
rendered to a browser. All calls go through `SecureHttpClient`
(timeout from the provider row, SSRF guards). Purchases are single-attempt
(`max_retries 0`, no redirects) so a retry can never buy twice.

| # | Documented service | Upstream call | Panel implementation | Money path |
|---|---|---|---|---|
| 1 | Airtime | `POST /api/airtime` | `StandardVtuNgAdapter::airtime()` → `VtuService::airtime()` → `/dashboard/vtu/airtime` | Charge face less product discount; refund on clear rejection |
| 2 | Data | `POST /api/data` + `GET /api/plans` | `::data()`, `::variations()` (syncs `GET /plans` into `vtu_products`) → `/dashboard/vtu/data` | Fixed product price; plan codes from the sync, never typed into the frontend |
| 3 | Cable TV | `POST /api/cable-tv` | `::cable()` → `VtuService::cable()` → `/dashboard/vtu/cable` | Fixed bouquet price |
| 4 | Cable validation | `GET /api/cable-tv/validate` | `::verify()` smartcard branch → `VtuService::verify()` → "Verify account" on the cable form | Read-only, no wallet involvement |
| 5 | Electricity | `POST /api/electricity` | `::electricity()` → `VtuService::electricity()` → `/dashboard/vtu/electricity` | Variable amount less disco discount; token/units on the receipt |
| 6 | Electricity validation | `GET /api/electricity/validate` | `::verify()` meter branch → "Verify meter" on the electricity form | Read-only |
| 7 | Exam PIN | `POST /api/exam-pin` | `::education()` → `VtuService::education()` (WAEC/NECO/NABTEB, qty ≤ 10) → `/dashboard/vtu/education` | Fixed price × quantity; PINs stored in `vtu_transactions.extra` |
| 8 | Recharge PIN | `POST /api/recharge-pin` | `::recharge_pin()` → `VtuService::recharge_pin()` (faces 50–1000, qty 1–20) → `/dashboard/vtu/recharge-pin` | Fixed price × quantity |
| 9 | Data PIN | `POST /api/data-pin` | `::data_pin()` → `VtuService::data_pin()` → `/dashboard/vtu/data-pin` | Fixed price × quantity |
| 10 | Bulk SMS | `POST /api/bulk-sms` | `::bulk_sms()` + `StandardVtuNgTools::parse_recipients()/sms_pages()` → `/dashboard/vtu/bulk-sms` | Per-page × recipients × pages, computed server-side |
| 11 | SMM | `POST /api/smm` | `::smm()` → `VtuService::smm()` (per-1,000 pricing) → `/dashboard/vtu/smm` | rate × quantity / 1000 |
| 12 | Betting | `POST /api/betting` | `::betting()` → `VtuService::betting()` (₦100–₦100,000 + surcharge) → `/dashboard/vtu/betting` | Amount + surcharge |
| 13 | Virtual card | `POST /api/virtual-card` | `::virtual_card()` → `VtuService::virtual_card()` (₦2,000–₦200,000 + creation fee) → `/dashboard/vtu/virtual-card` | Funding + fee; only `card_ref`/`masked_pan`/`expiry` ever stored |
| 14 | Wallet transfer | `POST /api/transfer` | **Two distinct transfers — see below** | Native: atomic paired ledger movement. Vendor: super-admin tool only |

Supporting endpoints:

| Documented | Where |
|---|---|
| `GET /api/balance` | `::balance()` — provider "Test connection", balance monitor, super-admin tools page |
| `GET /api/profile` | `::profile()` / `::read('profile')` — super-admin tools page |
| `GET /api/transactions` | `::transactions()` / `::read('transactions', …)` with documented `status`/`service`/`page`/`limit` (≤100) — super-admin tools page |
| `GET /api/plans` | `::plans()` / `::variations()` — catalogue sync |
| `GET /api/status` | `::status()` — `vtu_status` cron sweep, admin re-check, **customer re-check** (new in this pass), webhook-hint settlement |

### The two "transfers" (read this before querying row 14)

The documented `POST /api/transfer` moves money out of the **operator's
StandardVTU vendor wallet** to another StandardVTU account. That behaviour
exists as the super-admin-only tool on `/admin/standardvtu`
(`StandardVtuNgAdapter::order('transfer', …)`, permission
`providers.manage`, role `SUPER_ADMIN`, CSRF + single-use token + audit).
It is deliberately **not** customer-facing: it spends vendor float, and the
recipient must hold a StandardVTU account.

The directive's row 14 — "transfer funds **between platform users**", with a
customer form (recipient username/email/phone, validate, narration,
confirmation, reference) — is a different transfer, and is now implemented
natively:

- `WalletTransferService` + `LedgerService::transfer()`: one locked DB
  transaction, sender DEBIT (`WALLET_TRANSFER_OUT`) and recipient CREDIT
  (`WALLET_TRANSFER_IN`) committed together or not at all; both wallets
  locked in id order; per-wallet currency conversion at the pinned rate;
  `wallet_transfers` clearing account so the double entry balances per
  currency (proven by `WalletTransferTest`, incl. a foreign-currency leg).
- Recorded as a `service_transactions` row (domain `WALLET`, type
  `TRANSFER`) so it appears in the customer's history, the unified purchase
  history (ActivityFeed `WALLET` → transfer receipt), the wallet ledger on
  both sides, and the admin queues.
- Recipient lookup by username, email or phone (`User_model::find_by_phone`)
  returns only username + display name; self-transfers, unknown and
  inactive recipients are rejected before any money moves; idempotency key
  (per-user form token) prevents a double-send; the recipient gets an
  in-app `wallet.transfer_received` notification.
- UI: `/dashboard/wallet/transfer` (nav: Wallet → Send money), receipt at
  `/dashboard/wallet/transfer/receipt/<reference>`.

## Money-safety behaviour (all services)

Owned by `TransactionEngine` + `LedgerService`, identical for every VTU
service: record first → idempotency check → wallet debit under
`SELECT … FOR UPDATE` → single-attempt provider call → settle by the
provider's **actual** result, never by HTTP 200 alone.

| Provider outcome | Panel result |
|---|---|
| 2xx + `status: success` (and PINs/card data where the service needs them) | `SUCCESSFUL`; token/PINs/units/`extra` persisted |
| 2xx `success` but PINs/card_ref missing | `PROCESSING` with `pins_pending`/`card_pending`; never closed as delivered |
| `status: failed/error`, or 4xx except 408/409 | `FAILED` → automatic full refund |
| Timeout, 5xx, 408/409, redirect, unreadable/unknown status | `PROCESSING`; charge kept; cron/admin/customer re-check via `GET /api/status`; refund only on a confirmed FAILED/reversed |

`/api/status` answers settle only the exact reference asked for. Admins
can re-check or refund any purchase (`/admin/vtu`, `vtu.manage` /
`vtu.refund`, audit-logged); disabling a catalogue row stops new purchases
without touching in-flight ones (catalogue `is_active`).

## Gaps found by this audit and closed in this pass

1. **Customer wallet transfer did not exist** (only the admin vendor-wallet
   tool). Implemented end to end — see row 14 above.
2. **The provider row's API URL was ignored** by `StandardVtuNgAdapter`
   (the documented base URL is inconsistent: `/api/v1` in the docs header,
   bare `/api` in every example). An allow-listed
   `standardvtu.com.ng` `/api`, `/api/v1` or `/api/v2` URL typed in
   Admin → Providers is now honoured; `retry_policy.standardvtu_ng.api_version`
   remains the override. Any other host/path is ignored for the documented
   example paths. Covered by `StandardVtuParityTest`.
3. **Customers could not re-check a settling purchase.** Receipts in
   `PENDING`/`PROCESSING` now carry a throttled "Check status now" action
   (`POST /dashboard/vtu/recheck/<reference>`) routed through the same
   provider-asked settlement the cron uses.
4. **History filters were narrower than the model.** Customer VTU history
   now takes a date range and a provider-reference search; the admin VTU
   queue now takes a date range and a customer filter (username/email/
   phone resolved to the account, with an honest "no such account" empty
   state instead of silently showing everyone).
5. **Totals were not always visible before confirming.** Exam PIN,
   recharge PIN and data PIN forms show a live `price × quantity` total;
   betting shows amount + surcharge total; virtual card shows funding +
   creation-fee total (SMM and bulk SMS already previewed theirs).
6. **Unified history** now routes `WALLET` rows to the transfer receipt
   instead of rendering them unlinked.

## Test evidence (offline, no live funds moved)

`tests/unit/StandardVtuNgAdapterTest.php`,
`StandardVtuServicesTest.php`, `StandardVtuParityTest.php` (new),
`WalletTransferTest.php` (new), `VtuTest.php`, `AdminVtuTest.php`,
`VtuCatalogueSyncTest.php`, `ForeignWalletTest.php` — all passing under
`php tools/devserver/php_run.mjs tools/phpunit_lite.php <Class>` (PHP-WASM)
and under real PHPUnit in CI.

Against the directive's test matrix: valid/invalid input per service,
provider rejection, timeout-as-PROCESSING, pending vs successful vs
failed vs reversed status mapping, wrong-reference status answers,
duplicate idempotency keys, insufficient balance, wallet debit amounts,
ledger balancing (incl. FX legs), history rows, cron reconciliation and
refund-on-failure are each asserted somewhere in the suites above.

Those suites were also run against the **real application over HTTP**
(dev server + dev database, seeded demo accounts, Mock provider): the
repo's `smoke` (24/24) and `journey` (38/38) checks pass; a customer
transfer moved ₦100 between two seeded wallets with paired ledger legs
and a SUCCESSFUL receipt; a ₦100 airtime purchase settled at ₦98 (face
less the seeded 2% discount) with a SUCCESSFUL receipt; every VTU form
rendered its live total once its catalogue rows were active; and the
admin queue's customer filter showed its "No account matches …" empty
state (a bug found by this exercise — the no-match sentinel `user_id -1`
is truthy in PHP, so the alert flag is now tracked from the lookup — and
fixed with a regression assertion in `StandardVtuParityTest`). No live
StandardVTU call was made: there is no production key in this
environment, and none belongs in one.

## Blockers that code cannot close — operator actions before go-live

These are **not** marked done; they need the live StandardVTU account.

1. **Live verification.** No secret key exists in this repo or sandbox, so
   no real transaction has been executed from here. With the production
   key in Admin → Providers (`STANDARDVTU_NG`), run one small real purchase
   per service and confirm the reply shapes the adapter parses (validation
   replies in particular are undocumented and parsed tolerantly).
2. **Confirm the deployed base URL/version** in the StandardVTU dashboard
   and set it in the provider form (or `api_version`); the documentation
   itself ships both `/api` and `/api/v1` spellings.
3. **Price and activate the extended catalogue.** Migration 066 /
   `Core_seeder::standardvtu_*` seed RECHARGE_PIN, DATA_PIN, BULK_SMS,
   SMM, BETTING and VIRTUAL_CARD rows **inactive** with starter prices.
   Those prices are placeholders, not vendor-confirmed costs — confirm
   against StandardVTU's pricing, set margins, then activate under
   Admin → Catalogue. (Data plans are the exception: they come from
   `GET /api/plans` via Sync services. There is no documented cable-TV
   plan-list endpoint, so seeded bouquet codes must likewise be confirmed
   against the vendor's dashboard before activation.)
4. **Discos beyond the five documented** (`ikeja, eko, abuja, ibadan,
   kano`) need vendor confirmation, then
   `retry_policy.standardvtu_ng.disco_ids`.
5. **Exam PIN has no documented `reference` parameter.** If the reply is
   lost, `/api/status` cannot be queried by our reference; those orders
   stay `PROCESSING` for manual collection from the vendor dashboard.
6. **Webhooks are "coming soon"** in the vendor documentation. No webhook
   endpoint is exposed for StandardVTU (the existing webhook handler is
   VTpass's, and treats pushes only as hints). Add one only when the
   vendor publishes a real, securable specification.
