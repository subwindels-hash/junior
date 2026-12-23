import assert from 'node:assert/strict';
import { translate } from '../../tools/devdb/translate.js';
import infoschema from '../../tools/devdb/infoschema.js';

const update = `UPDATE payment_transactions
  SET base_currency = COALESCE(
    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.settlement.base_currency')), 'null'),
    base_currency, currency
  )`;
const translated = translate(update, {});
assert.equal(translated.length, 1);
assert.match(translated[0], /json_extract\(metadata, '\$\.settlement\.base_currency'\)/i);
assert.doesNotMatch(translated[0], /JSON_UNQUOTE/i);

// The rewrite must not touch ordinary string values that merely mention the
// MySQL function names.
const literal = translate("SELECT 'JSON_UNQUOTE(JSON_EXTRACT(x, y))' AS note", {});
assert.equal(literal[0], "SELECT 'JSON_UNQUOTE(JSON_EXTRACT(x, y))' AS note");

// SQLite has no FULLTEXT index; keep the service-name LIKE fallback active so
// the app's MATCH/AGAINST + LIKE predicate remains searchable in dev.
const search = translate("SELECT id FROM services WHERE MATCH(services.name, services.description) AGAINST ('instagram' IN NATURAL LANGUAGE MODE) OR services.name LIKE '%instagram%'", {});
assert.match(search[0], /WHERE\s+0\s+OR\s+services\.name\s+LIKE/i);
assert.doesNotMatch(search[0], /AGAINST|MATCH\s*\(/i);
const fulltextLiteral = translate("SELECT 'MATCH(name) AGAINST (value)' AS note", {});
assert.equal(fulltextLiteral[0], "SELECT 'MATCH(name) AGAINST (value)' AS note");

// information_schema.TABLES must honour its WHERE clause. An existence probe
// asks COUNT(*) for one table precisely so a dropped table answers 0; ignoring
// the filter made every table "exist" and defeated self-healing migrations.
const tables = ['coupons', 'coupon_redemptions', 'users'];
// COUNT probes must answer under the caller's alias and honour name filters,
// or every migration's "does this already exist?" guard reads false.
{
  const q = "SELECT COUNT(*) AS n FROM information_schema.COLUMNS WHERE COLUMN_NAME = 'Email'";
  if (infoschema.countAlias(q) !== 'n') throw new Error('COUNT alias lost');
  if (infoschema.countAlias('SELECT COUNT(*) FROM information_schema.TABLES') !== 'COUNT(*)') throw new Error('bare COUNT name');
  if (infoschema.countAlias('SELECT TABLE_NAME FROM information_schema.TABLES') !== null) throw new Error('not a COUNT');
  const kept = infoschema.namesMatching(q, 'COLUMN_NAME', ['id', 'email']);
  if (kept.join() !== 'email') throw new Error('name filter ignored');
}

const probe = (sql) => infoschema.tablesMatching(sql, tables, 'marvysocials');

assert.deepEqual(
  probe("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='marvysocials' AND TABLE_NAME='coupons'"),
  ['coupons']
);
assert.deepEqual(
  probe("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='marketplace_listing_images'"),
  [],
  'a dropped table must not be reported as existing'
);
assert.deepEqual(
  probe("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_NAME LIKE 'coupon%'"),
  ['coupons', 'coupon_redemptions']
);
assert.deepEqual(probe('SELECT TABLE_NAME FROM information_schema.TABLES'), tables);
assert.deepEqual(
  probe("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='other_db'"),
  [],
  'a foreign schema yields nothing'
);
// LIKE semantics: `_` matches one character, `\_` is a literal underscore, and
// regexp metacharacters in the pattern stay literal.
assert.deepEqual(
  probe("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_NAME LIKE 'coupon\\_%'"),
  ['coupon_redemptions'],
  'an escaped underscore matches a literal underscore'
);
assert.deepEqual(
  probe("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_NAME LIKE 'coupon_%'"),
  ['coupons', 'coupon_redemptions']
);

console.log('DEVDB TRANSLATION TEST PASSED (11 assertions)');
