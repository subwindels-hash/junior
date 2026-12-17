<?php defined('BASEPATH') OR exit('No direct script access allowed');
$l = $listing; // null = create
$old = function ($key, $default = '') use ($l) { return $l !== null ? ($l->{$key} ?? $default) : $default; };
$currency_options = !empty($currencies) ? $currencies : array((object)array(
    'code' => marvy_base_currency(), 'name' => marvy_base_currency(), 'symbol' => marvy_base_currency(), 'is_active' => 1,
));
$selected_currency = strtoupper((string)$old('currency', marvy_base_currency()));
?>
<div class="row justify-between mb-4">
  <div><h2 class="card-title mb-0"><?=$l ? 'Edit listing' : 'New listing'?></h2>
  <p class="muted text-sm">Platform catalogue entry — you are selling on behalf of Windels Social Panel. Buyers always pay the server-side price saved here.</p></div>
  <a class="btn btn-ghost btn-sm" href="<?=site_url('admin/marketplace?tab=listings')?>">← Listings</a>
</div>
<form class="card" style="max-width:46rem" method="post" enctype="multipart/form-data"
      action="<?=site_url($l ? 'admin/marketplace/listings/'.$l->public_id.'/save' : 'admin/marketplace/listings/save')?>">
  <input type="hidden" name="<?=$this->security->get_csrf_token_name()?>" value="<?=$this->security->get_csrf_hash()?>">
  <label class="label" for="title">Title</label>
  <input class="input mb-3" id="title" name="title" maxlength="140" required value="<?=htmlspecialchars((string)$old('title'))?>">
  <label class="label" for="category">Category</label>
  <select class="select mb-3" id="category" name="category" required>
    <option value="">Choose a category…</option>
    <?php foreach ($categories as $category): ?>
    <option value="<?=htmlspecialchars($category->slug)?>" <?=$old('category') === $category->slug ? 'selected' : ''?>><?=htmlspecialchars($category->name)?> (<?=htmlspecialchars($category->slug)?>)</option>
    <?php endforeach; ?>
  </select>
  <label class="label" for="description">Description</label>
  <div class="ws-rte" data-rte data-upload-url="<?=site_url('admin/marketplace/upload-description-image')?>">
    <div class="ws-rte-toolbar">
      <button type="button" class="ws-rte-btn" data-cmd="bold" title="Bold"><strong>B</strong></button>
      <button type="button" class="ws-rte-btn" data-cmd="italic" title="Italic"><em>I</em></button>
      <button type="button" class="ws-rte-btn" data-cmd="underline" title="Underline"><u>U</u></button>
      <span class="ws-rte-sep"></span>
      <button type="button" class="ws-rte-btn" data-cmd="formatBlock" data-value="H3" title="Heading">H</button>
      <button type="button" class="ws-rte-btn" data-cmd="formatBlock" data-value="P" title="Paragraph">P</button>
      <span class="ws-rte-sep"></span>
      <button type="button" class="ws-rte-btn" data-cmd="insertUnorderedList" title="Bullet list">• List</button>
      <button type="button" class="ws-rte-btn" data-cmd="insertOrderedList" title="Numbered list">1. List</button>
      <span class="ws-rte-sep"></span>
      <button type="button" class="ws-rte-btn" data-cmd="createLink" title="Link">Link</button>
      <button type="button" class="ws-rte-btn" data-cmd="image" title="Insert image">Image</button>
      <button type="button" class="ws-rte-btn" data-cmd="removeFormat" title="Clear formatting">Clear</button>
    </div>
    <div class="ws-rte-editor" data-rte-editor contenteditable="true"><?=marvy_product_description_html((string)$old('description'))?></div>
    <textarea id="description" name="description" data-rte-input required style="position:absolute;left:-9999px;width:1px;height:1px;opacity:0" aria-hidden="true"><?=htmlspecialchars((string)$old('description'))?></textarea>
    <input type="file" accept="image/*" data-rte-file style="display:none">
  </div>
  <p class="text-xs muted mb-3">Format the description and insert product images with the toolbar.</p>
  <div class="row" style="gap:1rem;flex-wrap:wrap">
    <div style="flex:1;min-width:12rem">
      <label class="label" for="price">Price</label>
      <input class="input mb-3" id="price" name="price" inputmode="decimal" required value="<?=htmlspecialchars((string)$old('price'))?>">
    </div>
    <div style="flex:0 0 11rem;min-width:11rem">
      <label class="label" for="currency">Currency</label>
      <select class="select mb-3" id="currency" name="currency" required>
        <?php foreach ($currency_options as $currency): $code = strtoupper((string)$currency->code); ?>
        <option value="<?=htmlspecialchars($code)?>" <?=$selected_currency === $code ? 'selected' : ''?>><?=htmlspecialchars($code)?><?=empty($currency->symbol) ? '' : ' — '.htmlspecialchars($currency->symbol)?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div style="flex:1;min-width:12rem">
      <label class="label" for="promo_price">Promotional price (optional)</label>
      <input class="input mb-3" id="promo_price" name="promo_price" inputmode="decimal" placeholder="Leave empty for none" value="<?=htmlspecialchars((string)$old('promo_price'))?>">
      <p class="text-xs muted mb-3">Enter list and promo prices in the selected currency. Buyers are charged the converted <?=htmlspecialchars(marvy_base_currency())?> amount.</p>
    </div>
  </div>
  <div class="row" style="gap:1rem;flex-wrap:wrap">
    <div style="flex:1;min-width:10rem">
      <label class="label" for="stock">Stock (empty = unlimited)</label>
      <input class="input mb-3" id="stock" name="stock" type="number" min="0" value="<?=htmlspecialchars((string)$old('stock'))?>">
    </div>
    <div style="flex:1;min-width:10rem">
      <label class="label" for="delivery_days">Delivery window (days)</label>
      <input class="input mb-3" id="delivery_days" name="delivery_days" type="number" min="0" max="90" required value="<?=htmlspecialchars((string)$old('delivery_days', 3))?>">
    </div>
    <div style="flex:1;min-width:10rem">
      <label class="label" for="product_type">Product type</label>
      <select class="select mb-3" id="product_type" name="product_type" <?=$l ? 'disabled' : ''?>>
        <option value="DIGITAL" <?=$old('product_type', 'DIGITAL') === 'DIGITAL' ? 'selected' : ''?>>Digital Product (file, link or staff-provided delivery)</option>
        <option value="PHYSICAL" <?=$old('product_type') === 'PHYSICAL' ? 'selected' : ''?>>Physical Product (shipped)</option>
      </select>
      <?php if ($l): ?><input type="hidden" name="product_type" value="<?=htmlspecialchars((string)$l->product_type)?>"><p class="text-xs muted">Product type is locked to protect existing orders. Create a new listing to use a different type.</p>
      <?php else: ?><p class="text-xs muted">Physical products require a SKU and shipping details below.</p><?php endif; ?>
    </div>
  </div>
  <?php if (!$l): ?>
  <div id="physical-create-fields" class="card mb-4">
    <h3 class="card-title">Physical product shipping details</h3>
    <p class="text-xs muted">For physical products only. SKU is required; all physical products require shipping. Weight and dimensions are optional.</p>
    <label class="field"><span class="label">SKU or product code</span><input class="input" name="sku" maxlength="64"></label>
    <label class="field"><span class="label">Weight (grams)</span><input class="input" name="weight_grams" type="number" min="0" step="1"></label>
    <div class="row" style="gap:.5rem;flex-wrap:wrap">
      <label class="field"><span class="label">Length (cm)</span><input class="input" name="length_cm" type="number" min="0" step="0.01"></label>
      <label class="field"><span class="label">Width (cm)</span><input class="input" name="width_cm" type="number" min="0" step="0.01"></label>
      <label class="field"><span class="label">Height (cm)</span><input class="input" name="height_cm" type="number" min="0" step="0.01"></label>
    </div>
  </div>
  <?php endif; ?>
  <?php if (!$l): ?><label class="label" for="initial_status">Product availability</label>
  <select class="select mb-3" id="initial_status" name="initial_status"><option value="ACTIVE">Active — available in the shop</option><option value="PAUSED">Paused — not available to customers</option></select>
  <p class="text-xs muted">You can change availability later from the listing management page.</p><?php endif; ?>
  <label class="label" for="images">Shelf images (optional)</label>
  <?php if (!empty($listing_images)): ?>
    <div class="row mb-2" style="gap:.75rem;flex-wrap:wrap;align-items:flex-start">
      <?php foreach ($listing_images as $idx => $img): ?>
        <div style="width:7.5rem">
          <img alt="" src="<?=base_url($img->storage_key)?>" style="width:7.5rem;height:7.5rem;object-fit:contain;background:var(--surface-muted,#f8fafc);border:1px solid var(--slate-200,#e2e8f0);border-radius:.5rem;display:block;padding:.25rem">
          <label class="text-xs muted mt-1" style="display:flex;gap:.35rem;align-items:center;cursor:pointer">
            <input type="checkbox" name="remove_image_ids[]" value="<?=(int)$img->id?>">
            Remove
          </label>
          <?php if ($idx === 0): ?><div class="text-xs muted">Primary</div><?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
  <?php elseif ($l && !empty($l->image)): ?>
    <div class="mb-2"><img alt="" src="<?=base_url($l->image)?>" style="width:6rem;height:6rem;object-fit:contain;background:var(--surface-muted,#f8fafc);border-radius:.5rem;display:block;padding:.25rem"></div>
  <?php endif; ?>
  <input class="input mb-3" id="images" name="images[]" type="file" accept="image/*" multiple>
  <p class="text-xs muted mb-3">You can select more than one image. Uploaded images are validated and re-encoded before being stored. The first image is used as the main shelf image.</p>
  <label class="row mb-4" style="gap:.5rem;align-items:center">
    <input type="checkbox" name="is_featured" value="1" <?=$l && (int)$l->is_featured === 1 ? 'checked' : ''?>>
    <span>Show on the storefront's featured shelf</span>
  </label>
  <div class="row" style="gap:.5rem">
    <button class="btn btn-primary" type="submit"><?=$l ? 'Save changes' : 'Save listing'?></button>
    <a class="btn btn-ghost" href="<?=site_url('admin/marketplace?tab=listings')?>">Cancel</a>
  </div>
