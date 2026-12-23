<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require_once __DIR__.'/StandardVtuNgTools.php';

/**
 * VtuService — airtime, data, cable, electricity, exam PINs, recharge PINs,
 * data PINs, bulk SMS, SMM, betting wallet funding and virtual cards (§9, §23).
 *
 * Deliberately thin. All money handling — charging, refunding on rejection,
 * status history, idempotency — belongs to TransactionEngine, which every
 * other domain will share too. What lives here is only what is specific to
 * VTU: validating a recipient, resolving a price, and translating a purchase
 * into the right adapter call.
 *
 * Pricing rules (§15):
 *   - Fixed-price products (data, cable, exam) use vtu_products.price.
 *   - Airtime is variable-amount: the customer names the amount and pays
 *     face value less discount_percent, so a ₦100 top-up at 2% costs ₦98.
 *   - provider_cost is frozen on the transaction for margin reporting.
 */
class VtuService {

    /** Recipient must be a Nigerian MSISDN in local or international form. */
    const MSISDN_PATTERN = '/^(?:\+?234|0)([789][01]\d{8})$/';

    private static $variable_amount_types = array('AIRTIME', 'ELECTRICITY');

    private $ci;

    public function __construct() {
        $this->ci =& get_instance();
        $this->ci->load->model(array(
            'Vtu_network_model', 'Vtu_product_model', 'Vtu_transaction_model',
            'Service_transaction_model', 'Provider_transaction_model', 'Provider_model',
        ));
        $this->ci->load->library(array('TransactionEngine', 'Provider_manager'));
    }

    /**
     * Buy airtime.
     *
     * @param array $input network (code or id), msisdn, amount, idempotency_key?
     */
    public function airtime($user, array $input) {
        $network = $this->resolve_network($input, 'AIRTIME');
        if (!$network) return $this->err('Unknown network', 'NO_NETWORK');

        $msisdn = $this->normalise_msisdn($input['msisdn'] ?? '');
        if (!$msisdn) return $this->err('Enter a valid phone number', 'BAD_MSISDN');

        // Airtime has one variable-amount product row per network, which
        // carries the bounds and the discount.
        $product = $this->variable_product($network->id, 'AIRTIME');
        if (!$product) return $this->err('Airtime is unavailable for that network', 'NO_PRODUCT');

        $face = $this->money($input['amount'] ?? 0);
        $bounds = $this->check_bounds($face, $product);
        if ($bounds) return $this->err($bounds, 'BAD_AMOUNT');

        $charge = $this->discounted($face, $product->discount_percent);

        return $this->purchase($user, array(
            'service_type' => 'AIRTIME',
            'network'      => $network,
            'product'      => $product,
            'amount'       => $charge,
            'face_value'   => $face,
            'recipient'    => $msisdn,
            'input'        => $input,
            'payload'      => array('msisdn' => $msisdn, 'amount' => $face,
                                    'network_code' => $network->code),
            'call'         => 'airtime',
        ));
    }

    /**
     * Buy a data bundle.
     *
     * @param array $input network, product (code or id), msisdn, idempotency_key?
     */
    public function data($user, array $input) {
        $network = $this->resolve_network($input, 'DATA');
        if (!$network) return $this->err('Unknown network', 'NO_NETWORK');

        $msisdn = $this->normalise_msisdn($input['msisdn'] ?? '');
        if (!$msisdn) return $this->err('Enter a valid phone number', 'BAD_MSISDN');

        $product = $this->resolve_product($input, $network->id, 'DATA');
        if (!$product) return $this->err('That bundle is unavailable', 'NO_PRODUCT');
        if ($product->price === null) return $this->err('That bundle has no price', 'NO_PRICE');

        return $this->purchase($user, array(
            'service_type' => 'DATA',
            'network'      => $network,
            'product'      => $product,
            'amount'       => $this->money($product->price),
            'face_value'   => $product->face_value,
            'recipient'    => $msisdn,
            'input'        => $input,
            'payload'      => array('msisdn' => $msisdn, 'network_code' => $network->code,
                                    'variation_code' => $product->provider_code ?: $product->code),
            'call'         => 'data',
        ));
    }

    /**
     * Pay a cable TV subscription.
     *
     * @param array $input network (DSTV|GOTV|...), product, smartcard
     */
    public function cable($user, array $input) {
        $network = $this->resolve_network($input, 'CABLE');
        if (!$network) return $this->err('Unknown cable provider', 'NO_NETWORK');

        $smartcard = trim((string)($input['smartcard'] ?? ''));
        if (!preg_match('/^\d{8,20}$/', $smartcard)) {
            return $this->err('Enter a valid smartcard number', 'BAD_SMARTCARD');
        }

        $product = $this->resolve_product($input, $network->id, 'CABLE');
        if (!$product) return $this->err('That package is unavailable', 'NO_PRODUCT');
        if ($product->price === null) return $this->err('That package has no price', 'NO_PRICE');

        return $this->purchase($user, array(
            'service_type' => 'CABLE',
            'network'      => $network,
            'product'      => $product,
            'amount'       => $this->money($product->price),
            'face_value'   => $product->face_value,
            'recipient'    => $smartcard,
            'recipient_name' => $input['customer_name'] ?? null,
            'input'        => $input,
            'payload'      => array('smartcard' => $smartcard, 'provider_code' => $network->code,
                                    'variation_code' => $product->provider_code ?: $product->code,
                                    'phone' => $this->contact_phone($user, $input)),
            'call'         => 'cable',
        ));
    }

