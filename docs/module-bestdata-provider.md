# Module — Bestdatanig / AdaData provider (the `HTTP 404` connection failure)

> `Connection failed: HTTP 404 (179 ms).`

An operator added `https://app.bestdatanig.com.ng/` as a provider API URL and
pressed **Admin → Providers → Test connection**. `STANDARD_VTU` is a
VTpass-shaped adapter: it appended `/balance` to whatever base URL it was
given and sent `GET https://app.bestdatanig.com.ng/balance`. That host is the
Next.js **marketing site**, not an API — every `/api/*` path on it answers the
site's 404 page. `SecureHttpClient` reports a 404 as an ordinary response with
no `error` key, so `StandardVtuAdapter::call()` turned it into the literal
string `HTTP 404`, and the controller prefixed it with `Connection failed:`.

Nothing was wrong with TLS, the key or the network. The URL and the protocol
were both wrong for this vendor.

## 1. Where the API documentation came from

`https://app.bestdatanig.com.ng/api-docs` redirects to
`/?auth=login&next=%2Fapi-docs` — the full docs are behind an account login,
and the vendor's older site says so explicitly ("Just login to your account to
access the api documentation"). The public material was assembled from four
sources instead:

| Source | What it gave us |
|---|---|
| `https://app.bestdatanig.com.ng/api` | Public developer sample: host shown as `api.adadata.com.ng`, `Authorization: Token YOUR_API_KEY`, `Content-Type: application/json`, `POST /api/data/` with `{"network":1,"mobile_number":"09095263835","plan":12,"Ported_number":false}` → `201 {"ident":"ADA-D4A81B","plan_name":"1GB","plan_network":"MTN","Status":"successful"}`. |
| `https://bestdatanig.com.ng/api/*` (live probes) | The actual API origin. Unauthenticated requests return DRF `401 {"detail":"Authentication credentials were not provided."}` and a browsable-API title/method list, which is enough to enumerate every endpoint and its allowed verbs. `api.adadata.com.ng` from the marketing sample does **not resolve**; `app.bestdatanig.com.ng` has no `/api/*` routes at all. |
| `https://documenter.getpostman.com/view/12429346/UVsHUoSR` | The vendor script's public Postman reference ("YUNIQTELECOMS API DOCUMENTATION", the same Django VTU codebase): the 17-endpoint list, `Authorization: Token <40-hex-key>`, and the per-endpoint URLs. |
| `Huzzy619/LegitData` (`nelly_api/urls.py`, `views.py`, `serializers.py`) and `Habeebllah/smartKonnect` (`app/templates/swagger-ui.html`) on GitHub | The open-source Django REST implementation behind this API family: exact URL patterns, serializer field names, response keys and the login-gated docs page. Its `nelly_api/urls.py` matches the live endpoint titles one for one. |

Confirmed live on `https://bestdatanig.com.ng` (all require authentication
except where noted):

| Verb | Path | Purpose / browsable-API title |
|---|---|---|
| GET | `/api/user/` | Account detail + wallet balance (`User Api`) |
| GET | `/api/get/network/` | Network names and numeric ids (`Get Network Api`) |
| GET | `/api/network/` | Data plans grouped `MTN_PLAN`, `GLO_PLAN`, `AIRTEL_PLAN`, `9MOBILE_PLAN` (`Network Api`) |
| GET | `/api/cable/` | `DSTVPLAN`, `GOTVPLAN`, `STARTIME`, `cablename` (`Cablename Api`) |
| GET | `/api/disco/` | Electricity discos (`Disco Api`) |
| GET | `/api/history/` | Last ten transactions per service (`Api History`) |
| GET, POST | `/api/data/` | Data transactions / buy data (`Data Api List`) |
| GET, POST | `/api/topup/` | Airtime transactions / buy airtime (`Airtime Topup Api List`) |
| GET, POST | `/api/cablesub/` | Cable subscriptions (`Cable Sub Api List`) |
| GET, POST | `/api/billpayment/` | Electricity payments (`Bill Payment Api List`) |
| GET, POST | `/api/epin/` | Result checker PINs (`Result Checker Pin Order Api List`) |
| GET | `/api/validatemeter/` | Meter lookup; answers `{invalid, name, address}` |
| GET | `/api/validateiuc/` | Smartcard lookup |
| GET, POST | `/api/rechargepin/`, `/api/sms/` | Recharge PINs, bulk SMS |

