<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * CronWorkers — the body of each scheduled job (Session 16).
 *
 * The Cron controller is a thin CLI entry point; the logic lives here so it can
 * be tested without a request. Every method returns
 * array('processed'=>int, 'failed'=>int, 'message'=>string) for JobRunner to
 * record in `job_runs`.
 *
 * Shared rules:
 *   - Workers never move money themselves. Refunds and credits go through
 *     OrderService / LedgerService so the ledger stays the single source of
 *     truth.
 *   - Every batch is bounded by a limit, so one run can never take unbounded
 *     time and overlap the next tick.
 *   - One failing row must not abort the batch: each item is wrapped, its error
 *     logged, and the loop continues.
 */
class CronWorkers {

    /** Provider statuses mapped onto our order state machine. */
    /**
     * How long a row may sit in SENDING before it is treated as abandoned.
     *
     * Must be comfortably longer than the slowest real send. config/email.php
     * allows smtp_timeout=15s per message, and PHP's own max_execution_time
     * bounds the request around it, so ten minutes cannot overlap a send that
     * is genuinely still running.
     */
    const SENDING_GRACE_SECONDS = 600;

    private static $status_map = array(
        'pending'     => 'PENDING',
        'inprogress'  => 'IN_PROGRESS',
        'in progress' => 'IN_PROGRESS',
        'in_progress' => 'IN_PROGRESS',
        'processing'  => 'PROCESSING',
        'completed'   => 'COMPLETED',
        'complete'    => 'COMPLETED',
        'partial'     => 'PARTIAL',
        'canceled'    => 'CANCELED',
        'cancelled'   => 'CANCELED',
        'refunded'    => 'REFUNDED',
        'failed'      => 'FAILED',
        'error'       => 'ERROR',
    );

    private $ci;

    public function __construct() {
        $this->ci =& get_instance();
    }

    /**
     * Load what a job needs, when it needs it.
     *
     * Each cron invocation runs exactly one job, so loading every model and
     * service up front would be wasted work on every tick.
     */
    private function need($models = array(), $libraries = array()) {
        if ($models)    $this->ci->load->model($models);
        if ($libraries) $this->ci->load->library($libraries);
    }

    /* ======================== VTU settlement ============================= */

    /**
     * Settle VTU purchases the provider accepted but had not completed.
     *
     * Airtime and data usually settle instantly; electricity and cable can sit
     * in PROCESSING for minutes. Until a purchase reaches a terminal state the
     * customer has paid and received nothing, so this must run often — and a
     * provider-side FAILED has to refund, which TransactionEngine handles.
     */
    public function vtu_status($limit = 200) {
        $this->need(
            array('Service_transaction_model', 'Provider_model', 'Vtu_transaction_model'),
            array('TransactionEngine', 'Provider_manager')
        );

        $pending = $this->ci->Service_transaction_model->pending_provider_sync('VTU', $limit);
        if (!$pending) return array('processed'=>0, 'failed'=>0, 'message'=>'no VTU transactions awaiting settlement');

        $processed = 0; $failed = 0; $settled = 0;
        foreach ($pending as $tx) {
            $provider = $tx->provider_id ? $this->ci->Provider_model->find_by_id($tx->provider_id) : null;
            if (!$provider) { $failed++; continue; }

            try {
                $adapter = $this->ci->provider_manager->adapter($provider, Provider_manager::FAMILY_VTU);
                $res = $adapter->status($tx->provider_reference);
            } catch (Exception $e) {
                log_message('error', 'vtu_status: '.$e->getMessage());
                $failed++;
                continue;
            }
            $processed++;

            if (empty($res['ok']) || empty($res['status'])) continue;
            $status = strtoupper($res['status']);
            if ($status === 'PROCESSING' || $status === $tx->status) continue;

            if (in_array($status, array('SUCCESSFUL', 'FAILED'), true)) {
                if ($status === 'SUCCESSFUL') {
                    $existing = $this->ci->Vtu_transaction_model->for_transaction($tx->id);
                    $prev = ($existing && !empty($existing->extra)) ? json_decode((string)$existing->extra, true) : array();
                    if (!is_array($prev)) $prev = array();
                    $has_new_pins = !empty($res['detail']['token']) || !empty($res['detail']['extra']['pins']);
                    if (!empty($prev['pins_pending']) && !$has_new_pins) {
                        continue;
                    }
                    if (!empty($res['detail']) && is_array($res['detail'])) {
                        $update = array();
                        if (!empty($res['detail']['token'])) {
                            $update['token'] = substr((string)$res['detail']['token'], 0, 128);
                        }
                        if (!empty($res['detail']['units'])) {
                            $update['units'] = substr((string)$res['detail']['units'], 0, 64);
                        }
                        if (!empty($res['detail']['extra']) && is_array($res['detail']['extra'])) {
                            unset($prev['pins_pending'], $prev['card_pending']);
                            $update['extra'] = json_encode(array_merge($prev, $res['detail']['extra']));
                        }
                        if ($update) {
                            $this->ci->Vtu_transaction_model->update_for_transaction($tx->id, $update);
                        }
                    }
                }
                // FAILED refunds automatically inside the engine.
                $this->ci->transactionengine->transition(
                    $tx->id, $status, 'PROVIDER',
                    $status === 'FAILED' ? 'Provider reported failure' : null
                );
                $settled++;
            }
        }

        return array(
            'processed' => $processed,
            'failed'    => $failed,
            'message'   => $settled.' settled of '.$processed.' checked',
        );
    }

    /* ================= virtual number settlement (§10, §11) ================ */

    /**
     * Poll live virtual-number reservations for their OTP, and expire the ones
     * whose deadline has passed.
     *
     * This is the worker the whole domain hinges on. A virtual number is the
     * first thing this panel sells where doing nothing is the expensive
     * option: the customer has already paid, the vendor is holding a number
     * for a handful of minutes, and if nobody checks, the reservation dies
     * unfulfilled with the charge still taken. So it must run often — and
     * every outcome, including "the deadline passed", is settled through
     * NumberService, which refunds via TransactionEngine.
     *
     * Expiry runs *after* polling on purpose: a code that arrived in the last
     * few seconds before the deadline still counts, and checking first means
     * the customer keeps a number they actually received a code on.
     */
    public function numbers_status($limit = 200) {
        $this->need(array('Virtual_number_model', 'Service_transaction_model'),
                    array('NumberService'));

        $live = $this->ci->Virtual_number_model->awaiting_sms($limit);
        $expired = $this->ci->Virtual_number_model->expired(null, $limit);
        if (!$live && !$expired) {
            return array('processed'=>0, 'failed'=>0, 'message'=>'no live number reservations');
        }

        $processed = 0; $failed = 0; $received = 0; $released = 0;
        $handled = array();

        foreach ($live as $number) {
            $handled[(int)$number->id] = true;
            try {
                // Move attempted rows to the back of the next bounded batch,
                // even if a provider is unavailable or has returned no SMS.
                $this->ci->Virtual_number_model->update_fields($number->id, array());
                $res = $this->ci->numberservice->poll($number, 'CRON');
            } catch (Throwable $e) {
                log_message('error', 'numbers_status poll: '.$e->getMessage());
                $failed++;
                continue;
            }
            $processed++;
            if (empty($res['ok'])) { $failed++; continue; }
            if (!empty($res['new_messages'])) $received++;
            if (in_array($res['state'] ?? '', array('EXPIRED','CANCELLED','BANNED'), true)) $released++;
        }

        // Reservations the poll did not reach — no vendor reference, or the
        // list was truncated by $limit — still have to be settled, or a
        // customer stays charged for a number nobody will ever check again.
        foreach ($expired as $number) {
            if (isset($handled[(int)$number->id])) continue;
            try {
                $this->ci->Virtual_number_model->update_fields($number->id, array());
                $res = $this->ci->numberservice->expire($number, 'CRON');
            } catch (Throwable $e) {
                log_message('error', 'numbers_status expire: '.$e->getMessage());
                $failed++;
                continue;
            }
            $processed++;
            if (empty($res['ok'])) { $failed++; continue; }
            $released++;
        }

        return array(
            'processed' => $processed,
            'failed'    => $failed,
            'message'   => $received.' received a code, '.$released.' released of '.$processed.' checked',
        );
    }

