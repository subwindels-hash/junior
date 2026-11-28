<?php defined('BASEPATH') OR exit('No direct script access allowed');
$esc = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
$csrf = '<input type="hidden" name="'.$esc($this->security->get_csrf_token_name()).'" value="'.$esc($this->security->get_csrf_hash()).'">';
$base = 'admin/providers/'.rawurlencode($provider['public_id']).'/payouts';
?>
<div class="card stack">
  <div class="row justify-between"><h2 class="card-title">Prestmit treasury transfers</h2>
    <span class="row"><a class="btn btn-ghost btn-sm" href="<?=site_url('admin/providers/'.rawurlencode($provider['public_id']).'/treasury')?>">Treasury (read only)</a>
    <a class="btn btn-ghost btn-sm" href="<?=site_url('admin/providers/'.rawurlencode($provider['public_id']))?>">Provider details</a></span></div>
  <?php $this->load->view('dashboard/giftcards/_flash'); ?>
  <p><?=$esc($provider['name'])?> · <?=$esc($provider['environment'])?> · <?=$esc($provider['status'])?></p>
  <p class="text-sm">Move the business's own Prestmit partner NAIRA balance — your gift-card margin — to a bank account
    registered on your Prestmit profile. <strong>This moves real money.</strong> Money still owed to customers who chose
    bank payouts is held back automatically. You type the Prestmit account PIN (and 2FA code, if enabled) every time; it is never stored.</p>
  <p class="text-sm muted">Add or remove destination accounts in the Prestmit dashboard. Amounts are whole naira (minimum ₦1,000);
    Prestmit may deduct its own transfer fee. No local wallet or ledger balance changes.</p>
</div>
<div class="card stack mt-4">
  <h3 class="card-title">New transfer</h3>
  <?php if (empty($schema_ready)): ?><p role="alert"><strong>Database upgrade needed.</strong> Run <code>php index.php migrate latest</code>, or import <code>database/upgrade-047-prestmit-payouts.sql</code> in phpMyAdmin after a backup.</p>
  <?php elseif (!$enabled): ?><p role="status">Treasury transfers are disabled (PRESTMIT_TREASURY_PAYOUTS_ENABLED=false).</p>
  <?php elseif (!$can_send): ?><p role="status">You need the payouts.review permission to move money.</p>
  <?php elseif (empty($form['ok'])): ?><p role="status"><?=$esc($form['error'] ?? 'Transfers need an ACTIVE provider.')?></p>
  <?php else: ?>
  <dl class="grid md:grid-cols-3 gap-4">
    <div><dt>Partner balance</dt><dd class="mono"><?=marvy_money($form['balance'], 'NGN')?></dd></div>
    <div><dt>Owed to customers</dt><dd class="mono"><?=marvy_money($form['owed'], 'NGN')?></dd></div>
    <div><dt>Available to transfer</dt><dd class="mono"><strong><?=marvy_money($form['available'], 'NGN')?></strong></dd></div>
  </dl>
  <?php if (!$form['accounts']): ?><p role="status">No ACTIVE bank account is registered on this Prestmit profile.</p>
  <?php else: ?>
  <form method="post" action="<?=site_url($base.'/create')?>" class="stack" autocomplete="off"
        data-confirm="Transfer this amount from the Prestmit partner wallet? This moves real money.">
    <?=$csrf?>
    <label class="field"><span class="label">Destination (registered on Prestmit)</span>
      <select class="select" name="bank_account_id" required>
        <?php foreach ($form['accounts'] as $account): ?>
          <option value="<?=$esc($account['id'])?>"><?=$esc($account['bank'] ?? 'Bank')?> · <?=$esc($account['account_masked'])?></option>
        <?php endforeach; ?>
      </select></label>
    <label class="field"><span class="label">Amount (whole naira)</span>
      <input class="input mono" name="amount" type="number" min="1000" step="1" inputmode="numeric" required></label>
    <label class="field"><span class="label">Prestmit account PIN</span>
      <input class="input" type="password" name="pin" inputmode="numeric" pattern="[0-9]{4,8}" required autocomplete="off"></label>
    <label class="field"><span class="label">2FA code (leave blank if 2FA is off)</span>
      <input class="input" type="text" name="two_fa" inputmode="numeric" pattern="[0-9]{6}" autocomplete="one-time-code"></label>
    <label class="text-sm"><input type="checkbox" name="confirm" value="1" required> I authorise this transfer to the business's own account</label>
    <button class="btn btn-primary" type="submit" data-loading-text="Sending…">Transfer</button>
  </form>
  <?php endif; endif; ?>
</div>
<div class="card stack mt-4">
  <h3 class="card-title">Transfer history</h3>
  <div class="overflow-x-auto"><table class="table">
    <thead><tr><th>Reference</th><th>Destination</th><th>Amount</th><th>Status</th><th>Created</th><th></th></tr></thead>
    <tbody><?php foreach ($payouts as $row): ?><tr>
      <td class="mono"><?=$esc($row->public_id)?></td><td><?=$esc($row->bank_label)?></td>
      <td class="mono"><?=marvy_money($row->amount, $row->currency)?></td>
      <td><?=$esc($row->status)?><?php if ($row->provider_status): ?><br><small>Prestmit: <?=$esc($row->provider_status)?></small><?php endif; ?>
        <?php if ($row->last_error): ?><br><small class="muted"><?=$esc($row->last_error)?></small><?php endif; ?></td>
      <td><?=$esc($row->created_at)?></td>
      <td class="stack">
        <?php if (in_array($row->status, array('SENDING', 'PROCESSING'), true)): ?>
          <form method="post" action="<?=site_url($base.'/'.rawurlencode($row->public_id).'/check')?>"><?=$csrf?><button class="btn btn-secondary btn-sm" type="submit">Check status</button></form>
        <?php endif; ?>
        <?php if ($row->status === 'SENDING' && $row->provider_payout_id === null && $can_send): ?>
          <form method="post" action="<?=site_url($base.'/'.rawurlencode($row->public_id).'/release')?>" data-confirm="Only continue if the Prestmit console shows NO transfer for this request.">
            <?=$csrf?><label class="text-sm"><input type="checkbox" name="confirm" value="1" required> Prestmit shows no such transfer</label>
            <button class="btn btn-ghost btn-sm" type="submit">Mark not sent</button></form>
        <?php endif; ?>
      </td>
    </tr><?php endforeach; ?>
    <?php if (!$payouts): ?><tr><td colspan="6">No treasury transfers yet.</td></tr><?php endif; ?>
    </tbody></table></div>
  <div class="row">
    <?php if ($page > 1): ?><a class="btn btn-ghost btn-sm" href="<?=site_url($base.'?page='.($page-1))?>">Previous</a><?php endif; ?>
    <?php if ($page * 25 < $total): ?><a class="btn btn-ghost btn-sm" href="<?=site_url($base.'?page='.($page+1))?>">Next</a><?php endif; ?>
  </div>
</div>
