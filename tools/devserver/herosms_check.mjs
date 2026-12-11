/**
 * Disposable, offline HeroSMS HTTP integration check.
 *
 * Extracts the deployment ZIP, imports its SQL into the SQLite-backed devdb,
 * creates test users, and drives the real admin/customer controllers over HTTP.
 * The ONLY change to the extracted application is a test transport rewrite:
 * requests to the pinned HeroSMS host are sent to an in-process fake instead.
 * It never uses a real HeroSMS credential or makes a live vendor purchase.
 *
 *   bash tools/build_deployment_package.sh
 *   node tools/devserver/herosms_check.mjs
 *
 * This is useful end-to-end coverage, NOT proof of actual HeroSMS responses,
 * browser rendering on all browsers, or MySQL/InnoDB concurrent locking.
 */
import assert from 'node:assert/strict';
import { randomBytes } from 'node:crypto';
import { execFileSync, spawn } from 'node:child_process';
import fs from 'node:fs';
import http from 'node:http';
import net from 'node:net';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { DatabaseSync } from 'node:sqlite';
import { JSDOM } from 'jsdom';
import { Client, errorMarkersIn } from './client.mjs';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const ZIP = path.join(ROOT, 'application-deployment.zip');
const KEY = 'fake-herosms-' + randomBytes(16).toString('hex');
const PASSWORD = 'Disposable-' + randomBytes(12).toString('hex');
const TOKEN = randomBytes(32).toString('hex');
const children = [];
let count = 0;
let account;
let fake;
let dbFile;
let webLog = '';