    /* =============== stuck service purchases (every domain) ================ */

    /**
     * Close service purchases that nothing else can ever settle.
     *
     * Each domain has its own settlement worker, and each of them can only act
     * on rows it can see. Two shapes are invisible to all of them, and both
     * leave a customer charged for something they never received:
     *
     *  - **PROCESSING with no provider reference.** `pending_provider_sync()`
     *    explicitly filters those out — there is nothing to poll with. It
     *    happens when a vendor accepts a purchase without returning a
     *    reference, or when the process died between the charge and the
     *    response. VTU had no give-up rule of any kind, so such a row stayed
     *    PROCESSING for ever: the money was gone, the airtime never arrived,
     *    and no screen, worker or alert would ever mention it again.
     *  - **PENDING.** The row never entered provider dispatch. Normally no
     *    money moved, but older number purchases could have an unlinked debit;
     *    TransactionEngine checks for that before closing or refunding one.
     *
     * Gift cards already had this discipline (`giftcard_give_up_minutes`), and
     * this generalises it to every domain — including a hard backstop for rows
     * that DO have a reference but whose own worker has plainly stopped
     * settling them.
     *
     * Refunds go through TransactionEngine, so they are capped, idempotent,
     * recorded in the status history and announced to the customer. An unpaid
     * PENDING row refunds nothing; an unambiguously matched older number
     * debit is recovered and reversed instead.
     */
    public function service_recovery($limit = 200) {
        $this->need(array('Service_transaction_model'), array('TransactionEngine'));

        $soft_minutes = $this->setting_int('service_stuck_minutes', 60, 5, 10080);
        $hard_hours   = $this->setting_int('service_abandon_hours', 24, 1, 720);
        $soft_cutoff  = gmdate('Y-m-d H:i:s', time() - ($soft_minutes * 60));
        $hard_cutoff  = gmdate('Y-m-d H:i:s', time() - ($hard_hours * 3600));

        $stuck = $this->ci->Service_transaction_model->stuck($soft_cutoff, $hard_cutoff, $limit);
        if (!$stuck) {
            return array('processed'=>0, 'failed'=>0, 'refunded'=>0,
                         'message'=>'no stuck service purchases');
        }

        $processed = 0; $failed = 0; $refunded = 0; $skipped = 0;
        foreach ($stuck as $tx) {
            // A domain whose PROCESSING state is a *feature* must not be swept
            // on the generic window. Marketplace escrow is the case that
            // matters: a purchase sits PROCESSING for the whole inspection
            // period (72 hours by default, up to 30 days), so the 24-hour
            // backstop would have refunded buyers of goods that had already
            // shipped — and left the order, the stock and the download intact
            // while doing it.
            if (!$this->recovery_due($tx)) { $skipped++; continue; }

            // Marketplace refunds are not a bare ledger reversal: the escrow
            // row has to be claimed, the stock put back and the download
            // revoked. MarketplaceService owns that sequence, so the sweep
            // asks it rather than reimplementing half of it.
            if (strtoupper((string)$tx->service_domain) === 'MARKETPLACE') {
                $outcome = $this->recover_marketplace($tx);
                if ($outcome === 'refunded') { $processed++; $refunded++; }
                elseif ($outcome === 'skipped') { $skipped++; }
                else { $failed++; }
                continue;
            }
            $reason = $tx->status === 'PENDING'
                ? 'Abandoned before payment completed'
                : ($tx->provider_reference
                    ? 'The provider never settled this purchase'
                    : 'The provider accepted nothing we can check on');
            try {
                // FAILED rather than REFUNDED: the purchase failed, and the
                // refund is a consequence the engine applies. REFUNDED is
                // reserved for a purchase that succeeded and was given back.
                $res = $this->ci->transactionengine->transition(
                    $tx->id, 'FAILED', 'SYSTEM', $reason
                );
            } catch (Throwable $e) {
                $failed++;
                log_message('error', "service_recovery {$tx->id}: ".$e->getMessage());
                continue;
            }
            if (empty($res['ok'])) { $failed++; continue; }
            $processed++;
            if (!empty($res['refunded'])) $refunded++;
        }

        return array(
            'processed' => $processed,
            'failed'    => $failed,
            'refunded'  => $refunded,
            'skipped'   => $skipped,
            'message'   => "{$processed} closed, {$refunded} refunded, {$failed} failed, "
                          ."{$skipped} still inside their own window",
        );
    }

    /**
     * Whether this purchase is genuinely stuck, or simply living the life its
     * own domain gives it.
     *
     * The generic windows suit a domain that settles in seconds. Marketplace
     * escrow does not: the buyer's money is deliberately held until the
     * inspection period ends, and `marketplace_release` is the worker that
     * ends it. The sweep therefore waits for the escrow window *plus* a day of
     * grace before treating such an order as abandoned — by which point the
     * release worker has plainly stopped running, which is a real fault.
     */
    private function recovery_due($tx) {
        if (strtoupper((string)$tx->service_domain) !== 'MARKETPLACE') return true;

        $escrow_hours = $this->setting_int('marketplace_auto_release_hours', 72, 1, 720);
        $window = max($this->setting_int('service_abandon_hours', 24, 1, 720), $escrow_hours + 24);
        return strtotime((string)$tx->created_at.' UTC') < time() - ($window * 3600);
    }

    /**
     * Close an abandoned marketplace purchase through the service that owns
     * escrow, so the order, the stock and the buyer's money all move together.
     *
     * Returns 'refunded', 'failed' or 'skipped' — skipped means "not
     * sweepable", which is what an order under active staff review (ON_HOLD)
     * is: the sweep must never resolve a hold behind the reviewer's back,
     * and counting it as a failure would page somebody for doing their job.
     */
    private function recover_marketplace($tx) {
        try {
            $this->ci->load->library('MarketplaceService');
            $this->ci->load->model('Marketplace_order_model');
            $order = $this->ci->Marketplace_order_model->find_by_transaction($tx->id);
            if (!$order) {
                // No escrow row to keep in step: fall back to the plain refund.
                $res = $this->ci->transactionengine->transition(
                    $tx->id, 'FAILED', 'SYSTEM', 'The marketplace order behind this purchase is missing');
                return !empty($res['ok']) ? 'refunded' : 'failed';
            }
            if ($order->status === 'ON_HOLD') return 'skipped';
            $res = $this->ci->marketplaceservice->refund(
                $order, null, 'Escrow was never released; the purchase was abandoned');
            return !empty($res['ok']) ? 'refunded' : 'failed';
        } catch (Throwable $e) {
            log_message('error', "service_recovery marketplace {$tx->id}: ".$e->getMessage());
            return 'failed';
        }
    }

    /* ======================== identity retention =========================== */

    /**
     * Delete identity results that have outlived their retention window (§22).
     *
     * This is the job that makes the promise on the customer-facing page true.
     * It is scheduled nightly rather than hourly because retention is measured
     * in days, and a sweep that runs while staff are working is a sweep that
     * deletes a record somebody has open.
     *
     * The work itself lives in IdentityService::purge_expired(), so the
     * scheduled sweep and the admin's "delete this now" button clear exactly
     * the same fields. Only the payload goes; the row, the money and the audit
     * trail stay.
     */
    public function identity_purge($limit = 500) {
        $this->need(array('Identity_check_model'), array('IdentityService'));
        return $this->ci->identityservice->purge_expired(null, $limit);
    }

    /* ===================== gift card delivery (§23) ======================== */

    /**
     * Chase gift card orders the vendor accepted but has not issued codes for.
     *
     * This is the worker that closes the gap the domain is built around: a
     * gift card order is accepted in one call and delivered in another, and
     * between them the customer has paid for a code that does not exist yet.
     * Doing nothing leaves them charged indefinitely, so this runs every two
     * minutes — often enough that the usual case (a card issued seconds later,
     * already collected inline by the purchase itself) is a no-op, and slow
     * enough not to hammer a vendor that is genuinely still minting.
     *
     * The work lives in GiftcardService::settle_open_orders(), so the sweep,
     * the purchase path and the admin's "check now" button apply identical
     * rules — including the one that decides when an undelivered order stops
     * being worth retrying and becomes a refund.
     */
    public function giftcard_sales($limit = 50) {
        $this->need(array('Giftcard_sale_model', 'Prestmit_payout_model'), array('GiftcardSellService', 'PrestmitPayoutService'));
        $sales = $this->ci->giftcardsellservice->settle_open($limit);
        // In-flight Prestmit bank payouts are only ever looked up (GET), never re-sent.
        $payouts = $this->ci->prestmitpayoutservice->reconcile_open(min(50, (int)$limit));
        return array('processed' => $sales['processed'] + $payouts['processed'],
            'failed' => $sales['failed'] + $payouts['failed'],
            'message' => $sales['message'].' '.$payouts['processed'].' bank payout(s) checked.');
    }

