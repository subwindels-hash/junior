<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * PayoutService — controlled withdrawal of *earnings*.
 *
 * ## What this can and cannot pay out
 *
 * Only the earnings ledger. It never touches `wallets`. Deposited funds stay
 * non-withdrawable (migration 018), because a balance you can top up and then
 * cash out makes the platform a money transmitter. Earnings are different: they
 * are money the platform owes the user for referrals and campaigns, and paying
 * that is ordinary commission settlement.
 *
 * The separation is structural. `reserve()` selects rows from `earnings` with
 * `status = AVAILABLE`; there is no code path from a payout request to a wallet
 * balance, so this cannot be broken by forgetting a check.
 *
 * ## Locking, not decrementing
 *
 * Requesting a payout does not subtract from a number. It flips specific
 * earning rows from AVAILABLE to LOCKED and stamps them with the request id.
 * Two concurrent requests therefore cannot both spend the same earning: the
 * compare-and-set on each row means the second finds nothing left to lock.
 * A rejected request flips the same rows back.
 *
 * ## Nothing pays automatically
 *
 * `mark_paid()` requires a human-supplied payout reference. Fundsvera documents
 * no disbursement endpoint, so the money leaves through the operator's own bank
 * and the reference is recorded here for audit. A request never settles itself.
 */
class PayoutService {

    const STATUS_REQUESTED = 'REQUESTED';
    const STATUS_APPROVED  = 'APPROVED';
    const STATUS_REJECTED  = 'REJECTED';
    const STATUS_PAID      = 'PAID';
    const STATUS_CANCELLED = 'CANCELLED';

    /** Where the money can go. */
    const METHODS = array('BANK_TRANSFER', 'WALLET_CREDIT');

    private $ci;
    /** Cached answer to "has migration 052 been applied?" (null = not asked yet). */
    private $bank_details_columns = null;

    public function __construct() {
        $this->ci =& get_instance();
        $this->ci->load->model(array('Payout_request_model', 'Earning_model', 'Setting_model'));
        $this->ci->load->library(array('EarningsService', 'LedgerService'));
    }

    /* ------------------------------------------------------------------ */

    /**
     * Request a payout of available earnings.
     *
     * @return array{ok:bool, payout?:object, error?:string, code?:string}
     */
    public function request($user, array $input) {
        if (!$user) return $this->err('NO_USER', 'Sign in first.');

        $method = strtoupper(trim((string)($input['method'] ?? 'BANK_TRANSFER')));
        if (!in_array($method, self::METHODS, true)) {
            return $this->err('BAD_METHOD', 'Choose a supported payout method.');
        }

        // Converting earnings into spending credit is always allowed: the money
        // stays inside the platform, so none of the cash-out controls apply.
        if ($method === 'BANK_TRANSFER' && !$this->ci->earningsservice->payouts_enabled()) {
            return $this->err('PAYOUTS_DISABLED',
                'Cash payouts are not currently open. You can still convert earnings into wallet credit.');
        }

        $amount = $this->normalise_amount($input['amount'] ?? null);
        if ($amount === null || bccomp($amount, '0', 8) <= 0) {
            return $this->err('BAD_AMOUNT', 'Enter an amount greater than zero.');
        }

        $min = $this->ci->earningsservice->min_payout();
        if ($method === 'BANK_TRANSFER' && bccomp($amount, $min, 8) < 0) {
            return $this->err('BELOW_MINIMUM',
                'The minimum payout is '.marvy_money($min).'.');
        }

        $balance = $this->ci->earningsservice->balance($user->id);
        if (bccomp($amount, $balance['available'], 8) > 0) {
            return $this->err('INSUFFICIENT',
                'You have '.marvy_money($balance['available']).' available.');
        }

        // One open request at a time. Without this a user could submit five
        // requests for their whole balance before any is reviewed.
        if ($this->ci->Payout_request_model->has_open($user->id)) {
            return $this->err('ALREADY_OPEN',
                'You already have a payout request awaiting review.');
        }

        $destination = null;
        $destination_name = null;
        if ($method === 'BANK_TRANSFER') {
            $bank = $this->bank_destination($user, $input);
            if (empty($bank['ok'])) return $bank;
            $destination = $bank['destination'];
            $destination_name = $bank['name'];
        }

        // Derived from the user and the amount within a short window, so a
        // double-submitted form does not create two requests.
        $idem = 'payout:'.$user->id.':'.$amount.':'.floor(time() / 60);
        $existing = $this->ci->Payout_request_model->by_idempotency_key($idem);
        if ($existing) {
            return array('ok' => true, 'duplicate' => true, 'payout' => $existing);
        }

        $this->ci->db->trans_start();

        $id = $this->ci->Payout_request_model->create(array(
            'user_id'          => (int)$user->id,
            'amount'           => $amount,
            'currency'         => marvy_base_currency(),
            'method'           => $method,
            'destination'      => $destination !== null ? mb_substr($destination, 0, 255) : null,
            'destination_name' => $destination_name !== null ? mb_substr($destination_name, 0, 160) : null,
            'status'           => self::STATUS_REQUESTED,
            'idempotency_key'  => $idem,
        ));

        $locked = $this->reserve($user->id, $amount, $id);
        if (!$locked['ok']) {
            $this->ci->db->trans_rollback();
            return $locked;
        }

        $this->ci->db->trans_complete();
        if ($this->ci->db->trans_status() === false) {
            return $this->err('REQUEST_FAILED', 'Could not create the payout request.');
        }

        $payout = $this->ci->Payout_request_model->find_by_id($id);

        // Wallet credit is not a cash payout and needs no human review — the
        // money never leaves the platform.
        if ($method === 'WALLET_CREDIT') {
            return $this->settle_as_wallet_credit($payout, $user);
        }

        $this->audit($user->id, 'payout.requested', $payout->public_id,
            array('amount' => $amount, 'method' => $method));

        return array('ok' => true, 'payout' => $payout);
    }

