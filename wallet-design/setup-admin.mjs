/** Create the first admin through the real /setup flow, then sign in. */
import { Client } from '../tools/devserver/client.mjs';

const BASE = process.env.BASE_URL || 'http://127.0.0.1:8080';
const token = process.env.VP_SETUP_TOKEN;
if (!token) throw new Error('VP_SETUP_TOKEN missing');

const c = new Client(BASE);
const page = await c.get('/setup/admin');
console.log('GET /setup/admin', page.status, page.url);
const r = await c.postForm('/setup/admin', {
  username: 'admin',
  email: 'admin@wallet-design.local',
  password: 'Admin!Wallet2026',
  password_confirm: 'Admin!Wallet2026',
  setup_token: token,
}, { fromHtml: page.text });
const fail = /invalid|denied|taken|must|error/i.test(r.text.replace(/<[^>]+>/g, ' '));
console.log('POST', r.status, r.url, fail ? 'FAIL' : 'OK');
if (fail) console.log(r.text.slice(0, 1500));
