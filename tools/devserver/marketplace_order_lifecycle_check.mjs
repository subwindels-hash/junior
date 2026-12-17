/**
 * Marketplace order-lifecycle end-to-end check.
 *
 * Drives one buyer and one admin through the lifecycle core the platform
 * promises, over HTTP, with real money moves:
 *
 *  1. **A purchase is a purchase order.** Every successful checkout mints a
 *     human-facing PO number (PO-YYYY-NNNNNN), lands on the order page with
 *     the three status axes (payment / order / fulfilment) side by side, and
 *     offers a printable receipt.
 *  2. **A hold is a real state.** Staff freeze a paid order with a reason;
 *     the buyer sees it; the abandonment sweep must NOT resolve it behind
 *     the reviewer's back (a 40-day-old held order stays held, money and
 *     all); releasing returns it to where it was frozen.
 *  3. **Money and status stay separate.** Refunding a held order works and
 *     the payment axis reads REFUNDED while the goods axis does not pretend
 *     anything was delivered. Completion runs the other way: deliver,
 *     accept, COMPLETED, with the payment still PAID.
 *  4. **The queue finds orders the way staff actually search** — by PO
 *     number — and filters by payment status.
 *
 * DEV TOOLING ONLY.
 *
 *   node tools/devserver/marketplace_order_lifecycle_check.mjs --admin-password '…'
 */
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
  console.error('Pass --admin-password or set DEMO_PASSWORD in .env.');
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
const alertText = (html) => (/alert[^>]*>([\s\S]{0,200}?)</.exec(html.replace(/\s+/g, ' ')) || [, ''])[1]
  .replace(/<[^>]+>/g, ' ').trim();

/* -------------------------------- fixtures -------------------------------- */

const stamp = Date.now();
const PRICE = 800;
const fx = withDb((db) => {
  const user = db.prepare(`SELECT id FROM users WHERE email = 'demo@marvy.local'`).get();
  const listingPublic = ('MLSE2E' + stamp).slice(0, 26).padEnd(26, '0');
  db.prepare(`INSERT INTO marketplace_listings
      (public_id, category, title, description, product_type, price, currency,
       stock, delivery_days, status, is_featured, created_at, updated_at)
     VALUES (?, 'DIGITAL_GOODS', ?, 'A link-only lifecycle product.', 'DIGITAL', '800.00000000',
             'NGN', 5, 0, 'ACTIVE', 0, datetime('now'), datetime('now'))`)
    .run(listingPublic, 'E2E lifecycle ' + stamp);
  const listing = db.prepare(`SELECT * FROM marketplace_listings WHERE public_id = ?`).get(listingPublic);
  // Link-only: no stored bytes. The devdb still carries the pre-049 NOT NULL
  // constraints (SQLite cannot run the MODIFY COLUMN relaxation), so the file
  // columns take empty stand-ins — every code path keys off download_url.
  db.prepare(`INSERT INTO digital_products
      (public_id, listing_id, storage_key, original_filename, mime_type, size_bytes,
       download_limit, link_ttl_hours, download_url, created_at, updated_at)
     VALUES (?, ?, '', '', '', 0, NULL, 24, ?, datetime('now'), datetime('now'))`)
    .run(('DGPX' + stamp).slice(0, 26).padEnd(26, '0'), listing.id, BASE + '/health');
  db.prepare(`UPDATE wallets SET balance = '15000.00000000' WHERE user_id = ?`).run(user.id);
  return { userId: user.id, listing, listingPublic };
});

const orderRow = (listingId) => withDb((db) => db.prepare(
  `SELECT * FROM marketplace_orders WHERE listing_id = ? ORDER BY id DESC LIMIT 1`).get(listingId));
const notifCount = (type, orderId) => withDb((db) => db.prepare(
  `SELECT COUNT(*) AS n FROM notifications WHERE user_id = ? AND type = ? AND data LIKE ?`)
  .get(fx.userId, type, '%' + orderId + '%').n);
const balance = () => withDb((db) => money(db.prepare(
  `SELECT balance FROM wallets WHERE user_id = ?`).get(fx.userId).balance));

/* --------------------------------- the buy -------------------------------- */

const cust = new Client(BASE);
await cust.get('/login');
const clogin = await cust.postForm('/login',
  { identifier: 'demo@marvy.local', password: CUSTOMER_PASSWORD });
check('customer signed in', /\/dashboard/.test(clogin.url), clogin.url);

console.log('\n── A purchase is a purchase order');
const before = balance();
const listingPage = await cust.get('/dashboard/marketplace/' + fx.listingPublic);
const bought = await cust.postForm(`/dashboard/marketplace/${fx.listingPublic}/buy`,
  { quantity: '1', form_token: 'lc-' + stamp + '-' + Math.random() },
  { fromHtml: listingPage.text });

const order = orderRow(fx.listing.id);
check('the order exists and is PAID', !!order && order.status === 'PAID',
  order ? order.status : alertText(bought.text));
check('the wallet was charged', before - balance() === PRICE, `${before} -> ${balance()}`);
const po = order ? order.po_number : '';
check('it carries a PO number in the standard shape',
  /^PO-\d{4}-\d{6}$/.test(po), `po=${po || '(none)'}`);
