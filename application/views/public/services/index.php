<?php defined('BASEPATH') OR exit('No direct script access allowed');
$f = $filters;
$base = site_url('services');
if (!function_exists('ws_query_string')) {
    function ws_query_string($overrides, $current) {
        return http_build_query(array_merge(array_filter($current, function($v){ return $v !== '' && $v !== null; }), $overrides));
    }
}
?>
<?php
$product_areas = $product_areas ?? array();
$how_it_works = $how_it_works ?? array();
$advantages = $advantages ?? array();
$security_practices = $security_practices ?? array();
$show_marketing = !empty($show_marketing);
?>
<?php if ($show_marketing): ?>
<section class="ws-page-hero">
  <div class="container" style="max-width:800px">
    <p class="ws-kicker">Our services</p>
    <h1>Everyday payments and digital trading, all in one place</h1>
    <p class="ws-lede">Windels Social Panel helps individuals and businesses access essential digital services from one account. Browse the services below, then check the dashboard for current availability and rates.</p>
    <div class="row" style="margin-top:1.25rem">
      <a class="btn btn-primary" href="<?=site_url('register')?>">Create an account</a>
      <a class="btn btn-secondary" href="#catalogue">Jump to catalogue</a>
    </div>
  </div>
</section>

<section class="ws-section-sm" aria-labelledby="windels-core-services">
  <div class="container">
    <h2 id="windels-core-services">Our services</h2>
    <div class="grid grid-3 mt-4">
      <article class="card">
        <h3 class="card-title">Airtime Top-Up</h3>
        <p class="muted">Instantly recharge MTN, Glo, Airtel, and 9mobile from anywhere. Top-up for yourself or others in seconds.</p>
        <a class="btn btn-secondary btn-sm" href="<?=site_url('dashboard/vtu/airtime')?>">Buy airtime</a>
      </article>
      <article class="card">
        <h3 class="card-title">Data Bundles</h3>
        <p class="muted">Buy affordable data bundles for all networks. Instant delivery, 24/7.</p>
        <a class="btn btn-secondary btn-sm" href="<?=site_url('dashboard/vtu/data')?>">Buy data</a>
      </article>
      <article class="card">
        <h3 class="card-title">Utility Bills Payment</h3>
        <p class="muted">Pay your electricity bills (IKEDC, AEDC, etc.), TV subscriptions (DSTV, GOTV, Startimes) and more without stress.</p>
        <a class="btn btn-secondary btn-sm" href="<?=site_url('dashboard/vtu')?>">Pay a bill</a>
      </article>
      <article class="card">
        <h3 class="card-title">Gift Card Trading</h3>
        <p class="muted">Sell your Amazon, iTunes, Steam, Google Play, and other gift cards at competitive rates in Nigeria. Payout follows card review and confirmation; bank payouts depend on availability.</p>
        <a class="btn btn-secondary btn-sm" href="<?=site_url('dashboard/giftcards/sell')?>">Trade gift cards</a>
      </article>
      <article class="card">
        <h3 class="card-title">Cryptocurrency Exchange</h3>
        <p class="muted">Buy and sell Bitcoin, USDT, and other cryptocurrencies through our service partners at competitive rates. Fast payouts and secure transactions, with the current quote confirmed before you proceed.</p>
        <a class="btn btn-secondary btn-sm" href="<?=site_url('contact')?>">Ask about crypto</a>
      </article>
    </div>
  </div>
</section>

<section class="ws-section-sm" style="background:var(--surface-muted)" aria-labelledby="why-windels">
  <div class="container">
    <h2 id="why-windels">Why choose us</h2>
    <ul class="grid grid-3 mt-4" style="list-style:none;padding:0;gap:1rem">
      <li class="card">Instant delivery and payouts where the service/provider supports it</li>
      <li class="card">Secure transactions</li>
      <li class="card">Competitive market rates</li>
      <li class="card">Support available every day, 8am–10pm</li>
      <li class="card">Serving customers across Nigeria</li>
    </ul>
  </div>
</section>

