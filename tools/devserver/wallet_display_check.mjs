/**
 * The platform-wide wallet display standard — acceptance checks.
 *
 * DEV TOOLING ONLY. The Dashboard wallet card is the master reference; every
 * other wallet surface renders the same partial
 * (`application/views/partials/wallet_balance.php`). Proven against the
 * running panel, for real:
 *
 *   1. every page prints the same standard block — Base/Pay badge, the
 *      balance in the wallet's own currency, the ≈ USD equivalent, the rate
 *      that produced it, and the availability hint;
 *   2. no page ever labels the naira balance with a dollar sign, and the
 *      equivalent agrees with the printed rate on every page;
 *   3. one purchase (VTU airtime through the MOCK provider) moves the
 *      balance by exactly the charged amount, and every page agrees on the
 *      new figure;
 *   4. replaying the same purchase (a double-click) cannot double-charge.
 *
 *   node tools/devserver/wallet_display_check.mjs
 *   node tools/devserver/wallet_display_check.mjs --base http://127.0.0.1:8081
 */
import { Client } from './client.mjs';

const argv = process.argv.slice(2);
const arg = (n, d) => (argv.indexOf(n) === -1 ? d : argv[argv.indexOf(n) + 1]);
const BASE = arg('--base', 'http://127.0.0.1:8080');

const results = [];
function check(label, ok, detail = '') {
  results.push({ label, ok: !!ok });
  console.log(`   ${ok ? '✓' : '✗'} ${label}${ok || !detail ? '' : `\n       ${detail}`}`);
}