    /**
     * Lock enough AVAILABLE earnings to cover the amount.
     *
     * Oldest first, and each row is moved with a compare-and-set so two
     * concurrent requests cannot lock the same earning. Rows are locked whole;
     * when the last one overshoots the requested amount it is split so the
     * remainder stays available.
     */
    private function reserve($user_id, $amount, $payout_id) {
        $remaining = $amount;
        $rows = $this->ci->Earning_model->available_for_user($user_id);

        foreach ($rows as $row) {
            if (bccomp($remaining, '0', 8) <= 0) break;

            $row_amount = (string)$row->amount;

            if (bccomp($row_amount, $remaining, 8) > 0) {
                // Partially needed: split it so the unused part stays spendable.
                $keep = bcsub($row_amount, $remaining, 8);

                $moved = $this->ci->Earning_model->transition(
                    $row->id, 'AVAILABLE', 'LOCKED',
                    array('amount' => $remaining, 'payout_request_id' => (int)$payout_id)
                );
                if (!$moved) continue; // someone else took it; try the next row

                $this->ci->Earning_model->insert_row(array(
                    'public_id'       => marvy_public_id(),
                    'user_id'         => (int)$user_id,
                    'source'          => $row->source,
                    'amount'          => $keep,
                    'currency'        => $row->currency,
                    'status'          => 'AVAILABLE',
                    'description'     => 'Remainder of '.$row->public_id,
                    'idempotency_key' => 'split:'.$row->public_id.':'.$payout_id,
                    'available_at'    => $row->available_at,
                    'created_at'      => gmdate('Y-m-d H:i:s'),
                    'updated_at'      => gmdate('Y-m-d H:i:s'),
                ));

                $remaining = '0.00000000';
                break;
            }

            $moved = $this->ci->Earning_model->transition(
                $row->id, 'AVAILABLE', 'LOCKED',
                array('payout_request_id' => (int)$payout_id)
            );
            if ($moved) $remaining = bcsub($remaining, $row_amount, 8);
        }

        if (bccomp($remaining, '0', 8) > 0) {
            // Balance moved under us between the check and the lock.
            return $this->err('INSUFFICIENT',
                'Your available balance changed. Refresh and try again.');
        }
        return array('ok' => true);
    }

    /* ------------------------------------------------------------------ */
    /* Staff actions                                                       */
    /* ------------------------------------------------------------------ */