    /**
     * Buy electricity units.
     *
     * @param array $input network (disco), meter, meter_type PREPAID|POSTPAID, amount
     */
    public function electricity($user, array $input) {
        $network = $this->resolve_network($input, 'ELECTRICITY');
        if (!$network) return $this->err('Unknown distribution company', 'NO_NETWORK');

        $meter = trim((string)($input['meter'] ?? ''));
        if (!preg_match('/^\d{6,20}$/', $meter)) {
            return $this->err('Enter a valid meter number', 'BAD_METER');
        }
        $meter_type = strtoupper($input['meter_type'] ?? 'PREPAID');
        if (!in_array($meter_type, array('PREPAID', 'POSTPAID'), true)) {
            return $this->err('Meter type must be prepaid or postpaid', 'BAD_METER_TYPE');
        }

        $product = $this->variable_product($network->id, 'ELECTRICITY');
        if (!$product) return $this->err('That disco is unavailable', 'NO_PRODUCT');

        $face = $this->money($input['amount'] ?? 0);
        $bounds = $this->check_bounds($face, $product);
        if ($bounds) return $this->err($bounds, 'BAD_AMOUNT');

        return $this->purchase($user, array(
            'service_type' => 'ELECTRICITY',
            'network'      => $network,
            'product'      => $product,
            'amount'       => $this->discounted($face, $product->discount_percent),
            'face_value'   => $face,
            'recipient'    => $meter,
            'recipient_name' => $input['customer_name'] ?? null,
            'extra'        => array('meter_type' => $meter_type),
            'input'        => $input,
            'payload'      => array('meter' => $meter, 'disco_code' => $network->code,
                                    'meter_type' => $meter_type, 'amount' => $face,
                                    'phone' => $this->contact_phone($user, $input)),
            'call'         => 'electricity',
        ));
    }

    /**
     * Buy an exam PIN (JAMB/WAEC/NECO).
     *
     * @param array $input network (exam body), product, quantity?
     */
    public function education($user, array $input) {
        $network = $this->resolve_network($input, 'EXAM_PIN');
        if (!$network) return $this->err('Unknown exam body', 'NO_NETWORK');

        $product = $this->resolve_product($input, $network->id, 'EXAM_PIN');
        if (!$product) return $this->err('That PIN is unavailable', 'NO_PRODUCT');
        if ($product->price === null) return $this->err('That PIN has no price', 'NO_PRICE');

        $qty = (int)($input['quantity'] ?? 1);
        if ($qty < 1 || $qty > 10) return $this->err('Quantity must be between 1 and 10', 'BAD_QUANTITY');

        $phone = $this->contact_phone($user, $input);

        return $this->purchase($user, array(
            'service_type' => 'EXAM_PIN',
            'network'      => $network,
            'product'      => $product,
            'amount'       => bcmul($this->money($product->price), (string)$qty, 8),
            'face_value'   => $product->face_value,
            'recipient'    => $this->clip($phone ?: (trim((string)($input['phone'] ?? '')) ?: 'N/A'), 64),
            'extra'        => array('quantity' => $qty),
            'input'        => $input,
            'payload'      => array('exam_code' => $network->code, 'quantity' => $qty,
                                    'variation_code' => $product->provider_code ?: $product->code,
                                    'phone' => $phone),
            'call'         => 'education',
        ));
    }

