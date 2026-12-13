/**
 * Admin → Settings validation — end-to-end check.
 *
 * DEV TOOLING ONLY. Proves both halves of "saving a setting actually saves
 * it", which used to fail in two separate places:
 *
 *   - the screen must render the STORED value, not the schema default. A
 *     setting read during controller boot (before the database connects) used
 *     to memoise an empty settings map for the whole request, so the form
 *     always showed the shipped defaults and a successful save looked ignored;
 *   - a save must round-trip: what is submitted is what the next render shows,
 *     for text, URL and choice settings, including after several saves of the
 *     same value (CI3's xss_clean() used to re-escape '&' on every submit).
 *
 * The script submits the WHOLE form exactly as a browser does, not one field
 * in isolation: a single-field post is not how this screen is used.
 *
 *   node tools/devserver/settings_validation_check.mjs --admin-password <pw>
 */
import { Client } from './client.mjs';

const argv = process.argv.slice(2);
const arg = (name, def) => { const i = argv.indexOf(name); return i === -1 ? def : argv[i + 1]; };
const BASE = arg('--base', 'http://127.0.0.1:8080');
const adminPassword = process.env.DEMO_PASSWORD || arg('--admin-password', null);

if (!adminPassword) {
  console.error('Usage: node tools/devserver/settings_validation_check.mjs --admin-password <pw>');
  process.exit(2);
}

const results = [];
function check(label, ok, detail = '') {
  results.push({ label, ok: !!ok, detail });
  console.log(`   ${ok ? '✓' : '✗'} ${label}${ok || !detail ? '' : `\n       ${detail}`}`);
}

const a = new Client(BASE);
await a.get('/admin/login');
const login = await a.postForm('/admin/login', { identifier: 'admin', password: adminPassword });
check('admin signed in', /\/admin/.test(login.url) && !/login/.test(login.url));

/**
 * The fields a browser would submit for this form: every input, select and
 * textarea inside the settings form, with its current value.
 */
function formFields(html) {
  const start = html.indexOf('/admin/settings/save');
  if (start === -1) return {};
  const body = html.slice(start, html.indexOf('</form>', start));
  const fields = {};
  for (const tag of body.match(/<input[^>]*>|<textarea[^>]*>[\s\S]*?<\/textarea>|<select[^>]*>[\s\S]*?<\/select>/gi) || []) {
    const name = (/\bname="([^"]+)"/i.exec(tag) || [])[1];
    if (!name) continue;
    if (tag.startsWith('<textarea')) { fields[name] = tag.replace(/<[^>]+>/g, ''); continue; }
    if (tag.startsWith('<select')) {
      const sel = /<option[^>]*value="([^"]*)"[^>]*selected/i.exec(tag);
      fields[name] = sel ? sel[1] : '';
      continue;
    }
    const type = (/\btype="([^"]+)"/i.exec(tag) || [])[1] || 'text';
    const value = (/\bvalue="([^"]*)"/i.exec(tag) || [])[1] || '';
    if (type === 'checkbox') { if (/\bchecked\b/i.test(tag)) fields[name] = value || '1'; continue; }
    fields[name] = value;
  }
  return fields;
}

/** Load the screen, change `overrides`, submit the whole form, return the next screen. */
async function saveWholeForm(overrides = {}) {
  const page = await a.get('/admin/settings');
  const fields = Object.assign(formFields(page.text), overrides);
  return a.postForm('/admin/settings/save', fields, { fromHtml: page.text });
}

const fieldValue = (html, key) => {
  const input = new RegExp(`<input[^>]*id="set-${key}"[^>]*>`).exec(html.replace(/\s+/g, ' '));
  return input ? (/value="([^"]*)"/.exec(input[0]) || [])[1] : undefined;
};

console.log('\n── Settings · the screen renders what is stored');
let page = await a.get('/admin/settings');
check('settings page loads', page.status === 200);
check('a known setting renders its stored value (not only the schema default)',
  fieldValue(page.text, 'site_name') === 'Windels Social Panel',
  `rendered site_name="${fieldValue(page.text, 'site_name')}"`);

console.log('\n── Settings · text round trip');
let res = await saveWholeForm({ site_name: 'Naija Panel' });
check('save succeeds', res.status === 200 && !/alert-danger/.test(res.text),
  (res.text.match(/alert-danger[^>]*>([^<]*)/) || [])[1] || '');
check('the new value is rendered back immediately', fieldValue(res.text, 'site_name') === 'Naija Panel',
  `rendered "${fieldValue(res.text, 'site_name')}"`);