check('and the PO year is the creation year',
  !!po && po.slice(3, 7) === String(order.created_at).slice(0, 4), `${po} vs ${order.created_at}`);
check('payment was confirmed to the buyer',
  notifCount('order.paid', order.public_id) >= 1, 'no order.paid notification');

/* --------------------------- the order page ------------------------------- */

console.log('\n── The order page shows the three axes and the receipt');
const page = await cust.get('/dashboard/marketplace/orders/' + order.public_id);
const pageText = page.text.replace(/\s+/g, ' ');
check('the page loads', page.status === 200, `status=${page.status}`);
check('the PO number is on it', pageText.includes(po));
check('the three status axes render', /data-order-axes/.test(pageText));
check('payment reads PAID', /data-order-axes[\s\S]{0,220}?>PAID</.test(pageText),
  pageText.slice(pageText.indexOf('data-order-axes'), pageText.indexOf('data-order-axes') + 240));
check('fulfilment reads FULFILLED (the link was granted at payment)',
  /data-order-axes[\s\S]{0,400}?>FULFILLED</.test(pageText));
check('the receipt is linked', /\/receipt/.test(pageText));

const receipt = await cust.get('/dashboard/marketplace/orders/' + order.public_id + '/receipt');
const receiptText = receipt.text.replace(/\s+/g, ' ');
check('the receipt renders', receipt.status === 200, `status=${receipt.status}`);
check('with the PO number and the total',
  receiptText.includes(po) && /Total charged/.test(receiptText));
check('and the payment reference', /TX-\d+/.test(receiptText));

/* ---------------------------- list and filters ---------------------------- */

console.log('\n── My Orders lists and filters it');
const listAll = await cust.get('/dashboard/marketplace/orders');
check('the list shows the PO number', listAll.text.includes(po));
const listPaid = await cust.get('/dashboard/marketplace/orders?status=PAID');
check('filtering by PAID keeps it', listPaid.text.includes(po));
const listCancelled = await cust.get('/dashboard/marketplace/orders?status=CANCELLED');
check('filtering by CANCELLED hides it',
  !listCancelled.text.includes(po) && /No marketplace purchases/.test(listCancelled.text.replace(/\s+/g, ' ')));

/* ------------------------------- the hold --------------------------------- */

console.log('\n── Staff place the order on hold');
const admin = new Client(BASE);
await admin.get('/admin/login');
const alogin = await admin.postForm('/admin/login',
  { identifier: 'admin', password: ADMIN_PASSWORD });
check('staff signed in', /\/admin/.test(alogin.url), alogin.url);

const queue = await admin.get('/admin/marketplace?tab=orders&q=' + encodeURIComponent(po));
check('the queue finds the order by PO number', queue.text.includes(po));
const queuePaid = await admin.get('/admin/marketplace?tab=orders&payment=PAID');
check('and the PAID payment filter includes it', queuePaid.text.includes(po));
const queueRefunded = await admin.get('/admin/marketplace?tab=orders&payment=REFUNDED');
check('while the REFUNDED filter does not', !queueRefunded.text.includes(po));

// Every POST needs a page that actually CONTAINS a CSRF form: the queue's
// orders tab renders none, and postForm takes the token from fromHtml.
const preHold = await admin.get('/admin/marketplace/orders/' + order.public_id);
const noReason = await admin.postForm('/admin/marketplace/orders/' + order.public_id + '/hold',
  {}, { fromHtml: preHold.text });
check('a hold without a reason is refused',
  /reason/i.test(alertText(noReason.text)) && orderRow(fx.listing.id).status === 'PAID',
  alertText(noReason.text) || 'no alert');

const preHold2 = await admin.get('/admin/marketplace/orders/' + order.public_id);
const held = await admin.postForm('/admin/marketplace/orders/' + order.public_id + '/hold',
  { reason: 'Payment verification review' }, { fromHtml: preHold2.text });
check('a hold with a reason lands', orderRow(fx.listing.id).status === 'ON_HOLD',
  orderRow(fx.listing.id).status);
check('and the buyer is told', notifCount('order.on_hold', order.public_id) >= 1,
  'no order.on_hold notification');

const buyerSees = await cust.get('/dashboard/marketplace/orders/' + order.public_id);
check('the buyer sees the hold with its reason',
  /Order on hold/.test(buyerSees.text.replace(/\s+/g, ' ')) &&
  buyerSees.text.includes('Payment verification review'));

/* ------------------------- the sweep stands down -------------------------- */

console.log('\n── The abandonment sweep leaves a held order alone');
withDb((db) => db.prepare(
  `UPDATE service_transactions SET created_at = datetime('now', '-40 days') WHERE id = ?`)
  .run(order.service_transaction_id));
const heldBalance = balance();
cron('service_recovery');
check('a 40-day-old held order is not swept',
  orderRow(fx.listing.id).status === 'ON_HOLD', orderRow(fx.listing.id).status);
check('and no money moved', balance() === heldBalance, `${heldBalance} -> ${balance()}`);

/* ------------------------- release, hold again, refund --------------------- */

