/**
 * Render the intended wallet design from the running panel — mobile viewport,
 * the same world production runs in (base USD, pay NGN, wallet NGN ₦500,000
 * at 1,386.72).
 *
 *   LD_LIBRARY_PATH=/tmp/al2023/lib FONTCONFIG_PATH=/tmp/fonts \
 *     node wallet-design/render-wallet-design.mjs
 */
import fs from 'node:fs';
import path from 'node:path';
import { chromium } from 'playwright-core';
import sparticuz from '@sparticuz/chromium';

const BASE = process.env.BASE_URL || 'http://127.0.0.1:8080';
const OUT = 'wallet-design';
const PW = process.env.DEMO_PASSWORD || 'Wallet!Demo2026';

/* ---- Fraunces + Inter served locally (sandbox cannot reach Google) ------- */
const css = [
  '@fontsource/fraunces/500.css', '@fontsource/fraunces/600.css', '@fontsource/fraunces/700.css',
  '@fontsource/inter/400.css', '@fontsource/inter/500.css', '@fontsource/inter/600.css', '@fontsource/inter/700.css',
].map((p) => fs.readFileSync(path.join('node_modules', p), 'utf8'))
 .join('\n')
 .replace(/url\(\.\/files\//g, 'url(https://fonts.gstatic.com/files/');

const browser = await chromium.launch({
  executablePath: await sparticuz.executablePath(),
  args: sparticuz.args,
  headless: true,
});
const context = await browser.newContext({
  viewport: { width: 390, height: 844 },
  deviceScaleFactor: 2,
  isMobile: true,
  hasTouch: true,
  locale: 'en-US',
  timezoneId: 'UTC',
});
await context.route('https://fonts.gstatic.com/files/**', (route) => {
  const name = new URL(route.request().url()).pathname.split('/').pop();
  for (const pkg of ['fraunces', 'inter']) {
    const f = path.join('node_modules', '@fontsource', pkg, 'files', name);
    if (fs.existsSync(f)) return route.fulfill({ contentType: 'font/woff2', body: fs.readFileSync(f) });
  }
  return route.fulfill({ status: 404, body: '' });
});
await context.route('https://fonts.googleapis.com/**', (route) =>
  route.fulfill({ contentType: 'text/css; charset=utf-8', body: css }));

const page = await context.newPage();
const shot = async (name, target) => {
  if (target) await page.locator(target).first().screenshot({ path: path.join(OUT, name) });
  else await page.screenshot({ path: path.join(OUT, name), fullPage: true });
  console.log('saved', name);
};

/* ---- sign in as the seeded demo customer -------------------------------- */
await page.goto(`${BASE}/login`, { waitUntil: 'domcontentloaded' });
await page.fill('#identifier', 'demo');
await page.fill('#password', PW);
await Promise.all([
  page.waitForURL(/dashboard|login/, { timeout: 30000 }),
  page.click('button[type=submit]'),
]);
await page.waitForURL(/\/dashboard/, { timeout: 30000 });
await page.getByText('Wallet balance').first().waitFor({ timeout: 30000 });
console.log('signed in →', page.url());

/* ---- 1. Dashboard: the reference wallet card ---------------------------- */
await shot('render-1-dashboard.png');
await shot('render-1b-dashboard-wallet-card.png', '.ws-stat-card');

/* ---- 2. Add funds: today's rate card + balance -------------------------- */
await page.goto(`${BASE}/dashboard/add-funds`, { waitUntil: 'domcontentloaded' });
await page.getByText("Today's rate").first().waitFor({ timeout: 30000 });
await shot('render-2-add-funds.png');

/* ---- 3. Wallet transactions -------------------------------------------- */
await page.goto(`${BASE}/dashboard/transactions`, { waitUntil: 'domcontentloaded' });
await page.getByText('Wallet balance').first().waitFor({ timeout: 30000 });
await shot('render-3-wallet-transactions.png');

/* ---- 4. Electricity: the service page on the shared partial -------------- */
await page.goto(`${BASE}/dashboard/vtu/electricity`, { waitUntil: 'domcontentloaded' });
await page.getByText('Wallet balance').first().waitFor({ timeout: 30000 });
await shot('render-4-electricity.png');
await shot('render-4b-electricity-wallet.png', '.card');

await browser.close();
console.log('done');