    /**
     * Buy recharge card PINs (VTU print).
     *
     * @param array $input network (MTN-RPIN|...), product (face-value row), quantity (1-20)
     */
    public function recharge_pin($user, array $input) {
        $network = $this->resolve_network($input, 'RECHARGE_PIN');
        if (!$network) return $this->err('Unknown network', 'NO_NETWORK');

        $product = $this->resolve_product($input, $network->id, 'RECHARGE_PIN');
        if (!$product) return $this->err('That recharge PIN denomination is unavailable', 'NO_PRODUCT');
        if ($product->price === null) return $this->err('That recharge PIN has no price', 'NO_PRICE');

        $qty = (int)($input['quantity'] ?? 1);
        if ($qty < 1 || $qty > 20) return $this->err('Quantity must be between 1 and 20', 'BAD_QUANTITY');

        $face = $product->face_value !== null ? $this->money($product->face_value) : $this->money($product->provider_code ?: $product->price);
        $allowed_faces = array(50, 100, 200, 300, 500, 1000);
        if (!in_array((int)round((float)$face), $allowed_faces, true)) {
            return $this->err('Face value must be 50, 100, 200, 300, 500 or 1000', 'BAD_AMOUNT');
        }

        return $this->purchase($user, array(
            'service_type' => 'RECHARGE_PIN',
            'network'      => $network,
            'product'      => $product,
            'amount'       => bcmul($this->money($product->price), (string)$qty, 8),
            'face_value'   => $face,
            'recipient'    => $network->name.' ₦'.(int)round((float)$face).' x'.$qty,
            'extra'        => array('quantity' => $qty, 'face_value' => (int)round((float)$face)),
            'input'        => $input,
            'payload'      => array(
                'network_code' => $network->code,
                'amount'       => (int)round((float)$face),
                'quantity'     => $qty,
            ),
            'call'         => 'recharge_pin',
        ));
    }

    /**
     * Buy data PINs / vouchers.
     *
     * @param array $input network (MTN-DPIN|...), product (plan row), quantity (1-20), business_name?
     */
    public function data_pin($user, array $input) {
        $network = $this->resolve_network($input, 'DATA_PIN');
        if (!$network) return $this->err('Unknown network', 'NO_NETWORK');

        $product = $this->resolve_product($input, $network->id, 'DATA_PIN');
        if (!$product) return $this->err('That data PIN plan is unavailable', 'NO_PRODUCT');
        if ($product->price === null) return $this->err('That data PIN plan has no price', 'NO_PRICE');

        $qty = (int)($input['quantity'] ?? 1);
        if ($qty < 1 || $qty > 20) return $this->err('Quantity must be between 1 and 20', 'BAD_QUANTITY');

        $business_name = trim((string)($input['business_name'] ?? ''));
        if ($this->text_len($business_name) > 64) {
            return $this->err('Business name must be 64 characters or fewer', 'BAD_INPUT');
        }

        $plan_code = (string)($product->provider_code ?: $product->code);
        $extra = array('quantity' => $qty, 'plan_code' => $plan_code);
        if ($business_name !== '') $extra['business_name'] = $business_name;

        return $this->purchase($user, array(
            'service_type' => 'DATA_PIN',
            'network'      => $network,
            'product'      => $product,
            'amount'       => bcmul($this->money($product->price), (string)$qty, 8),
            'face_value'   => $product->face_value,
            'recipient'    => $plan_code.' x'.$qty,
            'extra'        => $extra,
            'input'        => $input,
            'payload'      => array(
                'network_code'  => $network->code,
                'plan_code'     => $plan_code,
                'quantity'      => $qty,
                'business_name' => $business_name,
            ),
            'call'         => 'data_pin',
        ));
    }

    /**
     * Send bulk SMS.
     *
     * Price on vtu_products is per SMS page per recipient. Server computes
     * recipient_count and message_pages and never trusts a client amount.
     *
     * @param array $input network (BULK-SMS), product?, sender_name, recipients, message, subject?
     */
    public function bulk_sms($user, array $input) {
        $network = $this->resolve_network($input, 'BULK_SMS');
        if (!$network) return $this->err('Bulk SMS is unavailable right now', 'NO_NETWORK');

        $product = !empty($input['product'])
            ? $this->resolve_product($input, $network->id, 'BULK_SMS')
            : $this->variable_product($network->id, 'BULK_SMS');
        if (!$product) return $this->err('Bulk SMS is unavailable right now', 'NO_PRODUCT');
        if ($product->price === null) return $this->err('Bulk SMS has no price configured', 'NO_PRICE');

        $sender_name = trim((string)($input['sender_name'] ?? ''));
        $sender_len = $this->text_len($sender_name);
        if ($sender_len < 2 || $sender_len > 11) {
            return $this->err('Sender ID must be between 2 and 11 characters', 'BAD_SENDER');
        }

        $parsed = StandardVtuNgTools::parse_recipients($input['recipients'] ?? '');
        if (empty($parsed['ok'])) {
            return $this->err($parsed['error'], 'BAD_RECIPIENTS');
        }

        $message = trim((string)($input['message'] ?? ''));
        $msg_len = $this->text_len($message);
        if ($msg_len < 1 || $msg_len > 918) {
            return $this->err('Message must be between 1 and 918 characters', 'BAD_MESSAGE');
        }

        $subject = trim((string)($input['subject'] ?? ''));
        if ($this->text_len($subject) > 64) {
            return $this->err('Subject must be 64 characters or fewer', 'BAD_SUBJECT');
        }

        $pages = StandardVtuNgTools::sms_pages($message);
        $units = $parsed['count'] * $pages;
        $charge = bcmul($this->money($product->price), (string)$units, 8);
        if (bccomp($charge, '0', 8) <= 0) {
            return $this->err('Order total must be greater than zero', 'BAD_AMOUNT');
        }

        $extra = array(
            'sender_name'     => $sender_name,
            'recipient_count' => $parsed['count'],
            'message_pages'   => $pages,
            'recipients'      => $parsed['recipients'],
            'message'         => $message,
        );
        if ($subject !== '') $extra['subject'] = $subject;

        return $this->purchase($user, array(
            'service_type' => 'BULK_SMS',
            'network'      => $network,
            'product'      => $product,
            'amount'       => $charge,
            'face_value'   => $charge,
            'recipient'    => $sender_name.' ('.$parsed['count'].' recipients, '.$pages.' pg)',
            'extra'        => $extra,
            'input'        => $input,
            'payload'      => array(
                'sender_name'   => $sender_name,
                'recipients'    => $parsed['recipients'],
                'message'       => $message,
                'subject'       => $subject,
                'message_pages' => $pages,
            ),
            'call'         => 'bulk_sms',
        ));
    }