</form>

<?php if ($l && strtoupper((string)$l->product_type) === 'DIGITAL'): ?>
<div class="card mt-4" style="max-width:46rem">
  <h3 class="card-title">Digital delivery</h3>
  <p class="muted text-sm mb-3">
    Choose one delivery method: upload a file (private, secure download) or paste an external download link (e.g. Google Drive).
  </p>

  <?php if (!empty($digital_product)): ?>
    <?php if (!empty($digital_product->download_url)): ?>
      <p class="text-sm mb-2">
        Current download link:
        <a href="<?=htmlspecialchars($digital_product->download_url)?>" target="_blank" rel="noopener" style="word-break:break-all"><?=htmlspecialchars($digital_product->download_url)?></a>
      </p>
    <?php endif; ?>
    <?php if (!empty($digital_product->storage_key)): ?>
      <p class="text-sm mb-2">
        Current file: <strong><?=htmlspecialchars($digital_product->original_filename)?></strong>
        <?php if (!empty($digital_product->size_bytes)): ?>(<?=number_format((int)$digital_product->size_bytes / 1048576, 2)?> MB)<?php endif; ?>
      </p>
    <?php endif; ?>
    <?php if (empty($digital_product->download_url) && empty($digital_product->storage_key)): ?>
      <p class="muted text-sm mb-3">No file or download link attached yet — this listing cannot be delivered automatically until one is added.</p>
    <?php endif; ?>
  <?php else: ?>
    <p class="muted text-sm mb-3">No digital delivery set yet — this listing cannot be delivered automatically until a file or download link is added.</p>
  <?php endif; ?>

  <h4 class="label mb-2" style="font-size:.9rem">Option 1: Upload a file</h4>
  <p class="muted text-xs mb-2">Uploaded to private storage. The customer gets an authenticated, expiring download link after payment clears.</p>
  <form method="post" action="<?=site_url('admin/marketplace/listings/'.$l->public_id.'/digital-file')?>" enctype="multipart/form-data" class="row mb-4" style="gap:.5rem;align-items:flex-end;flex-wrap:wrap">
    <input type="hidden" name="<?=$this->security->get_csrf_token_name()?>" value="<?=$this->security->get_csrf_hash()?>">
    <label class="field mb-0" style="flex:1;min-width:16rem"><span class="label">Choose file (max 200 MB)</span>
      <input class="input" type="file" name="file" required></label>
    <label class="field mb-0"><span class="label">Download limit (blank = unlimited)</span>
      <input class="input mono" type="number" min="1" name="download_limit" style="width:9rem"
             value="<?=htmlspecialchars((string)($digital_product->download_limit ?? ''))?>"></label>
    <label class="field mb-0"><span class="label">Link valid for (hours)</span>
      <input class="input mono" type="number" min="1" name="link_ttl_hours" style="width:9rem"
             value="<?=htmlspecialchars((string)($digital_product->link_ttl_hours ?? 168))?>"></label>
    <button class="btn btn-primary" type="submit">Upload file</button>
  </form>

  <hr class="mb-4" style="border:none;border-top:1px solid var(--slate-200,#e2e8f0)">

  <h4 class="label mb-2" style="font-size:.9rem">Option 2: External download link (Google Drive, etc.)</h4>
  <p class="muted text-xs mb-2">Paste any download link (Google Drive or any other link). The customer will be sent to this link after purchase (access is still gated by your download limit). You can update this link at any time.</p>
  <form method="post" action="<?=site_url('admin/marketplace/listings/'.$l->public_id.'/digital-link')?>" class="row" style="gap:.5rem;align-items:flex-end;flex-wrap:wrap">
    <input type="hidden" name="<?=$this->security->get_csrf_token_name()?>" value="<?=$this->security->get_csrf_hash()?>">
    <label class="field mb-0" style="flex:1;min-width:18rem"><span class="label">Download link</span>
      <input class="input" type="text" name="download_url" placeholder="https://drive.google.com/... (leave empty to remove)"
             value="<?=htmlspecialchars((string)($digital_product->download_url ?? ''))?>"></label>
    <label class="field mb-0"><span class="label">Download limit (blank = unlimited)</span>
      <input class="input mono" type="number" min="1" name="download_limit" style="width:9rem"
             value="<?=htmlspecialchars((string)($digital_product->download_limit ?? ''))?>"></label>
    <label class="field mb-0"><span class="label">Access link valid for (hours)</span>
      <input class="input mono" type="number" min="1" name="link_ttl_hours" style="width:9rem"
             value="<?=htmlspecialchars((string)($digital_product->link_ttl_hours ?? 168))?>"></label>
    <button class="btn btn-primary" type="submit">Save link</button>
  </form>
