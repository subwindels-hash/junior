<?php defined('BASEPATH') OR exit('No direct script access allowed');
$e = function ($v) { return htmlspecialchars(is_scalar($v) ? (string)$v : (string)json_encode($v)); };
$result = $this->session->flashdata('standardvtu_result');
$filters = $filters ?? array('status' => '', 'service' => '', 'page' => 1, 'limit' => 20);
$tx_statuses = $tx_statuses ?? array();
$tx_services = $tx_services ?? array();
$profile_data = (!empty($profile['ok']) && is_array($profile['data'])) ? $profile['data'] : array();
$base_query = array_filter(array(
    'status'  => $filters['status'] ?? '',
    'service' => $filters['service'] ?? '',
    'limit'   => $filters['limit'] ?? 20,
), function ($v) { return $v !== '' && $v !== null; });
?>
<h2 class="mb-2" style="font-size:1.4rem;font-weight:600">StandardVTU tools</h2>
<?php if (!$provider): ?>
  <div class="card"><p class="muted">Add an active <span class="mono">STANDARDVTU_NG</span> provider in
    <a href="<?=site_url('admin/providers')?>">Providers</a> first.</p></div>
<?php return; endif; ?>
<p class="muted text-sm mb-4">Orders and wallet transfers here spend your StandardVTU vendor wallet directly. No panel customer is charged.</p>

<div class="card mb-4">
  <h3 class="card-title">Vendor account</h3>
  <?php if (!empty($balance['ok'])): ?>
    <p class="mb-2">Wallet balance: <strong><?=$e($balance['currency'])?> <?=$e(number_format((float)$balance['balance'], 2))?></strong></p>
  <?php else: ?>
    <p class="mb-2"><?=$e($balance['error'] ?? 'Balance unavailable')?></p>
  <?php endif; ?>
  <?php if (!empty($profile_data)): ?>
    <table class="table">
      <tbody>
        <?php foreach ($profile_data as $pk => $pv): if ($pv === '' || $pv === null) continue; ?>
          <tr><th><?=$e(ucwords(str_replace('_', ' ', (string)$pk)))?></th><td class="mono text-xs"><?=$e($pv)?></td></tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php elseif (!empty($profile['error'])): ?>
    <p class="muted text-xs"><?=$e($profile['error'])?></p>
  <?php endif; ?>
</div>

<?php
  $catalogue = $catalogue ?? array();
  $catalogue_labels = $catalogue_labels ?? array();
?>
<div class="card mb-4">
  <h3 class="card-title">What "Sync services" imports</h3>
  <p class="muted text-xs mb-2">
    Everything StandardVTU publishes reaches the catalogue, including services this panel has no row for yet —
    nothing is skipped because our list did not name it. Imported products arrive <strong>inactive, priced at vendor
    cost</strong>: price and switch them on in <a href="<?=site_url('admin/catalogue/vtu')?>">Admin &rarr; Catalogue</a>,
    where a whole network can also be switched on or off.
  </p>
  <table class="table">
    <tbody>
      <tr>
        <th>Data plans &amp; cable bouquets</th>
        <td class="text-xs">
          Every plan group in <span class="mono">GET /plans</span>, including a brand with no network row here
          (it is created on the spot). Bouquets are imported under their provider (DSTV, GOtv, StarTimes, …).
        </td>
      </tr>
      <?php foreach ($catalogue as $type => $names): ?>
        <tr>
          <th><?=$e($catalogue_labels[$type] ?? ucwords(str_replace('_', ' ', (string)$type)))?></th>
          <td class="text-xs">
            <?=$e(implode(', ', array_unique($names)))?>
            — one variable-amount row per network, priced by you.
          </td>
        </tr>
      <?php endforeach; ?>
      <tr>
        <th>Electricity</th>
        <td class="text-xs">
          One variable-amount row per disco StandardVTU can pay (<?=$e(implode(', ', array_values($discos ?? array('Ikeja Electric', 'Eko Electric', 'Abuja Electric', 'Ibadan Electric', 'Kano Electric'))))?>).
        </td>
      </tr>
    </tbody>
  </table>
</div>

<?php if (is_array($result)): ?>
<div class="card mb-4">
  <h3 class="card-title">Last order</h3>
  <table class="table"><tbody>
    <?php foreach ($result as $key => $value): ?>
      <tr><th><?=$e($key)?></th><td class="mono"><?=$e($value)?></td></tr>
    <?php endforeach; ?>
  </tbody></table>
</div>
<?php endif; ?>