    /**
     * Place a social media engagement order via VTU provider (/api/smm).
     *
     * Price on vtu_products is per 1,000 units.
     *
     * @param array $input network (SVT-IG|...), product (followers|likes|views|subscribers), link, quantity
     */
    public function smm($user, array $input) {
        $network = $this->resolve_network($input, 'SMM');
        if (!$network) return $this->err('Unknown platform', 'NO_NETWORK');

        $product = $this->resolve_product($input, $network->id, 'SMM');
        if (!$product) return $this->err('That social media service is unavailable', 'NO_PRODUCT');
        if ($product->price === null) return $this->err('That service has no price', 'NO_PRICE');

        $link = trim((string)($input['link'] ?? ''));
        if ($this->text_len($link) < 8 || $this->text_len($link) > 255
                || !preg_match('~^https?://[^\s/$.?#].[^\s]*$~i', $link)) {
            return $this->err('Enter a valid URL starting with http:// or https://', 'BAD_LINK');
        }

        $qty = (int)($input['quantity'] ?? 0);
        if ($qty < 10 || $qty > 100000) {
            return $this->err('Quantity must be between 10 and 100,000', 'BAD_QUANTITY');
        }

        $charge = bcdiv(bcmul($this->money($product->price), (string)$qty, 8), '1000', 8);
        if (bccomp($charge, '0', 8) <= 0) {
            return $this->err('Order total must be greater than zero', 'BAD_AMOUNT');
        }

        $service_key = strtolower((string)($product->provider_code ?: $product->code));
        return $this->purchase($user, array(
            'service_type' => 'SMM',
            'network'      => $network,
            'product'      => $product,
            'amount'       => $charge,
            'face_value'   => $charge,
            'recipient'    => $this->clip($link, 64),
            'extra'        => array(
                'platform' => $network->code,
                'service'  => $service_key,
                'link'     => $link,
                'quantity' => $qty,
            ),
            'input'        => $input,
            'payload'      => array(
                'network_code'   => $network->code,
                'variation_code' => $service_key,
                'link'           => $link,
                'quantity'       => $qty,
            ),
            'call'         => 'smm',
        ));
    }

    /**
     * Fund a sportsbook betting wallet.
     *
     * Variable amount between min_amount and max_amount, plus flat surcharge
     * stored in vtu_products.price (may be 0).
     *
     * @param array $input network (BET9JA|SPORTYBET|1XBET|BETWAY), customer_id, amount
     */
    public function betting($user, array $input) {
        $network = $this->resolve_network($input, 'BETTING');
        if (!$network) return $this->err('Unknown betting platform', 'NO_NETWORK');

        $product = $this->variable_product($network->id, 'BETTING');
        if (!$product) return $this->err('That betting platform is unavailable', 'NO_PRODUCT');

        $customer_id = trim((string)($input['customer_id'] ?? ''));
        $cid_len = $this->text_len($customer_id);
        if ($cid_len < 2 || $cid_len > 64) {
            return $this->err('Enter a valid betting customer ID or username', 'BAD_CUSTOMER_ID');
        }

        $face = $this->money($input['amount'] ?? 0);
        $bounds = $this->check_bounds($face, $product);
        if ($bounds) return $this->err($bounds, 'BAD_AMOUNT');
        if (bccomp($face, '100', 8) < 0 || bccomp($face, '100000', 8) > 0) {
            return $this->err('Amount must be between '.marvy_naira(100).' and '.marvy_naira(100000), 'BAD_AMOUNT');
        }

        $surcharge = $product->price !== null ? $this->money($product->price) : '0.00000000';
        $charge = bcadd($face, $surcharge, 8);

        return $this->purchase($user, array(
            'service_type' => 'BETTING',
            'network'      => $network,
            'product'      => $product,
            'amount'       => $charge,
            'face_value'   => $face,
            'recipient'    => $this->clip($customer_id, 64),
            'extra'        => array(
                'provider'      => strtolower($network->code),
                'customer_id'   => $customer_id,
                'amount_funded' => (float)$face,
                'surcharge'     => (float)$surcharge,
            ),
            'input'        => $input,
            'payload'      => array(
                'network_code' => $network->code,
                'provider'     => strtolower($network->code),
                'customer_id'  => $customer_id,
                'amount'       => $face,
            ),
            'call'         => 'betting',
        ));
    }

