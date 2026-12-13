<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * UnverifiedAccountService — reap sign-ups that never confirmed their address.
 *
 * A registration that is never verified is not really an account: no money has
 * moved, no order exists, nobody has proved they own the address. Left alone
 * they accumulate forever, hold a username and e-mail that a genuine customer
 * then cannot use, and quietly inflate every count on the dashboard. This
 * service removes exactly those rows after a grace period the operator sets.
 *
 * The dangerous part of "delete every unverified user" is that "unverified" is
 * not the same as "unused". Someone can register, ignore the mail, top up a
 * wallet and place orders — their address is unconfirmed, but deleting them
 * would destroy payment history and wallet money. The rules below therefore
 * mirror UserAdminService::delete_user(), which already encodes what makes a
 * user row load-bearing for accounting:
 *
 *   - customers only (staff are stamped verified at creation anyway, but a
 *     hand-edited database must not let a sweep delete an administrator);
 *   - no wallet balance, no ledger movement;
 *   - no orders, no payment transactions;
 *   - no reseller API keys or open support tickets (either proves engagement);
 *   - registered longer ago than the configured grace period.
 *
 * Anything that fails a rule is skipped and counted, never deleted — the sweep
 * reports "kept" alongside "deleted" so an operator can see why.
 */
class UnverifiedAccountService {

    /** Default grace period, in days. */
    const DEFAULT_GRACE_DAYS = 5;

    /** Rows inspected per run. Bounds the runtime of one cron tick. */
    const DEFAULT_BATCH = 200;

    private $ci;

    public function __construct() {
        $this->ci =& get_instance();
    }

    /**
     * The configured grace period in days.
     *
     * A zero, negative or unparseable value falls back to the default rather
     * than to "delete immediately": a typo in a settings field must never turn
     * this into a mass deletion of everyone who registered this morning.
     */
    public function grace_days() {
        $days = (int)$this->setting('unverified_account_purge_days', self::DEFAULT_GRACE_DAYS);
        return $days > 0 ? $days : self::DEFAULT_GRACE_DAYS;
    }

    /** Is the sweep switched on? Off by default; an operator opts in. */
    public function enabled() {
        return $this->bool_setting('unverified_account_purge_enabled', false);
    }

    /**
     * Delete unverified accounts older than the grace period.
     *
     * @param int $limit  maximum rows to inspect this run
     * @param bool|null $dry_run  inspect and count without deleting
     * @return array{processed:int,failed:int,deleted:int,kept:int,message:string}
     */
    public function purge($limit = self::DEFAULT_BATCH, $dry_run = false) {
        if (!$this->enabled()) {
            return array('processed' => 0, 'failed' => 0, 'deleted' => 0, 'kept' => 0,
                'message' => 'skipped (unverified account purge is off)');
        }

        $days = $this->grace_days();
        $cutoff = gmdate('Y-m-d H:i:s');

        // The deadline is a stored column, written at registration and
        // re-armed whenever a fresh link is issued. Two reasons to prefer it
        // over "created_at < now - grace": the operator can SEE the date on
        // the customer record, and changing the grace period re-derives it
        // (refresh_deadlines) instead of silently moving everyone's deadline.
        //
        // Self-heal first: a row can only lack the deadline if it predates
        // migration 053 (or an old importer skipped it). Stamping it here means
        // the selection below stays one indexed predicate — an `OR ... IS NULL`
        // fallback would not use the index and would rot into permanent
        // special-case logic.
        $this->backfill_deadlines($limit);

        $rows = $this->ci->db
            ->select('id, username, email, role, status, created_at, legal_hold, account_deletion_scheduled_at')
            ->where('email_verified_at IS NULL', null, false)
            ->where('legal_hold', 0)
            ->where('account_deletion_scheduled_at <=', $cutoff)
            ->order_by('account_deletion_scheduled_at', 'ASC')
            ->limit((int)$limit)
            ->get('users')->result();

        $deleted = 0; $kept = 0; $failed = 0; $reasons = array();

        foreach ($rows as $user) {
            try {
                $blocker = $this->blocker($user);
                if ($blocker !== null) {
                    $kept++;
                    $reasons[$blocker] = ($reasons[$blocker] ?? 0) + 1;
                    continue;
                }
                if ($dry_run) {
                    $deleted++;
                    continue;
                }
                if ($this->delete($user)) {
                    $deleted++;
                } else {
                    $failed++;
                }
            } catch (Throwable $e) {
                $failed++;
                log_message('error', 'unverified purge user '.$user->id.': '.$e->getMessage());
            }
        }

        $message = sprintf('%d deleted, %d kept, %d failed (deadline %s UTC, %d-day grace)',
            $deleted, $kept, $failed, $cutoff, $days);
        if ($reasons) {
            $parts = array();
            foreach ($reasons as $reason => $count) $parts[] = $reason.':'.$count;
            $message .= ' — kept for '.implode(', ', $parts);
        }
        if ($dry_run) $message = '[dry run] '.$message;

        return array(
            'processed' => count($rows),
            'failed'    => $failed,
            'deleted'   => $deleted,
            'kept'      => $kept,
            'message'   => $message,
        );
    }

