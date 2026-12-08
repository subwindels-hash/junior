<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * TransactionEngine — the one transaction lifecycle every service domain uses (§18).
 *
 * The spec is explicit that VTU, numbers, gift cards, identity and education
 * must not each grow their own copy of the order engine. This class owns the
 * money-critical sequence once:
 *
 *   validate → price → check wallet → create record → debit → call provider
 *   → update record → finalise ledger → notify
 *
 * A domain service supplies the parts that actually differ, via execute():
 * what it costs, and what calling the provider means. Everything about charging,
 * refunding, status history and idempotency happens here.
 *
 * Money rules inherited from Session 09, deliberately unchanged:
 *   - LedgerService is the only writer of wallet tables.
 *   - Amounts are DECIMAL-as-string, compared and arithmetic'd with bcmath.
 *   - A failed or rejected provider call refunds in full, exactly once.
 *   - An idempotency_key makes a retry resolve to the original transaction
 *     rather than charging twice.
 */
class TransactionEngine {

    /** Terminal states in which the customer must get their money back. */
    private static $refunding_states = array('FAILED', 'CANCELLED', 'REFUNDED');

    /**
     * States that end the transaction's life. Note SUCCESSFUL is NOT here:
     * a completed purchase must still be refundable by an admin (§25), and
     * treating it as closed would make goodwill refunds impossible. What must
     * never happen twice is the *refund*, which refunded_amount guards.
     */
    private static $terminal_states = array('FAILED', 'CANCELLED', 'REFUNDED');

    /** States that may still be transitioned out of. */
    private static $settled_states = array('SUCCESSFUL');

    const REFERENCE_TYPE = 'ServiceTransaction';

    private $ci;

    public function __construct() {
        $this->ci =& get_instance();
        $this->ci->load->model(array(
            'Service_transaction_model', 'Service_transaction_status_history_model',
            'Wallet_model',
        ));
        $this->ci->load->library(array('LedgerService'));
    }

    /**
     * Resolve a coupon against a purchase amount for this engine's domain.
     *
     * One helper because the sequence is the contract (module 36, copied from
     * the shop checkout that has carried it since module 18): quote → reserve
     * the slot BEFORE anything charges → link it to the purchase → charge
     * the discounted amount / release only once failure or full refund commits. A
     * coupon whose redemption slot cannot be taken refuses the purchase while
     * nothing has moved, which is the only safe order.
     *
     * @return array{ok:bool, discount?:string, amount?:string, coupon?:object,
     *               reservation?:array, code?:string, error?:string}
     */
    private function resolve_coupon($user_id, $domain, $code, $amount) {
        $this->ci->load->library('CouponService');
        $this->ci->load->model('Coupon_model');
        $quote = $this->ci->couponservice->quote($user_id, $code, $amount, $domain);
        if (empty($quote['ok'])) {
            return array('ok' => false, 'code' => $quote['code'] ?? 'INVALID_COUPON',
                'error' => $quote['error'] ?? 'That coupon could not be applied.');
        }
        $reservation = $this->ci->Coupon_model->reserve_redemption($quote['coupon'], $user_id);
        if (empty($reservation['ok'])) {
            return array('ok' => false, 'code' => $reservation['code'] ?? 'COUPON_UNAVAILABLE',
                'error' => $reservation['error'] ?? 'That coupon can no longer be applied.');
        }
        return array(
            'ok'          => true,
            'discount'    => $quote['discount'],
            'amount'      => $quote['total'],
            'coupon'      => $quote['coupon'],
            'reservation' => $reservation,
        );
    }

