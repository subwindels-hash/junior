<?php defined('BASEPATH') OR exit('No direct script access allowed');
/**
 * Email Verification Required.
 *
 * Reached from Auth_Controller::enforce_email_verification() — every gated
 * dashboard request lands here until the address is confirmed. No dashboard
 * navigation is rendered, because the account is not open yet; showing the
 * shell would imply access that does not exist.
 *
 * The words are the ones the specification asks for, and the deletion date is
 * the real stored deadline rather than a hardcoded "five days" — an operator
 * who changes the grace period must not be contradicted by this page.
 */
$email = htmlspecialchars((string)($user->email ?? ''));
$days = isset($deletion_days) ? (int)$deletion_days : 5;
$deadline = !empty($user->account_deletion_scheduled_at)
    ? htmlspecialchars(date('j M Y', strtotime($user->account_deletion_scheduled_at.' UTC')).' (UTC)')
    : null;
?>
<h1 class="text-2xl font-bold tracking-tight">Verify Your Email Address</h1>

<?php /* Requirement 5 pins this paragraph word for word. The address is shown
         on its own line instead of being spliced into the sentence, which would
         break the required wording. */ ?>
<p class="mt-2 text-sm text-slate-600">
  Your account has been created successfully, but your email address has not yet been
  verified. Please check your inbox and click the verification link to unlock your
  dashboard.
</p>
<?php if ($email): ?>
  <p class="mt-2 text-sm text-slate-600">
    We sent the link to <strong><?=$email?></strong>.
  </p>
<?php endif; ?>

<div class="alert alert-warning mt-4" role="alert">
  <strong>Your account will be automatically deleted if your email address is not
  verified within <?=$days === 5 ? 'five days' : $days.' days'?> of registration.</strong>
  <?php if ($deadline): ?>
    <p class="muted text-sm" style="margin:.35rem 0 0">
      Scheduled deletion date: <strong><?=$deadline?></strong>
      <?php if (!empty($user->legal_hold)): ?>
        — a hold is in place, so this account will not be deleted while it applies.
      <?php endif; ?>
    </p>
  <?php endif; ?>
  <p class="muted text-xs" style="margin:.35rem 0 0">
    Verification past that date is not possible; nothing in your account is charged or
    changed while it waits.
  </p>
</div>

<?php if (!empty($dev_link)): ?>
  <div class="alert alert-info mt-4" role="status">
    <strong>Development link:</strong>
    <a href="<?=htmlspecialchars($dev_link)?>"><?=htmlspecialchars($dev_link)?></a>
    <p class="muted text-xs" style="margin:.25rem 0 0">
      Shown only outside production, so this flow can be completed without an inbox.
    </p>
  </div>
<?php endif; ?>

<form method="post" action="<?=site_url('verify-email/resend')?>" class="mt-6 space-y-4">
  <input type="hidden" name="<?=htmlspecialchars($this->security->get_csrf_token_name())?>"
         value="<?=htmlspecialchars($this->security->get_csrf_hash())?>">
  <button type="submit" class="btn btn-primary btn-block">Resend Verification Email</button>
  <p class="muted text-xs" style="margin:0">
    A new link replaces any earlier one, so only the most recent email will work.
  </p>
</form>

<div class="mt-6 space-y-3 text-sm text-slate-600">
  <p class="m-0">
    <strong>Wrong address?</strong>
    <a href="<?=site_url('dashboard/profile')?>">Change your email address</a> and we will
    send a fresh link to the new one. Nothing else in the dashboard is reachable until it
    is confirmed.
  </p>
</div>

<p class="ws-auth-aside">
  <form method="post" action="<?=site_url('logout')?>" class="inline-block m-0">
    <input type="hidden" name="<?=htmlspecialchars($this->security->get_csrf_token_name())?>"
           value="<?=htmlspecialchars($this->security->get_csrf_hash())?>">
    <button type="submit" class="btn btn-ghost btn-sm">Sign Out</button>
  </form>
</p>
