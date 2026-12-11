<?php defined('BASEPATH') OR exit('No direct script access allowed');
$showcase   = isset($data['showcase']) && is_array($data['showcase']) ? $data['showcase'] : array();
$categories = isset($data['categories']) && is_array($data['categories']) ? $data['categories'] : array();
$catalogue_size = isset($data['catalogue_size']) ? (int)$data['catalogue_size'] : 0;
$stats = isset($data['stats']) && is_array($data['stats']) ? $data['stats'] : array();
$faqs = isset($data['faqs']) && is_array($data['faqs']) ? $data['faqs'] : array();
$cu = $current_user ?? null;

$hero_kicker = $data['hero_kicker'] ?: 'Digital services in Nigeria';
$hero_title  = $data['hero_title'] ?: 'Windels Social Panel - Airtime, Data, Bills, Gift Cards & Crypto, All In One Place';
$hero_lede   = $data['hero_lede'] ?: 'Windels Social Panel is a trusted digital services platform in Nigeria. Buy airtime, data bundles, pay electricity bills, trade gift cards, and buy/sell crypto quickly and securely. Fast. Safe. Reliable.';
$cta_primary = $data['cta_primary'] ?? 'Get started';
$cta_secondary = $data['cta_secondary'] ?? 'View services';
$services_title = $data['services_title'] ?: 'Everything you need to grow online';
$services_lede = $data['services_lede'] ?: 'Social media growth services with published rates. VTU, virtual numbers, identity checks, gift cards and the marketplace live in your dashboard.';
$cta_band_title = $data['cta_band_title'] ?: 'Ready to get started?';
$cta_band_body = $data['cta_band_body'] ?: 'Join Windels Social Panel to grow on social media, pay bills, rent numbers, trade gift cards and earn from referrals — one account, one wallet.';

// Every product area the panel offers, from the same source as the Services
// page and the site assistant, so the homepage never forgets a module.
if (!class_exists('SiteOperatorKnowledge', false)) {
  require_once APPPATH.'libraries/SiteOperatorKnowledge.php';
}
$offerings = SiteOperatorKnowledge::product_areas();

$steps = array(
  array('01', 'Create an account', 'Register in a minute and open your personal dashboard.'),
  array('02', 'Add funds', 'Top up the prepaid wallet with a payment method the operator has enabled.'),
  array('03', 'Choose a service', 'Order social media growth, buy airtime or data, rent a number, buy a gift card — or sell one for naira. The exact charge or quote is shown first.'),
  array('04', 'Track everything', 'Watch orders, VTU receipts, gift-card sales, payouts and referral earnings from one screen.'),
);

$features = array(
  array('zap', 'Fast processing', 'Orders go to the provider as soon as the wallet can cover them.'),
  array('shield', 'Secure payments', 'Prepaid wallet, hashed passwords, optional PIN and two-factor authentication.'),
  array('dashboard', 'Easy dashboard', 'Balance, orders, tickets and API keys live in the same layout.'),
  array('repeat', 'Real-time tracking', 'Status updates wherever the provider reports them — no guessing.'),
  array('key', 'API access', 'Reseller keys with scopes. Same order engine over HTTP.'),
  array('message-square', 'Professional support', 'Tickets stay attached to your account so the thread is never lost.'),
  array('gift', 'Sell gift cards for naira', 'Live quote first, staff review, then payment to your wallet or your own bank account.'),
  array('users', 'Referral earnings', 'Share your link and earn commission when the people you invite spend on the panel.'),
  array('smartphone', 'Everyday payments', 'Airtime, data, cable TV, electricity and exam pins from the same wallet.'),
);

if (empty($faqs)) {
  $faqs = array(
    (object)array('question' => 'How do I create an account?', 'answer' => 'Open Get started, choose a username and email, then confirm. You land on the customer dashboard immediately unless email verification is required.'),
    (object)array('question' => 'How do I place an order?', 'answer' => 'Add funds, open New order, pick a service, paste the target, set quantity and confirm. The charge is shown before anything leaves the wallet.'),
    (object)array('question' => 'Which payment methods do you accept?', 'answer' => 'Whatever the operator has enabled — typically cards, local transfers and crypto. Each method is listed on Add funds.'),
    (object)array('question' => 'Can I track my orders?', 'answer' => 'Yes. My orders and Order history show status, charge and remaining quantity. Notifications fire when something changes.'),
    (object)array('question' => 'Do you provide API access?', 'answer' => 'Yes. Create a key under Account → API and call /api/v1. Documentation is at /api/docs.'),
  );
}

