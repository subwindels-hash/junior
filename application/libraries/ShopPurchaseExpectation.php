<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/** Internal server-side quote guard. Posted scalar/array input cannot construct it. */
final class ShopPurchaseExpectation {
    private $listing_id; private $quantity; private $unit; private $gross; private $currency;
    public function __construct($listing_id, $quantity, $unit, $gross, $currency) {
        $this->listing_id = (int)$listing_id; $this->quantity = (int)$quantity;
        $this->unit = (string)$unit; $this->gross = (string)$gross; $this->currency = (string)$currency;
    }
    public function matches($listing, $quantity, $unit, $gross, $currency) {
        return (int)$listing->id === $this->listing_id && (int)$quantity === $this->quantity
            && strtoupper((string)$listing->product_type) === 'DIGITAL'
            && strtoupper((string)$currency) === strtoupper($this->currency)
            && bccomp((string)$unit, $this->unit, 8) === 0
            && bccomp((string)$gross, $this->gross, 8) === 0;
    }
}
