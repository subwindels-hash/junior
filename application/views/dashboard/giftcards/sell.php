<?php defined('BASEPATH') OR exit('No direct script access allowed');
$esc = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
$csrf = '<input type="hidden" name="'.$esc($this->security->get_csrf_token_name()).'" value="'.$esc($this->security->get_csrf_hash()).'">';
$bank_payouts = !empty($bank_payouts); $payout_account = $payout_account ?? null; $payouts = $payouts ?? array();
$payout_labels = array('DUE' => 'Bank transfer queued', 'SENDING' => 'Bank transfer in progress',
    'PROCESSING' => 'Bank transfer in progress', 'PAID' => 'Paid to your bank', 'MANUAL_PAID' => 'Paid to your bank',
    'RETURNED' => 'Bank transfer returned — our team is reviewing it', 'WALLET_CREDITED' => 'Paid as wallet credit',
    'FAILED' => 'Bank transfer failed — contact support');
?>
<div class="card stack">
  <div class="row justify-between"><h2 class="card-title">Sell a gift card</h2>
    <a class="btn btn-ghost btn-sm" href="<?=site_url('dashboard/giftcards')?>">Buy gift cards</a></div>
  <?php $this->load->view('dashboard/giftcards/_flash'); ?>
  <p class="text-sm muted">Trade a gift card for NGN wallet credit<?= $bank_payouts ? ' or a transfer to your own bank account' : '' ?>.
    Staff review every submission before sending it to the provider. Only catalogue-listed forms are accepted. Crypto payouts are not supported.</p>
  <div class="alert <?= $bank_payouts ? 'alert-info' : 'alert-warning' ?>" role="note" data-wallet-credit-warning>
    <strong>Wallet credit cannot be withdrawn as cash.</strong>
    It can be spent on any service on this site.
    <?php if ($bank_payouts): ?>
      If you want cash, choose <strong>Bank transfer</strong><?= $payout_account ? '' : ' — <a href="#payout-account">add your bank account</a> first' ?>.
      You cannot switch a sale to bank transfer after it is quoted.
    <?php else: ?>
      Bank payouts are not available at the moment, so every sale is paid as wallet credit.
    <?php endif; ?>
  </div>
  <?php if (empty($catalogue['ok'])): ?>
    <p role="status"><?=$esc($catalogue['error'] ?? 'Selling is unavailable.')?></p>
  <?php elseif (!$catalogue['cards']): ?>
    <p>No gift cards are available for sale right now.</p>
  <?php else: ?>
    <form method="post" action="<?=site_url('dashboard/giftcards/sell/quote')?>" class="stack">
      <?=$csrf?>
      <label class="field"><span class="label">Card variant</span>
        <select class="select" name="giftcard_id" required>
          <option value="">Choose the exact card and country</option>
          <?php foreach ($catalogue['cards'] as $card): ?>
            <option value="<?=$esc($card['id'])?>"><?=$esc($card['name'].' · '.$card['form'].' · '.$card['country'].' · minimum face value '.$card['minimum'])?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label class="field"><span class="label">Face value printed on this one card</span>
        <input class="input" name="amount" type="number" min="0.01" max="10000" step="0.01" required inputmode="decimal">
      </label>
      <?php if ($bank_payouts): ?>
      <fieldset class="field"><legend class="label">How do you want to be paid?</legend>
        <?php // Cash is what most sellers want: default to the bank once they have a verified account. ?>
        <label><input type="radio" name="payout_method" value="BANK" <?= $payout_account ? 'checked' : 'disabled' ?>>
          <strong>Bank transfer (cash)</strong><?= $payout_account ? ' to '.$esc($payout_account->bank_name.' •••• '.$payout_account->account_last4) : ' — <a href="#payout-account">add a payout account below first</a>' ?></label>
        <label><input type="radio" name="payout_method" value="WALLET" <?= $payout_account ? '' : 'checked' ?>>
          NGN wallet credit — spend on services only, <strong>cannot be withdrawn</strong></label>
        <span class="hint">Bank transfers are paid in whole naira (kobo is dropped) and need a payout of at least ₦1,000.</span>
      </fieldset>
      <?php endif; ?>
      <button class="btn btn-primary" type="submit">Get a quote</button>
    </form>
    <details class="text-sm"><summary>Variant terms</summary>
      <?php foreach ($catalogue['cards'] as $card): ?>
        <p><strong><?=$esc($card['name'])?></strong> — <?=$esc($card['terms'])?></p>
      <?php endforeach; ?>
    </details>
  <?php endif; ?>
