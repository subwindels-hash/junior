/**
 * Marketplace fulfilment end-to-end check.
 *
 * Buys a real digital product over HTTP with a real wallet charge, then drives
 * the two cases this module exists for:
 *
 *  1. **Escrow is not "stuck".** A marketplace purchase sits in PROCESSING for
 *     the whole inspection window — that is what escrow is. The stuck-purchase
 *     sweep introduced for abandoned vendor purchases treated any in-flight
 *     purchase older than 24 hours as abandoned, so it would have refunded
 *     buyers of goods already delivered, left the order at DELIVERED and the
 *     stock decremented, and then broken the release worker.
 *
 *  2. **A refund takes the goods back.** Refunding a digital order used to
 *     leave the download live in "My Downloads": the buyer kept the file and
 *     the money. (The admin-initiated refund path is covered by
 *     MarketplaceFulfilmentTest against the same service method; here it is
 *     proved through the sweep, which is the path no human triggers.)
 *
 *  3. **An external-link product is visible after purchase.** A link-only
 *     digital product (migration 049: download_url, no stored bytes) grants a
 *     delivery the same way a file does, but the buyer landing on the order
 *     confirmation page used to see nothing — no host, no click target — so
 *     the external link "was not shown to the user". The order page must show
 *     the delivery card, and its button must resolve through the signed-token
 *     endpoint to a 302 straight at the vendor URL.
 *
 * DEV TOOLING ONLY.
 *
 *   node tools/devserver/marketplace_fulfilment_check.mjs --admin-password '…'
 */
import fs from 'node:fs';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';
import { Client } from './client.mjs';

const require = createRequire(import.meta.url);
const argv = process.argv.slice(2);
const arg = (name, def) => { const i = argv.indexOf(name); return i === -1 ? def : argv[i + 1]; };
const BASE = arg('--base', 'http://127.0.0.1:8080');
const DB_PATH = arg('--db', 'storage/devdb/marvy.sqlite');
const ADMIN_PASSWORD = arg('--admin-password', process.env.DEMO_PASSWORD || null);
if (!ADMIN_PASSWORD) {
  console.error('Pass --admin-password or set DEMO_PASSWORD in .env (the seeder prints the demo password once).');
  process.exit(2);
}
const CUSTOMER_PASSWORD = arg('--customer-password', ADMIN_PASSWORD);
const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');

const results = [];
function check(label, ok, detail = '') {
  results.push({ label, ok: !!ok, detail });
  console.log(`   ${ok ? '✓' : '✗'} ${label}${ok || !detail ? '' : `\n       ${detail}`}`);
}
function withDb(fn) {
  const { DatabaseSync } = require('node:sqlite');
  const db = new DatabaseSync(path.resolve(ROOT, DB_PATH));
  try { return fn(db); } finally { db.close(); }
}
function cron(job) {
  try {
    return execFileSync('node', ['tools/devserver/php_run.mjs', 'index.php', 'cron', job],
      { cwd: ROOT, encoding: 'utf8', timeout: 180000 });
  } catch (e) { return (e.stdout || '') + (e.stderr || ''); }
}
const money = (v) => Number(v || 0);

/* -------------------------------- fixtures -------------------------------- */