page = await a.get('/admin/settings');
check('the new value is still there on a fresh page load', fieldValue(page.text, 'site_name') === 'Naija Panel',
  `rendered "${fieldValue(page.text, 'site_name')}"`);
await saveWholeForm({ site_name: 'Windels Social Panel' });

console.log('\n── Settings · an ampersand survives repeated saves');
const tagline = 'Airtime, Data, Bills & Gift Cards';
await saveWholeForm({ site_tagline: tagline });
tagline.split('').length; // no-op, keeps the literal prominent
for (let i = 0; i < 2; i++) await saveWholeForm({ site_tagline: tagline });
page = await a.get('/admin/settings');
// The rendered attribute is escaped once for HTML; the browser decodes it back.
const rendered = (fieldValue(page.text, 'site_tagline') || '').replace(/&amp;/g, '&');
check('the tagline is stored once-escaped, not re-escaped on every save', rendered === tagline,
  `rendered "${rendered}"`);

console.log('\n── Settings · webhook disabled (empty URL)');
res = await saveWholeForm({ reseller_webhook_url: '' });
check('save succeeds', res.status === 200 && !/cannot be empty/i.test(res.text),
  (res.text.match(/cannot be empty[^<]*/i) || [])[0] || '');
check('empty webhook persisted', fieldValue(res.text, 'reseller_webhook_url') === '');

console.log('\n── Settings · webhook enabled (valid URL)');
res = await saveWholeForm({ reseller_webhook_url: 'https://example.com/hook' });
check('save succeeds', res.status === 200 && !/must be a valid/i.test(res.text));
check('valid webhook persisted', fieldValue(res.text, 'reseller_webhook_url') === 'https://example.com/hook');

console.log('\n── Settings · invalid webhook URL');
res = await saveWholeForm({ reseller_webhook_url: 'not-a-url' });
check('a useful validation message is shown', /must be a valid http\(s\) URL/i.test(res.text),
  'no clear error message');
await saveWholeForm({ reseller_webhook_url: '' });

console.log('\n── Settings · currency display');
for (const value of ['symbol', 'code']) {
  await saveWholeForm({ reseller_webhook_url: '', currency_display: value, default_theme: 'system' });
  page = await a.get('/admin/settings');
  check(`currency_display=${value} persisted and selected in the dropdown`,
    new RegExp(`name="currency_display"[\\s\\S]{0,300}?value="${value}" selected`).test(page.text));
}
res = await saveWholeForm({ currency_display: 'bogus' });
check('an invalid currency_display value is rejected', /must be one of: symbol, code/i.test(res.text));

console.log('\n── Settings · default theme');
for (const value of ['system', 'light', 'dark']) {
  await saveWholeForm({ reseller_webhook_url: '', currency_display: 'symbol', default_theme: value });
  page = await a.get('/admin/settings');
  check(`default_theme=${value} persisted and selected in the dropdown`,
    new RegExp(`name="default_theme"[\\s\\S]{0,300}?value="${value}" selected`).test(page.text));
}
res = await saveWholeForm({ default_theme: 'neon' });
check('an invalid default_theme value is rejected', /must be one of: system, light, dark/i.test(res.text));

console.log('\n── Settings · default_theme actually changes the public site');
await saveWholeForm({ reseller_webhook_url: '', currency_display: 'symbol', default_theme: 'dark' });
let pub = await new Client(BASE).get('/');
check('public homepage boots with the configured default theme', /var def = "dark"/.test(pub.text));

console.log('\n── Settings · currency_display actually changes rendered prices');
await saveWholeForm({ reseller_webhook_url: '', currency_display: 'code', default_theme: 'system' });
pub = await new Client(BASE).get('/services');
check('service prices render as CODE amount', /NGN\s*[\d,]+\.\d{2}/.test(pub.text));

console.log('\n── Settings · the saved site name reaches the public site');
await saveWholeForm({ reseller_webhook_url: '', currency_display: 'symbol', default_theme: 'system', site_name: 'Naija Panel' });
pub = await new Client(BASE).get('/pricing');
check('the renamed brand renders on a public page', pub.text.includes('Naija Panel'));

// Restore defaults so the shared dev environment stays clean for other checks.
await saveWholeForm({
  reseller_webhook_url: '', currency_display: 'symbol', default_theme: 'system',
  site_name: 'Windels Social Panel', site_tagline: 'Your trusted partner for Airtime, Data, Bills, Gift Cards & Crypto',
});

const failed = results.filter((x) => !x.ok);
console.log(`\n${results.length - failed.length}/${results.length} checks passed`);
process.exit(failed.length ? 1 : 0);
