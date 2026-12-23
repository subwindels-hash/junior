<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * WalletTransferService — customer-to-customer wallet transfers (the panel's
 * native "Wallet Transfer" service, directive §14).
 *
 * Two different things are both called a transfer at StandardVTU, and this
 * class is only one of them:
 *
 *   - `POST /api/transfer` moves money out of the OPERATOR's StandardVTU
 *     vendor wallet to another StandardVTU account. That is the super-admin
 *     tool on /admin/standardvtu (StandardVtuNgAdapter::order()) and is
 *     deliberately never exposed to customers: it spends vendor float, not a
 *     panel wallet.
 *   - THIS service moves money between two panel customers' wallets. The
 *     recipient is identified exactly as the directive/documented endpoint
 *     describe — username, email or phone — but the money never leaves the
 *     panel ledger, so no vendor wallet is involved and no StandardVTU
 *     account needs to exist for either side.
 *
 * Money movement is LedgerService::transfer(): one locked database
 * transaction debiting the sender and crediting the recipient, with the
 * paired double entry. This service owns everything around it — recipient
 * resolution and validation, the service_transactions record every other
 * domain writes (so transfers appear in history and in the admin queues),
 * idempotency, status history and the recipient notification.
 *
 * Amounts are denominated in the panel BASE currency, the same convention
 * as every other charge in the panel; a foreign-currency wallet is moved by
 * its converted amount at the rate pinned on its ledger row.
 */
class WalletTransferService {

    const DOMAIN = 'WALLET';
    const TYPE   = 'TRANSFER';

    /** Documented narration limit (StandardVtuNgTools 'transfer'). */
    const NARRATION_MAX = 128;

    private $ci;

    public function __construct() {
        $this->ci =& get_instance();
        $this->ci->load->model(array(
            'User_model', 'Wallet_model',
            'Service_transaction_model', 'Service_transaction_status_history_model',
        ));
        $this->ci->load->library(array('LedgerService', 'TransactionEngine', 'NotificationService'));
    }

    /**
     * Resolve a recipient identifier for display before any money moves.
     *
     * The read-only counterpart of transfer(): the customer-facing lookup
     * returns only the username and display name — never the email address
     * or phone number the identifier may have matched on.
     *
     * @return array{ok:bool,username?:string,name?:string,error?:string,code?:string}
     */
    public function find_recipient($identifier, $sender_id = null) {
        $resolved = $this->resolve_recipient($identifier, $sender_id);
        if (empty($resolved['ok'])) return $resolved;
        $user = $resolved['user'];
        return array(
            'ok'       => true,
            'username' => (string)$user->username,
            'name'     => $this->display_name($user),
        );
    }

