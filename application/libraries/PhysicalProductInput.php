<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/** Validate carrier metadata without trusting or truncating admin input. */
final class PhysicalProductInput {
    public static function parse(array $input) {
        $fields = array();
        foreach (array('sku','weight_grams','length_cm','width_cm','height_cm') as $key) {
            $value = $input[$key] ?? '';
            if ($value === null) $value = '';
            if (!is_scalar($value)) return array('ok'=>false, 'error'=>'Enter valid physical product details.');
            $fields[$key] = trim((string)$value);
        }
        if ($fields['sku'] === '' || mb_strlen($fields['sku']) > 64 || preg_match('/[\x00-\x1F\x7F]/', $fields['sku'])) {
            return array('ok'=>false, 'error'=>'SKU is required (max 64 characters).');
        }
        $weight = $fields['weight_grams'];
        if ($weight !== '' && (!preg_match('/^[0-9]+$/D', $weight) || strlen(ltrim($weight, '0')) > 10 || (float)$weight > 4294967295)) {
            return array('ok'=>false, 'error'=>'Weight must be a non-negative whole number.');
        }
        $fields['weight_grams'] = $weight === '' ? null : (int)$weight;
        foreach (array('length_cm','width_cm','height_cm') as $key) {
            $value = $fields[$key];
            if ($value === '') { $fields[$key] = null; continue; }
            if (!preg_match('/^[0-9]+(?:\.[0-9]{1,2})?$/D', $value)) return array('ok'=>false, 'error'=>'Dimensions must be non-negative numbers with at most two decimals.');
            $parts = explode('.', $value, 2);
            if (strlen(ltrim($parts[0], '0')) > 6) return array('ok'=>false, 'error'=>'Dimensions are too large.');
            $fields[$key] = number_format((float)$value, 2, '.', '');
        }
        $fields['requires_shipping'] = 1;
        return array('ok'=>true, 'fields'=>$fields);
    }
}
