<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/** Database opt-in, subordinate to the environment master switch. */
class GiftcardPayoutControl {
    private $ci;
    public function __construct() { $this->ci =& get_instance(); }
    public function master_enabled() { return $this->ci->config->item('prestmit_bank_payouts_enabled') === true; }
    public function configured($lock = false) {
        try {
            if (!$this->ci->db->table_exists('giftcard_payout_control')) return false;
            $row = $lock
                ? $this->ci->db->query('SELECT * FROM giftcard_payout_control WHERE id = ? FOR UPDATE', array(1))->row()
                : $this->ci->db->where('id', 1)->get('giftcard_payout_control')->row();
            return $row && (int)$row->enabled === 1;
        } catch (Throwable $e) { log_message('error', 'Gift-card payout control unavailable.'); return false; }
    }
    public function enabled($lock = false) { return $this->master_enabled() && $this->configured($lock); }
    /** Only an active Super Admin can change the setting; action and audit commit together. */
    public function set_enabled($enabled) {
        $this->ci->load->library('AuthService');
        $actor = $this->ci->authservice->user();
        if (!$actor || ($actor->role ?? '') !== 'SUPER_ADMIN' || ($actor->status ?? '') !== 'ACTIVE')
            return array('ok'=>false, 'error'=>'Super Admin access is required.');
        if (!is_bool($enabled)) return array('ok'=>false, 'error'=>'Invalid setting.');
        if ($enabled && !$this->master_enabled()) return array('ok'=>false, 'error'=>'The environment master switch is off.');
        if (!$this->ci->db->table_exists('giftcard_payout_control')) return array('ok'=>false, 'error'=>'Database upgrade 065 is required.');
        if (!$this->ci->db->trans_begin()) return array('ok'=>false, 'error'=>'Unable to change payout control.');
        try {
            $row = $this->ci->db->query('SELECT * FROM giftcard_payout_control WHERE id = ? FOR UPDATE', array(1))->row();
            if (!$row) throw new RuntimeException('Control row missing');
            if ($enabled && !$this->master_enabled()) throw new RuntimeException('Master switch is off');
            $this->ci->load->model('Audit_log_model');
            if (!$this->ci->db->where('id', 1)->update('giftcard_payout_control', array('enabled'=>$enabled ? 1 : 0, 'updated_at'=>gmdate('Y-m-d H:i:s')))
                || !$this->ci->Audit_log_model->record((int)$actor->id, 'giftcard.bank_payout_control.changed', 'giftcard_payout_control', '1',
                    array('enabled'=>(int)$row->enabled), array('enabled'=>$enabled ? 1 : 0))
                || !$this->ci->db->trans_status() || !$this->ci->db->trans_commit()) throw new RuntimeException('Control save failed');
            return array('ok'=>true);
        } catch (Throwable $e) {
            try { $this->ci->db->trans_rollback(); } catch (Throwable $ignored) {}
            return array('ok'=>false, 'error'=>'Could not save or audit the payout control.');
        }
    }
}