    public function giftcard_codes($limit = 100) {
        $this->need(array('Giftcard_order_model'), array('GiftcardService'));
        return $this->ci->giftcardservice->settle_open_orders($limit);
    }

    /* ===================== marketplace escrow release ===================== */

    /**
     * Release delivered marketplace orders after their inspection window.
     * Disputes never enter this query: opening one changes status and clears
     * release_due_at. The limit bounds both runtime and wallet lock pressure.
     */
    public function marketplace_release($limit = 100) {
        $this->need(array('Marketplace_order_model'), array('MarketplaceService'));
        $due = $this->ci->Marketplace_order_model->due_for_release($limit);
        if (!$due) return array('processed'=>0, 'failed'=>0, 'message'=>'no marketplace escrow due');

        $processed = 0; $failed = 0; $released = 0;
        foreach ($due as $order) {
            try {
                $res = $this->ci->marketplaceservice->release($order, 'CRON', null);
            } catch (Exception $e) {
                log_message('error', 'marketplace_release: '.$e->getMessage());
                $failed++;
                continue;
            }
            $processed++;
            if (empty($res['ok'])) $failed++; else $released++;
        }
        return array(
            'processed' => $processed,
            'failed' => $failed,
            'message' => $released.' marketplace escrow order(s) released',
        );
    }

    /* ======================= earnings maintenance ========================= */

    /**
     * Release earnings whose holding period has elapsed.
     *
     * Without this an earning created with a hold would sit PENDING forever and
     * could never be withdrawn — the holding period would be a life sentence
     * rather than a delay. EarningsService::release_due() moves each row with a
     * compare-and-set, so two overlapping runs cannot release the same earning
     * twice.
     */
    public function earnings_release($limit = 500) {
        $this->need(array('Earning_model'), array('EarningsService'));
        $released = $this->ci->earningsservice->release_due($limit);

        return array(
            'processed' => $released,
            'failed'    => 0,
            'message'   => $released
                ? $released.' earning(s) became available'
                : 'no earnings due for release',
        );
    }

    /**
     * Close out bank-transfer checkouts whose 30-minute window has passed.
     *
     * Cosmetic for the customer, load-bearing for support: a PENDING checkout
     * from three weeks ago is noise that hides the one from ten minutes ago
     * that genuinely needs attention. A late webhook still reconciles, because
     * the payment transaction itself is matched by reference, not by this row's
     * status.
     */
    public function fundsvera_expire($limit = 200) {
        $this->need(array('Fundsvera_checkout_model'));
        $expired = $this->ci->Fundsvera_checkout_model->expire_stale($limit);

        return array(
            'processed' => $expired,
            'failed'    => 0,
            'message'   => $expired
                ? $expired.' expired bank transfer checkout(s) closed'
                : 'no stale checkouts',
        );
    }

    /* ===================== order status synchronisation ==================== */

    /**
     * Poll providers for the status of in-flight orders.
     *
     * Orders are grouped per provider and queried in batches so one HTTP call
     * covers many orders. Each resulting status change goes through
     * OrderService::apply_status(), which owns the state machine, the history
     * log and any refund.
     */
    public function order_status($limit = 200, $batch_size = 50) {
        $this->need(array('Order_model', 'Provider_model'), array('ProviderSyncService', 'OrderService'));

        $orders = $this->ci->Order_model->pending_provider_sync($limit);
        if (!$orders) return array('processed'=>0, 'failed'=>0, 'message'=>'no orders awaiting sync');

        // Group by provider so each provider is called once per batch.
        $by_provider = array();
        foreach ($orders as $o) {
            if (!$o->provider_id || !$o->provider_order_id) continue;
            $by_provider[(int)$o->provider_id][] = $o;
        }

        $processed = 0; $failed = 0; $changed = 0;
        foreach ($by_provider as $provider_id => $rows) {
            $provider = $this->ci->Provider_model->find_by_id($provider_id);
            if (!$provider) { $failed += count($rows); continue; }

            try {
                $adapter = $this->ci->providersyncservice->adapter($provider);
            } catch (Exception $e) {
                log_message('error', "order_status: no adapter for provider {$provider_id}: ".$e->getMessage());
                $failed += count($rows);
                continue;
            }

            foreach (array_chunk($rows, $batch_size) as $chunk) {
                $ids = array();
                foreach ($chunk as $o) $ids[(string)$o->provider_order_id] = $o;

                try {
                    $res = $adapter->getMultipleOrderStatus(array_keys($ids));
                } catch (Exception $e) {
                    log_message('error', "order_status: provider {$provider_id} call failed: ".$e->getMessage());
                    $failed += count($chunk);
                    continue;
                }
                if (empty($res['ok']) || !is_array($res['data'] ?? null)) {
                    $failed += count($chunk);
                    continue;
                }

                foreach ($res['data'] as $key => $payload) {
                    // Providers key the response either by order id or as a list.
                    $order = $ids[(string)$key] ?? null;
                    if (!$order && is_array($payload) && isset($payload['order'])) {
                        $order = $ids[(string)$payload['order']] ?? null;
                    }
                    if (!$order || !is_array($payload)) continue;

                    $processed++;
                    if ($this->apply_provider_status($order, $payload)) $changed++;
                }
            }
        }

        return array(
            'processed' => $processed,
            'failed'    => $failed,
            'message'   => "{$processed} polled, {$changed} changed, {$failed} failed",
        );
    }

    /** Translate one provider payload into a status transition. */
    private function apply_provider_status($order, array $payload) {
        $raw = strtolower(trim((string)($payload['status'] ?? '')));
        if ($raw === '') return false;

        $new = self::$status_map[$raw] ?? null;
        if ($new === null) {
            log_message('error', "order_status: unknown provider status '{$raw}' for order {$order->public_id}");
            return false;
        }
        if ($new === $order->status) return false;

        $extra = array();
        // A partial delivery carries the undelivered remainder; apply_status()
        // refunds that share proportionally.
        if (isset($payload['remains']) && is_numeric($payload['remains'])) {
            $extra['remains'] = (int)$payload['remains'];
        }
        if ($new === 'PARTIAL' && !isset($extra['remains'])) {
            // Without a remainder we cannot compute the refund; leave it for a
            // human rather than guessing.
            log_message('error', "order_status: PARTIAL without remains for order {$order->public_id}");
            return false;
        }
        if (isset($payload['start_count']) && is_numeric($payload['start_count'])) {
            $this->ci->db->where('id', $order->id)
                ->update('orders', array('start_count' => (int)$payload['start_count']));
        }

        try {
            $res = $this->ci->orderservice->apply_status($order, $new, 'PROVIDER', 'Provider reported '.$raw, $extra);
            if (empty($res['ok'])) {
                log_message('error', "order_status: {$order->public_id} -> {$new} rejected: ".($res['error'] ?? '?'));
                return false;
            }
            return true;
        } catch (Exception $e) {
            log_message('error', "order_status: {$order->public_id} failed: ".$e->getMessage());
            return false;
        }
    }

    /* ============================== drip-feed ============================== */

    /**
     * Execute drip-feed runs that are due.
     *
     * The charge was already taken when the schedule was created, so each run
     * places its child order without charging again.
     */
    public function dripfeed($limit = 100) {
        if (!marvy_feature_enabled('dripfeed', true)) {
            return array('processed'=>0, 'failed'=>0, 'message'=>'dripfeed feature disabled');
        }
        $this->need(array('Dripfeed_order_model'), array('DripfeedService'));

        $due = $this->ci->Dripfeed_order_model->due_runs($limit);
        if (!$due) return array('processed'=>0, 'failed'=>0, 'message'=>'no runs due');

        $processed = 0; $failed = 0;
        foreach ($due as $drip) {
            try {
                $result = $this->ci->dripfeedservice->execute_due_run($drip);
                if (!empty($result['ok'])) {
                    $processed++;
                } elseif (!empty($result['skipped'])) {
                    continue;
                } else {
                    $failed++;
                    log_message('error', "dripfeed {$drip->public_id}: ".($result['error'] ?? 'unknown'));
                }
            } catch (Exception $e) {
                $failed++;
                log_message('error', "dripfeed {$drip->public_id} threw: ".$e->getMessage());
            }
        }
        return array(
            'processed' => $processed,
            'failed'    => $failed,
            'message'   => "{$processed} runs executed, {$failed} failed",
        );
    }

