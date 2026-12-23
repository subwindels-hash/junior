<?php defined('BASEPATH') OR exit('No direct script access allowed');
$e = function ($v) { return htmlspecialchars(is_scalar($v) ? (string)$v : (string)json_encode($v)); };
$result = $this->session->flashdata('standardvtu_result');
?>
<h2 class="mb-2" style="font-size:1.4rem;font-weight:600">StandardVTU services</h2>
<?php if (!$provider): ?>
  <div class="card"><p class="muted">Add an active <span class="mono">STANDARDVTU_NG</span> provider in
    <a href="<?=site_url('admin/providers')?>">Providers</a> first.</p></div>
<?php return; endif; ?>
<p class="muted text-sm mb-4">Orders here are paid from your StandardVTU wallet. No customer is charged.</p>

<div class="card mb-4">
  <?php if (!empty($balance['ok'])): ?>
    <p>Wallet balance: <strong><?=$e($balance['currency'])?> <?=$e(number_format((float)$balance['balance'], 2))?></strong>
    <?php if (!empty($profile['ok'])): ?>
      <span class="muted">· <?=$e($profile['data']['username'] ?? '')?> (<?=$e($profile['data']['account_level'] ?? '')?>)</span>
    <?php endif; ?></p>
  <?php else: ?>
    <p><?=$e($balance['error'] ?? 'Balance unavailable')?></p>
  <?php endif; ?>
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
  <summary><strong><?=$e($service['label'])?></strong></summary>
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
  <?php if (empty($transactions['ok'])): ?>
    <p class="muted"><?=$e($transactions['error'] ?? 'Unavailable')?></p>
  <?php else: ?>
    <div class="overflow-x-auto"><table class="table">
      <thead><tr><th>Date</th><th>Reference</th><th>Service</th><th>Recipient</th><th>Amount</th><th>Status</th></tr></thead>
      <tbody>
      <?php foreach ($transactions['data'] as $row): if (!is_array($row)) continue; ?>
        <tr>
          <?php foreach (array('created_at', 'reference', 'service_type', 'recipient', 'amount', 'status') as $col): ?>
            <td><?=$e($row[$col] ?? '')?></td>
          <?php endforeach; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php endif; ?>
</div>