function check(ok, label, detail = '') {
  assert.ok(ok, `${label}${detail ? ': ' + detail : ''}`);
  console.log('  ✓ ' + label);
  count++;
}
function checked(page, label) {
  check(page.status === 200 && errorMarkersIn(page.text).length === 0,
    label, `status=${page.status} url=${page.url} errors=${errorMarkersIn(page.text).join(',')}`);
  return page;
}
function flash(html) {
  return (html.match(/alert (?:alert-)?(?:success|error|danger|warning)[^>]*>([\s\S]{0,800}?)<\//)?.[1] || '')
    .replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim();
}
function query(sql, ...args) {
  const db = new DatabaseSync(dbFile, { readOnly: true });
  try { return db.prepare(sql).all(...args); } finally { db.close(); }
}
function wallet() {
  return Number(query("SELECT wallets.balance FROM wallets JOIN users ON users.id=wallets.user_id WHERE users.username='herocustomer'")[0]?.balance);
}
function transaction(publicId) {
  return query('SELECT * FROM service_transactions WHERE public_id=?', publicId)[0];
}
function number(txId) {
  return query('SELECT * FROM virtual_numbers WHERE service_transaction_id=?', txId)[0];
}
function child(args, log = false, env = process.env) {
  const p = spawn('node', args, { cwd: ROOT, env, stdio: ['ignore', 'pipe', 'pipe'] });
  children.push(p);
  const collect = (data) => { if (log) webLog += data.toString(); };
  p.stdout.on('data', collect); p.stderr.on('data', collect);
  return p;
}
async function freePort() {
  const server = net.createServer();
  await new Promise((resolve, reject) => server.once('error', reject).listen(0, '127.0.0.1', resolve));
  const port = server.address().port;
  await new Promise((resolve) => server.close(resolve));
  return port;
}
async function waitForPort(port, proc) {
  for (let i = 0; i < 80; i++) {
    if (proc.exitCode !== null) throw new Error(`process exited before listening; ${webLog.slice(-1500)}`);
    const ready = await new Promise((resolve) => {
      const s = net.connect(port, '127.0.0.1');
      s.once('connect', () => { s.destroy(); resolve(true); });
      s.once('error', () => resolve(false));
    });
    if (ready) return;
    await new Promise((resolve) => setTimeout(resolve, 150));
  }
  throw new Error(`port ${port} did not open; ${webLog.slice(-1500)}`);
}
function json(res, status, value) {
  res.writeHead(status, { 'content-type': 'application/json' });
  res.end(JSON.stringify(value));
}

/** A tiny documented-shape fake. State lives only inside this test process. */
function makeVendor() {
  const state = { mode: 'normal', offerMode: 'normal', activations: [], calls: [], invalid: [] };
  const server = http.createServer(async (req, res) => {
    try {
      const url = new URL(req.url, 'http://fake.test');
      let body = '';
      for await (const part of req) body += part;
      state.calls.push({ method: req.method, path: url.pathname, body });
      if (url.pathname === '/stubs/handler_api.php') {
        if (url.searchParams.get('api_key') !== KEY) return json(res, 401, 'BAD_KEY');
        if (url.searchParams.get('action') === 'getBalance') return json(res, 200, 'ACCESS_BALANCE:1000.00');
        if (url.searchParams.get('action') === 'getStatusV2') {
          const activation = state.activations.find((a) => a.id === url.searchParams.get('id'));
          return json(res, 200, activation && activation.closed ? 'STATUS_CANCEL' : 'STATUS_WAIT_CODE');
        }
        return json(res, 404, 'BAD_ACTION');
      }
      if (req.headers.authorization !== 'ApiKey ' + KEY) {
        state.invalid.push('REST request lacked the expected ApiKey header');
        return json(res, 401, { title: 'UNAUTHORIZED', details: 'bad test key' });
      }
      if (req.method === 'GET' && url.pathname === '/api/v1/activations/offers/sms') {
        const data = {};
        if (url.searchParams.get('countries') === '19' && state.offerMode !== 'empty') {
          if (state.offerMode !== 'unmatched') data.wa = { 19: { prices: { default: 0.12 }, counts: { total: 5 } } };
          if (state.offerMode === 'unmatched' || state.offerMode === 'mixed') {
            data.zz = { 19: { prices: { default: 0.30 }, counts: { total: 3 } } };
          }
        }
        return json(res, 200, { data, meta: { hasMore: false } });
      }
      if (req.method === 'POST' && url.pathname === '/api/v1/activations') {
        const request = JSON.parse(body);
        if (request.country !== 19 || request.service !== 'wa' || request.amount !== 1
            || request.verificationType !== 'sms' || request.maxPrice !== 0.3
            || !/^[a-zA-Z0-9_.@-]{1,36}$/.test(request.resellerUserId || '')) {
          state.invalid.push('purchase body did not contain the expected mapping, price cap, or reseller identifier');
          return json(res, 422, { title: 'BAD_REQUEST', details: 'invalid test purchase' });
        }
        if (state.mode === 'reject') return json(res, 422, { title: 'NO_NUMBERS', details: 'test stock rejection' });
        const activation = {
          id: String(123456780 + state.activations.length), phone: '2348012345678',
          country: 19, service: 'wa', operator: 'mtn', verificationType: 'sms', subtype: 1,
          price: 0.12, createdAt: new Date().toISOString(), expiredAt: new Date(Date.now() + 1200000).toISOString(),
          otpLast: null, otpTotalCount: 0, messages: [], closed: false,
        };
        if (state.mode === 'long') activation.expiredAt = new Date(Date.now() + 24 * 3600 * 1000).toISOString();
        state.activations.push(activation);
        if (state.mode === 'uncertain') return json(res, 500, { title: 'SERVER_ERROR', details: 'test lost response' });
        return json(res, 200, { data: [activation] });
      }
      if (req.method === 'GET' && url.pathname === '/api/v1/activations') {
        const data = state.activations.filter((a) => !a.closed && a.id === url.searchParams.get('search'));
        return json(res, 200, { data, meta: { page: 1, size: 25, total: data.length, hasMore: false } });
      }
      const match = url.pathname.match(/^\/api\/v1\/activations\/(\d+)(?:\/(otp|finish))?$/);
      if (match) {
        const activation = state.activations.find((a) => a.id === match[1]);
        if (!activation || activation.closed) return json(res, 404, { title: 'NOT_FOUND', details: 'not active' });
        if (req.method === 'GET' && match[2] === 'otp') {
          return json(res, 200, { data: activation.messages,
            meta: { page: 1, size: 25, total: activation.messages.length, hasMore: false } });
        }
        if (req.method === 'DELETE' && !match[2]) {
          if (activation.messages.length) return json(res, 422, { title: 'OTP_RECEIVED', details: 'already delivered' });
          activation.closed = true; res.writeHead(204); return res.end();
        }
        if (req.method === 'POST' && match[2] === 'finish') {
          activation.closed = true; res.writeHead(204); return res.end();
        }
      }
      state.invalid.push(`unexpected ${req.method} ${url.pathname}`);
      return json(res, 404, { title: 'NOT_FOUND', details: 'unexpected test endpoint' });
    } catch (error) {
      state.invalid.push(error.message);
      return json(res, 500, { title: 'SERVER_ERROR', details: 'fake test server failed' });
    }
  });
  return { server, state };
}

async function main() {
  check(fs.existsSync(ZIP), 'deployment ZIP exists');
  account = fs.mkdtempSync(path.join(os.tmpdir(), 'herosms-e2e-'));
  execFileSync('unzip', ['-q', ZIP, '-d', account]);
  dbFile = path.join(account, 'disposable.sqlite');
  fake = makeVendor();
  await new Promise((resolve, reject) => fake.server.once('error', reject).listen(0, '127.0.0.1', resolve));
  const fakePort = fake.server.address().port;
  const dbPort = await freePort();
  const webPort = await freePort();

  // Rewrite the transport ONLY in this extracted disposable copy. The real
  // adapter still validates and builds the official HTTPS URL and headers.
  const httpPath = path.join(account, 'application/libraries/SecureHttpClient.php');
  let source = fs.readFileSync(httpPath, 'utf8');
  const needle = 'public function request($method, $url, $data=null, $headers=array(), $options=array()){';
  check(source.split(needle).length === 2, 'test transport seam found exactly once');
  source = source.replace(needle, `${needle}\n        if (strpos((string)$url, 'https://hero-sms.com/') === 0) {\n            $url = 'http://127.0.0.1:${fakePort}/'.substr((string)$url, strlen('https://hero-sms.com/'));\n        }`);
  fs.writeFileSync(httpPath, source);

  const db = child([path.join(ROOT, 'tools/devdb/server.js'), '--port', String(dbPort), '--db', dbFile, '--fresh']);
  await waitForPort(dbPort, db);
  const out = execFileSync('node', [path.join(ROOT, 'tools/devdb/import_sql.cjs'), '--port', String(dbPort),
    '--file', path.join(account, 'database/marvysocials.sql')], { cwd: ROOT, encoding: 'utf8', timeout: 300000 });
  check(/failed:\s*0/.test(out), 'deployment SQL imports into an empty disposable database', out.slice(-500));
  check(query('SELECT * FROM users').length === 0, 'fresh package contains no default users');

  fs.writeFileSync(path.join(account, '.env'), [
    'CI_ENV=production', `VP_BASE_URL=http://127.0.0.1:${webPort}`,
    'VP_DB_DRIVER=pdo', 'VP_DB_HOST=127.0.0.1', `VP_DB_PORT=${dbPort}`, 'VP_DB_NAME=marvysocials',
    'VP_DB_USER=root', 'VP_DB_PASS=',
    `VP_DB_DSN=mysql:host=127.0.0.1;port=${dbPort};dbname=marvysocials;charset=utf8mb4`,
    'VP_DB_STRICT=inherit', 'VP_ENCRYPTION_KEY=' + randomBytes(32).toString('hex'),
    'VP_AUTH_SECRET=' + randomBytes(32).toString('hex'), `VP_SETUP_TOKEN=${TOKEN}`,
    // HTTP and private hosts are for this disposable local fake, not deployment settings.
    'VP_COOKIE_SECURE=false', 'HTTP_ALLOW_PRIVATE_HOSTS=true', 'HEROSMS_RATE_TO_BASE=1500',
    'CRON_AUTORUN=0', 'VP_DEBUG=false',
  ].join('\n') + '\n');
  const env = { ...process.env };
  for (const key of ['HEROSMS_API_KEY', 'VP_HEROSMS_API_KEY', 'HEROSMS_CURRENCY', 'VP_HEROSMS_CURRENCY',
    'HEROSMS_RATE_TO_BASE', 'VP_HEROSMS_RATE_TO_BASE', 'CI_ENV', 'APP_ENV', 'DEV_ABSOLUTE_URL']) delete env[key];
  const web = child([path.join(ROOT, 'tools/devserver/server.mjs'), '--port', String(webPort),
    '--host', '127.0.0.1', '--root', account, '--workers', '1'], true, env);
  await waitForPort(webPort, web);
  const base = `http://127.0.0.1:${webPort}`;
  const admin = new Client(base), customer = new Client(base), stranger = new Client(base);

  let page = checked(await admin.get('/setup'), 'first-admin setup renders');
  const setup = new URLSearchParams({ username: 'heroadmin', email: 'heroadmin@example.test', password: PASSWORD,
    password_confirm: PASSWORD, setup_token: TOKEN });
  const csrf = admin.csrfFrom(page.text);
  if (csrf) setup.append(csrf.name, csrf.value);
  let result = await admin.raw('/setup/admin', { method: 'POST',
    headers: { 'content-type': 'application/x-www-form-urlencoded', 'x-forwarded-proto': 'https' }, body: setup.toString() });
  check(result.status === 302 && /admin\/login/.test(result.headers.get('location') || ''), 'first admin created with setup token');
  await admin.get('/admin/login');
  result = await admin.postForm('/admin/login', { identifier: 'heroadmin', password: PASSWORD });
  check(/\/admin\/?$/.test(result.url), 'administrator signs in', result.url);
  await customer.get('/register');
  result = await customer.postForm('/register', { username: 'herocustomer', email: 'herocustomer@example.test',
    password: PASSWORD, password_confirm: PASSWORD, terms: '1' });
  check(/\/dashboard\/?$/.test(result.url), 'customer registers and signs in', result.url);

  console.log('\n── Public company and compliance pages');
  page = checked(await customer.get('/'), 'updated homepage renders');
  let publicText = new JSDOM(page.text).window.document.body.textContent;
  for (const label of ['Windels Social Panel - Airtime, Data, Bills, Gift Cards & Crypto, All In One Place',
    'Buy Airtime', 'Trade Gift Card', 'Buy Data']) {
    check(publicText.includes(label), `homepage contains ${label}`);
  }
  page = checked(await customer.get('/about'), 'About Us page renders');
  publicText = new JSDOM(page.text).window.document.body.textContent;
  for (const detail of ['Nigerian digital financial services platform', 'Ibadan, Oyo State, Nigeria',
    '8am - 10pm Daily', 'admin@windelssocialpanel.com']) {
    check(publicText.includes(detail), `About Us contains ${detail}`);
  }
  page = checked(await customer.get('/services'), 'Our Services page renders');
  publicText = new JSDOM(page.text).window.document.body.textContent;
  for (const label of ['Airtime Top-Up', 'Data Bundles', 'Utility Bills Payment',
    'Gift Card Trading', 'Cryptocurrency Exchange', 'Why choose us']) {
    check(publicText.includes(label), `Services page contains ${label}`);
  }
  for (const [url, label] of [['/contact', 'Contact Us'], ['/terms', 'Terms & Conditions'], ['/privacy', 'Privacy Policy']]) {
    page = checked(await customer.get(url), `${label} page renders`);
    publicText = new JSDOM(page.text).window.document.body.textContent;
    if (url === '/contact') check(publicText.includes('admin@windelssocialpanel.com'), 'Contact Us publishes the business email');
    check(publicText.includes('© 2026 Windels Social Panel. All Rights Reserved.'), `${label} includes the requested footer`);
  }

  console.log('\n── Provider setup and catalogue');
  page = checked(await admin.get('/admin/providers'), 'provider page renders');
  let doc = new JSDOM(page.text).window.document;
  check(!!doc.querySelector('a[href*="setup=herosms"]'), 'a visible HeroSMS setup link appears on the providers page');
  check(!!doc.querySelector('option[value="HEROSMS"]'), 'HeroSMS is also available in the generic provider picker');
  page = checked(await admin.get('/admin/providers?setup=herosms'), 'dedicated HeroSMS setup renders');
  doc = new JSDOM(page.text).window.document;
  let setupForm = doc.querySelector('form[data-herosms-setup]');
  check(!!setupForm && setupForm.elements.namedItem('api_type').value === 'HEROSMS'
      && setupForm.elements.namedItem('api_url').value === 'https://hero-sms.com/api/v1',
    'setup preselects the customer adapter and official API without JavaScript');
  const invalidSetup = Object.fromEntries(new doc.defaultView.FormData(setupForm).entries());
  invalidSetup.herosms_currency = 'USD';
  result = await admin.postForm('/admin/providers/create', invalidSetup, { fromHtml: page.text, follow: false });
  check(result.status === 302 && /setup=herosms/.test(result.headers.get('location') || ''),
    'setup validation returns to the dedicated form');
  page = checked(await admin.get(result.headers.get('location')), 'setup form returns after validation failure');
  check(/API key is required/.test(flash(page.text)) && query("SELECT * FROM providers WHERE api_type='HEROSMS'").length === 0,
    'a missing key is explained and does not create a provider', flash(page.text));
  doc = new JSDOM(page.text).window.document;
  setupForm = doc.querySelector('form[data-herosms-setup]');
  const missingCurrency = Object.fromEntries(new doc.defaultView.FormData(setupForm).entries());
  missingCurrency.api_key = KEY;
  result = await admin.postForm('/admin/providers/create', missingCurrency, { fromHtml: page.text, follow: false });
  page = checked(await admin.get(result.headers.get('location')), 'setup form returns after a missing currency');
  check(/Choose the HeroSMS account currency/.test(flash(page.text)) && !page.text.includes(KEY)
      && query("SELECT * FROM providers WHERE api_type='HEROSMS'").length === 0,
    'a missing currency is explained without echoing the supplied key', flash(page.text));
  doc = new JSDOM(page.text).window.document;
  setupForm = doc.querySelector('form[data-herosms-setup]');
  setupForm.elements.namedItem('name').value = 'HeroSMS offline test';
  setupForm.elements.namedItem('api_key').value = KEY;
  setupForm.elements.namedItem('herosms_currency').value = 'USD';
  check(setupForm.checkValidity(), 'the dedicated setup form passes browser validation');
  const setupFields = Object.fromEntries(new doc.defaultView.FormData(setupForm).entries());
  result = await admin.postForm('/admin/providers/create', setupFields, { fromHtml: page.text, follow: false });
  const providerId = (result.headers.get('location') || '').match(/admin\/providers\/([^/?#]+)/)?.[1];
  check(result.status === 302 && !!providerId, 'administrator creates a HeroSMS provider', `status=${result.status}`);
  const existing = checked(await admin.get('/admin/providers?q=HEROSMS'), 'existing HeroSMS connections can be searched');
  check(existing.text.includes('HeroSMS offline test') && existing.text.includes(`/admin/providers/${providerId}`),
    'the existing connection link leads back to the configured provider');
  const customerSetup = await customer.get('/admin/providers?setup=herosms');
  check(!customerSetup.text.includes('data-herosms-setup'), 'customers cannot access the staff-only setup form');
  page = checked(await admin.get(`/admin/providers/${providerId}`), 'provider detail renders');
  doc = new JSDOM(page.text).window.document;
  check(!!doc.querySelector('#herosms-next-steps') && !!doc.querySelector('a[href*="admin/catalogue/numbers"]'),
    'provider detail explains the remaining configuration and links to the number catalogue');
  const storedProvider = query('SELECT * FROM providers WHERE public_id=?', providerId)[0];
  check(!page.text.includes(KEY) && !String(storedProvider.api_key_encrypted).includes(KEY), 'customer key is neither echoed nor stored as plaintext');
  page = await admin.postForm(`/admin/providers/${providerId}/test`, {}, { fromHtml: page.text });
  check(/Connection OK/.test(flash(page.text)), 'balance test calls the fake compatibility API', flash(page.text));

  fake.state.offerMode = 'empty';
  page = await admin.postForm(`/admin/providers/${providerId}/sync`, {}, { fromHtml: page.text });
  doc = new JSDOM(page.text).window.document;
  check(/No number offers were imported or updated/.test(doc.querySelector('.alert-warning')?.textContent || '')
      && !doc.querySelector('.alert-success') && query("SELECT * FROM number_products WHERE code LIKE 'HEROSMS-%'").length === 0,
    'an empty sync warns instead of claiming a catalogue was populated');
  fake.state.offerMode = 'unmatched';
  page = await admin.postForm(`/admin/providers/${providerId}/sync`, {}, { fromHtml: page.text });
  doc = new JSDOM(page.text).window.document;
  check(/no matching panel service.*ZZ/.test(doc.querySelector('.alert-warning')?.textContent || ''),
    'unmapped offers are explained to the administrator');
  const emptyLog = query("SELECT * FROM provider_sync_logs WHERE provider_id=? ORDER BY id DESC LIMIT 1", storedProvider.id)[0];
  check(/no matching panel service/.test(emptyLog.message), 'the sync history keeps the explanation after the flash disappears');
  fake.state.offerMode = 'mixed';
  page = await admin.postForm(`/admin/providers/${providerId}/sync`, {}, { fromHtml: page.text });
  doc = new JSDOM(page.text).window.document;
  check(/Sync complete/.test(doc.querySelector('.alert-success')?.textContent || '')
      && /no matching panel service/.test(doc.querySelector('.alert-warning')?.textContent || ''),
    'a partial sync shows both imported and skipped-offer feedback');
  let product = query("SELECT * FROM number_products WHERE code='HEROSMS-WA'")[0];
  check(!!product && product.price === null && Number(product.is_active) === 0 && Number(product.provider_cost) === 180,
    'synced offer is inactive, unpriced and converted to base currency', JSON.stringify(product));
  let customerPage = checked(await customer.get('/dashboard/numbers?country=NG'), 'customer number catalogue renders before activation');
  check(!new JSDOM(customerPage.text).window.document.querySelector('option[value="WHATSAPP"]'),
    'customers cannot buy an unpriced, inactive import');
  page = checked(await admin.get(`/admin/catalogue/numbers/${product.public_id}`), 'synced product edit page renders');
  const dom = new JSDOM(page.text);
  const form = dom.window.document.querySelector(`form[action*="/admin/catalogue/numbers/${product.public_id}/update"]`);
  check(!!form && !form.querySelector('[name="name"]'), 'number form has no unused mandatory name field');
  form.querySelector('[name="price"]').value = '450';
  form.querySelector('[name="is_active"]').checked = true;
  const invalid = [...form.elements].filter((el) => el.willValidate && !el.checkValidity()).map((el) => el.name);
  check(form.checkValidity(), 'browser form validation allows the priced synced offer', invalid.join(','));
  const fields = Object.fromEntries(new dom.window.FormData(form).entries());
  page = await admin.postForm(`/admin/catalogue/numbers/${product.public_id}/update`, fields, { fromHtml: page.text });
  product = query("SELECT * FROM number_products WHERE code='HEROSMS-WA'")[0];
  check(/Saved\./.test(flash(page.text)) && Number(product.is_active) === 1 && Number(product.price) === 450,
    'administrator prices and activates the offer', flash(page.text));
  customerPage = checked(await customer.get('/dashboard/numbers?country=NG'), 'customer number catalogue renders after activation');
  check(!!new JSDOM(customerPage.text).window.document.querySelector('option[value="WHATSAPP"]'),
    'the priced, active offer becomes visible to the customer');

  const user = query("SELECT * FROM users WHERE username='herocustomer'")[0];
  page = checked(await admin.get(`/admin/customers/${user.public_id}`), 'customer administration page renders');
  const nonce = page.text.match(/name="nonce" value="([^"]*)"/)?.[1];
  check(!!nonce, 'wallet adjustment contains a nonce');
  page = await admin.postForm(`/admin/customers/${user.public_id}/adjust`,
    { direction: 'CREDIT', amount: '10000', reason: 'Offline integration test', nonce }, { fromHtml: page.text });
  check(wallet() === 10000, 'administrator funds the disposable customer wallet', flash(page.text));

  async function buy(token) {
    const start = checked(await customer.get('/dashboard/numbers?country=NG'), 'customer rental form renders');
    const post = await customer.postForm('/dashboard/numbers/rent',
      { country: 'NG', service: 'WHATSAPP', form_token: token }, { fromHtml: start.text, follow: false });
    const id = (post.headers.get('location') || '').match(/dashboard\/numbers\/([^/?#]+)/)?.[1];
    return { post, id, start };
  }
  const purchaseCalls = () => fake.state.calls.filter((c) => c.method === 'POST' && c.path === '/api/v1/activations').length;
  console.log('\n── Purchase, idempotency, OTP and completion');
  let bought = await buy('first-order');
  check(!!bought.id, 'customer purchase redirects to a reservation', `status=${bought.post.status}`);
  const firstId = bought.id;
  page = checked(await customer.get(`/dashboard/numbers/${firstId}`), 'reservation detail renders');
  check(page.text.includes('+2348012345678') && wallet() === 9550, 'number displayed and wallet charged once');
  const repeat = await customer.postForm('/dashboard/numbers/rent',
    { country: 'NG', service: 'WHATSAPP', form_token: 'first-order' }, { fromHtml: bought.start.text, follow: false });
  check((repeat.headers.get('location') || '').includes(firstId) && purchaseCalls() === 1 && wallet() === 9550,
    'duplicate submission neither charges nor buys twice');
  page = await customer.postForm(`/dashboard/numbers/${firstId}/check`, {}, { fromHtml: page.text });
  check(/No code yet/.test(flash(page.text)), 'empty inbox remains pending', flash(page.text));
  fake.state.activations[0].messages.push({ id: 'sms-17', smsCode: '471925', smsText: 'Your code is 471925',
    receivedAt: new Date().toISOString(), type: 'sms', phoneFrom: 'WhatsApp', service: 'wa' });
  page = await customer.postForm(`/dashboard/numbers/${firstId}/check`, {}, { fromHtml: page.text });
  let first = transaction(firstId);
  check(page.text.includes('471925') && first.status === 'SUCCESSFUL' && number(first.id).status === 'RECEIVED',
    'OTP is displayed and the sale settles');
  page = await customer.postForm(`/dashboard/numbers/${firstId}/check`, {}, { fromHtml: page.text });
  check(query('SELECT * FROM otp_messages WHERE virtual_number_id=?', number(first.id).id).length === 1,
    'repeated OTP polling stores the message once');
  const deletesBefore = fake.state.calls.filter((c) => c.method === 'DELETE').length;
  page = await customer.postForm(`/dashboard/numbers/${firstId}/cancel`, {}, { fromHtml: page.text });
  check(wallet() === 9550 && fake.state.calls.filter((c) => c.method === 'DELETE').length === deletesBefore,
    'a delivered code cannot be automatically cancelled or refunded');
  page = await customer.postForm(`/dashboard/numbers/${firstId}/release`, {}, { fromHtml: page.text });
  check(number(first.id).status === 'COMPLETED' && wallet() === 9550,
    'finishing a delivered activation does not refund it', flash(page.text));

  await stranger.get('/register');
  await stranger.postForm('/register', { username: 'herostranger', email: 'stranger@example.test',
    password: PASSWORD, password_confirm: PASSWORD, terms: '1' });
  const foreign = await stranger.get(`/dashboard/numbers/${firstId}`);
  check(foreign.status === 404 || foreign.status === 403, 'another customer cannot view this reservation', `status=${foreign.status}`);

  console.log('\n── Confirmed cancellation and explicit rejection');
  bought = await buy('cancel-order');
  check(!!bought.id && wallet() === 9100, 'second reservation debits its own price');
  page = checked(await customer.get(`/dashboard/numbers/${bought.id}`), 'second reservation renders');
  page = await customer.postForm(`/dashboard/numbers/${bought.id}/cancel`, {}, { fromHtml: page.text });
  const cancelled = transaction(bought.id);
  check(cancelled.status === 'CANCELLED' && number(cancelled.id).status === 'CANCELLED' && wallet() === 9550,
    'confirmed cancellation reverses the customer debit', flash(page.text));
  fake.state.mode = 'reject';
  const beforeReject = purchaseCalls();
  bought = await buy('reject-order');
  const rejected = query("SELECT * FROM service_transactions WHERE service_domain='NUMBER' ORDER BY id DESC LIMIT 1")[0];
  check(!bought.id && purchaseCalls() === beforeReject + 1 && rejected.status === 'FAILED' && wallet() === 9550,
    'an explicit vendor rejection is attempted once and refunded');

  console.log('\n── Unknown purchase outcome and staff reconciliation');
  fake.state.mode = 'uncertain';
  const beforeUnknown = purchaseCalls();
  bought = await buy('uncertain-order');
  check(!!bought.id && purchaseCalls() === beforeUnknown + 1 && wallet() === 9100,
    'unknown outcome remains charged for review and is not retried');
  const unknownId = bought.id;
  page = checked(await customer.get(`/dashboard/numbers/${unknownId}`), 'customer review page renders');
  check(/purchase is being checked/i.test(page.text), 'customer sees the reconciliation warning');
  let review = transaction(unknownId);
  check(review.status === 'PROCESSING' && !number(review.id).provider_order_id, 'unknown purchase stays unassigned');
  page = checked(await admin.get(`/admin/numbers/${unknownId}`), 'staff review page renders');
  check(/Verify and attach activation/.test(page.text), 'staff has a gated activation attachment form');
  const activationId = fake.state.activations.at(-1).id;
  page = await admin.postForm(`/admin/numbers/${unknownId}/reconcile`,
    { activation_id: activationId, reason: 'Matched the test purchase', identity_checked: '0' }, { fromHtml: page.text });
  check(!number(review.id).provider_order_id, 'attachment without staff confirmation is refused');
  page = await admin.postForm(`/admin/numbers/${unknownId}/reconcile`,
    { activation_id: activationId, reason: 'Matched the test purchase', identity_checked: '1' }, { fromHtml: page.text });
  review = transaction(unknownId);
  check(/Verified HeroSMS activation attached/.test(flash(page.text))
      && number(review.id).provider_order_id === activationId
      && query('SELECT * FROM number_activation_claims WHERE service_transaction_id=?', review.id).length === 1,
    'verified activation attaches with a durable claim', flash(page.text));
  page = checked(await customer.get(`/dashboard/numbers/${unknownId}`), 'reconciled customer reservation renders');
  check(page.text.includes('+2348012345678'), 'customer can see the attached number');

  console.log('\n── Worker, credential guard and staff refund');
  fake.state.activations.at(-1).messages.push({ id: 'sms-18', smsCode: '357911', smsText: 'Your code is 357911',
    receivedAt: new Date().toISOString(), type: 'sms', phoneFrom: 'WhatsApp', service: 'wa' });
  page = checked(await admin.get('/admin/cron'), 'cron administration page renders');
  page = await admin.postForm('/admin/cron/run', { job: 'numbers_status' }, { fromHtml: page.text });
  review = transaction(unknownId);
  check(/numbers_status: ok/i.test(page.text) && review.status === 'SUCCESSFUL'
      && number(review.id).status === 'RECEIVED', 'number worker polls and settles the recovered activation', flash(page.text));
  page = checked(await customer.get(`/dashboard/numbers/${unknownId}`), 'worker-updated reservation renders');
  check(page.text.includes('357911'), 'worker-delivered OTP is visible to the customer');

  page = checked(await admin.get(`/admin/providers/${providerId}`), 'provider detail still renders');
  page = await admin.postForm(`/admin/providers/${providerId}/credentials`, { api_url: 'https://hero-sms.com/api/v1',
    api_key: 'different-fake-key', herosms_currency: 'USD' }, { fromHtml: page.text });
  const afterProvider = query('SELECT * FROM providers WHERE public_id=?', providerId)[0];
  check(/unresolved purchases or live number reservations/i.test(flash(page.text))
      && afterProvider.api_key_encrypted === storedProvider.api_key_encrypted,
    'credential rotation is blocked while a delivered reservation is live', flash(page.text));

  bought = await buy('manual-refund-order');
  check(!!bought.id && wallet() === 8650, 'second unknown purchase stays under review');
  const refundTx = transaction(bought.id);
  page = checked(await admin.get(`/admin/numbers/${bought.id}`), 'manual refund review page renders');
  page = await admin.postForm(`/admin/numbers/${bought.id}/refund`,
    { reason: 'Vendor checked for the test', vendor_checked: '0' }, { fromHtml: page.text });
  check(transaction(bought.id).status === 'PROCESSING' && wallet() === 8650,
    'staff refund without vendor confirmation is refused');
  const deletes = fake.state.calls.filter((c) => c.method === 'DELETE').length;
  page = await admin.postForm(`/admin/numbers/${bought.id}/refund`,
    { reason: 'Vendor checked for the test', vendor_checked: '1' }, { fromHtml: page.text });
  check(transaction(bought.id).status === 'REFUNDED' && number(refundTx.id).status === 'REFUNDED'
      && wallet() === 9100 && fake.state.calls.filter((c) => c.method === 'DELETE').length === deletes
      && query("SELECT * FROM audit_logs WHERE action='numbers.refunded' AND resource_id=?", String(refundTx.id)).length === 1,
    'confirmed staff refund is audited and does not pretend to cancel upstream', flash(page.text));

  console.log('\n── Unsupported activation lifetime');
  fake.state.mode = 'long';
  const buysBeforeLong = fake.state.calls.filter((c) => c.method === 'POST' && c.path === '/api/v1/activations').length;
  bought = await buy('long-activation-order');
  const longTx = transaction(bought.id), longNumber = number(longTx.id);
  check(longTx.status === 'PROCESSING' && longNumber.msisdn === '' && wallet() === 8650
      && fake.state.calls.filter((c) => c.method === 'POST' && c.path === '/api/v1/activations').length === buysBeforeLong + 1,
    '24-hour activation is held for review without retry or automatic refund');
  check(query("SELECT * FROM provider_transactions WHERE service_transaction_id=? AND action='PURCHASE'", longTx.id)
      .some((row) => row.provider_reference === fake.state.activations.at(-1).id),
    'staff can see the retained vendor reference');

  check(fake.state.invalid.length === 0, 'all fake vendor requests matched the expected contract', fake.state.invalid.join('; '));
  console.log(`\nHeroSMS offline HTTP integration: ${count} checks passed`);
}

try {
  await main();
} catch (error) {
  console.error('\nHeroSMS offline HTTP integration failed:', error.message);
  if (webLog) console.error('Application log tail:\n' + webLog.slice(-2500));
  process.exitCode = 1;
} finally {
  for (const p of children) { try { p.kill('SIGKILL'); } catch { /* already exited */ } }
  if (fake) { fake.server.closeAllConnections(); fake.server.close(); }
  if (account) fs.rmSync(account, { recursive: true, force: true });
}