    /**
     * Create a USD or NGN virtual card.
     *
     * Initial funding is chosen by the customer within min_amount..max_amount;
     * vtu_products.price is the card creation fee added on top.
     *
     * @param array $input network (VCARD-USD|VCARD-NGN), card_holder, amount (initial_funding)
     */
    public function virtual_card($user, array $input) {
        $network = $this->resolve_network($input, 'VIRTUAL_CARD');
        if (!$network) return $this->err('Unknown card type', 'NO_NETWORK');

        $product = $this->variable_product($network->id, 'VIRTUAL_CARD');
        if (!$product) return $this->err('That virtual card is unavailable', 'NO_PRODUCT');

        $card_holder = trim((string)($input['card_holder'] ?? ''));
        $holder_len = $this->text_len($card_holder);
        if ($holder_len < 2 || $holder_len > 64) {
            return $this->err('Enter the cardholder name (2 to 64 characters)', 'BAD_HOLDER');
        }

        $funding = $this->money($input['initial_funding'] ?? $input['amount'] ?? 0);
        $bounds = $this->check_bounds($funding, $product);
        if ($bounds) return $this->err($bounds, 'BAD_AMOUNT');
        if (bccomp($funding, '2000', 8) < 0 || bccomp($funding, '200000', 8) > 0) {
            return $this->err('Initial funding must be between '.marvy_naira(2000).' and '.marvy_naira(200000), 'BAD_AMOUNT');
        }

        $creation_fee = $product->price !== null ? $this->money($product->price) : '0.00000000';
        $charge = bcadd($funding, $creation_fee, 8);
        $card_type = strtoupper($network->code) === 'VCARD-NGN' ? 'naira' : 'virtual';

        return $this->purchase($user, array(
            'service_type' => 'VIRTUAL_CARD',
            'network'      => $network,
            'product'      => $product,
            'amount'       => $charge,
            'face_value'   => $funding,
            'recipient'    => $this->clip($card_holder, 64),
            'recipient_name' => $this->clip($card_holder, 128),
            'extra'        => array(
                'card_type'       => $card_type,
                'card_holder'     => $card_holder,
                'initial_funding' => (float)$funding,
                'creation_fee'    => (float)$creation_fee,
            ),
            'input'        => $input,
            'payload'      => array(
                'network_code'    => $network->code,
                'card_type'       => $card_type,
                'card_holder'     => $card_holder,
                'initial_funding' => $funding,
            ),
            'call'         => 'virtual_card',
        ));
    }

    /**
     * Resolve a meter or smartcard to a customer name before purchase.
     * Read-only: no wallet involvement, so it does not go through the engine.
     */
    public function verify($input) {
        $type = strtoupper($input['service_type'] ?? 'ELECTRICITY');
        $network = $this->resolve_network($input, $type);
        if (!$network) return $this->err('Unknown provider', 'NO_NETWORK');

        $provider = $this->provider_for($network);
        if (!$provider) return $this->err('No provider configured', 'NO_PROVIDER');

        try {
            $adapter = $this->ci->provider_manager->adapter($provider, Provider_manager::FAMILY_VTU);
            $res = $adapter->verify(array(
                'meter'      => $input['meter'] ?? null,
                'smartcard'  => $input['smartcard'] ?? null,
                'disco_code' => $network->code,
                'meter_type' => strtoupper($input['meter_type'] ?? 'PREPAID'),
            ));
        } catch (Exception $e) {
            log_message('error', 'VTU verify failed: '.$e->getMessage());
            return $this->err('Could not verify that account right now', 'PROVIDER_ERROR');
        }
        if (empty($res['ok'])) {
            return $this->err($res['error'] ?? 'Account not found', 'NOT_FOUND');
        }
        return array('ok' => true, 'name' => $res['name'], 'address' => $res['address'] ?? null);
    }

    /* ------------------------------------------------------------------ */