</div>
<?php endif; ?>

<?php if ($l && strtoupper((string)$l->product_type) === 'PHYSICAL'): ?>
<div class="card mt-4" style="max-width:46rem">
  <h3 class="card-title">Shipping details</h3>
  <p class="muted text-sm mb-3">
    SKU, weight and package dimensions used by the shipping method calculator at checkout and shown
    to fulfilment staff on the shipment queue. Required before this listing can be sold.
  </p>
  <?php if (empty($physical_product)): ?>
    <p class="muted text-sm mb-3">No SKU set yet — this listing cannot be fulfilled correctly until one is saved.</p>
  <?php endif; ?>
  <form method="post" action="<?=site_url('admin/marketplace/listings/'.$l->public_id.'/physical')?>" class="row" style="gap:.5rem;align-items:flex-end;flex-wrap:wrap">
    <input type="hidden" name="<?=$this->security->get_csrf_token_name()?>" value="<?=$this->security->get_csrf_hash()?>">
    <label class="field mb-0" style="min-width:12rem"><span class="label">SKU</span>
      <input class="input mono" type="text" name="sku" maxlength="64" required
             value="<?=htmlspecialchars((string)($physical_product->sku ?? ''))?>"></label>
    <label class="field mb-0"><span class="label">Weight (grams)</span>
      <input class="input mono" type="number" min="0" name="weight_grams" style="width:9rem"
             value="<?=htmlspecialchars((string)($physical_product->weight_grams ?? ''))?>"></label>
    <label class="field mb-0"><span class="label">Length (cm)</span>
      <input class="input mono" type="number" min="0" step="0.01" name="length_cm" style="width:8rem"
             value="<?=htmlspecialchars((string)($physical_product->length_cm ?? ''))?>"></label>
    <label class="field mb-0"><span class="label">Width (cm)</span>
      <input class="input mono" type="number" min="0" step="0.01" name="width_cm" style="width:8rem"
             value="<?=htmlspecialchars((string)($physical_product->width_cm ?? ''))?>"></label>
    <label class="field mb-0"><span class="label">Height (cm)</span>
      <input class="input mono" type="number" min="0" step="0.01" name="height_cm" style="width:8rem"
             value="<?=htmlspecialchars((string)($physical_product->height_cm ?? ''))?>"></label>
    <?php if (isset($physical_product->requires_shipping) && (int)$physical_product->requires_shipping !== 1): ?>
    <p class="alert alert-warning">This legacy physical listing was configured without shipping. Its setting is preserved to protect existing orders; create a new physical listing for shipped products.</p>
    <?php else: ?><p class="text-sm muted">Shipping is required for this physical product.</p><?php endif; ?>
    <button class="btn btn-primary" type="submit">Save shipping details</button>
  </form>
