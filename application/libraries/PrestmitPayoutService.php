<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * PrestmitPayoutService — the only code that moves money OUT through Prestmit.
 *
 * Two kinds of payout share one state machine (table prestmit_payouts):
 *
 *   CUSTOMER  A gift-card sale settled as a bank obligation. It is queued
 *             when the sale settles — DUE when payable, HELD when not — and
 *             money is NEVER credited to a wallet, so the deposit wallet is
 *             never debited and stays non-withdrawable (migration 018 /
 *             EarningsPayoutIsolationTest).
 *   TREASURY  The business moving its own partner NAIRA balance (fees and
 *             margin) to one of its bank accounts registered on Prestmit.
 *
 *   DUE ──send──▶ SENDING ──accepted──▶ PROCESSING ──COMPLETED──▶ PAID
 *    ▲               │ refused (4xx)        └──REJECTED──▶ RETURNED (customer) / FAILED (treasury)
 *    └───────────────┘ (customer; treasury → FAILED)
 *   HELD ──release_hold (one named verified account)──▶ DUE
 *   HELD/DUE/RETURNED ──▶ MANUAL_PAID (staff records a bank transfer)   any open ──▶ MANUAL_PAID
 *   PAID/MANUAL_PAID also move the sale itself to PAID (never a wallet).
 *
 * Rules that make this safe:
 *  - A payout pays only the bank account captured for it. When that account
 *    is gone the payout is HELD; releasing the hold names a verified account
 *    of the SAME customer explicitly — never a silent substitution.
 *  - The Prestmit account PIN and 2FA code are typed by a staff member for
 *    every send. They are never stored, logged, audited or returned.
 *  - DUE → SENDING is an audited compare-and-set COMMITTED before the single
 *    HTTP request. Concurrent clicks cannot both send. Nothing retries a send.
 *  - A timeout/5xx/ambiguous answer leaves the row SENDING. It is only ever
 *    looked up in history, never re-sent. Staff may release it only after
 *    confirming in the Prestmit console that no payout exists.
 *  - Amounts are whole naira (Prestmit's documented integer, ₦1,000 minimum).
 *    A provider amount that differs from ours is never marked PAID.
 *  - Treasury transfers cannot spend money still owed to customers.
 */
class PrestmitPayoutService {
    const MINIMUM = '1000';
    /** States in which a customer is still owed money (HELD included: treasury must not spend it). */
    const OWED = array('DUE', 'SENDING', 'PROCESSING', 'RETURNED', 'HELD');

    private $ci;

    public function __construct() {
        $this->ci =& get_instance();
        $this->ci->load->model(array('Prestmit_payout_model', 'Payout_bank_account_model', 'Provider_model',
            'Audit_log_model', 'Giftcard_sale_model'));
        $this->ci->load->library(array('Provider_manager', 'EncryptionService', 'LedgerService'));
        require_once __DIR__.'/PrestmitAdapter.php';
    }

    /** Migration 047 has been applied (tables and giftcard_sales columns exist). */
    public function schema_ready() {
        return $this->ci->Giftcard_sale_model->payout_schema_ready();
    }
    /** Configuration prerequisites only; this is not a provider or transfer health check. */
    public function customer_availability() {
        $this->ci->load->library('GiftcardPayoutControl');
        $checks = array(
            'payout_schema' => (bool)$this->schema_ready(),
            'environment' => (bool)$this->ci->giftcardpayoutcontrol->master_enabled(),
            'dashboard' => (bool)$this->ci->giftcardpayoutcontrol->configured(),
            'selling' => $this->ci->config->item('prestmit_sell_enabled') === true,
            'provider_id' => (int)$this->ci->config->item('prestmit_sell_provider_id') > 0,
        );
        return array('enabled' => !in_array(false, $checks, true), 'checks' => $checks);
    }
    public function customer_enabled() {
        return $this->customer_availability()['enabled'];
    }
    public function treasury_enabled() {
        return $this->schema_ready() && $this->ci->config->item('prestmit_treasury_payouts_enabled') === true;
    }

    /** Whole naira at or above the Prestmit minimum, or null. Truncates kobo. */
    public static function whole_naira($amount) {
        $amount = (string)$amount;
        if (!preg_match('/^[0-9]{1,12}(\.[0-9]{1,8})?$/D', $amount)) return null;
        $whole = bcadd($amount, '0', 0);
        return bccomp($whole, self::MINIMUM, 0) >= 0 ? bcadd($whole, '0', 8) : null;
    }

    /* ================================================================== */
    /* Customer payout accounts                                            */
    /* ================================================================== */

    public function banks() {
        if (!$this->customer_enabled()) return $this->err('Bank payouts are not enabled.');
        $provider = $this->sell_provider();
        if (!$provider) return $this->err('The payout provider is unavailable.');
        return $this->adapter($provider)->nigerian_banks();
    }

    public function active_account($user_id) {
        if (!$this->schema_ready()) return null;
        return $this->ci->Payout_bank_account_model->active_for_user($user_id);
    }

    /** Register and verify the customer's payout account with Prestmit. */
    public function save_account($user, $bank_id, $account_number) {
        if (!$user || !$this->customer_enabled() || marvy_base_currency() !== 'NGN') return $this->err('Bank payouts are not available.');
        $bank_id = is_scalar($bank_id) ? trim((string)$bank_id) : '';
        $account_number = is_scalar($account_number) ? preg_replace('/\s+/', '', (string)$account_number) : '';
        if (!preg_match('/^[1-9][0-9]{0,9}$/D', $bank_id) || !preg_match('/^[0-9]{10}$/D', $account_number)) {
            return $this->err('Choose your bank and enter your 10-digit NUBAN account number.');
        }
        if ($this->ci->Payout_bank_account_model->recent_count($user->id, gmdate('Y-m-d H:i:s', time() - 86400)) >= 3) {
            return $this->err('You can change your payout account at most three times a day. Please contact support.');
        }
        $fingerprint = hash_hmac('sha256', 'nuban:'.$account_number, EncryptionService::resolve_key());
        // Proceeds are only paid to the seller's own account: one real account
        // cannot collect for several customers (mule / stolen-card pattern).
        if ($this->ci->Payout_bank_account_model->fingerprint_used_by_other($fingerprint, $user->id)) {
            return $this->err('This bank account is already linked to another customer. Please contact support.');
        }
        $provider = $this->sell_provider();
        if (!$provider) return $this->err('The payout provider is unavailable.');
        $adapter = $this->adapter($provider);
        $banks = $adapter->nigerian_banks();
        if (empty($banks['ok'])) return $this->err('The bank list is unavailable right now. Please try again later.');
        $bank = null;
        foreach ($banks['banks'] as $candidate) {
            if ($candidate['id'] === $bank_id && $candidate['available']) $bank = $candidate;
        }
        if (!$bank) return $this->err('Choose an available bank from the list.');

        $public_id = marvy_public_id();
        $verified = $adapter->create_bank_account($bank_id, $account_number, $public_id);
        if (empty($verified['ok'])) {
            // Already registered on the partner profile (an earlier attempt, or
            // another customer paying the same real account): reuse it.
            $verified = $adapter->find_bank_account($account_number);
            if (empty($verified['ok']) || empty($verified['found'])) {
                return $this->err('Prestmit could not verify this account. Check the bank and account number.');
            }
        }
        if (!in_array($verified['status'], array('ACTIVE', ''), true)) return $this->err('This bank account is not active for payouts.');
        if ($verified['account_name'] === '') return $this->err('Prestmit did not resolve an account name, so this account cannot receive payouts.');

        $now = gmdate('Y-m-d H:i:s');
        $this->ci->load->library('BankVerificationService');
        try {
            if (!$this->ci->db->trans_begin()) throw new RuntimeException('Transaction unavailable');
            if (!$this->ci->db->query('SELECT * FROM users WHERE id = ? FOR UPDATE', array((int)$user->id))->row()) throw new RuntimeException('User not found');
            $row = $this->ci->Payout_bank_account_model->create(array(
                'public_id' => $public_id, 'user_id' => (int)$user->id, 'provider_id' => (int)$provider->id,
                'bank_code' => $bank_id, 'bank_name' => mb_substr($bank['name'], 0, 120),
                'account_last4' => substr($account_number, -4),
                'account_number_encrypted' => $this->ci->encryptionservice->encrypt($account_number),
                'account_fingerprint' => $fingerprint,
                'verified_name' => mb_substr($verified['account_name'], 0, 160),
                'provider_bank_account_id' => $verified['id'], 'status' => 'VERIFIED',
                'created_at' => $now, 'updated_at' => $now,
            ));
            if (!$row || !$this->ci->Payout_bank_account_model->retire_others($user->id, $row->id)
                || !$this->ci->bankverificationservice->reset_after_save((int)$user->id, 'PROVIDER', (int)$row->id)) {
                throw new RuntimeException('Could not save payout account');
            }
            if (!$this->ci->Audit_log_model->record((int)$user->id, 'payout.bank_account.verified', 'payout_bank_accounts',
                $row->public_id, null, array('bank' => $row->bank_name, 'last4' => $row->account_last4))
                || !$this->ci->db->trans_status() || !$this->ci->db->trans_commit()) throw new RuntimeException('Could not audit payout account');
        } catch (Throwable $e) {
            try { $this->ci->db->trans_rollback(); } catch (Throwable $ignored) {}
            return $this->err('Could not save the payout account.');
        }
        $this->ci->bankverificationservice->notify_super_admins_after_save((int)$user->id);
        return array('ok' => true, 'account' => $row);
    }

    /* ================================================================== */
    /* Gift-card sale settlement (called inside the sale's transaction)    */
    /* ================================================================== */

    /**
     * Create the ONE bank obligation for a settled gift-card sale — always a
     * row: DUE when it is payable (captured account usable, at least
     * ₦1,000), HELD otherwise with the reason recorded. The account captured
     * at quote is bound as given; a later account is NEVER substituted and a
     * wallet is NEVER credited. Throws if the queue write fails so the
     * caller's settlement rolls back as a whole.
     */
    public function queue_for_sale($sale, $net) {
        if (($sale->payout_method ?? 'BANK') !== 'BANK' || !$this->sell_provider_for($sale)) {
            throw new RuntimeException('Settled sale is not bound to this provider as a bank payout.');
        }
        $existing = $this->ci->Prestmit_payout_model->for_sale($sale->id);
        if ($existing) return array('queued' => true, 'status' => $existing->status,
            'amount' => $existing->amount, 'payout' => $existing, 'reason' => $existing->last_error);

        // Whole naira; kobo stays with the business. No ₦1,000 floor here —
        // smaller payouts become HELD instead of disappearing into a wallet.
        $amount = bcadd((string)$net, '0', 0);
        // Account saves and administrator reviews take this same owner lock.
        // The caller owns the settlement transaction and holds it to commit.
        if (!$this->ci->db->query('SELECT * FROM users WHERE id = ? FOR UPDATE', array((int)$sale->user_id))->row()) {
            throw new RuntimeException('Payout account owner is unavailable.');
        }
        $account = !empty($sale->payout_bank_account_id)
            ? $this->ci->Payout_bank_account_model->find((int)$sale->payout_bank_account_id) : null;
        $usable = $this->usable_account($account, $sale);
        $reason = null;
        if (!$usable) $reason = $account ? 'account_unusable' : 'account_missing';
        elseif (bccomp($amount, self::MINIMUM, 0) < 0) $reason = 'below_minimum';

        $now = gmdate('Y-m-d H:i:s');
        // The captured account is bound to the obligation even when it is no
        // longer usable: it stays the account of record (never substituted),
        // while last_error explains why the payout is held.
        $captured = $account !== null;
        $row = $this->ci->Prestmit_payout_model->create(array(
            'public_id' => marvy_public_id(), 'kind' => 'CUSTOMER',
            'provider_id' => (int)$sale->provider_id, 'provider_url' => $sale->provider_url,
            'user_id' => (int)$sale->user_id, 'giftcard_sale_id' => (int)$sale->id,
            'bank_account_id' => $captured ? (int)$account->id : null,
            'provider_bank_account_id' => $captured ? (string)$account->provider_bank_account_id : '',
            'bank_label' => $captured
                ? mb_substr($account->bank_name.' •••• '.$account->account_last4, 0, 160)
                : 'Pending a verified payout account',
            'amount' => bcadd($amount, '0', 8), 'currency' => $sale->currency,
            'status' => $reason ? 'HELD' : 'DUE', 'attempts' => 0,
            'last_error' => $reason ? self::hold_reason_text($reason) : null,
            'created_at' => $now, 'updated_at' => $now,
        ));
        if (!$row) throw new RuntimeException('Bank payout could not be queued.');
        return array('queued' => true, 'status' => $row->status, 'amount' => $row->amount,
            'payout' => $row, 'reason' => $reason);
    }

    /** Human wording for a hold reason code — shown to staff on the payout row. */
    public static function hold_reason_text($reason) {
        switch ($reason) {
            case 'below_minimum':
                return 'Below the ₦1,000 minimum for an automatic transfer. Record the bank transfer manually, or release the hold once the payout qualifies.';
            case 'account_unusable':
                return 'The payout account captured for this sale is no longer usable. Release the hold to a verified account of this customer.';
            default:
                return 'No usable payout account was captured for this sale. Release the hold to a verified account of this customer.';
        }
    }

    private function usable_account($account, $sale) {
        if (!$account || $account->status !== 'VERIFIED' || (int)$account->user_id !== (int)$sale->user_id
            || (int)$account->provider_id !== (int)$sale->provider_id || (string)$account->provider_bank_account_id === '') return false;
        $this->ci->load->library('BankVerificationService');
        // Provider resolution is not administrator approval. Require the
        // current, exact destination and its latest VERIFY history event.
        return $this->ci->bankverificationservice->verified_binding((int)$sale->user_id, (int)$account->id) !== null;
    }

    /* ================================================================== */
    /* Treasury                                                            */
    /* ================================================================== */

    /** A Prestmit NGN provider usable for treasury transfers in this environment. */
    public function treasury_provider($public_id) {
        if (!is_string($public_id) || $public_id === '') return null;
        $p = $this->ci->Provider_model->find_by_public_id($public_id);
        return $p && $p->api_type === 'PRESTMIT' && $p->currency === 'NGN'
            && PrestmitAdapter::valid_url($p->api_url) && PrestmitAdapter::environment_allows_url($p->api_url) ? $p : null;
    }

    /** Live data for the treasury transfer form: active accounts, balance, customer reserve. */
    public function treasury_form($provider, $actor_id) {
        if (!$this->treasury_enabled() || $provider->status !== 'ACTIVE') return array('ok' => false, 'error' => null);
        if (!$this->ci->Audit_log_model->record((int)$actor_id, 'prestmit.payouts.viewed', 'providers', $provider->public_id)) {
            return $this->err('Access could not be audited.');
        }
        $adapter = $this->adapter($provider);
        $wallet = $adapter->fiat_wallet();
        $banks = $adapter->bank_accounts(1);
        if (empty($wallet['ok']) || empty($banks['ok'])) return $this->err('Prestmit balance or bank accounts are unavailable. No transfer can be made right now.');
        $owed = $this->ci->Prestmit_payout_model->owed_total($provider->id);
        $available = bcsub($wallet['reported_balance'], $owed, 8);
        $accounts = array_values(array_filter($banks['items'], function ($b) { return strtoupper((string)$b['status']) === 'ACTIVE'; }));
        return array('ok' => true, 'balance' => $wallet['reported_balance'], 'owed' => $owed,
            'available' => bccomp($available, '0', 8) > 0 ? $available : '0.00000000', 'accounts' => $accounts);
    }

    /** Create and immediately send a TREASURY payout. */
    public function create_treasury($provider_public_id, $actor_id, array $input) {
        if (!$this->treasury_enabled()) return $this->err('Treasury transfers are disabled (PRESTMIT_TREASURY_PAYOUTS_ENABLED).');
        if ((int)$actor_id <= 0) return $this->err('Staff authentication is required.');
        $provider = $this->treasury_provider($provider_public_id);
        if (!$provider || $provider->status !== 'ACTIVE') return $this->err('Select an ACTIVE NGN Prestmit provider in this environment.');
        $amount = is_scalar($input['amount'] ?? null) ? trim((string)$input['amount']) : '';
        $bank_id = is_scalar($input['bank_account_id'] ?? null) ? trim((string)$input['bank_account_id']) : '';
        if (!preg_match('/^[1-9][0-9]{3,9}$/D', $amount)) return $this->err('Enter a whole-naira amount of at least ₦1,000 (no kobo).');
        if (!preg_match('/^[0-9]{1,20}$/D', $bank_id)) return $this->err('Choose a destination bank account.');
        if ((string)($input['confirm'] ?? '') !== '1') return $this->err('Tick the confirmation box to authorise this transfer.');
        $secrets = $this->secrets($input['pin'] ?? null, $input['two_fa'] ?? null);
        if (!$secrets) return $this->err('Enter the Prestmit account PIN (4–8 digits) and, if enabled, the 6-digit 2FA code.');
        if ($this->ci->Prestmit_payout_model->recent_count('TREASURY', $actor_id, gmdate('Y-m-d H:i:s', time() - 3600)) >= 5) {
            return $this->err('Hourly treasury transfer limit reached. Try again later.');
        }
        // Serialise per provider: two staff must not both pass the balance check.
        $lock = 'marvy-prestmit-treasury-'.(int)$provider->id;
        // CI returns FALSE (or throws) when the database lacks GET_LOCK: fail closed.
        $toggle = property_exists($this->ci->db, 'db_debug');
        $prev_debug = $toggle ? $this->ci->db->db_debug : null;
        if ($toggle) $this->ci->db->db_debug = false;
        try { $got = $this->ci->db->query('SELECT GET_LOCK(?, 5) AS got', array($lock)); }
        catch (Throwable $e) { $got = false; }
        finally { if ($toggle) $this->ci->db->db_debug = $prev_debug; }
        $got = $got ? $got->row() : null;
        if (!$got || (int)$got->got !== 1) return $this->err('Another treasury transfer is in progress. Try again in a moment.');
        try {
            return $this->treasury_locked($provider, $actor_id, $amount, $bank_id, $secrets);
        } finally {
            try { $this->ci->db->query('SELECT RELEASE_LOCK(?) AS released', array($lock)); } catch (Throwable $ignored) {}
        }
    }

    private function treasury_locked($provider, $actor_id, $amount, $bank_id, array $secrets) {
        $adapter = $this->adapter($provider);
        $account = $adapter->bank_account($bank_id);
        if (empty($account['ok'])) return $this->err('Prestmit bank accounts are unavailable. No transfer was attempted.');
        if (empty($account['found']) || strtoupper((string)$account['account']['status']) !== 'ACTIVE') {
            return $this->err('Choose an ACTIVE bank account registered on your Prestmit profile.');
        }
        $wallet = $adapter->fiat_wallet();
        if (empty($wallet['ok'])) return $this->err('The partner balance is unavailable. No transfer was attempted.');
        $owed = $this->ci->Prestmit_payout_model->owed_total($provider->id);
        $available = bcsub($wallet['reported_balance'], $owed, 8);
        if (bccomp($amount, $available, 8) > 0) {
            return $this->err('That is more than the partner balance available after '.marvy_money($owed, 'NGN')
                .' still owed to customers.');
        }
        $row = null;
        $now = gmdate('Y-m-d H:i:s');
        $saved = $this->transact(function () use (&$row, $provider, $account, $amount, $actor_id, $now) {
            $row = $this->ci->Prestmit_payout_model->create(array(
                'public_id' => marvy_public_id(), 'kind' => 'TREASURY',
                'provider_id' => (int)$provider->id, 'provider_url' => rtrim($provider->api_url, '/'),
                'provider_bank_account_id' => $account['account']['id'],
                'bank_label' => mb_substr(trim($account['account']['bank'].' '.$account['account']['account_masked']), 0, 160),
                'amount' => bcadd($amount, '0', 8), 'currency' => 'NGN', 'status' => 'DUE', 'attempts' => 0,
                'created_by_id' => (int)$actor_id, 'created_at' => $now, 'updated_at' => $now,
            ));
            return $row && $this->audit($actor_id, 'prestmit.payout.created', $row->id, array('kind' => 'TREASURY', 'amount' => $row->amount));
        });
        if (!$saved || !$row) return $this->err('The transfer could not be recorded and audited. No transfer was attempted.');
        return $this->send_row($row->id, $actor_id, $secrets);
    }

    /* ================================================================== */
    /* Sending and reconciliation                                          */
    /* ================================================================== */

    /** Staff send of a DUE customer payout. */
    public function send($id, $actor_id, $pin, $two_fa, $confirm = null) {
        if (!$this->customer_enabled()) return $this->err('Bank payouts are disabled by the environment or administrator.');
        if ((int)$actor_id <= 0) return $this->err('Staff authentication is required.');
        $row = $this->ci->Prestmit_payout_model->find($id);
        if (!$row || $row->kind !== 'CUSTOMER') return $this->err('Payout not found.');
        if ($row->status !== 'DUE') return $this->err('Only a DUE payout can be sent.');
        if ((string)$confirm !== '1') return $this->err('Tick the confirmation box after checking the account name.');
        $secrets = $this->secrets($pin, $two_fa);
        if (!$secrets) return $this->err('Enter the Prestmit account PIN (4–8 digits) and, if enabled, the 6-digit 2FA code.');
        return $this->send_row($row->id, $actor_id, $secrets);
    }

    private function send_row($id, $actor_id, array $secrets) {
        $row = $this->ci->Prestmit_payout_model->find($id);
        if (!$row || $row->status !== 'DUE') return $this->err('Only a DUE payout can be sent.');
        $provider = $this->provider_for_row($row, true);
        if (!$provider) return $this->err('The provider no longer matches this payout (inactive, changed URL or currency). Nothing was sent.');
        $whole = self::whole_naira($row->amount);
        if ($whole === null || bccomp($whole, (string)$row->amount, 8) !== 0) return $this->err('Payout amount must be whole naira of at least ₦1,000.');
        $attempt = (int)$row->attempts + 1;
        $key = $row->public_id.'-'.$attempt;
        $claimed = $this->transact(function () use ($row, $attempt, $key, $actor_id) {
            if ($row->kind === 'CUSTOMER') {
                $this->ci->load->library('GiftcardPayoutControl');
                if (!$this->ci->giftcardpayoutcontrol->enabled(true)) return false;
                // Saving an account and reviewing it use the same owner lock.
                // A formerly approved destination must never be sent after
                // revocation, replacement or provider-account tampering.
                if (!$this->ci->db->query('SELECT * FROM users WHERE id = ? FOR UPDATE', array((int)$row->user_id))->row()) return false;
                $sale = !empty($row->giftcard_sale_id) ? $this->ci->Giftcard_sale_model->private_row((int)$row->giftcard_sale_id) : null;
                $account = !empty($row->bank_account_id) ? $this->ci->Payout_bank_account_model->find((int)$row->bank_account_id) : null;
                if (!$sale || (int)$sale->user_id !== (int)$row->user_id || (int)$sale->provider_id !== (int)$row->provider_id
                    || !$this->usable_account($account, $sale)
                    || (string)$account->provider_bank_account_id !== (string)$row->provider_bank_account_id) return false;
            }
            return $this->ci->Prestmit_payout_model->change($row->id, 'DUE', array('status' => 'SENDING',
                    'attempts' => $attempt, 'request_key' => $key, 'sent_by_id' => (int)$actor_id,
                    'sent_at' => gmdate('Y-m-d H:i:s'), 'last_error' => null,
                    'provider_payout_id' => null, 'provider_status' => null), array('attempts' => (int)$row->attempts))
                && $this->audit($actor_id, 'prestmit.payout.dispatched', $row->id,
                    array('kind' => $row->kind, 'amount' => $row->amount, 'attempt' => $attempt));
        });
        if (!$claimed) return $this->err('The payout could not be claimed and audited. Nothing was sent; check its status before retrying.');

        // The audited claim is committed. From here on, any doubt means "may
        // have been paid": never return this row to DUE automatically.
        try {
            $res = $this->adapter($provider)->payout_create(array('bank_account_id' => $row->provider_bank_account_id,
                'amount' => bcadd($row->amount, '0', 0), 'pin' => $secrets['pin'], 'two_fa' => $secrets['two_fa'],
                'reference' => $key, 'narration' => 'Payout '.$row->public_id));
        } catch (Throwable $e) {
            log_message('error', 'Prestmit payout requires reconciliation: '.(int)$row->id);
            $res = array('ok' => false, 'uncertain' => true);
        }
        $secrets = null;

        if (!empty($res['ok'])) {
            $fields = array('status' => 'PROCESSING', 'provider_payout_id' => $res['id'],
                'provider_status' => mb_substr($res['status'] ?: 'PENDING', 0, 32));
            if ($res['amount'] !== null && bccomp($res['amount'], (string)$row->amount, 8) !== 0) {
                $fields['last_error'] = 'Prestmit echoed a different amount ('.$res['amount'].'). It will not be marked paid automatically.';
            }
            $this->ci->Prestmit_payout_model->change($row->id, 'SENDING', $fields);
            return array('ok' => true, 'status' => 'PROCESSING');
        }
        if (empty($res['uncertain'])) {
            // A definitive 4xx refusal (wrong PIN/2FA, validation, balance):
            // Prestmit created nothing, so the payout may be tried again.
            $to = $row->kind === 'CUSTOMER' ? 'DUE' : 'FAILED';
            $this->transact(function () use ($row, $to, $actor_id) {
                return $this->ci->Prestmit_payout_model->change($row->id, 'SENDING', array('status' => $to,
                        'last_error' => 'Prestmit refused the request (check PIN/2FA, bank account and balance). No money moved.'))
                    && $this->audit($actor_id, 'prestmit.payout.refused', $row->id, array('status' => $to));
            });
            return $this->err('Prestmit refused the payout. Check the PIN, 2FA code, bank account and partner balance. No money moved.');
        }
        $this->ci->Prestmit_payout_model->change($row->id, 'SENDING', array(
            'last_error' => 'Uncertain provider response. Reconcile before taking any other action.'));
        return array('ok' => true, 'uncertain' => true, 'status' => 'SENDING');
    }

    /** Look an in-flight payout up in Prestmit history and apply its status. */
    public function reconcile($id, $actor_id = null) {
        $row = $this->ci->Prestmit_payout_model->find($id);
        if (!$row) return $this->err('Payout not found.');
        if (!in_array($row->status, Prestmit_payout_model::IN_FLIGHT, true)) return array('ok' => true, 'duplicate' => true);
        $this->ci->Prestmit_payout_model->touch_checked($row->id);
        $provider = $this->provider_for_row($row, false);
        if (!$provider) return $this->err('The provider no longer matches this payout.');
        $res = $this->adapter($provider)->payout_lookup($row->provider_payout_id ?: null, $row->request_key);
        if (empty($res['ok'])) return $this->err('Prestmit history is unavailable or ambiguous. The payout is unchanged.');
        if (empty($res['found'])) return array('ok' => true, 'found' => false, 'status' => $row->status);
        if ($res['bank_account_id'] !== '' && $res['bank_account_id'] !== (string)$row->provider_bank_account_id) {
            $this->ci->Prestmit_payout_model->change($row->id, Prestmit_payout_model::IN_FLIGHT,
                array('last_error' => 'Prestmit history shows a different bank account. Resolve manually.'));
            return $this->err('Prestmit history shows a different bank account for this payout. Resolve manually.');
        }
        $status = $res['status'];
        $amount_ok = $res['amount'] !== null && bccomp($res['amount'], (string)$row->amount, 8) === 0;
        $fields = array('provider_payout_id' => $res['id'] !== '' ? $res['id'] : $row->provider_payout_id, 'provider_status' => mb_substr($status, 0, 32),
            'last_checked_at' => gmdate('Y-m-d H:i:s'), 'status' => 'PROCESSING');
        if (in_array($status, array('COMPLETED', 'SUCCESSFUL', 'SUCCESS', 'PAID'), true)) {
            if ($amount_ok) {
                $fields['status'] = 'PAID'; $fields['completed_at'] = gmdate('Y-m-d H:i:s'); $fields['last_error'] = null;
            } else {
                $fields['last_error'] = 'Prestmit completed a different amount ('.($res['amount'] ?? 'unknown').'). Resolve manually.';
            }
        } elseif (in_array($status, array('REJECTED', 'FAILED', 'CANCELLED', 'DECLINED', 'REVERSED'), true)) {
            $fields['status'] = $row->kind === 'CUSTOMER' ? 'RETURNED' : 'FAILED';
            $fields['last_error'] = 'Prestmit rejected this payout; the funds return to the partner wallet.';
        }
        $ok = $this->transact(function () use ($row, $fields, $actor_id) {
            if (!$this->ci->Prestmit_payout_model->change($row->id, Prestmit_payout_model::IN_FLIGHT, $fields)) return false;
            if (!$this->audit($actor_id, 'prestmit.payout.reconciled', $row->id,
                    array('status' => $fields['status'], 'provider_status' => $fields['provider_status']))) return false;
            // Confirmed transfer: the sale itself ends as PAID (never a wallet).
            if (($fields['status'] ?? '') === 'PAID') return $this->mark_sale_paid($row, $actor_id);
            return true;
        });
        if (!$ok) return $this->err('The payout status could not be saved. Please retry.');
        if (in_array($fields['status'], array('PAID', 'RETURNED'), true)) $this->notify_customer($row->id, $fields['status']);
        return array('ok' => true, 'found' => true, 'status' => $fields['status']);
    }

    public function reconcile_open($limit = 25) {
        $processed = 0; $failed = 0;
        // Before migration 047 there is nothing to reconcile, and querying the
        // missing table must not break the gift-card settlement cron.
        if (!$this->schema_ready()) return array('processed' => 0, 'failed' => 0);
        foreach ($this->ci->Prestmit_payout_model->open($limit) as $row) {
            try { $res = $this->reconcile($row->id); }
            catch (Throwable $e) { $res = array('ok' => false); }
            $processed++; if (empty($res['ok'])) $failed++;
        }
        return array('processed' => $processed, 'failed' => $failed);
    }

    /* ================================================================== */
    /* Staff resolutions                                                   */
    /* ================================================================== */

    /** Record a payout made outside Prestmit (or confirmed with Prestmit support). Moves no money. */
    public function mark_manual($id, $actor_id, $reference) {
        $reference = is_scalar($reference) ? trim((string)$reference) : '';
        if (!preg_match('/^[A-Za-z0-9 ._\/:#-]{3,128}$/D', $reference)) return $this->err('Enter the bank transfer reference (3–128 characters).');
        $row = $this->ci->Prestmit_payout_model->find($id);
        if (!$row) return $this->err('Payout not found.');
        $ok = $this->transact(function () use ($row, $reference, $actor_id) {
            if (!$this->ci->Prestmit_payout_model->change($row->id, self::OWED, array('status' => 'MANUAL_PAID',
                    'manual_reference' => $reference, 'completed_at' => gmdate('Y-m-d H:i:s'),
                    'last_error' => null))) return false;
            if (!$this->audit($actor_id, 'prestmit.payout.manual_paid', $row->id, array('from' => $row->status))) return false;
            // The money left the business: the sale ends as PAID, never as a
            // wallet credit. Legacy rows (pre-047 / WALLET_CREDITED) are
            // untouched because their sale is no longer BANK_PAYOUT/HELD.
            return $this->mark_sale_paid($row, $actor_id);
        });
        if (!$ok) return $this->err('Only an open payout can be marked paid.');
        $this->notify_customer($row->id, 'PAID');
        return array('ok' => true);
    }

    /**
     * Release a HELD customer payout into the transfer queue — explicitly, to
     * one named verified account of the SAME customer. When the captured
     * account is unusable the staff choice is the audited decision of record:
     * never a silent substitution and never a wallet credit. The sale returns
     * to BANK_PAYOUT inside the same transaction.
     */
    public function resolve_hold($id, $actor_id, array $input) {
        if (!$this->schema_ready()) return $this->err('Bank payouts need the database upgrade (migration 047).');
        $row = $this->ci->Prestmit_payout_model->find($id);
        if (!$row || $row->kind !== 'CUSTOMER') return $this->err('Payout not found.');
        if ($row->status !== 'HELD') return $this->err('Only a HELD payout can be released.');
        $sale = !empty($row->giftcard_sale_id) ? $this->ci->Giftcard_sale_model->private_row((int)$row->giftcard_sale_id) : null;
        if (!$sale || (int)$sale->user_id !== (int)$row->user_id) return $this->err('The sale for this payout is missing; resolve it manually.');
        if (bccomp((string)$row->amount, self::MINIMUM, 0) < 0) {
            return $this->err('This payout is below the ₦1,000 minimum for an automatic transfer. Record the bank transfer manually instead.');
        }
        $account = !empty($row->bank_account_id) ? $this->ci->Payout_bank_account_model->find((int)$row->bank_account_id) : null;
        $explicit = false;
        if (!$this->usable_account($account, $sale)) {
            // The captured account cannot be paid: staff must name a verified
            // account of this same customer. Never guess a replacement.
            $account = !empty($input['bank_account_id'])
                ? $this->ci->Payout_bank_account_model->find((int)$input['bank_account_id']) : null;
            $explicit = true;
            if (!$this->usable_account($account, $sale)) {
                return $this->err('Choose the verified payout bank account of this customer to release the hold.');
            }
        }
        $label = mb_substr($account->bank_name.' •••• '.$account->account_last4, 0, 160);
        $ok = $this->transact(function () use ($row, $sale, $account, $label, $explicit, $actor_id) {
            // Repeat under the owner lock: approval or account details may
            // have changed between the form submission and this transaction.
            if (!$this->ci->db->query('SELECT * FROM users WHERE id = ? FOR UPDATE', array((int)$sale->user_id))->row()) return false;
            $current = $this->ci->Payout_bank_account_model->find((int)$account->id);
            if (!$this->usable_account($current, $sale)
                || (string)$current->provider_bank_account_id !== (string)$account->provider_bank_account_id
                || (string)$current->bank_name !== (string)$account->bank_name
                || (string)$current->account_last4 !== (string)$account->account_last4) return false;
            if (!$this->ci->Prestmit_payout_model->change($row->id, 'HELD', array(
                    'status' => 'DUE',
                    'bank_account_id' => (int)$account->id,
                    'provider_bank_account_id' => (string)$account->provider_bank_account_id,
                    'bank_label' => $label, 'last_error' => null))) return false;
            if (!$this->audit($actor_id, 'prestmit.payout.hold_released', $row->id,
                    array('amount' => $row->amount, 'bank_account_id' => (int)$account->id,
                        'explicit_choice' => $explicit))) return false;
            if ($sale->status === 'HELD') {
                if (!$this->ci->Giftcard_sale_model->change($sale->id, 'HELD', array('status' => 'BANK_PAYOUT'))) return false;
                if (!$this->audit($actor_id, 'giftcard.sale.hold_released', $sale->id,
                        array('payout' => $row->public_id))) return false;
            }
            return true;
        });
        if (!$ok) return $this->err('The hold could not be released; check its status and try again.');
        // The seller is told their payout is queued (same wording as settlement).
        try {
            if (!class_exists('GiftcardNotifier', false)) require_once __DIR__.'/GiftcardNotifier.php';
            (new GiftcardNotifier())->sale($this->ci->Giftcard_sale_model->private_row($sale->id),
                'BANK_PAYOUT', $row->amount, $label);
        } catch (Throwable $e) {
            log_message('error', 'gift-card hold release notification failed: '.(int)$row->id);
        }
        return array('ok' => true);
    }

    /**
     * A customer payout whose money actually left ends its sale as PAID —
     * never as a wallet credit. Runs INSIDE the caller's transaction.
     * Returns false when the sale write fails (caller rolls back).
     */
    private function mark_sale_paid($row, $actor_id) {
        if (($row->kind ?? '') !== 'CUSTOMER' || empty($row->giftcard_sale_id)) return true;
        $sale = $this->ci->Giftcard_sale_model->private_row((int)$row->giftcard_sale_id);
        if (!$sale || (int)$sale->user_id !== (int)$row->user_id) return true;
        if (!in_array($sale->status, array('BANK_PAYOUT', 'HELD'), true)) return true;
        if (!$this->ci->Giftcard_sale_model->change($sale->id, $sale->status, array('status' => 'PAID'))) return false;
        return $this->audit($actor_id, 'giftcard.sale.paid', $sale->id,
            array('payout' => $row->public_id, 'amount' => $row->amount));
    }

    /** RETURNED → DUE after staff checked why Prestmit rejected it. */
    public function requeue($id, $actor_id) {
        $row = $this->ci->Prestmit_payout_model->find($id);
        if (!$row || $row->kind !== 'CUSTOMER') return $this->err('Payout not found.');
        $ok = $this->transact(function () use ($row, $actor_id) {
            return $this->ci->Prestmit_payout_model->change($row->id, 'RETURNED', array('status' => 'DUE', 'last_error' => null))
                && $this->audit($actor_id, 'prestmit.payout.requeued', $row->id);
        });
        return $ok ? array('ok' => true) : $this->err('Only a RETURNED payout can be queued again.');
    }

    /**
     * An uncertain SENDING payout that Prestmit history cannot find. Staff
     * must first confirm in the Prestmit console that no payout exists.
     */
    public function release($id, $actor_id, $confirm) {
        if ((string)$confirm !== '1') return $this->err('Confirm that you checked the Prestmit console first.');
        $row = $this->ci->Prestmit_payout_model->find($id);
        if (!$row) return $this->err('Payout not found.');
        if ($row->status !== 'SENDING' || $row->provider_payout_id !== null
            || ($row->sent_at !== null && $row->sent_at > gmdate('Y-m-d H:i:s', time() - 900))) {
            return $this->err('Only a SENDING payout without a Prestmit id, at least 15 minutes old, can be released.');
        }
        $to = $row->kind === 'CUSTOMER' ? 'DUE' : 'FAILED';
        $ok = $this->transact(function () use ($row, $to, $actor_id) {
            return $this->ci->Prestmit_payout_model->change($row->id, 'SENDING', array('status' => $to,
                    'last_error' => 'Released after staff confirmed no Prestmit payout exists.'),
                    array('request_key' => $row->request_key))
                && $this->audit($actor_id, 'prestmit.payout.released', $row->id, array('status' => $to));
        });
        return $ok ? array('ok' => true) : $this->err('The payout changed; check its status.');
    }

    /* ================================================================== */
    /* Views                                                               */
    /* ================================================================== */

    /** Customer payout rows with their customer, sale and account for staff. */
    public function customer_listing($page = 1) {
        if (!$this->schema_ready()) return array('rows' => array(), 'users' => array(), 'sales' => array(),
            'accounts' => array(), 'user_accounts' => array(), 'total' => 0);
        $rows = $this->ci->Prestmit_payout_model->listing('CUSTOMER', $page);
        $user_ids = array(); $sale_ids = array(); $account_ids = array();
        foreach ($rows as $r) { $user_ids[] = (int)$r->user_id; $sale_ids[] = (int)$r->giftcard_sale_id; $account_ids[] = (int)$r->bank_account_id; }
        $users = array(); $sales = array();
        if ($user_ids) foreach ($this->ci->db->select('id, username, email, first_name, last_name')->where_in('id', array_unique($user_ids))->get('users')->result() as $u) $users[(int)$u->id] = $u;
        if ($sale_ids) foreach ($this->ci->db->select('id, public_id, card_name, face_value')->where_in('id', array_unique($sale_ids))->get('giftcard_sales')->result() as $s) $sales[(int)$s->id] = $s;
        // HELD rows need the customer's verified accounts on screen so staff
        // can release the hold to one named account (public fields only).
        $held_user_ids = array();
        foreach ($rows as $r) if ($r->status === 'HELD') $held_user_ids[] = (int)$r->user_id;
        $held_accounts = array();
        if ($held_user_ids) {
            $query = $this->ci->Payout_bank_account_model->db->select(Payout_bank_account_model::PUBLIC_FIELDS)
                ->where_in('user_id', array_unique($held_user_ids))->where('status', 'VERIFIED')
                ->order_by('id', 'ASC')->get('payout_bank_accounts');
            foreach ($query ? $query->result() : array() as $a) $held_accounts[(int)$a->user_id][] = $a;
        }
        return array('rows' => $rows, 'users' => $users, 'sales' => $sales,
            'accounts' => $this->ci->Payout_bank_account_model->find_many($account_ids),
            'user_accounts' => $held_accounts,
            'total' => $this->ci->Prestmit_payout_model->count_listing('CUSTOMER'));
    }

    /* ================================================================== */
    /* Internals                                                           */
    /* ================================================================== */

    private function secrets($pin, $two_fa) {
        $pin = is_scalar($pin) ? trim((string)$pin) : '';
        $two_fa = is_scalar($two_fa) ? trim((string)$two_fa) : '';
        if ($two_fa === '') $two_fa = '000000';
        if (!preg_match('/^[0-9]{4,8}$/D', $pin) || !preg_match('/^[0-9]{6}$/D', $two_fa)) return null;
        return array('pin' => $pin, 'two_fa' => $two_fa);
    }
    private function sell_provider() {
        $p = $this->ci->Provider_model->find_by_id((int)$this->ci->config->item('prestmit_sell_provider_id'));
        return $p && $p->api_type === 'PRESTMIT' && $p->status === 'ACTIVE' && $p->currency === 'NGN'
            && PrestmitAdapter::valid_url($p->api_url) ? $p : null;
    }
    private function sell_provider_for($sale) {
        $p = $this->ci->Provider_model->find_by_id($sale->provider_id);
        return $p && $p->api_type === 'PRESTMIT' && $p->currency === 'NGN' && $sale->currency === 'NGN'
            && rtrim($p->api_url, '/') === $sale->provider_url ? $p : null;
    }
    private function provider_for_row($row, $active) {
        $p = $this->ci->Provider_model->find_by_id($row->provider_id);
        return $p && $p->api_type === 'PRESTMIT' && $p->currency === $row->currency && $row->currency === 'NGN'
            && rtrim($p->api_url, '/') === $row->provider_url && PrestmitAdapter::valid_url($p->api_url)
            && PrestmitAdapter::environment_allows_url($p->api_url) && (!$active || $p->status === 'ACTIVE') ? $p : null;
    }
    private function adapter($p) { return $this->ci->provider_manager->adapter($p, Provider_manager::FAMILY_GIFTCARD); }
    /** Local writes and their audit commit together, never around HTTP. */
    private function transact(callable $write) {
        if (!$this->ci->db->trans_begin()) return false;
        try {
            if (!$write()) throw new RuntimeException('Write refused.');
            if (!$this->ci->db->trans_status()) throw new RuntimeException('Transaction failed.');
            if (!$this->ci->db->trans_commit()) throw new RuntimeException('Commit failed.');
            return true;
        } catch (Throwable $e) {
            try { $this->ci->db->trans_rollback(); } catch (Throwable $ignored) {}
            return false;
        }
    }
    private function audit($actor, $action, $id, $safe = null) {
        if (!$this->ci->Audit_log_model->record($actor ? (int)$actor : null, $action, 'prestmit_payouts', (string)$id, null, $safe)) {
            throw new RuntimeException('Payout audit could not be saved.');
        }
        return true;
    }
    private function err($message) { return array('ok' => false, 'error' => $message); }

    /** Tell the seller about a committed customer-payout outcome. Never throws. */
    private function notify_customer($payout_id, $outcome) {
        try {
            $row = $this->ci->Prestmit_payout_model->find($payout_id);
            if (!$row || $row->kind !== 'CUSTOMER') return;
            $sale = !empty($row->giftcard_sale_id) ? $this->ci->Giftcard_sale_model->private_row($row->giftcard_sale_id) : null;
            if (!class_exists('GiftcardNotifier', false)) require_once __DIR__.'/GiftcardNotifier.php';
            (new GiftcardNotifier())->payout($row, $outcome, $sale->public_id ?? null);
        } catch (Throwable $e) {
            log_message('error', 'gift-card payout notification failed: '.(int)$payout_id);
        }
    }
}
