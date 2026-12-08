<?php defined('BASEPATH') OR exit('No direct script access allowed');
$perms = $permissions ?? array();
$has   = function ($k) use ($perms) { return in_array('*', $perms, true) || in_array($k, $perms, true); };
$csrf  = function () { return '<input type="hidden" name="'.htmlspecialchars($this->security->get_csrf_token_name())
    .'" value="'.htmlspecialchars($this->security->get_csrf_hash()).'" readonly>'; };

// Mirror the two state machines this screen sits on top of. The transaction's
// terminal rule comes from TransactionEngine::transition(); the reservation's
// live rule comes from NumberService. Offering an action either one will
// reject is worse than not offering it.
$terminal    = in_array($tx->status, array('FAILED','CANCELLED','REFUNDED'), true);
$meta        = json_decode((string)($tx->metadata ?? ''), true) ?: array();
$extra       = $number ? json_decode((string)($number->extra ?? ''), true) : null;
$hero        = ($meta['provider_api_type'] ?? '') === 'HEROSMS'
    || (isset($provider) && $provider && strtoupper((string)$provider->api_type) === 'HEROSMS');
$review_refund = $hero || empty($provider) || (is_array($extra) && !empty($extra['reconciliation_required']));
$review      = !$terminal && in_array($tx->status, array('PENDING','PROCESSING'), true)
    && (!$number || empty($number->provider_order_id)
        || (is_array($extra) && !empty($extra['reconciliation_required'])));
$live        = $number && !$terminal && !$review && in_array($number->status, array('RESERVED','RECEIVED'), true);
$inbox_review = $live && is_array($extra) && !empty($extra['inbox_unconfirmed']);
$can_attach  = $hero && $tx->status === 'PROCESSING' && $number && $number->status === 'RESERVED'
    && empty($number->provider_order_id) && is_array($extra) && !empty($extra['reconciliation_required'])
    && isset($meta['herosms_country'], $meta['herosms_service'], $meta['provider_credential_fingerprint']);
$can_refund  = !$terminal && (bccomp((string)$tx->refunded_amount, (string)$tx->amount, 8) < 0
    || bccomp((string)$tx->amount, '0', 8) === 0);
$outstanding = bcsub((string)$tx->amount, (string)$tx->refunded_amount, 8);
$expires     = $number && $number->expires_at ? strtotime($number->expires_at.' UTC') : null;
?>
<div class="row justify-between mb-4" style="align-items:flex-start;flex-wrap:wrap;gap:.75rem">
  <div>
    <a class="text-sm muted" href="<?=site_url('admin/numbers')?>">← All reservations</a>
    <h2 class="mb-0" style="font-size:1.4rem;font-weight:600">
      <?=($number && !empty($number->msisdn)) ? htmlspecialchars($number->msisdn) : 'Reservation'?>
      <span class="mono text-xs"><?=htmlspecialchars($tx->public_id)?></span>
    </h2>
    <p class="muted text-sm">
      <span class="<?=DashboardStats::status_badge($tx->status)?>"><?=htmlspecialchars($tx->status)?></span>
      rented <?=htmlspecialchars((string)$tx->created_at)?> via <?=htmlspecialchars((string)$tx->source)?>
    </p>
  </div>
</div>

<?php if ($review): ?>
<div class="alert alert-warning mb-4">
  <strong>Purchase needs reconciliation.</strong> The upstream outcome or local save is unconfirmed.
  Do not retry the purchase. Check the provider's activations and transaction history for this customer,
  service, country and time before deciding how to resolve or refund it. The generic recovery worker
  will not refund an unconfirmed HeroSMS purchase. See <span class="mono">docs/module-herosms-provider.md</span>.
</div>
<?php elseif ($inbox_review): ?>
<div class="alert alert-warning mb-4">
  <strong>Vendor inbox needs review.</strong> A previous response was incomplete or unusable. Re-check for a code,
  and inspect the vendor account before any manual refund. Automatic cancellation and refund are paused.
</div>
<?php elseif ($live && $expires !== null && $expires <= time()): ?>
<div class="alert alert-warning mb-4">
  This reservation is past its deadline but has not been settled yet. Re-check it;
  a refund is issued only after the vendor confirms cancellation or expiry.
</div>
<?php endif; ?>