    /** Everything shared by all VTU purchase types. */
    private function purchase($user, array $s) {
        $call = $s['call'];
        $provider = $this->provider_for($s['network'], $s['product'], $call);
        if (!$provider) return $this->err('No active provider supports this service right now', 'NO_PROVIDER');

        $product = $s['product'];
        $network = $s['network'];
        $payload = $s['payload'];
        $base_extra = !empty($s['extra']) && is_array($s['extra']) ? $s['extra'] : array();

        // VTU products and variable airtime/electricity amounts are always
        // denominated in NGN (₦). Convert into the panel's base accounting
        // currency before handing off to TransactionEngine when the panel's
        // base currency is not NGN (e.g. USD).
        $charge_amount = $s['amount'];
        if (marvy_base_currency() !== 'NGN') {
            $charge_amount = marvy_to_base_money($s['amount'], 'NGN');
            if ($charge_amount === null) {
                return $this->err(
                    'NGN exchange rate is not configured — enable NGN with a valid rate in Admin > Currencies before selling VTU',
                    'CURRENCY_UNAVAILABLE'
                );
            }
        }

        // Frozen provider cost (in NGN), for margin reporting (§15).
        $provider_cost = null;
        if (isset($product->provider_cost) && $product->provider_cost !== null) {
            $provider_cost = $this->money($product->provider_cost);
            if (in_array($s['service_type'], array('EXAM_PIN', 'RECHARGE_PIN', 'DATA_PIN'), true)
                && isset($base_extra['quantity'])) {
                $provider_cost = bcmul($provider_cost, (string)$base_extra['quantity'], 8);
            } elseif ($s['service_type'] === 'BULK_SMS'
                && isset($base_extra['recipient_count'], $base_extra['message_pages'])) {
                $provider_cost = bcmul(
                    $provider_cost,
                    (string)((int)$base_extra['recipient_count'] * (int)$base_extra['message_pages']),
                    8
                );
            } elseif ($s['service_type'] === 'SMM' && isset($base_extra['quantity'])) {
                $provider_cost = bcdiv(bcmul($provider_cost, (string)$base_extra['quantity'], 8), '1000', 8);
            } elseif (in_array($s['service_type'], array('BETTING', 'VIRTUAL_CARD'), true)
                && isset($s['face_value'])) {
                $provider_cost = bcadd($this->money($s['face_value']), $provider_cost, 8);
            }
        }

        $manager = $this->ci->provider_manager;
        $tx_model = $this->ci->Vtu_transaction_model;
        $provider_log = $this->ci->Provider_transaction_model;

        return $this->ci->transactionengine->execute($user, array(
            'service_domain'  => 'VTU',
            'service_type'    => $s['service_type'],
            'service_id'      => $product->id,
            'provider_id'     => $provider->id,
            'amount'          => $charge_amount,
            'provider_cost'   => $provider_cost,
            'idempotency_key' => $s['input']['idempotency_key'] ?? null,
            'source'          => $s['input']['source'] ?? 'WEB',
            // A coupon, when the customer presented one on the purchase form.
            // TransactionEngine owns the whole quote/reserve/attach sequence.
            'coupon_code'     => $s['input']['coupon_code'] ?? null,
            'metadata'        => array('network' => $network->code, 'product' => $product->code),

            // Domain detail row, written before the provider is called so a
            // failed purchase still shows what was attempted.
            'detail' => function ($tx_id) use ($s, $network, $product, $tx_model, $base_extra) {
                $tx_model->create(array(
                    'service_transaction_id' => $tx_id,
                    'network_id'     => $network->id,
                    'product_id'     => $product->id,
                    'service_type'   => $s['service_type'],
                    'recipient'      => $this->clip((string)$s['recipient'], 64),
                    'recipient_name' => isset($s['recipient_name']) && $s['recipient_name'] !== null
                        ? $this->clip((string)$s['recipient_name'], 128) : null,
                    'variation_code' => $product->provider_code ?: $product->code,
                    'face_value'     => $s['face_value'] ?? null,
                    'extra'          => $base_extra ? json_encode($base_extra) : null,
                    'created_at'     => gmdate('Y-m-d H:i:s'),
                ));
            },

            'dispatch' => function ($tx) use ($manager, $provider, $call, $payload,
                                              $tx_model, $provider_log, $base_extra) {
                $payload['reference'] = $tx->public_id;
                $started = microtime(true);
                $adapter = $manager->adapter($provider, Provider_manager::FAMILY_VTU);
                if (!is_callable(array($adapter, $call))) {
                    return array('ok' => false, 'error' => 'Selected provider does not support this service.');
                }
                $res = $adapter->$call($payload);
                $latency = (int)round((microtime(true) - $started) * 1000);

                $provider_log->record(array(
                    'provider_id'            => $provider->id,
                    'service_transaction_id' => $tx->id,
                    'action'                 => 'PURCHASE',
                    'provider_reference'     => $res['reference'] ?? null,
                    'status'                 => !empty($res['ok']) ? 'SUCCESS' : 'FAILED',
                    'cost'                   => $res['cost'] ?? null,
                    'latency_ms'             => $latency,
                    'error'                  => $res['error'] ?? null,
                ));

                // Tokens, units, PIN arrays and vendor response metadata.
                if (!empty($res['ok']) && !empty($res['detail']) && is_array($res['detail'])) {
                    $update = array();
                    if (!empty($res['detail']['token'])) {
                        $update['token'] = substr((string)$res['detail']['token'], 0, 128);
                    }
                    if (!empty($res['detail']['units'])) {
                        $update['units'] = substr((string)$res['detail']['units'], 0, 64);
                    }
                    if (!empty($res['detail']['extra']) && is_array($res['detail']['extra'])) {
                        $update['extra'] = json_encode(array_merge($base_extra, $res['detail']['extra']));
                    }
                    if ($update) {
                        $tx_model->update_for_transaction($tx->id, $update);
                    }
                }
                return $res;
            },
        ));
    }

