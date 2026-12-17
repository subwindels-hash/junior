# Physical shipping implementation status

Migration 061 adds an encrypted, authenticated destination snapshot to newly created shipment records. The existing shipment and order remain the source of fulfilment and payment state; this change does not create vendor sub-orders or change the ledger. The snapshot is captured from the buyer-owned address before the marketplace purchase is charged. A checkout-only expectation prevents each physical line from silently using a saved address changed after checkout validated it. Invalid or unreadable snapshots are not replaced with mutable address data.

Older shipment rows have no original snapshot. Their current saved address is shown with an explicit warning; it cannot establish the address originally submitted and staff must confirm the destination. Migration 061 deliberately does not backfill or infer historical destinations. Preserve the existing encryption key across deployments; if it is lost, encrypted shipment addresses cannot be recovered.

Validation now requires a recipient, 7–15 digit phone (with optional plus, spaces, parentheses or hyphens), street address, city, state/province, and two-letter country code for physical purchases. The server checks selected as well as newly entered addresses before a wallet charge or gateway initiation. Postal code is optional. Review is still limited to the checkout form and selected-address display; a separate confirmation step is not yet implemented.

This is **not the complete shipping feature**. Separate delivery instructions and building fields, estimated delivery date, READY_FOR_SHIPMENT and OUT_FOR_DELIVERY transitions, comprehensive mixed-cart and permission/browser testing, and durable gateway fulfilment for physical carts remain outstanding. Physical gateway checkout still depends on the customer's return session and can leave a successful payment without an order. No production readiness or hosted end-to-end validation is claimed.


### Customer address book

Authenticated customers can add, edit, remove and choose a default saved address at `dashboard/addresses`, linked from physical checkout. Address edits create a new row and hide the old one; removal hides the row rather than deleting it, preserving the existing shipment foreign key and legacy destination evidence. One-time checkout addresses are not listed in the address book, but are retained for shipment history. Existing pre-062 rows remain visible because the system cannot safely distinguish previously saved and one-time addresses. An edited or removed address used in a pending gateway checkout will fail the existing address guard on return; the payment is not repeated, and staff may need to reconcile it.

Address-book writes are owner-scoped and serialize default changes on the customer row. The current in-memory tests cover versioning and owner isolation, not real MySQL concurrency or hosted browser access.

### Checkout when no shipping method is configured

A physical cart can render checkout and save an address even if no active shipping method exists in the base currency. This read-only display quote marks shipping unavailable; it is not a payable quote. Wallet checkout and gateway initiation still reject the missing method before any charge or deposit. An authorized administrator must configure an active, base-currency method under Admin → Shop → Shipping methods; no price or free-shipping option is invented by the application. Saving an address from checkout is a separate authenticated POST and does not initiate payment. Digital-only checkout remains independent of shipping methods.


### Per-order delivery instructions

Checkout accepts optional delivery instructions of up to 1,000 characters for physical items. They are checked before either wallet checkout or gateway initiation and stored in each physical shipment's encrypted destination snapshot, not in the reusable address book. The existing saved gateway intent records the instructions encrypted and binds them into the same-session return guard; missing or changed evidence stops checkout without a new payment. Older intents without instructions remain compatible. Customer order, authorized shipment/order administration and checkout evidence display escaped instructions. Digital-only orders do not receive a shipment or instructions.

Inline address save temporarily carries instructions in the session for the checkout redisplay; saving an address does not make the instructions part of that reusable address. Gateway fulfilment for physical carts still depends on the original return session.

### Product type and existing orders

The authoritative listing schema already has `PHYSICAL` and `DIGITAL`; neither a new category nor a duplicate physical type is introduced. The admin form explicitly labels Physical Product and collects SKU and optional weight/dimensions during initial creation. The listing and its shipping-required physical metadata are inserted atomically; malformed or duplicate SKUs fail closed. Existing physical metadata remains editable on the listing edit page. New physical detail records always require shipping. Legacy physical listings whose existing fulfilment flag is non-shipping are hidden from the public catalogue and refused for new purchases; their setting and historical orders are not rewritten. Staff must create a new shipping-enabled physical listing to resume sales.

Order queries currently derive the product type from the mutable listing, and historical physical workflows also consult the listing's fulfilment flag. Changing either under existing orders could silently reclassify their fulfilment; consequently the admin listing type is locked after creation, even for a listing that has never sold. Safe conditional type changes require an immutable order-type snapshot and concurrency handling, and are not implemented here. The existing `DIGITAL` type covers downloadable and manually supplied digital fulfilment, but it does **not** distinguish a dedicated, automatically provisioned view-only entitlement. Do not present it as three completed options: the separate Digital Download and Digital Viewable Product types and their secure view-only delivery are still outstanding.


### Shipment progress and dates

Migration 063 extends shipment status storage and adds an optional estimated delivery date. Authorized staff can use PROCESSING, READY_FOR_SHIPMENT, SHIPPED, OUT_FOR_DELIVERY and DELIVERED, including the existing direct SHIPPED/DELIVERED transitions for compatibility. A tracking number is still required before shipping. A supplied shipment date is recorded at midnight UTC, must not be in the future and is accepted only when first marking a parcel shipped; otherwise the current UTC time is recorded. Customers can see the stored tracking and estimated date on their order. Status transitions write a separate order event; they do not themselves change the payment or ledger. The pre-existing DELIVERED and RETURNED transitions still update escrow/order state under the existing safeguards. Completion remains the separate buyer/escrow order completion step, not a claimed carrier status. Hosted and real MySQL migration/concurrency validation remain outstanding.


Physical product fields are shown on selection when JavaScript is available and remain visible as clearly labelled physical-only fields without JavaScript. Backend validation is authoritative. Product images use the existing image upload flow, and no payment/ledger paths were changed. The subtype for automatically provisioned view-only digital products remains unimplemented.
