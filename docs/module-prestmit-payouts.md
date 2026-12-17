# Prestmit payouts: moving money out

Migration **047**. Two features share one service (`PrestmitPayoutService`) and
one table (`prestmit_payouts`):

| Kind | What it does | Who | Enable with |
| --- | --- | --- | --- |
| **TREASURY** | Moves the business's own Prestmit partner NAIRA balance (its gift-card margin) to a bank account **registered on the business's Prestmit profile**. | Staff with `providers.view` + `providers.manage` + `payouts.review` | `PRESTMIT_TREASURY_PAYOUTS_ENABLED=true` |
| **CUSTOMER** | Pays a gift-card sale's proceeds to the **seller's own verified bank account**, instead of crediting the site wallet. | Seller chooses it on the sell form; staff with `giftcards.refund` + `payouts.review` send it | `PRESTMIT_BANK_PAYOUTS_ENABLED=true` (needs the sell feature on too) |

Both flags are **off by default**. Turn them on only after sandbox acceptance
(see *Before going live*).

## The Prestmit PIN is typed every time

Every payout is a `POST /wallet/fiat/create-withdrawal` that needs the
Prestmit account PIN (`currentAccountPIN`) and a 2FA code (`000000` when 2FA is off).
Staff type both **for every send**. They are passed straight to the single
request and then discarded. They are never stored, logged, audited or shown,
and the PIN saved in the provider credentials is **never** used for payouts.

## Why the deposit wallet is still not withdrawable

The site wallet stays spend-only, as before (migration 018 removed
deposit-wallet withdrawals). A customer bank payout is only for **gift-card
sale proceeds**. The money is already in the partner wallet, and a BANK sale
pays it from there *instead of* crediting the site wallet. No wallet balance is
ever debited to fund a bank transfer, and wallet credit cannot be cashed out.

## Customer flow

1. On **Dashboard → Gift cards → Sell**, the seller saves a payout account:
   they pick a bank from Prestmit's Nigerian bank list and enter a 10-digit NUBAN.
   - The account is registered on the partner profile
     (`POST /bank-accounts/naira/create`), and Prestmit resolves the holder name.
   - The full number is stored encrypted, alongside a keyed fingerprint.
     Only the bank name, last four digits and verified name are shown.
   - Limits: one active account per customer and three changes per day.
     The same real account cannot be linked to two customers.
   - Without this module the customer can still save an account: see
     *Saving an account without the payout partner* below.
   - The same page is reachable any time from **Dashboard → Payout account**
     (`/dashboard/payout-account`), so a customer can replace a closed or
     renamed account without starting a gift-card sale or a withdrawal. It is
     one account for both rails: gift-card trade proceeds and referral/earnings
     withdrawals read the same active row. Changing it there changes it for
     both, and the page never writes the row itself — it calls
     `PrestmitPayoutService::save_account()`, so verification, the fingerprint
     check, the daily ceiling and the audit entry are the same code path as the
     sell form.
2. When quoting, the seller picks **NGN wallet credit** or **Bank transfer**.
   - Bank transfer needs a verified account and an estimated payout of at least ₦1,000.
   - The choice is frozen on the sale (`giftcard_sales.payout_method`).
3. When Prestmit completes the trade, settlement works exactly as before
   (margin, cap at the quote). A BANK sale then becomes `BANK_PAYOUT` and a
   `prestmit_payouts` row is queued as `DUE`. The wallet is not credited.
   - The amount is the settled net **truncated to whole naira**. The kobo stays
     with the business.
   - Fallback: if the final net is under ₦1,000, or the seller no longer has a
     verified account, the sale is credited to the wallet as before.
4. Staff open **Admin → Gift cards → Customer sales → Bank payouts**.
   - Check that the Prestmit-verified name matches the customer.
   - Type the PIN (and 2FA code), tick the confirmation box and press **Send via Prestmit**.
5. The `giftcard_sales` cron (every 2 minutes) also checks in-flight payouts
   against Prestmit's withdrawal history. It uses GET requests only and never re-sends.

## What the seller is told

Every ending of a sale is announced in the customer's notification inbox and
by email (customers can switch either off in Profile → Notifications):

| Event | When |
| --- | --- |
| `giftcard.sale_credited` | A WALLET sale settles, or staff pay a bank payout as wallet credit instead |
| `giftcard.sale_bank_queued` | A BANK sale settles and its transfer is queued (masked account shown) |
| `giftcard.sale_rejected` | Staff decline the card, or Prestmit rejects or refuses it |
| `giftcard.payout_paid` | Prestmit history shows the transfer COMPLETED, or staff mark it paid manually |
| `giftcard.payout_returned` | Prestmit rejected the transfer (the money is back in the partner wallet) |