</div>
<?php if ($quote && $quote->status === 'QUOTED' && !empty($catalogue['ok']) && $quote->quote_expires_at >= gmdate('Y-m-d H:i:s')): ?>
<div class="card stack mt-4">
  <h3 class="card-title">Review your quote</h3>
  <p><?=$esc($quote->card_name)?> · face value <?=$esc($quote->face_value)?></p>
  <p>Estimated maximum payout: <strong><?=marvy_money($quote->estimated_payout, $quote->currency)?></strong>
    <?= ($quote->payout_method ?? 'WALLET') === 'BANK' ? 'by bank transfer'.($payout_account ? ' to '.$esc($payout_account->bank_name.' •••• '.$payout_account->account_last4) : '') : 'as wallet credit' ?>.
    Service margin: <?=$esc($quote->margin_percent)?>%. Quote expires <?=$esc($quote->quote_expires_at)?> UTC.</p>
  <p class="text-sm muted">The final payout is based on the provider's accepted proceeds after the stated margin,
    capped at this quote. A reduced accepted card value may reduce your payout. Rejected cards receive nothing.
    <?php if (($quote->payout_method ?? 'WALLET') !== 'BANK'): ?><strong>You chose wallet credit: it can be spent on services but cannot be withdrawn as cash.</strong>
    <?php if ($bank_payouts): ?>Want cash instead? Get a new quote and choose Bank transfer.<?php endif; ?><?php endif; ?>
    <?php if (($quote->payout_method ?? 'WALLET') === 'BANK'): ?>Bank transfers are whole naira; if the final amount is below ₦1,000
    or your payout account is no longer verified, it is paid as wallet credit instead.<?php endif; ?></p>
  <p class="text-sm"><?=$esc($quote->terms_text ?? '')?></p>
  <form method="post" action="<?=site_url('dashboard/giftcards/sell/'.$quote->public_id.'/submit')?>" class="stack" autocomplete="off" enctype="multipart/form-data">
    <?=$csrf?>
    <?php if ($quote->card_form === 'Physical'): ?>
    <label class="field"><span class="label">Physical card images</span>
      <input class="input" type="file" name="images[]" accept="image/jpeg,image/png" multiple required>
      <span class="hint">1–20 clear JPEG/PNG images, at most 5 MiB each, 20 MiB total. Stored encrypted and visible only to authorized reviewers. No PDFs or screenshots of codes for e-code variants.</span>
    </label>
    <?php else: ?>
    <label class="field"><span class="label">One digital gift-card code</span>
      <input class="input" name="code" type="password" minlength="4" maxlength="2000" required autocomplete="new-password" spellcheck="false">
      <span class="hint">Stored encrypted. Never put a code in a support ticket or message. Do not submit a physical card.</span>
    </label>
    <?php endif; ?>
    <label><input type="checkbox" name="accepted" value="1" required>
      I own this card, am authorized to sell it, accept the variant terms and the final-payout policy above,
      and understand that it cannot be cancelled after submission<?= ($quote->payout_method ?? 'WALLET') !== 'BANK' ? ' and that wallet credit cannot be withdrawn as cash' : '' ?>.</label>
    <button class="btn btn-primary" type="submit" data-loading-text="Submitting…">Submit for review</button>
  </form>