const stamp = Date.now();
const fx = withDb((db) => {
  const user = db.prepare(`SELECT id FROM users WHERE email = 'demo@marvy.local'`).get();
  const listingPublic = ('MLSE2E' + stamp).slice(0, 26).padEnd(26, '0');
  db.prepare(`INSERT INTO marketplace_listings
      (public_id, category, title, description, product_type, price, currency,
       stock, delivery_days, status, is_featured, created_at, updated_at)
     VALUES (?, 'DIGITAL_GOODS', ?, 'An e2e product.', 'DIGITAL', '1500.00000000', 'NGN',
             3, 1, 'ACTIVE', 0, datetime('now'), datetime('now'))`)
    .run(listingPublic, 'E2E ebook ' + stamp);
  const listing = db.prepare(`SELECT * FROM marketplace_listings WHERE public_id = ?`).get(listingPublic);

  // A file behind the listing, so buying it grants a real download.
  //
  // This fixture used to invent a storage key (`storage/digital/…`) that
  // pointed at nothing and did not even match the prefix
  // ShopDeliveryService confines lookups to, so every download in this check
  // failed as MISSING_FILE and no stage ever noticed — the script only looked
  // at database columns. A real PDF is written to the real private store so
  // the bytes can actually be fetched, and revocation can be proved against a
  // link that genuinely worked a moment earlier.
  const key = 'digital_products/e2e-' + stamp + '.pdf';
  db.prepare(`INSERT INTO digital_products
      (public_id, listing_id, storage_key, original_filename, mime_type, size_bytes,
       download_limit, link_ttl_hours, created_at, updated_at)
     VALUES (?, ?, ?, 'ebook.pdf', 'application/pdf', 4096, 5, 24, datetime('now'), datetime('now'))`)
    .run(('DGPE2E' + stamp).slice(0, 26).padEnd(26, '0'), listing.id, key);

  // The seed gives the demo user 250; this check buys a 1,500 ebook. In a
  // verify_all.sh run earlier checks happened to top the wallet up, which
  // masked the dependency — fund it here so the check stands alone on a
  // fresh database. (Dev-only shortcut, the same one
  // physical_order_refund_check uses.)
  db.prepare(`UPDATE wallets SET balance = '15000.00000000' WHERE user_id = ?`).run(user.id);

  return { userId: user.id, listing, listingPublic };
});

// The bytes behind that key, in the private store the service reads from.
const digitalPath = path.resolve(ROOT, 'storage/digital_products/e2e-' + stamp + '.pdf');
fs.mkdirSync(path.dirname(digitalPath), { recursive: true });
fs.writeFileSync(digitalPath, Buffer.from('%PDF-1.4\n% e2e fixture\n%%EOF\n', 'utf8'));

const balance = () => withDb((db) =>
  money(db.prepare(`SELECT balance FROM wallets WHERE user_id = ?`).get(fx.userId).balance));
const orderRow = () => withDb((db) => db.prepare(
  `SELECT * FROM marketplace_orders WHERE listing_id = ? ORDER BY id DESC LIMIT 1`).get(fx.listing.id));
const stock = () => withDb((db) => Number(db.prepare(
  `SELECT stock FROM marketplace_listings WHERE id = ?`).get(fx.listing.id).stock));
const delivery = () => withDb((db) => db.prepare(
  `SELECT d.* FROM digital_deliveries d
     JOIN marketplace_orders o ON o.id = d.marketplace_order_id
    WHERE o.listing_id = ? ORDER BY d.id DESC LIMIT 1`).get(fx.listing.id));

/* -------------------------------- the buy --------------------------------- */

const cust = new Client(BASE);
await cust.get('/login');
const clogin = await cust.postForm('/login',
  { identifier: 'demo@marvy.local', password: CUSTOMER_PASSWORD });
check('customer signed in', /\/dashboard/.test(clogin.url), clogin.url);

console.log('\n── Buying a digital product');
const before = balance();
const listingPage = await cust.get('/dashboard/marketplace/' + fx.listingPublic);
check('the listing page loads', listingPage.status === 200, `status=${listingPage.status}`);
// form_token is the double-click guard the real form sends; a purchase
// without one is deliberately not deduplicated.
const bought = await cust.postForm(`/dashboard/marketplace/${fx.listingPublic}/buy`,
  { quantity: '1', form_token: 'e2e-' + Date.now() + '-' + Math.random() },
  { fromHtml: listingPage.text });

const order = orderRow();
if (!order) {
  const alert = (/alert alert-(?:danger|warning)[^>]*>([\s\S]{0,200}?)</.exec(bought.text) || [, ''])[1]
    .replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim();
  console.log(`   note    the purchase did not complete: ${alert || bought.status}`);
}
check('the order exists and is in escrow', order && ['PAID', 'DELIVERED'].includes(order.status),
  order ? order.status : 'no order');
check('the wallet was charged', before - balance() === 1500, `${before} -> ${balance()}`);
check('a unit came out of stock', stock() === 2, `stock=${stock()}`);
check('the download was granted', !!delivery() && Number(delivery().revoked) === 0,
  JSON.stringify(delivery()));

const downloads = await cust.get('/dashboard/downloads');
check('and it appears in My Downloads', downloads.text.includes('ebook.pdf'));
check('the order page the checkout lands on offers the download too',
  /Your digital purchase/.test(bought.text.replace(/\s+/g, ' ')));