    /**
     * Run one service purchase end to end.
     *
     * @param object|int $user
     * @param array $spec {
     *   service_domain: string   VTU|NUMBER|GIFTCARD|...
     *   service_type:   string   AIRTIME|DATA|...
     *   amount:         string   what the customer pays
     *   provider_cost:  ?string  frozen for margin reporting
     *   service_id:     ?int
     *   provider_id:    ?int
     *   idempotency_key:?string
     *   source:         ?string
     *   metadata:       ?array
     *   detail:         ?callable(int $service_transaction_id): void
     *                   writes the domain's own row (vtu_transactions, ...)
     *   dispatch:       callable(object $tx): array
     *                   calls the provider. Returns:
     *                     ok:        bool
     *                     reference: ?string  provider reference
     *                     status:    ?string  SUCCESSFUL|PROCESSING (default SUCCESSFUL)
     *                     error:     ?string
     *                     cost:      ?string  actual provider cost, if known now
     *                     detail:    ?array   domain columns to merge (token, units...)
     * }
     * @return array{ok:bool,transaction?:object,error?:string,code?:string}
     */
    public function execute($user, array $spec) {
        $user_id = is_object($user) ? (int)$user->id : (int)$user;
        if ($user_id <= 0) {
            return $this->fail_result('Unknown user', 'NO_USER');
        }

        foreach (array('service_domain', 'service_type', 'amount', 'dispatch') as $required) {
            if (!isset($spec[$required])) {
                return $this->fail_result('Missing '.$required, 'BAD_REQUEST');
            }
        }
        if (!is_callable($spec['dispatch'])) {
            return $this->fail_result('dispatch must be callable', 'BAD_REQUEST');
        }

        $amount = $this->money($spec['amount']);
        if (bccomp($amount, '0', 8) <= 0) {
            return $this->fail_result('Amount must be greater than zero', 'BAD_AMOUNT');
        }

        // 0. Idempotency: a retry must resolve to the original, not a new charge.
        $idem = isset($spec['idempotency_key']) ? $spec['idempotency_key'] : null;
        if ($idem) {
            $existing = $this->ci->Service_transaction_model->find_by_idempotency_key($idem);
            if ($existing) {
                return array('ok' => true, 'transaction' => $existing, 'duplicate' => true);
            }
        }

        // 0b. Coupon (module 36). A code quoted here reduces what the customer
        // pays before anything is charged, and its redemption slot is taken
        // before the charge — the same order the shop checkout has used since
        // the coupon-race fix, so a double-clicked Pay button can never spend
        // a one-per-customer code twice. An invalid code refuses the purchase
        // outright: silently ignoring it would charge the customer more than
        // the form they submitted promised.
        $coupon = null;
        $coupon_reservation = null;
        $coupon_discount = '0.00000000';
        $coupon_code = isset($spec['coupon_code']) ? strtoupper(trim((string)$spec['coupon_code'])) : '';
        if ($coupon_code !== '') {
            $applied = $this->resolve_coupon($user_id, $spec['service_domain'], $coupon_code, $amount);
            if (empty($applied['ok'])) {
                return $this->fail_result($applied['error'], $applied['code']);
            }
            $coupon = $applied['coupon'];
            $coupon_reservation = $applied['reservation'];
            $coupon_discount = $applied['discount'];
            $amount = $applied['amount'];
            if (bccomp($amount, '0', 8) <= 0) {
                // A 100% coupon. Still a real transaction at 0.00 — the
                // provider is still owed their cost and the purchase still
                // needs its receipt — but no wallet row is written, because a
                // zero-value ledger entry is noise, not accounting.
                $amount = '0.00000000';
            }
        }

        $wallet = $this->ci->Wallet_model->for_user($user_id);
        if (!$wallet) {
            if ($coupon_reservation) $this->release_coupon($coupon_reservation);
            return $this->fail_result('Wallet not found', 'NO_WALLET');
        }
        // Cheap pre-check for a clear error message; LedgerService re-checks
        // under FOR UPDATE, which is the authoritative one. covers() values a
        // foreign-currency wallet at the current rate so a dollar wallet is
        // judged by what it can pay for, not by its raw dollar figure.
        if (bccomp($amount, '0', 8) > 0
            && !$this->ci->ledgerservice->covers($wallet, $amount)) {
            if ($coupon_reservation) $this->release_coupon($coupon_reservation);
            return $this->fail_result('Insufficient wallet balance', 'INSUFFICIENT_BALANCE');
        }

        // 1. Create the record first, so a provider call can never happen
        //    without something durable to attribute it to.
        $now = gmdate('Y-m-d H:i:s');
        $metadata = isset($spec['metadata']) && is_array($spec['metadata']) ? $spec['metadata'] : array();
        if ($coupon) {
            // Readable by anyone who can see the transaction: what was saved,
            // never more than the receipt already shows.
            $metadata['coupon_code'] = (string)$coupon->code;
            $metadata['coupon_discount'] = $coupon_discount;
        }
        $tx_id = $this->ci->Service_transaction_model->create(array(
            'public_id'       => marvy_public_id(),
            'user_id'         => $user_id,
            'service_domain'  => $spec['service_domain'],
            'service_type'    => $spec['service_type'],
            'service_id'      => isset($spec['service_id']) ? $spec['service_id'] : null,
            'provider_id'     => isset($spec['provider_id']) ? $spec['provider_id'] : null,
            'status'          => 'PENDING',
            'amount'          => $amount,
            'provider_cost'   => isset($spec['provider_cost']) && $spec['provider_cost'] !== null
                                    ? $this->money($spec['provider_cost']) : null,
            'currency'        => isset($wallet->currency) ? $wallet->currency : marvy_base_currency(),
            'idempotency_key' => $idem,
            'source'          => isset($spec['source']) ? $spec['source'] : 'WEB',
            'metadata'        => $metadata ? json_encode($metadata) : null,
            'created_at'      => $now,
        ));
        if (!$tx_id) {
            if ($coupon_reservation) $this->release_coupon($coupon_reservation);
            return $this->fail_result('Could not create transaction', 'CREATE_FAILED');
        }
        $this->record_status($tx_id, null, 'PENDING', 'SYSTEM');

        // 2. Domain-specific detail row (vtu_transactions, number_orders, ...).
        if (isset($spec['detail']) && is_callable($spec['detail'])) {
            try {
                call_user_func($spec['detail'], $tx_id);
            } catch (Throwable $e) {
                // A domain row must exist before any debit or vendor call.
                log_message('error', 'TransactionEngine detail creation failed: '.$e->getMessage());
                $this->transition($tx_id, 'FAILED', 'SYSTEM', 'Could not record purchase details', array('refund' => false));
                if ($coupon_reservation) $this->release_coupon($coupon_reservation);
                return $this->fail_result('Could not record purchase details. Nothing was charged.', 'DETAIL_FAILED');
            }
        }

        // Link the reserved slot BEFORE any charge or provider call. A crash
        // or uncertain upstream outcome must retain a durable coupon owner.
        if ($coupon_reservation) {
            $this->ci->load->model('Coupon_model');
            try {
                $linked = $this->ci->Coupon_model->attach_redemption($coupon_reservation['id'], null,
                    $coupon_discount, (string)$spec['service_domain'],
                    $this->ci->Service_transaction_model->find_by_id($tx_id)->public_id);
            } catch (Throwable $e) { $linked = false; }
            if (!$linked) {
                $this->transition($tx_id, 'FAILED', 'SYSTEM', 'Coupon reservation could not be linked', array('refund' => false));
                $this->release_coupon($coupon_reservation);
                return $this->fail_result('Could not secure the coupon reservation. Nothing was charged.', 'COUPON_FAILED');
            }
        }

        // 3. NUMBER purchases commit their charge, ledger link and PROCESSING
        // state together before dispatch. A crash or failed link must not leave
        // a charged PENDING row that recovery mistakes for an unpaid purchase.
        // The database transaction ends before the provider HTTP call.
        if (($spec['service_domain'] ?? '') === 'NUMBER') {
            $prepared = $this->prepare_number_dispatch($wallet, $amount, $tx_id, $idem, $spec);
            if (empty($prepared['ok'])) {
                if (!empty($prepared['uncertain'])) return $this->number_review_result($tx_id);
                $closed = $this->transition($tx_id, 'FAILED', 'SYSTEM', $prepared['error'], array('refund' => false));
                if (empty($closed['ok'])) return $this->number_review_result($tx_id);
                if ($coupon_reservation) $this->release_coupon($coupon_reservation);
                return $this->fail_result($prepared['error'], $prepared['code']);
            }
        } else {
            // Existing non-number domains keep their original charge flow.
            if (bccomp($amount, '0', 8) > 0) {
                $charge = $this->ci->ledgerservice->charge(
                    $wallet->id, $amount, self::REFERENCE_TYPE, $tx_id,
                    $idem ? $idem.':charge' : null,
                    array('domain' => $spec['service_domain'], 'type' => $spec['service_type'])
                );
                if (empty($charge['ok'])) {
                    $reason = isset($charge['error']) ? $charge['error'] : 'Charge failed';
                    $this->transition($tx_id, 'FAILED', 'SYSTEM', $reason, array('refund' => false));
                    if ($coupon_reservation) $this->release_coupon($coupon_reservation);
                    return $this->fail_result($reason,
                        $reason === 'INSUFFICIENT_BALANCE' ? 'INSUFFICIENT_BALANCE' : 'CHARGE_FAILED');
                }
                $wallet_tx_id = $this->resolve_wallet_tx_id($charge);
                if ($wallet_tx_id) {
                    $this->ci->Service_transaction_model->update_fields($tx_id, array(
                        'wallet_transaction_id' => $wallet_tx_id,
                    ));
                }
            }
            $processing = $this->transition($tx_id, 'PROCESSING', 'SYSTEM', null, array('refund' => false));
            if (empty($processing['ok'])) {
                $this->transition($tx_id, 'FAILED', 'SYSTEM', 'Could not start provider dispatch');
                return $this->fail_result('Could not start the purchase', 'PROCESSING_FAILED');
            }
        }

        // 4. Provider call. A failure requests a refund, but uncertain Prestmit
        // purchases may remain PROCESSING. Never assume a transition succeeded.
        $tx = $this->ci->Service_transaction_model->find_by_id($tx_id);
        try {
            $result = call_user_func($spec['dispatch'], $tx);
        } catch (Throwable $e) {
            // Throwable, not Exception. A TypeError inside an adapter — an
            // array where an object was expected, a method on null after a
            // vendor changed a field — is not an Exception in PHP 7+, so it
            // used to escape this handler entirely: the customer had already
            // been charged, the row stayed PROCESSING, no refund was made and
            // the request died as a 500. The money mattered more than the
            // stack trace, and both are now handled.
            log_message('error', 'TransactionEngine dispatch threw: '.$e->getMessage());
            $closed = $this->transition($tx_id, 'FAILED', 'PROVIDER', 'Provider error');
            if (($spec['service_domain'] ?? '') === 'NUMBER' && empty($closed['ok'])) {
                return $this->number_review_result($tx_id);
            }
            return $this->fail_result('The provider could not be reached', 'PROVIDER_ERROR');
        }
        if (!is_array($result)) {
            $closed = $this->transition($tx_id, 'FAILED', 'PROVIDER', 'Malformed provider response');
            if (($spec['service_domain'] ?? '') === 'NUMBER' && empty($closed['ok'])) {
                return $this->number_review_result($tx_id);
            }
            return $this->fail_result('The provider returned an unusable response', 'PROVIDER_ERROR');
        }

        // A failed or late number attachment must not overwrite the reference
        // chosen by staff or re-open a refunded transaction. The provider call
        // history still retains any reference from the uncertain response.
        if (($spec['service_domain'] ?? '') === 'NUMBER' && !empty($result['uncertain'])) {
            return $this->number_review_result($tx_id);
        }

        $fields = array();
        if (!empty($result['reference'])) $fields['provider_reference'] = $result['reference'];
        if (isset($result['cost']) && $result['cost'] !== null) {
            $fields['provider_cost'] = $this->money($result['cost']);
        }
        if ($fields) $this->ci->Service_transaction_model->update_fields($tx_id, $fields);
        if (empty($result['ok'])) {
            $reason = isset($result['error']) ? $result['error'] : 'Provider rejected the request';
            $closed = $this->transition($tx_id, 'FAILED', 'PROVIDER', $reason);
            if (($spec['service_domain'] ?? '') === 'NUMBER' && empty($closed['ok'])) {
                return $this->number_review_result($tx_id);
            }
            return $this->fail_result($reason, 'PROVIDER_REJECTED');
        }

        // 5. Success — or still in flight, for providers that settle async.
        $final = isset($result['status']) ? strtoupper($result['status']) : 'SUCCESSFUL';
        if (!in_array($final, array('SUCCESSFUL', 'PROCESSING'), true)) {
            $final = 'SUCCESSFUL';
        }
        if ($final === 'SUCCESSFUL') {
            $this->transition($tx_id, 'SUCCESSFUL', 'PROVIDER');
        }

        return array(
            'ok'          => true,
            'transaction' => $this->ci->Service_transaction_model->find_by_id($tx_id),
            'coupon_code' => $coupon ? (string)$coupon->code : null,
            'discount'    => $coupon_discount,
        );
    }

