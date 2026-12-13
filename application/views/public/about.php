<?php
defined('BASEPATH') OR exit('No direct script access allowed');
?>
<section class="ws-page-hero">
  <div class="container" style="max-width:1000px">
    <p class="ws-kicker">About us</p>
    <h1>About Windels Social Panel</h1>
    <p class="ws-lede">Windels Social Panel is a Nigerian digital financial services platform founded to make everyday payments and digital trading easy for everyone.</p>
    <p>We started as a social media services provider and have grown into a full digital services company offering airtime top-up, data bundles, utility bill payments, gift card trading, and cryptocurrency exchange through our service partners.</p>
    <p>Our mission is to provide fast, secure, and affordable financial services to individuals and businesses across Nigeria and beyond.</p>
    <div class="row" style="gap:.75rem;flex-wrap:wrap;margin-top:1.5rem">
      <a class="btn btn-primary" href="<?=site_url('services')?>">Explore our services</a>
      <a class="btn btn-secondary" href="<?=site_url('contact')?>">Contact us</a>
    </div>
  </div>
</section>

<section class="ws-section-sm">
  <div class="container" style="max-width:1000px">
    <div class="card">
      <h2 class="card-title">Our details</h2>
      <?php
        // Every value here is operator-controlled (Admin → Settings). This
        // block used to be four hardcoded strings, which is why changing the
        // business address left this page advertising the old one.
        $cd        = $contact_details ?? array();
        $site_name = $site_name ?? (function_exists('marvy_site_name') ? marvy_site_name() : 'Windels Social Panel');
        $email     = trim((string)($support_email ?? ''));
        $address   = trim((string)($cd['address'] ?? ''));
        $hours     = trim((string)($cd['hours'] ?? ''));
        $phone     = trim((string)($cd['phone'] ?? ''));
      ?>
      <dl class="grid grid-2" style="gap:1rem">
        <div><dt class="font-semibold">Business name</dt><dd class="muted"><?=htmlspecialchars($site_name)?></dd></div>
        <?php if ($email !== ''): ?>
          <div><dt class="font-semibold">Email</dt><dd><a href="mailto:<?=htmlspecialchars($email)?>"><?=htmlspecialchars($email)?></a></dd></div>
        <?php endif; ?>
        <?php if ($address !== ''): ?>
          <div><dt class="font-semibold">Location</dt><dd class="muted"><?=nl2br(htmlspecialchars($address))?></dd></div>
        <?php endif; ?>
        <?php if ($phone !== ''): ?>
          <div><dt class="font-semibold">Phone</dt><dd class="muted"><?=htmlspecialchars($phone)?></dd></div>
        <?php endif; ?>
        <?php if ($hours !== ''): ?>
          <div><dt class="font-semibold">Support hours</dt><dd class="muted"><?=htmlspecialchars($hours)?></dd></div>
        <?php endif; ?>
      </dl>
    </div>
  </div>
</section>