<section class="ws-section-sm">
  <div class="container">
    <h2>More platform services</h2>
    <p class="muted">Social media growth, VTU and bills, virtual numbers, identity checks, buying and selling gift cards, the marketplace, referral earnings and the reseller API. Only areas the operator has enabled and priced are actually buyable.</p>
    <div class="grid grid-3 mt-4">
      <?php foreach ($product_areas as $area): ?>
      <article class="card" style="padding-top:0;overflow:hidden">
        <?php
          $visual = array(
            'smm' => 'services/smm.jpg',
            'vtu' => 'services/vtu.jpg',
            'numbers' => 'services/numbers.jpg',
            'identity' => 'services/identity.jpg',
            'giftcards' => 'services/giftcards.jpg',
            'marketplace' => 'services/marketplace.jpg',
            'api' => 'services/marketplace.jpg',
            'giftcard-sell' => 'services/giftcards.jpg',
            'referrals' => 'home/hero-pulse.jpg',
            'wallet' => 'home/hero-nexus.jpg',
          );
          $img = isset($visual[$area['id']]) ? $visual[$area['id']] : null;
        ?>
        <?php if ($img): ?>
          <img class="ws-visual-card" src="<?=base_url('assets/images/'.$img)?>"
               alt="<?=htmlspecialchars($area['name'])?> — visual of this product area"
               width="640" height="400" loading="lazy">
        <?php endif; ?>
        <h3 class="card-title"><?=htmlspecialchars($area['name'])?></h3>
        <p class="hint"><?=htmlspecialchars($area['audience'])?></p>
        <p><?=htmlspecialchars($area['summary'])?></p>
        <ul class="hint" style="padding-left:1.1rem">
          <?php foreach (array_slice($area['capabilities'], 0, 3) as $cap): ?>
            <li><?=htmlspecialchars($cap)?></li>
          <?php endforeach; ?>
        </ul>
        <a class="btn btn-secondary btn-sm" href="<?=site_url($area['href'])?>"><?=htmlspecialchars($area['cta'])?></a>
      </article>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<?php if (!empty($how_it_works)): ?>
<section class="ws-section-sm">
  <div class="container">
    <h2>How it works</h2>
    <p class="ws-section-lead">The same four steps for every product line this operator has enabled.</p>
    <div class="grid grid-4 mt-4">
      <?php foreach ($how_it_works as $i => $step): ?>
        <article class="card card-hover">
          <span class="badge badge-brand"><?=str_pad($i + 1, 2, '0', STR_PAD_LEFT)?></span>
          <h3 class="card-title mt-2"><?=htmlspecialchars($step[0])?></h3>
          <p class="hint"><?=htmlspecialchars($step[1])?></p>
        </article>
      <?php endforeach; ?>
    </div>
  </div>
</section>
<?php endif; ?>

<?php if (!empty($advantages)): ?>
<section class="ws-section-sm" style="background:var(--surface-muted)">
  <div class="container">
    <h2>Why people use it</h2>
    <div class="grid grid-3 mt-4">
      <?php foreach ($advantages as $adv): ?>
        <div class="card">
          <h3 class="card-title"><?=htmlspecialchars($adv[0])?></h3>
          <p class="hint"><?=htmlspecialchars($adv[1])?></p>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
</section>
<?php endif; ?>

<?php if (!empty($security_practices)): ?>
<section class="ws-section-sm">
  <div class="container">
    <h2>How the platform protects you</h2>
    <p class="ws-section-lead">These practices apply to the account, wallet, API and the on-site assistant.</p>
    <div class="stack mt-4">
      <?php foreach ($security_practices as $text): ?>
        <div class="ws-callout"><?=htmlspecialchars($text)?></div>
      <?php endforeach; ?>
    </div>
  </div>
</section>
<?php endif; ?>
<?php endif; ?>

