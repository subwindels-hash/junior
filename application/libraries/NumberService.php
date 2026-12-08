<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * NumberService — virtual numbers and OTP (§10, §11; rebuild-spec phase D).
 *
 * Thin, in the same way VtuService is thin: money, refunds, status history and
 * idempotency belong to TransactionEngine, and this class only owns what is
 * specific to renting a phone number.
 *
 * What is specific is the **reservation lifecycle**, which the audit flagged as
 * the thing the order engine does not model. A purchase here does not finish
 * when the vendor accepts it — it finishes when a code arrives, or when the
 * deadline passes without one. That maps onto the engine as:
 *
 *   reserve()  → execute(), whose dispatch returns status PROCESSING.
 *                The customer is charged and holds a live number.
 *   poll()     → an SMS arrives → transition(SUCCESSFUL). The money is earned
 *                the moment the customer has a usable code.
 *   expire()   → the deadline passed with no code → transition(FAILED), which
 *                refunds in full inside the engine. The customer paid for a
 *                code they never got.
 *   cancel()   → the customer gives up before any code → same refund path.
 *   release()  → after a code, the customer is done → finish() at the vendor,
 *                no money moves.
 *
 * Two rules that are easy to get wrong and expensive when they are:
 *
 *   - **A number that received a code is not refundable here.** Once the code
 *     is delivered the service was rendered, and cancel() must refuse rather
 *     than hand back money for something the customer used. An admin can still
 *     refund it as goodwill through the engine; that is a deliberate decision,
 *     not an automatic one.
 *   - **The vendor owns the deadline.** expires_at is whatever the vendor
 *     returned. Where a vendor gives none, the product's ttl_minutes is used
 *     as a documented fallback, never a silent one.
 */
class NumberService {

    /** Reservation states in which the vendor still holds the number. */
    private static $live_states = array('RESERVED', 'RECEIVED');

    /** Fallback hold time when neither vendor nor product says otherwise. */
    const DEFAULT_TTL_MINUTES = 15;

    private $ci;

    public function __construct() {
        $this->ci =& get_instance();
        $this->ci->load->model(array(
            'Number_country_model', 'Number_service_model', 'Number_product_model',
            'Virtual_number_model', 'Otp_message_model', 'Number_activation_claim_model',
            'Service_transaction_model', 'Provider_transaction_model', 'Provider_model',
        ));
        $this->ci->load->library(array('TransactionEngine', 'Provider_manager'));
    }

