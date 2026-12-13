<?php
defined('BASEPATH') OR exit('No direct script access allowed');

// Config is parsed before helpers are autoloaded, so pull in env_bool()/env_str()
// directly. Both are no-ops if the helper is already loaded.
require_once APPPATH.'helpers/marvy_helper.php';

/*
 * Windels Social Panel — Application config
 * No license keys (§81). Homepage switcher (§60).
 */
$config['marvy'] = array(
    'name' => 'Windels Social Panel',
    // Public-facing brand used by the marketing site, the shared header/footer
    // and the on-site assistant. Single source of truth for every rendered
    // brand string via marvy_site_name().
    'public_name' => 'Windels Social Panel',
    'tagline' => 'Your trusted partner for Airtime, Data, Bills, Gift Cards & Crypto',
    'public_tagline' => 'Airtime, data, bills, gift cards and crypto from one trusted digital services platform in Nigeria',
    'support_email' => getenv('MAIL_FROM_ADDRESS') ?: 'admin@windelssocialpanel.com',
    'active_homepage' => 'AURORA', // AURORA | NEXUS | PULSE — overridden by settings table
    'homepages' => array('AURORA', 'NEXUS', 'PULSE'),
    'base_currency' => 'NGN',
    'maintenance' => FALSE,
);

/* Rate limit defaults (per-key/per-ip/per-endpoint, Redis-backed) */
$config['rate_limits'] = array(
    'api_global' => array('limit' => 60, 'window' => 60),
    'api_orders' => array('limit' => 30, 'window' => 60),
    // Failed API authentications per IP. Low on purpose: a legitimate reseller
    // fails auth once (a typo), a key guesser fails continuously.
    'api_auth'   => array('limit' => 20, 'window' => 300),
    'login' => array('limit' => 5, 'window' => 300),
    'register' => array('limit' => 3, 'window' => 600),
);

/* Upload constraints (§54) */
$config['upload'] = array(
    'max_size_kb' => 5120,
    'allowed_mimes' => array('image/jpeg','image/png','image/webp','image/gif','application/pdf'),
    'allowed_exts' => array('jpg','jpeg','png','webp','gif','pdf'),
);

/* Provider HTTP defaults (§63) */
$config['provider_http'] = array(
    'timeout' => 15,
    'connect_timeout' => 5,
    'max_retries' => 3,
    'backoff_ms' => array(500, 1500, 4000),
);

/* SSRF guard (SecureHttpClient): allow provider/webhook URLs that resolve to
   private or loopback addresses. Off by default; enable only for self-hosted
   deployments where providers genuinely live on the LAN. */
$config['http_allow_private_hosts'] = env_bool('HTTP_ALLOW_PRIVATE_HOSTS');

/* Gift cards (§23). Which markets the catalogue sync imports — Reloadly lists
   thousands of products across 140 countries, and importing all of them buries
   the handful an operator will actually price. Comma-separated ISO-2 codes. */
$config['giftcard_countries'] = env_str('GIFTCARD_COUNTRIES', 'US,GB,NG');

/* How long a placed gift card order may go without the vendor issuing a code
   before it is written off and refunded. The vendor has already billed us by
   then, so this number is a real cost/patience trade-off, not a timeout. */
$config['giftcard_give_up_minutes'] = 60;

// Opt-in customer e-code sales. Credentials remain in Admin → Providers.
$config['prestmit_sell_enabled'] = env_bool('PRESTMIT_SELL_ENABLED', false);
$config['prestmit_sell_provider_id'] = (int)env_str('PRESTMIT_SELL_PROVIDER_ID', '0');
$config['prestmit_sell_margin_percent'] = env_str('PRESTMIT_SELL_MARGIN_PERCENT', '5');
// Money-moving Prestmit payouts (docs/module-prestmit-payouts.md). Both OFF by default.
// Customer bank payouts of gift-card sale proceeds (uses the sell provider above).
$config['prestmit_bank_payouts_enabled'] = env_bool('PRESTMIT_BANK_PAYOUTS_ENABLED', false);
// Staff transfers of the business's partner balance to its own registered bank.
$config['prestmit_treasury_payouts_enabled'] = env_bool('PRESTMIT_TREASURY_PAYOUTS_ENABLED', false);


/* Where cron jobs keep their exclusive lock files (see JobRunner). */
$config['cron_lock_dir'] = sys_get_temp_dir().'/marvy-locks';

/* Cron schedules (for crontab.example + Cron controller) */
$config['cron'] = array(
    'dripfeed' => '* * * * *',
    'vtu_status'             => '*/2 * * * *',
    'numbers_status'         => '* * * * *',
    'identity_purge'         => '30 3 * * *',
    'giftcard_codes'         => '*/2 * * * *',
    'giftcard_sales'         => '*/2 * * * *',
    // Closes purchases no domain worker can settle (no provider reference, or
    // a provider that stopped answering) and returns the money.
    'service_recovery'       => '*/10 * * * *',
    'marketplace_release'    => '*/5 * * * *',
    'order_status' => '*/2 * * * *',
    'subscriptions' => '*/5 * * * *',
    'provider_health' => '*/5 * * * *',
    'refill_status' => '*/5 * * * *',
    'payment_reconciliation' => '*/5 * * * *',
    // Earnings sit PENDING until their holding period elapses; without this
    // sweep they would never become withdrawable.
    'earnings_release'       => '*/10 * * * *',
    'fundsvera_expire'       => '*/5 * * * *',
    // Every minute: this is the backstop for everything the panel sends, and
    // a five-minute cadence meant a customer could watch a "we've emailed you"
    // confirmation for five minutes before the message existed. Auth mail no
    // longer waits for this tick at all (MailService::flush_now), so this only
    // has to be prompt for bulk/notification mail and for retrying whatever
    // the immediate attempt failed to deliver. A batch is bounded, so an empty
    // queue costs one cheap query.
    'email_queue' => '*/1 * * * *',
    // Refresh display-currency exchange rates every hour. The same job is
    // also picked up by the site-traffic auto-run heartbeat when no crontab is
    // installed, so rates stay current on shared hosting too.
    'currency_rates' => '0 * * * *',
    // Pull new mail from the configured mailbox into the dashboard inboxes
    // (admin + each customer's). Every 2 minutes so a customer replying to
    // support waits at most two ticks to see it on their dashboard.
    'inbox_poll' => '*/2 * * * *',
    'analytics' => '0 * * * *',
    'provider_sync' => '*/60 * * * *',
    'affiliate_payouts' => '*/10 * * * *',
    // Rotates any transaction PIN older than pin_rotation_hours (24h default).
    // Runs every 15 minutes so a PIN is never overdue by more than that.
    'pin_rotation' => '*/15 * * * *',
    // Removes sign-ups that never confirmed their address, once they are past
    // the configured grace period (5 days by default). Off unless the operator
    // enables it; daily is enough for a decision measured in days.
    'unverified_purge' => '15 4 * * *',
);

// Per-provider webhook keys from Prestmit's console (NOT API secrets). Never log.
$config['prestmit_webhook_secrets'] = json_decode(env_str('PRESTMIT_WEBHOOK_SECRETS', '{}'), true) ?: array();

$config['prestmit_physical_enabled'] = env_bool('PRESTMIT_PHYSICAL_ENABLED', false);
