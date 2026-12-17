<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/** Validates destinations without logging or silently truncating personal data. */
class ShippingAddressValidation {
    /** Optional per-order instructions; false means invalid, never truncate. */
    public static function instructions($value) {
        if ($value === null) return '';
        if (!is_string($value) || mb_strlen($value) > 1000 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)) return false;
        return $value;
    }

    public static function valid($value) {
        $value = (array)$value;
        foreach (array('full_name'=>160, 'phone'=>32, 'line1'=>255, 'line2'=>255,
                       'city'=>120, 'state'=>120, 'postal_code'=>32, 'country_code'=>2) as $key => $max) {
            $field = $value[$key] ?? '';
            if ($field === null) $field = '';
            if (!is_scalar($field) || mb_strlen((string)$field) > $max || preg_match('/[\x00-\x1F\x7F]/', (string)$field)) return false;
            $value[$key] = trim((string)$field);
        }
        foreach (array('full_name', 'phone', 'line1', 'city', 'state') as $required) if ($value[$required] === '') return false;
        if (!preg_match('/^[A-Za-z]{2}$/D', $value['country_code'])) return false;
        if (!preg_match('/^\+?[0-9 ()-]+$/D', $value['phone'])) return false;
        $digits = preg_replace('/\D/', '', $value['phone']);
        return strlen($digits) >= 7 && strlen($digits) <= 15;
    }
}
