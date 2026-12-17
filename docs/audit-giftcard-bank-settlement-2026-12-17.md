# Audit — Gift-card bank settlement & admin bank-account verification

**Required first deliverable (Phase 0). No financial code has been modified.**

| | |
| --- | --- |
| Repository | `github.com/subwindels-hash/junior` |
| Branch / commit | `arena/dcf821bd-junior` @ `05027aa` (current `main`) |
| Date | 2026-12-17 |
| Constraint honoured | `PRESTMIT_SELL_ENABLED`, `PRESTMIT_BANK_PAYOUTS_ENABLED`, `PRESTMIT_TREASURY_PAYOUTS_ENABLED` all default **false**; nothing enabled, no provider added, no external call made |

---

## 1. Existing implementation discovered

The marketplace already contains a **near-complete bank-payout rail for gift-card proceeds**, built in migration 047, plus a second, weaker "typed" bank-details store from migration 052. What the screenshot shows is the *intersection* of both: the typed account (badge "Saved — not bank-verified") and the copy "Gift-card trades — paid as NGN wallet credit; bank transfers are switched off" (`PRESTMIT_BANK_PAYOUTS_ENABLED=false`).

**Gift-card sell lifecycle (all in `application/libraries/GiftcardSellService.php`):**

| Stage | Function | Behaviour |
| --- | --- | --- |
| Quote | `quote()` L29–96 | Chooses `payout_method` = `WALLET` (default) or `BANK`; BANK refused unless `PrestmitPayoutService::customer_enabled()` + a saved verified account; choice frozen on `giftcard_sales.payout_method` (migration 047 columns) |
| Submit | `submit()` / `submit_images()` | Code/images encrypted, fingerprint dedupe, → `REVIEW` |
| Dispatch | `dispatch()` | `REVIEW → SUBMITTING` committed **before** the single provider POST; never re-sent |
| Settlement | `reconcile()` L226–296 | Row-locked transaction on provider `COMPLETED` → net = amount × margin (capped at quote). **Then branches:** `payout_method=BANK` → `PrestmitPayoutService::queue_for_sale()` → status `BANK_PAYOUT` + `prestmit_payouts` row `DUE`, **no wallet money**; otherwise (WALLET method, **or BANK that fell back**) → `ledgerservice->credit(..., 'GIFTCARD_SALE', ...)` → status `CREDITED` |
| Cron | `CronWorkers::giftcard_sales()` L387 | `settle_open()` (sale reconciliation) + `reconcile_open()` (payout status lookup, GET-only, never re-sends) |
| Admin | `admin/Giftcard_sales.php` (reconcile), `admin/Giftcard_payouts.php` (send / wallet / requeue / release / manual) | staff PIN+2FA typed per send, never stored |

**Wallet-credit fallback triggers (today):** BANK sale where `queue_for_sale()` returns `queued=false` when (a) net < ₦1,000 whole naira, (b) no usable `VERIFIED` account at settlement time, (c) provider mismatch. Plus the seller's explicit WALLET choice, and the staff "Pay as wallet credit" action on a `DUE`/`RETURNED` payout.

**Status model (`giftcard_sales.status`):** `QUOTED → REVIEW → SUBMITTING → PENDING → CREDITED | BANK_PAYOUT | REJECTED`.
**Payout state machine (`prestmit_payouts.status`):** `DUE → SENDING → PROCESSING → PAID`, `→ RETURNED` (provider refused), `→ MANUAL_PAID`, `→ WALLET_CREDITED`, `→ FAILED` (treasury only).

---

## 2. Exact files and functions responsible for wallet settlement