Messages are sent only after the state change is committed, never repeat on
a re-check, and never include the full account number. The email wording ships
in `MailService::builtin_templates()`, so an existing install sends these
emails without an upgrade. Staff can customise or disable any of them by
creating an `email_templates` row with the same key (a fresh install from
`database/marvysocials.sql` already has the rows).

The sell form lets the seller choose wallet credit or, when bank payouts are
switched on, a transfer to their bank, and defaults to **Bank transfer** once
the seller has a verified payout account.

## Referral earnings use the same verified account

Cash payouts of referral earnings (**Dashboard → Earnings → Withdraw**, when
`earnings_payouts_enabled` is on) are still paid by staff by hand, but no
longer to a typed "bank and account number" box:

- When bank payouts are available (this module is on), the customer must add
  and verify a payout account first. They can do it on the Earnings page, on
  the gift-card sell page, or on **Dashboard → Payout account**; all three
  write the same account, and it is the account used for gift-card payouts.
  The request records that account, with the bank-confirmed name, for staff to
  pay.
- Without this module, the customer must enter a bank name, a valid 10-digit
  NUBAN and the account name. The request is labelled *not verified*, so staff
  confirm the name with the bank before paying.
- The JSON API's single `destination` string (e.g. `GTBank 0123456789`) is
  still accepted, but it is split and checked in the same way.

## Saving an account without the payout partner

An install can take deposits through one gateway and still have no payout rail
(Fundsvera, for example, documents no disbursement endpoint). Before migration
052 the dashboard's Payout account page was a dead end on those installs: it
correctly said bank payouts were off, and there was no way to save an account.

Migration 052 adds five nullable columns to `users` —
`payout_bank_name`, `payout_account_last4`, `payout_account_encrypted`,
`payout_account_name`, `payout_details_updated_at` — so the customer can type
their own bank, 10-digit NUBAN and holder name. These are **typed, unverified
details**, and the code says so:

- The number is encrypted at rest; only the bank name, last four digits and the
  typed holder name are rendered.
- `PayoutService::save_bank_details()` validates the same shapes the withdrawal
  path enforces (bank 2–80 chars, `/^[0-9]{10}$/` NUBAN, holder 3–120 chars with
  a letter) and audits `payout.bank_details.saved`.
- `PayoutService::bank_destination()` uses the saved account when a withdrawal
  form posts no bank fields, and stamps the request *not verified*, so staff
  confirm the holder name with the bank before paying. A verified account still
  wins when one exists.
- The Earnings page shows the saved account instead of three empty fields, with
  a link to change it.
- No automatic transfer becomes possible: the verified rail keeps its own table,
  its own checks and its own availability flags. Gift-card trades on a rail-less
  install still pay as wallet credit, and the page says so.

Run the upgrade after deploying:

```
php index.php migrate latest
# or, for a hand-run cPanel import: database/upgrade-052-user-payout-bank-details.sql
```

The page detects the missing columns (`db->field_exists`) and explains that the
upgrade is pending instead of throwing.

## Treasury flow

**Admin → Providers → (Prestmit provider) → Treasury transfers**
(`/admin/providers/{id}/payouts`):

- The page shows three figures:
  - **Partner balance**: Prestmit's reported NAIRA balance.
  - **Owed to customers**: bank payouts in DUE, SENDING, PROCESSING or RETURNED.
  - **Available to transfer**: the balance minus what is owed.
- A transfer may not exceed *Available*. Money still owed to customers can't be
  swept out. Transfers are serialised per provider with a database lock and limited
  to five per staff member per hour.
- Destinations are the ACTIVE accounts on the Prestmit profile. Add or remove
  them in the Prestmit dashboard.
- No local wallet, ledger or earnings row changes.

The existing **View treasury (read only)** page is unchanged.

## States

```
DUE ──send──▶ SENDING ──accepted──▶ PROCESSING ──COMPLETED──▶ PAID
 ▲               │ refused (4xx)           └──REJECTED──▶ RETURNED (customer) / FAILED (treasury)
 └───────────────┘ customer only (treasury → FAILED)
DUE / RETURNED ──▶ WALLET_CREDITED (customer only)      any open ──▶ MANUAL_PAID
```

| Status | Meaning | What staff can do |
| --- | --- | --- |
| DUE | Owed, not sent. | Send · Pay as wallet credit · Mark paid manually |
| SENDING | Request made; Prestmit's answer was **unclear** (timeout, 5xx, 409/429, no id). **May have been paid.** | Check status. After 15 minutes, and only if the Prestmit console shows **no** such payout, **Release**. This returns it to DUE with a new reference (treasury: FAILED). |
| PROCESSING | Prestmit accepted it (PENDING / PENDING_CONFIRM). | Check status |
| PAID | Prestmit COMPLETED it **with exactly our amount** and bank account. | — |
| RETURNED | Prestmit rejected it, so the money is back in the partner wallet. | Queue again · Pay as wallet credit · Mark paid manually |
| FAILED | A treasury transfer that was refused or rejected. | Create a new transfer |
| MANUAL_PAID | Staff paid it outside Prestmit and recorded the reference. | — |
| WALLET_CREDITED | The customer was paid as site wallet credit instead (idempotent ledger credit). | — |