    /* ============================ subscriptions ============================ */

    /** Place the next order for subscriptions whose execution time has arrived. */
    public function subscriptions($limit = 100) {
        if (!marvy_feature_enabled('subscriptions', true)) {
            return array('processed'=>0, 'failed'=>0, 'message'=>'subscriptions feature disabled');
        }
        $this->need(array('Subscription_model'), array('SubscriptionService'));

        $due = $this->ci->Subscription_model->due($limit);
        if (!$due) return array('processed'=>0, 'failed'=>0, 'message'=>'no subscriptions due');

        $processed = 0; $failed = 0;
        foreach ($due as $sub) {
            try {
                $result = $this->ci->subscriptionservice->execute_due($sub);
                if (!empty($result['ok'])) $processed++;
                elseif (empty($result['skipped'])) {
                    $failed++;
                    log_message('error', "subscription {$sub->public_id}: ".($result['error'] ?? 'unknown'));
                }
            } catch (Exception $e) {
                $failed++;
                log_message('error', "subscription {$sub->public_id} threw: ".$e->getMessage());
            }
        }
        return array(
            'processed' => $processed,
            'failed'    => $failed,
            'message'   => "{$processed} executed, {$failed} failed",
        );
    }

    /* ============================= email queue ============================= */

    /**
     * Deliver queued email.
     *
     * A message is claimed with a compare-and-set on its status before any send
     * attempt, so two overlapping runs cannot deliver the same email twice.
     * Failures back off exponentially and are abandoned after max_attempts.
     */
    public function email_queue($limit = 50, $max_attempts = 5) {
        $this->need(array(), array('MailService'));

        // Recover rows stranded mid-send before picking up new work.
        //
        // A message is flipped QUEUED -> SENDING and only moved to SENT/FAILED
        // once the transport answers. If the process dies in between — PHP
        // timeout on a slow SMTP host, the worker being killed, a fatal — the
        // row keeps the SENDING status forever. Nothing selects it (this
        // worker only reads QUEUED), so it is never retried and never
        // reported as failed: it just sits in the queue looking busy. That is
        // indistinguishable, from the operator's side, from mail that is
        // simply "stuck". Anything still SENDING after the grace period below
        // cannot be a live send, so hand it back to the queue.
        $stale_before = gmdate('Y-m-d H:i:s', time() - self::SENDING_GRACE_SECONDS);
        $this->ci->db->where('status', 'SENDING')
            ->where('scheduled_at <=', $stale_before)
            ->update('email_queue', array(
                'status'     => 'QUEUED',
                'last_error' => 'delivery was interrupted before it completed; requeued automatically',
            ));

        $rows = $this->ci->db
            ->where('status', 'QUEUED')
            ->where('scheduled_at <=', gmdate('Y-m-d H:i:s'))
            ->order_by('scheduled_at', 'ASC')
            ->limit($limit)
            ->get('email_queue')->result();
        if (!$rows) return array('processed'=>0, 'failed'=>0, 'message'=>'queue empty');

        $sent = 0; $failed = 0;
        foreach ($rows as $mail) {
            // Claim: only the run that flips QUEUED -> SENDING owns this row.
            // scheduled_at is stamped with the claim time so the stale-SENDING
            // sweep above can tell an abandoned row from a live send.
            $this->ci->db->where('id', $mail->id)->where('status', 'QUEUED')
                ->update('email_queue', array(
                    'status'       => 'SENDING',
                    'scheduled_at' => gmdate('Y-m-d H:i:s'),
                ));
            if ((int)$this->ci->db->affected_rows() !== 1) continue;

            $attempts = (int)$mail->attempts + 1;
            try {
                $ok = $this->ci->mailservice->deliver($mail);
            } catch (Exception $e) {
                $ok = array('ok' => false, 'error' => $e->getMessage());
            }

            if (!empty($ok['ok'])) {
                $sent++;
                $this->ci->db->where('id', $mail->id)->update('email_queue', array(
                    'status'   => 'SENT',
                    'attempts' => $attempts,
                    'sent_at'  => gmdate('Y-m-d H:i:s'),
                    'last_error' => null,
                ));
                continue;
            }

            $failed++;
            $error = substr((string)($ok['error'] ?? 'send failed'), 0, 1000);
            // Keep the actionable hint on the row too: the queue screen is
            // where the operator reads why mail died, and "check the SMTP
            // host" is useless next to "switch Admin → Settings → Email →
            // Transport to mail".
            if (!empty($ok['hint'])) {
                $error .= ' — '.substr((string)$ok['hint'], 0, 600);
            }
            if ($attempts >= $max_attempts) {
                $this->ci->db->where('id', $mail->id)->update('email_queue', array(
                    'status' => 'FAILED', 'attempts' => $attempts, 'last_error' => $error,
                ));
            } else {
                // Exponential backoff: 2^attempts minutes.
                $this->ci->db->where('id', $mail->id)->update('email_queue', array(
                    'status'       => 'QUEUED',
                    'attempts'     => $attempts,
                    'last_error'   => $error,
                    'scheduled_at' => gmdate('Y-m-d H:i:s', time() + (60 * pow(2, $attempts))),
                ));
            }
        }
        return array(
            'processed' => $sent,
            'failed'    => $failed,
            'message'   => "{$sent} sent, {$failed} failed",
        );
    }

    /* ============================== inbox ================================ */

    /**
     * Pull new mail from the configured mailbox into the dashboard inboxes.
     *
     * The sending half of email is the queue above; this is the receiving
     * half — mail addressed to the configured SMTP account lands on the
     * admin dashboard, mail addressed to a registered customer lands in
     * that customer's dashboard (InboxService routes and stores it). Every
     * poll run is bounded by $limit and reports what it did, exactly like
     * the other workers, so job_runs shows the inbox traffic like any other
     * pipeline.
     */
    public function inbox_poll($limit = 50) {
        $this->need(array(), array('InboxService'));
        $res = $this->ci->inboxservice->poll_once($limit);
        return array(
            'processed' => (int) ($res['processed'] ?? 0),
            'failed'    => (int) ($res['failed'] ?? 0),
            'message'   => (string) ($res['message'] ?? 'nothing to do'),
        );
    }

    /* =========================== provider health =========================== */

    /** Ping every active provider and record its health. */
    public function provider_health() {
        $this->need(array('Provider_model'), array('ProviderSyncService'));

        $providers = $this->ci->Provider_model->active();
        if (!$providers) return array('processed'=>0, 'failed'=>0, 'message'=>'no active providers');

        $ok = 0; $bad = 0;
        foreach ($providers as $provider) {
            try {
                $res = $this->ci->providersyncservice->test_connection($provider);
                if (!empty($res['ok'])) $ok++; else $bad++;
            } catch (Exception $e) {
                $bad++;
                log_message('error', "provider_health {$provider->id}: ".$e->getMessage());
            }
        }
        return array('processed'=>$ok, 'failed'=>$bad, 'message'=>"{$ok} healthy, {$bad} unhealthy");
    }