| # | Location | What it does |
| --- | --- | --- |
| 1 | `application/libraries/GiftcardSellService.php` :: `reconcile()` **L266–280** | **The settlement credit.** BANK-queued sales skip it (L261–265); every other completed trade runs `ledgerservice->credit($wallet, $net, 'GIFTCARD_SALE', 'GiftcardSale', id, 'giftcard-sale:{public_id}')` → `CREDITED`. Idempotent by ledger key + `FOR UPDATE` wallet/sale locks. |
| 2 | `application/libraries/PrestmitPayoutService.php` :: `credit_wallet()` **L428–466** | Staff action converting a `DUE`/`RETURNED` customer payout into wallet credit (`WALLET_CREDITED`). Routed from `admin/Giftcard_payouts.php::wallet()` **L45**; button in `application/views/admin/giftcards/payouts.php` **L57–58**. |
| 3 | `application/libraries/PrestmitPayoutService.php` :: `queue_for_sale()` **L153–180** | The bank obligation writer (to be *extended*, not replaced). Contains the two fallbacks the instruction forbids: `whole_naira()` gate (L155) and "customer replaced their account after quoting: pay the current one" (L164–167 — conflicts with rule "use the verified account details captured for that payout"). |
| 4 | `application/controllers/dashboard/Giftcards.php` + `application/views/dashboard/giftcards/sell.php` **L37–39, 58, 62–63, 126** | WALLET/BANK radio (BANK disabled without a saved account), copy promising wallet credit. |
| 5 | `application/views/dashboard/account/payout.php` **L70** (badge), **L104** ("paid as NGN wallet credit… bank transfers are switched off"), `dashboard/earnings/index.php` **L135**, `dashboard/referrals/index.php` **L125** ("not bank-verified" badges). | The screenshot's exact copy. |
| 6 | `application/config/marvy.php` **L69–76** | `PRESTMIT_*` flags, all default `false`. |
| 7 | *(Not gift-card — must stay untouched)* `application/libraries/PayoutService.php` :: `settle_as_wallet_credit()` **L354** | Converts an **earnings/affiliate** withdrawal to wallet credit. Different money source (`earnings`), separate workflow — per instruction, affiliate commissions keep this. |

**Ledger entries created:** `wallet_transactions` / ledger with `source='GIFTCARD_SALE'`, reference `giftcard-sale:{public_id}` (idempotent). No `wallets` row is ever debited to fund anything (deposit wallet stays spend-only, migration 018 discipline, guarded by `EarningsPayoutIsolationTest`).

---

## 3. Existing bank-account and payout architecture

**Two separate bank stores today:**

| Store | Migration | Who writes | Verification today | Statuses |
| --- | --- | --- | --- | --- |
| `payout_bank_accounts` (encrypted NUBAN, HMAC fingerprint, `provider_bank_account_id`) | 047 | `PrestmitPayoutService::save_account()` — registers with Prestmit, **provider resolves holder name → row created `VERIFIED` immediately** | Provider-side name resolution, **no admin step** | `VERIFIED`, `RETIRED` (`retire_others()` on change; ≤3 changes/day; one real account cannot serve two customers — mule guard) |
| `users.payout_bank_name / payout_account_last4 / payout_account_encrypted / payout_account_name / payout_details_updated_at` | 052 | `PayoutService::save_bank_details()` (self-saved, typed) | **None** — static "not bank-verified" badge; staff confirm holder name with the bank by hand before paying | *(no status column)* |

**Payout engines:**

