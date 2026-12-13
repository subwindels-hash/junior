# Marketplace checkout by card (no wallet balance needed)

A marketplace buyer with an empty wallet must still be able to buy. Checkout
now collects the order total directly through a hosted card gateway, exactly
the way Add Funds collects a deposit, and places the order automatically once
the payment is confirmed.

## How a card payment flows

1. `/checkout` shows the wallet balance **and** every card gateway the panel can
   actually reach.
2. The buyer picks a card / ATM option; the order total (plus any gateway fee
   the operator configured) is turned into a normal `payment_transactions` row.
3. The buyer is redirected to Paystack / Flutterwave / Stripe / Razorpay.
4. When they come back — or the webhook lands first — the deposit is verified,
   the wallet is credited through the ledger, and `Wallet::maybe_complete_shop_checkout()`
   places the order from the cart. No second click, no manual top-up.

If the buyer closes the tab after paying, the wallet is still credited by the
webhook; the cart and order total stay valid so they can finish in one click.

## What changed

`PaymentService::checkout_hosted_methods()` returns the hosted gateways that
can actually take a payment right now — the card adapters (Paystack,
Flutterwave, Stripe, Razorpay) and Fundsvera's bank-transfer checkout.
`method_accepts_payments()` demands both credentials and the adapter's own
"enabled" switch, so nothing is offered that would fail on the first click.

Checkout merges those into its payment options **even when the gateway's
Add-funds tile is switched off** (`payment_methods.is_active = 0`), because a
customer holding no wallet balance otherwise has no way to pay.
`PaymentService::deposit()` honours that with the `allow_inactive_gateway`
flag, scoped to those hosted adapters — a disabled manual / bank-transfer
method stays disabled everywhere.

Add Funds keeps its stricter rule: only tiles the operator switched on are
shown there.

## Fundsvera is not a card acquirer

Fundsvera's published API (`https://fundsvera.co/docs`) is collections by
**bank transfer only**: `create-virtual-account` issues a standing virtual
account, and `secured-checkout` returns a 30-minute account plus a signed page
that shows transfer instructions. There is no card, ATM or USSD charge
endpoint, so Fundsvera credentials can never produce a card form no matter
what the panel does with them.

What Fundsvera *does* give a marketplace checkout is a pay-now bank-transfer
route for a buyer with an empty wallet: the buyer is shown the dedicated
account, transfers from their banking app, the signed
`bank_transfer.completed` webhook credits the wallet, and the order is placed.
For card / ATM the panel needs a card acquirer — Paystack or Flutterwave in
Nigeria — configured alongside it.

## Turning card payments on

1. **Admin → Settings → Card and wallet gateways** — paste the provider's
   secret key, for example `PAYSTACK_SECRET_KEY` (`sk_live_…`). Environment
   variables win over anything typed here. For Fundsvera, add the public key,
   secret key and webhook secret, and make sure `FUNDSVERA_ENABLED` /
   `fundsvera_enabled` is on — the adapter defaults to off.
2. Set the provider's webhook to `https://<your-site>/webhook/paystack`
   (or `/webhook/flutterwave`, `/webhook/stripe`, `/webhook/razorpay`).
3. That is enough for marketplace checkout. You do **not** have to switch the
   method on under Admin → Payments → Deposit methods for checkout to use it;
   switch it on there only if you also want it offered on Add Funds.

**Admin → Payments → Deposit methods** now states plainly whether card payments
are live and which gateways carry them.

## Things that can still refuse a card payment

- **No credentials** — the gateway fails closed (`CONFIG_MISSING`); checkout
  then shows only the methods that are actually usable.
- **Minimum / maximum** on the payment method (`Admin → Payments → Deposit
  methods`). These amounts are stored in the panel's base/accounting currency.
  On a USD-based panel with the seeded `500` minimum, a naira-priced order is
  refused as "below minimum" — set the minimum to a realistic base-currency
  figure before selling cheap items.
- **Currency** — the gateway must settle the panel's default payment currency.
  Paystack settles NGN (and GHS, ZAR, KES, USD); Flutterwave's NGN rail does
  too. Stripe and Razorpay settle other currencies, so leave them unconfigured
  unless the panel charges one they support.