/** Rendered text of a page: scripts/styles stripped, tags flattened. */
function strip(html) {
  return html
    .replace(/<script[\s\S]*?<\/script>/gi, ' ')
    .replace(/<style[\s\S]*?<\/style>/gi, ' ')
    .replace(/<[^>]+>/g, ' ')
    .replace(/&amp;/g, '&').replace(/&nbsp;/g, ' ').replace(/&#8358;/g, '₦')
    .replace(/\s+/g, ' ');
}

/**
 * The standard wallet block as rendered text, or null when the page does
 * not render it. Everything is anchored to the block's own label so an
 * unrelated ₦ figure elsewhere on the page (a price, a minimum) can never
 * be mistaken for the balance.
 */
function walletBlock(html, label = 'Wallet balance') {
  const text = strip(html);
  const idx = text.indexOf(label);
  if (idx === -1) return null;
  const seg = text.slice(idx, idx + 420);
  const grab = (re) => { const m = re.exec(seg); return m ? m[0] : null; };
  const money = (s) => (s === null ? null : parseFloat(String(s).replace(/[^\d.]/g, '')));
  const balance = grab(/(?:₦|\$)[\d,]+\.\d{2}/);
  const rate = grab(/\$[\d,]+\.\d{2}\s*=\s*₦[\d,]+\.\d{2}/);
  const equiv = grab(/≈\s*\$\s*[\d,]+\.\d{2}/);
  let rateValue = null;
  if (rate) {
    const m = /\$([\d,]+\.\d{2})\s*=\s*₦([\d,]+\.\d{2})/.exec(rate);
    if (m) rateValue = parseFloat(m[2].replace(/,/g, '')) / parseFloat(m[1].replace(/,/g, ''));
  }
  // The classic production bug: the naira figure wearing a dollar sign (or
  // the reverse) — the same digits labelled with the other currency.
  const digits = balance ? balance.replace(/[^\d]/g, '') : null;
  const mislabelled = digits !== null && (
    (balance.startsWith('₦') && seg.includes('$' + balance.replace('₦', ''))) ||
    (balance.startsWith('$') && seg.includes('₦' + balance.replace('$', '')))
  );
  return {
    badge: grab(/Base:\s*[A-Z]{3}(?:\s*·\s*Pay:\s*[A-Z]{3})?/),
    balance,
    balanceValue: money(balance),
    equiv,
    equivValue: money(equiv),
    rate,
    rateValue,
    hint: seg.includes('Available for orders and in-app purchases'),
    mislabelled,
    segment: seg.slice(0, 220),
  };
}

/** Pages that must render the standard block, and the label they anchor on. */
const PAGES = [
  ['/dashboard', 'Wallet balance'],
  ['/dashboard/vtu/airtime', 'Wallet balance'],
  ['/dashboard/vtu/data', 'Wallet balance'],
  ['/dashboard/vtu/cable', 'Wallet balance'],
  ['/dashboard/vtu/electricity', 'Wallet balance'],
  ['/dashboard/vtu/education', 'Wallet balance'],
  ['/dashboard/giftcards', 'Wallet balance'],
  ['/dashboard/identity', 'Wallet balance'],
  ['/dashboard/numbers', 'Wallet balance'],
  ['/dashboard/new-order', 'Wallet balance'],
  ['/dashboard/mass-order', 'Wallet balance'],
  ['/dashboard/transactions', 'Current balance'],
  ['/dashboard/add-funds', 'Wallet balance'],
];

/** Read the standard block from every page; assert one identical figure. */
async function assertStandard(client, expected, phase) {
  const blocks = [];
  for (const [path, label] of PAGES) {
    const page = await client.get(path);
    const block = walletBlock(page.text, label);
    blocks.push([path, block]);
    check(`${phase}: ${path} renders the standard block`,
      page.status === 200 && block !== null,
      block === null ? 'wallet block not found' : `status=${page.status}`);
    if (!block) continue;
    check(`${phase}: ${path} shows the Base/Pay badge`,
      block.badge !== null && block.badge === expected.badge,
      `badge=${block.badge} expected=${expected.badge}`);
    check(`${phase}: ${path} balance never wears the other currency's sign`,
      block.balance !== null && !block.mislabelled,
      `balance=${block.balance} mislabelled=${block.mislabelled}`);
    check(`${phase}: ${path} shows the equivalent and rate exactly when the reference does`,
      (block.equiv !== null) === (expected.equiv !== null) &&
      (block.rate !== null) === (expected.rate !== null),
      `equiv=${block.equiv} rate=${block.rate} reference equiv=${expected.equiv} rate=${expected.rate}`);
    if (expected.rateValue !== null) {
      check(`${phase}: ${path} equivalent agrees with the printed rate`,
        block.rateValue !== null && block.equivValue !== null &&
        Math.abs(block.balanceValue / block.rateValue - block.equivValue) < 0.01,
        `balance=${block.balanceValue} rate=${block.rateValue} equiv=${block.equivValue}`);
    }
    check(`${phase}: ${path} shows the availability hint`, block.hint === expected.hint,
      `hint=${block.hint} reference=${expected.hint}`);
    check(`${phase}: ${path} agrees on the balance`,
      block.balanceValue === expected.balanceValue,
      `balance=${block.balance} expected=${expected.balance}`);
  }
  return blocks;
}

/* ----------------------------- the run ---------------------------------- */

console.log('── Wallet standard · sign in as the seeded customer');
const c = new Client(BASE);
await c.get('/login');
const login = await c.postForm('/login', {
  identifier: 'demo',
  password: process.env.DEMO_PASSWORD || 'Wallet!Demo2026',
});
check('customer signed in', /dashboard/i.test(login.url), `at ${login.url}`);

console.log('\n── Wallet standard · every page renders the identical block');
const dash = await c.get('/dashboard');
const reference = walletBlock(dash.text);
check('the dashboard renders the standard block', reference !== null);
if (!reference) process.exit(1);
check('the reference carries badge, balance and hint',
  reference.badge !== null && reference.balance !== null && reference.hint,
  JSON.stringify(reference));
const before = reference.balanceValue;
check('the reference balance is a positive, signed figure',
  before !== null && before > 0 && /^[₦$]/.test(reference.balance),
  `balance=${reference.balance}`);

await assertStandard(c, reference, 'before purchase');

console.log('\n── Wallet standard · the admin dashboard float renders like the rest');
const adm = new Client(BASE);
await adm.get('/admin/login');
const aLogin = await adm.postForm('/admin/login', {
  identifier: 'admin',
  password: process.env.ADMIN_PASSWORD || 'Admin!Wallet2026',
});
check('admin signed in', /\/admin(?:\/|$)/.test(new URL(aLogin.url).pathname), `at ${aLogin.url}`);
const aDash = await adm.get('/admin/dashboard');
const float = walletBlock(aDash.text, 'Wallet float');
check('the admin dashboard renders the wallet float as a standard block', float !== null,
  aDash.status === 200 ? '' : `status=${aDash.status}`);
if (float) {
  // The float is a sum of customer wallets, which may be a different
  // currency from the base: it must wear the wallet's symbol (the classic
  // bug is the naira sum printed with the base's dollar sign) and carry
  // the same equivalent and rate as every other surface.
  check('the admin float is never the other currency’s symbol on the same digits',
    !float.mislabelled, float.segment);
  check('the admin float wears the same symbol as the wallet currency',
    float.balance !== null && reference.balance !== null && float.balance[0] === reference.balance[0],
    `float=${float.balance} reference=${reference.balance}`);
  check('the float covers every wallet, so it is at least the reference balance',
    float.balanceValue !== null && reference.balanceValue !== null && float.balanceValue >= reference.balanceValue,
    `float=${float.balanceValue} reference=${reference.balanceValue}`);
  check('the float shows an equivalent exactly when the reference does',
    (float.equiv !== null) === (reference.equiv !== null),
    `float=${float.equiv} reference=${reference.equiv}`);
  if (reference.rateValue !== null) {
    check('the float equivalent agrees with its printed rate',
      float.rateValue !== null && float.equivValue !== null &&
      Math.abs(float.balanceValue / float.rateValue - float.equivValue) < 0.01,
      `balance=${float.balanceValue} rate=${float.rateValue} equiv=${float.equivValue}`);
  }
}

console.log('\n── Wallet standard · a purchase moves the balance by the charge');
const airtime = await c.get('/dashboard/vtu/airtime');
const network = (/<option value="([^"]+)"/.exec(airtime.text) || [])[1];
const formToken = (/<input type="hidden" name="form_token" value="([^"]+)"/.exec(airtime.text) || [])[1];
check('the airtime form offers a network', !!network);
check('the airtime form carries a form token', !!formToken);

