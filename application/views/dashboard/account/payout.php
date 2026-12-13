<?php defined('BASEPATH') OR exit('No direct script access allowed'); ?>
<?php
/**
 * Payout bank account — the one account the platform pays customers into.
 *
 * The same verified row pays gift-card trade proceeds and affiliate/earnings
 * withdrawals, so this page is the place to see and change it without having
 * to start a sale or a withdrawal first.
 *
 * Copy rule: bank payouts are only described as available when the rail is
 * actually switched on ($bank_rail). When it is off, the page says what does
 * happen to the money (wallet credit, Earnings balance) and never offers a
 * bank transfer the platform cannot make.
 */
$esc = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
$bank_rail        = !empty($bank_rail);
$earnings_payouts = !empty($earnings_payouts);
$payout_account   = $payout_account ?? null;
$banks            = $banks ?? null;
$changing         = !empty($changing);
$banks_list = (is_array($banks) && !empty($banks['ok']) && is_array($banks['banks'] ?? null))
    ? $banks['banks'] : null;
?>

<div class="stack" style="gap:1.5rem">

  <div class="card" id="payout-account">
    <h2 class="card-title">Payout bank account</h2>
    <p class="muted text-sm" style="margin:0 0 1rem">
      <?php if ($bank_rail): ?>
        This is the bank account the platform pays you into — the same account for a
        gift-card trade paid by transfer and for an affiliate earnings withdrawal.
      <?php else: ?>
        Bank payouts are not switched on for this platform right now. When they are,
        this page is where you add and change the account that receives gift-card
        trade proceeds and affiliate earnings.
      <?php endif; ?>
    </p>

    <?php if (!empty($service_error)): ?>
      <div class="alert alert-warning" role="status"><?=$esc($service_error)?></div>
    <?php endif; ?>

    <?php if ($payout_account): ?>
      <div class="stack" style="gap:.35rem;margin-bottom:1rem">
        <p style="margin:0">
          <strong><?=$esc($payout_account->bank_name)?> •••• <?=$esc($payout_account->account_last4)?></strong>
          <span class="badge badge-success">Verified</span>
        </p>
        <p class="text-sm muted" style="margin:0">Account name: <?=$esc($payout_account->verified_name)?></p>
        <p class="text-xs muted" style="margin:0">Confirmed with the bank when you saved it. Money is only ever sent to an account in your own name.</p>
      </div>
      <?php if ($bank_rail && !$changing): ?>
        <a class="btn btn-secondary" href="<?=site_url('dashboard/payout-account?change=1#change-account')?>">Change bank account</a>
      <?php endif; ?>
    <?php else: ?>
      <div class="alert alert-info" role="status">
        <?php if (!empty($service_error)): ?>
          We could not load your saved payout details just now. Refresh this page to try again.
        <?php elseif ($bank_rail): ?>
          No bank account saved yet. Add one below so gift-card trades and earnings withdrawals can be paid to your bank.
        <?php else: ?>
          No bank account saved. Bank payouts are not available on this platform right now, so there is nothing to add yet.
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </div>

  <?php if (!$bank_rail && empty($service_error)): ?>
    <div class="card">
      <h3 class="card-title">Where your money goes instead</h3>
      <ul class="stack text-sm" style="gap:.5rem;padding-left:1.25rem;margin:0">
        <li>Gift-card trades are paid as <strong>NGN wallet credit</strong> the moment the trade settles.</li>
        <li>Affiliate commissions collect in your <a href="<?=site_url('dashboard/earnings')?>">Earnings</a> balance<?=$earnings_payouts ? ', where you can request a payout once it is reviewed' : ''?>.</li>
        <li>Wallet credit spends on any service on the panel — it is not limited to the product you sold.</li>
      </ul>
      <p class="text-xs muted" style="margin:.75rem 0 0">
        When the operator switches on bank payouts, this page gains the form to add and verify your account — no code change needed on your side.
      </p>
    </div>
  <?php else: ?>

    <div class="card">
      <h3 class="card-title">What this account is used for</h3>
      <ul class="stack text-sm" style="gap:.5rem;padding-left:1.25rem;margin:0">
        <li><strong>Gift-card trades</strong> — when you choose bank transfer for a sale, the proceeds are queued to this account.</li>
        <li><strong>Affiliate earnings</strong> — commissions land in <a href="<?=site_url('dashboard/earnings')?>">Earnings</a>; a withdrawal is paid to this account.</li>
        <li>The account must be in your own name. One real account cannot collect for several customers, and an account already linked to another customer is refused.</li>
      </ul>
    </div>

    <?php if (!$payout_account || $changing): ?>
      <div class="card" id="change-account">
        <h3 class="card-title"><?=$payout_account ? 'Change your payout bank account' : 'Add your payout bank account'?></h3>
        <?php if ($banks_list === null): ?>
          <p class="text-sm" role="status"><?=$esc((is_array($banks) && isset($banks['error'])) ? $banks['error'] : 'The bank list is unavailable right now. Please try again later.')?></p>
          <a class="btn btn-ghost btn-sm" href="<?=site_url('dashboard/payout-account')?>">Try again</a>
        <?php else: ?>
          <form method="post" action="<?=site_url('dashboard/payout-account')?>" class="stack" autocomplete="off">
            <input type="hidden" name="<?=htmlspecialchars($this->security->get_csrf_token_name())?>" value="<?=htmlspecialchars($this->security->get_csrf_hash())?>" readonly>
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
            <p class="text-xs muted" style="margin:0">
              We confirm the account name with your bank before saving, and show it to you afterwards. Up to three changes per day — contact support if you need more.
            </p>
            <div>
              <button class="btn btn-primary" type="submit" data-loading-text="Verifying…">Save and verify</button>
              <?php if ($payout_account): ?>
                <a class="btn btn-ghost" href="<?=site_url('dashboard/payout-account')?>">Cancel</a>
              <?php endif; ?>
            </div>
          </form>
        <?php endif; ?>
      </div>
    <?php endif; ?>

  <?php endif; ?>

</div>