<?php foreach ($services as $key => $service): ?>
<details class="card mb-2">
  <summary>
    <strong><?=$e($service['label'])?></strong>
    <?php if (!empty($service['admin_only'])): ?>
      <span class="badge badge-warning">Super-admin only</span>
    <?php endif; ?>
  </summary>
  <?php if (!empty($service['note'])): ?><p class="muted text-xs"><?=$e($service['note'])?></p><?php endif; ?>
  <form method="post" action="<?=site_url('admin/standardvtu/send')?>">
    <input type="hidden" name="<?=$this->security->get_csrf_token_name()?>" value="<?=$this->security->get_csrf_hash()?>">
    <input type="hidden" name="token" value="<?=$e($token)?>">
    <input type="hidden" name="service" value="<?=$e($key)?>">
    <?php foreach ($service['fields'] as $name => $f): $id = $key.'-'.$name; ?>
      <label class="label" for="<?=$e($id)?>"><?=$e($f['label'])?><?=$f['required'] ? '' : ' (optional)'?></label>
      <?php if ($f['type'] === 'select'): ?>
        <select class="select mb-2" id="<?=$e($id)?>" name="field[<?=$e($name)?>]">
          <?php foreach ($f['options'] as $option): ?><option value="<?=$e($option)?>"><?=$e($option)?></option><?php endforeach; ?>
        </select>
      <?php elseif ($f['type'] === 'textarea'): ?>
        <textarea class="input mb-2" id="<?=$e($id)?>" name="field[<?=$e($name)?>]" rows="3" <?=$f['required'] ? 'required' : ''?>></textarea>
      <?php else: ?>
        <input class="input mb-2" id="<?=$e($id)?>" name="field[<?=$e($name)?>]"
               <?php if ($f['type'] !== 'text'): ?>type="number" min="<?=$e($f['min'])?>" max="<?=$e($f['max'])?>" step="<?=$f['type'] === 'int' ? '1' : '0.01'?>"<?php endif; ?>
               <?=$f['required'] ? 'required' : ''?>>
      <?php endif; ?>
    <?php endforeach; ?>
    <label class="text-sm mb-2" style="display:block"><input type="checkbox" name="confirm" value="1" required>
      I want to spend my StandardVTU wallet on this.</label>
    <button class="btn btn-primary btn-sm" type="submit">Send</button>
  </form>
</details>
<?php endforeach; ?>

<div class="card mt-4">
  <h3 class="card-title">Check a transaction</h3>
  <form method="get" action="<?=site_url('admin/standardvtu')?>">
    <input class="input mb-2" name="reference" value="<?=$e($reference)?>" placeholder="Transaction reference" required>
    <button class="btn btn-ghost btn-sm" type="submit">Check</button>
  </form>
  <?php if ($lookup): ?>
    <p><?=!empty($lookup['ok']) ? $e($lookup['reference'].': '.$lookup['status']) : $e($lookup['error'])?></p>
  <?php endif; ?>
</div>

<div class="card mt-4">
  <h3 class="card-title">Recent StandardVTU transactions</h3>
  <form method="get" action="<?=site_url('admin/standardvtu')?>" class="row mb-4" style="gap:.5rem;flex-wrap:wrap;align-items:flex-end">
    <label class="text-xs">Status
      <select class="select" name="status">
        <option value="">All statuses</option>
        <?php foreach ($tx_statuses as $st): ?>
          <option value="<?=$e($st)?>"<?=($filters['status'] === $st) ? ' selected' : ''?>><?=$e(ucfirst($st))?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label class="text-xs">Service
      <select class="select" name="service">
        <option value="">All services</option>
        <?php foreach ($tx_services as $sv): ?>
          <option value="<?=$e($sv)?>"<?=($filters['service'] === $sv) ? ' selected' : ''?>><?=$e($sv)?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label class="text-xs">Per page
      <input class="input" type="number" name="limit" min="1" max="100" value="<?=(int)$filters['limit']?>" style="width:5.5rem">
    </label>
    <button class="btn btn-ghost btn-sm" type="submit">Filter</button>
    <?php if ($filters['status'] !== '' || $filters['service'] !== ''): ?>
      <a class="btn btn-ghost btn-sm" href="<?=site_url('admin/standardvtu')?>">Clear</a>
    <?php endif; ?>
  </form>
  <?php if (empty($transactions['ok'])): ?>
    <p class="muted"><?=$e($transactions['error'] ?? 'Unavailable')?></p>
  <?php else: $tx_rows = is_array($transactions['data']) ? $transactions['data'] : array(); ?>
    <?php if (empty($tx_rows)): ?>
      <p class="muted text-sm">No transactions match this filter.</p>
    <?php else: ?>
    <div class="overflow-x-auto"><table class="table">
      <thead><tr><th>Date</th><th>Reference</th><th>Service</th><th>Recipient</th><th>Amount</th><th>Status</th></tr></thead>
      <tbody>
      <?php foreach ($tx_rows as $row): if (!is_array($row)) continue; ?>
        <tr>
          <?php foreach (array('created_at', 'reference', 'service_type', 'recipient', 'amount', 'status') as $col): ?>
            <td><?=$e($row[$col] ?? '')?></td>
          <?php endforeach; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
    <div class="row justify-between mt-4" style="gap:.5rem;flex-wrap:wrap">
      <span class="muted text-xs">Page <?=(int)$filters['page']?></span>
      <div class="row" style="gap:.5rem">
        <?php if ((int)$filters['page'] > 1): ?>
          <a class="btn btn-ghost btn-sm" href="<?=site_url('admin/standardvtu?'.http_build_query(array_merge($base_query, array('page' => (int)$filters['page'] - 1))))?>">← Previous</a>
        <?php endif; ?>
        <?php if (count($tx_rows) >= (int)$filters['limit']): ?>
          <a class="btn btn-ghost btn-sm" href="<?=site_url('admin/standardvtu?'.http_build_query(array_merge($base_query, array('page' => (int)$filters['page'] + 1))))?>">Next →</a>
        <?php endif; ?>
      </div>
    </div>
  <?php endif; ?>
</div>
