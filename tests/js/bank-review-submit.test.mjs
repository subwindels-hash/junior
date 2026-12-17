import { readFileSync } from 'node:fs';
import assert from 'node:assert/strict';
import { JSDOM } from 'jsdom';

const app = readFileSync('assets/js/app.js', 'utf8');
for (const file of ['application/views/admin/users/detail.php', 'application/views/admin/users/bank_reveal.php']) {
  const view = readFileSync(file, 'utf8');
  for (const action of ['VERIFY', 'REJECT', 'REQUEST_CORRECTION', 'REVOKE']) {
    assert.match(view, new RegExp(`name="action" value="${action}"`));
  }
}
const actions = ['VERIFY', 'REJECT', 'REQUEST_CORRECTION', 'REVOKE'];
const dom = new JSDOM(`<form><input name="fingerprint" value="abc"><input name="reason" value="reviewed">
  ${actions.map(a => `<button type="submit" name="action" value="${a}">${a}</button>`).join('')}</form>`,
  { url: 'https://example.test/', runScripts: 'outside-only' });
const w = dom.window;
w.fetch = async () => ({ ok: true, json: async () => ({}) });
w.eval(app);
w.document.dispatchEvent(new w.Event('DOMContentLoaded'));
const form = w.document.querySelector('form');
for (const [i, action] of actions.entries()) {
  const button = form.querySelectorAll('button')[i];
  const event = new w.SubmitEvent('submit', { bubbles: true, cancelable: true, submitter: button });
  assert.equal(form.dispatchEvent(event), true);
  assert.equal(button.disabled, true, 'the selected button is guarded');
  assert.deepEqual(new w.FormData(form).getAll('action'), [action], 'selected action survives disabling the submit button');
  const duplicate = new w.SubmitEvent('submit', { bubbles: true, cancelable: true, submitter: button });
  assert.equal(form.dispatchEvent(duplicate), false, 'duplicate submissions remain blocked');
  w.dispatchEvent(new w.PageTransitionEvent('pageshow', { persisted: true }));
  assert.equal(button.disabled, false);
  assert.deepEqual(new w.FormData(form).getAll('action'), [], 'restore removes the temporary field');
}
const noSubmitter = new w.SubmitEvent('submit', { bubbles: true, cancelable: true });
form.dispatchEvent(noSubmitter);
assert.equal(new w.FormData(form).has('action'), false, 'never infer an approval action');
w.dispatchEvent(new w.PageTransitionEvent('pageshow', { persisted: true }));
// A later listener can cancel submission; cleanup must allow a safe retry.
w.document.addEventListener('submit', e => e.preventDefault(), { once: true });
const button = form.querySelector('button');
form.dispatchEvent(new w.SubmitEvent('submit', { bubbles: true, cancelable: true, submitter: button }));
await Promise.resolve();
assert.equal(button.disabled, false);
assert.equal(new w.FormData(form).has('action'), false);
console.log('Bank review submit actions and duplicate guard passed');