    /**
     * Rent a number.
     *
     * @param array $input country (code or id), service (code or id),
     *                     idempotency_key?, source?
     * @return array{ok:bool,transaction?:object,number?:object,error?:string,code?:string}
     */
    public function reserve($user, array $input) {
        $country = $this->resolve_country($input);
        if (!$country) return $this->err('Unknown country', 'NO_COUNTRY');

        $service = $this->resolve_service($input);
        if (!$service) return $this->err('Unknown service', 'NO_SERVICE');

        $product = $this->ci->Number_product_model->find_for_pair($country->id, $service->id);
        if (!$product) return $this->err('That number is unavailable right now', 'NO_PRODUCT');
        if ($product->price === null) return $this->err('That number has no price', 'NO_PRICE');
        // Vendor stock is advisory — it is a snapshot from the last sync — but
        // a known-zero is worth refusing before charging anyone.
        if ($product->stock !== null && (int)$product->stock <= 0) {
            return $this->err('That number is out of stock', 'NO_STOCK');
        }

        $provider = $this->provider_for($product);
        if (!$provider) return $this->err('No provider configured for numbers', 'NO_PROVIDER');

        $manager      = $this->ci->provider_manager;
        $number_model = $this->ci->Virtual_number_model;
        $provider_log = $this->ci->Provider_transaction_model;
        $ttl          = $this->ttl_minutes($product);

        $payload = array(
            'country'   => $country->code,
            'service'   => $service->code,
            'product'   => $product->provider_product ?: strtolower($service->code),
            'operator'  => $product->provider_operator ?: 'any',
            'ttl_minutes' => $ttl,
        );
        $is_hero = strtoupper((string)$provider->api_type) === 'HEROSMS';
        $hero_adapter = null;
        $metadata = array('country' => $country->code, 'service' => $service->code);
        if ($is_hero) {
            // Snapshot the actual credential before charging or dispatching.
            // This also prevents an account switched via environment variables
            // from being used to cancel a different account's activation.
            try {
                $hero_adapter = $manager->adapter($provider, Provider_manager::FAMILY_NUMBER);
                $fingerprint = $hero_adapter->credential_fingerprint();
            } catch (Throwable $e) {
                return $this->err('The number provider is not configured; contact support', 'NO_PROVIDER');
            }
            if (!$fingerprint) return $this->err('The number provider is not configured; contact support', 'NO_PROVIDER');
            $metadata['provider_api_type'] = 'HEROSMS';
            $metadata['provider_credential_fingerprint'] = $fingerprint;
            $metadata['herosms_currency'] = $hero_adapter->account_currency();
            if (isset($product->provider_country) && $product->provider_country !== '') {
                $payload['provider_country'] = $product->provider_country;
            }
            $mapping = $hero_adapter->purchase_mapping($payload);
            if (!$mapping) return $this->err('This country or service has no HeroSMS mapping.', 'BAD_MAPPING');
            // Catalogue mappings can change after dispatch. Recovery must
            // compare against what this purchase actually requested.
            $metadata['herosms_country'] = $mapping['country'];
            $metadata['herosms_service'] = $mapping['service'];
            // A stable, non-personal identifier lets HeroSMS distinguish the
            // reseller's customers; it is not the referral-code parameter.
            $uid = is_object($user) ? ($user->public_id ?? ('u'.(int)$user->id)) : ('u'.(int)$user);
            $payload['reseller_user_id'] = (string)$uid;
        }

        $result = $this->ci->transactionengine->execute($user, array(
            'service_domain'  => 'NUMBER',
            'service_type'    => 'RENTAL',
            'service_id'      => $product->id,
            'provider_id'     => $provider->id,
            'amount'          => $this->money($product->price),
            'provider_cost'   => $product->provider_cost !== null
                                    ? $this->money($product->provider_cost) : null,
            'idempotency_key' => $input['idempotency_key'] ?? null,
            'source'          => $input['source'] ?? 'WEB',
            'coupon_code'     => $input['coupon_code'] ?? null,
            'metadata'        => $metadata,

            // Written before the vendor is called, so a rejected reservation
            // still shows what was attempted. msisdn is NOT NULL, so a
            // placeholder stands in until the vendor names the number.
            'detail' => function ($tx_id) use ($country, $service, $product, $number_model) {
                $id = $number_model->create(array(
                    'service_transaction_id' => $tx_id,
                    'country_id'  => $country->id,
                    'service_id'  => $service->id,
                    'product_id'  => $product->id,
                    'msisdn'      => '',
                    'status'      => 'RESERVED',
                    'reserved_at' => gmdate('Y-m-d H:i:s'),
                    'created_at'  => gmdate('Y-m-d H:i:s'),
                ));
                if (!$id) throw new RuntimeException('Could not create the number reservation');
            },

            'dispatch' => function ($tx) use ($manager, $provider, $payload, $ttl, $is_hero, $hero_adapter,
                                              $number_model, $provider_log) {
                $payload['reference'] = $tx->public_id;
                if ($is_hero) {
                    // Coupon discounts are applied by the engine before dispatch.
                    // Cap the upstream spend by what was actually charged.
                    $payload['max_price'] = (string)$tx->amount;
                }
                $started = microtime(true);
                $adapter = $is_hero ? $hero_adapter : $manager->adapter($provider, Provider_manager::FAMILY_NUMBER);
                if ($is_hero && !$this->mark_hero_dispatch($tx->id)) {
                    throw new RuntimeException('Could not record the number dispatch');
                }
                try {
                    $res = $adapter->reserve($payload);
                } catch (Throwable $e) {
                    if (!$is_hero) throw $e;
                    // Once dispatch starts, even a lost response may mean a
                    // number was bought. Never retry or automatically refund.
                    $res = array('ok' => false, 'uncertain' => true,
                        'error' => 'HeroSMS purchase requires reconciliation.');
                }
                if ($is_hero && !is_array($res)) {
                    $res = array('ok' => false, 'uncertain' => true,
                        'error' => 'HeroSMS purchase requires reconciliation.');
                }
                $latency = (int)round((microtime(true) - $started) * 1000);

                try {
                    $provider_log->record(array(
                        'provider_id'            => $provider->id,
                        'service_transaction_id' => $tx->id,
                        'action'                 => 'PURCHASE',
                        'provider_reference'     => $res['reference'] ?? null,
                        'status'                 => !empty($res['uncertain']) ? 'PENDING' : (!empty($res['ok']) ? 'SUCCESS' : 'FAILED'),
                        'cost'                   => $res['cost'] ?? null,
                        'latency_ms'             => $latency,
                        'error'                  => $res['error'] ?? null,
                    ));
                } catch (Throwable $e) {
                    if (!$is_hero) throw $e;
                    log_message('error', 'Could not record HeroSMS purchase outcome');
                }

                if ($is_hero && !empty($res['uncertain'])) return $res;
                if (empty($res['ok'])) {
                    if ($is_hero) {
                        try { $cleared = $number_model->update_for_transaction($tx->id, array('extra' => null)); }
                        catch (Throwable $e) { $cleared = false; }
                        if (!$cleared) return array('ok' => false, 'uncertain' => true);
                    }
                    return $res;
                }

                $fields = array(
                    'msisdn'            => (string)($res['msisdn'] ?? ''),
                    'operator'          => $res['operator'] ?? null,
                    'provider_order_id' => $res['reference'] ?? null,
                    'status'            => 'RESERVED',
                    'expires_at'        => $this->deadline($res, $ttl),
                );
                if ($is_hero) {
                    // If the purchase response already contains an SMS, keep
                    // refunds blocked until settlement has actually committed.
                    $fields['extra'] = $this->has_usable_messages($res)
                        ? json_encode(array('inbox_unconfirmed' => true)) : null;
                }
                try {
                    // Serialize attaching the activation against a staff
                    // refund. Never expose a late response on a transaction
                    // that was already closed while the vendor was answering.
                    $saved = $is_hero
                        ? $this->attach_purchased_number($tx->id, $fields, $res)
                        : $number_model->update_for_transaction($tx->id, $fields);
                } catch (Throwable $e) {
                    if (!$is_hero) throw $e;
                    $saved = false;
                }
                if ($is_hero && !$saved) {
                    return array('ok' => false, 'uncertain' => true,
                        'reference' => $res['reference'] ?? null, 'cost' => $res['cost'] ?? null);
                }
                // Claim delivery under the transaction lock before exposing a
                // code. A concurrent cancellation can then never refund a code
                // already shown to the customer.
                if ($this->has_usable_messages($res)) {
                    $settled = $this->ci->transactionengine->transition($tx->id, 'SUCCESSFUL', 'PROVIDER');
                    if (empty($settled['ok'])) {
                        // The known activation stays available for the worker
                        // to check; do not expose a code whose sale did not settle.
                        $res['status'] = 'PROCESSING';
                        return $res;
                    }
                }
                // Settlement is durable first. Serialize the actual message
                // inserts under the same transaction-row lock used by refunds
                // and other pollers. On storage failure the paid reservation
                // stays open for a retry or explicit staff reconciliation.
                if ($this->has_usable_messages($res)) {
                    $stored = $this->store_delivered_messages($tx->id, $res);
                    if (empty($stored['ok'])) log_message('error', 'Could not store a purchase message; polling will retry');
                }
                $res['status'] = 'PROCESSING';
                return $res;
            },
        ));

        if (empty($result['ok'])) return $result;

        $result['number'] = $this->ci->Virtual_number_model->for_transaction($result['transaction']->id);
        $number = $result['number'];
        $extra = $number ? json_decode((string)($number->extra ?? ''), true) : null;
        $result['uncertain'] = !empty($result['uncertain'])
            || (is_array($extra) && !empty($extra['reconciliation_required']));
        return $result;
    }

