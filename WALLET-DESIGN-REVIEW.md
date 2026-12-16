# Wallet display review — diagnosis, intended design, and surface inventory

Branch `arena/a1e8360b-junior` · prepared for the unified-wallet implementation instructions.

---

## 1. The reported inconsistency — confirmed in code

Production evidence (customer screenshots, 2026-12-16):

| Page | Shows | Verdict |
|---|---|---|
| Dashboard | `₦500,000.00` + `≈ $360.56 · $1 = ₦1,386.72`, badge `Base: USD · Pay: NGN` | correct |
| Electricity (and Airtime / Data / Cable TV / Exam PINs) | `$500,000.00` — the same naira balance mislabelled as dollars, no conversion, no rate | wrong |

**Root cause — two different display paths:**

- The dashboard and the wallet-transactions page load the shared partial
  `application/views/partials/wallet_balance.php`, which prints the **wallet's own
  currency** first and every secondary line **with the rate that produced it**.
- Every VTU service page (`application/views/dashboard/vtu/{airtime,data,cable,education,electricity}.php`)
  instead prints `marvy_money($wallet->balance)` with **no currency argument**.
  `marvy_money()` defaults to `marvy_base_currency()` — on production that is `USD`
  (the dashboard badge proves it) — so a `NGN` wallet is stamped with a `$` sign.

```php
// service pages — the bug
<strong><?=marvy_money($wallet->balance)?></strong>            // → $500,000.00

// dashboard — the reference
$this->load->view('partials/wallet_balance', array('wallet' => $wallet));
```

No calculation is wrong server-side; the balance itself is the same row. The bug is
**labelling**: pages that bypass the shared partial invent their own currency context.

---

## 2. The intended original design (single source of truth)

The design already exists in this codebase — `application/views/partials/wallet_balance.php`
(since the first commit of the delivery, 2026-11-27). Its contract, from the file's own docblock:

1. **Primary line** = the wallet's own currency — what the number literally is
   (`₦500,000.00` for a NGN wallet).
2. **Secondary lines** = every other currency that means something to the customer —
   the **base** currency (what orders/prices are denominated in, answers "can I afford this?")
   and the **pay** currency (what top-ups are charged in) — printed **only when distinct**.