    /**
     * Refresh display-currency exchange rates automatically.
     *
     * The public provider endpoint returns rates with the panel's accounting
     * currency as the base (NGN by default). We update every configured row:
     * display currencies receive provider rates, while the base NGN row is
     * pinned to 1.00000000 and gets fresh source/timestamp metadata too. We
     * never write a missing/invalid provider value over a known-good display
     * rate. This job is scheduled hourly and is also picked up by
     * the in-app CronScheduler auto-run heartbeat when a host has not installed
     * the crontab yet.
     */
    public function currency_rates() {
        $this->need(array(), array('CurrencyService', 'SecureHttpClient'));

        $base = strtoupper((string)$this->ci->currencyservice->base_code());
        $url = $this->currency_rate_url($base);
        $host = parse_url($url, PHP_URL_HOST) ?: 'configured-provider';
        $timeout = $this->currency_rate_timeout();

        $response = $this->ci->securehttpclient->get($url, array('Accept: application/json'), array(
            'timeout' => $timeout,
            'connect_timeout' => min(5, $timeout),
            'max_retries' => 0,
        ));
        $http = (int)($response['http_code'] ?? 0);
        if ($http < 200 || $http >= 300) {
            $error = (string)($response['error'] ?? ('HTTP '.$http));
            return array('processed' => 0, 'failed' => 1,
                'message' => 'FX provider request failed: '.$error);
        }

        $data = json_decode((string)($response['body'] ?? ''), true);
        if (!is_array($data)) {
            return array('processed' => 0, 'failed' => 1,
                'message' => 'FX provider returned invalid JSON');
        }
        if (isset($data['result']) && in_array(strtolower((string)$data['result']), array('error', 'failed', 'failure'), true)) {
            $message = (string)($data['error-type'] ?? $data['message'] ?? 'FX provider reported an error');
            return array('processed' => 0, 'failed' => 1, 'message' => $message);
        }

        $rates = $this->currency_rates_from_payload($data);
        if (!$rates) {
            return array('processed' => 0, 'failed' => 1,
                'message' => 'FX provider returned no rates');
        }

        $provider_base = strtoupper((string)($data['base_code'] ?? $data['base'] ?? $data['base_currency'] ?? ''));
        if ($provider_base !== '' && $provider_base !== $base) {
            $rebased = $this->rebase_currency_rates($rates, $provider_base, $base);
            if (!$rebased) {
                return array('processed' => 0, 'failed' => 1,
                    'message' => 'FX provider base mismatch: expected '.$base.', got '.$provider_base
                        .'; payload did not include a usable '.$base.' rate to rebase');
            }
            $rates = $rebased;
        }

        $processed = 0;
        $failed = 0;
        $checked = 0;
        $foreign_checked = 0;
        $foreign_processed = 0;
        foreach ($this->ci->currencyservice->all() as $row) {
            $checked++;

            $code = strtoupper((string)$row->code);
            if ((int)$row->is_base === 1) {
                // NGN (the base row) must update too, but its rate is fixed by
                // accounting identity: one naira is one naira. Refreshing it
                // means pinning exchange_rate back to 1.00000000 and updating
                // rate_source/rate_updated_at alongside the foreign rows.
                $result = $this->ci->currencyservice->refresh_base_rate($code, null, 'AUTO:'.$host);
                if (!empty($result['ok'])) $processed++; else $failed++;
                continue;
            }

            $foreign_checked++;
            $rate = $rates[$code] ?? null;
            if (!is_numeric($rate) || (float)$rate <= 0) {
                $failed++;
                continue;
            }

            $rate = number_format((float)$rate, 8, '.', '');
            $result = $this->ci->currencyservice->set_rate($code, $rate, null, 'AUTO:'.$host);
            if (!empty($result['ok'])) {
                $processed++;
                $foreign_processed++;
            } else {
                $failed++;
            }
        }

        if ($checked === 0) {
            return array('processed' => 0, 'failed' => 0, 'message' => 'no currencies to update');
        }

        return array(
            'processed' => $processed,
            'failed'    => $failed,
            'foreign_processed' => $foreign_processed,
            'foreign_checked' => $foreign_checked,
            'message'   => 'updated '.$processed.' rate(s) from '.$host.($failed ? '; '.$failed.' skipped' : ''),
        );
    }

    /** Provider URL for automatic FX updates. {BASE} is expanded for operators who customise it. */
    private function currency_rate_url($base) {
        $configured = $this->currency_env('CURRENCY_RATE_API_URL', '');
        if ($configured === '') {
            return 'https://open.er-api.com/v6/latest/'.rawurlencode((string)$base);
        }
        $configured = str_replace(array('{BASE}', '{base}'), rawurlencode((string)$base), $configured);
        return $configured;
    }

    /** Timeout for the FX request, bounded so the auto-run heartbeat cannot spend a whole request on it. */
    private function currency_rate_timeout() {
        $raw = $this->currency_env('CURRENCY_RATE_TIMEOUT', '12');
        $timeout = (int)$raw;
        if ($timeout < 3) $timeout = 3;
        if ($timeout > 30) $timeout = 30;
        return $timeout;
    }

    /** Read a currency-updater env var, honouring both canonical and VP_ names. */
    private function currency_env($name, $default = '') {
        if (class_exists('Env') && method_exists('Env', 'get')) {
            $value = Env::get($name, null);
            if ($value !== null && trim((string)$value) !== '') return trim((string)$value);
        }
        if (function_exists('env_str')) {
            $value = env_str($name, null);
            if ($value !== null && trim((string)$value) !== '') return trim((string)$value);
            $value = env_str('VP_'.$name, null);
            if ($value !== null && trim((string)$value) !== '') return trim((string)$value);
            return $default;
        }
        foreach (array($name, 'VP_'.$name) as $key) {
            $value = getenv($key);
            if ($value !== false && trim((string)$value) !== '') return trim((string)$value);
        }
        return $default;
    }

    /** Convert provider-base rates into this panel's base convention. */
    private function rebase_currency_rates(array $rates, $provider_base, $base) {
        $provider_base = strtoupper((string)$provider_base);
        $base = strtoupper((string)$base);
        if ($provider_base === '' || $base === '' || $provider_base === $base) return $rates;

        if (!isset($rates[$provider_base])) {
            // FX APIs often omit the base code from their own rates object.
            $rates[$provider_base] = 1;
        }

        $base_rate = $rates[$base] ?? null;
        if (!is_numeric($base_rate) || (float)$base_rate <= 0) return array();

        $normalised = array();
        foreach ($rates as $code => $rate) {
            $code = strtoupper((string)$code);
            if ($code === $base) {
                $normalised[$code] = 1;
                continue;
            }
            if (!is_numeric($rate) || (float)$rate <= 0) continue;
            // Provider payloads say: provider_base → code. The panel stores:
            // panel_base → code. Divide by provider_base → panel_base. For
            // example, USD payload NGN=1550 gives USD per NGN = 1 / 1550.
            $normalised[$code] = (float)$rate / (float)$base_rate;
        }
        return $normalised;
    }

    /** Normalise common FX API shapes into CODE => rate. */
    private function currency_rates_from_payload(array $data) {
        $payload = array();
        if (isset($data['rates']) && is_array($data['rates'])) {
            $payload = $data['rates'];
        } elseif (isset($data['conversion_rates']) && is_array($data['conversion_rates'])) {
            $payload = $data['conversion_rates'];
        }

        $rates = array();
        foreach ($payload as $code => $rate) {
            $rates[strtoupper((string)$code)] = $rate;
        }
        return $rates;
    }

    /** Refresh the service catalogue for providers whose interval has elapsed. */
    public function provider_sync() {
        $this->need(array('Provider_model'), array('ProviderSyncService'));

        $providers = $this->ci->Provider_model->due_for_sync();
        if (!$providers) return array('processed'=>0, 'failed'=>0, 'message'=>'no providers due');

        $ok = 0; $bad = 0; $items = 0;
        foreach ($providers as $provider) {
            try {
                $res = $this->ci->providersyncservice->sync_services($provider);
                if (!empty($res['ok'])) { $ok++; $items += (int)($res['total'] ?? 0); }
                else $bad++;
            } catch (Exception $e) {
                $bad++;
                log_message('error', "provider_sync {$provider->id}: ".$e->getMessage());
            }
        }
        return array('processed'=>$ok, 'failed'=>$bad, 'message'=>"{$ok} providers synced ({$items} services), {$bad} failed");
    }

    /* ======================== payment reconciliation ======================= */