// Lead with what the panel does and the gift-card selling service, so a
// first-time visitor sees them even when the operator's FAQs are in the
// database. Skipped when staff already ask the same question.
$lead_faqs = array();
$asked = array();
foreach ($faqs as $f) $asked[strtolower(trim((string)$f->question))] = true;
foreach (SiteOperatorKnowledge::feature_faqs() as $row) {
  if (isset($asked[strtolower(trim($row['q']))])) continue;
  if (strpos($row['q'], 'What can I do') !== 0 && $row['q'] !== 'Can I sell my gift card here?'
      && $row['q'] !== 'How does the referral programme work?') continue;
  $lead_faqs[] = (object)array('question' => $row['q'], 'answer' => $row['a']);
}
$faqs = array_merge($lead_faqs, $faqs);

?>

<style>
/* Windels Social Panel homepage: Facebook-blue hero and blue accents. */
.ws-aurora .gradient-text{
  background:linear-gradient(100deg,#1877f2 0%,#1664cc 45%,#1453a8 100%);
  -webkit-background-clip:text;background-clip:text;color:transparent;
}
.ws-aurora .ws-landing-hero.ms-hero{
  background:radial-gradient(900px 420px at 90% 0,rgba(96,165,250,.48),transparent 65%),
    linear-gradient(135deg,#1877f2 0%,#1664cc 60%,#1453a8 100%);
}
.ws-aurora .ws-landing-hero.ms-hero .ws-kicker,
.ws-aurora .ws-landing-hero.ms-hero h1,
.ws-aurora .ws-landing-hero.ms-hero .lede{color:#fff;}
.ws-aurora .ws-landing-hero.ms-hero h1.gradient-text{
  background:none;-webkit-background-clip:border-box;background-clip:border-box;
  color:#fff;-webkit-text-fill-color:#fff;
}
.ws-aurora .ws-landing-hero.ms-hero .btn-primary{
  background:#fff;border-color:#fff;color:#1453a8;
}
.ws-aurora .ws-landing-hero.ms-hero .btn-primary:hover{background:#eff6ff;border-color:#eff6ff;}
.ws-aurora .ws-landing-hero.ms-hero .btn-secondary{
  background:rgba(255,255,255,.12);border:1px solid rgba(255,255,255,.7);color:#fff;
}
.ws-aurora .ws-landing-hero.ms-hero .btn-secondary:hover{background:rgba(255,255,255,.23);color:#fff;}
/* The snapshot strip used to be pulled up 1rem so it grazed the hero. It now
   clears the hero and sits as its own band. */
.ws-aurora .ws-landing-stats{margin-top:0;padding:3.25rem 0 3rem;}
@media(max-width:880px){
  .ws-aurora .ws-landing-stats{padding:2rem 0 2.25rem;}
}
</style>

<div class="ws-aurora">
<section class="ws-landing-hero ms-hero">
  <div class="container ws-landing-hero-inner">
    <div class="ws-landing-hero-copy">
      <span class="ws-kicker"><?=htmlspecialchars($hero_kicker)?></span>
      <h1 class="gradient-text"><?=htmlspecialchars($hero_title)?></h1>
      <p class="lede"><?=htmlspecialchars($hero_lede)?>
        <?php if ($catalogue_size > 0): ?>
          <?=number_format($catalogue_size)?> live service<?=$catalogue_size === 1 ? '' : 's'?> on the catalogue now.
        <?php endif; ?>
      </p>
      <div class="ws-page-actions">
        <a class="btn btn-primary btn-lg" href="<?=site_url($cu ? 'dashboard/vtu/airtime' : 'register')?>">Buy Airtime</a>
        <a class="btn btn-secondary btn-lg" href="<?=site_url($cu ? 'dashboard/giftcards/sell' : 'register')?>">Trade Gift Card</a>
        <a class="btn btn-secondary btn-lg" href="<?=site_url($cu ? 'dashboard/vtu/data' : 'register')?>">Buy Data</a>
      </div>
    </div>
    <div class="ws-landing-hero-visual">
      <img src="<?=base_url('assets/images/home/dashboard-mockup.png')?>" width="1280" height="800" alt="Windels Social Panel customer dashboard showing wallet, orders and quick actions." fetchpriority="high">
    </div>
  </div>
</section>

<?php if ($stats): ?>
<section class="ws-landing-stats" aria-label="Platform snapshot">
  <div class="container ws-landing-stats-grid">
    <?php foreach ($stats as $st): ?>
      <div class="ws-landing-stat">
        <strong><?=htmlspecialchars($st['value'])?></strong>
        <span><?=htmlspecialchars($st['label'])?></span>
      </div>
    <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>

<!-- Trusted-by / platforms marquee (SMMHub-style) -->
<section class="ms-marquee" aria-label="Platforms supported">
  <p class="muted text-sm text-center">Trusted by resellers growing audiences on the world&rsquo;s biggest social platforms</p>
  <div class="ms-marquee-track" aria-hidden="true">
    <span>Instagram</span><span>TikTok</span><span>YouTube</span><span>Telegram</span>
    <span>Facebook</span><span>X / Twitter</span><span>Spotify</span><span>LinkedIn</span>
    <span>Instagram</span><span>TikTok</span><span>YouTube</span><span>Telegram</span>
    <span>Facebook</span><span>X / Twitter</span><span>Spotify</span><span>LinkedIn</span>
  </div>
</section>

<section class="ws-section ws-landing-muted" id="what-we-do">
  <div class="container">
    <div class="text-center" style="max-width:44rem;margin:0 auto 2rem">
      <span class="ms-eyebrow">What we do</span>
      <h2 class="ws-section-title">Everything you can do on <?=htmlspecialchars(function_exists('marvy_site_name') ? marvy_site_name() : 'Windels Social Panel')?></h2>
      <p class="ws-section-lead">One account and one prepaid wallet for social media growth, everyday payments and gift cards. Here is every service we run.</p>
    </div>
    <div class="ws-landing-cards ws-offerings">
      <?php foreach ($offerings as $o): ?>
      <a class="card card-hover ws-landing-service" href="<?=site_url($o['href'])?>">
        <?php if (!empty($o['icon'])): ?>
          <div class="ws-landing-icon" aria-hidden="true"><?php $this->load->view('partials/icon', array('name'=>$o['icon'],'class'=>'w-6 h-6')); ?></div>
        <?php endif; ?>
        <h3 class="card-title"><?=htmlspecialchars($o['name'])?></h3>
        <p class="muted mb-0"><?=htmlspecialchars($o['short'] ?? $o['summary'])?></p>
        <span class="ws-landing-link"><?=htmlspecialchars($o['cta'])?></span>
      </a>
      <?php endforeach; ?>
    </div>
    <p class="text-center muted mt-4">Some services appear once the operator has connected and priced them.
      <a href="<?=site_url('about')?>">Read more about what we do</a>.</p>
  </div>
</section>

<section class="ws-section" id="services">
  <div class="container">
    <div class="text-center" style="max-width:40rem;margin:0 auto 2rem">
      <span class="ms-eyebrow">Social media services</span>
      <h2 class="ws-section-title"><?=htmlspecialchars($services_title)?></h2>
      <p class="ws-section-lead"><?=htmlspecialchars($services_lede)?></p>
    </div>
    <?php if ($categories): ?>
    <h3 class="ws-section-subtitle text-center">Browse by category</h3>
    <div class="ws-landing-cards">
      <?php foreach (array_slice($categories, 0, 8) as $c): ?>
      <a class="card card-hover ws-landing-service" href="<?=site_url('services?category='.rawurlencode($c->slug))?>">
        <?php if (!empty($c->icon)): ?>
          <div class="ws-landing-icon" aria-hidden="true"><?php $this->load->view('partials/icon', array('name'=>$c->icon,'class'=>'w-6 h-6')); ?></div>
        <?php endif; ?>
        <h3 class="card-title"><?=htmlspecialchars($c->name)?></h3>
        <p class="muted mb-0">
          <?=number_format((int)$c->service_count)?> service<?=(int)$c->service_count===1?'':'s'?>
          <?php if ($c->from_rate !== null): ?> · from <?=marvy_price($c->from_rate, '/ 1k')?><?php endif; ?>
        </p>
        <span class="ws-landing-link">Explore services</span>
      </a>
      <?php endforeach; ?>
    </div>
    <?php elseif ($showcase): ?>
    <div class="ws-landing-cards">
      <?php foreach ($showcase as $s): ?>
      <article class="card">
        <?php if (!empty($s->category_name)): ?><span class="badge badge-default"><?=htmlspecialchars($s->category_name)?></span><?php endif; ?>
        <h3 class="card-title mt-2"><?=htmlspecialchars($s->name)?></h3>
        <p class="ws-landing-rate"><?=marvy_price($s->rate, '/ 1,000')?></p>
        <a class="btn btn-primary btn-sm" href="<?=site_url('services/'.$s->slug)?>">View service</a>
      </article>
      <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div class="empty-state card">
      <h3>The catalogue is being prepared</h3>
      <p>No services are published yet. Create an account and the live list will be waiting.</p>
      <a class="btn btn-primary btn-sm" href="<?=site_url('register')?>">Create your account</a>
    </div>
    <?php endif; ?>
    <div class="text-center mt-6"><a class="btn btn-secondary" href="<?=site_url('services')?>">View all services</a></div>
  </div>
</section>

<section class="ws-section ws-landing-muted" id="how-it-works">
  <div class="container">
    <div class="text-center" style="max-width:40rem;margin:0 auto 2rem">
      <span class="ms-eyebrow">How it works</span>
      <h2 class="ws-section-title">Four steps from signup to a tracked order</h2>
      <p class="ws-section-lead">No monthly plan — you spend a prepaid wallet.</p>
    </div>
    <ol class="ws-landing-steps">
      <?php foreach ($steps as $st): ?>
      <li class="card">
        <span class="ws-landing-step-num"><?=htmlspecialchars($st[0])?></span>
        <h3 class="card-title"><?=htmlspecialchars($st[1])?></h3>
        <p class="muted mb-0"><?=htmlspecialchars($st[2])?></p>
      </li>
      <?php endforeach; ?>
    </ol>
  </div>
</section>

<section class="ws-section" id="features">
  <div class="container">
    <div class="text-center" style="max-width:40rem;margin:0 auto 2rem">
      <span class="ms-eyebrow">Why choose Windels Social Panel</span>
      <h2 class="ws-section-title">Built for growth, not guesswork</h2>
      <p class="ws-section-lead">What the platform actually does — not invented testimonials.</p>
    </div>
    <div class="ws-landing-cards">
      <?php foreach ($features as $f): ?>
      <div class="card">
        <div class="ws-landing-icon"><?php $this->load->view('partials/icon', array('name'=>$f[0],'class'=>'w-6 h-6')); ?></div>
        <h3 class="card-title"><?=htmlspecialchars($f[1])?></h3>
        <p class="muted mb-0"><?=htmlspecialchars($f[2])?></p>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<section class="ws-section ws-landing-muted" id="platform">
  <div class="container ws-landing-showcase">
    <div>
      <span class="ms-eyebrow">Product</span>
      <h2 class="ws-section-title">One dashboard. Everything under control.</h2>
      <p class="lede">Wallet, quick actions, recent orders and service modules use the same layout you already saw after login. The homepage mockup is that dashboard, not a different product.</p>
      <a class="btn btn-primary" href="<?=site_url($cu ? 'dashboard' : 'register')?>"><?=$cu ? 'Go to dashboard' : 'Create free account'?></a>
    </div>
    <img src="<?=base_url('assets/images/home/dashboard-mockup.png')?>" width="1280" height="800" alt="Dashboard overview with statistics and recent orders.">
  </div>
</section>

<section class="ws-section" id="api">
  <div class="container ws-landing-api">
    <div>
      <span class="ms-eyebrow">Developer</span>
      <h2 class="ws-section-title">Build with Windels Social Panel</h2>
      <p class="lede">Integrate the same catalogue into your own app with reseller API keys, scopes and documented endpoints.</p>
      <div class="ws-page-actions">
        <a class="btn btn-primary" href="<?=site_url('api/docs')?>">View API documentation</a>
        <a class="btn btn-secondary" href="<?=site_url($cu ? 'dashboard/api' : 'register')?>">Get API access</a>
      </div>
    </div>
    <pre class="ws-landing-code" aria-hidden="true"><code>POST /api/v1/orders
X-Api-Key: wind_…
{
  "service": 1042,
  "link": "https://…",
  "quantity": 1000
}</code></pre>
  </div>
</section>

<section class="ws-section ms-cta">
  <div class="container">
    <div class="ws-landing-cta">
      <h2><?=htmlspecialchars($cta_band_title)?></h2>
      <p><?=htmlspecialchars($cta_band_body)?></p>
      <a class="btn btn-lg" href="<?=site_url('register')?>">Create free account</a>
    </div>
  </div>
</section>

<section class="ws-section" id="faq">
  <div class="container" style="max-width:46rem">
    <h2 class="ws-section-title text-center">Frequently asked questions</h2>
    <div class="stack mt-6">
      <?php foreach (array_slice($faqs, 0, 8) as $f): ?>
      <details class="accordion-item">
        <summary><?=htmlspecialchars($f->question)?></summary>
        <div class="accordion-body"><?=nl2br(htmlspecialchars($f->answer))?></div>
      </details>
      <?php endforeach; ?>
    </div>
    <p class="text-center muted mt-4">More answers on the <a href="<?=site_url('faq')?>">FAQ page</a>.</p>
  </div>
</section>
</div>