    public function approve($payout, $actor, $note = null) {
        if (!$payout) return $this->err('NO_PAYOUT', 'Unknown payout request.');

        $moved = $this->ci->Payout_request_model->transition(
            $payout->id, self::STATUS_REQUESTED, self::STATUS_APPROVED,
            array('reviewed_by_id' => (int)$actor->id,
                  'reviewed_at' => gmdate('Y-m-d H:i:s'),
                  'review_note' => $note ? mb_substr($note, 0, 500) : null)
        );
        if (!$moved) return $this->err('BAD_STATE', 'That request is no longer awaiting review.');

        $this->audit($actor->id, 'payout.approved', $payout->public_id, array('note' => $note));
        $this->notify($payout->user_id, 'Payout approved',
            'Your payout of '.marvy_money($payout->amount).' was approved and is being processed.');

        return array('ok' => true);
    }

    /** Reject and return the locked earnings to available. */
    public function reject($payout, $actor, $reason = null) {
        if (!$payout) return $this->err('NO_PAYOUT', 'Unknown payout request.');
        if ($payout->status === self::STATUS_PAID) {
            return $this->err('ALREADY_PAID', 'That payout has already been settled.');
        }

        $this->ci->db->trans_start();

        $moved = $this->ci->Payout_request_model->transition(
            $payout->id, $payout->status, self::STATUS_REJECTED,
            array('reviewed_by_id' => (int)$actor->id,
                  'reviewed_at' => gmdate('Y-m-d H:i:s'),
                  'review_note' => $reason ? mb_substr($reason, 0, 500) : null)
        );
        if (!$moved) {
            $this->ci->db->trans_rollback();
            return $this->err('BAD_STATE', 'That request could not be rejected.');
        }

        $this->release($payout->id);

        $this->ci->db->trans_complete();
        if ($this->ci->db->trans_status() === false) {
            return $this->err('REJECT_FAILED', 'Could not reject the request.');
        }

        $this->audit($actor->id, 'payout.rejected', $payout->public_id, array('reason' => $reason));
        $this->notify($payout->user_id, 'Payout rejected',
            'Your payout request was not approved'.($reason ? ': '.$reason : '.')
            .' The amount is available in your earnings again.');

        return array('ok' => true);
    }

    /**
     * Mark an approved payout as settled.
     *
     * Requires the reference of the transfer that actually happened. That is
     * the point: the panel is recording a payment made elsewhere, so without
     * the reference there is nothing tying the ledger to the bank.
     */
    public function mark_paid($payout, $actor, $reference) {
        if (!$payout) return $this->err('NO_PAYOUT', 'Unknown payout request.');

        $reference = trim((string)$reference);
        if ($reference === '') {
            return $this->err('NO_REFERENCE',
                'Record the bank or provider reference for the transfer you sent.');
        }

        $this->ci->db->trans_start();

        $moved = $this->ci->Payout_request_model->transition(
            $payout->id, self::STATUS_APPROVED, self::STATUS_PAID,
            array('payout_reference' => mb_substr($reference, 0, 160),
                  'paid_at' => gmdate('Y-m-d H:i:s'))
        );
        if (!$moved) {
            $this->ci->db->trans_rollback();
            return $this->err('BAD_STATE', 'Only an approved payout can be marked paid.');
        }

        // The locked earnings are now spent.
        foreach ($this->ci->Earning_model->for_payout($payout->id) as $earning) {
            $this->ci->Earning_model->transition($earning->id, 'LOCKED', 'PAID',
                array('paid_out_at' => gmdate('Y-m-d H:i:s')));
        }

        $this->ci->db->trans_complete();
        if ($this->ci->db->trans_status() === false) {
            return $this->err('PAY_FAILED', 'Could not record the payout.');
        }

        $this->audit($actor->id, 'payout.paid', $payout->public_id, array('reference' => $reference));
        $this->notify($payout->user_id, 'Payout sent',
            marvy_money($payout->amount).' has been sent. Reference: '.$reference);

        return array('ok' => true);
    }

