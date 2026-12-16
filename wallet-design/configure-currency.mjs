/** One-shot: make the dev database mirror production's currency world. */
import { DatabaseSync } from 'node:sqlite';
const db = new DatabaseSync('storage/devdb/marvy.sqlite');

console.log('— currencies before:');
for (const r of db.prepare('SELECT code, exchange_rate, is_base, is_active FROM currencies ORDER BY code').all())
  console.log('  ', r.code, r.exchange_rate, 'base=' + r.is_base, 'active=' + r.is_active);

db.prepare('UPDATE currencies SET is_base = 0').run();
db.prepare("UPDATE currencies SET is_base = 1, exchange_rate = '1.00000000', is_active = 1 WHERE code = 'USD'").run();
db.prepare("UPDATE currencies SET is_base = 0, exchange_rate = '1386.72000000', is_active = 1 WHERE code = 'NGN'").run();

// pay/display currency = NGN (what the customer is charged in)
const hasSetting = db.prepare("SELECT setting_key FROM settings WHERE setting_key = 'default_display_currency'").get();
if (hasSetting) db.prepare("UPDATE settings SET setting_value = 'NGN' WHERE setting_key = 'default_display_currency'").run();
else db.prepare("INSERT INTO settings (setting_key, setting_value, category) VALUES ('default_display_currency', 'NGN', 'currency')").run();

// demo wallet: NGN, ₦500,000.00
const w = db.prepare(`SELECT w.id, w.balance, w.currency, u.username FROM wallets w
  JOIN users u ON u.id = w.user_id WHERE u.username = 'demo'`).get();
console.log('— demo wallet before:', w);
db.prepare("UPDATE wallets SET currency = 'NGN', balance = '500000.00000000' WHERE id = ?").run(w.id);

console.log('— after:');
for (const r of db.prepare('SELECT code, exchange_rate, is_base FROM currencies ORDER BY code').all())
  console.log('  ', r.code, r.exchange_rate, 'base=' + r.is_base);
console.log('  setting:', db.prepare("SELECT setting_value FROM settings WHERE setting_key='default_display_currency'").get());
console.log('  wallet:', db.prepare('SELECT balance, currency FROM wallets WHERE id = ?').get(w.id));
db.close();
