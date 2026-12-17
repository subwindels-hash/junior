<?php
defined('BASEPATH') OR exit('No direct script access allowed');
require_once __DIR__.'/ShippingAddressValidation.php';

/** Customer-owned, versioned address book. Shipment-linked rows are never edited or deleted. */
class ShippingAddressService {
    private $ci;
    public function __construct() {
        $this->ci =& get_instance();
        $this->ci->load->model('Shipping_address_model');
    }

    public function save($user_id, array $input, $public_id = null) {
        $data = array();
        foreach (array('full_name','phone','line1','line2','city','state','postal_code','country_code') as $key) {
            $value = $input[$key] ?? '';
            if (!is_scalar($value)) return $this->error();
            $data[$key] = trim((string)$value);
        }
        $data['country_code'] = strtoupper($data['country_code']);
        if (!ShippingAddressValidation::valid($data)) return $this->error();
        return $this->mutate($user_id, function () use ($user_id, $public_id, $data) {
            $old = null;
            if ($public_id !== null) {
                $old = $this->ci->Shipping_address_model->find_public_for_user($public_id, $user_id);
                if (!$old) return array('ok'=>false, 'error'=>'Address not found.');
            } else {
                $count = $this->ci->db->where('user_id', (int)$user_id)->where('is_saved', 1)->count_all_results('shipping_addresses');
                if ($count >= 50) return array('ok'=>false, 'error'=>'You can save up to 50 addresses.');
            }
            // Copy-on-write preserves old shipment and pending-checkout evidence.
            if ($old && !$this->ci->db->where('id', (int)$old->id)->where('user_id', (int)$user_id)
                ->where('is_saved', 1)->update('shipping_addresses', array('is_saved'=>2, 'is_default'=>0))) throw new RuntimeException('address update failed');
            $data['user_id'] = (int)$user_id;
            $data['is_saved'] = 1;
            $data['is_default'] = $old && !empty($old->is_default) ? 1 : 0;
            $id = $this->ci->Shipping_address_model->create($data);
            if (!$id) throw new RuntimeException('address insert failed');
            return array('ok'=>true, 'id'=>$id);
        });
    }

    public function remove($user_id, $public_id) {
        return $this->mutate($user_id, function () use ($user_id, $public_id) {
            $old = $this->ci->Shipping_address_model->find_public_for_user($public_id, $user_id);
            if (!$old) return array('ok'=>false, 'error'=>'Address not found.');
            if (!$this->ci->db->where('id', (int)$old->id)->where('user_id', (int)$user_id)
                ->where('is_saved', 1)->update('shipping_addresses', array('is_saved'=>2, 'is_default'=>0))) throw new RuntimeException('address removal failed');
            return array('ok'=>true);
        });
    }

    public function make_default($user_id, $public_id) {
        return $this->mutate($user_id, function () use ($user_id, $public_id) {
            $old = $this->ci->Shipping_address_model->find_public_for_user($public_id, $user_id);
            if (!$old) return array('ok'=>false, 'error'=>'Address not found.');
            if (!$this->ci->db->where('user_id', (int)$user_id)->where('is_default', 1)
                ->update('shipping_addresses', array('is_default'=>0))) throw new RuntimeException('default reset failed');
            if (!$this->ci->db->where('id', (int)$old->id)->where('user_id', (int)$user_id)->where('is_saved', 1)
                ->update('shipping_addresses', array('is_default'=>1))) throw new RuntimeException('default save failed');
            return array('ok'=>true);
        });
    }

    private function mutate($user_id, $callback) {
        $db = $this->ci->db;
        try {
            if ((int)$user_id <= 0 || !$db->trans_begin()) throw new RuntimeException('transaction failed');
            // Serialize default changes and versioning for this owner.
            $owner = $db->query('SELECT * FROM users WHERE id = ? FOR UPDATE', array((int)$user_id))->row();
            if (!$owner) throw new RuntimeException('owner missing');
            $result = $callback();
            if (empty($result['ok'])) { $db->trans_rollback(); return $result; }
            if (!$db->trans_status() || !$db->trans_commit()) throw new RuntimeException('transaction commit failed');
            return $result;
        } catch (Throwable $e) {
            try { $db->trans_rollback(); } catch (Throwable $ignored) {}
            log_message('error', 'Customer address book update failed.');
            return array('ok'=>false, 'error'=>'Could not update the address. Please try again.');
        }
    }
    private function error() { return array('ok'=>false, 'error'=>'Enter a complete address and a valid phone number.'); }
}