    /**
     * Attach an explicitly staff-verified HeroSMS activation to an uncertain
     * purchase. Only a positive upstream match is actionable; a missing or
     * incomplete list can never justify an automatic refund. Callers must
     * enforce numbers.manage and POST/CSRF before invoking this method.
     */
    public function reconcile_herosms($tx_id, $reference, array $audit) {
        $reason = trim((string)($audit['reason'] ?? ''));
        if (empty($audit['actor_id']) || empty($audit['verified']) || $reason === '') {
            return $this->err('Record who verified the activation and why it belongs to this purchase.', 'REVIEW_REQUIRED');
        }
        if (!is_scalar($reference) || !preg_match('/^[0-9]{1,64}$/D', (string)$reference)) {
            return $this->err('Enter the numeric HeroSMS activation ID.', 'BAD_REFERENCE');
        }
        $tx = $this->ci->Service_transaction_model->find_by_id($tx_id);
        $number = $tx ? $this->ci->Virtual_number_model->for_transaction($tx->id) : null;
        $meta = $tx ? (json_decode((string)($tx->metadata ?? ''), true) ?: array()) : array();
        $extra = $number ? json_decode((string)($number->extra ?? ''), true) : null;
        if (!$tx || $tx->service_domain !== 'NUMBER' || $tx->status !== 'PROCESSING' || !$number
            || $number->status !== 'RESERVED' || !empty($number->provider_order_id)
            || !is_array($extra) || empty($extra['reconciliation_required'])
            || ($meta['provider_api_type'] ?? '') !== 'HEROSMS'
            || !isset($meta['herosms_country'], $meta['herosms_service'], $meta['provider_credential_fingerprint'])) {
            return $this->err('This purchase is not eligible for automatic attachment; review it with the vendor.', 'NOT_ELIGIBLE');
        }
        $provider = $tx->provider_id ? $this->ci->Provider_model->find_by_id($tx->provider_id) : null;
        if (!$provider || strtoupper((string)$provider->api_type) !== 'HEROSMS') {
            return $this->err('The original HeroSMS provider is unavailable; contact support.', 'RECONCILIATION_REQUIRED');
        }
        try {
            $adapter = $this->ci->provider_manager->adapter($provider, Provider_manager::FAMILY_NUMBER);
            $fingerprint = $adapter->credential_fingerprint();
            if (!$fingerprint || !hash_equals((string)$meta['provider_credential_fingerprint'], $fingerprint)) {
                return $this->err('Restore the original HeroSMS credential before reconciliation.', 'RECONCILIATION_REQUIRED');
            }
            $found = $adapter->lookup_active_activation((string)$reference, array(
                'country' => $meta['herosms_country'], 'service' => $meta['herosms_service']), $tx->created_at);
        } catch (Throwable $e) {
            return $this->err('Could not verify the activation with HeroSMS.', 'PROVIDER_ERROR');
        }
        if (empty($found['ok'])) return $found;
        if (!empty($tx->provider_reference) && (string)$tx->provider_reference !== (string)$found['reference']) {
            return $this->err('The activation differs from the recorded vendor reference.', 'ACTIVATION_MISMATCH');
        }

        $this->ci->load->model('Audit_log_model');
        if (!$this->ci->db->trans_begin()) return $this->err('Could not attach the activation.', 'DB_ERROR');
        try {
            // The lookup above does not hold a database lock. Re-read every
            // decisive field under the same lock used for refunds and delivery.
            $locked = $this->ci->Service_transaction_model->find_for_update($tx_id);
            $number = $this->ci->Virtual_number_model->for_transaction($tx_id);
            $locked_meta = $locked ? (json_decode((string)($locked->metadata ?? ''), true) ?: array()) : array();
            $locked_extra = $number ? json_decode((string)($number->extra ?? ''), true) : null;
            $current_provider = $locked && $locked->provider_id
                ? $this->ci->Provider_model->find_by_id($locked->provider_id) : null;
            if (!$locked || $locked->status !== 'PROCESSING' || (int)$locked->provider_id !== (int)$provider->id
                || !$number || $number->status !== 'RESERVED' || !empty($number->provider_order_id)
                || !is_array($locked_extra) || empty($locked_extra['reconciliation_required'])
                || $locked_meta !== $meta || !$current_provider
                || strtoupper((string)$current_provider->api_type) !== 'HEROSMS'
                || (!empty($locked->provider_reference) && (string)$locked->provider_reference !== (string)$found['reference'])
                || strtotime($found['expires_at'].' UTC') <= time()) {
                $this->ci->db->trans_rollback();
                return $this->err('The purchase changed while it was being checked; review it again.', 'CONFLICT');
            }
            $current = $this->ci->provider_manager->adapter($current_provider, Provider_manager::FAMILY_NUMBER);
            $current_fingerprint = $current->credential_fingerprint();
            if (!$current_fingerprint || !hash_equals((string)$meta['provider_credential_fingerprint'], $current_fingerprint)
                || !$this->claim_hero_activation($found['reference'], $tx_id)) {
                $this->ci->db->trans_rollback();
                return $this->err('The account changed or this activation is already assigned.', 'CONFLICT');
            }
            $fields = array('msisdn' => $found['msisdn'], 'operator' => $found['operator'],
                'provider_order_id' => $found['reference'], 'status' => 'RESERVED',
                'expires_at' => $found['expires_at'], 'extra' => null);
            $tx_fields = array('provider_reference' => $found['reference']);
            if ($found['cost'] !== null) $tx_fields['provider_cost'] = $this->money($found['cost']);
            if (!$this->ci->Virtual_number_model->update_for_transaction($tx_id, $fields)
                || !$this->ci->Service_transaction_model->update_fields($tx_id, $tx_fields)) {
                throw new RuntimeException('Could not save the recovered activation.');
            }
            $new_messages = 0;
            if ($this->has_usable_messages($found)) {
                // Nested CI transactions keep the status and SMS invisible
                // until this entire attachment, claim and audit commits.
                $settled = $this->ci->transactionengine->transition($tx_id, 'SUCCESSFUL', 'ADMIN', 'Activation recovered by staff');
                if (empty($settled['ok'])) throw new RuntimeException('Could not settle the recovered activation.');
                $number = $this->ci->Virtual_number_model->for_transaction($tx_id);
                $new_messages = $this->ingest($number, $found, $this->ci->Otp_message_model, $this->ci->Virtual_number_model);
                $number = $this->ci->Virtual_number_model->for_transaction($tx_id);
                if (!$number || (int)$number->sms_count < 1
                    || !$this->ci->Virtual_number_model->update_fields($number->id, array('status' => 'RECEIVED'))) {
                    throw new RuntimeException('Could not save the recovered message.');
                }
            }
            if (!$this->ci->Audit_log_model->record((int)$audit['actor_id'], 'numbers.herosms_attached',
                'service_transactions', (string)$tx_id, array('status' => 'PROCESSING', 'activation' => null),
                array('activation' => $found['reference'], 'reason' => mb_substr($reason, 0, 255),
                      'staff_verified' => true, 'messages_found' => count($found['messages'])),
                $audit['ip'] ?? null, $audit['user_agent'] ?? null, $audit['request_id'] ?? null)
                || $this->ci->db->trans_status() === false || !$this->ci->db->trans_commit()) {
                throw new RuntimeException('Could not audit the recovered activation.');
            }
            return array('ok' => true, 'new_messages' => $new_messages,
                'number' => $this->ci->Virtual_number_model->for_transaction($tx_id));
        } catch (Throwable $e) {
            $this->ci->db->trans_rollback();
            log_message('error', 'Could not reconcile HeroSMS activation');
            return $this->err('Could not attach the activation; the purchase remains under review.', 'DB_ERROR');
        }
    }