    /**
     * Send money from one customer's wallet to another's.
     *
     * @param object|int $sender  the sending user
     * @param array $input recipient (username|email|phone), amount (base
     *                     currency), narration?, idempotency_key?, source?
     * @return array{ok:bool,transaction?:object,duplicate?:bool,
     *               balance_after?:string,error?:string,code?:string}
     */
    public function transfer($sender, array $input) {
        $sender_id = is_object($sender) ? (int)$sender->id : (int)$sender;
        if ($sender_id <= 0) {
            return $this->err('You must be signed in to send money', 'NO_USER');
        }

        $amount_raw = trim((string)($input['amount'] ?? ''));
        if (!preg_match('/^\d+(\.\d{1,8})?$/', $amount_raw)) {
            return $this->err('Enter a valid amount', 'BAD_AMOUNT');
        }
        $amount = bcadd($amount_raw, '0', 8);
        if (bccomp($amount, '0', 8) <= 0) {
            return $this->err('Enter an amount greater than zero', 'BAD_AMOUNT');
        }

        $narration = trim((string)($input['narration'] ?? ''));
        if ($this->text_len($narration) > self::NARRATION_MAX) {
            return $this->err('Narration must be '.self::NARRATION_MAX.' characters or fewer', 'BAD_NARRATION');
        }

        $resolved = $this->resolve_recipient($input['recipient'] ?? '', $sender_id);
        if (empty($resolved['ok'])) return $resolved;
        $recipient = $resolved['user'];

        $idem = isset($input['idempotency_key']) && (string)$input['idempotency_key'] !== ''
            ? (string)$input['idempotency_key'] : null;
        if ($idem) {
            $existing = $this->ci->Service_transaction_model->find_by_idempotency_key($idem);
            if ($existing && (int)$existing->user_id === $sender_id) {
                return array('ok' => true, 'duplicate' => true, 'transaction' => $existing,
                    'amount' => (string)$existing->amount,
                    'currency' => (string)$existing->currency);
            }
            if ($existing) {
                return $this->err('That transfer was already sent', 'DUPLICATE_KEY');
            }
        }

        $from_wallet = $this->ci->Wallet_model->for_user($sender_id);
        $to_wallet   = $this->ci->Wallet_model->for_user((int)$recipient->id);
        if (!$from_wallet || !$to_wallet) {
            return $this->err('Wallet not found', 'NO_WALLET');
        }

        // The durable record first — the same record-first order
        // TransactionEngine uses — so a transfer is always attributable,
        // in history and in the admin queues, whatever happens next.
        $public_id = marvy_public_id();
        $metadata = array(
            'recipient_user_id'   => (int)$recipient->id,
            'recipient_username'  => (string)$recipient->username,
            'recipient_name'      => $this->display_name($recipient),
        );
        if ($narration !== '') $metadata['narration'] = $narration;

        $tx_id = $this->ci->Service_transaction_model->create(array(
            'public_id'       => $public_id,
            'user_id'         => $sender_id,
            'service_domain'  => self::DOMAIN,
            'service_type'    => self::TYPE,
            'status'          => 'PENDING',
            'amount'          => $amount,
            'currency'        => marvy_base_currency(),
            'idempotency_key' => $idem,
            'source'          => isset($input['source']) ? (string)$input['source'] : 'WEB',
            'metadata'        => json_encode($metadata),
            'created_at'      => gmdate('Y-m-d H:i:s'),
        ));
        if (!$tx_id) {
            return $this->err('Could not record the transfer. Nothing was sent.', 'CREATE_FAILED');
        }
        $this->ci->Service_transaction_status_history_model->record($tx_id, null, 'PENDING', 'SYSTEM');

        // The atomic paired movement. Both legs commit or neither does, so
        // from here the only outcomes are "moved" (closed SUCCESSFUL below)
        // and "nothing moved" (closed FAILED, nothing to refund).
        $res = $this->ci->ledgerservice->transfer(
            (int)$from_wallet->id, (int)$to_wallet->id, $amount,
            TransactionEngine::REFERENCE_TYPE, (string)$tx_id,
            $idem ?: $public_id,
            array_merge($metadata, array('service_transaction_public_id' => $public_id))
        );

        if (empty($res['ok'])) {
            $code = (string)($res['error'] ?? 'TRANSFER_FAILED');
            $message = $this->failure_message($code, $res);
            $this->ci->transactionengine->transition(
                $tx_id, 'FAILED', 'SYSTEM', $message, array('refund' => false));
            return $this->err($message, $code);
        }

        // Money has moved; close the record through the same transition the
        // engine uses for every other domain, so status history and any
        // later refund stay uniform.
        if (!empty($res['out_tx_id'])) {
            $this->ci->Service_transaction_model->update_fields($tx_id, array(
                'wallet_transaction_id' => (int)$res['out_tx_id'],
            ));
        }
        $this->ci->transactionengine->transition($tx_id, 'PROCESSING', 'SYSTEM', null, array('refund' => false));
        $closed = $this->ci->transactionengine->transition($tx_id, 'SUCCESSFUL', 'SYSTEM');
        if (empty($closed['ok'])) {
            // The money moved and the ledger is right; a bookkeeping hiccup
            // must never be reported to the customer as a failed transfer.
            log_message('error', 'wallet transfer '.$tx_id.' moved money but could not be closed SUCCESSFUL');
        }

        $tx = $this->ci->Service_transaction_model->find_by_id($tx_id);

        $this->notify_recipient($sender, $recipient, $amount, $public_id);

        return array(
            'ok'             => true,
            'duplicate'      => !empty($res['duplicate']),
            'transaction'    => $tx,
            'amount'         => $amount,
            'currency'       => marvy_base_currency(),
            'balance_after'  => $res['from_balance_after'] ?? null,
            'balance_currency' => $res['from_currency'] ?? null,
            'recipient_username' => (string)$recipient->username,
            'recipient_name' => $this->display_name($recipient),
        );
    }