    /** A user cancelling their own request before it is reviewed. */
    public function cancel($payout, $user) {
        if (!$payout) return $this->err('NO_PAYOUT', 'Unknown payout request.');
        if ((int)$payout->user_id !== (int)$user->id) return $this->err('FORBIDDEN', 'Not your request.');

        $this->ci->db->trans_start();
        $moved = $this->ci->Payout_request_model->transition(
            $payout->id, self::STATUS_REQUESTED, self::STATUS_CANCELLED
        );
        if (!$moved) {
            $this->ci->db->trans_rollback();
            return $this->err('BAD_STATE', 'That request can no longer be cancelled.');
        }
        $this->release($payout->id);
        $this->ci->db->trans_complete();

        return array('ok' => true);
    }

    /* ------------------------------------------------------------------ */

    /** Return locked earnings to AVAILABLE. */
    private function release($payout_id) {
        foreach ($this->ci->Earning_model->for_payout($payout_id) as $earning) {
            $this->ci->Earning_model->transition($earning->id, 'LOCKED', 'AVAILABLE',
                array('payout_request_id' => null));
        }
    }

    /**
     * Settle a payout as spendable wallet credit.
     *
     * Goes through LedgerService like every other wallet movement, so the
     * double-entry ledger stays balanced and this shows up in the normal
     * transaction history rather than as a mystery balance change.
     */
    private function settle_as_wallet_credit($payout, $user) {
        $this->ci->load->model('Wallet_model');
        $wallet = $this->ci->Wallet_model->for_user($user->id);
        if (!$wallet) return $this->err('NO_WALLET', 'No wallet for this account.');

        $this->ci->db->trans_start();

        $credit = $this->ci->ledgerservice->credit(
            $wallet->id, (string)$payout->amount, 'EARNINGS_CONVERSION',
            'PayoutRequest', $payout->public_id,
            'payout:credit:'.$payout->public_id,
            array('source' => 'earnings')
        );
        if (empty($credit['ok'])) {
            $this->ci->db->trans_rollback();
            return $this->err('CREDIT_FAILED', $credit['error'] ?? 'Could not credit the wallet.');
        }

        $this->ci->Payout_request_model->transition(
            $payout->id, self::STATUS_REQUESTED, self::STATUS_PAID,
            array('payout_reference' => 'WALLET-'.$payout->public_id,
                  'paid_at' => gmdate('Y-m-d H:i:s'))
        );
        foreach ($this->ci->Earning_model->for_payout($payout->id) as $earning) {
            $this->ci->Earning_model->transition($earning->id, 'LOCKED', 'PAID',
                array('paid_out_at' => gmdate('Y-m-d H:i:s')));
        }

        $this->ci->db->trans_complete();
        if ($this->ci->db->trans_status() === false) {
            return $this->err('CREDIT_FAILED', 'Could not convert the earnings.');
        }

        $this->notify($user->id, 'Earnings converted',
            marvy_money($payout->amount).' was added to your wallet balance.');

        return array('ok' => true, 'payout' => $this->ci->Payout_request_model->find_by_id($payout->id),
                     'converted' => true);
    }

