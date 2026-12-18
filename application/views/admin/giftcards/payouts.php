<?php defined('BASEPATH') OR exit('No direct script access allowed');
$esc = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
$csrf = '<input type="hidden" name="'.$esc($this->security->get_csrf_token_name()).'" value="'.$esc($this->security->get_csrf_hash()).'">';
$has = function ($perm) use ($permissions) { return in_array('*', $permissions, true) || in_array($perm, $permissions, true); };
$can_send = $has('giftcards.refund') && $has('payouts.review');
$can_check = $has('giftcards.refund');
$rows = $listing['rows']; $users = $listing['users']; $sales = $listing['sales']; $accounts = $listing['accounts'];
?>
<div class="card stack">
  <div class="row justify-between"><h2 class="card-title">Gift-card bank payouts</h2>
    <a class="btn btn-ghost btn-sm" href="<?=site_url('admin/giftcards/sales')?>">Customer sales</a></div>
  <?php $this->load->view('dashboard/giftcards/_flash'); ?>
  <p class="text-sm">Gift-card sale proceeds are paid by <strong>bank transfer</strong> from your Prestmit partner NAIRA wallet — never as wallet credit.
    <strong>Sending moves real money.</strong> Check that the Prestmit-verified account name matches the customer before sending.
    You type the Prestmit account PIN (and 2FA code, if enabled) for every transfer; it is never stored.</p>
  <p class="text-sm muted">HELD means the trade settled but is not payable yet: below the ₦1,000 minimum, or without a usable captured account.
    Release a hold only to a verified account of that same customer, or record the bank transfer manually.
    SENDING means Prestmit's answer was unclear: do not pay it any other way until it is reconciled.
    RETURNED means Prestmit rejected the transfer and the money is back in the partner wallet.
    Amounts are whole naira; kobo from the sale stays with the business.</p>
  <?php if (empty($schema_ready)): ?><p role="alert"><strong>Database upgrade needed.</strong> Bank payouts need the database upgrade (migration 047). Run <code>php index.php migrate latest</code>, or import <code>database/upgrade-047-prestmit-payouts.sql</code> in phpMyAdmin after a backup.</p>
  <?php elseif (!$sending_enabled): ?><p role="status">Sending is disabled by the environment, dashboard control, or provider configuration. Status checks and manual resolutions remain available.</p><?php endif; ?>
  <div class="overflow-x-auto"><table class="table">
    <thead><tr><th>Payout / sale</th><th>Customer</th><th>Bank account</th><th>Amount</th><th>Status</th><th>Actions</th></tr></thead>
    <tbody><?php foreach ($rows as $row):
      $user = $users[(int)$row->user_id] ?? null; $sale = $sales[(int)$row->giftcard_sale_id] ?? null; $account = $accounts[(int)$row->bank_account_id] ?? null;
      $base = 'admin/giftcards/payouts/'.$row->public_id; ?>
    <tr>
      <td class="mono"><?=$esc($row->public_id)?><br><small><?=$esc($sale->public_id ?? '')?></small><br><small><?=$esc($sale->card_name ?? '')?></small></td>
      <td><?=$esc($user ? trim(($user->first_name ?? '').' '.($user->last_name ?? '')) : '')?><br><small><?=$esc($user->username ?? ('User #'.$row->user_id))?> · <?=$esc($user->email ?? '')?></small></td>
      <td><?=$esc($row->bank_label)?><br><strong><?=$esc($account->verified_name ?? 'Name unavailable')?></strong></td>
      <td class="mono"><?=marvy_money($row->amount, $row->currency)?></td>
      <td><?=$esc($row->status)?><?php if ($row->provider_status): ?><br><small>Prestmit: <?=$esc($row->provider_status)?></small><?php endif; ?>
        <?php if ($row->last_error): ?><br><small class="muted"><?=$esc($row->last_error)?></small><?php endif; ?>
        <?php if ($row->manual_reference): ?><br><small>Ref <?=$esc($row->manual_reference)?></small><?php endif; ?></td>
      <td class="stack">
        <?php if ($row->status === 'DUE' && $can_send && $sending_enabled): ?>
          <form method="post" action="<?=site_url($base.'/send')?>" class="stack" autocomplete="off"
                data-confirm="Send <?=$esc(marvy_money($row->amount, $row->currency))?> to <?=$esc($account->verified_name ?? 'this account')?>? This moves real money.">
            <?=$csrf?>
            <input class="input" type="password" name="pin" inputmode="numeric" pattern="[0-9]{4,8}" placeholder="Prestmit PIN" required autocomplete="off">
            <input class="input" type="text" name="two_fa" inputmode="numeric" pattern="[0-9]{6}" placeholder="2FA code (if enabled)" autocomplete="one-time-code">
            <label class="text-sm"><input type="checkbox" name="confirm" value="1" required> Name matches the customer</label>
            <button class="btn btn-primary btn-sm" type="submit" data-loading-text="Sending…">Send via Prestmit</button>
          </form>
        <?php endif; ?>
        <?php if (in_array($row->status, array('SENDING', 'PROCESSING'), true) && $can_check): ?>
          <form method="post" action="<?=site_url($base.'/check')?>"><?=$csrf?><button class="btn btn-secondary btn-sm" type="submit">Check status</button></form>
        <?php endif; ?>
        <?php if ($row->status === 'SENDING' && $row->provider_payout_id === null && $can_send): ?>
          <form method="post" action="<?=site_url($base.'/release')?>" data-confirm="Only continue if the Prestmit console shows NO payout for this request.">
            <?=$csrf?><label class="text-sm"><input type="checkbox" name="confirm" value="1" required> Prestmit console shows no such payout</label>
            <button class="btn btn-ghost btn-sm" type="submit">Release (not sent)</button></form>
        <?php endif; ?>
        <?php if ($row->status === 'RETURNED' && $can_send): ?>
          <form method="post" action="<?=site_url($base.'/requeue')?>"><?=$csrf?><button class="btn btn-ghost btn-sm" type="submit">Queue again</button></form>
        <?php endif; ?>
        <?php if ($row->status === 'HELD' && $can_send): ?>
          <form method="post" action="<?=site_url($base.'/release-hold')?>" class="stack" autocomplete="off"
                data-confirm="Release this hold to the selected verified account? This queues the payout for a real bank transfer to THAT account only.">
            <?=$csrf?>
            <?php $choices = $listing['user_accounts'][(int)$row->user_id] ?? array(); ?>
            <?php if (count($choices) > 0): ?>
              <label class="text-sm">Pay to
                <select class="select" name="bank_account_id" required>
                  <?php foreach ($choices as $candidate): ?>
                    <option value="<?=$esc($candidate->id)?>"<?=(int)$candidate->id === (int)$row->bank_account_id ? ' selected' : ''?>>
                      <?=$esc($candidate->bank_name.' •••• '.$candidate->account_last4.' — '.$candidate->verified_name)?></option>
                  <?php endforeach; ?>
                </select></label>
            <?php endif; ?>
            <button class="btn btn-secondary btn-sm" type="submit" data-loading-text="Releasing…">Release hold</button>
          </form>
        <?php endif; ?>
        <?php if (in_array($row->status, array('DUE', 'SENDING', 'PROCESSING', 'RETURNED', 'HELD'), true) && $can_send): ?>
          <details class="text-sm"><summary>Paid another way</summary>
            <form method="post" action="<?=site_url($base.'/manual')?>" class="stack" data-confirm="Record this payout as paid outside Prestmit? No money is sent.">
              <?=$csrf?><input class="input" name="reference" maxlength="128" placeholder="Bank transfer reference" required>
              <button class="btn btn-ghost btn-sm" type="submit">Mark paid manually</button></form>
          </details>
        <?php endif; ?>
      </td>
    </tr><?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="6">No bank payouts yet.</td></tr><?php endif; ?>
    </tbody></table></div>
  <div class="row">
    <?php if ($page > 1): ?><a class="btn btn-ghost btn-sm" href="<?=site_url('admin/giftcards/payouts?page='.($page-1))?>">Previous</a><?php endif; ?>
    <?php if ($page * 25 < $listing['total']): ?><a class="btn btn-ghost btn-sm" href="<?=site_url('admin/giftcards/payouts?page='.($page+1))?>">Next</a><?php endif; ?>
  </div>
</div>