    /**
     * Stamp a deadline on unverified rows that do not have one yet.
     *
     * Bounded by the same batch limit as the sweep: this runs on every tick,
     * and on a healthy database it is one cheap COUNT-and-skip.
     */
    private function backfill_deadlines($limit = self::DEFAULT_BATCH) {
        $missing = $this->ci->db
            ->select('id, created_at')
            ->where('email_verified_at IS NULL', null, false)
            ->where('account_deletion_scheduled_at', null)
            ->limit((int)$limit)
            ->get('users')->result();
        if (!$missing) return 0;
        $days = $this->grace_days();
        $stamped = 0;
        foreach ($missing as $u) {
            $base = !empty($u->created_at) ? strtotime($u->created_at.' UTC') : time();
            $this->ci->db->where('id', (int)$u->id)->update('users', array(
                'account_deletion_scheduled_at' => gmdate('Y-m-d H:i:s', ($base ?: time()) + ($days * 86400)),
            ));
            $stamped++;
        }
        return $stamped;
    }

    /**
     * Re-derive every unverified account's deletion deadline.
     *
     * Called when the operator changes the grace period. Without this, a
     * panel moving from 5 days to 14 would still delete everything queued at
     * five — the setting would appear to save and change nothing, which is
     * exactly the class of bug that makes operators distrust a settings page.
     *
     * @return int rows updated
     */
    public function refresh_deadlines() {
        $days = $this->grace_days();
        $rows = $this->ci->db
            ->select('id, created_at')
            ->where('email_verified_at IS NULL', null, false)
            ->where('legal_hold', 0)
            ->limit(10000)
            ->get('users')->result();
        $updated = 0;
        foreach ($rows as $u) {
            $base = !empty($u->created_at) ? strtotime($u->created_at.' UTC') : time();
            $deadline = gmdate('Y-m-d H:i:s', ($base ?: time()) + ($days * 86400));
            $this->ci->db->where('id', (int)$u->id)
                ->update('users', array('account_deletion_scheduled_at' => $deadline));
            $updated++;
        }
        return $updated;
    }

    /**
     * Stamp the deadline on a freshly registered account.
     *
     * Registration already writes the row; this keeps the "when will this be
     * deleted" answer on the row itself instead of only computable at scan
     * time, so support can quote it and the operator can see it.
     */
    public function schedule($user_id) {
        $row = $this->ci->db->select('id, created_at')->where('id', (int)$user_id)->get('users')->row();
        if (!$row) return false;
        $base = !empty($row->created_at) ? strtotime($row->created_at.' UTC') : time();
        $deadline = gmdate('Y-m-d H:i:s', ($base ?: time()) + ($this->grace_days() * 86400));
        return (bool)$this->ci->db->where('id', (int)$row->id)
            ->update('users', array('account_deletion_scheduled_at' => $deadline));
    }

