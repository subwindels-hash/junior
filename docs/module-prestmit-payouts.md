# Prestmit payouts: moving money out

Migration **047**. Two features share one service (`PrestmitPayoutService`) and
one table (`prestmit_payouts`):

| Kind | What it does | Who | Enable with |
| --- | --- | --- | --- |
| **TREASURY** | Moves the business's own Prestmit partner NAIRA balance (its gift-card margin) to a bank account **registered on the business's Prestmit profile**. | Staff with `providers.view` + `providers.manage` + `payouts.review` | `PRESTMIT_TREASURY_PAYOUTS_ENABLED=true` |
| **CUSTOMER** | Pays a gift-card sale's proceeds to the **bank account captured for that sale at quote time**, instead of crediting the site wallet. Trades that are not payable (below ₦1,000, no usable captured account) settle as `HELD` for staff resolution. | Settled automatically; staff with `giftcards.refund` + `payouts.review` send it (or release a hold) | `PRESTMIT_BANK_PAYOUTS_ENABLED=true` to *send* (needs the sell feature on too); quoting and settling never depend on the flag |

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
2. When quoting, there is **one settlement path: bank transfer**. There is no
   wallet option any more (the choice was removed with the bank-settlement
   slice; legacy `payout_method=WALLET` form posts are ignored and stored as
   `BANK`).
   - The seller's active verified account is **captured on the sale**
     (`giftcard_sales.payout_bank_account_id`) at quote time. The settlement
     pays exactly that account — it never silently substitutes a later one.
   - No account and no ₦1,000 estimate gate the quote itself: quoting never
     needs the bank flag.
3. When Prestmit completes the trade, settlement works exactly as before
   (margin, cap at the quote). One `prestmit_payouts` row is **always**
   created for the sale:
   - `DUE` when the captured account is still usable and the net is at least
     ₦1,000 → the sale becomes `BANK_PAYOUT`.
   - `HELD` otherwise, with the reason recorded in `last_error`
     (`account_missing`, `account_unusable`, `below_minimum`) → the sale
     becomes `HELD`. Held money is never wallet credit and never a payable
     `DUE` until staff resolve it.
   - The amount is the settled net **truncated to whole naira**. The kobo stays
     with the business.
   - Pre-047 installs (no `prestmit_payouts` table) refuse settlement with a
     clear "run migration 047" error and keep the sale `PENDING` — there is no
     wallet fallback.
4. Staff open **Admin → Gift cards → Customer sales → Bank payouts**.
   - For `HELD` rows: **Release hold** — the row names the reason, and staff
     release it to one verified account of that same customer (chosen on the
     form; the captured account is reused when it is still usable). The sale
     returns to `BANK_PAYOUT` and the seller is told it is queued. A release
     below ₦1,000 is refused: use **Mark paid manually** with the bank
     transfer reference instead, which ends both the payout (`MANUAL_PAID`)
     and the sale (`PAID`).
   - For `DUE` rows: check that the Prestmit-verified name matches the
     customer, type the PIN (and 2FA code), tick the confirmation box and
     press **Send via Prestmit**.
5. The `giftcard_sales` cron (every 2 minutes) also checks in-flight payouts
   against Prestmit's withdrawal history. It uses GET requests only and never re-sends.
6. When a payout reaches `PAID` (provider-confirmed) or `MANUAL_PAID`, the
   sale itself moves to the new **`PAID`** state — the trade ends there, never
   as a wallet credit.

## What the seller is told

Every ending of a sale is announced in the customer's notification inbox and
by email (customers can switch either off in Profile → Notifications):

| Event | When |
| --- | --- |
| `giftcard.sale_credited` | Legacy only: sales settled before the bank-settlement slice (kept so old notifications/emails still resolve) |
| `giftcard.sale_bank_queued` | A settled sale queues as `DUE`, or staff release a hold (masked account shown) |
| `giftcard.sale_held` | A settled sale is not payable yet (reason included) — held for staff resolution |
| `giftcard.sale_rejected` | Staff decline the card, or Prestmit rejects or refuses it |
| `giftcard.payout_paid` | Prestmit history shows the transfer COMPLETED, or staff mark it paid manually (the sale becomes `PAID`) |
| `giftcard.payout_returned` | Prestmit rejected the transfer (the money is back in the partner wallet) |