    /** The provider that should handle this product (and optional method). */
    private function provider_for($network, $product = null, $required_method = null) {
        if ($product && !empty($product->provider_id)) {
            $p = $this->ci->Provider_model->find_by_id($product->provider_id);
            if ($p && $p->status === 'ACTIVE') {
                if ($required_method === null || $this->supports($p, $required_method)) return $p;
                return null;
            }
        }
        $rows = $this->ci->Provider_model->find_by(array('status' => 'ACTIVE'));
        $supported = Provider_manager::supported_types(Provider_manager::FAMILY_VTU);
        foreach ($rows as $row) {
            if (!in_array(strtoupper($row->api_type), $supported, true)) continue;
            if ($required_method === null || $this->supports($row, $required_method)) {
                return $row;
            }
        }
        return null;
    }

    private function supports($provider, $method) {
        try {
            $adapter = $this->ci->provider_manager->adapter($provider, Provider_manager::FAMILY_VTU);
            return is_callable(array($adapter, $method));
        } catch (Throwable $e) {
            return false;
        }
    }

    private function text_len($value) {
        return function_exists('mb_strlen') ? mb_strlen((string)$value, 'UTF-8') : strlen((string)$value);
    }

    private function clip($value, $max) {
        $value = (string)$value;
        return function_exists('mb_substr') ? mb_substr($value, 0, $max, 'UTF-8') : substr($value, 0, $max);
    }

    private function resolve_network(array $input, $service_type) {
        $key = $input['network'] ?? $input['network_code'] ?? null;
        if ($key === null || $key === '') return null;
        $row = ctype_digit((string)$key)
            ? $this->ci->Vtu_network_model->find_by_id((int)$key)
            : $this->ci->Vtu_network_model->find_by_code(strtoupper((string)$key));
        if (!$row || !$row->is_active) return null;
        if (strtoupper($row->service_type) !== strtoupper($service_type)) return null;
        return $row;
    }

    private function resolve_product(array $input, $network_id, $service_type) {
        $key = $input['product'] ?? $input['product_code'] ?? null;
        if ($key === null || $key === '') return null;
        $row = ctype_digit((string)$key)
            ? $this->ci->Vtu_product_model->find_active((int)$key)
            : $this->ci->Vtu_product_model->find_by_code($network_id, $service_type, (string)$key);
        if (!$row || !$row->is_active) return null;
        if ((int)$row->network_id !== (int)$network_id) return null;
        return $row;
    }

    /** The single variable-amount row for a network (airtime, electricity). */
    private function variable_product($network_id, $service_type) {
        $rows = $this->ci->Vtu_product_model->active_for($network_id, $service_type);
        return $rows ? $rows[0] : null;
    }

    private function check_bounds($amount, $product) {
        if (bccomp($amount, '0', 8) <= 0) return 'Enter an amount greater than zero';
        if ($product->min_amount !== null
            && bccomp($amount, $this->money($product->min_amount), 8) < 0) {
            return 'Minimum is '.marvy_naira($product->min_amount);
        }
        if ($product->max_amount !== null
            && bccomp($amount, $this->money($product->max_amount), 8) > 0) {
            return 'Maximum is '.marvy_naira($product->max_amount);
        }
        return null;
    }

    /** face less discount%, never below zero. */
    private function discounted($face, $discount_percent) {
        $pct = $this->money($discount_percent ?: 0);
        if (bccomp($pct, '0', 8) <= 0) return $face;
        $off = bcdiv(bcmul($face, $pct, 8), '100', 8);
        $net = bcsub($face, $off, 8);
        return bccomp($net, '0', 8) < 0 ? '0.00000000' : $net;
    }

    /**
     * The phone number a live vendor notifies about a bill payment.
     *
     * Cable, electricity and exam purchases have no MSISDN of their own, but
     * VTpass requires `phone` on every /pay and rejects the request without
     * one. Prefer what the customer typed, fall back to their account phone,
     * and only then to a placeholder — a purchase must not be blocked because
     * a profile field is empty, but it should reach the right person when it
     * can.
     */
    private function contact_phone($user, array $input) {
        foreach (array($input['phone'] ?? null,
                       is_object($user) ? ($user->phone ?? null) : null) as $candidate) {
            $msisdn = $this->normalise_msisdn((string)$candidate);
            if ($msisdn) return $msisdn;
        }
        return null;
    }