// Capture a live download link the way an attacker (or a customer's browser
// history, or a forwarded email) would: issue it while the purchase is good,
// keep the URL, and try it again after the money goes back. Module 11 left
// this as an open question — "a URL captured before revocation still resolves
// until the storage key is rotated" — and it has to be answered with a real
// request, not by reading the code.
const issued = await cust.postForm(`/dashboard/downloads/${delivery().public_id}/link`,
  {}, { fromHtml: downloads.text, follow: false });
const capturedLink = issued.headers.get('location') || '';
check('a signed download link is issued while the purchase is good',
  /\/downloads\/file\?token=/.test(capturedLink), `${issued.status} ${capturedLink}`);
const usedNow = await cust.raw(capturedLink);
check('and it serves the file', usedNow.status === 200 && usedNow.text.includes('%PDF'),
  `status=${usedNow.status} ${(/(unavailable|expired|revoked|limit|no longer available|invalid)[^<]*/i.exec(usedNow.text.replace(/<[^>]+>/g,' ')) || ['?'])[0]}`);

/* ==================== 1 · escrow survives the sweep ====================== */

console.log('\n── The stuck-purchase sweep must not raid escrow');
withDb((db) => db.prepare(
  `UPDATE service_transactions SET created_at = datetime('now', '-48 hours') WHERE id = ?`)
  .run(order.service_transaction_id));
const held = balance();

cron('service_recovery');

check('a purchase 48 hours into a 72-hour escrow is left alone',
  orderRow().status === order.status, `status=${orderRow().status}`);
check('and the buyer is not refunded for goods on their way',
  balance() === held, `${held} -> ${balance()}`);
check('the download stays live', Number(delivery().revoked) === 0);

console.log('\n── …but an escrow nobody ever released is eventually returned');
withDb((db) => db.prepare(
  `UPDATE service_transactions SET created_at = datetime('now', '-40 days') WHERE id = ?`)
  .run(order.service_transaction_id));

cron('service_recovery');

const settled = orderRow();
check('the order is refunded rather than left in escrow for ever',
  settled.status === 'REFUNDED', `status=${settled.status}`);
check('the buyer gets their money back',
  balance() - held === 1500, `${held} -> ${balance()}`);
check('the stock goes back on the shelf', stock() === 3, `stock=${stock()}`);
check('and the download is revoked with the money',
  Number(delivery().revoked) === 1, JSON.stringify(delivery()));

const afterRevoke = await cust.get('/dashboard/downloads');
check('My Downloads shows it as revoked rather than offering the file',
  /revoked/i.test(afterRevoke.text) || !/Download/i.test(afterRevoke.text));

// The captured link, replayed after the refund. This is the whole question:
// a refunded buyer who kept the URL must not still be able to fetch the goods.
const replayed = await cust.raw(capturedLink);
check('a link captured BEFORE the refund no longer serves the file',
  replayed.status !== 200 && !replayed.text.includes('%PDF'),
  `status=${replayed.status}`);
check('and the buyer is told why, not given a blank page',
  /revoked/i.test(replayed.text), replayed.text.slice(0, 120));
const reissue = await cust.postForm(`/dashboard/downloads/${delivery().public_id}/link`,
  {}, { fromHtml: afterRevoke.text, follow: false });
check('nor can a fresh link be minted for it',
  !/\/downloads\/file\?token=/.test(reissue.headers.get('location') || ''),
  reissue.headers.get('location') || String(reissue.status));

/* ==================== 3 · refunding part of an order ===================== */

console.log('\n── A dispute that is not all-or-nothing');

// Escrow was all-or-nothing until module 23: two dead keys in a five-licence
// bundle meant refunding the whole thing or settling by hand with a wallet
// adjustment, which pays the customer and leaves the order claiming it was
// paid in full.
const partialStamp = Date.now();
const px = withDb((db) => {
  const publicId = ('MLSPART' + partialStamp).slice(0, 26).padEnd(26, '0');
  db.prepare(`INSERT INTO marketplace_listings
      (public_id, category, title, description, product_type, price, currency,
       stock, delivery_days, status, is_featured, created_at, updated_at)
     VALUES (?, 'DIGITAL_GOODS', ?, 'A five-licence bundle.', 'DIGITAL', '1000.00000000',
             'NGN', 5, 1, 'ACTIVE', 0, datetime('now'), datetime('now'))`)
    .run(publicId, 'E2E bundle ' + partialStamp);
  return { publicId, listing: db.prepare(
    `SELECT * FROM marketplace_listings WHERE public_id = ?`).get(publicId) };
});