<div class="grid grid-2" style="gap:1rem;align-items:start">
  <div class="card">
    <h3 class="text-sm font-semibold mb-2">Reservation</h3>
    <table class="table">
      <tbody>
        <tr><th>Customer</th><td><?=htmlspecialchars((string)$tx->username)?>
            <span class="muted text-xs"><?=htmlspecialchars((string)$tx->email)?></span></td></tr>
        <tr><th>Number</th><td class="mono"><?=($number && !empty($number->msisdn)) ? htmlspecialchars($number->msisdn) : '—'?>
            <?php if ($number && $number->operator): ?>
              <div class="muted text-xs"><?=htmlspecialchars($number->operator)?></div>
            <?php endif; ?></td></tr>
        <tr><th>For</th><td>
          <?=$service ? htmlspecialchars($service->name) : '—'?>
          <?=$country ? '<span class="muted text-xs">'.htmlspecialchars($country->name).'</span>' : ''?>
        </td></tr>
        <tr><th>State</th><td>
          <span class="badge <?=($number && $number->status === 'RECEIVED') ? 'badge-success' : 'badge-default'?>">
            <?=$number ? htmlspecialchars($number->status) : '—'?></span>
          <span class="muted text-xs"><?=$number ? (int)$number->sms_count : 0?> message(s)</span>
        </td></tr>
        <tr><th>Expires</th><td class="text-xs"><?=$number ? htmlspecialchars((string)$number->expires_at) : '—'?> UTC</td></tr>
        <?php if ($number && $number->released_at): ?>
        <tr><th>Released</th><td class="text-xs"><?=htmlspecialchars((string)$number->released_at)?> UTC</td></tr>
        <?php endif; ?>
        <tr><th>Charged</th><td class="mono"><?=marvy_money($tx->amount)?>
          <?php if (strtoupper((string)$tx->currency) !== marvy_base_currency()): ?>
          <div class="muted text-xs">Base-currency equivalent; wallet movements use their pinned exchange rate.</div>
          <?php endif; ?></td></tr>
        <?php if ($tx->provider_cost !== null): ?>
        <tr><th>Vendor cost</th><td class="mono"><?=marvy_money($tx->provider_cost)?>
            <span class="muted text-xs">margin <?=marvy_money(bcsub((string)$tx->amount, (string)$tx->provider_cost, 8))?></span></td></tr>
        <?php endif; ?>
        <?php if (bccomp((string)$tx->refunded_amount, '0', 8) > 0): ?>
        <tr><th>Refunded</th><td class="mono"><?=marvy_money($tx->refunded_amount)?></td></tr>
        <?php endif; ?>
        <tr><th>Vendor</th><td>
          <?=$tx->provider_name ? htmlspecialchars($tx->provider_name) : '<span class="muted">— none</span>'?>
          <?php if (($number && $number->provider_order_id) || !empty($tx->provider_reference)): ?>
            <div class="mono text-xs muted">#<?=htmlspecialchars((string)(($number && $number->provider_order_id) ? $number->provider_order_id : $tx->provider_reference))?></div>
          <?php endif; ?>
        </td></tr>
        <?php if ($tx->failure_reason): ?>
        <tr><th>Outcome</th><td class="text-xs"><?=htmlspecialchars((string)$tx->failure_reason)?></td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>

  <div class="card">
    <h3 class="text-sm font-semibold mb-2">Actions</h3>
    <?php if (!$has('numbers.manage') && !$has('numbers.refund')): ?>
      <p class="muted text-sm">You have read-only access to reservations.</p>
    <?php else: ?>

      <?php if ($has('numbers.manage')): ?>
        <?php if ($can_attach): ?>
        <form method="post" action="<?=site_url('admin/numbers/'.$tx->public_id.'/reconcile')?>" class="mb-4"
              data-confirm="Attach this verified activation to this customer?">
          <?=$csrf()?>
          <p class="hint mb-2">After checking HeroSMS and the purchase history, attach only the exact live activation
             for this customer. Country, service and time alone do not prove ownership; similar orders may overlap.
             The panel verifies the ID and inbox with HeroSMS and prevents an activation being assigned twice.</p>
          <label class="text-sm font-medium" for="activation_id">HeroSMS activation ID</label>
          <input class="input mb-2" id="activation_id" name="activation_id" inputmode="numeric"
                 pattern="[0-9]{1,64}" maxlength="64" required>
          <label class="text-sm font-medium" for="attach_reason">Evidence / reason</label>
          <input class="input mb-2" id="attach_reason" name="reason" maxlength="255" required
                 placeholder="How did you identify this customer's activation?">
          <label class="row text-sm mb-2" style="gap:.5rem;align-items:flex-start">
            <input type="checkbox" name="identity_checked" value="1" required>
            <span>I verified that this exact activation belongs to this customer's purchase, not another order.</span>
          </label>
          <button class="btn btn-secondary btn-sm" type="submit">Verify and attach activation</button>
        </form>
        <?php endif; ?>
        <?php if ($live): ?>
        <form method="post" action="<?=site_url('admin/numbers/'.$tx->public_id.'/recheck')?>" class="mb-4">
          <?=$csrf()?>
          <p class="hint mb-2">Poll the vendor now. A code settles the purchase;
             an unfulfilled reservation refunds once the vendor confirms it has ended.</p>
          <button class="btn btn-secondary btn-sm" type="submit">Re-check with vendor</button>
        </form>

        <?php if (!$inbox_review): ?>
        <form method="post" action="<?=site_url('admin/numbers/'.$tx->public_id.'/release')?>" class="mb-4"
              data-confirm="Release this number back to the vendor?" >
          <?=$csrf()?>
          <p class="hint mb-2">Hand the number back. If no code arrived, the charge
             is refunded only after the vendor confirms cancellation.</p>
          <button class="btn btn-ghost btn-sm" type="submit">Release reservation</button>
        </form>
        <?php endif; ?>
        <?php else: ?>
        <p class="muted text-sm mb-4">
          <?=$review ? 'There is no confirmed reservation to re-check or release in the panel. Check the vendor account first.' : 'This reservation is closed, so it cannot be re-checked or released.'?>
        </p>
        <?php endif; ?>
      <?php endif; ?>

      <?php if ($has('numbers.refund') && $can_refund): ?>
      <form method="post" action="<?=site_url('admin/numbers/'.$tx->public_id.'/refund')?>"
            data-confirm="Refund <?=htmlspecialchars(marvy_money($outstanding))?> to this customer&#39;s wallet?" >
        <?=$csrf()?>
        <label class="text-sm font-medium" for="reason">Refund reason</label>
        <input class="input mb-2" id="reason" name="reason" maxlength="255" placeholder="Recorded in the status history" <?=$review_refund ? 'required' : ''?>>
        <?php if ($review_refund): ?>
        <label class="row text-sm mb-2" style="gap:.5rem;align-items:flex-start">
          <input type="checkbox" name="vendor_checked" value="1" required>
          <span>I checked the vendor account and understand that a manual refund may be a goodwill loss if the vendor delivered or charged us.</span>
        </label>
        <?php endif; ?>
        <p class="hint mb-2">Returns <?=marvy_money($outstanding)?> — the charge less anything already refunded.</p>
        <button class="btn btn-secondary btn-sm" type="submit">Refund reservation</button>
      </form>
      <?php elseif ($has('numbers.refund')): ?>
      <p class="muted text-sm">Nothing left to refund on this reservation.</p>
      <?php endif; ?>

    <?php endif; ?>
  </div>
