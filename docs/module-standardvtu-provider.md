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
4. **Sync services** imports every service the vendor publishes, inactive and
   priced at cost: every plan group in `GET /plans` (data plans and, when the
   vendor publishes them, cable bouquets), plus one variable-amount row for
   each service that has no price list. An existing product with the same code
   is updated and paused if cost exceeds your price. See **Catalogue coverage**
   below.
5. Migration `066_standardvtu_services.php` seeds starter networks and
   products for the discos, `NABTEB`, `RECHARGE_PIN`, `DATA_PIN`, `BULK_SMS`,
   `SMM`, `BETTING` and `VIRTUAL_CARD` — all **inactive** (`is_active = 0`).
   The network list is generated from `StandardVtuNgTools::catalogue_networks()`,
   the same matrix the sync imports from, so the seed and the sync cannot
   disagree. Confirm vendor pricing and activate each row under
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

## Catalogue coverage

The sync imports what the vendor publishes, not what a list in this repo
happens to name. The earlier behaviour — ask only about `DATA` networks that
already had a row **and** were switched on — is why services went missing and
nobody was told: a plan group for a brand with no row here was never requested,
so it never appeared and never errored.

`StandardVtuNgAdapter::catalogue_networks()` now answers "what does this vendor
sell right now?" from the vendor's own documents:

| Source | What becomes a network |
|---|---|
| `GET /plans`, grouped by its `network` word | `DATA` (`MTN-DATA`, and an unknown word keeps its spelling: `smile` → `SMILE-DATA`), or `CABLE` (`DSTV`, `GOTV`, `STARTIMES`, `SHOWMAX`, …) for a known cable brand |
| `StandardVtuNgTools::catalogue_networks()` | One `variable` network per service with no price list: airtime, `MTN-RPIN`/`GLO-DPIN`-style PIN networks, `BULK-SMS`, `SVT-IG`-style SMM, `BET9JA`-style betting, `VCARD-USD`/`VCARD-NGN`, `WAEC`/`NECO`/`NABTEB` |
| The adapter's disco map | One `variable` `ELECTRICITY` network per disco it can address (`IKEDC`, `EKEDC`, `AEDC`, `IBEDC`, `KEDCO`, plus anything in `retry_policy.standardvtu_ng.disco_ids`) |

How the pieces fit:

- `variations()` reads **one unfiltered `GET /plans` call** and filters locally.
  The vendor's `?network=` filter only accepts `mtn`, `airtel`, `glo` and
  `9mobile`, so a filtered call can never reveal a plan group nobody knew
  about. The document is memoised per sync, so twenty networks cost one call.
- Plan names come from the vendor (`name`/`plan_name`) when present, so a
  bouquet imports as "DStv Padi" instead of being recomposed from data fields.
  Every plan family (SME, gifting, corporate) is imported: `POST /data` takes
  the `plan_code` back verbatim.
- A `CABLE` network is only declared for a known cable brand, because
  `POST /cable-tv` addresses a brand and bills a bouquet: a data plan sent
  there could bill the wrong thing, while a bouquet sent to `/data` is simply
  refused. Name a new brand (or exam body) in
  `retry_policy.standardvtu_ng.cable_networks` / `exam_networks` and the sync
  classifies its plans without a code change.
- Services with no price list are created as **one inactive, unpriced
  variable-amount row** (`Vtu_product_model::ensure_variable()`), with the
  documented bounds where the service has one (airtime ₦50–₦50,000,
  electricity ₦500–₦100,000, betting ₦100–₦100,000, cards ₦2,000–₦200,000).
  An existing row is never touched.
- Nothing imported is ever sellable by itself: products arrive
  `is_active = 0`, and a network an operator switched off is reported in the
  sync log rather than re-enabled behind their back. **Admin → Catalogue →
  Networks** switches a whole network on or off.
- A disco with no vendor name is not invented: paying the wrong disco is worse
  than a clear error, so the adapter fails with "add it to
  `retry_policy.standardvtu_ng.disco_ids`" instead of guessing.

## "Invalid API secret key" on Test connection

Two things cause this message with a key that is actually correct, and both are
now handled instead of blamed on the operator:

1. **The paste.** The vendor dashboard shows the header
   (`Authorization: Token eyJ…`), the docs show `Bearer …`, and a copied line
   usually keeps a quote or a trailing newline. `provider_api_key()` reduces a
   pasted secret to the secret — it drops `Authorization:`/`Token`/`Bearer`/
   `api-key:`/`secret=` prefixes, surrounding quotes and angle brackets, and any
   wrapping whitespace (a real key contains none of these, so nothing is lost).
   Evidence lives in `ProviderCredentialProbeTest`.
2. **The API version.** StandardVTU documents `/api` in every example and
   `/api/v1` in its version switcher, and a key issued for one is refused by the
   other with exactly this sentence. When the probe sees an auth-style rejection
   (`401`/`403`, or a message about an invalid key/token/credential) it asks the
   other documented versions once — a read-only `GET /balance`, never a
   purchase — and, if one answers, **pins it** in
   `retry_policy.standardvtu_ng.api_version` so purchases use the same base.
   The flash message says which version worked.

If every version rejects the key, the message keeps the vendor's own words and
adds the endpoint plus the versions tried, e.g.:

> Credentials saved, but the connection test failed: Invalid API secret key.
> (endpoint https://standardvtu.com.ng/api; rejected on /api, /api/v1, /api/v2).
> Paste the secret key itself (not the public key, and not the whole
> "Authorization" line) and save again.

Then the key really is wrong: re-copy it from the StandardVTU dashboard (the
*secret* key, not the public one), or ask the vendor whether the account is on
`v1`/`v2` and set `retry_policy.standardvtu_ng.api_version` explicitly.

Note that a timeout or a 5xx is **not** retried across versions — that would
turn one failed probe into five calls to a vendor that is already unreachable.

The URL field is honoured for `standardvtu.com.ng` with or without `www.`, and
for `/api`, `/api/v1`, `/api/v2`: typing the address bar's
`https://www.standardvtu.com.ng/api/v1` pins v1 instead of silently falling
back to `/api`. Saving credentials stores the *bare* secret
(`ProviderKey::normalise()`), so a pasted header cannot become the stored key.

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
- Discos mapped by default: `IKEDC`, `EKEDC`, `AEDC`, `IBEDC`, `KEDCO` — the
  ones the vendor documentation names. Add others (such as `PHED`) via
  `retry_policy.standardvtu_ng.disco_ids`; the sync then reports them too.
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