    /**
     * Prepare a number sale as one local transaction, in transaction-row then
     * wallet-row lock order. LedgerService uses a nested CI transaction; only
     * this outer commit makes the charge and PROCESSING state visible. No HTTP
     * request is made until this method has returned successfully.
     */
    private function prepare_number_dispatch($wallet, $amount, $tx_id, $idem, array $spec) {
        $db = $this->ci->db;
        if (method_exists($db, 'trans_active') && $db->trans_active()) {
            return array('ok' => false, 'uncertain' => true);
        }
        // CI3 renders and exits on query errors in debug mode; this money
        // boundary must instead get a failure it can roll back and report.
        $toggle = property_exists($db, 'db_debug');
        $previous_debug = $toggle ? $db->db_debug : null;
        if ($toggle) $db->db_debug = false;
        $begun = false;
        $in_charge = false;
        try {
            if (!$db->trans_begin()) {
                return array('ok' => false, 'error' => 'Could not start the purchase', 'code' => 'DB_ERROR');
            }
            $begun = true;
            $tx = $this->ci->Service_transaction_model->find_for_update($tx_id);
            if (!$tx || $tx->status !== 'PENDING' || !empty($tx->wallet_transaction_id)) {
                $db->trans_rollback();
                return array('ok' => false, 'uncertain' => true);
            }
            if (bccomp($amount, '0', 8) > 0) {
                $in_charge = true;
                $charge = $this->ci->ledgerservice->charge(
                    $wallet->id, $amount, self::REFERENCE_TYPE, $tx_id,
                    $idem ? $idem.':charge' : null,
                    array('domain' => $spec['service_domain'], 'type' => $spec['service_type'])
                );
                $in_charge = false;
                if (empty($charge['ok'])) {
                    $rolled = $db->trans_rollback();
                    $reason = $charge['error'] ?? 'Charge failed';
                    return $rolled ? array('ok' => false, 'error' => $reason,
                        'code' => $reason === 'INSUFFICIENT_BALANCE' ? 'INSUFFICIENT_BALANCE' : 'CHARGE_FAILED')
                        : array('ok' => false, 'uncertain' => true);
                }
                // A duplicate may predate this local transaction, so rolling
                // it back cannot establish that the customer was never charged.
                if (!empty($charge['duplicate'])) {
                    $db->trans_rollback();
                    return array('ok' => false, 'uncertain' => true);
                }
                $wallet_tx_id = $this->resolve_wallet_tx_id($charge);
                if (!$wallet_tx_id || !$this->ci->Service_transaction_model->update_fields($tx_id,
                        array('wallet_transaction_id' => $wallet_tx_id))) {
                    $rolled = $db->trans_rollback();
                    return $rolled ? array('ok' => false, 'error' => 'Could not record the purchase charge', 'code' => 'CHARGE_FAILED')
                        : array('ok' => false, 'uncertain' => true);
                }
            }
            $processing = $this->transition($tx_id, 'PROCESSING', 'SYSTEM', null, array('refund' => false));
            if (empty($processing['ok']) || $db->trans_status() === false) {
                $rolled = $db->trans_rollback();
                return $rolled ? array('ok' => false, 'error' => 'Could not start the purchase', 'code' => 'PROCESSING_FAILED')
                    : array('ok' => false, 'uncertain' => true);
            }
            if (!$db->trans_commit()) {
                // A lost commit acknowledgement can mean either outcome.
                $db->trans_rollback();
                return array('ok' => false, 'uncertain' => true);
            }
            return array('ok' => true);
        } catch (Throwable $e) {
            // An exception inside LedgerService may leave its nested CI
            // transaction open. Unwind it, then the outer transaction.
            if ($begun && $in_charge) $db->trans_rollback();
            if ($begun) $db->trans_rollback();
            log_message('error', 'Could not prepare the number purchase');
            return array('ok' => false, 'uncertain' => true);
        } finally {
            if ($toggle) $db->db_debug = $previous_debug;
        }
    }