    /**
     * Reconcile deposits the gateway never told us about, then age out the
     * ones that were genuinely never paid.
     *
     * This used to do only the second half: after seven days every PENDING
     * deposit was marked FAILED without anyone ever asking the provider
     * whether the money had arrived. A single lost webhook — a deploy during
     * the callback, a 500, a firewall blip, a signature refused because the
     * secret was rotated — therefore turned a real payment into a written-off
     * deposit, and the customer's money simply vanished from their point of
     * view.
     *
     * The order of work matters:
     *
     *   1. Replay callbacks we stored but never finished processing. They are
     *      already signature-verified; something transient stopped them.
     *   2. Ask each gateway directly about deposits that have been pending
     *      longer than the grace period. A provider-confirmed payment is
     *      credited (through PaymentService::confirm, so exactly once); a
     *      provider-confirmed failure is closed.
     *   3. Only then expire what is past the window AND could not be verified.
     *      A deposit whose gateway cannot be reached is never expired — an
     *      outage on our side must not cost a customer their money.
     *
     * @param int $stale_days     age at which an unverifiable deposit is closed
     * @param int $limit          rows examined per tick
     * @param int $grace_minutes  how long to let the webhook arrive on its own
     */
    public function payment_reconciliation($stale_days = null, $limit = 500, $grace_minutes = null) {
        $this->need(array('Payment_transaction_model', 'Payment_webhook_model', 'Wallet_model', 'Setting_model'),
                    array('PaymentService'));

        // Operators tune both windows from Admin → Settings → Deposits; the
        // arguments stay for tests and for a one-off manual run.
        if ($stale_days === null)    $stale_days    = $this->setting_int('deposit_expiry_days', 7, 1, 365);
        if ($grace_minutes === null) $grace_minutes = $this->setting_int('deposit_grace_minutes', 20, 1, 1440);

        $replayed = $this->replay_unprocessed_webhooks($limit);

        $grace  = gmdate('Y-m-d H:i:s', time() - ($grace_minutes * 60));
        $cutoff = gmdate('Y-m-d H:i:s', time() - ($stale_days * 86400));

        $pending = $this->ci->db
            ->where_in('status', array('CREATED', 'PENDING'))
            ->where('created_at <', $grace)
            ->order_by('created_at', 'ASC')
            ->limit($limit)
            ->get('payment_transactions')->result();

        $credited = 0; $closed = 0; $expired = 0; $unknown = 0; $failed = 0;

        foreach ($pending as $tx) {
            try {
                $verdict = $this->verify_with_gateway($tx);

                if ($verdict['status'] === 'SUCCESS') {
                    $res = $this->ci->paymentservice->confirm($tx, 'RECONCILIATION', $verdict['provider_tx_id']);
                    if (!empty($res['ok'])) {
                        $credited++;
                        log_message('error', 'payment_reconciliation: credited '.$tx->public_id
                            .' from a provider check — its webhook never arrived');
                    } else {
                        $failed++;
                    }
                    continue;
                }

                if ($verdict['status'] === 'FAILED') {
                    $this->ci->paymentservice->mark_failed($tx->id,
                        'Closed by reconciliation: the gateway reports this payment as '
                        .strtolower((string)($verdict['detail'] ?: 'failed')).'.');
                    $closed++;
                    continue;
                }

                // Still pending, or nobody to ask. Expire only when it is past
                // the window and the answer was neither "the provider is down"
                // nor "they paid, but short/wrong-currency" — both of those need a human,
                // and writing either off would be writing off real money.
                $never_expire = in_array($verdict['status'], array('UNREACHABLE', 'UNDERPAID', 'CURRENCY_MISMATCH', 'BAD_PROVIDER_AMOUNT'), true);
                if (!$never_expire && (string)($tx->created_at ?? '') < $cutoff) {
                    $this->ci->paymentservice->mark_failed($tx->id,
                        "Expired: no payment received within {$stale_days} days");
                    $expired++;
                } else {
                    $unknown++;
                }
            } catch (Throwable $e) {
                $failed++;
                log_message('error', 'payment_reconciliation '.$tx->id.': '.$e->getMessage());
            }
        }

        // Bounded recovery picks up verified shop deposits even when the
        // webhook response or browser return died after wallet credit. An
        // existing PROCESSING/REVIEW row is deliberately never retried.
        try {
            $this->ci->load->library('ShopCheckoutExecutionService');
            $saved = $this->ci->db->select('pt.id AS payment_id', false)
                ->from('shop_checkout_intents sci')
                ->join('payment_transactions pt', 'pt.idempotency_key = sci.payment_idempotency_key AND pt.user_id = sci.user_id', 'inner')
                ->join('shop_checkout_executions sce', 'sce.intent_id = sci.id', 'left')
                ->where('pt.status', 'SUCCESS')->where('sce.id', null)
                ->order_by('sci.id', 'ASC')->limit(min(25, max(1, (int)$limit)))->get()->result();
            foreach ($saved as $row) $this->ci->shopcheckoutexecutionservice->complete((int)$row->payment_id);
        } catch (Throwable $e) {
            log_message('error', 'Saved shop checkout sweep is unavailable.');
        }

        $message = sprintf(
            '%d webhook(s) replayed, %d deposit(s) credited from a provider check, '
            .'%d closed as failed, %d expired, %d still open',
            $replayed['processed'], $credited, $closed, $expired, $unknown
        );

        return array(
            'processed' => $replayed['processed'] + $credited + $closed + $expired,
            'failed'    => $failed + $replayed['failed'],
            'credited'  => $credited,
            'closed'    => $closed,
            'expired'   => $expired,
            'pending'   => $unknown,
            'message'   => $message,
        );
    }

    /** A bounded integer setting, with the documented default when unset. */
    private function setting_int($key, $default, $min, $max) {
        try {
            if (!isset($this->ci->Setting_model)) return $default;
            $value = $this->ci->Setting_model->get($key, $default);
        } catch (Throwable $e) {
            return $default;
        }
        if (!is_numeric($value)) return $default;
        return (int)min($max, max($min, (int)$value));
    }