    /**
     * Where a cash payout goes.
     *
     * Free-text "bank and account number" boxes produced payouts to mistyped
     * or someone else's account, which staff then paid by hand. So:
     *
     *  1. A customer with a bank account already verified for gift-card
     *     payouts (the bank confirmed the holder's name) is paid there.
     *  2. Where that verification is available but they have not used it, a
     *     verified account is required — they add one on the Earnings page.
     *  3. Only where no verification service is connected do we accept typed
     *     details, and then only a bank name, a valid 10-digit NUBAN and the
     *     account holder's name, labelled "not verified" for staff.
     *
     * The destination ends with the account number so the masked admin list
     * (first 6 … last 4 characters) shows the last four digits.
     *
     * @return array{ok:bool, destination?:string, name?:string, verified?:bool}
     */
    public function bank_destination($user, array $input) {
        $verification = $this->payout_accounts($user->id);
        if ($verification && $verification['account']) {
            $a = $verification['account'];
            return array('ok' => true, 'verified' => true,
                'destination' => $a['bank_name'].' '.$a['number'],
                'name' => $a['verified_name'].' — name verified by the bank');
        }
        if ($verification && $verification['available']) {
            return $this->err('NO_VERIFIED_ACCOUNT',
                'Add and verify your bank account on the Earnings page first. We confirm the account name with your bank before any payout.');
        }

        $bank_name = trim(preg_replace('/\s+/u', ' ', (string)($input['bank_name'] ?? '')));
        $number = preg_replace('/\s+/', '', (string)($input['account_number'] ?? ''));
        // Older clients (and the JSON API) send one "destination" string such
        // as "GTBank 0123456789": split it rather than store it unchecked.
        if ($bank_name === '' && $number === '') {
            $legacy = trim((string)($input['destination'] ?? ''));
            if (preg_match('/^(.*?)[\s,:;#-]*([0-9]{10})\s*$/u', $legacy, $m)) {
                $bank_name = trim($m[1]);
                $number = $m[2];
            } elseif ($legacy !== '') {
                return $this->err('BAD_ACCOUNT', 'Enter your bank name and a 10-digit account number.');
            }
        }
        $holder = trim(preg_replace('/\s+/u', ' ', (string)(trim((string)($input['account_name'] ?? '')) !== '' ? $input['account_name'] : ($input['destination_name'] ?? ''))));
        if ($bank_name === '' && $number === '' && $holder === '') {
            // Nothing typed on the form: use the account the customer saved on
            // the Payout account page, so a withdrawal does not start with a
            // retype. It is still marked unverified — staff confirm the name.
            $saved = $this->bank_details($user->id);
            if (!empty($saved) && !empty($saved['number'])) {
                return array('ok' => true, 'verified' => false,
                    'destination' => $saved['bank_name'].' '.$saved['number'],
                    'name' => $saved['account_name'].' — saved account, not verified, confirm the name with the bank before paying');
            }
        }
        if ($bank_name === '' && $number === '') {
            return $this->err('NO_DESTINATION', 'Enter the account the money should be sent to.');
        }
        if (mb_strlen($bank_name) < 2 || mb_strlen($bank_name) > 80) {
            return $this->err('BAD_BANK', 'Enter the name of your bank.');
        }
        if (!preg_match('/^[0-9]{10}$/D', $number)) {
            return $this->err('BAD_ACCOUNT', 'Enter your 10-digit NUBAN account number.');
        }
        if (mb_strlen($holder) < 3 || mb_strlen($holder) > 120 || !preg_match('/\pL/u', $holder)) {
            return $this->err('BAD_ACCOUNT_NAME', 'Enter the account name exactly as your bank shows it.');
        }
        return array('ok' => true, 'verified' => false,
            'destination' => $bank_name.' '.$number,
            'name' => $holder.' — not verified, confirm the name with the bank before paying');
    }

    /* ------------------------------------------------------------------ */
    /* The customer's own typed bank details (no verification rail)        */
    /* ------------------------------------------------------------------ */

    /**
     * Are the migration-052 columns present on this database?
     *
     * The page degrades to an explanation instead of a fatal error when a
     * deployment uploads the PHP before running the upgrade.
     */
    public function bank_details_supported() {
        if ($this->bank_details_columns !== null) return $this->bank_details_columns;
        $this->bank_details_columns = false;
        try {
            // field_data() rather than field_exists(): the same driver call the
            // migrations themselves use, so this works on every driver the
            // panel ships with.
            foreach ($this->ci->db->field_data('users') as $field) {
                if ($field->name === 'payout_bank_name') {
                    $this->bank_details_columns = true;
                    break;
                }
            }
        } catch (Throwable $e) {
            $this->bank_details_columns = false;
        }
        return $this->bank_details_columns;
    }

    /**
     * The bank account the customer typed themselves, or null.
     *
     * Unlike the verified rail this needs no partner account: it is the account
     * a human pays into after checking the holder name with the bank. The full
     * number is returned here because callers build a payout destination from
     * it; use bank_details_public() for anything a view or a log will touch.
     */
    public function bank_details($user_id) {
        if (!$this->bank_details_supported()) return null;
        try {
            $this->ci->load->model('User_model');
            $row = $this->ci->User_model->payout_details($user_id);
        } catch (Throwable $e) {
            log_message('error', 'payout bank details lookup failed: '.$e->getMessage());
            return null;
        }
        if (!$row || trim((string)$row->payout_bank_name) === '' || (string)$row->payout_account_last4 === '') return null;

        $number = null;
        if (!empty($row->payout_account_encrypted)) {
            try {
                $this->ci->load->library('EncryptionService');
                $plain = $this->ci->encryptionservice->open($row->payout_account_encrypted);
                if (is_string($plain) && preg_match('/^[0-9]{10}$/D', $plain)) $number = $plain;
            } catch (Throwable $e) {
                $number = null;
            }
        }
        return array(
            'bank_name'    => (string)$row->payout_bank_name,
            'last4'        => (string)$row->payout_account_last4,
            'account_name' => (string)$row->payout_account_name,
            'updated_at'   => $row->payout_details_updated_at,
            'number'       => $number,
        );
    }

