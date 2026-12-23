<?php defined('BASEPATH') OR exit('No direct script access allowed'); ?>
<div class="card">
  <h2 class="card-title">Electricity</h2>
  <?php $this->load->view('dashboard/vtu/_tabs', array('tab'=>$tab,'tabs'=>$tabs)); ?>
  <?php $this->load->view('dashboard/vtu/_flash'); ?>

  <?php // The standard wallet block — identical to the Dashboard. ?>
  <?php $this->load->view('partials/wallet_balance', array(
      'wallet' => $wallet, 'size' => 'sm', 'label' => 'Wallet balance', 'badge' => true, 'hint' => true,
  )); ?>

  <?php if (empty($networks)): ?>
    <p class="muted">No distribution companies are configured yet.</p>
  <?php else: ?>
  <form method="post" action="<?=site_url('dashboard/vtu/buy/electricity')?>" id="vtu-electricity-form">
    <input type="hidden" name="<?=$this->security->get_csrf_token_name()?>"
           value="<?=$this->security->get_csrf_hash()?>">
    <input type="hidden" name="form_token" value="<?=htmlspecialchars(uniqid('el', true))?>">
    <input type="hidden" name="customer_name" id="customer_name" value="">

    <label class="label" for="network">Distribution company</label>
    <select class="select mb-4" id="network" name="network" required>
      <?php foreach ($networks as $n): ?>
        <option value="<?=htmlspecialchars($n->code)?>"><?=htmlspecialchars($n->name)?></option>
      <?php endforeach; ?>
    </select>

    <label class="label" for="meter_type">Meter type</label>
    <select class="select mb-4" id="meter_type" name="meter_type" required>
      <option value="PREPAID">Prepaid</option>
      <option value="POSTPAID">Postpaid</option>
    </select>

    <label class="label" for="meter">Meter number</label>
    <div class="row mb-2" style="gap:.5rem;flex-wrap:wrap">
      <input class="input" id="meter" name="meter" inputmode="numeric" required style="flex:1;min-width:12rem">
      <button class="btn btn-secondary btn-sm" type="button" id="verify-meter-btn">Verify meter</button>
    </div>
    <p class="muted text-xs mb-4" id="verify-meter-result">Verify the customer name on the meter before paying.</p>

    <label class="label" for="amount">Amount (₦)</label>
    <input class="input mb-2" id="amount" name="amount" type="number" min="500" step="1" required>
    <p class="muted text-xs mb-4">Prepaid tokens appear on your receipt as soon as the
      purchase completes.</p>

    <label class="label" for="phone">Contact phone (optional)</label>
    <input class="input mb-4" id="phone" name="phone" inputmode="tel" placeholder="08031234567">

    <?php // Module 36: one code works on every purchase in the panel. ?>
    <label class="label" for="coupon_code_<?=$tab?>">Coupon code (optional)</label>
    <input class="input mb-4" id="coupon_code_<?=$tab?>" name="coupon_code" maxlength="32"
           autocomplete="off" style="text-transform:uppercase" placeholder="Promo code">

    <button class="btn btn-primary" type="submit">Buy units</button>
  </form>
  <?php endif; ?>
  <script <?=csp_nonce_attr()?>>
  (function () {
    'use strict';
    var btn = document.getElementById('verify-meter-btn');
    var form = document.getElementById('vtu-electricity-form');
    var out = document.getElementById('verify-meter-result');
    var nameInput = document.getElementById('customer_name');
    var meter = document.getElementById('meter');
    var meterType = document.getElementById('meter_type');
    var network = document.getElementById('network');
    if (!btn || !form || !out) return;
    var root = location.pathname.split('/dashboard/vtu/')[0];
    var verifyUrl = root + '/dashboard/vtu/verify';
    btn.addEventListener('click', function () {
      var num = (meter.value || '').trim();
      if (!num) { out.textContent = 'Enter a meter number first.'; return; }
      var csrf = form.querySelector('input[type="hidden"][name]:not([name="form_token"]):not([name="customer_name"])');
      var body = new URLSearchParams();
      body.set('service_type', 'ELECTRICITY');
      body.set('network', network.value);
      body.set('meter', num);
      body.set('meter_type', meterType.value);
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
          out.textContent = 'Meter verified: ' + res.name + (res.address ? ' (' + res.address + ')' : '');
        } else {
          if (nameInput) nameInput.value = '';
          out.textContent = (res && res.error) ? res.error : 'Could not verify meter number.';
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
