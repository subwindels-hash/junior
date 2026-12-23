<?php defined('BASEPATH') OR exit('No direct script access allowed'); ?>
<div class="card">
  <h2 class="card-title">Social media boost (SMM)</h2>
  <?php $this->load->view('dashboard/vtu/_tabs', array('tab'=>$tab,'tabs'=>$tabs)); ?>
  <?php $this->load->view('dashboard/vtu/_flash'); ?>

  <?php $this->load->view('partials/wallet_balance', array(
      'wallet' => $wallet, 'size' => 'sm', 'label' => 'Wallet balance', 'badge' => true, 'hint' => true,
  )); ?>

  <?php if (empty($networks)): ?>
    <p class="muted">No social media platforms are available right now.</p>
  <?php else: ?>
  <form method="post" action="<?=site_url('dashboard/vtu/buy/smm')?>" id="vtu-smm-form">
    <input type="hidden" name="<?=$this->security->get_csrf_token_name()?>"
           value="<?=$this->security->get_csrf_hash()?>">
    <input type="hidden" name="form_token" value="<?=htmlspecialchars(uniqid('ss', true))?>">

    <label class="label" for="network">Platform</label>
    <select class="select mb-4" id="network" name="network" required>
      <?php foreach ($networks as $n): ?>
        <option value="<?=htmlspecialchars($n->code)?>"<?=$selected_network === $n->code ? ' selected' : ''?>><?=htmlspecialchars($n->name)?></option>
      <?php endforeach; ?>
    </select>

    <?php if (empty($products)): ?>
      <p class="muted mb-4">This service is currently unavailable. Please check back later.</p>
    <?php endif; ?>

    <label class="label" for="product">Service (rate per 1,000)</label>
    <select class="select mb-4" id="product" name="product" required>
      <?php foreach ($products as $p): ?>
        <option value="<?=htmlspecialchars($p->code)?>" data-price="<?=htmlspecialchars((string)($p->price ?? ''))?>">
          <?=htmlspecialchars($p->name)?>
          <?php if ($p->price !== null): ?> — <?=marvy_naira($p->price)?> / 1,000<?php endif; ?>
        </option>
      <?php endforeach; ?>
    </select>

    <label class="label" for="link">Profile or post URL</label>
    <input class="input mb-4" id="link" name="link" type="url" maxlength="255"
           placeholder="https://instagram.com/myprofile" required>

    <label class="label" for="quantity">Quantity (10–100,000)</label>
    <input class="input mb-2" id="quantity" name="quantity" type="number"
           min="10" max="100000" value="100" required>
    <p class="muted text-xs mb-4" id="smm-estimate">Estimated total appears when a service is selected.</p>

    <label class="label" for="coupon_code_<?=$tab?>">Coupon code (optional)</label>
    <input class="input mb-4" id="coupon_code_<?=$tab?>" name="coupon_code" maxlength="32"
           autocomplete="off" style="text-transform:uppercase" placeholder="Promo code">

    <button class="btn btn-primary" type="submit" <?=empty($products) ? 'disabled' : ''?>>Place order</button>
  </form>
  <?php endif; ?>
  <?php $this->load->view('dashboard/vtu/_dependent_products', array('service_type' => 'SMM', 'tab' => $tab)); ?>
  <script <?=csp_nonce_attr()?>>
  (function () {
    'use strict';
    var product = document.getElementById('product');
    var qty = document.getElementById('quantity');
    var out = document.getElementById('smm-estimate');
    if (!product || !qty || !out) return;
    function calc() {
      var opt = product.options[product.selectedIndex];
      var rate = opt && opt.dataset.price ? parseFloat(opt.dataset.price) : NaN;
      var q = parseInt(qty.value, 10);
      if (isNaN(rate) || isNaN(q) || q < 1) {
        out.textContent = 'Estimated total appears when a service is selected.';
        return;
      }
      var total = (rate * q) / 1000;
      out.textContent = 'Estimated total: ₦' + total.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) +
        ' (' + q.toLocaleString('en-US') + ' units at ₦' + rate.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' / 1,000)';
    }
    product.addEventListener('change', calc);
    qty.addEventListener('input', calc);
    calc();
  })();
  </script>
</div>