Other live paths: `/api/validateiuc/` (500 without the upstream configured),
`/api/rechargepin/`, `/api/sms/`. Python-side URL patterns also expose
`/api/data/<id>`, `/api/topup/<id>`, `/api/cablesub/<id>`,
`/api/billpayment/<id>`, `/api/epin/<id>`, `/api/pin/`, `/api/changepin/`,
`/api/kyc/`, `/api/transfer/`, `/api/couponpayment/`, `/api/users/` — the
adapter only uses the documented, stable subset above.

### Authentication and payloads

* Header: `Authorization: Token <key>` (public docs and Postman reference).
  The live Django deployment advertises `WWW-Authenticate: Bearer realm="api"`,
  so `BestdataAdapter` tries `Token` first and retries a `401` with `Bearer`.
  A `401` from DRF is raised before the view runs, so that retry cannot
  duplicate a purchase. Pin one with `retry_policy.bestdata.auth_scheme`.
* All POST bodies are **JSON** (`Content-Type: application/json`), not
  form-encoded. `SecureHttpClient` sends strings verbatim, so the adapter
  passes `json_encode($payload)`.
* Success is any 2xx (data purchases answer **201**, not 200), with
  `Status: "successful" | "processing" | "failed"` and an `ident` reference.
* Purchase fields (from the DRF serializers):
  * data — `network` (numeric network id), `mobile_number`, `plan` (numeric plan id), `Ported_number` (bool)
  * airtime — `network`, `mobile_number`, `amount`, `airtime_type` (`VTU`), `Ported_number`
  * cable — `cablename` (id), `cableplan` (id), `smart_card_number`
  * electricity — `disco_name` (id), `amount`, `Customer_Phone`, `meter_number`, `MeterType` (`Prepaid`/`Postpaid`)
  * exam pin — `exam_name` (`WAEC`/`NECO`/`NABTEB`/`NBAIS`/`JAMB`), `quantity` (positive int); response PINs arrive in `pins`, `purchase_pin`, or `data` (plain string, EasyAccess JSON, MobileNig token array, or Django serialized `exam_pin` rows) and are mapped onto `detail['token']` so the customer receipt displays them immediately
* Balance is `user.Account_Balance` (also `wallet_balance`, `bonus_balance`) in
  `GET /api/user/`. A 200 from that endpoint proves the token even when an
  install renamed the balance field, so a missing field does **not** fail the
  connection test.
* Price-list rows carry `id`, `plan`/`package` (name), `plan_amount`; `id` is
  the primary key used by the purchase endpoints, so it becomes our
  `variation_code`.

## 2. What changed