    /**
     * Ask the vendor whether a code has arrived, and settle if it has.
     *
     * Shared by the cron worker, the customer's "check now" button and the
     * admin queue, so all three apply exactly the same rules.
     *
     * @param object $number virtual_numbers row
     * @param string $source SYSTEM|CRON|CUSTOMER|ADMIN, for the status history
     */
    public function poll($number, $source = 'CRON') {
        $tx = $this->ci->Service_transaction_model->find_by_id($number->service_transaction_id);
        if (!$tx) return $this->err('Transaction not found', 'NOT_FOUND');
        if (in_array($tx->status, array('FAILED', 'CANCELLED', 'REFUNDED'), true)
            || !in_array($number->status, self::$live_states, true)) {
            return $this->err('This reservation is already closed', 'NOT_LIVE');
        }
        if (!$number->provider_order_id) {
            return $this->err('That reservation has no vendor reference; contact support', 'NO_REFERENCE');
        }

        // Mark a HeroSMS check before going over the network. Refunds acquire
        // the same lifecycle lock and must wait for this observation to be
        // resolved. A crash or an unusable inbox leaves a durable review flag.
        $check = array('ok' => true, 'token' => null);
        if ($this->is_hero_transaction($tx)) {
            $check = $this->begin_hero_inbox_check($tx->id);
            if (empty($check['ok'])) return $check;
        }
        try {
            $call = $this->vendor_call($tx, $number, 'status', 'STATUS');
        } catch (Throwable $e) {
            // Leave the marker in place: even logging the response failed.
            log_message('error', 'Could not complete the HeroSMS inbox check');
            return $this->err('Could not check this reservation; contact support', 'PROVIDER_ERROR');
        }
        if (empty($call['ok'])) {
            $review = in_array($call['code'] ?? '', array('BAD_RESPONSE', 'TOO_MANY_MESSAGES'), true);
            if (!empty($check['token']) && !$this->end_hero_inbox_check($tx->id, $check['token'], $review)) {
                return $this->err('Could not save the inbox check; contact support', 'DB_ERROR');
            }
            return $call;
        }
        $res = $call['response'];

        // Settle under the transaction lock before writing or revealing a new
        // code, so a simultaneous refund cannot win after delivery.
        $tx = $this->ci->Service_transaction_model->find_by_id($tx->id);
        if (!$tx || in_array($tx->status, array('FAILED', 'CANCELLED', 'REFUNDED'), true)) {
            return $this->err('This reservation is already closed', 'NOT_LIVE');
        }
        if ($this->has_usable_messages($res)) {
            if ($tx->status === 'PROCESSING') {
                $settled = $this->ci->transactionengine->transition($tx->id, 'SUCCESSFUL', 'PROVIDER');
                if (empty($settled['ok'])) return $this->err('Could not settle this reservation; contact support', 'SETTLEMENT_FAILED');
            } elseif ($tx->status !== 'SUCCESSFUL') {
                return $this->err('Could not settle this reservation; contact support', 'SETTLEMENT_FAILED');
            }
            $stored = $this->store_delivered_messages($tx->id, $res);
            if (empty($stored['ok'])) return $stored;
            return array('ok' => true, 'state' => 'RECEIVED', 'new_messages' => $stored['new_messages'],
                         'incomplete' => !empty($res['incomplete']), 'number' => $stored['number']);
        }
        if (!empty($check['token']) && !$this->end_hero_inbox_check($tx->id, $check['token'], false)) {
            return $this->err('Could not finish the inbox check; contact support', 'DB_ERROR');
        }
        $number = $this->ci->Virtual_number_model->find_by_id($number->id);
        $extra = $number ? json_decode((string)($number->extra ?? ''), true) : null;
        if ($tx->status !== 'SUCCESSFUL' && is_array($extra) && !empty($extra['inbox_unconfirmed'])) {
            return $this->err('The vendor inbox needs support review before this reservation can be refunded.', 'RECONCILIATION_REQUIRED');
        }
        $vendor_state = strtoupper((string)($res['state'] ?? ''));
        if ($number && $tx->status === 'SUCCESSFUL' && (int)$number->sms_count > 0
            && $this->is_hero_transaction($tx)
            && in_array($vendor_state, array('EXPIRED', 'CANCELLED', 'BANNED'), true)) {
            // The vendor has positively confirmed the hold ended. A delivered
            // sale stays paid; closing the local reservation permits a later
            // credential rotation and stops polling a dead activation.
            if (!$this->mark_finished($tx->id)) return $this->err('Could not close the reservation; contact support', 'DB_ERROR');
            return array('ok' => true, 'state' => 'COMPLETED', 'new_messages' => 0,
                         'number' => $this->ci->Virtual_number_model->find_by_id($number->id));
        }

        // Recover a previously stored message whose summary or settlement was
        // interrupted, without treating an empty vendor message as a code.
        if ($number && (int)$number->sms_count > 0) {
            if ($tx->status === 'PROCESSING') {
                $settled = $this->ci->transactionengine->transition($tx->id, 'SUCCESSFUL', 'PROVIDER');
                if (empty($settled['ok'])) return $this->err('Could not settle this reservation; contact support', 'SETTLEMENT_FAILED');
            }
            $stored = $this->store_delivered_messages($tx->id, $res);
            if (empty($stored['ok'])) return $stored;
            return array('ok' => true, 'state' => 'RECEIVED', 'new_messages' => 0,
                         'number' => $stored['number']);
        }

        // No code. If the vendor says it is over, it is over — even before our
        // own clock agrees, because the vendor holds the number, not us.
        if (in_array($vendor_state, array('EXPIRED', 'CANCELLED', 'BANNED'), true)) {
            return $this->settle_unfulfilled($tx, $number, $vendor_state, $source,
                'The vendor released this number before a code arrived');
        }
        if ($this->is_past_deadline($number)) {
            return $this->expire($number, $source, true);
        }

        return array('ok' => true, 'state' => $number->status, 'new_messages' => 0,
                     'number' => $number);
    }

    /**
     * The deadline passed with no code: release at the vendor and refund.
     *
     * Poll first, including when the worker's bounded poll pass missed this
     * reservation. HeroSMS must confirm cancellation or an ended activation;
     * an outage or an early-cancel rejection is not evidence of a refund.
     */
    public function expire($number, $source = 'CRON', $already_polled = false) {
        $tx = $this->ci->Service_transaction_model->find_by_id($number->service_transaction_id);
        if (!$tx) return $this->err('Transaction not found', 'NOT_FOUND');
        if (in_array($tx->status, array('FAILED', 'CANCELLED', 'REFUNDED'), true)) {
            return $this->err('This reservation is already closed', 'NOT_LIVE');
        }
        if ($number->sms_count > 0 || $tx->status === 'SUCCESSFUL') {
            return $this->err('That number received a code and cannot be expired', 'HAS_CODE');
        }
        $extra = json_decode((string)($number->extra ?? ''), true);
        if ((is_array($extra) && !empty($extra['reconciliation_required'])) || $this->has_inbox_review($number)) {
            return $this->err('This purchase needs support reconciliation before a refund', 'RECONCILIATION_REQUIRED');
        }
        if (empty($number->provider_order_id) && $this->is_hero_transaction($tx)) {
            return $this->err('This purchase has no confirmed vendor reference; contact support', 'RECONCILIATION_REQUIRED');
        }
        if (!empty($number->provider_order_id) && !$already_polled) {
            return $this->poll($number, $source);
        }
        if (!empty($number->provider_order_id)) {
            $call = $this->vendor_call($tx, $number, 'cancel', 'STATUS');
            if (empty($call['ok'])) return $call;
        }
        return $this->settle_unfulfilled($tx, $number, 'EXPIRED', $source,
            'No code arrived before the reservation expired');
    }

    /**
     * The customer gives up before any code arrives.
     *
     * Refuses once a code has landed: the service was rendered, and a refund
     * from here would let a customer keep the code and the money.
     */
    public function cancel($number, $source = 'CUSTOMER') {
        $tx = $this->ci->Service_transaction_model->find_by_id($number->service_transaction_id);
        if (!$tx) return $this->err('Transaction not found', 'NOT_FOUND');
        if (in_array($tx->status, array('FAILED', 'CANCELLED', 'REFUNDED'), true)) {
            return $this->err('This reservation is already closed', 'NOT_LIVE');
        }
        if ($number->sms_count > 0 || $tx->status === 'SUCCESSFUL') {
            return $this->err('This number already received a code, so it cannot be cancelled', 'HAS_CODE');
        }
        if (!in_array($number->status, self::$live_states, true)) {
            return $this->err('This reservation is already '.strtolower($number->status), 'NOT_LIVE');
        }
        if ($this->has_inbox_review($number)) {
            return $this->err('The vendor inbox needs support review before cancellation.', 'RECONCILIATION_REQUIRED');
        }

        $call = $this->vendor_call($tx, $number, 'cancel', 'STATUS');
        // A rejected, premature or uncertain cancellation is not a refund.
        if (empty($call['ok'])) {
            if (($call['code'] ?? '') === 'HAS_CODE'
                || stripos((string)($call['error'] ?? ''), 'already received a code') !== false) {
                return $this->err('This number just received a code, so it cannot be cancelled. Check for it now.', 'HAS_CODE');
            }
            return $call;
        }

        return $this->settle_unfulfilled($tx, $number, 'CANCELLED', $source,
            'Cancelled before a code arrived');
    }

