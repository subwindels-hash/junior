<?php defined('BASEPATH') OR exit('No direct script access allowed');
$perms = $permissions ?? array();
$has   = function ($k) use ($perms) { return in_array('*', $perms, true) || in_array($k, $perms, true); };
$csrf  = function () { return '<input type="hidden" name="'.htmlspecialchars($this->security->get_csrf_token_name())
    .'" value="'.htmlspecialchars($this->security->get_csrf_hash()).'" readonly>'; };
$can_price = $has('pricing.manage');

$variable = $domain === 'vtu' && in_array($product->service_type, array('AIRTIME','ELECTRICITY'), true);
$fee_range = $domain === 'vtu' && in_array($product->service_type, array('BETTING','VIRTUAL_CARD'), true);
$price_label = 'Price';
if ($domain === 'vtu') {
    if ($product->service_type === 'BULK_SMS') $price_label = 'Price / SMS page';
    elseif ($product->service_type === 'SMM') $price_label = 'Price / 1,000 units';
    elseif ($product->service_type === 'BETTING') $price_label = 'Surcharge fee';
    elseif ($product->service_type === 'VIRTUAL_CARD') $price_label = 'Creation fee';
}
$margin = ($product->price !== null && $product->provider_cost !== null)
    ? bcsub((string)$product->price, (string)$product->provider_cost, 8) : null;
$fmt_domain = function ($amt) use ($domain) {
    return $domain === 'vtu' ? marvy_naira($amt) : marvy_money($amt);
};
?>
<div class="row justify-between mb-4" style="align-items:flex-start;flex-wrap:wrap;gap:.75rem">
  <div>
    <a class="text-sm muted" href="<?=site_url('admin/catalogue/'.$domain)?>">← <?=htmlspecialchars(CatalogueService::label($domain))?></a>
    <h2 class="mb-0" style="font-size:1.4rem;font-weight:600"><?=htmlspecialchars((string)((isset($product->name) && (string)$product->name !== '') ? $product->name : ($product->service_name ?? $product->code)))?></h2>
    <p class="muted text-sm">
      <span class="mono"><?=htmlspecialchars((string)$product->code)?></span> ·
      <?php if ($product->is_active): ?>
        <span class="badge badge-success">On sale</span>
      <?php else: ?>
        <span class="badge badge-default">Off sale</span>
      <?php endif; ?>
      <?php if ($product->price === null && !$variable): ?>
        <span class="badge badge-warning">no price</span>
      <?php endif; ?>
    </p>
  </div>
  <?php if ($can_price): ?>
  <?php $product_label = (string)((isset($product->name) && (string)$product->name !== '') ? $product->name : ($product->service_name ?? $product->code)); ?>
  <div class="row" style="gap:.5rem;flex-wrap:wrap">
    <form method="post" action="<?=site_url('admin/catalogue/'.$domain.'/'.$product->public_id.'/status')?>">
      <?=$csrf()?>
      <input type="hidden" name="is_active" value="<?=$product->is_active ? '0' : '1'?>">
      <button class="btn <?=$product->is_active ? 'btn-secondary' : 'btn-primary'?>" type="submit">
        <?=$product->is_active ? 'Take off sale' : 'Put on sale'?>
      </button>
    </form>
    <form method="post" action="<?=site_url('admin/catalogue/'.$domain.'/'.$product->public_id.'/delete')?>"
          data-confirm="Permanently delete &quot;<?=htmlspecialchars($product_label)?>&quot;? Products with order history cannot be deleted and must be taken off sale instead.">
      <?=$csrf()?>
      <button class="btn btn-danger" type="submit">Delete</button>
    </form>
  </div>
  <?php endif; ?>
</div>

<div class="grid grid-2" style="gap:1rem;align-items:start">
  <div class="card">
    <h3 class="text-sm font-semibold mb-2">Pricing today</h3>
    <table class="table">
      <tbody>
        <?php if ($variable): ?>
          <tr><th>Price</th><td class="muted">Customer names the amount</td></tr>
          <tr><th>Discount</th><td class="mono"><?=htmlspecialchars(rtrim(rtrim((string)$product->discount_percent, '0'), '.'))?>%</td></tr>
          <tr><th>Limits</th><td class="mono">
            <?=$product->min_amount === null ? 'no minimum' : $fmt_domain($product->min_amount)?>
            –
            <?=$product->max_amount === null ? 'no maximum' : $fmt_domain($product->max_amount)?>
          </td></tr>
        <?php else: ?>
          <tr><th><?=htmlspecialchars($price_label)?></th><td class="mono">
            <?=$product->price === null ? '<span class="badge badge-warning">not set</span>' : $fmt_domain($product->price)?>
          </td></tr>
          <?php if ($fee_range): ?>
          <tr><th>Limits</th><td class="mono">
            <?=$product->min_amount === null ? 'no minimum' : $fmt_domain($product->min_amount)?>
            –
            <?=$product->max_amount === null ? 'no maximum' : $fmt_domain($product->max_amount)?>
          </td></tr>
          <?php endif; ?>
          <tr><th>Vendor cost</th><td class="mono">
            <?=$product->provider_cost === null ? '—' : $fmt_domain($product->provider_cost)?>
          </td></tr>
          <tr><th>Margin</th><td class="mono">
            <?php if ($margin === null): ?>—<?php else: ?>
              <span class="<?=bccomp($margin, '0', 8) < 0 ? 'badge badge-danger' : ''?>"><?=$fmt_domain($margin)?></span>
            <?php endif; ?>
          </td></tr>
        <?php endif; ?>
        <tr><th>Provider</th><td>
          <?php if (CatalogueService::is_orphaned($domain, $product)): ?>
            <span class="badge badge-danger">Orphaned</span>
          <?php elseif (!empty($provider_name)): ?>
            <?=htmlspecialchars((string)$provider_name)?>
          <?php else: ?>
            <span class="muted">Unassigned</span>
          <?php endif; ?>
        </td></tr>
        <tr><th>Sort order</th><td class="mono"><?=(int)$product->sorting?></td></tr>
        <tr><th>Last changed</th><td class="text-xs muted"><?=htmlspecialchars((string)$product->updated_at)?></td></tr>
      </tbody>
    </table>
    <?php if (!$product->is_active): ?>
      <p class="text-xs muted">
        Off-sale rows are invisible to customers everywhere — storefront, dashboard and
        API — and the buying path refuses them even by direct code.
      </p>
    <?php endif; ?>
  </div>

  <div class="card">
    <h3 class="text-sm font-semibold mb-2">Edit</h3>
    <?php if (!$can_price): ?>
      <p class="muted text-sm">You can see what is on sale but not change it — that needs
        the <span class="mono">pricing.manage</span> permission.</p>
    <?php else: ?>
    <form method="post" action="<?=site_url('admin/catalogue/'.$domain.'/'.$product->public_id.'/update')?>"
          class="grid" style="gap:.75rem">
      <?=$csrf()?>
      <?php $this->load->view('admin/catalogue/_form', array(
          'domain' => $domain, 'options' => $options, 'product' => $product)); ?>
      <div class="row" style="justify-content:flex-end">
        <a class="btn btn-ghost" href="<?=site_url('admin/catalogue/'.$domain)?>">Cancel</a>
        <button type="submit" class="btn btn-primary">Save changes</button>
      </div>
    </form>
    <?php endif; ?>
  </div>
</div>