## Safety rules (tested in `tests/unit/PrestmitPayoutTest.php`)

- **One send per claim.**
  - DUE → SENDING is an audited compare-and-set, committed **before** the single HTTP request.
  - Double clicks and two staff members cannot both send.
  - Requests are never retried. A failed audit means nothing is sent.
- **Unique reference per attempt.** Each attempt carries
  `uniqueIdentifier = <payout public id>-<attempt>`, and reconciliation looks it up.
  Several history rows with the same reference are treated as ambiguous and never guessed between.
- **Strict PAID check.** A history row is PAID only when its amount equals ours
  and its bank account id matches. Anything else is flagged for manual resolution.
- **Refusals.** A definitive 4xx (wrong PIN or 2FA, validation, insufficient balance)
  returns a customer payout to DUE. Provider error text is never shown, because
  it may echo the PIN.
- **Wallet-credit fallback.** It is only possible from DUE or RETURNED, where no
  money can be in flight. It uses the sale's original idempotency key, so a sale
  can never be paid both ways.

## Before going live (sandbox acceptance)

The Prestmit documentation disagrees with itself. Confirm these in sandbox with
a small amount before enabling either flag:

1. **Units.** The API reference documents `amount` as an integer in naira
   (minimum 1000, example 2700, history shows `"2000.00"`); this module sends
   whole naira. A guide page says "minor units". If that page were right, payouts
   would send 100× *less*, never more. Also confirm `nairaBalance` is in naira:
   the "available to transfer" guard relies on it.
2. **Fees.** Prestmit may deduct a transfer fee. Confirm whether the history
   amount is the gross we sent (required for PAID) or the net.
3. **`partnersApiIdentifier` in withdrawal history.** If history doesn't echo
   our `uniqueIdentifier`, an uncertain send can only be matched by staff in the
   Prestmit console. It then stays SENDING until released or marked paid.
4. **Base URLs.** The adapter uses `https://dev-api.prestmit.io/partners/v1`
   (sandbox) and `https://api.prestmit.io/partners/v1` (live). Prestmit's current
   OpenAPI spec lists `https://dev-2025.prestmit.io/api/partners/v1` and
   `https://prestmit.com/api/partners/v1`. Confirm which your partner account uses
   before enabling anything; this module does not change them.

## Enabling on an existing installation

The customer bank rail ships **off**. Turning it on is a configuration change,
not a code deploy — PHP reads `.env` on every request.

**Prerequisites (all must be true):**

1. **Schema at migration 047 or later.** Open `/deploy-verify.php` and confirm
   every schema check passes, or run `SELECT version FROM migrations` — it must
   be ≥ 47. This provides `payout_bank_accounts`, `prestmit_payouts` and
   `giftcard_sales.payout_method`; without them `customer_enabled()` stays
   false no matter what the flags say.
2. **The sell feature is configured:** `PRESTMIT_SELL_ENABLED=true` and
   `PRESTMIT_SELL_PROVIDER_ID` points at an `ACTIVE` `PRESTMIT`/NGN provider
   row (Admin → Providers).
3. **Sandbox acceptance is done** for the payout API (see *Before going live*
   above) — units, fees and `uniqueIdentifier` history echo.

**Switch it on** — in `.env` on every application node:

```
PRESTMIT_BANK_PAYOUTS_ENABLED=true
```

No upload or cron restart is needed; the next page load picks it up.

**Verify:**

- **Dashboard → Payout account** — the copy switches to “when you choose bank
  transfer for a sale, the proceeds are queued to this account”, and the
  verified bank form appears (the bank list loads from the provider).
- **Dashboard → Gift cards → Sell** — the intro says “…or a transfer to your
  own bank account” and the quote form offers **Bank transfer (cash)**, which
  becomes the default once a verified account is saved.
- Quote a sale with **Bank transfer** and settle it — the sale ends as
  `BANK_PAYOUT` (never wallet-credited) with a `DUE` row under
  **Admin → Gift cards → Customer sales → Bank payouts**.

**Rollback:** set the flag back to `false`. Sales already queued stay in the
admin payout queue (send · pay as wallet credit · mark paid manually); new
sales settle as wallet credit again. Nothing already credited is touched.

## Upgrading

- Command line: `php index.php migrate latest`.
- cPanel (no shell), from version 046: import
  `database/upgrade-047-prestmit-payouts.sql` in phpMyAdmin after a backup.
  It does nothing unless the database is at 046 or 047, and it is safe to re-run.
