<?php
defined('BASEPATH') OR exit('No direct script access allowed');
if (!class_exists('SiteOperatorKnowledge', false)) {
    require_once APPPATH.'libraries/SiteOperatorKnowledge.php';
}
$site_name = function_exists('marvy_site_name') ? marvy_site_name() : 'Windels Social Panel';
$areas = SiteOperatorKnowledge::product_areas();
$steps = SiteOperatorKnowledge::how_it_works();
$advantages = SiteOperatorKnowledge::advantages();
$security = SiteOperatorKnowledge::security_practices();
?>
<section class="ws-page-hero">
  <div class="container" style="max-width:1100px">
    <div class="ws-hero-split">
      <div>
        <p class="ws-kicker">About us</p>
        <h1>One prepaid platform for social growth, everyday payments and gift cards</h1>
        <p class="ws-lede"><?=htmlspecialchars($site_name)?> lets you grow your social media accounts, buy airtime, data and bills,
          rent virtual numbers, run NIN/BVN checks, buy gift cards, sell your unused gift cards for naira, shop digital goods
          and earn from referrals — with one account and one wallet.</p>
        <p class="mt-4">
          <a class="btn btn-primary" href="<?=site_url(!empty($current_user) ? 'dashboard' : 'register')?>"><?=!empty($current_user) ? 'Go to dashboard' : 'Create a free account'?></a>
          <a class="btn btn-secondary" href="#everything-we-do">See everything we do</a>
        </p>
      </div>
      <div class="ws-hero-media">
        <img src="<?=base_url('assets/images/home/hero.jpg')?>" alt="Abstract operations hub representing the panel software." width="800" height="600" loading="lazy">
      </div>
    </div>
  </div>
</section>

<section class="ws-section-sm" id="everything-we-do">
  <div class="container" style="max-width:1100px">
    <div class="text-center" style="max-width:44rem;margin:0 auto 2rem">
      <p class="ws-kicker">Everything we do</p>
      <h2>Our services</h2>
      <p class="muted">Each service below is paid from (or paid into) the same naira wallet. Some appear in your dashboard once the operator has connected and priced them.</p>
    </div>
    <div class="ws-landing-cards ws-about-areas">
      <?php foreach ($areas as $a): ?>
      <article class="card" id="service-<?=htmlspecialchars($a['id'])?>">
        <?php if (!empty($a['icon'])): ?>
          <div class="ws-landing-icon" aria-hidden="true"><?php $this->load->view('partials/icon', array('name'=>$a['icon'],'class'=>'w-6 h-6')); ?></div>
        <?php endif; ?>
        <h3 class="card-title"><?=htmlspecialchars($a['name'])?></h3>
        <p class="muted text-sm mb-2"><strong>For:</strong> <?=htmlspecialchars($a['audience'])?></p>
        <p><?=htmlspecialchars($a['summary'])?></p>
        <?php if (!empty($a['capabilities'])): ?>
        <ul class="text-sm">
          <?php foreach ($a['capabilities'] as $cap): ?><li><?=htmlspecialchars($cap)?></li><?php endforeach; ?>
        </ul>
        <?php endif; ?>
        <a class="btn btn-secondary btn-sm mt-2" href="<?=site_url($a['href'])?>"><?=htmlspecialchars($a['cta'])?></a>
      </article>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<section class="ws-section-sm">
  <div class="container ws-prose">
    <h2>How it works</h2>
    <ol>
      <?php foreach ($steps as $st): ?>
        <li><strong><?=htmlspecialchars(is_array($st) ? ($st['title'] ?? $st[0] ?? '') : $st)?></strong><?php
          $body = is_array($st) ? ($st['body'] ?? $st[1] ?? '') : '';
          if ($body !== ''): ?> — <?=htmlspecialchars($body)?><?php endif; ?></li>
      <?php endforeach; ?>
    </ol>

    <h2>Your wallet, payouts and refunds</h2>
    <ul>
      <li><strong>Funding:</strong> top up with a payment method the operator has enabled — bank transfer, card, or a dedicated virtual account where available.</li>
      <li><strong>Spending:</strong> every purchase shows its exact price before anything is charged, and prices are locked at checkout.</li>
      <li><strong>Refunds:</strong> failed and partially delivered orders are refunded to your wallet automatically, under the <a href="<?=site_url('refund-policy')?>">refund policy</a>.</li>
      <li><strong>Getting paid:</strong> money you deposit is a spending balance and cannot be withdrawn. Money you <em>earn</em> is different — gift cards you sell can be paid straight to your own bank account, and referral earnings can be paid out when cash payouts are open.</li>
    </ul>

    <h2>Who it is for</h2>
    <ul>
      <li>Individuals, creators and small businesses growing their social media pages</li>
      <li>Anyone who wants to buy airtime, data, cable TV, electricity or exam pins quickly</li>
      <li>People with unused gift cards who want naira for them</li>
      <li>Agencies that need order history, refills and one shared wallet</li>
      <li>Resellers and developers who prefer the HTTP API to the dashboard</li>
      <li>Anyone who wants to earn commission by inviting others</li>
    </ul>

    <?php if (!empty($advantages)): ?>
    <h2>Why people use <?=htmlspecialchars($site_name)?></h2>
    <ul>
      <?php foreach ($advantages as $adv): ?>
        <li><?php if (is_array($adv)): ?><strong><?=htmlspecialchars($adv[0] ?? ($adv['title'] ?? ''))?>:</strong> <?=htmlspecialchars($adv[1] ?? ($adv['body'] ?? ''))?><?php else: ?><?=htmlspecialchars($adv)?><?php endif; ?></li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>

    <?php if (!empty($security)): ?>
    <h2>Keeping your account safe</h2>
    <ul>
      <?php foreach ($security as $sec): ?>
        <li><?php if (is_array($sec)): ?><strong><?=htmlspecialchars($sec[0] ?? ($sec['title'] ?? ''))?>:</strong> <?=htmlspecialchars($sec[1] ?? ($sec['body'] ?? ''))?><?php else: ?><?=htmlspecialchars($sec)?><?php endif; ?></li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>

    <h2>What we will not invent</h2>
    <p>We do not publish made-up customer counts, star ratings or uptime percentages. This page describes what the platform actually does.</p>

    <h2>Help and support</h2>
    <p>Signed-in customers can open a support ticket from the dashboard — include your public order ID. Visitors can use the
      <a href="<?=site_url('contact')?>">contact form</a>. Quick answers are on the <a href="<?=site_url('faq')?>">FAQ page</a>, and
      the on-site assistant can explain any of the services above.</p>

    <p class="mt-6">
      <a class="btn btn-primary" href="<?=site_url('services')?>">View services</a>
      <a class="btn btn-secondary" href="<?=site_url('pricing')?>">Pricing</a>
      <a class="btn btn-secondary" href="<?=site_url('contact')?>">Contact</a>
    </p>
  </div>
</section>