    /* ------------------------------ internals --------------------------- */

    /**
     * The account behind a username, email or phone identifier, with the
     * sender-side guards every transfer needs: it must exist, it must not
     * be the sender, and it must be able to receive money.
     *
     * @return array{ok:bool,user?:object,error?:string,code?:string}
     */
    private function resolve_recipient($identifier, $sender_id = null) {
        $identifier = trim((string)$identifier);
        if ($identifier === '' || $this->text_len($identifier) > 254) {
            return $this->err('Enter a recipient username, email or phone number', 'BAD_RECIPIENT');
        }

        $user = $this->ci->User_model->find_by_identifier($identifier);
        if (!$user && preg_match('/^\+?[\d\s\-()]{7,20}$/', $identifier)) {
            $user = $this->ci->User_model->find_by_phone($identifier);
        }
        if (!$user) {
            return $this->err('No account found for that username, email or phone number', 'NOT_FOUND');
        }
        if ($sender_id !== null && (int)$user->id === (int)$sender_id) {
            return $this->err('You cannot send money to yourself', 'SELF_TRANSFER');
        }
        if (isset($user->status) && strcasecmp((string)$user->status, 'ACTIVE') !== 0) {
            return $this->err('That account cannot receive wallet transfers right now', 'RECIPIENT_INACTIVE');
        }
        return array('ok' => true, 'user' => $user);
    }

    private function notify_recipient($sender, $recipient, $amount, $public_id) {
        try {
            if (!isset($this->ci->notificationservice)) {
                $this->ci->load->library('NotificationService');
            }
            $sender_label = is_object($sender) && !empty($sender->username)
                ? (string)$sender->username : 'Another customer';
            $this->ci->notificationservice->notify(
                (int)$recipient->id,
                'wallet.transfer_received',
                $sender_label.' sent you '.marvy_money($amount, marvy_base_currency()).' by wallet transfer.',
                array('reference' => $public_id, 'sender_username' => $sender_label)
            );
        } catch (Throwable $e) {
            // The money has moved; a notification failure must never turn a
            // completed transfer into a reported failure. The credit is in
            // the recipient's ledger and transactions page regardless.
            log_message('error', 'wallet transfer notification failed: '.$e->getMessage());
        }
    }

    private function failure_message($code, array $res) {
        switch ($code) {
            case 'INSUFFICIENT_BALANCE':
                return 'Insufficient wallet balance';
            case 'CURRENCY_UNAVAILABLE':
                return !empty($res['error_detail']) ? (string)$res['error_detail']
                    : 'This wallet currency has no exchange rate configured';
            case 'WALLET_NOT_FOUND':
                return 'Wallet not found';
            default:
                return 'This transfer could not be completed. Nothing was sent.';
        }
    }

    private function display_name($user) {
        $name = trim(((string)($user->first_name ?? '')).' '.((string)($user->last_name ?? '')));
        return $name !== '' ? $name : (string)($user->username ?? '');
    }

    private function text_len($value) {
        return function_exists('mb_strlen') ? mb_strlen((string)$value, 'UTF-8') : strlen((string)$value);
    }

    private function err($message, $code) {
        return array('ok' => false, 'error' => $message, 'code' => $code);
    }
}