| File | Change |
|---|---|
| `application/libraries/BestdataAdapter.php` | New `VtuProviderInterface` adapter: normalises the website URL to the API origin, Token/Bearer auth, JSON bodies, 2xx handling, all eight interface methods, `catalogue_types()` (`DATA`, `CABLE`, `EXAM_PIN`) and `variations()` for data, cable and exam-PIN price lists. |
| `application/libraries/Provider_manager.php` | Registers `BESTDATA` under `FAMILY_VTU`. Legacy `STANDARD_VTU` rows whose URL is a `bestdatanig.com.ng` / `adadata.com.ng` host are routed to the new adapter, so an already-saved provider starts working without a database migration. |
| `application/libraries/StandardVtuAdapter.php` | Accepts every 2xx (not just 200), and replaces bare `HTTP 404` / `HTTP 401` with an actionable message naming the path and the likely mistake. |
| `application/libraries/VtuProviderInterface.php` | Capability docs now name the fourth built-in adapter. |
| `application/views/admin/providers/index.php` | `BESTDATA` help block: correct API URL, token, endpoints. |
| `application/views/admin/providers/detail.php` | Inline warning when a provider still points at `app.bestdatanig.com.ng`. |
| `tests/unit/BestdataAdapterTest.php` | Scripted-HTTP regression suite for the 404, auth, balance, catalogue and all five purchase payloads. |
| `tests/unit/VtuCatalogueSyncTest.php` | The "every registered VTU adapter can list products" assertion now covers `BESTDATA`. |
| `application/libraries/BestdataAdapter.php` (coverage fix) | `catalogue_networks()` names every price list the vendor is publishing right now (data groups, cable groups, exam bodies), so the sync can import services for networks the panel does not carry yet. |
| `application/models/Vtu_network_model.php` | `ensure($code, $name, $service_type)`: find-or-create the `vtu_networks` row a vendor price list needs, active but with every imported product still inactive at cost. |
| `application/libraries/ProviderSyncService.php` | `sync_vtu_catalogue()` walks the networks the adapter publishes in addition to the ones an operator switched on, creates the missing rows, and reports a network that is switched off instead of silently skipping its services. |
| `application/seeds/Core_seeder.php` | SMILE-DATA and NBAIS networks (active), Jos/Benin/Kaduna discos (inactive, like IBEDC/KEDCO), and NABTEB switched on so its PINs can sync. |
| `application/migrations/068_bestdata_catalogue_coverage.php`, `database/upgrade-068-bestdata-catalogue-coverage.sql` | Same rows for an existing install; data-only, no schema DDL, nothing moves money. |
| `tests/unit/BestdataAdapterTest.php`, `tests/unit/VtuCatalogueSyncTest.php` | Coverage regression tests: discovery names the published groups, and a sync imports Smile data / NBAIS for networks that had no row. |

`ProviderSyncService::family()`, `supported_types()` and the create form are
all derived from the registry, so `BESTDATA` is automatically VTU, valid on
save and offered in the **Type** dropdown — no controller change and no new
permissions.

### Operator setup

1. **Admin → Providers → Add provider** (or *Update credentials* on the
   existing row): type `BESTDATA`, API URL `https://bestdatanig.com.ng`, API
   key = the token from the logged-in dashboard (`/api-docs` or `/documentation/`).
2. **Test connection** → `GET /api/user/` → `ONLINE` and the wallet balance.
3. **Sync services** → `GET /api/network/`, `GET /api/cable/` and `GET /api/epin/`
   (falling back to `GET /api/user/` when `/api/epin/` carries paginated order
   history) populate fixed-price `DATA`, `CABLE` and `EXAM_PIN` rows in
   `vtu_products` (inactive, at cost, never overwrites an admin selling price;
   airtime and electricity stay variable-amount in Admin → Catalogue).
4. Price the new products in **Admin → Catalogue** before selling them.

A row still stored as `STANDARD_VTU` with the website URL works immediately
because of the compatibility route, but its label is misleading — edit it to
`BESTDATA` and the API origin when convenient.

### Per-row overrides (`providers.retry_policy` JSON)

```json
{
  "bestdata": {
    "base_url": "https://bestdatanig.com.ng",
    "auth_scheme": "Token",
    "paths": { "user": "/api/user/", "data": "/api/data/" },
    "network_ids": { "MTN": 1, "GLO": 2, "9MOBILE": 3, "AIRTEL": 4 },
    "cable_ids": { "DSTV": 1, "GOTV": 2, "STARTIMES": 3 },
    "disco_ids": { "IKEDC": 1, "EKEDC": 2, "AEDC": 3, "PHED": 4 },
    "disco_names": { "IKEDC": "Ikeja Electric" },
    "exam_names": { "WAEC": "WAEC", "NECO": "NECO", "NABTEB": "NABTEB" },
    "airtime_type": "VTU",
    "ported_number": false,
    "currency": "NGN"
  }
}
```