const beforePartial = balance();
const listingPage2 = await cust.get('/dashboard/marketplace/' + px.publicId);
await cust.postForm('/dashboard/marketplace/' + px.publicId + '/buy',
  { quantity: '5', form_token: 'e2e-part-' + partialStamp }, { fromHtml: listingPage2.text });

const partOrder = () => withDb((db) => db.prepare(
  `SELECT * FROM marketplace_orders WHERE listing_id = ? ORDER BY id DESC LIMIT 1`)
  .get(px.listing.id));
check('the bundle was bought', !!partOrder() && beforePartial - balance() === 5000,
  `${beforePartial} -> ${balance()}`);

// Staff resolve escrow; this check has only had a customer session so far.
const admin = new Client(BASE);
await admin.get('/admin/login');
const adminLogin = await admin.postForm('/admin/login',
  { identifier: 'admin', password: ADMIN_PASSWORD });
check('staff signed in to resolve the dispute', /\/admin/.test(adminLogin.url), adminLogin.url);

if (partOrder()) {
  const orderPage = await admin.get('/admin/marketplace/orders/' + partOrder().public_id);
  check('the admin screen offers a part refund with the ceiling on it',
    /PARTIAL_REFUND/.test(orderPage.text) && /Refundable now/.test(orderPage.text));

  // More than is left is refused — and nothing moves.
  const heldBalance = balance();
  const tooMuch = await admin.postForm(
    '/admin/marketplace/orders/' + partOrder().public_id + '/resolve',
    { resolution: 'PARTIAL_REFUND', amount: '9000', restock: '0', reason: 'fat finger' },
    { fromHtml: orderPage.text });
  check('refunding more than is left is refused',
    /more than the/i.test(tooMuch.text), (/alert[^>]*>([\s\S]{0,140}?)</.exec(tooMuch.text) || [, ''])[1]
      .replace(/<[^>]+>/g, ' ').trim());
  check('and no money moved on the refusal', balance() === heldBalance);

  const partPage = await admin.get('/admin/marketplace/orders/' + partOrder().public_id);
  await admin.postForm('/admin/marketplace/orders/' + partOrder().public_id + '/resolve',
    { resolution: 'PARTIAL_REFUND', amount: '2000', restock: '2', reason: 'Two keys were dead' },
    { fromHtml: partPage.text });

  const afterPart = partOrder();
  check('two fifths came back', balance() - heldBalance === 2000, `${heldBalance} -> ${balance()}`);
  check('the order says so rather than reading as paid in full',
    afterPart.status === 'PARTIALLY_REFUNDED' && Number(afterPart.refunded_amount) === 2000,
    JSON.stringify({ status: afterPart.status, refunded: afterPart.refunded_amount }));
  check('the two returned units are back on the shelf',
    Number(withDb((db) => db.prepare(`SELECT stock FROM marketplace_listings WHERE id = ?`)
      .get(px.listing.id).stock)) === 2,
    'five in stock, five sold, two returned');
  check('and the revenue tables see the refund',
    Number(withDb((db) => db.prepare(`SELECT refunded_amount FROM service_transactions WHERE id = ?`)
      .get(afterPart.service_transaction_id).refunded_amount)) === 2000);
  check('the buyer-visible timeline says why',
    !!withDb((db) => db.prepare(
      `SELECT id FROM marketplace_order_events WHERE order_id = ? AND note LIKE '%Two keys were dead%'`)
      .get(afterPart.id)));

  // The rest of it: a full refund after a partial must total the order, not
  // twice the order.
  const restPage = await admin.get('/admin/marketplace/orders/' + afterPart.public_id);
  await admin.postForm('/admin/marketplace/orders/' + afterPart.public_id + '/resolve',
    { resolution: 'REFUND', reason: 'The rest were dead too' }, { fromHtml: restPage.text });
  check('refunding the remainder returns exactly what was left',
    balance() === beforePartial, `${beforePartial} -> ${balance()}`);
  check('and the order is closed as refunded in full',
    partOrder().status === 'REFUNDED' && Number(partOrder().refunded_amount) === 5000,
    JSON.stringify({ status: partOrder().status, refunded: partOrder().refunded_amount }));
}

