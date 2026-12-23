<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Shared service definitions and validators for standardvtu.com.ng.
 *
 * Used both by the super-admin tools page (/admin/standardvtu, which spends
 * the operator's vendor wallet directly) and by the customer-facing VTU
 * adapter/service paths (recharge PIN, data PIN, bulk SMS, SMM, betting,
 * virtual cards). `transfer` is marked admin_only and is never exposed to
 * customers because it sends money out of the operator's StandardVTU wallet.
 *
 * Field types: select (options), text (min/max length), int and money
 * (min/max value), textarea. Limits are the vendor's documented ones.
 */
class StandardVtuNgTools {

    public static function services() {
        $network  = self::select('Network', array('mtn', 'airtel', 'glo', '9mobile'));
        $quantity = self::field('Quantity', 'int', 1, 20);
        return array(
            'recharge-pin' => array('label' => 'Recharge card PINs', 'fields' => array(
                'network'  => $network,
                'amount'   => self::select('Face value (NGN)', array('50', '100', '200', '300', '500', '1000')),
                'quantity' => $quantity,
            ), 'note' => 'If the API reply omits PINs, the order stays processing for manual collection from StandardVTU.'),
            'data-pin' => array('label' => 'Data PINs / vouchers', 'fields' => array(
                'network'       => $network,
                'plan_code'     => self::field('Plan code (e.g. MTN-1GB)', 'text', 1, 64),
                'quantity'      => $quantity,
                'business_name' => self::field('Business name on card', 'text', 0, 64, false),
            ), 'note' => 'If the API reply omits PINs, the order stays processing for manual collection from StandardVTU.'),
            'exam-pin' => array('label' => 'Exam PINs (incl. NABTEB)', 'no_reference' => true, 'fields' => array(
                'exam_type' => self::select('Exam', array('waec', 'neco', 'nabteb')),
                'quantity'  => self::field('Quantity', 'int', 1, 10),
                'phone'     => self::field('Recipient phone', 'text', 10, 16),
            )),
            'bulk-sms' => array('label' => 'Bulk SMS', 'fields' => array(
                'sender_name' => self::field('Sender ID', 'text', 2, 11),
                'recipients'  => self::field('Phone numbers, comma separated (max 500)', 'textarea', 10, 8000),
                'message'     => self::field('Message', 'textarea', 1, 918),
                'subject'     => self::field('Subject', 'text', 0, 64, false),
            )),
            'smm' => array('label' => 'Social media order', 'fields' => array(
                'platform' => self::select('Platform', array('instagram', 'facebook', 'youtube', 'tiktok')),
                'service'  => self::select('Service', array('followers', 'likes', 'views', 'subscribers')),
                'link'     => self::field('Profile or post URL', 'text', 8, 255),
                'quantity' => self::field('Quantity', 'int', 10, 100000),
            )),
            'betting' => array('label' => 'Betting wallet funding', 'fields' => array(
                'provider'    => self::select('Bookmaker', array('bet9ja', 'sportybet', '1xbet', 'betway')),
                'customer_id' => self::field('Customer ID / username', 'text', 2, 64),
                'amount'      => self::field('Amount (NGN)', 'money', 100, 100000),
            )),
            'virtual-card' => array('label' => 'Virtual card', 'fields' => array(
                'card_type'       => self::select('Card type', array('virtual', 'naira')),
                'card_holder'     => self::field('Cardholder name', 'text', 2, 64),
                'initial_funding' => self::field('Initial funding (NGN)', 'money', 2000, 200000),
            ), 'note' => '"virtual" is a USD card, "naira" an NGN card. Full PAN and CVV are on StandardVTU only.'),
            'transfer' => array('label' => 'Wallet transfer', 'admin_only' => true, 'fields' => array(
                'recipient' => self::field('Recipient username, email or phone', 'text', 3, 128),
                'amount'    => self::field('Amount (NGN)', 'money', 1, 10000000),
                'narration' => self::field('Narration', 'text', 0, 128, false),
            ), 'note' => 'Admin only — sends real money from your StandardVTU vendor wallet to another StandardVTU user. Never exposed to customers.'),
        );
    }

    /** Allowed transaction status filter values for GET /api/transactions. */
    public static function transaction_statuses() {
        return array('pending', 'processing', 'successful', 'failed', 'reversed');
    }

    /** Allowed transaction service filter values for GET /api/transactions. */
    public static function transaction_services() {
        return array(
            'airtime', 'data', 'cable_tv', 'electricity', 'exam_pin',
            'recharge_pin', 'data_pin', 'bulk_sms', 'smm', 'betting',
            'virtual_card', 'transfer',
        );
    }

    /**
     * Parse and validate a comma/newline-separated recipient phone list.
     *
     * @return array{ok:bool,recipients?:string,numbers?:array,count?:int,error?:string}
     */
    public static function parse_recipients($raw) {
        $parts = preg_split('/[,\r\n;]+/', (string)$raw);
        $numbers = array();
        $seen = array();
        foreach ($parts as $part) {
            $num = preg_replace('/[\s\-()]/', '', trim($part));
            if ($num === '') continue;
            if (!preg_match('/^\+?\d{10,15}$/', $num)) {
                return self::bad('Enter 1 to 500 valid phone numbers, separated by commas.');
            }
            if (!isset($seen[$num])) {
                $seen[$num] = true;
                $numbers[] = $num;
            }
        }
        if (!$numbers || count($numbers) > 500) {
            return self::bad('Enter 1 to 500 valid phone numbers, separated by commas.');
        }
        return array(
            'ok'         => true,
            'numbers'    => $numbers,
            'count'      => count($numbers),
            'recipients' => implode(',', $numbers),
        );
    }

    /**
     * Count SMS billing pages for a message body.
     *
     * GSM-7 basic text fits 160 chars in 1 page or 153 chars/page multipart;
     * non-ASCII / Unicode text fits 70 chars in 1 page or 67 chars/page.
     */
    public static function sms_pages($message) {
        $message = (string)$message;
        if ($message === '') return 0;
        $len = function_exists('mb_strlen') ? mb_strlen($message, 'UTF-8') : strlen($message);
        $is_unicode = preg_match('/[^\x20-\x7E\r\n\t]/', $message) === 1;
        $single = $is_unicode ? 70 : 160;
        $multi  = $is_unicode ? 67 : 153;
        return $len <= $single ? 1 : (int)ceil($len / $multi);
    }

    /** @return array{ok:bool,body?:array,error?:string} */
    public static function validate($service, array $input) {
        $all = self::services();
        if (!isset($all[$service])) return array('ok' => false, 'error' => 'Unknown service.');
        $body = array();
        foreach ($all[$service]['fields'] as $name => $f) {
            $value = isset($input[$name]) && is_scalar($input[$name]) ? trim((string)$input[$name]) : '';
            if ($value === '') {
                if ($f['required']) return self::bad($f['label'].' is required.');
                continue;
            }
            if ($f['type'] === 'select') {
                if (!in_array($value, $f['options'], true)) return self::bad('Choose a valid '.$f['label'].'.');
                if ($name === 'amount') $value = (int)$value;
            } elseif ($f['type'] === 'int' || $f['type'] === 'money') {
                $pattern = $f['type'] === 'int' ? '/^\d+$/' : '/^\d+(\.\d{1,2})?$/';
                if (!preg_match($pattern, $value) || $value < $f['min'] || $value > $f['max']) {
                    return self::bad($f['label'].' must be between '.$f['min'].' and '.$f['max'].'.');
                }
                $value = $f['type'] === 'int' ? (int)$value : (float)$value;
            } else {
                $length = function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
                if ($length < $f['min'] || $length > $f['max']) {
                    return self::bad($f['label'].' must be '.$f['min'].' to '.$f['max'].' characters.');
                }
            }
            $body[$name] = $value;
        }
        if ($service === 'bulk-sms') {
            $parsed = self::parse_recipients($body['recipients']);
            if (empty($parsed['ok'])) return $parsed;
            $body['recipients'] = $parsed['recipients'];
        }
        if ($service === 'smm' && !preg_match('~^https?://[^\s/$.?#].[^\s]*$~i', $body['link'])) {
            return self::bad('Enter a full link starting with http:// or https://.');
        }
        return array('ok' => true, 'body' => $body);
    }

    private static function field($label, $type, $min, $max, $required = true) {
        return compact('label', 'type', 'min', 'max', 'required');
    }

    private static function select($label, array $options) {
        return array('label' => $label, 'type' => 'select', 'options' => $options, 'required' => true);
    }

    private static function bad($error) {
        return array('ok' => false, 'error' => $error);
    }
}
