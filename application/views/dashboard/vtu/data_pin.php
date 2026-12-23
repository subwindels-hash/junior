<?php defined('BASEPATH') OR exit('No direct script access allowed'); ?>
<div class="card">
  <h2 class="card-title">Data PINs / vouchers</h2>
  <?php $this->load->view('dashboard/vtu/_tabs', array('tab'=>$tab,'tabs'=>$tabs)); ?>
  <?php $this->load->view('dashboard/vtu/_flash'); ?>

  <?php $this->load->view('partials/wallet_balance', array(
      'wallet' => $wallet, 'size' => 'sm', 'label' => 'Wallet balance', 'badge' => true, 'hint' => true,
  )); ?>

  <?php if (empty($networks)): ?>
    <p class="muted">No data PIN networks are available right now.</p>
  <?php else: ?>
  <form method="post" action="<?=site_url('dashboard/vtu/buy/data-pin')?>">
    <input type="hidden" name="<?=$this->security->get_csrf_token_name()?>"
           value="<?=$this->security->get_csrf_hash()?>">
    <input type="hidden" name="form_token" value="<?=htmlspecialchars(uniqid('dp', true))?>">

    <label class="label" for="network">Network</label>
    <select class="select mb-4" id="network" name="network" required>
      <?php foreach ($networks as $n): ?>
        <option value="<?=htmlspecialchars($n->code)?>"<?=$selected_network === $n->code ? ' selected' : ''?>><?=htmlspecialchars($n->name)?></option>
      <?php endforeach; ?>
    </select>

    <?php if (empty($products)): ?>
      <p class="muted mb-4">This service is currently unavailable. Please check back later.</p>
    <?php endif; ?>

    <label class="label" for="product">Data voucher plan</label>
    <select class="select mb-4" id="product" name="product" required>
      <?php foreach ($products as $p): ?>
        <option value="<?=htmlspecialchars($p->code)?>" data-price="<?=htmlspecialchars((string)($p->price ?? ''))?>">
          <?=htmlspecialchars($p->name)?>
          <?php if ($p->price !== null): ?> — <?=marvy_naira($p->price)?><?php endif; ?>
        </option>
      <?php endforeach; ?>
    </select>

    <label class="label" for="quantity">Quantity (1–20)</label>
    <input class="input mb-2" id="quantity" name="quantity" type="number"
           min="1" max="20" value="1" required>
    <p class="muted text-xs mb-4" id="datapin-estimate">Total charge appears when a PIN type is selected.</p>

    <label class="label" for="business_name">Business name on card (optional)</label>
    <input class="input mb-4" id="business_name" name="business_name" maxlength="64"
           placeholder="My Store">

    <label class="label" for="coupon_code_<?=$tab?>">Coupon code (optional)</label>
    <input class="input mb-4" id="coupon_code_<?=$tab?>" name="coupon_code" maxlength="32"
           autocomplete="off" style="text-transform:uppercase" placeholder="Promo code">

    <button class="btn btn-primary" type="submit" <?=empty($products) ? 'disabled' : ''?>>Buy data PINs</button>
  </form>
  <?php endif; ?>
  <?php $this->load->view('dashboard/vtu/_dependent_products', array('service_type' => 'DATA_PIN', 'tab' => $tab)); ?>
  <script <?=csp_nonce_attr()?>>
  (function () {
    'use strict';
    var product = document.getElementById('product');
    var qty = document.getElementById('quantity');
    var out = document.getElementById('datapin-estimate');
    if (!product || !qty || !out) return;
    function calc() {
      var opt = product.options[product.selectedIndex];
      var price = opt && opt.dataset.price ? parseFloat(opt.dataset.price) : NaN;
      var q = parseInt(qty.value, 10);
      if (isNaN(price) || isNaN(q) || q < 1) {
        out.textContent = 'Total charge appears when a PIN type is selected.';
        return;
      }
      var total = price * q;
      out.textContent = 'Total charge: \u20A6' + total.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) +
        ' (' + q + ' \u00D7 \u20A6' + price.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ')';
    }
    product.addEventListener('change', calc);
    qty.addEventListener('input', calc);
    calc();
  })();
  </script>
</div>
