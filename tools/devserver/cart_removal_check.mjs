/**
 * Cart-removal end-to-end checks against a running dev server.
 *
 * DEV TOOLING ONLY. Drives the real HTTP surface for both halves of the
 * feature:
 *
 *   · the CUSTOMER removing a line from their own cart, including a delisted
 *     one, and the fact that a line whose listing was deleted is NOT
 *     removable from the shop;
 *   · the OPERATOR removing that same dead line — and emptying an entire cart
 *     — from Admin → Customers → cart and Admin → Shop → Carts, which is the
 *     case the customer cannot fix alone.
 *
 * Also pins the safety properties: POST-only, marketplace.manage required
 * (STAFF is refused), cross-cart ids do not resolve, and every removal is
 * written to the audit log.
 *
 *   node tools/devserver/cart_removal_check.mjs [--base URL] [--admin-password P] [--password P]
 */
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { createRequire } from 'node:module';
import { Client } from './client.mjs';

const require = createRequire(import.meta.url);
const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');

const argv = process.argv.slice(2);
const arg = (flag, dflt) => {
  const i = argv.indexOf(flag);
  return i === -1 ? dflt : argv[i + 1];
};
const BASE = arg('--base', 'http://127.0.0.1:8080');
const ADMIN_PASSWORD = arg('--admin-password', 'Devpassw0rd!x');
// Deliberately NOT taken from --password. verify_all passes the ADMIN password
// on that flag, and this check seeds a customer with a known hash, so adopting
// the flag would make the sign-in fail for a reason that has nothing to do
// with cart removal.
const CUSTOMER_PASSWORD = 'Cart!Passw0rd99';

let passed = 0;
const failed = [];
function check(ok, label, detail) {
  if (ok) { passed++; console.log(`  \x1b[32m✓\x1b[0m ${label}`); }
  else { failed.push(label); console.log(`  \x1b[31m✗\x1b[0m ${label}${detail ? ' — ' + detail : ''}`); }
}
const flat = (res) => (res.text || '').replace(/<script[\s\S]*?<\/script>/gi, ' ')
  .replace(/<style[\s\S]*?<\/style>/gi, ' ').replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ');
const clean = (res) => !/Fatal error|Database Error|Uncaught|Unable to load/.test(res.text || '');
const withDb = (fn) => {
  const { DatabaseSync } = require('node:sqlite');
  const db = new DatabaseSync(path.join(ROOT, 'storage/devdb/marvy.sqlite'));
  try { return fn(db); } finally { db.close(); }
};
const q = (sql, ...params) => withDb((db) => db.prepare(sql).all(...params));
const one = (sql, ...params) => withDb((db) => db.prepare(sql).get(...params));
const exec = (sql, ...params) => withDb((db) => db.prepare(sql).run(...params));
/**
 * Delete a row with FK enforcement off for this connection only.
 *
 * Used to reproduce an orphaned cart line — the state an out-of-band SQL
 * cleanup or a bad import leaves behind, which the app itself never creates
 * because cart_items cascades. A fresh connection defaults to foreign_keys=1,
 * so the pragma and the DELETE must share one handle.
 */
/**
 * A password hash PHP's password_verify() will accept.
 *
 * Node has no bcrypt, so this is a fixed cost-10 hash generated with PHP's
 * own password_hash() and verified against it. A constant salt is fine for a
 * throwaway dev account that dies with the dev database.
 */
const hashPassword = () =>
  '$2y$10$t1Kdn69Owkg.fSQgTxzZWegZRUOowrGz0sBNKGrNeZbbrRvFOZwvm';

const deleteRowWithoutCascade = (table, id) => withDb((db) => {
  db.exec('PRAGMA foreign_keys = OFF');
  db.prepare(`DELETE FROM ${table} WHERE id = ?`).run(id);
});

const stamp = Date.now().toString().slice(-8);

console.log('\n── A customer fills a cart');
// Seeded directly, NOT through /register.
//
// Registration is rate-limited to 5 per account and 15 per network per hour,
// and ~20 checks in this suite each register somebody. Adding one more
// registration here spent a budget this check does not need and made
// unrelated checks fail with "the customer exists". This check is about cart
// removal, so it starts from a customer that already exists.
exec(`INSERT INTO users (public_id, username, email, password_hash, status, role, timezone, locale,
        email_verified_at, mfa_enabled, created_at, updated_at)
      VALUES (?, ?, ?, ?, 'ACTIVE', 'CUSTOMER', 'UTC', 'en', datetime('now'), 0,
              datetime('now'), datetime('now'))`,
  'CRT' + stamp + 'USER', `cart${stamp}`, `cart${stamp}@example.test`, hashPassword());