withDb((db) => {
  for (const o of db.prepare(`SELECT id, service_transaction_id FROM marketplace_orders WHERE listing_id = ?`)
    .all(px.listing.id)) {
    db.prepare(`DELETE FROM digital_deliveries WHERE marketplace_order_id = ?`).run(o.id);
    db.prepare(`DELETE FROM marketplace_order_events WHERE order_id = ?`).run(o.id);
    db.prepare(`DELETE FROM marketplace_orders WHERE id = ?`).run(o.id);
    db.prepare(`DELETE FROM service_transaction_status_history WHERE service_transaction_id = ?`)
      .run(o.service_transaction_id);
    db.prepare(`DELETE FROM service_transactions WHERE id = ?`).run(o.service_transaction_id);
  }
  db.prepare(`DELETE FROM marketplace_listings WHERE id = ?`).run(px.listing.id);
});

/* ============ 4 · an external link is visible after purchase =========== */

console.log('\n── A link-only product shows its external link after purchase');

const extStamp = Date.now();
const ex = withDb((db) => {
  const publicId = ('MLSEXT' + extStamp).slice(0, 26).padEnd(26, '0');
  db.prepare(`INSERT INTO marketplace_listings
      (public_id, category, title, description, product_type, price, currency,
       stock, delivery_days, status, is_featured, created_at, updated_at)
     VALUES (?, 'DIGITAL_GOODS', ?, 'A link-only course.', 'DIGITAL', '500.00000000',
             'NGN', 1, 0, 'ACTIVE', 0, datetime('now'), datetime('now'))`)
    .run(publicId, 'E2E link course ' + extStamp);
  const listing = db.prepare(`SELECT * FROM marketplace_listings WHERE public_id = ?`).get(publicId);
  // Link-only: nothing is stored, the product points at the vendor's URL.
  // The devdb still carries the pre-049 NOT NULL constraints (SQLite cannot
  // run the MODIFY COLUMN relaxation), so the file columns take empty
  // stand-ins — every code path keys off download_url, exactly as it does on
  // MySQL where those columns are NULL.
  db.prepare(`INSERT INTO digital_products
      (public_id, listing_id, storage_key, original_filename, mime_type, size_bytes,
       download_limit, link_ttl_hours, download_url, created_at, updated_at)
     VALUES (?, ?, '', '', '', 0, NULL, 24, ?, datetime('now'), datetime('now'))`)
    .run(('DGPX' + extStamp).slice(0, 26).padEnd(26, '0'), listing.id, BASE + '/health');
  return { publicId, listing };
});

const extOrder = () => withDb((db) => db.prepare(
  `SELECT * FROM marketplace_orders WHERE listing_id = ? ORDER BY id DESC LIMIT 1`).get(ex.listing.id));

const extListingPage = await cust.get('/dashboard/marketplace/' + ex.publicId);
const extBought = await cust.postForm('/dashboard/marketplace/' + ex.publicId + '/buy',
  { quantity: '1', form_token: 'e2e-ext-' + extStamp }, { fromHtml: extListingPage.text });
check('the link-only product was bought', !!extOrder() && extOrder().status !== 'CANCELLED',
  extOrder() ? extOrder().status : ((/alert[^>]*>([\s\S]{0,140}?)</.exec(extBought.text) || [, ''])[1]
    .replace(/<[^>]+>/g, ' ').trim() || String(extBought.status)));

const extDelivery = () => withDb((db) => db.prepare(
  `SELECT d.* FROM digital_deliveries d
     JOIN marketplace_orders o ON o.id = d.marketplace_order_id
    WHERE o.listing_id = ? ORDER BY d.id DESC LIMIT 1`).get(ex.listing.id));
check('payment grants the delivery the same way a file does',
  !!extDelivery() && Number(extDelivery().revoked) === 0, JSON.stringify(extDelivery()));

