<?php defined('BASEPATH') OR exit('No direct script access allowed');
$external = !empty($delivery->download_url);
$host = $external ? parse_url((string)$delivery->download_url, PHP_URL_HOST) : '';
$revoked = (int)$delivery->revoked === 1;
$limited = $delivery->download_limit !== null && (int)$delivery->download_count >= (int)$delivery->download_limit;
?>
<div class="card max-w-3xl">
  <a class="btn btn-ghost btn-sm" href="<?=site_url('dashboard/downloads')?>">← My Downloads</a>
  <h2 class="card-title mt-4"><?=htmlspecialchars((string)$delivery->listing_title)?></h2>
  <?php if ($revoked): ?>
    <p class="alert alert-warning">This download has been revoked. Contact support if you need help.</p>
  <?php elseif ($limited): ?>
    <p class="alert alert-warning">The download limit has been reached. Contact support if you need help.</p>
  <?php else: ?>
    <?php if ($external): ?>
      <p class="text-sm">External download host: <strong><?=htmlspecialchars((string)($host ?: 'External link'))?></strong></p>
      <?php if (!empty($external_url)): ?>
      <p class="text-sm">External link: <a href="<?=htmlspecialchars($external_url, ENT_QUOTES, 'UTF-8')?>" target="_blank" rel="noopener noreferrer" style="overflow-wrap:anywhere"><?=htmlspecialchars($external_url, ENT_QUOTES, 'UTF-8')?></a></p>
      <p class="alert alert-warning">A direct link can be copied and used outside this site. Download limits and revocation here cannot control access at the external host.</p>
      <?php else: ?>
      <p class="alert alert-warning">This external link is invalid or unavailable. Please contact support.</p>
      <?php endif; ?>
      <p class="muted text-sm">Continue through the protected download button. You will leave this site for the external host. Only download files from sources you trust. Once opened, access to a copied external URL is controlled by that host.</p>
    <?php else: ?>
      <p class="text-sm">File: <?=htmlspecialchars((string)($delivery->original_filename ?: 'Download'))?></p>
    <?php endif; ?>
    <?php if (!$external || !empty($external_url)): ?>
    <form method="post" action="<?=site_url('dashboard/downloads/'.$delivery->public_id.'/link')?>">
      <input type="hidden" name="<?=htmlspecialchars($this->security->get_csrf_token_name())?>" value="<?=htmlspecialchars($this->security->get_csrf_hash())?>" readonly>
      <button class="btn btn-primary" type="submit"><?=$external ? 'Open external download' : 'Download'?></button>
    </form>
    <?php endif; ?>
  <?php endif; ?>
</div>
