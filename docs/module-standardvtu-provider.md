# standardvtu.com.ng provider (`STANDARDVTU_NG`)

Built from the vendor's developer documentation
(https://standardvtu.com.ng/developer-api.php, login required). It has not been
run against the live API. Not the same as `STANDARD_VTU`, the generic adapter.

## Setup

1. Admin > Providers: add type `STANDARDVTU_NG`, API URL
   `https://standardvtu.com.ng/api`, and your secret key.
2. **Test connection** should show your wallet balance.
3. **Sync services** imports data plans, inactive and priced at cost. An existing
   product with the same code is updated, and paused if cost exceeds your price.
4. Set prices and activate. For cable, put the vendor's plan code (e.g.
   `gotv-max`) in the product's provider code and set the price by hand.

Products with no assigned provider go to the first active VTU provider.

## Endpoints used

Auth: `Authorization: Token <key>`. Base is fixed to
`https://standardvtu.com.ng/api` (the paths in the documented examples); the
row's API URL is not used to build requests.

`GET /balance`, `GET /plans`, `GET /status`, `GET /cable-tv/validate`,
`GET /electricity/validate`, `POST /airtime`, `/data`, `/cable-tv`,
`/electricity`, `/exam-pin`.

## Outcomes

| Vendor reply to a purchase | Result |
|---|---|
| 2xx, `status: success` | successful; token/PINs, units and cost saved |
| `status: failed/error`, or 4xx except 408/409 | failed; customer refunded |
| timeout, 5xx, 408, 409, redirect, unreadable or unknown status | processing; not refunded |

A processing payment is re-checked through `/status`; `failed` or `reversed`
refunds it. A reply about a different reference is ignored.

## Limits and assumptions

- Lost replies are re-checked with our own reference. The docs do not say
  `/status` accepts it; if not, the payment stays processing for staff review.
- The exam PIN request has no reference, so a lost reply needs a manual check.
- The documented status reply has no token. An electricity payment that settles
  later needs its token copied from the vendor dashboard.
- Exam PINs: WAEC, NECO, NABTEB (no JAMB), at most 4 per order because
  `vtu_transactions.token` is 128 characters. NABTEB needs a network added.
- Discos: IKEDC, EKEDC, AEDC, IBEDC, KEDCO. Add others with
  `{"standardvtu_ng": {"disco_ids": {"PHED": "<vendor name>"}}}` in
  `retry_policy`.
- Smartcard/meter validation replies and error replies are not documented.

## Admin services page

`/admin/standardvtu` (linked from the provider's page; super administrators
only) orders recharge PINs, data PINs, exam PINs including NABTEB, bulk SMS,
SMM, betting funding, virtual cards and wallet transfers, and shows the vendor
balance, profile, recent transactions and a status check.

These spend the operator's StandardVTU wallet. Customers cannot buy them: PIN
and card replies carry no PINs or card details, and selling betting, SMS or SMM
needs a pricing model and catalogue rows that do not exist yet.

Each order needs a confirmation tick and a one-time form token, is sent once,
and is written to the audit log before and after. Webhooks are "coming soon" at
the vendor and are not built.