    /** A charged number whose upstream outcome needs staff review. */
    private function number_review_result($tx_id) {
        return array('ok' => true, 'uncertain' => true,
            'transaction' => $this->ci->Service_transaction_model->find_by_id($tx_id));
    }

    /** Give a coupon reservation back — see resolve_coupon() for the contract. */
    private function release_coupon($reservation) {
        $this->ci->load->model('Coupon_model');
        return $this->ci->Coupon_model->release_redemption(
            (int)$reservation['id'], isset($reservation['coupon_id']) ? $reservation['coupon_id'] : null);
    }

    /**
     * Move a transaction to a new status, refunding on the way into a
     * refunding terminal state.
     *
     * Refund exactly once: guarded by refunded_amount, and by refusing to
     * leave a terminal state.
     *
     * @param array $opts refund: bool (default true), amount: ?string partial
     */
    public function transition($tx_id, $new_status, $source = 'SYSTEM', $reason = null, array $opts = array()) {
        if (!$this->ci->db->trans_begin()) {
            return array('ok' => false, 'error' => 'Could not start transaction', 'code' => 'DB_ERROR');
        }

        try {
            // Serialize lifecycle changes before deciding whether money should
            // move. This makes simultaneous admin/worker refunds converge on
            // one winner instead of both observing the same stale status.
            $tx = $this->ci->Service_transaction_model->find_for_update($tx_id);
            if (!$tx) {
                $this->ci->db->trans_rollback();
                return array('ok' => false, 'error' => 'Transaction not found', 'code' => 'NOT_FOUND');
            }

            $from = $tx->status;
            // Terminal check first. Re-requesting REFUNDED on an already-refunded
            // transaction must be an explicit rejection, not a quiet "unchanged"
            // success — a caller that treats ok=true as "the refund happened" would
            // otherwise report a second refund that never occurred.
            if (in_array($from, self::$terminal_states, true)) {
                $this->ci->db->trans_rollback();
                return array('ok' => false, 'error' => 'Transaction is already '.$from, 'code' => 'TERMINAL');
            }
            if ($from === $new_status) {
                if ($this->ci->db->trans_status() === false || !$this->ci->db->trans_commit()) {
                    $this->ci->db->trans_rollback();
                    return array('ok' => false, 'error' => 'Transaction could not be committed', 'code' => 'DB_ERROR');
                }
                return array('ok' => true, 'transaction' => $tx, 'unchanged' => true);
            }
            // The generic recovery worker also uses this boundary. A number
            // purchase can have been accepted upstream even when the response
            // or the local write was lost; age alone is never proof of failure.
            // Staff may deliberately override after checking the vendor, but
            // an admin-triggered poll is NOT itself a goodwill refund.
            $manual_number_refund = false;
            if (($tx->service_domain ?? '') === 'NUMBER'
                && in_array($new_status, self::$refunding_states, true)
                && (!array_key_exists('refund', $opts) || $opts['refund'])) {
                $manual_number_refund = $source === 'ADMIN' && !empty($opts['number_manual_refund']);
                $this->ci->load->model(array('Virtual_number_model', 'Otp_message_model', 'Provider_model'));
                $number = $this->ci->Virtual_number_model->for_transaction($tx->id);
                $provider = !empty($tx->provider_id) ? $this->ci->Provider_model->find_by_id($tx->provider_id) : null;
                $extra = $number ? json_decode((string)($number->extra ?? ''), true) : null;
                $meta = json_decode((string)($tx->metadata ?? ''), true) ?: array();
                $hero = ($meta['provider_api_type'] ?? '') === 'HEROSMS'
                    || ($provider && strtoupper((string)$provider->api_type) === 'HEROSMS')
                    || (is_array($extra) && !empty($extra['reconciliation_required']));
                $dispatched = (!$number && $from !== 'PENDING')
                    || ($number && !empty($number->provider_order_id)) || !empty($tx->provider_reference)
                    || (is_array($extra) && !empty($extra['reconciliation_required']));
                if ($manual_number_refund) {
                    // A deliberate override must identify its actor and, when
                    // the provider is HeroSMS or missing, record a real review.
                    if (empty($opts['number_audit']['actor_id'])
                        || (($hero || !$provider) && (trim((string)$reason) === '' || empty($opts['number_vendor_checked'])))) {
                        $this->ci->db->trans_rollback();
                        return array('ok' => false, 'error' => 'Record the staff review and check the vendor before refunding', 'code' => 'RECONCILIATION_REQUIRED');
                    }
                } else {
                    if (is_array($extra) && !empty($extra['inbox_unconfirmed'])) {
                        $this->ci->db->trans_rollback();
                        return array('ok' => false, 'error' => 'The vendor inbox needs staff review before refunding', 'code' => 'RECONCILIATION_REQUIRED');
                    }
                    if ($from === 'SUCCESSFUL' || ($number && ((int)$number->sms_count > 0
                        || $this->ci->Otp_message_model->count_for_number($number->id) > 0))) {
                        $this->ci->db->trans_rollback();
                        return array('ok' => false, 'error' => 'A delivered number requires an explicit staff refund', 'code' => 'HAS_CODE');
                    }
                    if (($hero || !$provider) && $dispatched && empty($opts['number_vendor_confirmed'])) {
                        $this->ci->db->trans_rollback();
                        return array('ok' => false, 'error' => 'Check the vendor purchase before refunding', 'code' => 'RECONCILIATION_REQUIRED');
                    }
                }
            }
            // Anything else already settled has had its money moved.
            // A settled purchase may only move to a refunding state — an admin
            // refund or cancellation. It must not go back to PROCESSING.
            if (in_array($from, self::$settled_states, true)
                && !in_array($new_status, self::$refunding_states, true)) {
                $this->ci->db->trans_rollback();
                return array('ok' => false,
                    'error' => 'A '.$from.' transaction can only be refunded or cancelled',
                    'code' => 'NOT_ALLOWED');
            }

            // Shared financial boundary: admin, recovery, exception and domain
            // callers must all obey the same Prestmit reconciliation policy.
            if ($tx->service_domain === 'GIFTCARD' && ($from !== 'PENDING' || !empty($tx->wallet_transaction_id))
                && in_array($new_status, self::$refunding_states, true)) {
                $blocked = $this->giftcard_refund_block($tx);
                if ($blocked !== null) {
                    $this->ci->db->trans_rollback();
                    return array('ok' => false, 'error' => $blocked, 'code' => 'RECONCILIATION_REQUIRED');
                }
            }

            $fields = array('status' => $new_status);
            if (in_array($new_status, self::$terminal_states, true)
                || in_array($new_status, self::$settled_states, true)) {
                $fields['completed_at'] = gmdate('Y-m-d H:i:s');
            }
            if ($reason !== null) $fields['failure_reason'] = substr($reason, 0, 255);

            $wants_refund = !array_key_exists('refund', $opts) || $opts['refund'];
            if (($tx->service_domain ?? '') === 'NUMBER' && !$wants_refund
                && in_array($new_status, self::$refunding_states, true)) {
                // A pre-charge failure may close without a refund, but an old
                // PENDING row can already have a debit, linked or otherwise.
                // Never strand a customer's money just because a caller used
                // refund=false; leave ambiguous history for staff review too.
                $charge = !empty($tx->wallet_transaction_id)
                    ? array('ok' => true, 'id' => $tx->wallet_transaction_id)
                    : (bccomp((string)$tx->amount, '0', 8) > 0
                        ? $this->find_unlinked_number_charge($tx) : array('ok' => true, 'id' => null));
                if (empty($charge['ok']) || !empty($charge['id'])) {
                    $this->ci->db->trans_rollback();
                    return array('ok' => false, 'error' => 'The wallet charge needs refund or staff review before closing', 'code' => 'RECONCILIATION_REQUIRED');
                }
            }
            if (($tx->service_domain ?? '') === 'NUMBER' && $wants_refund
                && in_array($new_status, self::$refunding_states, true)
                && empty($tx->wallet_transaction_id) && bccomp((string)$tx->amount, '0', 8) > 0) {
                // Older code could crash after a debit but before linking it.
                // Recover only an unambiguous matching ledger charge; never
                // claim "nothing was charged" merely because the link is null.
                $charge = $this->find_unlinked_number_charge($tx);
                if (empty($charge['ok'])) {
                    $this->ci->db->trans_rollback();
                    return array('ok' => false, 'error' => 'The wallet charge needs staff review before refunding', 'code' => 'RECONCILIATION_REQUIRED');
                }
                if (!empty($charge['id'])) {
                    $tx->wallet_transaction_id = $charge['id'];
                    $fields['wallet_transaction_id'] = $charge['id'];
                }
            }
            $refund_amount = null;
            $already = $this->money(isset($tx->refunded_amount) ? $tx->refunded_amount : '0');
            if ($wants_refund && in_array($new_status, self::$refunding_states, true)) {
                $charged = $this->money($tx->amount);
                $target  = isset($opts['amount']) ? $this->money($opts['amount']) : $charged;
                // Never refund more than was charged, in total.
                $remaining = bcsub($charged, $already, 8);
                if (bccomp($target, $remaining, 8) > 0) $target = $remaining;
                // No linked charge means there is no established debit to
                // reverse. For NUMBER, the legacy lookup above also checks
                // for an unlinked charge before treating it as unpaid.
                if (bccomp($target, '0', 8) > 0 && !empty($tx->wallet_transaction_id)) {
                    $refund_amount = $target;
                }
            }

            if ($refund_amount !== null) {
                $wallet = $this->ci->Wallet_model->for_user($tx->user_id);
                if (!$wallet) {
                    $this->ci->db->trans_rollback();
                    return array('ok' => false, 'error' => 'Wallet not found', 'code' => 'NO_WALLET');
                }
                $res = $this->ci->ledgerservice->refund(
                    $wallet->id, $refund_amount, self::REFERENCE_TYPE, $tx->id,
                    'stx:'.$tx->id.':refund:'.$new_status
                );
                if (empty($res['ok'])) {
                    $this->ci->db->trans_rollback();
                    return array('ok' => false,
                        'error' => $res['error'] ?? 'Refund ledger move failed',
                        'code' => 'REFUND_FAILED');
                }
                $fields['refunded_amount'] = bcadd($already, $refund_amount, 8);
            }

            // The lock above is authoritative; the compare-and-set is a final
            // guard against a driver or test double that cannot retain it.
            if (!$this->ci->Service_transaction_model->transition($tx->id, $from, $fields)) {
                $this->ci->db->trans_rollback();
                return array('ok' => false, 'error' => 'Transaction status changed concurrently', 'code' => 'CONFLICT');
            }
            $this->record_status($tx->id, $from, $new_status, $source, $reason);
            if (($tx->service_domain ?? '') === 'NUMBER' && isset($number) && $number) {
                if ($manual_number_refund) {
                    // This describes the panel's local closure, not an
                    // assertion that the upstream activation was cancelled.
                    if (!$this->ci->Virtual_number_model->update_fields($number->id, array('status' => 'REFUNDED'))) {
                        throw new RuntimeException('Could not close the refunded number.');
                    }
                } elseif (!empty($opts['number_vendor_confirmed']) && isset($opts['number_reservation_state'])) {
                    $reservation_state = strtoupper((string)$opts['number_reservation_state']);
                    if (!in_array($reservation_state, array('CANCELLED', 'EXPIRED', 'BANNED', 'COMPLETED'), true)
                        || !$this->ci->Virtual_number_model->update_fields($number->id, array(
                            'status' => $reservation_state, 'released_at' => gmdate('Y-m-d H:i:s')))) {
                        throw new RuntimeException('Could not close the vendor-confirmed number.');
                    }
                }
            }
            // Coupon release is part of the same transaction as the successful
            // failure/refund. Unknown outcomes, partial refunds and completed
            // goodwill refunds keep their usage. No second release in execute().
            $meta = json_decode((string)($tx->metadata ?? ''), true) ?: array();
            $refunded_total = $fields['refunded_amount'] ?? $already;
            if (!empty($meta['coupon_code']) && in_array($from, array('PENDING', 'PROCESSING'), true)
                && in_array($new_status, self::$refunding_states, true)
                && ((empty($tx->wallet_transaction_id) && $from === 'PENDING')
                    || bccomp($refunded_total, $this->money($tx->amount), 8) >= 0)) {
                $this->ci->load->model('Coupon_model');
                foreach ($this->ci->Coupon_model->for_reference($tx->service_domain, $tx->public_id) as $redemption) {
                    if ((int)$redemption->user_id !== (int)$tx->user_id
                        || !$this->ci->Coupon_model->release_redemption($redemption->id, $redemption->coupon_id)) {
                        throw new RuntimeException('Could not release the purchase coupon.');
                    }
                }
            }

            if ($tx->service_domain === 'GIFTCARD' && in_array($new_status, self::$refunding_states, true)) {
                $this->ci->load->model('Giftcard_order_model');
                if (!$this->ci->Giftcard_order_model->update_for_transaction($tx->id, array('status' => 'FAILED'))) {
                    throw new RuntimeException('Could not close gift-card order.');
                }
            }
            if ($manual_number_refund) {
                // The audit and ledger reversal must commit together. A staff
                // override must not succeed without an attributable review.
                $audit = $opts['number_audit'];
                $this->ci->load->model('Audit_log_model');
                if (!$this->ci->Audit_log_model->record(
                    (int)$audit['actor_id'], 'numbers.refunded', 'service_transactions', (string)$tx->id,
                    array('status' => $from, 'refunded_amount' => $already),
                    array('status' => $new_status, 'refunded' => $refund_amount,
                          'reason' => $reason, 'vendor_checked' => !empty($opts['number_vendor_checked'])),
                    $audit['ip'] ?? null, $audit['user_agent'] ?? null, $audit['request_id'] ?? null
                )) throw new RuntimeException('Could not audit the number refund.');
            }

            if ($this->ci->db->trans_status() === false || !$this->ci->db->trans_commit()) {
                $this->ci->db->trans_rollback();
                return array('ok' => false, 'error' => 'Transaction could not be committed', 'code' => 'DB_ERROR');
            }

            $fresh = $this->ci->Service_transaction_model->find_by_id($tx->id);
            // Last step, after the commit, and never fatal: the money has
            // already moved. Until now a VTU top-up could fail, the charge
            // could be returned, and the customer would be told nothing at all
            // — they saw a purchase disappear and a balance change with no
            // explanation, which is what support tickets are made of.
            if ($refund_amount !== null) {
                $this->notify_refund($fresh, $refund_amount, $reason);
            }

            return array(
                'ok' => true,
                'transaction' => $fresh,
                'refunded' => $refund_amount,
            );
        } catch (Throwable $e) {
            $this->ci->db->trans_rollback();
            log_message('error', 'TransactionEngine transition failed: '.$e->getMessage());
            return array('ok' => false, 'error' => 'Transaction could not be updated', 'code' => 'DB_ERROR');
        }
    }

