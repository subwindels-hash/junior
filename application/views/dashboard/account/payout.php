<?php defined('BASEPATH') OR exit('No direct script access allowed'); ?>
<?php
/**
 * Payout bank account — the bank account the platform pays this customer into.
 *
 * Two shapes, chosen by what the installation can actually do:
 *
 *   1. Verified (bank-verified rail on): the partner resolves the holder name,
 *      and the same account pays gift-card trades and earnings withdrawals.
 *      Saved by PrestmitPayoutService::save_account().
 *   2. Typed (rail off, or the customer prefers to note it down): the customer
 *      enters bank, NUBAN and holder name themselves. Staff confirm the name
 *      with the bank before paying, and the saved account is what an earnings
 *      withdrawal uses. Saved by PayoutService::save_bank_details().
 *
 * Copy rule: an automatic bank transfer is only described when the rail is on.
 * With the rail off, what is promised is exactly what happens — gift-card
 * trades settle to a held bank payout (never wallet credit) and a
 * staff-reviewed withdrawal covers earnings.
 */
$esc = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
$bank_rail         = !empty($bank_rail);
$earnings_payouts  = !empty($earnings_payouts);
$payout_account    = $payout_account ?? null;
$saved_details     = $saved_details ?? null;
$details_supported = !empty($details_supported);
$banks             = $banks ?? null;
$changing          = !empty($changing);
$banks_list = (is_array($banks) && !empty($banks['ok']) && is_array($banks['banks'] ?? null))
    ? $banks['banks'] : null;
$show_verified_form = $bank_rail && (!$payout_account || $changing);
$show_manual_form   = $details_supported && !$bank_rail;
?>