    private function normalise_msisdn($raw) {
        $raw = preg_replace('/[\s\-()]/', '', (string)$raw);
        if (!preg_match(self::MSISDN_PATTERN, $raw, $m)) return null;
        return '0'.$m[1];
    }

    private function money($v) { return number_format((float)$v, 8, '.', ''); }

    /**
     * Settle a purchase a provider webhook says reached a final state.
     *
     * VTpass pushes transaction updates to the webhook with no signature at
     * all (vtpass.com/documentation, transaction-update webhook), so the push
     * is treated as a *hint*, never as a verdict: the only thing taken from it
     * is the request_id, and the provider is asked through its own /requery
     * before any money moves. Settlement then flows through the same
     * TransactionEngine transition the cron uses — a FAILED there refunds the
     * customer, a SUCCESSFUL marks delivery — so a webhook and a cron tick can
     * never disagree about what a status means.
     *
     * An unknown or already-settled reference is a quiet no-op: the provider
     * is not even asked, and no probe can move money.
     *
     * @param string $reference the request_id we sent the provider
     * @return array{ok:bool, matched?:bool, settled?:bool, status?:string, error?:string}
     */
    public function settle_from_provider_update($reference) {
        $reference = trim((string)$reference);
        if ($reference === '') return array('ok' => true, 'matched' => false);

        $tx = $this->ci->Service_transaction_model->pending_by_provider_reference('VTU', $reference);
        if (!$tx) return array('ok' => true, 'matched' => false);

        $provider = !empty($tx->provider_id)
            ? $this->ci->Provider_model->find_by_id($tx->provider_id) : null;
        if (!$provider) {
            log_message('error', 'vtpass webhook: purchase '.$tx->id.' has no provider to ask');
            return array('ok' => true, 'matched' => true, 'settled' => false,
                'error' => 'No provider configured for that purchase');
        }

        try {
            // The provider was ASKED, not told: the push carries no signature,
            // so /requery with our own request_id is the only trusted answer.
            // The family constant is read defensively so this path also runs
            // under a harness that stubs the manager without the registry.
            $family = defined('Provider_manager::FAMILY_VTU') ? Provider_manager::FAMILY_VTU : 'VTU';
            $adapter = $this->ci->provider_manager->adapter($provider, $family);
            $res = $adapter->status($reference);
        } catch (Throwable $e) {
            log_message('error', 'vtpass webhook requery threw: '.$e->getMessage());
            return array('ok' => true, 'matched' => true, 'settled' => false,
                'error' => 'Could not reach the provider to confirm the update');
        }

        if (empty($res['ok']) || empty($res['status'])) {
            // Unreachable or unusable: leave the purchase settling — the cron
            // sweep asks again, and a webhook must never guess a verdict.
            return array('ok' => true, 'matched' => true, 'settled' => false,
                'error' => $res['error'] ?? 'The provider could not confirm the update');
        }

        $status = strtoupper((string)$res['status']);
        if (!in_array($status, array('SUCCESSFUL', 'FAILED'), true)) {
            // Still in flight — nothing to settle.
            return array('ok' => true, 'matched' => true, 'settled' => false, 'status' => $status);
        }

        if ($status === 'SUCCESSFUL' && isset($this->ci->Vtu_transaction_model)) {
            $existing = $this->ci->Vtu_transaction_model->for_transaction($tx->id);
            $prev = ($existing && !empty($existing->extra)) ? json_decode((string)$existing->extra, true) : array();
            if (!is_array($prev)) $prev = array();
            $has_new_pins = !empty($res['detail']['token']) || !empty($res['detail']['extra']['pins']);
            if (!empty($prev['pins_pending']) && !$has_new_pins) {
                return array('ok' => true, 'matched' => true, 'settled' => false, 'status' => 'PROCESSING');
            }
            if (!empty($res['detail']) && is_array($res['detail'])) {
                $update = array();
                if (!empty($res['detail']['token'])) {
                    $update['token'] = substr((string)$res['detail']['token'], 0, 128);
                }
                if (!empty($res['detail']['units'])) {
                    $update['units'] = substr((string)$res['detail']['units'], 0, 64);
                }
                if (!empty($res['detail']['extra']) && is_array($res['detail']['extra'])) {
                    unset($prev['pins_pending'], $prev['card_pending']);
                    $update['extra'] = json_encode(array_merge($prev, $res['detail']['extra']));
                }
                if ($update) {
                    $this->ci->Vtu_transaction_model->update_for_transaction($tx->id, $update);
                }
            }
        }

        // FAILED refunds automatically inside the engine, exactly as the cron's
        // vtu_status sweep would.
        $this->ci->transactionengine->transition(
            $tx->id, $status, 'PROVIDER',
            $status === 'FAILED' ? 'Provider reported failure' : null
        );

        return array('ok' => true, 'matched' => true, 'settled' => true, 'status' => $status);
    }

    private function err($message, $code) {
        return array('ok' => false, 'error' => $message, 'code' => $code);
    }
}