    /**
     * The customer is done with a number that worked.
     *
     * No money moves: the purchase is already SUCCESSFUL. This exists so the
     * vendor's hold is released promptly rather than expiring on its own,
     * which is what keeps the vendor account's rating usable.
     */
    public function release($number, $source = 'CUSTOMER') {
        $tx = $this->ci->Service_transaction_model->find_by_id($number->service_transaction_id);
        if (!$tx) return $this->err('Transaction not found', 'NOT_FOUND');
        if (in_array($tx->status, array('FAILED', 'CANCELLED', 'REFUNDED'), true)) {
            return $this->err('This reservation is already closed', 'NOT_LIVE');
        }
        if (!in_array($number->status, self::$live_states, true)) {
            return $this->err('This reservation is already '.strtolower($number->status), 'NOT_LIVE');
        }

        // A finish is not a cancellation: HeroSMS explicitly keeps the money
        // on finish. Cancel unfulfilled reservations instead and require ack.
        if ((int)$number->sms_count === 0) {
            if ($tx->status === 'SUCCESSFUL') return $this->err('This reservation is awaiting its delivered code; contact support', 'HAS_CODE');
            if ($this->has_inbox_review($number)) {
                return $this->err('The vendor inbox needs support review before cancellation.', 'RECONCILIATION_REQUIRED');
            }
            $call = $this->vendor_call($tx, $number, 'cancel', 'STATUS');
            if (empty($call['ok'])) return $call;
            return $this->settle_unfulfilled($tx, $number, 'COMPLETED', $source,
                'Released before a code arrived');
        }
        if ($tx->status === 'PROCESSING') {
            $settled = $this->ci->transactionengine->transition($tx->id, 'SUCCESSFUL', 'PROVIDER');
            if (empty($settled['ok'])) return $this->err('Could not settle this reservation; contact support', 'SETTLEMENT_FAILED');
        }
        $call = $this->vendor_call($tx, $number, 'finish', 'STATUS');
        if (empty($call['ok'])) return $call;
        if (!$this->mark_finished($tx->id)) {
            return $this->err('Could not save the released reservation; contact support', 'DB_ERROR');
        }

        return array('ok' => true, 'state' => 'COMPLETED',
                     'number' => $this->ci->Virtual_number_model->find_by_id($number->id));
    }

    /**
     * Report a number as unusable (already registered with the service).
     *
     * Bans cost vendor rating, so this is an explicit action rather than
     * something the expiry sweep does on its own.
     */
    public function ban($number, $source = 'CUSTOMER') {
        $tx = $this->ci->Service_transaction_model->find_by_id($number->service_transaction_id);
        if (!$tx) return $this->err('Transaction not found', 'NOT_FOUND');
        if (in_array($tx->status, array('FAILED', 'CANCELLED', 'REFUNDED'), true)) {
            return $this->err('This reservation is already closed', 'NOT_LIVE');
        }
        if (!in_array($number->status, self::$live_states, true)) {
            return $this->err('This reservation is already '.strtolower($number->status), 'NOT_LIVE');
        }
        if ($number->sms_count > 0 || $tx->status === 'SUCCESSFUL') {
            return $this->err('This number received a code, so it cannot be reported unusable', 'HAS_CODE');
        }
        if ($this->has_inbox_review($number)) {
            return $this->err('The vendor inbox needs support review before cancellation.', 'RECONCILIATION_REQUIRED');
        }

        $call = $this->vendor_call($tx, $number, 'ban', 'STATUS');
        if (empty($call['ok'])) return $call;
        // HeroSMS exposes cancellation, not a ban/report operation.
        $state = $this->is_hero_transaction($tx) ? 'CANCELLED' : 'BANNED';
        return $this->settle_unfulfilled($tx, $number, $state, $source,
            'Reported unusable before a code arrived');
    }

    /* ------------------------------------------------------------------ */

    /**
     * End an unfulfilled reservation: mark the number, refund the charge.
     *
     * One place, so expiry, cancellation, a ban and a vendor-side release can
     * never drift apart on whether the customer gets their money back.
     */
    private function settle_unfulfilled($tx, $number, $state, $source, $reason) {
        // Re-read after the upstream call: another poll may have received an
        // SMS while cancellation was in flight. Never report an unpaid refund
        // as successful if the ledger transition was refused.
        $number = $this->ci->Virtual_number_model->find_by_id($number->id);
        $tx = $this->ci->Service_transaction_model->find_by_id($tx->id);
        if (!$number || !$tx) return $this->err('Reservation not found', 'NOT_FOUND');
        if ((int)$number->sms_count > 0 || $tx->status === 'SUCCESSFUL') {
            return $this->err('This number received a code and cannot be refunded automatically', 'HAS_CODE');
        }
        if (in_array($tx->status, array('FAILED','CANCELLED','REFUNDED'), true)) {
            return $this->err('This reservation is already closed', 'NOT_LIVE');
        }
        $res = $this->ci->transactionengine->transition(
            $tx->id, $state === 'CANCELLED' ? 'CANCELLED' : 'FAILED', $source, $reason,
            array('number_vendor_confirmed' => true, 'number_reservation_state' => $state));
        if (empty($res['ok'])) return $this->err('Could not complete the refund; contact support', 'REFUND_FAILED');
        $refunded = $res['refunded'] ?? null;

        return array(
            'ok'       => true,
            'state'    => $state,
            'refunded' => $refunded,
            'number'   => $this->ci->Virtual_number_model->find_by_id($number->id),
        );
    }

    private function has_inbox_review($number) {
        // Callers may hold a row fetched before another request started a
        // poll. Re-read before attempting an upstream cancellation; the locked
        // transition is still the authoritative refund guard.
        $number = $number && isset($number->id) ? $this->ci->Virtual_number_model->find_by_id($number->id) : null;
        if (!$number) return true;
        $extra = json_decode((string)($number->extra ?? ''), true);
        return is_array($extra) && !empty($extra['inbox_unconfirmed']);
    }