<div class="stack" style="gap:1.5rem">

  <div class="card" id="payout-account">
    <h2 class="card-title">Payout bank account</h2>
    <p class="muted text-sm" style="margin:0 0 1rem">
      <?php if ($bank_rail): ?>
        The account the platform pays you into. One account covers a gift-card trade
        paid by transfer and an affiliate earnings withdrawal.
      <?php else: ?>
        Save the bank account you want to be paid into. Affiliate/earnings withdrawals
        are paid by staff, who confirm the holder name with your bank first. Gift-card
        gift-card bank payouts are currently unavailable. Contact support for assistance.
      <?php endif; ?>
    </p>

    <?php if (!empty($service_error)): ?>
      <div class="alert alert-warning" role="status"><?=$esc($service_error)?></div>
    <?php endif; ?>

    <?php if ($payout_account): ?>
      <div class="stack" style="gap:.35rem;margin-bottom:1rem">
        <p style="margin:0">
          <strong><?=$esc($payout_account->bank_name)?> •••• <?=$esc($payout_account->account_last4)?></strong>
          <?php if (!empty($payout_account->admin_verified)): ?><span class="badge badge-success">Bank-verified</span><?php else: ?><span class="badge badge-warning">Saved — not bank-verified</span><?php endif; ?>
        </p>
        <p class="text-sm muted" style="margin:0">Account name: <?=$esc($payout_account->verified_name)?></p>
        <p class="text-xs muted" style="margin:0">The provider resolved this name. Administrator review is required before payout.</p>
      </div>
      <?php if (!$changing): ?>
        <a class="btn btn-secondary" href="<?=site_url('dashboard/payout-account?change=1#change-account')?>">Change bank account</a>
      <?php endif; ?>

    <?php endif; ?>
    <?php if ($saved_details): ?>
      <div class="stack" style="gap:.35rem;margin-bottom:1rem" data-saved-payout-account>
        <p style="margin:0">
          <strong><?=$esc($saved_details['bank_name'])?> •••• <?=$esc($saved_details['last4'])?></strong>
          <?php if (!empty($saved_details['admin_verified'])): ?><span class="badge badge-success">Bank-verified</span><?php else: ?><span class="badge badge-warning">Saved — not bank-verified</span><?php endif; ?>
        </p>
        <p class="text-sm muted" style="margin:0">Account name: <?=$esc($saved_details['account_name'])?></p>
        <?php if (!empty($saved_details['updated_at'])): ?>
          <p class="text-xs muted" style="margin:0">Last changed <?=$esc(date('j M Y', strtotime($saved_details['updated_at'].' UTC')))?>.</p>
        <?php endif; ?>
        <p class="text-xs muted" style="margin:0">
          Staff check this name with your bank before sending money. Change it below if the
          account is closed or the name no longer matches.
        </p>
      </div>
      <?php if (!$changing && $bank_rail): ?>
        <a class="btn btn-secondary" href="<?=site_url('dashboard/payout-account?change=1#change-account')?>">Change bank account</a>
      <?php endif; ?>

    <?php elseif (!$payout_account): ?>
      <div class="alert alert-info" role="status">
        <?php if (!empty($service_error)): ?>
          We could not load your saved payout details just now. Refresh this page to try again.
        <?php elseif (!$details_supported): ?>
          Saving a bank account is not available yet on this installation — the database upgrade has not been applied.
        <?php else: ?>
          No bank account saved yet. Add one below<?=$bank_rail ? ' so gift-card trades and earnings withdrawals can be paid to your bank' : ' and an earnings withdrawal will use it'?>.
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </div>

  <div class="card">
    <h3 class="card-title">What this account is used for</h3>
    <ul class="stack text-sm" style="gap:.5rem;padding-left:1.25rem;margin:0">
      <?php if ($bank_rail): ?>
        <li><strong>Gift-card trades</strong> — eligible settled sales are queued for staff-reviewed bank payout. A payout may be held if its account or amount is not eligible; it never enters your wallet.</li>
      <?php else: ?>
        <li><strong>Gift-card trades</strong> — bank payout processing is currently unavailable. Contact support about your payout; it will not be credited to your wallet.</li>
      <?php endif; ?>
      <li><strong>Affiliate earnings</strong> — commissions collect in <a href="<?=site_url('dashboard/earnings')?>">Earnings</a><?=$earnings_payouts ? ', and a withdrawal request pays to this account' : ''?>.</li>
      <li>The account must be in your own name — a payout is only made to you.</li>
    </ul>
  </div>

  <?php if ($show_verified_form): ?>
    <div class="card" id="change-account">
      <h3 class="card-title"><?=$payout_account ? 'Change your payout bank account' : 'Add your payout bank account'?></h3>
      <?php if ($banks_list === null): ?>
        <p class="text-sm" role="status"><?=$esc((is_array($banks) && isset($banks['error'])) ? $banks['error'] : 'The bank list is unavailable right now. Please try again later.')?></p>
        <a class="btn btn-ghost btn-sm" href="<?=site_url('dashboard/payout-account')?>">Try again</a>
      <?php else: ?>
        <form method="post" action="<?=site_url('dashboard/payout-account')?>" class="stack" autocomplete="off">
          <input type="hidden" name="<?=htmlspecialchars($this->security->get_csrf_token_name())?>" value="<?=htmlspecialchars($this->security->get_csrf_hash())?>" readonly>
          <input type="hidden" name="mode" value="verified">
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

  <?php if (!$show_verified_form && $show_manual_form): ?>
    <div class="card" id="change-account">
      <h3 class="card-title"><?=$saved_details ? 'Change your bank account' : 'Add your bank account'?></h3>
      <form method="post" action="<?=site_url('dashboard/payout-account')?>" class="stack" autocomplete="off">
        <input type="hidden" name="<?=htmlspecialchars($this->security->get_csrf_token_name())?>" value="<?=htmlspecialchars($this->security->get_csrf_hash())?>" readonly>
        <input type="hidden" name="mode" value="manual">
        <label class="field"><span class="label">Bank name</span>
          <input class="input" name="bank_name" maxlength="80" required
                 placeholder="e.g. GTBank" value="<?=$saved_details ? $esc($saved_details['bank_name']) : ''?>">
        </label>
        <label class="field"><span class="label">Account number (10-digit NUBAN)</span>
          <input class="input mono" name="account_number" inputmode="numeric" pattern="[0-9]{10}" minlength="10" maxlength="10" required
                 placeholder="<?=$saved_details ? 'Re-enter to change' : '0123456789'?>">
        </label>
        <label class="field"><span class="label">Account name, exactly as your bank shows it</span>
          <input class="input" name="account_name" maxlength="120" required
                 value="<?=$saved_details ? $esc($saved_details['account_name']) : ''?>">
        </label>
        <p class="text-xs muted" style="margin:0">
          We store the account number encrypted and only ever show the last four digits.
          Staff confirm the holder name with your bank before paying, so a typo is caught
          before anything is sent.
        </p>
        <div>
          <button class="btn btn-primary" type="submit" data-loading-text="Saving…">Save bank account</button>
        </div>
      </form>
    </div>
  <?php endif; ?>

</div>