    /** The same record without the account number. */
    public function bank_details_public($user_id) {
        $details = $this->bank_details($user_id);
        if (!$details) return null;
        $details['admin_verified'] = $this->matches_admin_bank_review((int)$user_id, 'TYPED', 0,
            $details['bank_name'], $details['number'], $details['account_name']);
        unset($details['number']);
        return $details;
    }

    /**
     * Save the customer's own bank details.
     *
     * No provider is called — these are typed details and a human confirms the
     * holder name with the bank before paying — so the only guarantees are the
     * ones the payout path itself enforces: a real 10-digit NUBAN, a bank name
     * and a plausible holder name. The number is encrypted at rest, and only
     * the last four digits are ever rendered.
     */
    public function save_bank_details($user, array $input) {
        if (!$user) return $this->err('NO_USER', 'Sign in first.');
        if (!$this->bank_details_supported()) {
            return $this->err('SCHEMA_MISSING',
                'Saving a bank account is not available yet on this installation. Ask the operator to run the database upgrade.');
        }

        $bank   = trim(preg_replace('/\s+/u', ' ', (string)($input['bank_name'] ?? '')));
        $number = preg_replace('/\s+/', '', (string)($input['account_number'] ?? ''));
        $holder = trim(preg_replace('/\s+/u', ' ', (string)($input['account_name'] ?? '')));

        if (mb_strlen($bank) < 2 || mb_strlen($bank) > 80) {
            return $this->err('BAD_BANK', 'Enter the name of your bank.');
        }
        if (!preg_match('/^[0-9]{10}$/D', $number)) {
            return $this->err('BAD_ACCOUNT', 'Enter your 10-digit NUBAN account number.');
        }
        if (mb_strlen($holder) < 3 || mb_strlen($holder) > 120 || !preg_match('/\pL/u', $holder)) {
            return $this->err('BAD_ACCOUNT_NAME', 'Enter the account name exactly as your bank shows it.');
        }

        $this->ci->load->library(array('EncryptionService', 'BankVerificationService'));
        $now = gmdate('Y-m-d H:i:s');
        try {
            if (!$this->ci->db->trans_begin()) throw new RuntimeException('Transaction unavailable');
            $owner = $this->ci->db->query('SELECT * FROM users WHERE id = ? FOR UPDATE', array((int)$user->id))->row();
            if (!$owner) throw new RuntimeException('User not found');
            $this->ci->load->model('User_model');
            $ok = $this->ci->User_model->set_payout_details((int)$user->id, array(
                'payout_bank_name'          => mb_substr($bank, 0, 120),
                'payout_account_last4'      => substr($number, -4),
                'payout_account_encrypted'  => $this->ci->encryptionservice->encrypt($number),
                'payout_account_name'       => mb_substr($holder, 0, 160),
                'payout_details_updated_at' => $now,
            ));
            if (!$ok || !$this->ci->bankverificationservice->reset_after_save((int)$user->id, 'TYPED')
                || !$this->ci->db->trans_status() || !$this->ci->db->trans_commit()) throw new RuntimeException('Save failed');
        } catch (Throwable $e) {
            try { $this->ci->db->trans_rollback(); } catch (Throwable $ignored) {}
            log_message('error', 'payout bank details save failed.');
            return $this->err('SAVE_FAILED', 'Could not save the bank account. Try again.');
        }

        try {
            $this->ci->load->model('Audit_log_model');
            $this->ci->Audit_log_model->record((int)$user->id, 'payout.bank_details.saved', 'users',
                (string)($user->public_id ?? $user->id), null,
                array('bank' => mb_substr($bank, 0, 120), 'last4' => substr($number, -4)));
        } catch (Throwable $e) {
            // The details are saved; a failed audit line must not undo that.
            log_message('error', 'payout bank details audit failed: '.$e->getMessage());
        }

        $this->ci->bankverificationservice->notify_super_admins_after_save((int)$user->id);
        return array('ok' => true, 'details' => $this->bank_details_public($user->id));
    }

