<?php defined('BASEPATH') OR exit('No direct script access allowed');
$path = $address ? 'dashboard/addresses/'.rawurlencode((string)$address->public_id).'/save' : 'dashboard/addresses/save';
$fields = array('full_name'=>array('Recipient full name',160,true), 'phone'=>array('Recipient phone',32,true),
 'country_code'=>array('Country code (e.g. NG)',2,true), 'state'=>array('State or province',120,true),
 'city'=>array('City',120,true), 'line1'=>array('Street address and house number',255,true),
 'line2'=>array('Building details (optional)',255,false), 'postal_code'=>array('Postal code (optional)',32,false)); ?>
<div class="container py-6"><h1><?=htmlspecialchars($title)?></h1>
<p class="muted">Use an address where the recipient can receive this shipment.</p>
<form class="card stack" method="post" action="<?=site_url($path)?>">
<input type="hidden" name="<?=htmlspecialchars($this->security->get_csrf_token_name())?>" value="<?=htmlspecialchars($this->security->get_csrf_hash())?>">
<?php foreach ($fields as $name=>$field): ?><label class="field"><span class="label"><?=htmlspecialchars($field[0])?></span>
<input class="input" name="<?=$name?>" type="<?=$name === 'phone' ? 'tel' : 'text'?>" maxlength="<?=$field[1]?>" <?=$field[2] ? 'required' : ''?> value="<?=htmlspecialchars((string)($address->$name ?? ''))?>"></label><?php endforeach; ?>
<div class="row" style="gap:.5rem"><button class="btn btn-primary">Save address</button><a class="btn btn-ghost" href="<?=site_url('dashboard/addresses')?>">Cancel</a></div></form></div>