3. **Every converted line carries its rate** — `marvy_rate_line()` renders
   `$1 = ₦1,386.72` next to the figure it produced ("a converted figure nobody can
   check is just a number").
4. Coinciding currencies are printed once. Never converted at an invented rate:
   an unusable rate suppresses the line rather than guessing.

Reference render (production dashboard, correct):

```
WALLET BALANCE                        [Base: USD · Pay: NGN]
₦500,000.00
≈ $360.56 · $1 = ₦1,386.72
Available for orders and in-app purchases.
```

Supporting design surfaces that already follow the same rules:

- **Add funds** (`views/dashboard/wallet/add_funds.php`) — a "Today's rate" card
  (`$1 = ₦1,386.72`, pinned onto the deposit at checkout), amount typed in pay currency,
  live "your wallet will be credited" preview in base currency.
- **New order** (`views/dashboard/orders/new_order.php`) — balance in wallet currency
  plus `≈ base` line (but reimplemented inline — see inventory).
- **Shop checkout** (`views/public/shop/checkout.php`) — `Available: X (≈ Y)` (also inline).

Design artefacts recovered from the repository (also copied into `wallet-design/`):

| File | What it shows |
|---|---|
| `wallet-design/old-concept-homepage.png` | original Active Digital Hub concept: hero card **`$250.00 Wallet Balance`** — the ordinary dollar presentation |
| `wallet-design/dashboard-mockup-naira.png` (= `assets/images/home/dashboard-mockup.png`) | dashboard mockup: **`₦128,450`** wallet balance — the naira presentation used in marketing |

---

## 3. Every wallet-displaying surface, and its current state

| # | Surface | Code | Shows today | Status |
|---|---|---|---|---|
| 1 | Dashboard `/dashboard` | `partials/wallet_balance.php` | wallet cur + ≈ base + ≈ pay + rates | **reference** |
| 2 | Wallet transactions | `partials/wallet_balance.php` (`size=sm`) | same | correct |
| 3 | Add funds | `wallet/add_funds.php` | balance + pinned rate card + credit preview | correct (own layout by design) |
| 4 | Airtime | `vtu/airtime.php:8` | `marvy_money($wallet->balance)` → base label | **BUG** |
| 5 | Data | `vtu/data.php:8` | same | **BUG** |
| 6 | Cable TV | `vtu/cable.php:8` | same | **BUG** |
| 7 | Exam PINs / Education | `vtu/education.php:8` | same | **BUG** |
| 8 | Electricity | `vtu/electricity.php:8` | same (the screenshot) | **BUG** |
| 9 | Gift cards index | `giftcards/index.php:18` | wallet currency only, no ≈ / rate | incomplete |
| 10 | Identity checks | `identity/index.php:17` | wallet currency only | incomplete |
| 11 | Virtual numbers | `numbers/index.php:11` | wallet currency only | incomplete |
| 12 | Marketplace listing | `marketplace/listing.php:42` | wallet currency only | incomplete |
| 13 | New order | `orders/new_order.php:156-159` | wallet cur + ≈ base — **inline duplicate** of the partial | duplicate logic |
| 14 | Mass order | `orders/mass_order.php:40` | `number_format(...)` bare number — **no currency at all** | wrong |
| 15 | Shop checkout | `public/shop/checkout.php:109-111` | `w_cur` + inline ≈ — duplicate logic | duplicate logic |
| 16 | Orders history / receipts / earnings / referrals | — | amounts are order/earnings figures, not the wallet balance | out of scope |

**Implication for the fix:** one partial (or one helper it wraps) must be the only place
a wallet balance is ever formatted for a customer. Surfaces 4–15 all collapse onto
`partials/wallet_balance.php`; the two inline conversions (13, 15) are deleted in favour
of it; surface 14 gains a currency.

> **Status — implemented platform-wide.** Every customer-facing surface in this
> table now renders the standard block through `partials/wallet_balance.php`
> (label + Base/Pay badge + balance + ≈ equivalent + rate + availability hint),
> and the Dashboard and Wallet-transactions compositions were folded into the
> same call, so exactly one component produces every wallet block on the site.
> `tools/devserver/wallet_display_check.mjs` proves it end to end: the block is
> identical on all 13 pages before and after a purchase, a purchase moves the
> balance by exactly the ledger deduction, and a replayed purchase cannot
> double-charge.

---

## 4. Server-side money path (requirements 6–7 — mostly already true)

Verified in code:

- **Single writer:** `LedgerService::charge()/credit()/refund()` is the only code that
  moves wallet balances (module 37, `docs/module-multi-currency-wallets.md`). Each
  movement pins `fx_rate` + `base_amount` on the row (migration 035) so refunds return
  the exact currency that was taken even if the rate later moves.
- **Authoritative balance check:** `TransactionEngine` pre-checks with
  `ledgerservice->covers($wallet, $amount)` (values a foreign wallet at the current
  rate), then `LedgerService` re-checks under `FOR UPDATE` — `INSUFFICIENT_BALANCE`
  is a server result, never a frontend guess (`TransactionEngine.php:180-190`).
- **VTU is priced in naira:** `marvy_vtu_currency()` returns `NGN` always;
  `VtuService` converts the ₦ charge to the panel's base currency with
  `marvy_to_base_money($amount, 'NGN')` and **fails the purchase** if no usable rate
  exists (`VtuService.php:254-266`) — the payable amount is validated server-side
  before any deduction.
- **No engine converts for itself:** engines stay currency-blind; conversion happens
  only in the ledger boundary (a source-gate test fails any engine that reads an
  exchange rate itself).

So requirements 6–7 hold today. The gap is **display consistency (1–5)**: pages that
bypass the shared partial.

---

## 5. What is *not* in this repository — the "old website" question

Asked: "screenshots of the old website's wallet design (dollar balance, converted naira,
exchange rate)". Searched:

