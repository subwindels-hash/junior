'use strict';
/**
 * information_schema emulation helpers for the dev database.
 *
 * DEV TOOLING ONLY (see tools/devdb/README.md).
 *
 * The dev database answers MySQL admin queries (information_schema.*, SHOW ...)
 * in JavaScript because SQLite has no equivalent catalog. Those answers have to
 * respect the WHERE clause the caller wrote — an existence probe such as
 *
 *   SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_NAME = ?
 *
 * exists precisely because the caller wants 0 for a table that is gone. If the
 * filter is ignored, every table "exists" and self-healing code (for example
 * Marketplace_listing_image_model::ensure_table()) skips its own repair.
 *
 * Kept in its own module so it can be unit tested without opening a socket or
 * a SQLite file.
 */

/**
 * Translate a SQL LIKE pattern into an anchored, case-insensitive RegExp.
 *
 * MySQL treats a backslash as the escape character, so `\_` matches a literal
 * underscore rather than "any character" — walk the pattern left to right
 * instead of rewriting it, or an escaped wildcard turns into regexp syntax.
 */
function likePattern(raw) {
  const text = String(raw);
  let body = '';
  for (let i = 0; i < text.length; i++) {
    const ch = text[i];
    if (ch === '\\' && i + 1 < text.length) {
      body += escapeRegExp(text[++i]);
    } else if (ch === '%') {
      body += '.*';
    } else if (ch === '_') {
      body += '.';
    } else {
      body += escapeRegExp(ch);
    }
  }
  return new RegExp('^' + body + '$', 'i');
}

function escapeRegExp(ch) {
  return /[.*+?^${}()|[\]\\]/.test(ch) ? '\\' + ch : ch;
}

function schemaMatches(pattern, isLike, schemaName) {
  if (!isLike) return String(pattern).toLowerCase() === String(schemaName).toLowerCase();
  return likePattern(pattern).test(String(schemaName));
}

/**
 * The subset of `names` an information_schema.TABLES query asks for.
 *
 * Understands the predicates the application actually writes:
 *   TABLE_NAME = 'x' | TABLE_NAME LIKE 'prefix%'
 *   TABLE_SCHEMA = 'db' | TABLE_SCHEMA LIKE 'db%'
 * Anything else (no filter) yields every table, matching MySQL.
 */
function tablesMatching(sql, names, schemaName) {
  const text = String(sql);
  const schema = /TABLE_SCHEMA\s*(=|LIKE)\s*'([^']*)'/i.exec(text);
  if (schema && !schemaMatches(schema[2], schema[1].toUpperCase() === 'LIKE', schemaName)) {
    return [];
  }
  const filters = [...text.matchAll(/TABLE_NAME\s*(=|LIKE)\s*'([^']*)'/gi)];
  if (!filters.length) return names.slice();
  return names.filter((n) =>
    filters.some(([, op, raw]) => (op.toUpperCase() === 'LIKE' ? likePattern(raw).test(n) : n === raw))
  );
}

/**
 * The result column name of a bare `SELECT COUNT(*) [AS x]`, or null when the
 * query selects something else. PHP reads the value back by this name.
 */
function countAlias(sql) {
  const m = /^\s*SELECT\s+(COUNT\s*\([^)]*\))(?:\s+(?:AS\s+)?`?(?!FROM\b)(\w+)`?)?\s+FROM\b/i.exec(String(sql));
  return m ? m[2] || m[1] : null;
}

/** Keep the names allowed by `field = 'x'` or `field IN ('x','y')`. */
function namesMatching(sql, field, names) {
  const m = new RegExp(field + "\\s*(?:=\\s*('[^']*')|IN\\s*\\(([^)]*)\\))", 'i').exec(String(sql));
  if (!m) return names.slice();
  const wanted = (m[1] || m[2]).match(/'[^']*'/g) || [];
  const set = new Set(wanted.map((w) => w.slice(1, -1).toLowerCase()));
  return names.filter((n) => set.has(String(n).toLowerCase()));
}

module.exports = { likePattern, schemaMatches, tablesMatching, countAlias, namesMatching };