    /**
     * Ask the gateway what actually happened to one deposit.
     *
     * @return array{status:string, provider_tx_id:?string, detail:?string}
     *         status is SUCCESS | FAILED | PENDING | UNREACHABLE | NO_VERIFIER
     */
    private function verify_with_gateway($tx) {
        $none = array('status' => 'NO_VERIFIER', 'provider_tx_id' => null, 'detail' => null);

        $method = isset($tx->payment_method_id)
            ? $this->ci->db->where('id', (int)$tx->payment_method_id)->get('payment_methods')->row()
            : null;
        $code = strtolower((string)($method->code ?? ($tx->provider ?? '')));
        if ($code === '' || $code === 'manual') return $none;

        $gateway = $this->ci->paymentservice->adapter_for($method ?: (object)array('code' => $code));

        // A Fundsvera deposit can also be paid by card through a hosted card
        // gateway (see PaymentService::card_checkout). If a card checkout was
        // opened on this transaction, reconciliation must ask THAT gateway
        // rather than Fundsvera — Fundsvera never saw the card payment.
        $meta = json_decode((string)$tx->metadata, true);
        $card_ref = null;
        if (is_array($meta) && !empty($meta['card_checkout']['provider'])) {
            $card_code = strtolower((string)$meta['card_checkout']['provider']);
            if (in_array($card_code, PaymentService::CARD_GATEWAY_CODES, true)) {
                $card_method = $this->ci->db->where('code', $card_code)->get('payment_methods')->row();
                if ($card_method) $gateway = $this->ci->paymentservice->adapter_for($card_method);
                // Paystack/Flutterwave verify by our own reference; Stripe and
                // Razorpay verify by the session/link the provider returned.
                $card_checkout = is_array($meta['card_checkout'] ?? null) ? $meta['card_checkout'] : array();
                $provider_key = $card_checkout['session_id'] ?? $card_checkout['link_id'] ?? null;
                $card_ref = $provider_key !== null && $provider_key !== ''
                    ? (string)$provider_key : $tx->internal_reference;
            }
        }

        // PayPal is only addressable through the provider's own order id —
        // our internal reference 404s at their end, which would read as an
        // outage and hold a genuinely paid deposit open for ever. The order id
        // is stored on the checkout metadata at initiation;
        // PaymentService::settle_hosted_return() resolves it the same way for
        // the return capture.
        $paypal_order_id = null;
        if ($code === 'paypal' && is_array($meta) && !empty($meta['checkout']['order_id'])) {
            $paypal_order_id = (string)$meta['checkout']['order_id'];
        }

        // Only adapters that can ask the provider a question take part; the
        // rest fall through to the age-out rule below.
        if (!method_exists($gateway, 'verify')) return $none;
        if (method_exists($gateway, 'is_configured') && !$gateway->is_configured()) return $none;

        // The reference we gave the provider at initiation. Without one there
        // is nothing to look up.
        $reference = $card_ref ?: ($paypal_order_id ?: ($tx->provider_tx_id ?: $tx->internal_reference));
        if (!$reference) return $none;

        $res = $gateway->verify($reference);
        if (empty($res['ok'])) {
            // "The provider has no status endpoint" is not an outage: treating
            // it as unreachable would hold every deposit open for ever. Hand
            // it back as NO_VERIFIER so the age-out rule keeps working.
            if (!empty($res['unsupported'])) return $none;
            // "Could not reach" must never become "expired": treat every
            // provider-side error as unknown and try again next tick.
            return array('status' => 'UNREACHABLE', 'provider_tx_id' => null,
                         'detail' => $res['error'] ?? null);
        }

        $status = strtoupper((string)($res['status'] ?? 'PENDING'));
        $coverage = $this->payment_covers_deposit($tx, $res);
        if ($status === 'SUCCESS' && empty($coverage['ok'])) {
            // Paid, but short or in a different currency. Crediting the full
            // figure would hand out value that never arrived; staff resolve it
            // from the payment screen.
            $code = (string)($coverage['code'] ?? 'UNDERPAID');
            $this->ci->Payment_transaction_model->update_status($tx->id, array(
                'metadata' => $this->merge_metadata($tx, array('reconciliation' => array(
                    'underpaid'         => $code === 'UNDERPAID',
                    'currency_mismatch'=> $code === 'CURRENCY_MISMATCH',
                    'invalid_amount'    => $code === 'BAD_PROVIDER_AMOUNT',
                    'expected'          => (string)$tx->amount,
                    'expected_currency' => (string)($tx->currency ?? (function_exists('marvy_base_currency') ? marvy_base_currency() : 'NGN')),
                    'provider_amount'   => (string)($res['amount'] ?? ''),
                    'provider_currency' => (string)($res['currency'] ?? ''),
                    'checked_at'        => gmdate('Y-m-d H:i:s'),
                ))),
            ));
            log_message('error', 'payment_reconciliation: '.$tx->public_id.' refused — '
                .($coverage['message'] ?? 'provider amount/currency did not match').' left for staff');
            // Never expired: the provider says money arrived, but it needs a
            // human because the amount or currency does not match the deposit.
            return array('status' => $code, 'provider_tx_id' => $res['provider_tx_id'] ?? null,
                         'detail' => strtolower($code));
        }

        return array(
            'status'         => in_array($status, array('SUCCESS', 'FAILED'), true) ? $status : 'PENDING',
            'provider_tx_id' => $res['provider_tx_id'] ?? null,
            'detail'         => $res['status'] ?? null,
        );
    }

    /** Whether what the provider says arrived covers what we expected. */
    private function payment_covers_deposit($tx, array $res) {
        $metadata = isset($res['metadata']) && is_array($res['metadata']) ? $res['metadata'] : array();
        if (!empty($metadata['provider_amount_validated'])) {
            return array('ok' => true);
        }

        $expected_currency = strtoupper(trim((string)($tx->currency ?? (function_exists('marvy_base_currency') ? marvy_base_currency() : 'NGN'))));
        $reported_currency = isset($res['currency']) ? strtoupper(trim((string)$res['currency'])) : '';
        if ($reported_currency !== '' && $expected_currency !== '' && $reported_currency !== $expected_currency) {
            return array('ok' => false, 'code' => 'CURRENCY_MISMATCH',
                         'message' => 'provider reported '.$reported_currency.' for a '.$expected_currency.' deposit');
        }

        if (!isset($res['amount']) || $res['amount'] === null || $res['amount'] === '') {
            // The gateway did not report an amount; the deposit row is the
            // only figure we have and the webhook path trusts it too.
            return array('ok' => true);
        }
        if (!is_numeric($res['amount'])) {
            return array('ok' => false, 'code' => 'BAD_PROVIDER_AMOUNT',
                         'message' => 'provider reported an invalid payment amount');
        }
        if (bccomp((string)$res['amount'], (string)$tx->amount, 8) < 0) {
            return array('ok' => false, 'code' => 'UNDERPAID',
                         'message' => 'provider reports '.($res['amount'] ?? '?').' against '.$tx->amount);
        }
        return array('ok' => true);
    }

    /** Backwards-compatible boolean for older source-level tests and comments. */
    private function amount_covers_deposit($tx, array $res) {
        $coverage = $this->payment_covers_deposit($tx, $res);
        return !empty($coverage['ok']);
    }

    /** Merge a key into a transaction's metadata JSON without losing the rest. */
    private function merge_metadata($tx, array $extra) {
        $meta = json_decode((string)$tx->metadata, true);
        $meta = is_array($meta) ? $meta : array();
        return json_encode(array_merge($meta, $extra), JSON_UNESCAPED_SLASHES);
    }

    /**
     * Re-run callbacks that were stored but never finished processing.
     *
     * record_webhook() leaves a row unprocessed when the credit itself failed
     * (a ledger rollback, a database blip). The gateway usually retries, but
     * not every gateway does and not forever — so the panel retries too. Only
     * signature-verified rows are replayed: an unverified event is evidence of
     * a misconfiguration, not a payment.
     */
    private function replay_unprocessed_webhooks($limit = 100) {
        $rows = $this->ci->db
            ->where('processed', 0)
            ->where('signature_valid', 1)
            ->order_by('created_at', 'ASC')
            ->limit($limit)
            ->get('payment_webhooks')->result();

        $done = 0; $failed = 0;
        foreach ($rows as $row) {
            try {
                // Not record_webhook(): the signature headers are long gone, so
                // re-verifying would close a verified event as forged.
                $res = $this->ci->paymentservice->reprocess_stored_webhook($row);
                if (!empty($res['ok'])) $done++; else $failed++;
            } catch (Throwable $e) {
                $failed++;
                log_message('error', 'payment_reconciliation replay '.$row->id.': '.$e->getMessage());
            }
        }
        return array('processed' => $done, 'failed' => $failed);
    }

    /* ============================= housekeeping ============================ */

    /**
     * Prune high-volume logs that would otherwise grow without bound.
     *
     * Retention is deliberately conservative and audit_logs are never touched —
     * those are the compliance trail and must survive.
     */
    public function analytics() {
        $windows = array(
            array('api_usage_logs',       'created_at', 30),
            array('provider_health_logs', 'created_at', 30),
            array('provider_sync_logs',   'created_at', 90),
            array('job_runs',             'started_at', 90),
        );

        $deleted = 0; $failed = 0; $detail = array();
        foreach ($windows as $w) {
            list($table, $column, $days) = $w;
            try {
                $this->ci->db
                    ->where($column.' <', gmdate('Y-m-d H:i:s', time() - ($days * 86400)))
                    ->limit(5000)
                    ->delete($table);
                $n = (int)$this->ci->db->affected_rows();
                $deleted += $n;
                if ($n) $detail[] = "{$table}:{$n}";
            } catch (Exception $e) {
                $failed++;
                log_message('error', "analytics prune {$table}: ".$e->getMessage());
            }
        }
        return array(
            'processed' => $deleted,
            'failed'    => $failed,
            'message'   => $deleted ? "pruned ".implode(', ', $detail) : 'nothing to prune',
        );
    }

    /* ========================= security PIN rotation ======================= */