Messages are sent only after the state change is committed, never repeat on
a re-check, and never include the full account number. The email wording ships
in `MailService::builtin_templates()`, so an existing install sends these
emails without an upgrade. Staff can customise or disable any of them by
creating an `email_templates` row with the same key (a fresh install from
`database/marvysocials.sql` already has the rows).

The sell form is bank-only: it points the seller at their payout account and
states that settled trades transfer there (below ₦1,000 or without a saved
account they are held for staff resolution). With the bank flag off the form
says so plainly — sales still quote and settle, but they wait as held
payouts; nothing is ever credited to a wallet.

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
  install settle to a **held** bank payout (never wallet credit), and the page
  says so.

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
  - **Owed to customers**: bank payouts in DUE, SENDING, PROCESSING, RETURNED
    or HELD (held money is still owed and cannot be swept out).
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
DUE ──send──▶ SENDING ──accepted──▶ PROCESSING ──COMPLETED──▶ PAID (sale → PAID)
 ▲               │ refused (4xx)           └──REJECTED──▶ RETURNED (customer) / FAILED (treasury)
 └───────────────┘ customer only (treasury → FAILED)
HELD ──release hold (one named verified account)──▶ DUE
HELD / DUE / RETURNED ──▶ MANUAL_PAID (sale → PAID)      any open ──▶ MANUAL_PAID
```

| Status | Meaning | What staff can do |
| --- | --- | --- |
| HELD | Settled but not payable: below ₦1,000, no usable captured account (reason in `last_error`). | **Release hold** to one verified account of the same customer (never substituted) · Mark paid manually |
| DUE | Owed, not sent. | Send · Mark paid manually |
| SENDING | Request made; Prestmit's answer was **unclear** (timeout, 5xx, 409/429, no id). **May have been paid.** | Check status. After 15 minutes, and only if the Prestmit console shows **no** such payout, **Release**. This returns it to DUE with a new reference (treasury: FAILED). |
| PROCESSING | Prestmit accepted it (PENDING / PENDING_CONFIRM). | Check status |
| PAID | Prestmit COMPLETED it **with exactly our amount** and bank account. The sale itself is now `PAID`. | — |
| RETURNED | Prestmit rejected it, so the money is back in the partner wallet. | Queue again · Mark paid manually |
| FAILED | A treasury transfer that was refused or rejected. | Create a new transfer |
| MANUAL_PAID | Staff paid it outside Prestmit and recorded the reference. The sale itself is now `PAID`. | — |
| WALLET_CREDITED | **Historical only**: rows paid as wallet credit before the bank-settlement slice. No code path writes it any more. | — |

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
- **Captured account only.** A payout pays the bank account captured for its
  sale. If that account is gone or retired the payout is `HELD`; releasing the
  hold names a verified account of the **same customer** explicitly (audited
  `prestmit.payout.hold_released`) — never a silent substitution, and there is
  no wallet-credit path at all (`credit_wallet()` was removed).
- **One obligation per sale.** `giftcard_sales` and `prestmit_payouts` carry
  unique keys (`public_id`, `giftcard_sale_id`), the settlement compare-and-sets
  the sale out of `SUBMITTING/PENDING` inside one transaction, and a re-settle
  is a duplicate no-op — a sale can never be queued or paid twice.
- **The sale ends as `PAID` only when the money left** (provider-confirmed
  `PAID` or staff `MANUAL_PAID`), in the same transaction as the payout
  transition — never as a wallet credit.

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

- **Dashboard → Payout account** — the copy says every settled sale is queued
  as a bank transfer to this account, and the verified bank form appears (the
  bank list loads from the provider).
- **Dashboard → Gift cards → Sell** — the intro promises a transfer to your
  own bank account, with no wallet option anywhere on the form.
- Quote a sale and settle it — with a usable captured account and at least
  ₦1,000 it ends as `BANK_PAYOUT` with a `DUE` row under **Admin → Gift
  cards → Customer sales → Bank payouts**; without one it ends as `HELD`
  with the reason on the row. Never wallet-credited.

**Rollback:** set the flag back to `false`. Sales already queued stay in the
admin payout queue (send · mark paid manually); new quotes still capture the
account, and new sales settle as `DUE`/`HELD` — sending just stays disabled
until the flag is on again. Nothing already paid is touched, and no code path
ever falls back to wallet credit.

## Upgrading

- Command line: `php index.php migrate latest`.
- cPanel (no shell), from version 046: import
  `database/upgrade-047-prestmit-payouts.sql` in phpMyAdmin after a backup.
  It does nothing unless the database is at 046 or 047, and it is safe to re-run.