</div>
<?php endif; ?>

<style>
.ws-rte{border:1px solid var(--slate-200,#e2e8f0);border-radius:.75rem;overflow:hidden;background:var(--surface,#fff)}
.ws-rte-toolbar{display:flex;flex-wrap:wrap;gap:.25rem;padding:.5rem;border-bottom:1px solid var(--slate-200,#e2e8f0);background:var(--surface-muted,#f8fafc)}
.ws-rte-btn{border:1px solid var(--slate-200,#e2e8f0);background:var(--surface,#fff);border-radius:.4rem;padding:.3rem .55rem;font-size:.8rem;cursor:pointer;line-height:1.2}
.ws-rte-btn:hover{background:var(--slate-100,#f1f5f9)}
.ws-rte-sep{width:1px;background:var(--slate-200,#e2e8f0);margin:0 .15rem}
.ws-rte-editor{min-height:14rem;padding:.85rem 1rem;outline:none;line-height:1.7}
.ws-rte-editor:focus{box-shadow:inset 0 0 0 2px rgba(59,130,246,.15)}
.ws-rte-editor img{max-width:100%;height:auto;border-radius:.5rem;margin:.5rem 0;display:block}
.ws-rte-editor p{margin:.4rem 0}
.ws-rte-editor ul,.ws-rte-editor ol{padding-left:1.25rem;margin:.5rem 0}
.ws-rte-editor h3{font-size:1.1rem;font-weight:700;margin:.75rem 0 .35rem}
.ws-rte.is-uploading .ws-rte-editor{opacity:.6;pointer-events:none}
.ws-rte.is-uploading .ws-rte-toolbar::after{content:'Uploading image…';margin-left:auto;font-size:.75rem;color:var(--slate-500,#64748b);align-self:center}
</style>
<script <?=csp_nonce_attr()?>>
(function () {
  var type = document.getElementById('product_type'), physical = document.getElementById('physical-create-fields');
  if (!type || !physical) return;
  function sync() { physical.hidden = type.value !== 'PHYSICAL'; }
  type.addEventListener('change', sync); sync();
})();
</script>
<script src="<?=marvy_asset_url('assets/js/rich-editor.js')?>" <?=csp_nonce_attr()?>></script>