    /**
     * The customer's verified payout account (shared with gift-card bank
     * payouts) and whether verification can be offered at all.
     *
     * @return array{available:bool, account:?array}|null  null when the
     *         feature is not installed (before migration 047)
     */
    public function payout_accounts($user_id) {
        try {
            $file = __DIR__.'/PrestmitPayoutService.php';
            if (!file_exists($file)) return null;
            $this->ci->load->library('PrestmitPayoutService');
            $svc = $this->ci->prestmitpayoutservice;
            if (!$svc->schema_ready()) return null;
            $out = array('available' => $svc->customer_enabled() && marvy_base_currency() === 'NGN', 'account' => null);
            $row = $svc->active_account((int)$user_id);
            if ($row) {
                $this->ci->load->library('EncryptionService');
                $number = $this->ci->Payout_bank_account_model->encrypted_number($row->id);
                $plain = $number !== null ? $this->ci->encryptionservice->open($number) : null;
                if (is_string($plain) && preg_match('/^[0-9]{10}$/D', $plain)) {
                    $out['account'] = array('id' => (int)$row->id, 'bank_name' => (string)$row->bank_name,
                        'last4' => (string)$row->account_last4, 'verified_name' => (string)$row->verified_name,
                        'number' => $plain,
                        'admin_verified' => $this->matches_admin_bank_review((int)$user_id, 'PROVIDER', (int)$row->id,
                            (string)$row->bank_name, $plain, (string)$row->verified_name));
                }
            }
            return $out;
        } catch (Throwable $e) {
            log_message('error', 'payout account lookup failed: '.$e->getMessage());
            return null;
        }
    }

    /** Never expose the reviewed number; compare the exact displayed destination. */
    private function matches_admin_bank_review($user_id, $source, $account_id, $bank, $number, $holder) {
        try {
            if (!is_string($number) || !preg_match('/^[0-9]{10}$/D', $number)) return false;
            $this->ci->load->library('BankVerificationService');
            $verified = $this->ci->bankverificationservice->verified_binding($user_id,
                $source === 'PROVIDER' ? $account_id : null);
            return $verified && $verified['source'] === $source && (int)$verified['account_id'] === (int)$account_id
                && hash_equals((string)$verified['number'], $number)
                && hash_equals((string)$verified['bank_name'], (string)$bank)
                && hash_equals((string)$verified['account_name'], (string)$holder);
        } catch (Throwable $e) {
            log_message('error', 'Payout review status unavailable.');
            return false;
        }
    }

    private function normalise_amount($amount) {
        if ($amount === null || $amount === '' || !is_numeric($amount)) return null;
        return number_format((float)$amount, 8, '.', '');
    }

    private function err($code, $message) {
        return array('ok' => false, 'code' => $code, 'error' => $message);
    }

    private function audit($actor_id, $action, $entity, array $meta = array()) {
        try {
            $this->ci->load->model('Audit_log_model');
            $this->ci->Audit_log_model->record(
                $actor_id, $action, 'payout_requests', $entity, null, $meta ?: null,
                isset($this->ci->input) ? $this->ci->input->ip_address() : null,
                isset($this->ci->input) ? $this->ci->input->user_agent() : null,
                method_exists($this->ci, 'request_id') ? $this->ci->request_id() : null
            );
        } catch (Throwable $e) {
            log_message('error', 'payout audit failed: '.$e->getMessage());
        }
    }

    private function notify($user_id, $title, $body) {
        try {
            $this->ci->db->insert('notifications', array(
                'public_id'  => marvy_public_id(),
                'user_id'    => (int)$user_id,
                'type'       => 'payout',
                'channel'    => 'IN_APP',
                'title'      => $title,
                'body'       => $body,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ));
        } catch (Throwable $e) {
            log_message('error', 'payout notification failed: '.$e->getMessage());
        }
    }
}