    /** Find an older debit whose link was lost, called under the transaction lock. */
    private function find_unlinked_number_charge($tx) {
        $wallet = $this->ci->Wallet_model->for_user($tx->user_id);
        if (!$wallet) return array('ok' => false);
        $charges = $this->ci->db->where('wallet_id', $wallet->id)
            ->where('reference_type', self::REFERENCE_TYPE)->where('reference_id', (string)$tx->id)
            ->where('type', 'ORDER_CHARGE')->where('direction', 'DEBIT')
            ->limit(2)->get('wallet_transactions')->result();
        if (count($charges) > 1) return array('ok' => false);
        if (!$charges) return array('ok' => true, 'id' => null);
        $charge = $charges[0];
        $base_amount = $charge->base_amount ?? null;
        if ($base_amount === null && strtoupper((string)$charge->currency) === marvy_base_currency()) {
            $base_amount = $charge->amount;
        }
        if ($base_amount === null || bccomp((string)$base_amount, (string)$tx->amount, 8) !== 0) {
            return array('ok' => false);
        }
        return array('ok' => true, 'id' => (int)$charge->id);
    }

    /** Called only with the service transaction row locked. */
    private function giftcard_refund_block($tx) {
        $this->ci->load->model(array('Provider_model', 'Giftcard_order_model', 'Giftcard_code_model'));
        $order = $this->ci->Giftcard_order_model->for_transaction($tx->id);
        $provider = $tx->provider_id ? $this->ci->Provider_model->find_by_id($tx->provider_id) : null;
        if (!$provider) return 'The gift-card provider identity is missing; reconcile before refunding.';
        $meta = json_decode((string)($tx->metadata ?? ''), true) ?: array();
        if (($meta['provider_api_type'] ?? '') === 'PRESTMIT'
            && ($provider->api_type !== 'PRESTMIT' || ($meta['provider_url'] ?? '') !== rtrim($provider->api_url, '/'))) {
            return 'Provider identity changed; restore its original environment before reconciliation.';
        }
        if (strtoupper($provider->api_type) !== 'PRESTMIT') return null;
        if ($order && ($order->status === 'DELIVERED'
            || $this->ci->Giftcard_code_model->count_for_order($order->id) > 0)) {
            return 'Issued gift-card codes cannot be refunded automatically.';
        }
        // A definitive pre-acceptance rejection has no provider reference.
        if ($order && $order->status === 'FAILED' && empty($tx->provider_reference)
            && empty($order->provider_order_id)) return null;
        $reference = $order && $order->provider_order_id ? $order->provider_order_id : $tx->provider_reference;
        if (!$reference) $reference = 'prestmit-pending:'.$tx->public_id;
        $this->ci->load->library('Provider_manager');
        $res = $this->ci->provider_manager->adapter($provider, 'GIFTCARD')->order_status($reference);
        return !empty($res['ok']) && in_array($res['status'] ?? '', array('FAILED', 'REFUNDED'), true)
            ? null : 'Prestmit has not confirmed failure or refund; this purchase requires reconciliation.';
    }

