<?php defined('BASEPATH') OR exit('No direct script access allowed');
$csrf = '<input type="hidden" name="'.htmlspecialchars($this->security->get_csrf_token_name()).'" value="'.htmlspecialchars($this->security->get_csrf_hash()).'">'; ?>
<div class="container py-6">
  <div class="row justify-between mb-4"><h1>Saved shipping addresses</h1><a class="btn btn-primary" href="<?=site_url('dashboard/addresses/new')?>">Add address</a></div>
  <p class="muted">Choose a different address at checkout. Changing or removing a saved address does not edit previous shipments.</p>
  <?php if (!$addresses): ?><p>No saved addresses yet.</p><?php endif; ?>
  <?php foreach ($addresses as $address): $id = rawurlencode((string)$address->public_id); ?>
  <div class="card mb-4"><p><strong><?=htmlspecialchars((string)$address->full_name)?></strong> <?=!empty($address->is_default) ? ' · Default' : ''?><br>
    <?=htmlspecialchars((string)$address->phone)?><br><?=htmlspecialchars((string)$address->line1)?><?php if ($address->line2): ?>, <?=htmlspecialchars((string)$address->line2)?><?php endif; ?><br>
    <?=htmlspecialchars((string)$address->city)?>, <?=htmlspecialchars((string)$address->state)?> <?=htmlspecialchars((string)$address->postal_code)?><br><?=htmlspecialchars((string)$address->country_code)?></p>
    <div class="row" style="gap:.5rem;flex-wrap:wrap"><a class="btn btn-secondary btn-sm" href="<?=site_url('dashboard/addresses/'.$id.'/edit')?>">Edit</a>
      <?php if (empty($address->is_default)): ?><form method="post" action="<?=site_url('dashboard/addresses/'.$id.'/default')?>"><?=$csrf?><button class="btn btn-ghost btn-sm">Set default</button></form><?php endif; ?>
      <form method="post" action="<?=site_url('dashboard/addresses/'.$id.'/remove')?>" data-confirm="Remove this saved address?"><?=$csrf?><button class="btn btn-ghost btn-sm">Remove</button></form></div>
  </div><?php endforeach; ?>
  <div class="row" style="gap:.5rem;align-items:center"><?php if ($page > 1): ?><a class="btn btn-ghost" href="<?=site_url('dashboard/addresses?page='.(int)($page - 1))?>">Previous</a><?php endif; ?><span>Page <?=(int)$page?></span><?php if ($page * $per_page < $total): ?><a class="btn btn-ghost" href="<?=site_url('dashboard/addresses?page='.(int)($page + 1))?>">Next</a><?php endif; ?></div>
  <a class="btn btn-ghost" href="<?=site_url('checkout')?>">Return to checkout</a>
</div>