const CHARGE = 100;
let after = before;
if (network && formToken) {
  const bought = await c.postForm('/dashboard/vtu/buy/airtime', {
    network, msisdn: '08031234567', amount: String(CHARGE),
    coupon_code: '', form_token: formToken,
  }, { fromHtml: airtime.text });
  check('the purchase request is handled', bought.status === 200, `status=${bought.status}`);

  const dashAfter = await c.get('/dashboard');
  const paid = walletBlock(dashAfter.text);
  after = paid ? paid.balanceValue : null;
  // The authoritative deduction is the ledger row the customer can read on
  // the transactions page — the balance must move by exactly that figure
  // (the product may carry a discount, so the quoted charge is a ceiling).
  const txPage = await c.get('/dashboard/transactions');
  const debit = /−₦([\d,]+\.\d{2})/.exec(strip(txPage.text));
  const debitValue = debit ? parseFloat(debit[1].replace(/,/g, '')) : null;
  check('the ledger records the deduction', debitValue !== null && debitValue > 0,
    `debit=${debitValue}`);
  check('the balance drops by exactly the recorded deduction',
    after !== null && debitValue !== null && Math.abs((before - after) - debitValue) < 0.01,
    `before=${before} after=${after} ledger=${debitValue}`);
  check('the deduction never exceeds the quoted charge',
    debitValue !== null && debitValue > 0 && debitValue <= CHARGE,
    `debit=${debitValue} quoted=${CHARGE}`);

  console.log('\n── Wallet standard · every page agrees on the new balance');
  await assertStandard(c, paid, 'after purchase');

  const orders = await c.get('/dashboard/orders');
  check('the order is recorded', /PENDING|PROCESSING|COMPLETED|CANCELLED|FAILED/i.test(orders.text));

  // Replaying the SAME form (double-click / retry) must not charge twice.
  await c.postForm('/dashboard/vtu/buy/airtime', {
    network, msisdn: '08031234567', amount: String(CHARGE),
    coupon_code: '', form_token: formToken,
  }, { fromHtml: airtime.text });
  const dashReplay = await c.get('/dashboard');
  const replayed = walletBlock(dashReplay.text);
  check('replaying the purchase does not double-charge',
    replayed !== null && replayed.balanceValue === after,
    `after=${after} replay=${replayed ? replayed.balanceValue : null}`);
}

/* ------------------------------ summary --------------------------------- */
const failed = results.filter((r) => !r.ok).length;
console.log(`\n${results.length - failed}/${results.length} checks passed${failed ? ` — ${failed} FAILED` : ''}`);
process.exit(failed);
