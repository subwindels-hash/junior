<?php defined('BASEPATH') OR exit('No direct script access allowed'); ?>
<div class="card">
  <h2 class="card-title">Cable TV</h2>
  <?php $this->load->view('dashboard/vtu/_tabs', array('tab'=>$tab,'tabs'=>$tabs)); ?>
  <?php $this->load->view('dashboard/vtu/_flash'); ?>

  <?php // The standard wallet block — identical to the Dashboard. ?>
  <?php $this->load->view('partials/wallet_balance', array(
      'wallet' => $wallet, 'size' => 'sm', 'label' => 'Wallet balance', 'badge' => true, 'hint' => true,
  )); ?>

  <?php if (empty($networks)): ?>
    <p class="muted">No cable providers are configured yet.</p>
  <?php else: ?>
  <form method="post" action="<?=site_url('dashboard/vtu/buy/cable')?>" id="vtu-cable-form">
    <input type="hidden" name="<?=$this->security->get_csrf_token_name()?>"
           value="<?=$this->security->get_csrf_hash()?>">
    <input type="hidden" name="form_token" value="<?=htmlspecialchars(uniqid('cb', true))?>">
    <input type="hidden" name="customer_name" id="customer_name" value="">

    <label class="label" for="network">Provider</label>
    <select class="select mb-4" id="network" name="network" required>
      <?php foreach ($networks as $n): ?>
        <option value="<?=htmlspecialchars($n->code)?>"<?=$selected_network === $n->code ? ' selected' : ''?>><?=htmlspecialchars($n->name)?></option>
      <?php endforeach; ?>
    </select>

    <label class="label" for="product">Package</label>
    <select class="select mb-4" id="product" name="product" required>
      <?php foreach ($products as $p): ?>
        <option value="<?=htmlspecialchars($p->code)?>">
          <?=htmlspecialchars($p->name)?>
          <?php if ($p->price !== null): ?> — <?=marvy_naira($p->price)?><?php endif; ?>
        </option>
      <?php endforeach; ?>
    </select>

    <label class="label" for="smartcard">Smartcard / IUC number</label>
    <div class="row mb-2" style="gap:.5rem;flex-wrap:wrap">
      <input class="input" id="smartcard" name="smartcard" inputmode="numeric" required style="flex:1;min-width:12rem">
      <button class="btn btn-secondary btn-sm" type="button" id="verify-smartcard-btn">Verify account</button>
    </div>
    <p class="muted text-xs mb-4" id="verify-smartcard-result">Check the account name before paying.</p>

    <label class="label" for="phone">Contact phone (optional)</label>
    <input class="input mb-4" id="phone" name="phone" inputmode="tel" placeholder="08031234567">

    <?php // Module 36: one code works on every purchase in the panel. ?>
    <label class="label" for="coupon_code_<?=$tab?>">Coupon code (optional)</label>
    <input class="input mb-4" id="coupon_code_<?=$tab?>" name="coupon_code" maxlength="32"
           autocomplete="off" style="text-transform:uppercase" placeholder="Promo code">

    <button class="btn btn-primary" type="submit">Pay subscription</button>
  </form>
  <?php endif; ?>
  <?php $this->load->view('dashboard/vtu/_dependent_products', array('service_type' => 'CABLE', 'tab' => $tab)); ?>
  <script <?=csp_nonce_attr()?>>
  (function () {
    'use strict';
    var btn = document.getElementById('verify-smartcard-btn');
    var form = document.getElementById('vtu-cable-form');
    var out = document.getElementById('verify-smartcard-result');
    var nameInput = document.getElementById('customer_name');
    var smartcard = document.getElementById('smartcard');
    var network = document.getElementById('network');
    if (!btn || !form || !out) return;
    var root = location.pathname.split('/dashboard/vtu/')[0];
    var verifyUrl = root + '/dashboard/vtu/verify';
    btn.addEventListener('click', function () {
      var card = (smartcard.value || '').trim();
      if (!card) { out.textContent = 'Enter a smartcard or IUC number first.'; return; }
      var csrf = form.querySelector('input[type="hidden"][name]:not([name="form_token"]):not([name="customer_name"])');
      var body = new URLSearchParams();
      body.set('service_type', 'CABLE');
      body.set('network', network.value);
      body.set('smartcard', card);
      if (csrf) body.set(csrf.name, csrf.value);
      btn.disabled = true;
      out.textContent = 'Verifying…';
      fetch(verifyUrl, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin',
        body: body.toString()
      }).then(function (r) { return r.json(); }).then(function (res) {
        if (res && res.ok && res.name) {
          if (nameInput) nameInput.value = res.name;
          out.textContent = 'Account verified: ' + res.name + (res.address ? ' (' + res.address + ')' : '');
        } else {
          if (nameInput) nameInput.value = '';
          out.textContent = (res && res.error) ? res.error : 'Could not verify smartcard number.';
        }
      }).catch(function () {
        out.textContent = 'Verification is unavailable right now.';
      }).finally(function () {
        btn.disabled = false;
      });
    });
  })();
  </script>
</div>