    /**
     * Serialize one in-flight HeroSMS inbox observation without retaining a DB
     * transaction across HTTP. A stale check can be retried after two minutes,
     * but its unconfirmed flag remains until an SMS is settled or staff review.
     */
    private function begin_hero_inbox_check($tx_id) {
        try {
            $token = bin2hex(random_bytes(16));
            if (!$this->ci->db->trans_begin()) return $this->err('Could not start the inbox check', 'DB_ERROR');
            $tx = $this->ci->Service_transaction_model->find_for_update($tx_id);
            $number = $this->ci->Virtual_number_model->for_transaction($tx_id);
            if (!$tx || !$number || !in_array($number->status, self::$live_states, true)
                || !in_array($tx->status, array('PROCESSING', 'SUCCESSFUL'), true)) {
                $this->ci->db->trans_rollback();
                return $this->err('This reservation is already closed', 'NOT_LIVE');
            }
            // A successful sale is already protected from automatic refunds.
            if ($tx->status === 'SUCCESSFUL') {
                if (!$this->ci->db->trans_commit()) {
                    $this->ci->db->trans_rollback();
                    return $this->err('Could not start the inbox check', 'DB_ERROR');
                }
                return array('ok' => true, 'token' => null);
            }
            $extra = json_decode((string)($number->extra ?? ''), true);
            $extra = is_array($extra) ? $extra : array();
            if (!empty($extra['inbox_check_token'])
                && (int)($extra['inbox_check_started'] ?? 0) > time() - 120) {
                $this->ci->db->trans_rollback();
                return $this->err('A code check is already in progress; try again shortly', 'CHECK_IN_PROGRESS');
            }
            $extra['inbox_review_before_check'] = !empty($extra['inbox_unconfirmed'])
                || !empty($extra['inbox_check_token']);
            $extra['inbox_unconfirmed'] = true;
            $extra['inbox_check_token'] = $token;
            $extra['inbox_check_started'] = time();
            if (!$this->ci->Virtual_number_model->update_fields($number->id, array('extra' => json_encode($extra)))
                || $this->ci->db->trans_status() === false || !$this->ci->db->trans_commit()) {
                $this->ci->db->trans_rollback();
                return $this->err('Could not start the inbox check', 'DB_ERROR');
            }
            return array('ok' => true, 'token' => $token);
        } catch (Throwable $e) {
            $this->ci->db->trans_rollback();
            return $this->err('Could not start the inbox check', 'DB_ERROR');
        }
    }

    /** Complete only our own observation; an older check cannot clear a newer marker. */
    private function end_hero_inbox_check($tx_id, $token, $keep_review) {
        if (!$this->ci->db->trans_begin()) return false;
        try {
            $tx = $this->ci->Service_transaction_model->find_for_update($tx_id);
            $number = $this->ci->Virtual_number_model->for_transaction($tx_id);
            $extra = $number ? json_decode((string)($number->extra ?? ''), true) : null;
            if (!$tx || !$number || !is_array($extra)
                || !isset($extra['inbox_check_token']) || !hash_equals((string)$extra['inbox_check_token'], $token)) {
                $this->ci->db->trans_rollback();
                return false;
            }
            $keep_review = $keep_review || !empty($extra['inbox_review_before_check']);
            unset($extra['inbox_check_token'], $extra['inbox_check_started'], $extra['inbox_review_before_check']);
            if ($keep_review) $extra['inbox_unconfirmed'] = true;
            else unset($extra['inbox_unconfirmed']);
            if (!$this->ci->Virtual_number_model->update_fields($number->id, array('extra' => $extra ? json_encode($extra) : null))
                || $this->ci->db->trans_status() === false || !$this->ci->db->trans_commit()) {
                $this->ci->db->trans_rollback();
                return false;
            }
            return true;
        } catch (Throwable $e) {
            $this->ci->db->trans_rollback();
            return false;
        }
    }

    /**
     * Record dispatch only while the charged purchase and original provider
     * account are still valid. Credential edits and deletion take the same
     * provider lock: if an edit won the race before the PENDING row existed,
     * this check refuses the stale adapter before it can buy anything. Once
     * this marker commits, the visible PROCESSING row blocks account changes.
     */
    private function mark_hero_dispatch($tx_id) {
        if (!$this->ci->db->trans_begin()) return false;
        try {
            $tx = $this->ci->Service_transaction_model->find_for_update($tx_id);
            $number = $this->ci->Virtual_number_model->for_transaction($tx_id);
            if (!$tx || $tx->status !== 'PROCESSING' || !$number || !empty($number->provider_order_id)
                || empty($tx->provider_id)) {
                $this->ci->db->trans_rollback();
                return false;
            }
            $provider = $this->ci->Provider_model->find_for_update($tx->provider_id);
            $meta = json_decode((string)($tx->metadata ?? ''), true) ?: array();
            if (!$provider || strtoupper((string)$provider->api_type) !== 'HEROSMS'
                || $provider->status !== 'ACTIVE' || ($meta['provider_api_type'] ?? '') !== 'HEROSMS'
                || empty($meta['provider_credential_fingerprint']) || empty($meta['herosms_currency'])) {
                $this->ci->db->trans_rollback();
                return false;
            }
            $adapter = $this->ci->provider_manager->adapter($provider, Provider_manager::FAMILY_NUMBER);
            $fingerprint = $adapter->credential_fingerprint();
            if (!$fingerprint || !hash_equals((string)$meta['provider_credential_fingerprint'], $fingerprint)
                || $adapter->account_currency() !== (string)$meta['herosms_currency']
                || !$this->ci->Virtual_number_model->update_for_transaction($tx_id, array('extra' => json_encode(array(
                    'reconciliation_required' => true, 'dispatch_started_at' => gmdate('Y-m-d H:i:s')))))
                || $this->ci->db->trans_status() === false || !$this->ci->db->trans_commit()) {
                $this->ci->db->trans_rollback();
                return false;
            }
            return true;
        } catch (Throwable $e) {
            $this->ci->db->trans_rollback();
            return false;
        }
    }

    /**
     * Claim one HeroSMS ID for exactly one transaction. Check old number rows,
     * transaction references and purchase responses as well as the unique
     * claim table: an older or interrupted write may have saved only one of
     * them. Integer IDs with leading zeroes are the same vendor activation.
     */
    private function claim_hero_activation($reference, $tx_id) {
        $reference = (string)$reference;
        if (!preg_match('/^[1-9][0-9]{0,63}$/D', $reference)) return false;
        $number_refs = $this->activation_reference_variants($reference, 64);
        $other_refs = $this->activation_reference_variants($reference, 128);
        foreach ($this->ci->Virtual_number_model->with_provider_references($number_refs) as $row) {
            if ((int)$row->service_transaction_id === (int)$tx_id) continue;
            $other = $this->ci->Service_transaction_model->find_by_id($row->service_transaction_id);
            if ($this->could_be_hero_reference($other)) return false;
        }
        foreach ($this->ci->Service_transaction_model->numbers_with_provider_references($other_refs) as $other) {
            if ((int)$other->id !== (int)$tx_id && $this->could_be_hero_reference($other)) return false;
        }
        foreach ($this->ci->Provider_transaction_model->purchases_with_references($other_refs) as $log) {
            if ((int)($log->service_transaction_id ?? 0) === (int)$tx_id) continue;
            $other = !empty($log->service_transaction_id)
                ? $this->ci->Service_transaction_model->find_by_id($log->service_transaction_id) : null;
            if ($other && ($other->service_domain ?? '') !== 'NUMBER') continue;
            if ($this->could_be_hero_reference($other, $log->provider_id ?? null)) return false;
        }
        return $this->ci->Number_activation_claim_model->claim('HEROSMS', $reference, $tx_id);
    }