    /* -------------------------------------------------------------------- */

    /** Human wording for a domain, for the customer's inbox. */
    private static $domain_words = array(
        'VTU'         => 'top-up',
        'NUMBER'      => 'virtual number',
        'IDENTITY'    => 'identity check',
        'GIFTCARD'    => 'gift card',
        'EDUCATION'   => 'exam pin',
        'MARKETPLACE' => 'order',
    );

    /** Tell the customer their money came back, and why. */
    private function notify_refund($tx, $amount, $reason = null) {
        try {
            if (!$tx) return;
            $this->ci->load->library('NotificationService');
            if (!isset($this->ci->notificationservice)) return;

            $domain = strtoupper((string)$tx->service_domain);
            $what = self::$domain_words[$domain] ?? 'purchase';
            // Number transaction amounts are base-currency values even when the
            // customer's wallet is foreign; never label a base amount as USD.
            $display = $domain === 'NUMBER' ? marvy_money($amount) : marvy_money($amount, $tx->currency ?? null);
            $body = ucfirst($what).' '.$tx->public_id.' was not completed'
                  .($reason ? ' ('.$reason.')' : '').'. '
                  .$display.' has been returned to your wallet.';

            $this->ci->notificationservice->notify(
                (int)$tx->user_id, 'purchase.refunded', $body,
                array('reference' => $tx->public_id, 'url' => 'dashboard/history'),
                array('reference' => $tx->public_id, 'amount' => $display)
            );
        } catch (Throwable $e) {
            log_message('error', 'purchase refund notify failed: '.$e->getMessage());
        }
    }

    /** The wallet_transactions.id behind a LedgerService result. */
    private function resolve_wallet_tx_id(array $charge) {
        if (!empty($charge['tx']) && isset($charge['tx']->id)) {
            return (int)$charge['tx']->id;
        }
        if (!empty($charge['public_id'])) {
            $row = $this->ci->db->where('public_id', $charge['public_id'])
                                ->get('wallet_transactions')->row();
            if ($row) return (int)$row->id;
        }
        return null;
    }

    private function record_status($tx_id, $from, $to, $source, $reason = null) {
        $this->ci->Service_transaction_status_history_model->record($tx_id, $from, $to, $source, $reason);
    }

    private function money($v) {
        return number_format((float)$v, 8, '.', '');
    }

    private function fail_result($error, $code) {
        return array('ok' => false, 'error' => $error, 'code' => $code);
    }
}