<section class="py-10" id="catalogue">
  <div class="container" style="max-width:1200px">
    <header class="text-center mb-8">
      <h1><?=$show_marketing ? 'SMM catalogue' : 'Services'?></h1>
      <p class="muted">Browse <?=number_format($total)?> published SMM services. Pricing is frozen at checkout. Other product lines live in the signed-in dashboard.</p>
    </header>

    <!-- Search + filters -->
    <form method="get" action="<?=site_url('services')?>" class="card mb-6">
      <div class="grid" style="grid-template-columns:1fr;gap:.75rem">
        <div class="row" style="gap:.5rem">
          <div class="ws-searchwrap">
            <label class="sr-only" for="services-search">Search services</label>
            <?php $this->load->view('partials/icon', array('name'=>'search','class'=>'w-5 h-5')); ?>
            <input class="input" id="services-search" type="search" name="q" value="<?=htmlspecialchars($f['q'])?>"
                   placeholder="Search by name or service ID">
            <input type="hidden" name="view" value="<?=htmlspecialchars($f['view'] ?? 'cards')?>">
          </div>
          <button class="btn btn-primary" type="submit">Search</button>
        </div>
        <div class="row" style="gap:.5rem;flex-wrap:wrap">
          <label class="sr-only" for="services-category">Category</label>
          <select class="select" id="services-category" name="category" style="width:auto">
            <option value="">All categories</option>
            <?php foreach ($categories as $c): ?>
              <option value="<?=htmlspecialchars($c->slug)?>" <?=($f['category']===$c->slug)?'selected':''?>><?=htmlspecialchars($c->name)?></option>
            <?php endforeach; ?>
          </select>
          <label class="sr-only" for="services-platform">Platform</label>
          <select class="select" id="services-platform" name="platform" style="width:auto">
            <option value="">All platforms</option>
            <?php foreach ($platforms as $p): ?>
              <option value="<?=htmlspecialchars($p)?>" <?=($f['platform']===$p)?'selected':''?>><?=htmlspecialchars(ucfirst($p))?></option>
            <?php endforeach; ?>
          </select>
          <label class="sr-only" for="services-type">Service type</label>
          <select class="select" id="services-type" name="type" style="width:auto">
            <option value="">All types</option>
            <?php foreach ($types as $t): ?>
              <option value="<?=htmlspecialchars($t)?>" <?=($f['type']===$t)?'selected':''?>><?=htmlspecialchars(str_replace('_',' ',ucwords(strtolower($t))))?></option>
            <?php endforeach; ?>
          </select>
          <label class="sr-only" for="services-sort">Sort</label>
          <select class="select" id="services-sort" name="sort" style="width:auto">
            <?php foreach (array('popular'=>'Most popular','price_asc'=>'Price: low to high','price_desc'=>'Price: high to low','name'=>'Name A–Z','newest'=>'Newest') as $k=>$lbl): ?>
              <option value="<?=$k?>" <?=($f['sort']===$k)?'selected':''?>><?=htmlspecialchars($lbl)?></option>
            <?php endforeach; ?>
          </select>
          <?php if ($f['q'] || $f['category'] || $f['platform'] || $f['type']): ?>
            <a class="btn btn-ghost btn-sm" href="<?=site_url('services')?>">Clear</a>
          <?php endif; ?>
        </div>
      </div>
    </form>

    <div class="row justify-between mb-4">
      <p class="muted text-sm mb-0"><?=number_format($total)?> services</p>
      <div class="row" style="gap:.35rem">
        <a class="btn btn-sm <?=(($f['view'] ?? 'cards') !== 'table') ? 'btn-secondary' : 'btn-ghost'?>"
           href="<?=site_url('services?'.ws_query_string(array('view'=>'cards','page'=>1), $f))?>">Cards</a>
        <a class="btn btn-sm <?=(($f['view'] ?? '') === 'table') ? 'btn-secondary' : 'btn-ghost'?>"
           href="<?=site_url('services?'.ws_query_string(array('view'=>'table','page'=>1), $f))?>">Table</a>
      </div>
    </div>

    <?php if (empty($services)): ?>
      <?php $has_filter = ($f['q'] !== '' || $f['category'] !== '' || $f['platform'] !== '' || $f['type'] !== ''); ?>
      <?php if (!$has_filter): ?>
      <div class="card text-center" style="padding:3.5rem 2rem">
        <span class="ws-empty-icon"><?php $this->load->view('partials/icon', array('name'=>'shopping-bag','class'=>'w-10 h-10')); ?></span>
        <h2 style="margin-top:1rem">Services will appear here</h2>
        <p class="muted" style="max-width:30rem;margin:0 auto">
          No services have been published yet. As soon as the operator prices and
          activates services, they show up here with search, filters and live pricing.
        </p>
        <p class="hint" style="margin:.75rem 0 0">
          In the meantime you can read <a href="<?=site_url('pricing')?>">how pricing works</a>
          or <a href="<?=site_url('faq')?>">browse the FAQ</a>.
        </p>
        <a class="btn btn-primary mt-4" href="<?=site_url('register')?>">Create an account</a>
      </div>
      <?php else: ?>
      <div class="card text-center" style="padding:3rem">
        <p class="muted">No services match your filters.</p>
        <a class="btn btn-secondary mt-4" href="<?=site_url('services')?>">Clear filters</a>
      </div>
      <?php endif; ?>
    <?php else: ?>
    <?php if (($f['view'] ?? 'cards') === 'table'):
      $grouped = array();
      foreach ($services as $s) {
          $key = $s->category_name ?: 'Other';
          $grouped[$key][] = $s;
      }
    ?>
    <?php foreach ($grouped as $cat_name => $rows): ?>
      <h2 class="h3 mt-6" style="font-size:1.1rem"><?=htmlspecialchars($cat_name)?></h2>
      <div class="card overflow-x-auto" style="padding:0">
        <table class="table ws-service-table">
          <thead>
            <tr>
              <th>ID</th>
              <th>Service</th>
              <th>Price / 1k</th>
              <th>Min</th>
              <th>Max</th>
              <th>Speed</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($rows as $s): ?>
            <tr>
              <td class="mono text-xs"><?=(int)$s->id?></td>
              <td>
                <a href="<?=site_url('services/'.$s->slug)?>"><?=htmlspecialchars($s->name)?></a>
                <?php if ((int)$s->refill_supported): ?><span class="badge badge-success">Refill</span><?php endif; ?>
                <?php if ((int)$s->cancel_supported): ?><span class="badge badge-info">Cancel</span><?php endif; ?>
              </td>
              <td><?=marvy_price($s->rate)?></td>
              <td><?=number_format((int)$s->min_quantity)?></td>
              <td><?=number_format((int)$s->max_quantity)?></td>
              <td class="text-xs muted"><?=htmlspecialchars($s->average_time ?: '—')?></td>
              <td><a class="btn btn-primary btn-sm" href="<?=site_url('dashboard/new-order?service='.rawurlencode($s->public_id))?>">Order</a></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endforeach; ?>
    <?php else: ?>
    <div class="grid grid-4" style="gap:1rem">
      <?php foreach ($services as $s):
        $flags = json_decode($s->metadata ?? '', true) ?: array();
      ?>
      <article class="card card-hover">
        <div class="row justify-between">
          <span class="badge badge-default"><?=htmlspecialchars($s->category_name ?? $s->service_type)?></span>
          <span class="mono text-xs muted">#<?=(int)$s->id?></span>
          <?php if ((int)$s->trending): ?><span class="badge badge-danger">🔥 Trending</span><?php endif; ?>
        </div>
        <h3 class="card-title mt-2">
          <a href="<?=site_url('services/'.$s->slug)?>" class="text-slate-900 hover:text-brand-700"><?=htmlspecialchars($s->name)?></a>
        </h3>
        <p class="muted text-sm" style="min-height:2.5em">
          <?=htmlspecialchars(mb_strimwidth($s->description ?? '', 0, 80, '…'))?>
        </p>
        <dl class="row text-xs muted" style="gap:.75rem;margin:.5rem 0">
          <span>⏱ <?=htmlspecialchars($s->average_time ?: '—')?></span>
          <?php if ((int)$s->refill_supported): ?><span class="badge badge-success" style="padding:.1rem .4rem">refill</span><?php endif; ?>
          <?php if ((int)$s->cancel_supported): ?><span class="badge badge-info" style="padding:.1rem .4rem">cancel</span><?php endif; ?>
        </dl>
        <div class="row justify-between mt-2">
          <div>
            <strong style="color:var(--brand-700);font-size:1.1rem"><?=marvy_price($s->rate, '/ 1k')?></strong>
          </div>
          <a class="btn btn-primary btn-sm" href="<?=site_url('services/'.$s->slug)?>">Order</a>
        </div>
        <p class="hint"><?=number_format($s->min_quantity)?> – <?=number_format($s->max_quantity)?> units</p>
      </article>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if ($total_pages > 1):
      $make_link = function($p) use ($f) {
        return site_url('services?'.ws_query_string(array('page'=>$p), $f));
      };
    ?>
    <nav class="row justify-between mt-6" aria-label="Pagination">
      <a class="btn btn-ghost btn-sm <?=$page<=1?'is-disabled':''?>" href="<?=$make_link(max(1,$page-1))?>">← Previous</a>
      <span class="text-sm muted">Page <?=$page?> of <?=$total_pages?> · <?=number_format($total)?> services</span>
      <a class="btn btn-ghost btn-sm <?=$page>=$total_pages?'is-disabled':''?>" href="<?=$make_link(min($total_pages,$page+1))?>">Next →</a>
    </nav>
    <?php endif; ?>
    <?php endif; ?>
  </div>
</section>

<section class="ws-section-sm ws-cta">
  <div class="container">
    <div class="card text-center" style="padding:var(--space-6)">
      <h2 class="card-title">Ready to place your first order?</h2>
      <p class="muted">Create an account to see the live catalogue, wallet and the product areas the operator has enabled.</p>
      <div class="row" style="justify-content:center;margin-top:1rem">
        <a class="btn btn-primary btn-lg" href="<?=site_url('register')?>">Create an account</a>
        <a class="btn btn-secondary btn-lg" href="<?=site_url('pricing')?>">View pricing</a>
      </div>
    </div>
  </div>
</section>
