<?php defined('BASEPATH') OR exit('No direct script access allowed');
/**
 * The three status axes of a marketplace order, side by side and never
 * collapsed into one badge: what the MONEY is doing (payment), what the
 * ORDER is doing (escrow lifecycle), what the GOODS are doing (fulfilment).
 * A completed payment does not mean delivered goods, and neither means the
 * vendor-side settlement has happened — showing them as one number is how
 * those get confused.
 *
 * Expects: $order, $payment_status, $fulfilment_status.
 */
$pay    = (string) $payment_status;
$state  = (string) $order->status;
$fulfil = (string) $fulfilment_status;
// if/elseif rather than stacked ternaries: PHP 8 forbids unparenthesized
// nested ternaries at compile time, and a badge colour is not worth the
// parentheses arithmetic.
if ($pay === 'PAID') { $pay_class = 'badge-success'; }
elseif (in_array($pay, array('UNPAID', 'FAILED'), true)) { $pay_class = 'badge-danger'; }
elseif (in_array($pay, array('PENDING', 'PARTIALLY_REFUNDED'), true)) { $pay_class = 'badge-warning'; }
else { $pay_class = 'badge-default'; }
if ($state === 'COMPLETED') { $state_class = 'badge-success'; }
elseif ($state === 'ON_HOLD') { $state_class = 'badge-warning'; }
elseif (in_array($state, array('REFUNDED', 'CANCELLED'), true)) { $state_class = 'badge-danger'; }
else { $state_class = 'badge-default'; }
if (in_array($fulfil, array('FULFILLED', 'DELIVERED'), true)) { $fulfil_class = 'badge-success'; }
elseif (in_array($fulfil, array('REVOKED', 'RETURNED', 'CANCELLED'), true)) { $fulfil_class = 'badge-danger'; }
else { $fulfil_class = 'badge-default'; }
?>
<div class="row mb-3" style="gap:1.25rem;flex-wrap:wrap" data-order-axes>
  <div><div class="text-xs muted mb-1">Payment</div><span class="badge <?=$pay_class?>"><?=htmlspecialchars($pay)?></span></div>
  <div><div class="text-xs muted mb-1">Order</div><span class="badge <?=$state_class?>"><?=htmlspecialchars($state)?></span></div>
  <div><div class="text-xs muted mb-1">Fulfilment</div><span class="badge <?=$fulfil_class?>"><?=htmlspecialchars($fulfil)?></span></div>
</div>