Path values may be absolute URLs for a reverse proxy. Unknown network, cable
and disco codes are resolved from `GET /api/get/network/`, `GET /api/cable/`
and `GET /api/disco/`, which is also how nonstandard database ids are handled;
those documents are cached per adapter instance, so a catalogue sync makes
one request per document rather than one per network.

### Why some services never came, and what changed

An operator synced this provider and reported that "some service didn't come".
Two independent rules were hiding services:

1. `ProviderSyncService::sync_vtu_catalogue()` only asked `variations()` about
   networks returned by `Vtu_network_model::active()`, i.e. networks that
   already had a row **and** were switched on. Bestdatanig publishes
   `SMILE_PLAN` in `GET /api/network/` and NBAIS result-checker PINs in
   `GET /api/epin/`, and the panel had no `SMILE-DATA` or `NBAIS` network at
   all. NABTEB existed but was seeded inactive. Those price lists were never
   requested, so the sync reported success with the services missing.
2. A network that is never asked for produces no error anywhere: the sync
   counted it as skipped only if the vendor answered badly, not if it was
   never asked.

The fix is vendor-driven coverage rather than a longer hard-coded list:

* `BestdataAdapter::catalogue_networks()` reads the same cached price-list
  documents `variations()` uses and returns every group that currently carries
  rows, in our codes (`MTN-DATA`, `SMILE-DATA`, `DSTV`, `GOTV`, `STARTIMES`,
  `WAEC`/`NECO`/`JAMB`/`NABTEB`/`NBAIS`). It is optional: adapters without it
  behave exactly as before.
* `Vtu_network_model::ensure()` creates a missing network row (active, so the
  imported products are reachable). Products still arrive `is_active = 0` and
  priced at vendor cost, so nothing is sellable until an operator reviews it.
* The sync now imports a switched-off network's services too, keeps the
  network off (an operator decision is never overridden) and says so in the
  sync log and the admin flash message: *"1 vendor network is switched off in
  Admin > Catalogue (NABTEB), so its imported services stay hidden from
  customers"*.
* Migration 068 (and its phpMyAdmin twin `upgrade-068-…sql`) adds the rows an
  existing install is missing — Smile data, NBAIS — switches NABTEB on, and
  adds the Jos / Benin / Kaduna discos inactive (electricity is
  variable-amount and hand-priced, so they are added like IBEDC/KEDCO).

After deploying, press **Sync services** once: the missing services arrive in
Admin → Catalogue, unpriced and inactive. Price them, then activate.

### Second round — the allow-list itself was the remaining hole

The first fix still asked a fixed list of questions. `catalogue_networks()`
derived its groups from the adapter's own `$data_groups` / `$cable_groups` /
`$exam_groups` maps, so any group key the vendor published that the maps did
not name was still invisible: the operator reported "so many are still missing
from the new and old service". Both the old gaps (a static map that drifted
from the vendor's real keys) and the new ones (a key added after the map was
written) have the same cause, so the discovery was made generic:

* `BestdataAdapter::published_groups()` walks every group-shaped value in
  `GET /api/network/`, `/api/cable/`, `/api/epin/` (falling back to the
  `"Exam"` map in `/api/user/`), and every key that carries rows becomes a
  network. The static maps no longer decide *what exists*; they only seed
  stable codes and labels for the keys they do know.
* Codes are derived from the vendor key when nothing names it:
  `MTN_SME` / `MTN_PLAN` → `MTN-DATA`, `SPECTRANET-PLAN` → `SPECTRANET-DATA`,
  `SHOWMAXPLAN` → `SHOWMAX`, `WAEC_GCE` → `WAEC_GCE`. Several vendor keys for
  the same network merge into one code (`keys[]`), so a plan split across
  `MTN_PLAN` and `MTN_SME` imports as a single MTN network with both lists.
* Unmapped cable operators (`SHOWMAX`, `SPECTRANET`, `STARTIMES` alias
  `STARTIME`) and unmapped exam bodies (`WAEC_GCE`, `NECO_2`, …) arrive with a
  prettified label and the variant code the vendor uses, because that is what
  `POST /api/cable/` and `POST /api/epin/` take back.