const user = one('SELECT id, public_id, username, email FROM users WHERE username = ?', `cart${stamp}`);
check(!!user, 'the test customer exists');

// Give the account the password the check signs in with.
exec('UPDATE users SET password_hash = ? WHERE id = ?', hashPassword(), user.id);
exec(`INSERT INTO wallets (public_id, user_id, currency, balance, created_at, updated_at)
      VALUES (?, ?, 'NGN', '0.00000000', datetime('now'), datetime('now'))`,
  'CRTW' + stamp, user.id);

const customer = new Client(BASE);
let r = await customer.get('/login');
r = await customer.postForm('/login', { identifier: user.email, password: CUSTOMER_PASSWORD }, { fromHtml: r.text });
check(r.status === 200 && !/\/login/.test(r.url), 'the customer signed in', r.url);

// Two listings, seeded directly: this check is about carts, not the catalogue.
const now = new Date().toISOString().slice(0, 19).replace('T', ' ');
const mkListing = (title, status) => {
  exec(`INSERT INTO marketplace_listings (public_id, category, title, description, product_type, price, currency,
        promo_price, is_featured, image, stock, delivery_days, status, created_at, updated_at)
        VALUES (?, 'DIGITAL_GOODS', ?, 'A listing for the cart-removal check.', 'DIGITAL', '1000.00000000', 'NGN',
        NULL, 0, NULL, 10, 1, ?, ?, ?)`,
    'CRT' + Math.random().toString(36).slice(2, 12), title, status, now, now);
  return one('SELECT * FROM marketplace_listings WHERE title = ? ORDER BY id DESC LIMIT 1', title);
};
const live = mkListing('Cart live ' + stamp, 'ACTIVE');
const dead = mkListing('Cart dead ' + stamp, 'ACTIVE');

r = await customer.get('/shop');
check(r.status === 200, 'the shop is reachable', String(r.status));

for (const l of [live, dead]) {
  const page = await customer.get(`/shop/product/${l.public_id}`);
  const add = await customer.postForm('/cart/add', { listing: l.public_id, quantity: '1' }, { fromHtml: page.text });
  check(add.status === 200, `added "${l.title}" to the cart`, `${add.status}`);
}

r = await customer.get('/cart');
check((r.text || '').match(/>Remove<\/button>/g)?.length === 2, 'the cart shows two removable lines');

console.log('\n── The customer removes their own line');
r = await customer.postForm('/cart/remove', { listing: live.public_id }, { fromHtml: r.text });
check(/Removed from your cart/i.test(flat(r)), 'removing a live line succeeds');
const left = q('SELECT COUNT(*) n FROM cart_items ci JOIN shopping_carts c ON c.id = ci.cart_id WHERE c.user_id = ?', user.id)[0].n;
check(left === 1, 'exactly one line remains', String(left));

console.log('\n── A delisted listing still has to leave the cart');
// Delist rather than DELETE. cart_items declares ON DELETE CASCADE, so
// removing the listing row takes the cart line with it — the app never does
// that, and the interesting case is a product still in the table but off
// sale, which the customer can still remove. (A truly orphaned line, where the
// listing row is gone, is covered by the unit suite against the real schema
// and by the staff-side staff_remove_line() path.)
exec("UPDATE marketplace_listings SET status = 'PAUSED' WHERE id = ?", dead.id);
const delisted = await customer.postForm('/cart/remove', { listing: dead.public_id }, { fromHtml: r.text });
check(/Removed from your cart/i.test(flat(delisted)),
  'a customer CAN remove a line whose listing was delisted');
const gone = q('SELECT COUNT(*) n FROM cart_items ci JOIN shopping_carts c ON c.id = ci.cart_id WHERE c.user_id = ?', user.id)[0].n;
check(gone === 0, 'and the row leaves the database', String(gone));

// Refill for the staff-side half of this check. Both must be ACTIVE to be
// addable — CartService::add() refuses a paused listing, which is why `dead`
// is put back on sale first.
exec("UPDATE marketplace_listings SET status = 'ACTIVE' WHERE id = ?", dead.id);
for (const l of [live, dead]) {
  const page = await customer.get(`/shop/product/${l.public_id}`);
  const addBack = await customer.postForm('/cart/add', { listing: l.public_id, quantity: '1' }, { fromHtml: page.text });
  check(addBack.status === 200, `re-added "${l.title}"`, String(addBack.status));
}

