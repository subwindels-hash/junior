<?php defined('BASEPATH') OR exit('No direct script access allowed'); ?>
<div class="card">
  <h2 class="card-title">Exam PINs</h2>
  <?php $this->load->view('dashboard/vtu/_tabs', array('tab'=>$tab,'tabs'=>$tabs)); ?>
  <?php $this->load->view('dashboard/vtu/_flash'); ?>

  <?php // The standard wallet block — identical to the Dashboard. ?>
  <?php $this->load->view('partials/wallet_balance', array(
      'wallet' => $wallet, 'size' => 'sm', 'label' => 'Wallet balance', 'badge' => true, 'hint' => true,
  )); ?>

  <?php if (empty($networks)): ?>
    <p class="muted">No exam bodies are configured yet.</p>
  <?php else: ?>
  <form method="post" action="<?=site_url('dashboard/vtu/buy/education')?>">
    <input type="hidden" name="<?=$this->security->get_csrf_token_name()?>"
           value="<?=$this->security->get_csrf_hash()?>">
    <input type="hidden" name="form_token" value="<?=htmlspecialchars(uniqid('ed', true))?>">

    <label class="label" for="network">Exam body</label>
    <select class="select mb-4" id="network" name="network" required>
      <?php foreach ($networks as $n): ?>
        <option value="<?=htmlspecialchars($n->code)?>"<?=$selected_network === $n->code ? ' selected' : ''?>><?=htmlspecialchars($n->name)?></option>
      <?php endforeach; ?>
    </select>

    <label class="label" for="product">PIN type</label>
    <select class="select mb-4" id="product" name="product" required>
      <?php foreach ($products as $p): ?>
        <option value="<?=htmlspecialchars($p->code)?>" data-price="<?=htmlspecialchars((string)($p->price ?? ''))?>">
          <?=htmlspecialchars($p->name)?>
          <?php if ($p->price !== null): ?> — <?=marvy_naira($p->price)?><?php endif; ?>
        </option>
      <?php endforeach; ?>
    </select>

    <label class="label" for="quantity">Quantity</label>
    <input class="input mb-2" id="quantity" name="quantity" type="number"
           min="1" max="10" value="1" required>
    <p class="muted text-xs mb-4" id="education-estimate">Total charge appears when a PIN type is selected.</p>

    <label class="label" for="phone">Recipient phone (optional)</label>
    <input class="input mb-4" id="phone" name="phone" inputmode="tel"
           placeholder="08031234567">
    <?php // Module 36: one code works on every purchase in the panel. ?>
    <label class="label" for="coupon_code_<?=$tab?>">Coupon code (optional)</label>
    <input class="input mb-4" id="coupon_code_<?=$tab?>" name="coupon_code" maxlength="32"
           autocomplete="off" style="text-transform:uppercase" placeholder="Promo code">

    <button class="btn btn-primary" type="submit">Buy PIN</button>
  </form>
  <?php endif; ?>
  <?php $this->load->view('dashboard/vtu/_dependent_products', array('service_type' => 'EXAM_PIN', 'tab' => $tab)); ?>
  <script <?=csp_nonce_attr()?>>
  (function () {
    'use strict';
    var product = document.getElementById('product');
    var qty = document.getElementById('quantity');
    var out = document.getElementById('education-estimate');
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