* Response envelopes are never mistaken for networks: `message`, `cablename`,
  `user`, `status`, `id`, … are reserved (`reserved_group_key()`), and a bucket
  only counts as a plan list when its rows look like plans.
* **Electricity** was the one service with no price list at all. The adapter now
  reads `GET /api/disko/` and reports every disco as a `variable` network
  (`ELECTRICITY`, no fixed price); the sync creates the network and one
  unpriced, inactive variable-amount row via `Vtu_product_model::ensure_variable()`
  so the disco is real in the panel and can be priced by hand. A disco the
  panel already knows keeps its code (`IKEDC`, `EKEDC`, …); a new one takes the
  vendor's name.
* New lever: **Admin → Catalogue → Networks** (POST-only, `pricing.manage`,
  audited) now switches a network on or off. `vtu_networks.is_active` gates the
  whole tree, and before this there was no screen that could change it — so the
  sync's "1 vendor network is switched off" note, and the discos seeded off
  until an operator confirms the vendor, had no cure but hand-written SQL.

What the vendor publishes without rows is still not invented: a group whose
price list is empty is not created, and airtime, recharge PIN/bulk SMS
(`/api/rechargepin/`, `/api/sms/`), betting and virtual cards stay
hand-configured, exactly as before. The rule is now "if the vendor returns
rows for it, it becomes a network"; nothing is skipped because our code did not
know the name.

## 3. Verification

* `node tools/devserver/php_run.mjs tools/phpunit_lite.php BestdataAdapterTest`
  (and `VtuCatalogueSyncTest`, `CatalogueTest`) — scripted HTTP, no network and
  no real credentials.
* Full WASM suite: `node tools/devserver/php_run.mjs tools/phpunit_lite.php`.
* `node tools/php_syntax_check.mjs application tools/phpunit_lite.php`,
  `npm run test:js`, `bash tools/validate_deployment_zip.sh application-deployment.zip`.
* `application-deployment.zip` is refreshed with every changed/new
  `application/` file so `CpanelDeploymentTest::testTheCommittedPackageIsNotStale()`
  passes.

## 4. Still open

* The login-gated `/api-docs` page was not readable without an account. The
  endpoint set above was reconstructed from the public developer sample, the
  vendor's public Postman reference, the open-source implementation of the
  same Django script, and live unauthenticated probes — not from an
  authenticated OpenAPI export. Field names for a heavily customised reseller
  deployment may differ; `retry_policy.bestdata.paths` is the escape hatch.
* No real API token was available, so no authenticated 200/201 response from
  Bestdatanig itself was captured. The adapter's parsing is driven by the
  published sample response, the DRF serializers and scripted tests.
* The marketing sample's `api.adadata.com.ng` host does not resolve. The
  adapter maps it (and `app.bestdatanig.com.ng`) to the live Django origin;
  if the vendor later publishes a dedicated API host, set
  `retry_policy.bestdata.base_url` and no code change is needed.
* Coverage is limited to what the vendor publishes *with rows*: a group whose
  price list is empty is not created as a network (a network with no products
  would be an empty tab for customers). Aura/`/api/rechargepin/`
  and `/api/sms/` exist on the vendor but are variable-amount (or unlisted)
  services and stay hand-configured in Admin > Catalogue, like airtime and
  electricity.
* `BESTDATA` declares `DATA`, `CABLE` and `EXAM_PIN` catalogue types. Exam-PIN
  prices are read from `GET /api/epin/` when it publishes a price list (flat
  `[{"exam_name","amount"}]` or grouped `{"WAEC":[...]}`), and automatically
  fall back to `GET /api/user/`'s `"Exam"` map (`{"WAEC":{"amount":...}}`) when
  `/api/epin/` returns DRF paginated order history. The synced variation code
  is the exam name itself, because `POST /api/epin/` takes `exam_name`, not a
  numeric plan id.