- **`PrestmitPayoutService`** (table `prestmit_payouts`): CUSTOMER (gift-card proceeds) + TREASURY (business's own partner balance). Safety already strong: `giftcard_sale_id UNIQUE` (one obligation per trade — **duplicate-settlement protection exists**), `request_key UNIQUE`, `DUE→SENDING` compare-and-set committed before the single HTTP call, ambiguous sends never retried (staff `release()` after console check), PAID only when provider history shows matching amount + account, `owed_total` blocks treasury from spending customer money, every transition audited (`prestmit.payout.*`) and notified (`giftcard.payout_paid/returned`, `giftcard.sale_bank_queued`…).
- **`PayoutService`** (table `payout_requests`): affiliate/earnings withdrawals — `REQUESTED → APPROVED → PAID / REJECTED`, idempotency key per user+amount+minute, earnings locked on request, destination string **frozen on the request row**, `approve/reject/mark_paid` audited + notified. `bank_destination()` prefers a verified-rail account, else the typed saved details with an explicit "not verified — confirm with the bank" note, else the typed form.
- **Affiliate commissions** (`AffiliateService`): `referral_commissions → Earning_model (LOCKED → PAID)` — a fully independent category; never mixes with `GIFTCARD_SALE` sources. **Already satisfies "separate accounting categories".**

**Permissions present:** `payouts.review`, `earnings.manage`, `giftcards.view/manage/refund/reveal`, `users.view/edit/impersonate`, `affiliates.manage`. **No bank-verification permission exists.**

**Notifications:** `giftcard.sale_credited / sale_bank_queued / sale_rejected / payout_paid / payout_returned` (inbox + email templates where seeded). **No events for account-verification changes.**

**Docs:** `docs/module-prestmit-payouts.md`, `docs/module-prestmit-sell.md` describe the state machine and the ₦1,000/whole-naira rules.

**Tests already covering this area:** `PrestmitPayoutTest` (30+ cases: queue-instead-of-wallet, fallback-to-wallet, send/reconcile/release/manual, one-account-two-customers, referral bank payout, pre-047 compat), `GiftcardSellTest`, `PayoutAccountDashboardTest`, `EarningsPayoutIsolationTest`, `PrestmitAdapterTest`, `PrestmitTreasuryTest`.

---

## 4. Missing admin verification capabilities

| Requirement | Today |
| --- | --- |
| Admin views user's bank name / masked number / holder name | **No.** `admin/Users::detail` shows payout *request history* only; saved bank details are nowhere in admin. (Staff see `verified_name` + `bank_label` only inside the gift-card payout queue, `admin/giftcards/payouts.php` L29.) |
| PENDING / VERIFIED / REJECTED / REQUIRES_REVIEW / REVOKED statuses | **None of these exist.** 047 store = `VERIFIED` granted *by the provider at save time* (self-service, actor = the user); 052 store has no status at all. |
| Verify / reject-with-reason / request-correction / revoke admin actions | **Do not exist.** |
| Verification history (who/when) | Only raw `audit_log` rows for saves (`payout.bank_account.verified` — misleadingly named: it records the *user's* save, provider-resolved) and payout decisions. No dedicated history. |
| Permission-controlled verification | No permission, no endpoints. |
| Self-verification prohibition | Today the user *effectively self-verifies* via the provider rail (row → `VERIFIED` instantly). |
| Change invalidates verification | 047: old rows `RETIRED` (close), but no `REVOKED` semantics or history; 052: change just overwrites — nothing to invalidate. |
| Payout uses the details captured for that payout | **Divergence:** `queue_for_sale()` L164–167 deliberately pays the *replacement* account if the quoted one became unusable. 052 withdrawals freeze the destination string on the request ✓. |
| Masking | Full numbers encrypted at rest; views project `last4` only ✓ (`Payout_bank_account_model::PUBLIC_FIELDS`). `encrypted_number()` exists for hand-pay with a "never render without staff screen" warning. |

---

## 5. Proposed minimal changes (for approval — not yet implemented)

### Phase 1 — settlement always creates a bank obligation (no wallet credit)

1. `GiftcardSellService::reconcile()` — delete the wallet-credit branch for settled trades: **always** call `queue_for_sale()` (regardless of the historical `payout_method` column, which stays for audit). Sale → `BANK_PAYOUT`. Remove the `< ₦1,000` and "no usable account" `queued=false` fallbacks:
   - **Sub-₦1,000:** still create the `DUE` obligation (the row is the traceable IOU; `send_row()` already refuses sub-minimum sends, `mark_manual()` can settle any amount after a manual transfer). No money is lost, nothing is auto-paid.
   - **No usable account at settlement:** `bank_account_id` is already NULL-able → queue with a "destination missing" `last_error`; the seller adds/verifies an account, staff then sends. (Decision needed on placeholder `bank_label`/`provider_bank_account_id`, both NOT NULL — proposed: `''` + `last_error` text, send gated until an account is bound.)
2. **Rule 6 fix:** delete the replacement-account fallback in `queue_for_sale()` — pay exactly the account captured on the sale (`giftcard_sales.payout_bank_account_id`); if it is no longer payable → obligation stays `DUE` with `last_error`, staff review. (Instruction wins over the current convenience behaviour.)
3. Sale status honesty: introduce `giftcard_sales.status = PAID` reached **only** when its obligation hits `PAID`/`MANUAL_PAID` (transition written inside the payout's commit + `giftcard.payout_paid` notification). `CREDITED`/`WALLET_CREDITED` remain as historical states, never produced for new trades.
4. Remove the wallet-escape hatch: `admin/Giftcard_payouts::wallet()` + view button (keep `credit_wallet()` code path unreachable-or-deleted; `WALLET_CREDITED` rows stay queryable).
5. UI copy: sell form radio (BANK becomes the only choice), `account/payout.php` L104, the three "not bank-verified" badges → wording driven by the new verification status. **No flag is flipped** — `PRESTMIT_BANK_PAYOUTS_ENABLED` continues to gate only *sending* (staff PIN transfer); queueing is local DB state, fully testable with `MockGiftcardAdapter`.
6. Affiliate independence: no change — `PayoutService::settle_as_wallet_credit()` and `AffiliateService` stay as they are.

### Phase 2 — admin-controlled verification

- **Schema (migration 055, additive):** verification columns on **both** stores — `verification_status` (`PENDING|VERIFIED|REJECTED|REQUIRES_REVIEW|REVOKED`), `verification_reviewed_by_id`, `verification_reviewed_at`, `verification_reason`, plus a snapshot binding (`verification_fingerprint` = HMAC of bank_code+NUBAN+holder name as reviewed). New history table `payout_account_verifications` (append-only: account ref, old→new status, actor, reason, timestamp, request_id).
- **Rules enforced in services:** `save_*` → any material change (bank, number, holder name) resets status to `PENDING` and snapshots the new details; verify/reject/revoke actions require actor ≠ account owner (checked in code, not just UI); every action `require_perm('users.verify_bank')` (new permission in the `users` group) + `audit_log` + customer notification (new `NotificationService` events `bank_account.verified / rejected / review_required / revoked`).
- **Payout enforcement:** `queue_for_sale()`'s `usable_account()` additionally requires `VERIFIED` **bound to the snapshot actually reviewed**; `PrestmitPayoutService::send()` re-checks it at send time. Earnings `bank_destination()` prefers admin-verified details (staff-manual earnings payouts may still proceed to unverified accounts *with the existing explicit warning*, since they are not automated — confirm this reading).
- **Grandfathering:** existing 047 `VERIFIED` rows (provider-resolved) → proposed `VERIFIED` (they already passed name resolution) *or* `REQUIRES_REVIEW` — **decision needed**. Existing 052 typed details → `PENDING` (matches today's badge).

### Phase 3 — admin UI (inside existing user management)

- `admin/Users::detail` gains a "Payout account" card: bank, masked number, holder name, status badge, last change, verifying admin + date, history list, actions Verify / Reject (reason, required) / Request correction / Revoke — all POST + CSRF + permission, mirroring existing patterns (`guard()`, `audit()`, `done()`).
- Pending queue: small extension of the existing customers list (status filter + search), not a new admin app. Payout eligibility indicator (✓ can receive automated payouts) on the same card.
- Gift-card payout queue keeps showing the account + verification badge next to `verified_name`.

### Phase 4 — historical reconciliation (read-only)

Report query set (no writes, no wallet debits):

```sql
-- Trades already paid to wallet
SELECT s.public_id, s.created_at, s.credited_amount, s.currency, u.username
FROM giftcard_sales s JOIN users u ON u.id = s.user_id
WHERE s.status = 'CREDITED';
-- Staff conversions of bank obligations to wallet
SELECT p.public_id, p.amount, p.completed_at FROM prestmit_payouts p
WHERE p.status = 'WALLET_CREDITED';
-- The ledger lines behind both (source = GIFTCARD_SALE)
SELECT * FROM wallet_transactions WHERE source = 'GIFTCARD_SALE' ...;
```

Deliverable: a table of trade ref → original credit → current wallet balance → withdrawn → outstanding → *proposed* correction entries, for a separately approved reconciliation process. (Local dev DB carries no trade history; production export needed — see §8.)

### Phase 5 — tests (see §7)

---

## 6. Migration and historical transaction risks

- **Migration 055 must ship `database/upgrade-055-*.sql` + chain-doc entries** — now *enforced* by `CpanelDeploymentTest::testEveryMigrationSince046ShipsAVersionedUpgradeFile` (added after the production-500 incident). Forgetting it fails CI.
- Additive-only: new columns + one new table; no drops, no rewrites of `giftcard_sales`/`prestmit_payouts` rows. Status-enum additions (`giftcard_sales.PAID`) are string columns — old rows unaffected.
- Backfill risk: mapping existing statuses → verification statuses must be conservative (decide: grandfather vs review). `users` table is hot — the ALTER is one statement, guarded like migration 052 (`column_exists` loop).
- Historical `CREDITED` trades must remain untouched (immutable history rule). `WALLET_CREDITED` payouts stay as they are.
- Rollback: `down()` drops only the new columns/table; settlement behaviour revert is a code rollback (state machine rows already written remain valid either way).

---

## 7. Test plan

**Existing (must stay green):** full `phpunit` suite — `PrestmitPayoutTest`, `GiftcardSellTest`, `PayoutAccountDashboardTest`, `EarningsPayoutIsolationTest`, `PrestmitTreasuryTest`, `PrestmitAdapterTest`, `CpanelDeploymentTest`, plus `php_syntax`, `npm test`, `marketplace_*`/`commerce`/`admin` e2e checks.

**New (mapped to the required list):**

| # | Requirement | Test home |
| --- | --- | --- |
| 1 | Settled trade → bank obligation created | `GiftcardSellTest` (extend `testBankSaleQueues…`) |
| 2 | Settlement **never** credits wallet (all methods, incl. < ₦1,000 and missing-account) | `GiftcardSellTest` — invert `testBankSaleBelowMinimum…FallsBackToWalletCredit` |
| 3 | Affiliate commissions independent | existing `EarningsPayoutIsolationTest` + new cross-check (no `GIFTCARD_SALE` source in earnings) |
| 4/9 | Unverified / rejected accounts cannot receive payouts | `PrestmitPayoutTest` (`usable_account` + send-time re-check) |
| 5 | Verified accounts payable | `PrestmitPayoutTest` |
| 6 | Changed details invalidate verification (status → PENDING, snapshot mismatch) | new `BankAccountVerificationTest` |
| 7 | Duplicate settlement events → one obligation (`giftcard_sale_id UNIQUE` + re-entrant `reconcile()`) | `PrestmitPayoutTest` |
| 8 | Failed transfers recoverable (`RETURNED→requeue`, `SENDING→release`, `MANUAL_PAID`) | existing cases stay |
| 10 | Unauthorized admin cannot verify; self-verify refused | new `BankAccountVerificationTest` (permission + actor≠owner) |
| 11 | Verification actions audit-logged + history rows written | new `BankAccountVerificationTest` |
| 12 | Concurrent settlement cannot double-pay (locked re-entry) | `GiftcardSellTest` |

All with `MockGiftcardAdapter` — zero network, flags remain off.

---

## 8. Blockers and outstanding approvals

**Decisions needed before touching financial code:**

1. **Remove the WALLET choice entirely?** (Instruction says yes; confirm sellers lose "as wallet credit" as an explicit option — the sell form becomes bank-only.)
2. **Sub-₦1,000 and account-less obligations:** proposed = still queue a `DUE` IOU, staff resolve (manual transfer → `MANUAL_PAID`, or wait/accumulate). Alternative = new "held" sale state. Which?
3. **Rule 6 vs today's replacement-account fallback:** confirm the instruction wins (captured account only; never silently pay a later-submitted account).
4. **Sale status on confirmed transfer:** introduce `giftcard_sales.PAID` (proposed) or treat `BANK_PAYOUT` + payout row as final?
5. **Grandfather existing provider-`VERIFIED` accounts** as `VERIFIED`, or force `REQUIRES_REVIEW`?
6. **Verification scope:** both stores (047 + 052) as proposed, or typed-details only? (Gift-card obligations read the 047 store, so both is the safe reading.)
7. **New permission name:** `users.verify_bank` (proposed) — and which roles receive it.
8. **Earnings staff-manual payouts to unverified accounts:** keep allowed with the existing warning (they are not automated), or require `VERIFIED` too?

**Outstanding approvals / environment facts:**

- **Provider unselected, live trading unapproved** (given). Nothing in this plan flips a flag, adds a provider, or auto-sends: transfers remain staff-typed PIN+2FA, `PRESTMIT_*` flags stay `false`. Queueing obligations and admin verification are purely local.
- **Production database access needed for Phase 4** (the reconciliation report needs the live `giftcard_sales`/`wallet_transactions` history; the local dev database has no trades).
- Production screenshot confirms `PRESTMIT_BANK_PAYOUTS_ENABLED=false` there; the Phase 1 code is flag-independent for queueing, so no production config change is required for the fix itself.

**Stop point:** awaiting implementation approval on the eight decisions above.