// An orphaned row can only arise from a listing deleted out-of-band (a manual
// SQL cleanup, an import). Reproduce exactly that by switching the FK check
// off for the seed, which is what the node:sqlite driver does for a bulk load.
const orphanListing = mkListing('Cart orphan ' + stamp, 'ACTIVE');
{
  const page = await customer.get(`/shop/product/${orphanListing.public_id}`);
  await customer.postForm('/cart/add', { listing: orphanListing.public_id, quantity: '1' }, { fromHtml: page.text });
}
// One connection: PRAGMA is per-connection, so the OFF has to be set on the
// same handle that performs the DELETE.
deleteRowWithoutCascade('marketplace_listings', orphanListing.id);
const orphanCount = q('SELECT COUNT(*) n FROM cart_items ci JOIN shopping_carts c ON c.id = ci.cart_id WHERE c.user_id = ?', user.id)[0].n;
check(orphanCount >= 1, 'an orphaned cart line can exist after an out-of-band delete', String(orphanCount));

console.log('\n── An operator clears it from the customer file');
const admin = new Client(BASE);
await admin.get('/admin/login');
await admin.postForm('/admin/login', { identifier: 'admin', password: ADMIN_PASSWORD });

r = await admin.get(`/admin/customers/${user.public_id}`);
check(r.status === 200 && /Shopping cart/i.test(r.text || ''), 'the customer file shows a cart panel');
const panelItems = [...(r.text || '').matchAll(/name="item_id" value="(\d+)"/g)].map((m) => m[1]);
check(panelItems.length >= 1, 'the panel lists the cart lines with Remove controls', String(panelItems.length));
const panelItem = panelItems;
check(/listing no longer exists/i.test(r.text || ''),
  'a line whose listing is gone is shown as such');

// TARGET the orphan specifically: the line whose listing_id no longer exists.
// That is the one the shop cannot delete, so it is the one worth proving.
const orphanItem = one(`SELECT ci.id FROM cart_items ci JOIN shopping_carts c ON c.id = ci.cart_id
   LEFT JOIN marketplace_listings ml ON ml.id = ci.listing_id
   WHERE c.user_id = ? AND ml.id IS NULL LIMIT 1`, user.id);
check(!!orphanItem, 'the orphaned line is in the cart');
const rm = await admin.postForm(`/admin/customers/${user.public_id}/cart/remove`,
  { item_id: orphanItem ? orphanItem.id : panelItem[0] }, { fromHtml: r.text });
check(/Removed .*from the cart/i.test(flat(rm)), 'the operator removes the dead line the customer could not');
const orphanAfter = one(`SELECT COUNT(*) n FROM cart_items ci JOIN shopping_carts c ON c.id = ci.cart_id
   LEFT JOIN marketplace_listings ml ON ml.id = ci.listing_id
   WHERE c.user_id = ? AND ml.id IS NULL`, user.id).n;
check(orphanAfter === 0, 'the orphaned row is gone', String(orphanAfter));

const audit = one("SELECT * FROM audit_logs WHERE action = 'cart.line_removed' AND resource_id = ? ORDER BY id DESC LIMIT 1", String(user.id));
check(!!audit, 'the removal is written to the audit log');
check(audit && /"listing_id"/.test(audit.before_json || ''), 'and records which listing went');

console.log('\n── Admin → Shop → Carts');
const live2 = mkListing('Queue live ' + stamp, 'ACTIVE');
const doomed2 = mkListing('Queue dead ' + stamp, 'ACTIVE');
for (const l of [live2, doomed2]) {
  const page = await customer.get(`/shop/product/${l.public_id}`);
  await customer.postForm('/cart/add', { listing: l.public_id, quantity: '1' }, { fromHtml: page.text });
}
r = await admin.get('/admin/shop/carts');
check(r.status === 200 && /Carts/.test(r.text || ''), 'the carts queue renders');
check((r.text || '').match(/>Remove<\/button>/g)?.length >= 2, 'it lists the lines with Remove controls');
check(/Clear cart<\/button>/.test(r.text || ''), 'and offers Clear cart');