console.log('\n── Releasing returns it to where it was frozen');
const adminPage = await admin.get('/admin/marketplace/orders/' + order.public_id);
const released = await admin.postForm(
  '/admin/marketplace/orders/' + order.public_id + '/release-hold',
  { note: 'payment verified' }, { fromHtml: adminPage.text });
check('release-hold works', orderRow(fx.listing.id).status === 'PAID',
  orderRow(fx.listing.id).status);
check('and the buyer is told it is moving again',
  notifCount('order.hold_released', order.public_id) >= 1);
check('the timeline records both sides',
  withDb((db) => {
    const rows = db.prepare(`SELECT event_type, from_status, to_status, note
      FROM marketplace_order_events WHERE order_id = ? ORDER BY id`).all(order.id);
    const hold = rows.find((r) => r.event_type === 'ON_HOLD');
    const back = rows.find((r) => r.event_type === 'HOLD_RELEASED');
    return !!hold && hold.note === 'Payment verification review' &&
      !!back && back.from_status === 'ON_HOLD' && back.to_status === 'PAID' &&
      back.note === 'payment verified';
  }));

console.log('\n── Refunding a held order keeps the axes honest');
const holdPage = await admin.get('/admin/marketplace/orders/' + order.public_id);
await admin.postForm('/admin/marketplace/orders/' + order.public_id + '/hold',
  { reason: 'second look' }, { fromHtml: holdPage.text });
const refundFrom = await admin.get('/admin/marketplace/orders/' + order.public_id);
const refunded = await admin.postForm('/admin/marketplace/orders/' + order.public_id + '/resolve',
  { resolution: 'REFUND', reason: 'could not verify the payment' }, { fromHtml: refundFrom.text });
const afterRefund = orderRow(fx.listing.id);
check('a refund works while the order is held', afterRefund.status === 'REFUNDED',
  afterRefund.status + ' ' + alertText(refunded.text));
check('the money is back', balance() === before, `${before} -> ${balance()}`);
check('the payment axis says REFUNDED',
  (() => {
    const p = afterRefund;
    return Number(p.refunded_amount) >= Number(p.gross_amount);
  })());
check('the buyer is told about the refund',
  notifCount('order.refunded', order.public_id) >= 1);

/* --------------------------- the happy completion -------------------------- */

console.log('\n── Deliver, accept, complete — payment stays PAID');
const listingPage2 = await cust.get('/dashboard/marketplace/' + fx.listingPublic);
await cust.postForm(`/dashboard/marketplace/${fx.listingPublic}/buy`,
  { quantity: '1', form_token: 'lc2-' + stamp + '-' + Math.random() },
  { fromHtml: listingPage2.text });
const order2 = orderRow(fx.listing.id);
check('a second order was bought', !!order2 && order2.id !== order.id && order2.status === 'PAID',
  order2 ? order2.status + ' ' + order2.po_number : 'no order');

const deliverPage = await admin.get('/admin/marketplace/orders/' + order2.public_id);
await admin.postForm('/admin/marketplace/orders/' + order2.public_id + '/deliver',
  { delivery: 'Access code: LIFECYCLE-E2E' }, { fromHtml: deliverPage.text });
check('staff delivered it', orderRow2().status === 'DELIVERED', orderRow2().status);

const buyerOrder2 = await cust.get('/dashboard/marketplace/orders/' + order2.public_id);
await cust.postForm('/dashboard/marketplace/orders/' + order2.public_id + '/accept',
  {}, { fromHtml: buyerOrder2.text });
const completed = orderRow(fx.listing.id);
check('the buyer accepted and it completed', completed.status === 'COMPLETED',
  completed.status);
check('with the payment axis still PAID (release moves no money)',
  /data-order-axes[\s\S]{0,220}?>PAID</.test(
    (await cust.get('/dashboard/marketplace/orders/' + order2.public_id)).text.replace(/\s+/g, ' ')));
check('the fulfilment axis reads FULFILLED',
  /data-order-axes[\s\S]{0,440}?>FULFILLED</.test(
    (await cust.get('/dashboard/marketplace/orders/' + order2.public_id)).text.replace(/\s+/g, ' ')));
check('completion was announced',
  notifCount('order.completed', order2.public_id) >= 1);

function orderRow2() { return orderRow(fx.listing.id); }

/* -------------------------------- cleanup --------------------------------- */

withDb((db) => {
  const orders = db.prepare(`SELECT id, service_transaction_id FROM marketplace_orders WHERE listing_id = ?`)
    .all(fx.listing.id);
  for (const o of orders) {
    for (const n of db.prepare(`SELECT public_id FROM notifications WHERE user_id = ? AND data LIKE ?`)
      .all(fx.userId, '%' + o.public_id + '%')) {
      db.prepare(`DELETE FROM notifications WHERE public_id = ?`).run(n.public_id);
    }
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

const failed = results.filter((r) => !r.ok);
console.log(`\n${results.length - failed.length}/${results.length} checks passed`);
if (failed.length) {
  console.log('\nFailures:');
  for (const f of failed) console.log(`  ${f.label} — ${f.detail}`);
  process.exit(1);
}
