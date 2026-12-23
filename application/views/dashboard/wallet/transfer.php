<?php defined('BASEPATH') OR exit('No direct script access allowed'); ?>
<div class="card">
  <h2 class="card-title">Send money to another customer</h2>
  <p class="muted text-sm mb-4">Move money from your wallet to another customer's wallet on this
    platform. The debit and the credit are recorded together on the ledger — the recipient is
    credited the moment you send.</p>

  <?php $this->load->view('partials/wallet_balance', array(
      'wallet' => $wallet, 'size' => 'sm', 'label' => 'Wallet balance', 'badge' => true, 'hint' => true,
  )); ?>

  <form method="post" action="<?=site_url('dashboard/wallet/transfer/send')?>" id="wallet-transfer-form">
    <input type="hidden" name="<?=$this->security->get_csrf_token_name()?>"
           value="<?=$this->security->get_csrf_hash()?>">
    <input type="hidden" name="form_token" value="<?=htmlspecialchars(uniqid('wt', true))?>">

    <label class="label" for="recipient">Recipient username, email or phone</label>
    <div class="row mb-2" style="gap:.5rem;flex-wrap:wrap">
      <input class="input" id="recipient" name="recipient" maxlength="254"
             placeholder="janedoe, jane@example.com or 0803…" required style="flex:1;min-width:14rem">
      <button class="btn btn-secondary btn-sm" type="button" id="lookup-recipient-btn">Find recipient</button>
    </div>
    <p class="muted text-xs mb-4" id="lookup-recipient-result">Find the recipient first so you can confirm
      you are sending to the right person.</p>

    <label class="label" for="amount">Amount (<?=htmlspecialchars(strtoupper((string)$base_currency))?>)</label>
    <input class="input mb-2" id="amount" name="amount" type="number" min="0.01" step="0.01"
           placeholder="1000" required>
    <p class="muted text-xs mb-4" id="transfer-summary">No transfer composed yet.</p>

    <label class="label" for="narration">Narration (optional)</label>
    <input class="input mb-4" id="narration" name="narration" maxlength="128"
           placeholder="Payment for services">

    <label class="row mb-4" style="gap:.5rem;align-items:flex-start">
      <input type="checkbox" id="confirm" name="confirm" value="1" required>
      <span>I confirm I want to send this amount to the recipient above. Transfers are credited
        immediately and cannot be reversed from here.</span>
    </label>

    <button class="btn btn-primary" type="submit">Send money</button>
  </form>
  <script <?=csp_nonce_attr()?>>
  (function () {
    'use strict';
    var form = document.getElementById('wallet-transfer-form');
    var btn = document.getElementById('lookup-recipient-btn');
    var out = document.getElementById('lookup-recipient-result');
    var summary = document.getElementById('transfer-summary');
    var recipient = document.getElementById('recipient');
    var amount = document.getElementById('amount');
    if (!form || !btn || !out || !summary || !recipient || !amount) return;
    var root = location.pathname.split('/dashboard/')[0];
    var lookupUrl = root + '/dashboard/wallet/transfer/lookup';
    var currency = <?=json_encode(strtoupper((string)$base_currency))?>;
    var foundName = '';

    function updateSummary() {
      var value = parseFloat(amount.value);
      if (!foundName || isNaN(value) || value <= 0) {
        summary.textContent = 'No transfer composed yet.';
        return;
      }
      summary.textContent = 'You will send ' + currency + value.toLocaleString('en-US', {
        minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' to ' + foundName + '.';
    }

    btn.addEventListener('click', function () {
      var id = (recipient.value || '').trim();
      foundName = '';
      updateSummary();
      if (!id) { out.textContent = 'Enter a username, email or phone number first.'; return; }
      var csrf = form.querySelector('input[type="hidden"][name]:not([name="form_token"])');
      var body = new URLSearchParams();
      body.set('recipient', id);
      if (csrf) body.set(csrf.name, csrf.value);
      btn.disabled = true;
      out.textContent = 'Finding…';
      fetch(lookupUrl, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin',
        body: body.toString()
      }).then(function (r) { return r.json(); }).then(function (res) {
        if (res && res.ok && res.username) {
          foundName = res.name ? res.name + ' (@' + res.username + ')' : '@' + res.username;
          out.textContent = 'Recipient found: ' + foundName + '.';
        } else {
          out.textContent = (res && res.error) ? res.error : 'Could not find that recipient.';
        }
        updateSummary();
      }).catch(function () {
        out.textContent = 'Recipient lookup is unavailable right now.';
      }).finally(function () {
        btn.disabled = false;
      });
    });

    amount.addEventListener('input', updateSummary);
  })();
  </script>
</div>