- **Repository + full git history** (83 commits, from the 2026-11-27 delivery unpack):
  no screenshots of a previous site's wallet; the only design images are the two concept
  artefacts above (both included in `wallet-design/`).
- **The delivery zips in history** (`active-digital-hub-concept.zip` →
  `application-deployment.zip`): the same application that was unpacked — same wallet
  views, same behaviour; no earlier design inside.
- **marvysocials.com** (old brand of this same panel) is live, but its wallet pages are
  behind login; no credentials are used or requested.
- **Wayback Machine**: a snapshot of `windelssocialpanel.com` from **2025-03-13** exists
  (predates this codebase entirely), but archived page content is not reachable from this
  sandbox, and no `/dashboard` snapshot was ever captured (login-gated).

The intended design as built by this platform is section 2 above; whether an older,
external site displayed dollars primarily is not answerable from anything available here.

**Resolution:** the source chosen for the "old website" screenshots was *this codebase's
original design, rendered live* — see §6.

---

## 6. Rendered previews (the intended design, on a running panel)

Bootstrapped the real application locally (php-wasm dev server + MySQL-wire devdb),
configured it to production's currency world (base **USD**, pay **NGN**, NGN wallet at
**₦500,000.00**, rate **₦1,386.72/$**), signed in as the seeded `demo` customer, and
screenshot the wallet surfaces at mobile width (390×844 @2× — same shape as the
customer's production screenshots).

| File | Surface | Verified rendered text |
|---|---|---|
| `wallet-design/render-1-dashboard.png` | Dashboard (full page) | `WALLET BALANCE` · `BASE: USD · PAY: NGN` · `₦500,000.00` · `≈ $360.56 · $1.00 = ₦1,386.72` |
| `wallet-design/render-1b-dashboard-wallet-card.png` | Dashboard wallet card only | same as above |
| `wallet-design/render-2-add-funds.png` | Add funds (full page) | `Today's rate` · `$1.00 = ₦1,386.72` · `PAY IN NGN` · "You pay in **NGN** and your wallet is credited in **USD** at this rate. Deposit ₦1,386.72 and $1.00 lands in your wallet. The rate is locked onto your deposit…" |
| `wallet-design/render-3-wallet-transactions.png` | Wallet transactions | `Current balance` card = same partial + `Base: USD · Pay: NGN` badge |
| `wallet-design/render-4-electricity.png` | Electricity (full page, patched) | `Wallet balance` · `₦500,000.00` · `≈ $360.56 · $1.00 = ₦1,386.72` — **identical to the dashboard** |
| `wallet-design/render-4b-electricity-wallet.png` | Electricity card only | same as above |

The dashboard and the electricity page now print **the same three lines from the same
partial** — one source of truth, balance + USD equivalent + exchange rate, everywhere.

Reproduce (dev tooling already in the repo):

```bash
node tools/devdb/server.js --port 3399 --db storage/devdb/marvy.sqlite --fresh
node tools/devserver/cli.mjs migrate && node tools/devserver/cli.mjs seed core && node tools/devserver/cli.mjs seed demo
node tools/devserver/server.mjs --port 8080
node wallet-design/setup-admin.mjs            # first admin via /setup
node wallet-design/configure-currency.mjs     # base USD · pay NGN · ₦500,000 wallet
LD_LIBRARY_PATH=/tmp/al2023/lib FONTCONFIG_PATH=/tmp/fonts node wallet-design/render-wallet-design.mjs
```

A live preview can be served from this tree with
`node tools/devserver/server.mjs --port 8080` — sign in as `demo` / the `.env`
`DEMO_PASSWORD`. The platform-wide acceptance suite is:

```bash
node tools/devserver/wallet_display_check.mjs   # 194 checks: identical blocks,
                                                # correct conversion, purchase,
                                                # no double charge
```