</div>
<?php endif; ?>
<?php if ($bank_payouts): ?>
<div class="card stack mt-4" id="payout-account">
  <h3 class="card-title">Payout bank account</h3>
  <?php if ($payout_account && $this->input->get('change_bank') !== '1'): ?>
    <p><?=$esc($payout_account->bank_name)?> · <span class="mono">•••• <?=$esc($payout_account->account_last4)?></span>
      · verified name <strong><?=$esc($payout_account->verified_name)?></strong></p>
    <p class="text-sm muted">Only accounts in your own name are paid. Staff check this name before every transfer.</p>
    <a class="btn btn-ghost btn-sm" href="<?=site_url('dashboard/giftcards/sell?change_bank=1')?>">Change account</a>
  <?php elseif (empty($banks['ok'])): ?>
    <p role="status"><?=$esc($banks['error'] ?? 'The bank list is unavailable right now.')?></p>
  <?php else: ?>
    <form method="post" action="<?=site_url('dashboard/giftcards/sell/bank')?>" class="stack" autocomplete="off">
      <?=$csrf?>
      <label class="field"><span class="label">Bank</span>
        <select class="select" name="bank_id" required>
          <option value="">Choose your bank</option>
          <?php foreach ($banks['banks'] as $bank): if (!$bank['available']) continue; ?>
            <option value="<?=$esc($bank['id'])?>"><?=$esc($bank['name'])?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label class="field"><span class="label">Account number (10-digit NUBAN)</span>
        <input class="input mono" name="account_number" inputmode="numeric" pattern="[0-9]{10}" minlength="10" maxlength="10" required>
      </label>
      <p class="text-sm muted">We confirm the account name with the bank before saving. Up to three changes per day.</p>
      <button class="btn btn-primary" type="submit" data-loading-text="Verifying…">Save and verify</button>
    </form>
  <?php endif; ?>
</div>
<?php endif; ?>
<div class="card mt-4">
  <h3 class="card-title">My gift-card sales</h3>
  <p class="text-sm muted">Nothing is paid for QUOTED, REVIEW, SUBMITTING or PENDING sales. CREDITED means your wallet was paid;
    BANK_PAYOUT means the amount is being (or has been) transferred to your bank.</p>
  <div class="overflow-x-auto"><table class="table">
    <thead><tr><th>Reference / card</th><th>Status</th><th>Maximum quote</th><th>Paid</th></tr></thead>
    <tbody><?php foreach ($sales as $sale): $payout = $payouts[(int)$sale->id] ?? null; ?><tr>
      <td><span class="mono"><?=$esc($sale->public_id)?></span><br><?=$esc($sale->card_name)?></td>
      <td><?=$esc($sale->status)?><?php if ($payout): ?><br><small><?=$esc($payout_labels[$payout->status] ?? $payout->status)?></small><?php endif; ?></td>
      <td><?=marvy_money($sale->estimated_payout, $sale->currency)?><br><small><?= ($sale->payout_method ?? 'WALLET') === 'BANK' ? 'Bank transfer' : 'Wallet credit' ?></small></td>
      <td><?=$sale->credited_amount !== null ? marvy_money($sale->credited_amount, $sale->currency) : '—'?>
        <?php if ($payout): ?><br><small><?=$esc($payout->bank_label)?></small><?php endif; ?></td>
    </tr><?php endforeach; ?>
    <?php if (!$sales): ?><tr><td colspan="4">You have not requested any quotes yet.</td></tr><?php endif; ?>
    </tbody></table></div>
  <div class="row mt-4">
    <?php if ($page > 1): ?><a class="btn btn-ghost btn-sm" href="<?=site_url('dashboard/giftcards/sell?page='.($page-1))?>">Previous</a><?php endif; ?>
    <?php if ($page * 25 < $total): ?><a class="btn btn-ghost btn-sm" href="<?=site_url('dashboard/giftcards/sell?page='.($page+1))?>">Next</a><?php endif; ?>
  </div>
</div>
