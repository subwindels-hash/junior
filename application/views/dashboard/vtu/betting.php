<?php defined('BASEPATH') OR exit('No direct script access allowed');
$bet_product = !empty($products) ? $products[0] : null;
$bet_min = ($bet_product && $bet_product->min_amount !== null) ? max(100, (float)$bet_product->min_amount) : 100;
$bet_max = ($bet_product && $bet_product->max_amount !== null) ? min(100000, (float)$bet_product->max_amount) : 100000;
$bet_fee = ($bet_product && $bet_product->price !== null) ? (float)$bet_product->price : 0.0;
?>
<div class="card">
  <h2 class="card-title">Betting wallet funding</h2>
  <?php $this->load->view('dashboard/vtu/_tabs', array('tab'=>$tab,'tabs'=>$tabs)); ?>
  <?php $this->load->view('dashboard/vtu/_flash'); ?>

  <?php $this->load->view('partials/wallet_balance', array(
      'wallet' => $wallet, 'size' => 'sm', 'label' => 'Wallet balance', 'badge' => true, 'hint' => true,
  )); ?>

  <?php if (empty($networks)): ?>
    <p class="muted">No betting platforms are available right now.</p>
  <?php else: ?>
  <form method="post" action="<?=site_url('dashboard/vtu/buy/betting')?>" id="vtu-betting-form">
    <input type="hidden" name="<?=$this->security->get_csrf_token_name()?>"
           value="<?=$this->security->get_csrf_hash()?>">
    <input type="hidden" name="form_token" value="<?=htmlspecialchars(uniqid('bt', true))?>">

    <label class="label" for="network">Bookmaker</label>
    <select class="select mb-4" id="network" name="network" required>
      <?php foreach ($networks as $n): ?>
        <option value="<?=htmlspecialchars($n->code)?>"<?=$selected_network === $n->code ? ' selected' : ''?>><?=htmlspecialchars($n->name)?></option>
      <?php endforeach; ?>
    </select>

    <?php if (!$bet_product): ?>
      <p class="muted mb-4">This platform is currently unavailable. Please check back later.</p>
    <?php else: ?>
      <p class="muted text-xs mb-4">
        Limits: <?=marvy_naira($bet_min)?> – <?=marvy_naira($bet_max)?>
        <?php if ($bet_fee > 0): ?> · Service fee: <?=marvy_naira($bet_fee)?><?php endif; ?>
      </p>
    <?php endif; ?>

    <label class="label" for="customer_id">Customer ID / username</label>
    <input class="input mb-4" id="customer_id" name="customer_id" minlength="2" maxlength="64"
           placeholder="e.g. BET9JA_USER123" required>

    <label class="label" for="amount">Amount to fund (₦)</label>
    <input class="input mb-2" id="amount" name="amount" type="number"
           min="<?=htmlspecialchars((string)$bet_min)?>" max="<?=htmlspecialchars((string)$bet_max)?>" step="1" required>
    <p class="muted text-xs mb-4" id="betting-note">
      <?=$bet_fee > 0 ? 'A flat fee of '.marvy_naira($bet_fee).' is added at checkout.' : 'No extra service fee.'?>
      <span id="betting-total"></span>
    </p>

    <label class="label" for="coupon_code_<?=$tab?>">Coupon code (optional)</label>
    <input class="input mb-4" id="coupon_code_<?=$tab?>" name="coupon_code" maxlength="32"
           autocomplete="off" style="text-transform:uppercase" placeholder="Promo code">

    <button class="btn btn-primary" type="submit" <?=!$bet_product ? 'disabled' : ''?>>Fund betting wallet</button>
  </form>
  <?php endif; ?>
  <script <?=csp_nonce_attr()?>>
  (function () {
    'use strict';
    var network = document.getElementById('network');
    if (!network) return;
    var root = location.pathname.split('/dashboard/vtu/')[0];
    network.addEventListener('change', function () {
      window.location.href = root + '/dashboard/vtu/betting?network=' + encodeURIComponent(network.value);
    });
    var amount = document.getElementById('amount');
    var totalOut = document.getElementById('betting-total');
    var fee = <?=json_encode($bet_fee)?>;
    if (!amount || !totalOut) return;
    function calc() {
      var value = parseFloat(amount.value);
      if (isNaN(value) || value <= 0) { totalOut.textContent = ''; return; }
      var total = value + fee;
      totalOut.textContent = ' Total charged: \u20A6' + total.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) +
        ' (\u20A6' + value.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' to fund' +
        (fee > 0 ? ' + \u20A6' + fee.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' fee' : '') + ').';
    }
    amount.addEventListener('input', calc);
    calc();
  })();
  </script>
</div>
