<?php defined('BASEPATH') OR exit('No direct script access allowed');
$percent  = rtrim(rtrim(number_format((float)$stats['percent'], 4, '.', ''), '0'), '.');
$currency = marvy_base_currency();
?>
<?php if (empty($stats['enabled'])): ?>
  <div class="alert alert-warning">The referral program is currently paused. Existing commissions are unaffected.</div>
<?php endif; ?>

<div class="grid gap-6 lg:grid-cols-3 max-w-6xl">
  <div class="lg:col-span-2 stack" style="gap:1.5rem">

    <div class="card">
      <h2 class="card-title">Refer &amp; earn</h2>
      <p class="muted">Share your link. You earn <strong><?=htmlspecialchars($percent)?>%</strong> of every
        qualifying order placed by the people you refer<?=$stats['scope'] === 'FIRST_ORDER' ? ' (first order only)' : ', for life'?>.</p>

      <label class="field mt-4">
        <span class="label">Your referral link</span>
        <div class="row" style="gap:.5rem">
          <input class="input" id="ws-ref" value="<?=htmlspecialchars($link)?>" readonly data-select-on-click >
          <button class="btn btn-secondary" type="button"
                  data-copy="#ws-ref" data-copied-label="Copied">Copy</button>
        </div>
        <span class="hint">Referral code <span class="mono"><?=htmlspecialchars($code)?></span></span>
      </label>

      <div class="grid grid-3 mt-6">
        <div class="card">
          <div class="muted text-sm">Referred users</div>
          <div class="text-2xl font-bold"><?=number_format((int)$stats['referred'])?></div>
        </div>
        <div class="card">
          <div class="muted text-sm">Pending</div>
          <div class="text-2xl font-bold"><?=marvy_money($stats['pending'], $currency)?></div>
          <div class="hint">Clears after <?=(int)$stats['hold_hours']?>h</div>
        </div>
        <div class="card">
          <div class="muted text-sm">Paid out</div>
          <div class="text-2xl font-bold"><?=marvy_money($stats['paid'], $currency)?></div>
          <div class="hint"><a href="<?=site_url('dashboard/earnings')?>">Withdraw or convert →</a></div>
        </div>
      </div>
      <p class="hint mt-3">Lifetime earned: <strong><?=marvy_money($stats['earned'], $currency)?></strong></p>
    </div>

    <div class="card">
      <div class="row justify-between" style="align-items:flex-start">
        <h3 class="card-title mb-0">Recent commissions</h3>
        <a class="btn btn-ghost btn-sm" href="<?=site_url('dashboard/referrals/commissions')?>">View all →</a>
      </div>
      <?php if (empty($stats['commissions'])): ?>
        <?php $this->load->view('partials/empty_state', array(
            'icon'  => 'users',
            'title' => 'No commissions yet',
            'body'  => 'Commissions appear here once a referred customer\'s first order completes.',
        )); ?>
      <?php else: ?>
      <div class="overflow-x-auto mt-3">
        <table class="table">
          <thead><tr><th>Date</th><th>Referred</th><th>Order</th><th>Status</th><th class="text-right">Amount</th></tr></thead>
          <tbody>
          <?php foreach ($stats['commissions'] as $c): ?>
            <tr>
              <td class="text-xs muted whitespace-nowrap"><?=date('M j, Y', strtotime($c->created_at))?></td>
              <td><?=htmlspecialchars($c->referred_username ?? '—')?></td>
              <td class="mono text-xs"><?=$c->order_public_id ? htmlspecialchars(substr($c->order_public_id, 0, 10)).'…' : '—'?></td>
              <td><span class="badge <?=$c->status === 'PAID' ? 'badge-success' : ($c->status === 'PENDING' ? 'badge-warning' : 'badge-default')?>"><?=htmlspecialchars($c->status)?></span></td>
              <td class="text-right mono font-semibold"><?=marvy_money($c->amount, $c->currency)?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>
    </div>

    <div class="card">
      <h3 class="card-title">Your referrals</h3>
      <?php if (empty($stats['referrals'])): ?>
        <p class="muted mt-3">Nobody has signed up with your link yet.</p>
      <?php else: ?>
      <div class="overflow-x-auto mt-3">
        <table class="table">
          <thead><tr><th>User</th><th>Joined</th><th class="text-right">Pending</th><th class="text-right">Earned</th></tr></thead>
          <tbody>
          <?php foreach ($stats['referrals'] as $r): ?>
            <tr>
              <td><?=htmlspecialchars($r->username)?></td>
              <td class="text-xs muted"><?=date('M j, Y', strtotime($r->joined_at ?? $r->created_at))?></td>
              <td class="text-right mono muted"><?=marvy_money($r->pending ?? '0', $currency)?></td>
              <td class="text-right mono font-semibold"><?=marvy_money($r->earned ?? '0', $currency)?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>
    </div>
  </div>

  <aside class="stack" style="gap:1.5rem">
    <div class="card" id="payout-account">
      <h3 class="card-title">Payout account</h3>
      <?php
        $payout_account = $payout_account ?? null;
        $can_verify_bank = !empty($can_verify_bank);
        $payouts_enabled = !empty($payouts_enabled);
        $banks = $banks ?? null;
        $esc = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
      ?>
      <?php if ($payout_account): ?>
        <p class="text-sm" style="margin:0 0 .5rem">
          <strong><?=$esc($payout_account->bank_name)?> •••• <?=$esc($payout_account->account_last4)?></strong><br>
          <span class="muted"><?=$esc($payout_account->verified_name)?></span>
          <span class="badge badge-success">Verified</span>
        </p>
        <p class="text-xs muted" style="margin:0 0 .75rem">Affiliate commissions are released to your Earnings balance. Withdraw to this bank account from <a href="<?=site_url('dashboard/earnings#withdraw')?>">Earnings</a>. The same account receives gift-card trade payouts — update it any time on <a href="<?=site_url('dashboard/payout-account')?>">Payout account</a>.</p>
        <?php if ($can_verify_bank && $this->input->get('change_bank') !== '1'): ?>
          <a class="btn btn-ghost btn-sm" href="<?=site_url('dashboard/referrals?change_bank=1#payout-account')?>">Change account</a>
        <?php endif; ?>
      <?php elseif (!empty($saved_bank_details)): ?>
        <p class="text-sm" style="margin:0 0 .5rem" data-saved-payout-account>
          <strong><?=$esc($saved_bank_details['bank_name'])?> •••• <?=$esc($saved_bank_details['last4'])?></strong><br>
          <span class="muted"><?=$esc($saved_bank_details['account_name'])?></span>
          <span class="badge badge-warning">not bank-verified</span>
        </p>
        <p class="text-xs muted" style="margin:0 0 .75rem">Affiliate commissions are released to your Earnings balance; a withdrawal is paid to this account after staff confirm the name with your bank. Change it on <a href="<?=site_url('dashboard/payout-account?change=1#change-account')?>">Payout account</a>.</p>
      <?php else: ?>
        <p class="text-sm muted" style="margin:0 0 .75rem">Add a bank account so you can withdraw your affiliate earnings to your bank.</p>
        <?php if (!$can_verify_bank): ?>
          <p class="text-xs muted" style="margin:0">See <a href="<?=site_url('dashboard/payout-account')?>">Payout account</a> to save where your commissions should be paid.</p>
        <?php endif; ?>
      <?php endif; ?>

      <?php if ($can_verify_bank && (!$payout_account || $this->input->get('change_bank') === '1')): ?>
      <div class="<?=$payout_account ? 'mt-3 ' : ''?>stack">
        <h4 style="font-size:.9rem;font-weight:600"><?=$payout_account ? 'Change your payout bank account' : 'Add your payout bank account'?></h4>
        <?php $banks_list = (is_array($banks) && !empty($banks['ok']) && is_array($banks['banks'] ?? null)) ? $banks['banks'] : null; ?>
        <?php if ($banks_list === null): ?>
          <p class="text-sm" role="status"><?=$esc((is_array($banks) && isset($banks['error'])) ? $banks['error'] : 'The bank list is unavailable right now. Please try again later.')?></p>
        <?php else: ?>
        <form method="post" action="<?=site_url('dashboard/earnings/bank')?>" class="stack" autocomplete="off">
          <input type="hidden" name="<?=htmlspecialchars($this->security->get_csrf_token_name())?>" value="<?=htmlspecialchars($this->security->get_csrf_hash())?>" readonly>
          <input type="hidden" name="return_to" value="dashboard/referrals#payout-account">
          <label class="field"><span class="label">Bank</span>
            <select class="select" name="bank_id" required>
              <option value="">Choose your bank</option>
              <?php foreach ($banks_list as $bank): if (empty($bank['available'])) continue; ?>
                <option value="<?=$esc($bank['id'])?>"><?=$esc($bank['name'])?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <label class="field"><span class="label">Account number (10-digit NUBAN)</span>
            <input class="input mono" name="account_number" inputmode="numeric" pattern="[0-9]{10}" minlength="10" maxlength="10" required>
          </label>
          <p class="text-xs muted">We confirm the account name with your bank before saving. The same account is used for earnings/affiliate payouts.</p>
          <div><button class="btn btn-secondary" type="submit" data-loading-text="Verifying…">Save and verify</button></div>
        </form>
        <?php endif; ?>
      </div>
      <?php endif; ?>
    </div>

    <div class="card">
      <h3 class="card-title">How it works</h3>
      <ol class="stack" style="gap:.75rem;padding-left:1.25rem">
        <li>Share your link with friends and clients.</li>
        <li>They register through it — attribution is permanent.</li>
        <li>Every qualifying order they complete earns you <?=htmlspecialchars($percent)?>%.</li>
        <li>After a <?=(int)$stats['hold_hours']?>-hour hold the commission is released to your earnings balance.</li>
      </ol>
    </div>
    <div class="card">
      <h3 class="card-title">Good to know</h3>
      <ul class="stack muted text-sm" style="gap:.5rem;padding-left:1.1rem">
        <li>Commissions are calculated on the amount actually paid, after any partial refund.</li>
        <li>Canceled or refunded orders reverse an unpaid commission.</li>
        <li>Self-referrals and circular referrals are not counted.</li>
        <li>Paid commissions appear in <a href="<?=site_url('dashboard/earnings')?>">Earnings</a>, where you can request a bank withdrawal or convert to wallet credit.</li>
      </ul>
    </div>
  </aside>
</div>