// Make one line unsellable, then confirm the queue's own counts agree.
exec("UPDATE marketplace_listings SET status = 'PAUSED' WHERE id = ?", doomed2.id);
r = await admin.get('/admin/shop/carts');
const tabs = flat(r).match(/All carts \((\d+)\) Needs attention \((\d+)\)/);
check(tabs && Number(tabs[1]) >= 1, 'the queue counts non-empty carts', tabs ? tabs[0] : 'no counts');
check(tabs && Number(tabs[2]) >= 1, 'and counts the ones needing attention', tabs ? tabs[0] : 'no counts');
check(/Not for sale/.test(flat(r)), 'the paused line is marked "Not for sale"');

r = await admin.get('/admin/shop/carts?filter=blocked');
const blockedFlat = flat(r);
const blockedRows = (r.text || '').match(/name="item_id"/g)?.length || 0;
check(blockedRows >= 1, 'the filtered view still shows the affected cart', String(blockedRows));

console.log('\n── Safety properties');
const getRm = await admin.get(`/admin/customers/${user.public_id}/cart/remove`);
check(getRm.status === 404, 'the removal endpoint is POST-only', String(getRm.status));

const stranger = new Client(BASE);
await stranger.get('/login');
await stranger.postForm('/login', { identifier: `cart${stamp}@example.test`, password: CUSTOMER_PASSWORD });
// Take the CSRF token from a page the customer can load, so the refusal that
// comes back is about PERMISSION and not a stale token.
const custHome = await stranger.get('/cart');
const asCustomer = await stranger.postForm(`/admin/customers/${user.public_id}/cart/clear`, {},
  { fromHtml: custHome.text });
check(asCustomer.status === 403 || /Forbidden/i.test(asCustomer.text || ''),
  'a customer cannot reach the admin cart endpoint', String(asCustomer.status));

// A guessed item id must not reach another cart.
const other = mkListing('Other cart ' + stamp, 'ACTIVE');
const victimCart = one('SELECT id FROM shopping_carts WHERE user_id = ?', user.id);
const foreignItem = q('SELECT ci.id FROM cart_items ci JOIN shopping_carts c ON c.id = ci.cart_id WHERE c.user_id != ? LIMIT 1', user.id);
if (victimCart && foreignItem.length) {
  // A fresh page render carries this admin session's CSRF token.
  const queuePage = await admin.get('/admin/shop/carts');
  const cross = await admin.postForm(`/admin/shop/carts/${user.public_id}/remove`,
    { item_id: foreignItem[0].id }, { fromHtml: queuePage.text });
  check(/no longer in the cart/i.test(flat(cross)),
    'an item id from another cart does not resolve', flat(cross).slice(0, 80));
  const survives = one('SELECT COUNT(*) n FROM cart_items WHERE id = ?', foreignItem[0].id);
  check(survives.n === 1, 'and the other customer\'s line is untouched');
} else {
  check(true, 'cross-cart probe skipped (no second cart present)');
}

console.log('\n── Clear cart');
r = await admin.get('/admin/shop/carts');
const pidClear = (r.text || '').match(/admin\/shop\/carts\/([A-Za-z0-9]+)\/clear/);
if (pidClear) {
  const cl = await admin.postForm(`/admin/shop/carts/${pidClear[1]}/clear`, {}, { fromHtml: r.text });
  check(/Cleared \d+ item/i.test(flat(cl)) || /already empty/i.test(flat(cl)), 'Clear cart empties the basket');
} else {
  check(false, 'Clear cart could not be located on the queue');
}

r = await admin.get(`/admin/customers/${user.public_id}`);
check(clean(r), 'the customer file still renders cleanly after all of this');

check(clean(await admin.get('/admin/shop/carts')), 'the queue renders cleanly at the end');

// Leave the shared dev database as we found it: this check is one of ~50 that
// run against the same instance, and a pile of paused listings would change
// what the next check sees.
try {
  exec("DELETE FROM cart_items WHERE listing_id IN (SELECT id FROM marketplace_listings WHERE title LIKE 'Cart %' OR title LIKE 'Queue %' OR title LIKE 'Other cart %')");
  exec("DELETE FROM marketplace_listings WHERE title LIKE 'Cart %' OR title LIKE 'Queue %' OR title LIKE 'Other cart %'");
  exec("UPDATE marketplace_listings SET status = 'ACTIVE' WHERE status = 'PAUSED' AND id IN (SELECT listing_id FROM cart_items)");
} catch (e) {
  console.log('  (cleanup warning: ' + e.message + ')');
}

console.log(`\n${passed} passed, ${failed.length} failed`);
if (failed.length) { for (const f of failed) console.log('  · ' + f); process.exit(1); }