if (extOrder()) {
  // The page the checkout redirects to — this is where the link used to be
  // invisible.
  const extPage = await cust.get('/dashboard/marketplace/orders/' + extOrder().public_id);
  const extText = extPage.text.replace(/\s+/g, ' ');
  check('the order page shows the digital delivery card', /Your digital purchase/.test(extText));
  check('with the external host and what it is',
    /127\.0\.0\.1/.test(extText) && /External download link/.test(extText),
    extText.slice(extText.indexOf('Your digital purchase'), extText.indexOf('Your digital purchase') + 240));
  const extForm = /action="([^"]*\/dashboard\/downloads\/[^"]*\/link)"/.exec(extPage.text);
  check('and a click target for it', !!extForm, extForm ? extForm[1] : 'no form');

  if (extForm) {
    const extIssued = await cust.postForm(extForm[1], {},
      { fromHtml: extPage.text, follow: false });
    const extToken = extIssued.headers.get('location') || '';
    check('clicking it issues a signed link', /\/downloads\/file\?token=/.test(extToken),
      `${extIssued.status} ${extToken}`);
    const extResolved = await cust.raw(extToken);
    const extLocation = extResolved.headers.get('location') || '';
    check('which redirects straight to the vendor URL',
      extResolved.status === 302 && extLocation === BASE + '/health',
      `${extResolved.status} ${extLocation}`);
  }

  const extDownloads = await cust.get('/dashboard/downloads');
  check('My Downloads shows the same external link',
    /External download link/.test(extDownloads.text.replace(/\s+/g, ' ')) &&
    /127\.0\.0\.1/.test(extDownloads.text));
}

// The link-only fixture leaves nothing behind: orders, delivery, product,
// listing — same discipline as the partial-refund fixture above.
withDb((db) => {
  const orders = db.prepare(`SELECT id, service_transaction_id FROM marketplace_orders WHERE listing_id = ?`)
    .all(ex.listing.id);
  for (const o of orders) {
    db.prepare(`DELETE FROM digital_deliveries WHERE marketplace_order_id = ?`).run(o.id);
    db.prepare(`DELETE FROM marketplace_order_events WHERE order_id = ?`).run(o.id);
    db.prepare(`DELETE FROM marketplace_orders WHERE id = ?`).run(o.id);
    db.prepare(`DELETE FROM service_transaction_status_history WHERE service_transaction_id = ?`)
      .run(o.service_transaction_id);
    db.prepare(`DELETE FROM service_transactions WHERE id = ?`).run(o.service_transaction_id);
  }
  db.prepare(`DELETE FROM digital_products WHERE listing_id = ?`).run(ex.listing.id);
  db.prepare(`DELETE FROM marketplace_listings WHERE id = ?`).run(ex.listing.id);
});

/* -------------------------------- cleanup -------------------------------- */

withDb((db) => {
  const orders = db.prepare(`SELECT id, service_transaction_id FROM marketplace_orders WHERE listing_id = ?`)
    .all(fx.listing.id);
  for (const o of orders) {
    db.prepare(`DELETE FROM digital_deliveries WHERE marketplace_order_id = ?`).run(o.id);
    db.prepare(`DELETE FROM marketplace_order_events WHERE order_id = ?`).run(o.id);
    db.prepare(`DELETE FROM marketplace_orders WHERE id = ?`).run(o.id);
    db.prepare(`DELETE FROM service_transaction_status_history WHERE service_transaction_id = ?`)
      .run(o.service_transaction_id);
    db.prepare(`DELETE FROM service_transactions WHERE id = ?`).run(o.service_transaction_id);
  }
  db.prepare(`DELETE FROM digital_products WHERE listing_id = ?`).run(fx.listing.id);
  db.prepare(`DELETE FROM marketplace_listings WHERE id = ?`).run(fx.listing.id);
});
// The fixture PDF goes with the fixture rows: a dev store that fills up with
// abandoned e2e files is how a checker starts passing for the wrong reason.
try { fs.unlinkSync(digitalPath); } catch { /* already gone */ }

const failed = results.filter((r) => !r.ok);
console.log(`\n${results.length - failed.length}/${results.length} checks passed`);
if (failed.length) {
  console.log('\nFailures:');
  for (const f of failed) console.log(`  ${f.label} — ${f.detail}`);
  process.exit(1);
}
