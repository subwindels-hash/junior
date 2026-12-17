<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/** In-process guard binding each physical line to the destination checked by checkout. */
final class ShopShippingDestinationExpectation {
    private $digest;
    public function __construct($address) { $this->digest = $this->digest($address); }
    public function matches($address) { return hash_equals($this->digest, $this->digest($address)); }
    private function digest($address) {
        $address = (array)$address;
        $values = array();
        foreach (array('full_name','phone','line1','line2','city','state','postal_code','country_code') as $field) {
            $values[$field] = (string)($address[$field] ?? '');
        }
        return hash('sha256', json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
