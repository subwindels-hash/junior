<?php defined('BASEPATH') OR exit('No direct script access allowed'); ?>
<div class="card max-w-3xl">
  <a class="btn btn-ghost btn-sm" href="<?=site_url('admin/customers/'.$user->public_id)?>">← Customer</a>
  <h2 class="card-title mt-4">Review customer bank account</h2>
  <p class="text-xs muted">This reveal has been recorded. Confirm these details independently before making a review decision.</p>
  <dl class="text-sm" style="display:grid;grid-template-columns:10rem 1fr;gap:.6rem">
    <dt class="muted">Customer</dt><dd><?=htmlspecialchars((string)$user->username, ENT_QUOTES, 'UTF-8')?></dd>
    <dt class="muted">Bank</dt><dd><?=htmlspecialchars((string)$account['bank_name'], ENT_QUOTES, 'UTF-8')?></dd>
    <dt class="muted">Account number</dt><dd class="mono"><strong><?=htmlspecialchars((string)$account['number'], ENT_QUOTES, 'UTF-8')?></strong></dd>
    <dt class="muted">Account name</dt><dd><?=htmlspecialchars((string)$account['account_name'], ENT_QUOTES, 'UTF-8')?></dd>
    <dt class="muted">Source</dt><dd><?=htmlspecialchars((string)$account['source'], ENT_QUOTES, 'UTF-8')?></dd>
  </dl>
  <p class="alert alert-warning mt-4">The review status does not yet enforce payout eligibility. Do not use it alone to authorize a transfer.</p>
  <form method="post" action="<?=site_url('admin/customers/'.$user->public_id.'/bank-review')?>" class="row mt-4" style="gap:.5rem;align-items:end;flex-wrap:wrap">
    <input type="hidden" name="<?=htmlspecialchars($this->security->get_csrf_token_name())?>" value="<?=htmlspecialchars($this->security->get_csrf_hash())?>" readonly>
    <input type="hidden" name="source" value="<?=htmlspecialchars($account['source'], ENT_QUOTES, 'UTF-8')?>">
    <input type="hidden" name="account_id" value="<?=(int)$account['account_id']?>">
    <input type="hidden" name="fingerprint" value="<?=htmlspecialchars($account['fingerprint'], ENT_QUOTES, 'UTF-8')?>">
    <input type="hidden" name="history_id" value="<?=(int)$account['history_id']?>">
    <label class="field"><span class="label">Reason (required except verify)</span><input class="input" name="reason" maxlength="500"></label>
    <button class="btn btn-secondary btn-sm" name="action" value="VERIFY" type="submit">Verify</button>
    <button class="btn btn-secondary btn-sm" name="action" value="REJECT" type="submit">Reject</button>
    <button class="btn btn-secondary btn-sm" name="action" value="REQUEST_CORRECTION" type="submit">Request correction</button>
    <button class="btn btn-secondary btn-sm" name="action" value="REVOKE" type="submit">Revoke</button>
  </form>
</div>