</div>

<div class="card mt-4">
  <h3 class="text-sm font-semibold mb-2">Codes received</h3>
  <?php if (empty($messages)): ?>
    <p class="muted text-sm">No messages have been delivered to this number.</p>
  <?php else: ?>
  <div class="overflow-x-auto">
    <table class="table">
      <thead><tr><th>Code</th><th>From</th><th>Message</th><th>Received</th></tr></thead>
      <tbody>
      <?php foreach ($messages as $m): ?>
        <tr>
          <td class="mono"><?=htmlspecialchars((string)($m->code ?? '—'))?></td>
          <td class="text-xs"><?=htmlspecialchars((string)$m->sender)?></td>
          <td class="text-xs"><?=htmlspecialchars((string)$m->body)?></td>
          <td class="text-xs muted"><?=htmlspecialchars((string)$m->received_at)?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</div>

<div class="card mt-4">
  <h3 class="text-sm font-semibold mb-2">Status history</h3>
  <?php if (empty($history)): ?>
    <p class="muted text-sm">No transitions recorded yet.</p>
  <?php else: ?>
  <div class="overflow-x-auto">
    <table class="table">
      <thead><tr><th>When</th><th>From</th><th>To</th><th>Source</th><th>Reason</th></tr></thead>
      <tbody>
      <?php foreach ($history as $h): ?>
        <tr>
          <td class="text-xs muted"><?=htmlspecialchars((string)$h->created_at)?></td>
          <td class="text-xs"><?=htmlspecialchars((string)($h->from_status ?? '—'))?></td>
          <td><span class="<?=DashboardStats::status_badge($h->to_status)?>"><?=htmlspecialchars((string)$h->to_status)?></span></td>
          <td class="text-xs"><?=htmlspecialchars((string)$h->source)?></td>
          <td class="text-xs muted"><?=htmlspecialchars((string)($h->reason ?? ''))?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</div>

<div class="card mt-4">
  <h3 class="text-sm font-semibold mb-2">Vendor calls</h3>
  <?php if (empty($provider_calls)): ?>
    <p class="muted text-sm">The vendor was never called for this reservation.</p>
  <?php else: ?>
  <div class="overflow-x-auto">
    <table class="table">
      <thead><tr><th>When</th><th>Action</th><th>Result</th><th>Reference</th>
                 <th class="text-right">Latency</th><th>Error</th></tr></thead>
      <tbody>
      <?php foreach ($provider_calls as $c): ?>
        <tr>
          <td class="text-xs muted"><?=htmlspecialchars((string)$c->created_at)?></td>
          <td class="text-xs"><?=htmlspecialchars((string)$c->action)?></td>
          <td><span class="<?=$c->status === 'SUCCESS' ? 'badge badge-success' : 'badge badge-danger'?>"><?=htmlspecialchars((string)$c->status)?></span></td>
          <td class="mono text-xs"><?=htmlspecialchars((string)$c->provider_reference)?></td>
          <td class="text-right mono text-xs"><?=$c->latency_ms !== null ? (int)$c->latency_ms.' ms' : '—'?></td>
          <td class="text-xs muted"><?=htmlspecialchars((string)$c->error)?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</div>
