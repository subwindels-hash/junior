<?php defined('BASEPATH') OR exit('No direct script access allowed');
/**
 * THE standard wallet block — the single component every wallet display on
 * the platform renders. The Dashboard wallet card is the master reference;
 * this partial reproduces it, so no page can invent its own balance
 * presentation, currency label or exchange rate.
 *
 * Three currencies can be in play at once and a balance shown in only one of
 * them is unanswerable:
 *
 *   - the WALLET's own currency — what the number literally is;
 *   - the BASE currency — what orders, prices and limits are denominated in,
 *     so "can I afford this?" is answered here;
 *   - the PAY currency (the default display currency) — what the customer is
 *     charged in when they top up, so "how much do I need to add?" is
 *     answered here.
 *
 * Whichever of the three coincide are printed once. The rate that produced
 * each secondary line is printed with it, because a converted figure nobody
 * can check is just a number. An unusable rate suppresses the line rather
 * than inventing one — a balance is never converted at a made-up rate.
 *
 * Optional standard chrome (all default off, so a bare call renders exactly
 * the number-and-equivalents block):
 *
 *   - $label string  header row heading, e.g. 'Wallet balance'
 *   - $badge bool    Base/Pay currency badge in that header row
 *   - $hint  bool    'Available for orders and in-app purchases.' under the
 *                    balance — the Dashboard's availability line
 *
 * @var object $wallet
 * @var string $size   'lg' (default) or 'sm'
 * @var string $label  optional header label
 * @var bool   $badge  optional currency badge
 * @var bool   $hint   optional availability hint
 */
$w_cur   = strtoupper((string)($wallet->currency ?? marvy_base_currency()));
$balance = (string)($wallet->balance ?? '0');
$base    = marvy_base_currency();
$pay     = marvy_pay_currency();
$size    = $size ?? 'lg';
$label   = isset($label) ? trim((string)$label) : '';
$badge   = !empty($badge);
$hint    = !empty($hint);

// Units of X per 1 base, or null when the rate is unusable — a balance is
// never converted at an invented rate.
$rate_of = function ($code) use ($base) {
    if (strtoupper((string)$code) === $base) return '1.00000000';
    $r = (string)marvy_display_rate($code);
    return (is_numeric($r) && (float)$r > 0) ? $r : null;
};

$w_rate = $rate_of($w_cur);
// The balance expressed in the accounting currency.
$in_base = $w_rate === null ? null : bcdiv($balance, $w_rate, 8);

$lines = array();
if ($in_base !== null && $w_cur !== $base) {
    $lines[] = array($in_base, $base, marvy_rate_line($w_rate, $w_cur, $base));
}
if ($in_base !== null && $w_cur !== strtoupper((string)$pay) && strtoupper((string)$pay) !== $base) {
    $p_rate = $rate_of($pay);
    if ($p_rate !== null) {
        $lines[] = array(bcmul($in_base, $p_rate, 8), $pay, marvy_rate_line($p_rate, $pay, $base));
    }
}
?>
<?php if ($label !== '' || $badge): ?>
<div class="row justify-between" style="align-items:center">
  <?php if ($label !== ''): ?><div class="card-meta"><?=htmlspecialchars($label)?></div><?php endif; ?>
  <?php if ($badge): ?>
  <span class="badge badge-default">Base: <?=htmlspecialchars($base)?><?php if ($pay !== $base): ?> · Pay: <?=htmlspecialchars($pay)?><?php endif; ?></span>
  <?php endif; ?>
</div>
<?php endif; ?>
<div class="<?=$size === 'sm' ? 'mt-1 text-3xl font-bold' : 'ws-stat-value'?>" style="font-family:var(--font-display)">
  <?=marvy_money($balance, $w_cur)?>
</div>
<?php foreach ($lines as $l): list($amount, $code, $rate_line) = $l; ?>
  <div class="text-xs muted mt-1">
    ≈ <?=marvy_money($amount, $code)?>
    <?php if ($rate_line !== ''): ?><span class="mono">· <?=html_escape($rate_line)?></span><?php endif; ?>
  </div>
<?php endforeach; ?>
<?php if ($hint): ?>
<p class="hint">Available for orders and in-app purchases.</p>
<?php endif; ?>
