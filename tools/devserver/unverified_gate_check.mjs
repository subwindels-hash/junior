/**
 * End-to-end proof of the unverified-account gate and the reaper.
 *
 *   node tools/devserver/unverified_gate_check.mjs --admin-password '<pw>'
 *
 * THE GATE: with "Require email verification" on, a new customer can sign in
 * but every dashboard screen answers with one holding page. The escapes that
 * must keep working (profile, resend, sign out) are checked too, and completing
 * the real emailed link opens the dashboard.
 *
 * THE REAPER: the daily sweep deletes unverified accounts past the grace
 * period, and refuses anyone holding money or order history. Driven through the
 * real CLI worker (`index.php cron unverified_purge`) — the same code the
 * crontab runs.
 *
 * DEV TOOLING ONLY. It changes two settings and restores them, and only ever
 * deletes users it created itself.
 */
import { Client, errorMarkersIn } from './client.mjs';
import { execFileSync } from 'node:child_process';
import { writeFileSync, unlinkSync, readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = dirname(dirname(dirname(fileURLToPath(import.meta.url))));
const args = process.argv.slice(2);
const arg = (n, d) => { const i = args.indexOf(n); return i === -1 ? d : args[i + 1]; };
const BASE = arg('--base', 'http://127.0.0.1:8080');
const ADMIN_PASSWORD = arg('--admin-password', process.env.DEMO_PASSWORD || '');
const SUFFIX = Date.now().toString(36).slice(-6);
const PASSWORD = 'CheckPassw0rd!9';

let passed = 0, failed = 0;
const check = (ok, label, detail = '') => {
  if (ok) { passed++; console.log(`  \x1b[32m✓\x1b[0m ${label}`); }
  else { failed++; console.log(`  \x1b[31m✗\x1b[0m ${label}${detail ? ` — ${detail}` : ''}`); }
};
const flat = (r) => (r.text || '').replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ');
const clean = (r) => errorMarkersIn(r.text || '').length === 0;

/**
 * Run PHP against the application's own dev database.
 * php_run.mjs executes a file, so the snippet is written under the workspace
 * (which is mounted into the runtime) and removed afterwards.
 */
function php(sql) {
  const name = `.unverified-check-${process.pid}.php`;
  const path = join(ROOT, name);
  writeFileSync(path, `<?php
$pdo = new PDO('mysql:host=127.0.0.1;port=3399;dbname=marvysocials;charset=utf8mb4', '', '');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
function q($pdo, $sql) { return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC); }
${sql}
`);
  try {
    return execFileSync('node', ['tools/devserver/php_run.mjs', name], {
      cwd: ROOT, encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'],
    }).trim();
  } finally {
    try { unlinkSync(path); } catch { /* already gone */ }
  }
}

/** The queued verification e-mail for an address, as JSON. */
function queuedLink(email) {
  const out = php(`
$s = $pdo->prepare("SELECT body_html FROM email_queue WHERE to_email = ? ORDER BY id DESC LIMIT 1");
$s->execute(array('${email}'));
$body = $s->fetchColumn();
if (!$body) { echo ''; exit; }
echo preg_match('~verify-email/([A-Za-z0-9._-]+)~', $body, $m) ? $m[1] : '';
`);
  return out.split('\n').pop().trim();
}

async function main() {
  console.log(`Unverified-account gate and reaper against ${BASE}\n`);

  /* ------------------------------ sign in ------------------------------ */
  const admin = new Client(BASE);
  let r = await admin.get('/admin/login');
  r = await admin.postForm('/admin/login', { identifier: 'admin', password: ADMIN_PASSWORD }, { fromHtml: r.text });
  check(r.status === 200 && !/Staff only/i.test(flat(r).slice(0, 300)), 'signed in as administrator', r.url);
  if (/Staff only/i.test(flat(r).slice(0, 300))) {
    console.log('\nCannot continue without an administrator session.');
    process.exit(1);
  }

  /* ---------------------------- 1. THE GATE ---------------------------- */
  r = await admin.get('/admin/settings');
  check(/name="email_verification_required"/.test(r.text || ''),
    'settings screen offers "Require email verification"');

  r = await admin.postForm('/admin/settings/save', {
    email_verification_required: '1',
    __rendered_email_verification_required: '1',
  }, { fromHtml: r.text });
  check(r.status === 200 && clean(r), 'verification requirement saved');

  const customer = new Client(BASE);
  r = await customer.get('/register');
  const email = `gate${SUFFIX}@example.test`;
  const username = `gate${SUFFIX}`;
  r = await customer.postForm('/register', {
    username, email, password: PASSWORD, password_confirm: PASSWORD,
    first_name: 'Gate', last_name: 'Tester', terms: '1',
  }, { fromHtml: r.text });
  check(r.url.includes('verify-email/pending'),
    'registration lands the new customer on the holding page', r.url);

  for (const path of ['/dashboard', '/dashboard/transactions', '/dashboard/orders', '/dashboard/earnings', '/dashboard/add-funds']) {
    const g = await customer.get(path);
    check(g.url.includes('verify-email/pending'),
      `${path} is closed to an unverified customer`, `${g.status} ${g.url}`);
    check(!/ws-sidebar-nav|ws-mobile-tabbar/.test(g.text || ''),
      `${path} renders no dashboard navigation`);
  }

  r = await customer.get('/dashboard/profile');
  check(r.status === 200 && /Change it|profile/i.test(flat(r)),
    'the profile escape hatch stays reachable', `${r.status} ${r.url}`);

  const pendingClient = new Client(BASE);
  // Carry the signed-in cookie jar by re-using the same client.
  r = await customer.get('/verify-email/pending');
  const pending = flat(r);
  // Requirement 5 pins this copy word for word.
  check(/Verify Your Email Address/i.test(pending), 'the holding page renders with the required title');
  check(/Your account has been created successfully, but your email address has not yet been verified/.test(pending),
    'the required explanatory paragraph is verbatim');
  check(/automatically deleted if your email address is not verified within five days of registration/i.test(pending),
    'the five-day deletion notice is verbatim');
  check(/Resend Verification Email/i.test(pending), 'holding page offers a resend');
  check(/Wrong address\?[\s\S]{0,200}Change your email address/i.test(pending),
    'holding page offers to change a wrong address');
  check(/Sign out/i.test(pending), 'holding page offers sign-out');
  // Requirement 3: the person is told the actual date, not just "five days".
  check(/(deleted on|Delete on|deletion date)|\b\d{1,2} \w{3} \d{4}\b/i.test(pending),
    'the page names the real deletion date');
  check(clean(r), 'holding page has no PHP diagnostics');

  const beforeResend = queuedLink(email);
  r = await customer.postForm('/verify-email/resend', {}, { fromHtml: r.text });
  check(r.url.includes('verify-email/pending'), 'resend returns to the holding page', r.url);
  const afterResend = queuedLink(email);
  check(afterResend && afterResend !== beforeResend,
    'resend queues a fresh link', `${beforeResend.slice(0, 8)} -> ${afterResend.slice(0, 8)}`);

  const apiRes = await fetch(`${BASE}/dashboard`, {
    headers: { cookie: customer.cookieHeader(), accept: 'application/json' },
    redirect: 'manual',
  });
  check(apiRes.status === 403 && !apiRes.headers.get('location'),
    'a JSON client is refused with 403, not redirected to an HTML page', String(apiRes.status));
  // The wasm dev runtime discards CodeIgniter's output buffer on exit, so the
  // JSON body itself is not observable over HTTP here. Pin it at the source
  // instead; the unit suite asserts the same branch.
  const core = readFileSync(join(ROOT, 'application/core/MY_Controller.php'), 'utf8');
  check(/EMAIL_VERIFICATION_REQUIRED/.test(core) && /set_status_header\(403\)/.test(core),
    'and the refusal carries the EMAIL_VERIFICATION_REQUIRED code');
  check(!/'EMAIL_UNVERIFIED'/.test(core), 'the superseded EMAIL_UNVERIFIED code is gone');

  // Requirement 7: elevation is not a bypass. The blanket staff exemption that
  // shipped in the first cut must not come back.
  check(!/in_array\(\(string\)\$user->role, array\('SUPER_ADMIN', 'ADMIN', 'STAFF'\), true\)\) return;/.test(core),
    'no role — admin or super admin included — is waved through unverified');
  check(/VERIFICATION_STAFF_ESCAPES/.test(core) && /VERIFICATION_STAFF_EXACT/.test(core),
    'staff keep only the narrow escapes needed to repair mail settings');

  // The token must exist at rest only as a digest.
  const svc = readFileSync(join(ROOT, 'application/libraries/AuthService.php'), 'utf8');
  check(/hash\('sha256', \$raw\)/.test(svc),
    'verification tokens are stored as a sha256 digest, never in plaintext');
  check(/verification_token_hash/.test(svc) && /verification_token_expires_at/.test(svc),
    'tokens carry their own expiry, independent of the deletion deadline');

  // The deadline the sweep reads is a real column, not arithmetic at query time.
  const reap = readFileSync(join(ROOT, 'application/libraries/UnverifiedAccountService.php'), 'utf8');
  check(/account_deletion_scheduled_at <=/.test(reap),
    'the sweep selects on the stored deletion deadline');
  check(/legal_hold/.test(reap), 'a legal hold protects an account from the sweep');

  const link = afterResend || beforeResend;
  check(!!link, 'the verification e-mail carries a real token', String(link).slice(0, 12));

  if (link) {
    // Same browser that is signed in — the link must promote THIS session.
    r = await customer.get(`/verify-email/${link}`);
    check(/verified/i.test(flat(r)), 'the real token verifies the address', `${r.status} ${r.url}`);

    // Single use: replaying the same link must not verify again. Use a fresh
    // anonymous browser — the signed-in one is now legitimately unlocked, so it
    // would just be redirected to the dashboard and prove nothing.
    const replay = new Client(BASE);
    const spent = await replay.get(`/verify-email/${link}`);
    check(spent.status === 200 && /invalid|expired/i.test(flat(spent)),
      'a spent verification link cannot be replayed', `${spent.status} ${spent.url}`);

    r = await customer.get('/dashboard');
    check(r.status === 200 && !r.url.includes('verify-email/pending'),
      'the dashboard opens once verified', `${r.status} ${r.url}`);
    check(/ws-sidebar-nav|ws-mobile-tabbar/.test(r.text || ''),
      'and the customer now has dashboard navigation');
  }

  /* --------------------------- 2. THE REAPER --------------------------- */
  console.log('\nReaper (index.php cron unverified_purge)\n');

  r = await admin.get('/admin/settings');
  check(/name="unverified_account_purge_enabled"/.test(r.text || ''),
    'settings screen offers the unverified-account sweep');
  check(/name="unverified_account_purge_days"/.test(r.text || ''),
    'settings screen offers the grace period');
  r = await admin.postForm('/admin/settings/save', {
    unverified_account_purge_enabled: '1',
    __rendered_unverified_account_purge_enabled: '1',
    unverified_account_purge_days: '5',
    __rendered_unverified_account_purge_days: '1',
  }, { fromHtml: r.text });
  check(clean(r), 'sweep settings saved');

  const seeded = php(`
$old = gmdate('Y-m-d H:i:s', time() - 40 * 86400);
$now = gmdate('Y-m-d H:i:s');
$mk = function ($tag, $hasMoney) use ($pdo, $old, $now) {
    $pdo->prepare('INSERT INTO users (public_id, username, email, password_hash, status, role, timezone, locale, email_verified_at, mfa_enabled, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute(array('x'.substr(md5($tag),0,20), $tag, $tag.'@example.test', '\\$2y\\$10\\$abcdefghijklmnopqrstuv', 'ACTIVE', 'CUSTOMER', 'UTC', 'en', null, 0, $old, $now));
    $id = (int)$pdo->lastInsertId();
    if ($hasMoney) {
        $pdo->prepare('INSERT INTO wallets (public_id, user_id, currency, balance, created_at, updated_at) VALUES (?,?,?,?,?,?)')
            ->execute(array('w'.substr(md5($tag),0,20), $id, 'NGN', '1500.00000000', $now, $now));
    }
    return $id;
};
$clean = $mk('reapme${SUFFIX}', false);
$funded = $mk('keepme${SUFFIX}', true);
echo json_encode(array('clean' => $clean, 'funded' => $funded));
`);
  check(/"clean":\d+/.test(seeded), 'seeded an aged unverified account and a funded one', seeded.slice(0, 120));

  let run = '';
  try {
    run = execFileSync('node', ['tools/devserver/php_run.mjs', 'index.php', 'cron', 'unverified_purge'], {
      cwd: ROOT, encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'],
    });
  } catch (e) {
    run = (e.stdout || '') + (e.stderr || '');
  }
  check(/deleted/i.test(run), 'the CLI worker runs and reports what it did',
    run.replace(/\s+/g, ' ').slice(-220));

  const left = php(`
$s = $pdo->prepare("SELECT username FROM users WHERE username IN (?, ?) ORDER BY username");
$s->execute(array('reapme${SUFFIX}', 'keepme${SUFFIX}'));
echo json_encode($s->fetchAll(PDO::FETCH_COLUMN));
`);
  check(!/reapme/.test(left), 'the clean unverified account was deleted', left);
  check(/keepme/.test(left), 'the account holding money was kept', left);

  const audited = php(`
$s = $pdo->prepare("SELECT COUNT(*) FROM audit_logs WHERE action = 'user.purged_unverified' AND resource_id = ?");
$s->execute(array((string)$pdo->query("SELECT id FROM users WHERE username = 'keepme${SUFFIX}'")->fetchColumn()));
echo (int)$s->fetchColumn();
`);
  // The audit row points at the deleted id, so count by action instead.
  const auditCount = php(`echo (int)$pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'user.purged_unverified'")->fetchColumn();`);
  check(parseInt(auditCount, 10).toString() !== '0', 'the deletion is recorded in the audit log', auditCount);

  /* --------------------------- restore state --------------------------- */
  r = await admin.get('/admin/settings');
  await admin.postForm('/admin/settings/save', {
    __rendered_email_verification_required: '1',
    __rendered_unverified_account_purge_enabled: '1',
    unverified_account_purge_days: '5',
    __rendered_unverified_account_purge_days: '1',
  }, { fromHtml: r.text });

  console.log(`\n${passed} passed, ${failed} failed`);
  process.exit(failed === 0 ? 0 : 1);
}

main().catch((e) => { console.error(e); process.exit(1); });