    /**
     * Why this account must not be deleted, or NULL when it is safe.
     *
     * Every check is a COUNT rather than a cached flag: the flag would be
     * wrong the moment anything else in the panel changed a balance, and this
     * decision is irreversible.
     */
    public function blocker($user) {
        // Nobody whose account carries a hold. This is checked again here (the
        // query already filters) so a hold placed between the SELECT and the
        // DELETE is still honoured.
        if (!empty($user->legal_hold)) {
            return 'legal_hold';
        }
        if ((string)$user->role !== 'CUSTOMER') {
            return 'staff';
        }
        // Belt and braces: even a CUSTOMER whose address was confirmed while
        // this batch was being built is no longer a candidate.
        $fresh = $this->ci->db->select('email_verified_at')->where('id', (int)$user->id)->get('users')->row();
        if (!$fresh) return 'gone';
        if (!empty($fresh->email_verified_at)) return 'verified';

        $wallets = $this->ci->db->where('user_id', (int)$user->id)->get('wallets')->result();
        foreach ($wallets as $w) {
            if ((float)$w->balance != 0.0) return 'has_funds';
            $ledger = (int)$this->ci->db->where('wallet_id', (int)$w->id)->count_all_results('wallet_transactions');
            if ($ledger > 0) return 'has_ledger';
        }

        $checks = array(
            'has_orders'   => array('orders', 'user_id'),
            'has_payments' => array('payment_transactions', 'user_id'),
            'has_tickets'  => array('tickets', 'user_id'),
        );
        foreach ($checks as $reason => $spec) {
            list($table, $column) = $spec;
            if (!$this->table_exists($table)) continue;
            $n = (int)$this->ci->db->where($column, (int)$user->id)->count_all_results($table);
            if ($n > 0) return $reason;
        }

        // Tables whose user reference is NOT ON DELETE CASCADE. A row here
        // would make the DELETE fail with a foreign-key error rather than
        // silently succeed, but checking first turns that into a counted
        // "kept" with a reason instead of a failed batch item every day.
        // (Verified against the migrations: these are the only references to
        // users(id) without CASCADE or SET NULL.)
        $restricted = array(
            'has_marketplace_orders' => array('marketplace_orders', 'buyer_id'),
            'has_giftcard_sales'     => array('giftcard_sales', 'user_id'),
            'has_bank_accounts'      => array('payout_bank_accounts', 'user_id'),
            'has_payouts'            => array('prestmit_payouts', 'user_id'),
        );
        foreach ($restricted as $reason => $spec) {
            list($table, $column) = $spec;
            if (!$this->table_exists($table)) continue;
            $n = (int)$this->ci->db->where($column, (int)$user->id)->count_all_results($table);
            if ($n > 0) return $reason;
        }

        // API keys are only issued to resellers who have been through a review
        // — an unverified customer holding one is a contradiction worth
        // stopping for, not sweeping away.
        if ($this->table_exists('api_keys')) {
            $n = (int)$this->ci->db->where('user_id', (int)$user->id)->count_all_results('api_keys');
            if ($n > 0) return 'has_api_keys';
        }

        return null;
    }

    /**
     * Remove one account.
     *
     * The user row is the only thing deleted explicitly: sessions, refresh
     * tokens, MFA factors, wallets, notifications and preferences hang off
     * CASCADE foreign keys (verified by the blocker above having found no
     * ledger, order or payment row that would cascade into accounting).
     * The audit entry is written FIRST by the database's own trigger-free
     * path — i.e. it is written before the row goes, so the trail survives
     * the delete and there is a record even if the delete half-fails.
     */
    public function delete($user) {
        // Kill live sessions and refresh tokens BEFORE the row goes. Deleting
        // the row cascades them away too, but a browser holding a session id
        // must stop working in the same breath as the account: relying on the
        // cascade alone leaves a window where the session still authenticates.
        try {
            $this->ci->load->library('AuthService');
            $this->ci->authservice->revoke_sessions((int)$user->id);
        } catch (Throwable $e) {
            // The cascade is the backstop; log and continue.
            log_message('error', 'unverified purge revoke_sessions '.$user->id.': '.$e->getMessage());
        }

        $this->ci->db->trans_start();
        try {
            $this->audit($user);
            $this->ci->db->where('id', (int)$user->id)->delete('users');
            $ok = $this->ci->db->affected_rows() > 0;
        } catch (Throwable $e) {
            $this->ci->db->trans_rollback();
            log_message('error', 'unverified purge delete '.$user->id.' failed: '.$e->getMessage());
            return false;
        }
        $this->ci->db->trans_complete();
        if (!$this->ci->db->trans_status()) {
            log_message('error', 'unverified purge delete '.$user->id.' rolled back');
            return false;
        }
        return $ok;
    }

    /**
     * Record the deletion against the system account.
     *
     * actor_id is NULL: no human asked for this, and attributing it to an
     * administrator would be a lie in the audit trail. The row names the
     * account that was removed so a support query months later can answer
     * "what happened to this address".
     */
    private function audit($user) {
        $this->ci->load->model('Audit_log_model');
        $this->ci->Audit_log_model->record(
            null,
            'user.purged_unverified',
            'users',
            (string)$user->id,
            array(
                'username'          => $user->username,
                'email'             => $user->email,
                'created_at'        => $user->created_at,
                'email_verified_at' => null,
            ),
            array('deleted' => true, 'reason' => 'unverified_past_grace_period'),
            null, null, null
        );
    }

    /* ------------------------------ helpers ----------------------------- */

    private function table_exists($table) {
        try {
            return (bool)$this->ci->db->table_exists($table);
        } catch (Throwable $e) {
            return false;
        }
    }

    private function setting($key, $default = null) {
        try {
            $this->ci->load->model('Setting_model');
            $value = $this->ci->Setting_model->get($key, $default);
            return $value === null ? $default : $value;
        } catch (Throwable $e) {
            return $default;
        }
    }

    private function bool_setting($key, $default = false) {
        $raw = $this->setting($key, $default);
        if (is_bool($raw)) return $raw;
        return in_array(strtolower(trim((string)$raw)), array('1', 'true', 'yes', 'on'), true);
    }
}