    /**
     * Automatically rotate any transaction PIN older than the configured
     * window (24 hours by default; Admin → Settings → pin_rotation_hours).
     *
     * Applies uniformly to every account that has a PIN set, including ones
     * created long before this worker existed — pin_set_at has been populated
     * since migration 020, so a pre-existing PIN is simply overdue on the
     * first sweep after this job is deployed rather than being grandfathered
     * in. Each user is issued a brand-new random PIN (PinService::rotate()),
     * notified in-app and by email, and the change is audited. Disabling
     * `pin_auto_rotation_enabled` turns the sweep into a no-op without
     * touching any PIN already set.
     */
    public function pin_rotation($limit = 200) {
        $this->need(array(), array('PinService'));

        if (!$this->ci->pinservice->rotation_enabled()) {
            return array('processed'=>0, 'failed'=>0, 'message'=>'automatic PIN rotation is disabled');
        }

        $due = $this->ci->pinservice->due_for_rotation($limit);
        if (!$due) return array('processed'=>0, 'failed'=>0, 'message'=>'no PINs due for rotation');

        $processed = 0; $failed = 0;
        foreach ($due as $user) {
            try {
                $res = $this->ci->pinservice->rotate($user);
                if (!empty($res['ok'])) {
                    $processed++;
                } else {
                    $failed++;
                    log_message('error', "pin_rotation user {$user->id}: ".($res['error'] ?? 'unknown'));
                }
            } catch (Exception $e) {
                $failed++;
                log_message('error', "pin_rotation user {$user->id} threw: ".$e->getMessage());
            }
        }
        return array(
            'processed' => $processed,
            'failed'    => $failed,
            'message'   => "{$processed} PIN(s) rotated, {$failed} failed",
        );
    }

    /* ===================== unverified account purge ======================== */

    /**
     * Delete sign-ups that never confirmed their address within the grace
     * period (5 days by default; Admin → Settings → unverified_account_purge_*).
     *
     * Off by default. Deletion is irreversible, so switching it on is an
     * operator decision rather than something a deploy does silently. The
     * safety rules that decide which unverified accounts are safe to remove
     * live in UnverifiedAccountService — see the docblock there for why
     * "unverified" alone is not enough.
     */
    public function unverified_purge($limit = 200) {
        $this->need(array(), array('UnverifiedAccountService'));
        return $this->ci->unverifiedaccountservice->purge($limit);
    }

    /* ============================ refill status ============================ */

    /**
     * Provider vocabulary for a refill, mapped onto our own statuses.
     *
     * A refill is NOT an order and does not speak the order vocabulary, which
     * is what the previous version used. Panels answer "Rejected", "Refused",
     * "Not found" or "Error" for a refill the guarantee does not cover — none
     * of which existed in the order map, so the poller mapped them to null,
     * skipped the row **without even updating last_checked_at**, and picked
     * the very same rows again on the next run (they sort oldest-checked
     * first). One refused refill could therefore starve every other refill in
     * the queue, for ever.
     */
    private static $refill_status_map = array(
        'completed'   => 'COMPLETED',
        'complete'    => 'COMPLETED',
        'success'     => 'COMPLETED',
        'successful'  => 'COMPLETED',
        'done'        => 'COMPLETED',
        'finished'    => 'COMPLETED',
        'in progress' => 'IN_PROGRESS',
        'inprogress'  => 'IN_PROGRESS',
        'in_progress' => 'IN_PROGRESS',
        'processing'  => 'IN_PROGRESS',
        'partial'     => 'IN_PROGRESS',
        'running'     => 'IN_PROGRESS',
        'pending'     => 'PENDING',
        'awaiting'    => 'PENDING',
        'queued'      => 'PENDING',
        'waiting'     => 'PENDING',
        'new'         => 'PENDING',
        'rejected'    => 'FAILED',
        'refused'     => 'FAILED',
        'declined'    => 'FAILED',
        'error'       => 'FAILED',
        'failed'      => 'FAILED',
        'fail'        => 'FAILED',
        'canceled'    => 'FAILED',
        'cancelled'   => 'FAILED',
        'expired'     => 'FAILED',
        'not found'   => 'FAILED',
    );

    /**
     * Drive every in-flight refill one step closer to a terminal state.
     *
     * Three jobs, in the order a refill meets them:
     *
     *  1. **Send** the refills that never reached a provider. Nothing did this
     *     before, so a refill lost to a timeout stayed PENDING for ever while
     *     the customer had been told it was requested.
     *  2. **Poll** the refills the provider accepted, and settle them.
     *  3. **Close** the ones the provider has stopped answering about, so the
     *     customer gets a resolution instead of an item that ages silently in
     *     a staff queue.
     */
    public function refill_status($limit = 100) {
        $this->need(array('Refill_model', 'Provider_model', 'Refill_status_history_model', 'Order_model'),
                    array('ProviderSyncService', 'RefillService'));

        $submitted = $this->submit_pending_refills(max(1, (int)floor($limit / 2)));
        $polled    = $this->poll_refills($limit);
        $closed    = $this->close_stale_refills();

        $processed = $submitted['sent'] + $polled['processed'] + $closed;
        $failed    = $submitted['failed'] + $polled['failed'];

        return array(
            'processed' => $processed,
            'failed'    => $failed,
            'sent'      => $submitted['sent'],
            'closed'    => $closed,
            'message'   => "{$submitted['sent']} sent, {$polled['processed']} updated, "
                          ."{$closed} closed as unanswered, {$failed} failed",
        );
    }

    /** Re-send refills the provider never acknowledged. */
    private function submit_pending_refills($limit) {
        $sent = 0; $failed = 0;
        foreach ($this->ci->Refill_model->pending_submission($limit) as $refill) {
            try {
                $status = $this->ci->refillservice->retry($refill);
                if ($status === 'PROCESSING') $sent++;
                elseif ($status === 'FAILED') $failed++;
            } catch (Exception $e) {
                $failed++;
                log_message('error', "refill submit {$refill->id}: ".$e->getMessage());
            }
        }
        return array('sent' => $sent, 'failed' => $failed);
    }

    /** Ask each provider what became of the refills it accepted. */
    private function poll_refills($limit) {
        $refills = $this->ci->Refill_model->pending_provider_sync($limit);
        if (!$refills) return array('processed' => 0, 'failed' => 0);

        $processed = 0; $failed = 0;
        foreach ($refills as $refill) {
            try {
                $provider = $refill->provider_id ? $this->ci->Provider_model->find_by_id($refill->provider_id) : null;
                if (!$provider) {
                    // Nothing to ask. Still record the look, or this row is
                    // re-selected first on every single run.
                    $this->ci->refillservice->touch($refill);
                    $failed++;
                    continue;
                }

                $res = $this->ci->providersyncservice->adapter($provider)
                    ->getRefillStatus($refill->provider_refill_id);

                if (empty($res['ok'])) {
                    $this->ci->refillservice->touch($refill, array('error' => $res['error'] ?? 'Provider unreachable'));
                    $failed++;
                    continue;
                }

                $raw = strtolower(trim((string)($res['data']['status'] ?? '')));
                $new = $raw === '' ? null : (self::$refill_status_map[$raw] ?? null);
                if ($new === null) {
                    // An unknown word is a provider we do not understand, not a
                    // reason to re-ask the same row for eternity.
                    log_message('error', "refill_status: unknown provider status '{$raw}' for refill {$refill->id}");
                    $this->ci->refillservice->touch($refill);
                    $failed++;
                    continue;
                }
                if ($new === $refill->status) { $this->ci->refillservice->touch($refill); continue; }

                $this->ci->refillservice->apply($refill, $new, 'PROVIDER',
                    $new === 'FAILED' ? array('error' => 'The provider reported the refill as '.$raw.'.') : array());
                $processed++;
            } catch (Exception $e) {
                $failed++;
                log_message('error', "refill_status {$refill->id}: ".$e->getMessage());
            }
        }
        return array('processed' => $processed, 'failed' => $failed);
    }

    /**
     * Close refills the provider has never settled.
     *
     * `refill_abandon_hours` (default a week) is the point at which "still
     * waiting" stops being true. Leaving the row open is not neutral: the
     * customer sees a refill in progress that will never arrive, and staff see
     * a queue whose oldest entries can never be cleared.
     */
    private function close_stale_refills() {
        $hours  = $this->setting_int('refill_abandon_hours', 168, 1, 8760);
        $cutoff = gmdate('Y-m-d H:i:s', time() - ($hours * 3600));

        $stale = $this->ci->db->from('refills')
            ->where_in('status', array('PENDING', 'PROCESSING', 'IN_PROGRESS'))
            ->where('requested_at <', $cutoff)
            ->limit(100)->get()->result();

        $closed = 0;
        foreach ($stale as $refill) {
            try {
                $this->ci->refillservice->apply($refill, 'FAILED', 'SYSTEM', array(
                    'error' => 'The provider never settled this refill within '.$hours.' hours.',
                ));
                $closed++;
            } catch (Exception $e) {
                log_message('error', "refill close {$refill->id}: ".$e->getMessage());
            }
        }
        return $closed;
    }
}
