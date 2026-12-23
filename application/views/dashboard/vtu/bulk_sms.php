<?php defined('BASEPATH') OR exit('No direct script access allowed');
$sms_product = !empty($products) ? $products[0] : null;
$sms_unit_price = ($sms_product && $sms_product->price !== null) ? (float)$sms_product->price : null;
?>
<div class="card">
  <h2 class="card-title">Bulk SMS</h2>
  <?php $this->load->view('dashboard/vtu/_tabs', array('tab'=>$tab,'tabs'=>$tabs)); ?>
  <?php $this->load->view('dashboard/vtu/_flash'); ?>

  <?php $this->load->view('partials/wallet_balance', array(
      'wallet' => $wallet, 'size' => 'sm', 'label' => 'Wallet balance', 'badge' => true, 'hint' => true,
  )); ?>

  <?php if (empty($networks) || !$sms_product || $sms_unit_price === null): ?>
    <p class="muted">Bulk SMS is currently unavailable. Please check back later.</p>
  <?php else: ?>
  <form method="post" action="<?=site_url('dashboard/vtu/buy/bulk-sms')?>" id="bulk-sms-form">
    <input type="hidden" name="<?=$this->security->get_csrf_token_name()?>"
           value="<?=$this->security->get_csrf_hash()?>">
    <input type="hidden" name="form_token" value="<?=htmlspecialchars(uniqid('sm', true))?>">
    <input type="hidden" name="network" value="<?=htmlspecialchars($selected_network ?: $networks[0]->code)?>">
    <input type="hidden" name="product" value="<?=htmlspecialchars($sms_product->code)?>">

    <p class="muted text-sm mb-4">
      Rate: <strong><?=marvy_naira($sms_product->price)?></strong> per SMS page per recipient.
    </p>

    <label class="label" for="sender_name">Sender ID (2–11 characters)</label>
    <input class="input mb-4" id="sender_name" name="sender_name" minlength="2" maxlength="11"
           placeholder="MYBRAND" required>

    <label class="label" for="subject">Subject (optional)</label>
    <input class="input mb-4" id="subject" name="subject" maxlength="64" placeholder="Campaign title">

    <label class="label" for="recipients">Recipients (comma or line separated, max 500)</label>
    <textarea class="input mb-2" id="recipients" name="recipients" rows="3"
              placeholder="08031230000, 08031230001" required></textarea>
    <p class="muted text-xs mb-4" id="sms-recipient-count">0 recipients detected</p>

    <label class="label" for="message">Message</label>
    <textarea class="input mb-2" id="message" name="message" rows="4" maxlength="918"
              placeholder="Write your SMS message…" required></textarea>
    <p class="muted text-xs mb-4" id="sms-estimate">0 characters · 0 pages · Estimated cost: ₦0.00</p>

    <label class="label" for="coupon_code_<?=$tab?>">Coupon code (optional)</label>
    <input class="input mb-4" id="coupon_code_<?=$tab?>" name="coupon_code" maxlength="32"
           autocomplete="off" style="text-transform:uppercase" placeholder="Promo code">

    <button class="btn btn-primary" type="submit">Send bulk SMS</button>
  </form>
  <script <?=csp_nonce_attr()?>>
  (function () {
    'use strict';
    var rec = document.getElementById('recipients');
    var msg = document.getElementById('message');
    var recOut = document.getElementById('sms-recipient-count');
    var estOut = document.getElementById('sms-estimate');
    var unitPrice = <?=json_encode($sms_unit_price)?>;
    if (!rec || !msg || !recOut || !estOut) return;
    function calc() {
      var raw = (rec.value || '').split(/[,\r\n;]+/);
      var seen = {}, count = 0;
      raw.forEach(function (p) {
        var n = p.trim().replace(/[\s\-()]/g, '');
        if (/^\+?\d{10,15}$/.test(n) && !seen[n]) { seen[n] = 1; count++; }
      });
      var text = (msg.value || '').trim();
      var unicode = /[^\x20-\x7E\r\n\t]/.test(text);
      var single = unicode ? 70 : 160, multi = unicode ? 67 : 153;
      var pages = text.length === 0 ? 0 : (text.length <= single ? 1 : Math.ceil(text.length / multi));
      var total = count * pages * unitPrice;
      recOut.textContent = count + ' valid unique recipient' + (count === 1 ? '' : 's') + ' (max 500)';
      estOut.textContent = text.length + ' chars · ' + pages + ' page' + (pages === 1 ? '' : 's') +
        (unicode ? ' (Unicode)' : '') + ' · Estimated cost: ₦' + total.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }
    rec.addEventListener('input', calc);
    msg.addEventListener('input', calc);
    calc();
  })();
  </script>
  <?php endif; ?>
</div>