    private function activation_reference_variants($reference, $max_length) {
        $variants = array();
        for ($zeros = 0; $zeros <= $max_length - strlen($reference); $zeros++) {
            $variants[] = str_repeat('0', $zeros).$reference;
        }
        return $variants;
    }

    /** An orphaned/untyped record is ambiguous, so treat it as possible HeroSMS. */
    private function could_be_hero_reference($transaction, $fallback_provider_id = null) {
        $meta = $transaction ? (json_decode((string)($transaction->metadata ?? ''), true) ?: array()) : array();
        $provider_id = $transaction->provider_id ?? $fallback_provider_id;
        $other_provider = $provider_id ? $this->ci->Provider_model->find_by_id($provider_id) : null;
        return ($meta['provider_api_type'] ?? '') === 'HEROSMS' || !$other_provider
            || strtoupper((string)$other_provider->api_type) === 'HEROSMS';
    }

    /** Record a confirmed HeroSMS activation only while the purchase is open. */
    private function attach_purchased_number($tx_id, array $fields, array $res) {
        if (!$this->ci->db->trans_begin()) return false;
        try {
            $tx = $this->ci->Service_transaction_model->find_for_update($tx_id);
            $number = $this->ci->Virtual_number_model->for_transaction($tx_id);
            if (!$tx || $tx->status !== 'PROCESSING' || !$number
                || !in_array($number->status, self::$live_states, true)
                || (!empty($number->provider_order_id)
                    && (string)$number->provider_order_id !== (string)$res['reference'])
                || !$this->claim_hero_activation((string)$res['reference'], $tx_id)) {
                $this->ci->db->trans_rollback();
                return false;
            }
            // A staff reconciliation may have attached the same activation
            // while the purchase response was in flight. Never reset its state
            // or replace a number that has already been exposed.
            if (!empty($number->provider_order_id)) {
                $same = (string)$number->msisdn === (string)$fields['msisdn'];
                if ($same && $this->has_usable_messages($res)) {
                    $extra = json_decode((string)($number->extra ?? ''), true);
                    $extra = is_array($extra) ? $extra : array();
                    $extra['inbox_unconfirmed'] = true;
                    $same = $this->ci->Virtual_number_model->update_fields($number->id, array('extra' => json_encode($extra)));
                }
                if (!$same || $this->ci->db->trans_status() === false || !$this->ci->db->trans_commit()) {
                    $this->ci->db->trans_rollback();
                    return false;
                }
                return true;
            }
            $tx_fields = array('provider_reference' => (string)$res['reference']);
            if (isset($res['cost']) && $res['cost'] !== null) $tx_fields['provider_cost'] = $this->money($res['cost']);
            if (!$this->ci->Virtual_number_model->update_for_transaction($tx_id, $fields)
                || !$this->ci->Service_transaction_model->update_fields($tx_id, $tx_fields)
                || $this->ci->db->trans_status() === false || !$this->ci->db->trans_commit()) {
                $this->ci->db->trans_rollback();
                return false;
            }
            return true;
        } catch (Throwable $e) {
            $this->ci->db->trans_rollback();
            log_message('error', 'Could not attach the HeroSMS activation');
            return false;
        }
    }

    private function has_usable_messages(array $res) {
        if (empty($res['messages']) || !is_array($res['messages'])) return false;
        foreach ($res['messages'] as $sms) {
            if (is_array($sms) && (trim((string)($sms['text'] ?? '')) !== ''
                || trim((string)($sms['code'] ?? '')) !== '')) return true;
        }
        return false;
    }

    /**
     * Store and summarize messages as one unit while holding the lifecycle
     * lock. The sale was settled in a separate committed transaction first:
     * even if storage fails, an automatic refund must not race a delivered
     * SMS. The same lock serializes duplicate polls and explicit staff refunds.
     */
    private function store_delivered_messages($tx_id, array $res) {
        if (!$this->ci->db->trans_begin()) return $this->err('Could not save the code; check again or contact support', 'OTP_SAVE_FAILED');
        try {
            $tx = $this->ci->Service_transaction_model->find_for_update($tx_id);
            $number = $this->ci->Virtual_number_model->for_transaction($tx_id);
            if (!$tx || $tx->status !== 'SUCCESSFUL' || !$number
                || !in_array($number->status, self::$live_states, true)) {
                $this->ci->db->trans_rollback();
                return $this->err('This reservation is already closed; contact support', 'NOT_LIVE');
            }
            $stored = $this->ingest($number, $res, $this->ci->Otp_message_model, $this->ci->Virtual_number_model);
            $number = $this->ci->Virtual_number_model->find_by_id($number->id);
            $fields = array('status' => 'RECEIVED');
            $extra = $number ? json_decode((string)($number->extra ?? ''), true) : null;
            if (is_array($extra) && !empty($extra['inbox_unconfirmed'])) {
                unset($extra['inbox_unconfirmed'], $extra['inbox_check_token'],
                    $extra['inbox_check_started'], $extra['inbox_review_before_check']);
                $fields['extra'] = $extra ? json_encode($extra) : null;
            }
            if (!$number || (int)$number->sms_count < 1
                || !$this->ci->Virtual_number_model->update_fields($number->id, $fields)
                || $this->ci->db->trans_status() === false
                || !$this->ci->db->trans_commit()) {
                $this->ci->db->trans_rollback();
                return $this->err('Could not save the code; check again or contact support', 'OTP_SAVE_FAILED');
            }
            return array('ok' => true, 'new_messages' => $stored,
                         'number' => $this->ci->Virtual_number_model->find_by_id($number->id));
        } catch (Throwable $e) {
            $this->ci->db->trans_rollback();
            log_message('error', 'Number message storage failed');
            return $this->err('Could not save the code; check again or contact support', 'OTP_SAVE_FAILED');
        }
    }

    /** Store any usable SMS in a vendor response; returns the new row count. */
    private function ingest($number, array $res, $otp_model, $number_model) {
        if (!$number || empty($res['messages']) || !is_array($res['messages'])) return 0;

        $stored = 0; $last_code = null;
        foreach ($res['messages'] as $sms) {
            if (!is_array($sms) || (trim((string)($sms['text'] ?? '')) === ''
                && trim((string)($sms['code'] ?? '')) === '')) continue;
            if ($otp_model->record($number->id, $sms)) $stored++;
            if (!empty($sms['code'])) $last_code = (string)$sms['code'];
        }
        // Recount even for duplicate polls: a previous insert may have
        // succeeded while updating the summary row failed.
        $fields = array('sms_count' => $otp_model->count_for_number($number->id));
        if ($last_code !== null) $fields['last_code'] = mb_substr($last_code, 0, 32);
        if (!$number_model->update_fields($number->id, $fields)) {
            throw new RuntimeException('Could not update the number message summary.');
        }
        return $stored;
    }

