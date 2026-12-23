# standardvtu.com.ng provider (`STANDARDVTU_NG`)

Built from the vendor's developer documentation
(https://standardvtu.com.ng/developer-api.php). Not the same as `STANDARD_VTU`,
the generic adapter.

## Setup

1. Admin > Providers: add type `STANDARDVTU_NG`, API URL
   `https://standardvtu.com.ng/api` (or `https://standardvtu.com.ng/api/v1`),
   and your secret key. An allow-listed `standardvtu.com.ng` path (`/api`,
   `/api/v1`, `/api/v2`) in that field is honoured; any other host or version
   is ignored in favour of the documented example paths (`/api`).
2. Optionally set `{"standardvtu_ng": {"api_version": "v1"}}` (or `"v2"`) in
   `retry_policy` to target `https://standardvtu.com.ng/api/v1` or `/v2`; when
   set it overrides the API URL field. When neither is set, requests use
   `https://standardvtu.com.ng/api`. Any other value is ignored. Confirm the
   deployed version in the StandardVTU dashboard — the documentation ships
   both spellings (see docs/standardvtu-parity-audit-2026-12-23.md).
3. **Test connection** reads your wallet balance (`GET /balance`).
4. **Sync services** imports data plans (`GET /plans`), inactive and priced at
   cost. An existing product with the same code is updated and paused if cost
   exceeds your price.
5. Migration `066_standardvtu_services.php` seeds starter networks and
   products for `IBEDC`, `KEDCO`, `NABTEB`, `RECHARGE_PIN`, `DATA_PIN`,
   `BULK_SMS`, `SMM`, `BETTING`, and `VIRTUAL_CARD` — all **inactive**
   (`is_active = 0`). Confirm vendor pricing and activate each row under
   **Admin > Catalogue** before customers can purchase it.

Products with no assigned provider go to the first active VTU provider that
implements the required capability method.

## Endpoints used

Auth: `Authorization: Token <key>`.

- Read/validate: `GET /balance`, `GET /profile`, `GET /plans`, `GET /status`,
  `GET /transactions` (supports `status`, `service`, `page`, `limit` up to 100),
  `GET /cable-tv/validate`, `GET /electricity/validate`.
- Customer purchases: `POST /airtime`, `POST /data`, `POST /cable-tv`,
  `POST /electricity`, `POST /exam-pin`, `POST /recharge-pin`, `POST /data-pin`,
  `POST /bulk-sms`, `POST /smm`, `POST /betting`, `POST /virtual-card`.
- Super-admin only: `POST /transfer` (never exposed to customers because it
  transfers funds out of the operator's StandardVTU vendor wallet).
- Customers also get a **native platform wallet transfer** — money between
  two panel wallets, not a vendor call: `/dashboard/wallet/transfer`
  (Wallet → Send money), via `WalletTransferService` +
  `LedgerService::transfer()` (one atomic paired ledger movement, recorded
  as a `WALLET`/`TRANSFER` service transaction with its own receipt). The
  recipient is found by username, email or phone; see the parity audit.

Webhooks are marked "coming soon" by StandardVTU; no unsigned placeholder
endpoint is exposed.

## Customer-facing pricing rules

| Service type | Customer route | Pricing rule |
|---|---|---|
| `RECHARGE_PIN` | `/dashboard/vtu/recharge-pin` | Fixed `price × quantity` (qty 1–20; face values 50/100/200/300/500/1000) |
| `DATA_PIN` | `/dashboard/vtu/data-pin` | Fixed `price × quantity` (qty 1–20; optional `business_name`) |
| `BULK_SMS` | `/dashboard/vtu/bulk-sms` | `price` per SMS page × unique recipients (1–500) × pages (GSM-7 160/153, Unicode 70/67) |
| `SMM` | `/dashboard/vtu/smm` | `price` per 1,000 units × `(quantity / 1000)` (qty 10–100,000) |
| `BETTING` | `/dashboard/vtu/betting` | `amount + price` surcharge (₦100–₦100,000) |
| `VIRTUAL_CARD` | `/dashboard/vtu/virtual-card` | `initial_funding + price` creation fee (₦2,000–₦200,000; `virtual` USD / `naira` NGN) |

`cable.php` and `electricity.php` include a **Verify** button wired to
`/dashboard/vtu/verify`; `education.php` accepts an optional recipient `phone`.

## Outcomes and money safety

| Vendor reply to a purchase | Result |
|---|---|
| 2xx, `status: success` (with PINs/card metadata when required) | `SUCCESSFUL`; token/PINs/units/`extra` metadata and cost saved |
| 2xx, `status: success` missing `pins` on PIN orders or `card_ref`/`masked_pan` on virtual cards | `PROCESSING` (`pins_pending` / `card_pending`); not closed until collected/re-checked |
| `status: failed/error`, or 4xx except 408/409 | `FAILED`; customer refunded |
| timeout, 5xx, 408, 409, redirect, unreadable or unknown status | `PROCESSING`; not refunded |

Both `CronWorkers::vtu_status()` and manual `POST /admin/vtu/:id/recheck`
preserve and merge `detail['extra']`, clear `pins_pending` / `card_pending` when
data arrives, and refuse to mark a `pins_pending` order `SUCCESSFUL` without
PINs. Customers can also ask for a fresh status from their own receipt
(`POST /dashboard/vtu/recheck/:id`, throttled): the provider is asked through
its status endpoint and settled through the same engine transition, never on
the customer's word.

## Limits and assumptions

- Exam PINs: `WAEC`, `NECO`, `NABTEB`, up to `MAX_PINS = 10` per order; full
  PIN/serial lists are saved in `vtu_transactions.extra.pins` while the legacy
  `token` column is capped at 128 characters.
- `exam-pin` omits `reference` in StandardVTU's request docs, so a lost reply
  requires manual verification in StandardVTU's dashboard.
- Discos mapped by default: `IKEDC`, `EKEDC`, `AEDC`, `IBEDC`, `KEDCO`. Add
  others (such as `PHED`) via `retry_policy.standardvtu_ng.disco_ids`.
- Smartcard/meter validation and error payloads vary by vendor account; confirm
  against live credentials before enabling customer traffic.

## Admin tools page

`/admin/standardvtu` (linked in the sidebar for `SUPER_ADMIN` only and from the
provider detail page) provides vendor balance, full profile details, filtered
and paginated vendor transactions (`status`, `service`, `page`, `limit`),
reference status lookup, and direct vendor-wallet ordering including
`POST /transfer`. Every order requires `SUPER_ADMIN`, `providers.manage`, CSRF,
a single-use session token, a confirmation checkbox, and before/after audit log
entries.

The customer-facing queue is `/admin/vtu` (`vtu.view` to read, `vtu.manage` to
re-check, `vtu.refund` to refund): filter by service type, status, transaction
or provider reference, customer (username/email/phone) and date range; counts
per status head the page. Native wallet transfers are visible there through
the cross-domain admin feed and in Admin → Wallets (both ledger legs), and
customer wallet transfers appear in each customer's Transactions list.
