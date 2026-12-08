<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/** Durable, globally unique ownership of an upstream number activation. */
class Number_activation_claim_model extends MY_Model {
    protected $table = 'number_activation_claims';

    /** Call inside the transaction that assigns the number. */
    public function claim($provider_type, $activation_id, $transaction_id) {
        $provider_type = strtoupper((string)$provider_type);
        $activation_id = (string)$activation_id;
        $transaction_id = (int)$transaction_id;
        $existing = $this->db->where('provider_type', $provider_type)
            ->where('activation_id', $activation_id)->get($this->table)->row();
        if ($existing) return (int)$existing->service_transaction_id === $transaction_id;
        $own = $this->db->where('service_transaction_id', $transaction_id)->get($this->table)->row();
        if ($own) return false;

        // The unique indexes, not the preliminary lookups, settle races. CI3
        // can otherwise display a debug error on a concurrent duplicate.
        $toggle = property_exists($this->db, 'db_debug');
        $previous = $toggle ? $this->db->db_debug : null;
        if ($toggle) $this->db->db_debug = false;
        try {
            return (bool)$this->db->insert($this->table, array(
                'provider_type' => $provider_type, 'activation_id' => $activation_id,
                'service_transaction_id' => $transaction_id, 'created_at' => $this->now_utc(),
            ));
        } catch (Throwable $e) {
            return false;
        } finally {
            if ($toggle) $this->db->db_debug = $previous;
        }
    }
}