    /** One vendor call, logged like every other provider call in the app. */
    private function vendor_call($tx, $number, $method, $action) {
        if (empty($number->provider_order_id)) {
            return $this->err('This reservation has no vendor reference; contact support', 'NO_REFERENCE');
        }
        $provider = $tx->provider_id ? $this->ci->Provider_model->find_by_id($tx->provider_id) : null;
        if (!$provider) return $this->err('The provider for this reservation no longer exists', 'NO_PROVIDER');

        $started = microtime(true);
        try {
            $metadata = json_decode((string)($tx->metadata ?? ''), true) ?: array();
            $was_hero = ($metadata['provider_api_type'] ?? '') === 'HEROSMS';
            $is_hero = strtoupper((string)$provider->api_type) === 'HEROSMS';
            if (($was_hero && !$is_hero) || ($is_hero && !$was_hero)) {
                // Never send an old unbound vendor ID to a HeroSMS account.
                // Legacy/orphaned records need staff review rather than a
                // potentially unrelated activation being polled or cancelled.
                return $this->err('The provider account changed; contact support for reconciliation', 'RECONCILIATION_REQUIRED');
            }
            $adapter = $this->ci->provider_manager->adapter($provider, Provider_manager::FAMILY_NUMBER);
            if ($was_hero) {
                $expected = (string)($metadata['provider_credential_fingerprint'] ?? '');
                $current = $adapter->credential_fingerprint();
                if ($expected === '' || !$current || !hash_equals($expected, $current)) {
                    return $this->err('The provider account changed; contact support for reconciliation', 'RECONCILIATION_REQUIRED');
                }
            }
            $res = $adapter->$method($number->provider_order_id);
        } catch (Throwable $e) {
            log_message('error', 'number '.$method.' failed');
            return $this->err('Could not reach the vendor', 'PROVIDER_ERROR');
        }
        $latency = (int)round((microtime(true) - $started) * 1000);

        $this->ci->Provider_transaction_model->record(array(
            'provider_id'            => $provider->id,
            'service_transaction_id' => $tx->id,
            'action'                 => $action,
            'provider_reference'     => $number->provider_order_id,
            'status'                 => !empty($res['incomplete']) ? 'PENDING' : (!empty($res['ok']) ? 'SUCCESS' : 'FAILED'),
            'latency_ms'             => $latency,
            'error'                  => !empty($res['incomplete']) ? 'Vendor inbox is incomplete; retry.' : ($res['error'] ?? null),
        ));

        if (empty($res['ok'])) {
            return array('ok' => false, 'error' => $res['error'] ?? 'The vendor rejected the request',
                         'code' => $res['code'] ?? 'PROVIDER_REJECTED');
        }
        if (in_array($method, array('cancel', 'ban'), true)) {
            // Some vendors return the full order even for a cancel/ban. An
            // HTTP success with an SMS (or with a still-live state) is not a
            // confirmed cancellation and must never trigger a refund.
            if ($this->has_usable_messages($res)) {
                $fresh = $this->ci->Service_transaction_model->find_by_id($tx->id);
                if ($fresh && $fresh->status === 'PROCESSING') {
                    $settled = $this->ci->transactionengine->transition($tx->id, 'SUCCESSFUL', 'PROVIDER');
                    if (!empty($settled['ok'])) $fresh = $settled['transaction'];
                }
                if ($fresh && $fresh->status === 'SUCCESSFUL') $this->store_delivered_messages($tx->id, $res);
                return $this->err('This number just received a code. Check for it now.', 'HAS_CODE');
            }
            if (!in_array(strtoupper((string)($res['state'] ?? '')), array('CANCELLED', 'EXPIRED', 'BANNED'), true)) {
                return $this->err('The vendor did not confirm cancellation; check again or contact support', 'UNCONFIRMED');
            }
        } elseif ($method === 'finish' && strtoupper((string)($res['state'] ?? '')) !== 'COMPLETED') {
            return $this->err('The vendor did not confirm completion; check again or contact support', 'UNCONFIRMED');
        }
        return array('ok' => true, 'response' => $res);
    }

    private function mark_finished($tx_id) {
        if (!$this->ci->db->trans_begin()) return false;
        try {
            $tx = $this->ci->Service_transaction_model->find_for_update($tx_id);
            $number = $this->ci->Virtual_number_model->for_transaction($tx_id);
            if (!$tx || $tx->status !== 'SUCCESSFUL' || !$number
                || !in_array($number->status, self::$live_states, true)
                || !$this->ci->Virtual_number_model->update_fields($number->id, array(
                    'status' => 'COMPLETED', 'released_at' => gmdate('Y-m-d H:i:s')))
                || $this->ci->db->trans_status() === false || !$this->ci->db->trans_commit()) {
                $this->ci->db->trans_rollback();
                return false;
            }
            return true;
        } catch (Throwable $e) {
            $this->ci->db->trans_rollback();
            return false;
        }
    }

    /** The vendor's deadline, or the product's hold time as a fallback. */
    private function deadline(array $res, $ttl_minutes) {
        if (!empty($res['expires_at'])) return $res['expires_at'];
        return gmdate('Y-m-d H:i:s', time() + (max(1, (int)$ttl_minutes) * 60));
    }

    private function is_past_deadline($number) {
        if (empty($number->expires_at)) return false;
        return strtotime($number->expires_at.' UTC') <= time();
    }

    private function ttl_minutes($product) {
        $ttl = (int)($product->ttl_minutes ?? 0);
        return $ttl > 0 ? $ttl : self::DEFAULT_TTL_MINUTES;
    }

    private function is_hero_transaction($tx) {
        $metadata = json_decode((string)($tx->metadata ?? ''), true) ?: array();
        if (($metadata['provider_api_type'] ?? '') === 'HEROSMS') return true;
        $provider = !empty($tx->provider_id) ? $this->ci->Provider_model->find_by_id($tx->provider_id) : null;
        return $provider && strtoupper((string)$provider->api_type) === 'HEROSMS';
    }

    /** The provider that should handle this product. */
    private function provider_for($product) {
        if ($product && !empty($product->provider_id)) {
            $p = $this->ci->Provider_model->find_by_id($product->provider_id);
            // Vendor product codes are not interchangeable. A disabled pinned
            // provider must never fall through to a different vendor.
            return ($p && $p->status === 'ACTIVE') ? $p : null;
        }
        foreach ($this->ci->Provider_model->find_by(array('status' => 'ACTIVE')) as $row) {
            if (in_array(strtoupper($row->api_type),
                         Provider_manager::supported_types(Provider_manager::FAMILY_NUMBER), true)) {
                return $row;
            }
        }
        return null;
    }

    private function resolve_country(array $input) {
        $key = $input['country'] ?? $input['country_code'] ?? null;
        if ($key === null || $key === '') return null;
        $row = ctype_digit((string)$key)
            ? $this->ci->Number_country_model->find_by_id((int)$key)
            : $this->ci->Number_country_model->find_by_code((string)$key);
        return ($row && $row->is_active) ? $row : null;
    }

    private function resolve_service(array $input) {
        $key = $input['service'] ?? $input['service_code'] ?? null;
        if ($key === null || $key === '') return null;
        $row = ctype_digit((string)$key)
            ? $this->ci->Number_service_model->find_by_id((int)$key)
            : $this->ci->Number_service_model->find_by_code((string)$key);
        return ($row && $row->is_active) ? $row : null;
    }

    private function money($v) { return number_format((float)$v, 8, '.', ''); }

    private function err($message, $code) {
        return array('ok' => false, 'error' => $message, 'code' => $code);
    }
}
