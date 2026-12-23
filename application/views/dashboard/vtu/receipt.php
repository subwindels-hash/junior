<?php defined('BASEPATH') OR exit('No direct script access allowed');
$badge = array(
  'SUCCESSFUL' => 'badge-success', 'PROCESSING' => 'badge-warning',
  'PENDING' => 'badge-warning', 'FAILED' => 'badge-error',
  'REFUNDED' => 'badge-muted', 'CANCELLED' => 'badge-muted',
);
$class = $badge[$tx->status] ?? 'badge-muted';
$extra = ($detail && !empty($detail->extra)) ? json_decode((string)$detail->extra, true) : array();
if (!is_array($extra)) $extra = array();
$is_pin_type = in_array(($tx->service_type ?? ''), array('EXAM_PIN', 'RECHARGE_PIN', 'DATA_PIN'), true);
?>
<div class="card">
  <div class="row justify-between" style="flex-wrap:wrap;gap:.75rem">
    <h2 class="card-title mb-0">Receipt</h2>
    <span class="badge <?=$class?>"><?=htmlspecialchars($tx->status)?></span>
  </div>

  <?php if (!empty($extra['pins_pending'])): ?>
    <div class="alert alert-info mt-4 text-sm">
      Your order was received by the provider and is awaiting PIN delivery. Support can attach or confirm the PINs shortly.
    </div>
  <?php endif; ?>

  <div class="overflow-x-auto mt-4">
    <table class="table">
      <tbody>
        <tr><th>Reference</th><td class="mono text-xs"><?=htmlspecialchars($tx->public_id)?></td></tr>
        <tr><th>Service</th><td><?=htmlspecialchars($tx->service_type)?></td></tr>
        <tr><th>Amount</th><td><strong><?=marvy_money($tx->amount)?></strong></td></tr>
        <?php if ($detail): ?>
          <tr><th>Recipient</th><td><?=htmlspecialchars($detail->recipient)?></td></tr>
          <?php if (!empty($detail->recipient_name)): ?>
            <tr><th>Name</th><td><?=htmlspecialchars($detail->recipient_name)?></td></tr>
          <?php endif; ?>
          <?php if (!empty($detail->token) && empty($extra['pins'])): ?>
            <tr><th><?=$is_pin_type ? 'PIN' : ($tx->service_type === 'VIRTUAL_CARD' ? 'Card' : 'Token')?></th>
                <td class="mono"><strong><?=htmlspecialchars($detail->token)?></strong></td></tr>
          <?php endif; ?>
          <?php if (!empty($detail->units)): ?>
            <tr><th>Units</th><td><?=htmlspecialchars($detail->units)?></td></tr>
          <?php endif; ?>
          <?php foreach (array(
              'quantity'        => 'Quantity',
              'plan_code'       => 'Plan code',
              'business_name'   => 'Business name',
              'sender_name'     => 'Sender ID',
              'subject'         => 'Subject',
              'recipient_count' => 'Recipients',
              'message_pages'   => 'SMS pages',
              'platform'        => 'Platform',
              'service'         => 'SMM service',
              'link'            => 'Target link',
              'provider'        => 'Bookmaker',
              'customer_id'     => 'Customer ID',
              'amount_funded'   => 'Amount funded',
              'surcharge'       => 'Surcharge',
              'card_ref'        => 'Card reference',
              'card_type'       => 'Card type',
              'masked_pan'      => 'Masked PAN',
              'expiry'          => 'Expiry',
              'card_holder'     => 'Cardholder',
              'initial_funding' => 'Initial funding',
              'creation_fee'    => 'Creation fee',
          ) as $ekey => $elabel): if (!isset($extra[$ekey]) || $extra[$ekey] === '' || !is_scalar($extra[$ekey])) continue; ?>
            <tr><th><?=htmlspecialchars($elabel)?></th>
                <td class="<?=in_array($ekey, array('card_ref','masked_pan','expiry','customer_id','plan_code'), true) ? 'mono' : ''?>">
                  <?php if (in_array($ekey, array('amount_funded','surcharge','initial_funding','creation_fee'), true) && is_numeric($extra[$ekey])): ?>
                    <?=marvy_naira($extra[$ekey])?>
                  <?php else: ?>
                    <?=htmlspecialchars((string)$extra[$ekey])?>
                  <?php endif; ?>
                </td></tr>
          <?php endforeach; ?>
        <?php endif; ?>
        <?php if (bccomp((string)$tx->refunded_amount, '0', 8) > 0): ?>
          <tr><th>Refunded</th><td><?=marvy_money($tx->refunded_amount)?></td></tr>
        <?php endif; ?>
        <?php if (!empty($tx->failure_reason)): ?>
          <tr><th>Reason</th><td><?=htmlspecialchars($tx->failure_reason)?></td></tr>
        <?php endif; ?>
        <tr><th>Date</th><td><?=htmlspecialchars($tx->created_at)?> UTC</td></tr>
      </tbody>
    </table>
  </div>

  <?php if (!empty($extra['pins']) && is_array($extra['pins'])): ?>
    <div class="mt-4">
      <h3 class="text-sm font-semibold mb-2">Issued PINs</h3>
      <div class="overflow-x-auto">
        <table class="table">
          <thead><tr><th>#</th><th>Serial</th><th>PIN</th></tr></thead>
          <tbody>
          <?php foreach ($extra['pins'] as $idx => $pin): if (!is_array($pin)) continue; ?>
            <tr>
              <td><?=(int)$idx + 1?></td>
              <td class="mono text-xs"><?=htmlspecialchars((string)($pin['serial'] ?? '—'))?></td>
              <td class="mono"><strong><?=htmlspecialchars((string)($pin['pin'] ?? ''))?></strong></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  <?php endif; ?>

  <?php if (in_array($tx->status, array('PENDING', 'PROCESSING'), true)): ?>
    <form method="post" action="<?=site_url('dashboard/vtu/recheck/'.$tx->public_id)?>" class="mt-4">
      <input type="hidden" name="<?=$this->security->get_csrf_token_name()?>"
             value="<?=$this->security->get_csrf_hash()?>">
      <p class="muted text-sm mb-2">Still settling with the provider? Ask for a fresh status now —
        if the provider reports a failure, your charge is refunded automatically.</p>
      <button class="btn btn-secondary btn-sm" type="submit">Check status now</button>
    </form>
  <?php endif; ?>

  <div class="row mt-4" style="gap:.5rem">
    <a class="btn btn-ghost btn-sm" href="<?=site_url('dashboard/vtu/history')?>">History</a>
    <a class="btn btn-primary btn-sm" href="<?=site_url('dashboard/vtu')?>">Buy again</a>
  </div>
</div>
