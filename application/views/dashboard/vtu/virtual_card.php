<?php defined('BASEPATH') OR exit('No direct script access allowed');
$card_product = !empty($products) ? $products[0] : null;
$card_min = ($card_product && $card_product->min_amount !== null) ? max(2000, (float)$card_product->min_amount) : 2000;
$card_max = ($card_product && $card_product->max_amount !== null) ? min(200000, (float)$card_product->max_amount) : 200000;
$card_fee = ($card_product && $card_product->price !== null) ? (float)$card_product->price : 0.0;
?>
<div class="card">
  <h2 class="card-title">Virtual cards</h2>
  <?php $this->load->view('dashboard/vtu/_tabs', array('tab'=>$tab,'tabs'=>$tabs)); ?>
  <?php $this->load->view('dashboard/vtu/_flash'); ?>

  <?php $this->load->view('partials/wallet_balance', array(
      'wallet' => $wallet, 'size' => 'sm', 'label' => 'Wallet balance', 'badge' => true, 'hint' => true,
  )); ?>

  <?php if (empty($networks)): ?>
    <p class="muted">No virtual card options are available right now.</p>
  <?php else: ?>
  <form method="post" action="<?=site_url('dashboard/vtu/buy/virtual-card')?>" id="vtu-card-form">
    <input type="hidden" name="<?=$this->security->get_csrf_token_name()?>"
           value="<?=$this->security->get_csrf_hash()?>">
    <input type="hidden" name="form_token" value="<?=htmlspecialchars(uniqid('vc', true))?>">

    <label class="label" for="network">Card type</label>
    <select class="select mb-4" id="network" name="network" required>
      <?php foreach ($networks as $n): ?>
        <option value="<?=htmlspecialchars($n->code)?>"<?=$selected_network === $n->code ? ' selected' : ''?>><?=htmlspecialchars($n->name)?></option>
      <?php endforeach; ?>
    </select>

    <?php if (!$card_product): ?>
      <p class="muted mb-4">This card type is currently unavailable. Please check back later.</p>
    <?php else: ?>
      <p class="muted text-xs mb-4">
        Initial funding: <?=marvy_naira($card_min)?> – <?=marvy_naira($card_max)?>
        <?php if ($card_fee > 0): ?> · Creation fee: <?=marvy_naira($card_fee)?><?php endif; ?>
      </p>
    <?php endif; ?>

    <label class="label" for="card_holder">Cardholder name</label>
    <input class="input mb-4" id="card_holder" name="card_holder" minlength="2" maxlength="64"
           placeholder="John Doe" required>

    <label class="label" for="initial_funding">Initial funding (₦)</label>
    <input class="input mb-2" id="initial_funding" name="initial_funding" type="number"
           min="<?=htmlspecialchars((string)$card_min)?>" max="<?=htmlspecialchars((string)$card_max)?>" step="1" required>
    <p class="muted text-xs mb-4">
      Your receipt displays the card reference, masked PAN and expiry.
      <?=$card_fee > 0 ? 'A creation fee of '.marvy_naira($card_fee).' is added at checkout.' : ''?>
      <span id="card-total"></span>
    </p>

    <label class="label" for="coupon_code_<?=$tab?>">Coupon code (optional)</label>
    <input class="input mb-4" id="coupon_code_<?=$tab?>" name="coupon_code" maxlength="32"
           autocomplete="off" style="text-transform:uppercase" placeholder="Promo code">

    <button class="btn btn-primary" type="submit" <?=!$card_product ? 'disabled' : ''?>>Create virtual card</button>
  </form>
  <?php endif; ?>
  <script <?=csp_nonce_attr()?>>
  (function () {
    'use strict';
    var network = document.getElementById('network');
    if (!network) return;
    var root = location.pathname.split('/dashboard/vtu/')[0];
    network.addEventListener('change', function () {
      window.location.href = root + '/dashboard/vtu/virtual-card?network=' + encodeURIComponent(network.value);
    });
    var funding = document.getElementById('initial_funding');
    var totalOut = document.getElementById('card-total');
    var fee = <?=json_encode($card_fee)?>;
    if (!funding || !totalOut) return;
    function calc() {
      var value = parseFloat(funding.value);
      if (isNaN(value) || value <= 0) { totalOut.textContent = ''; return; }
      var total = value + fee;
      totalOut.textContent = ' Total charged: \u20A6' + total.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) +
        ' (\u20A6' + value.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' funding' +
        (fee > 0 ? ' + \u20A6' + fee.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' creation fee' : '') + ').';
    }
    funding.addEventListener('input', calc);
    calc();
  })();
  </script>
</div>
