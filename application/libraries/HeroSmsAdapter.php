<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require_once __DIR__.'/NumberProviderInterface.php';
require_once __DIR__.'/SecureHttpClient.php';

/**
 * HeroSMS customer API: short-lived SMS activations, not partner inventory
 * or long-term rentals. See https://hero-sms.com/api.
 *
 * Purchases, offers and OTPs use the JSON API and Authorization: ApiKey.
 * HeroSMS documents balance and terminal status only on its SMS-Activate
 * compatibility API, which requires api_key in the query. Those calls have
 * redirects disabled and opt into SecureHttpClient's query redaction.
 *
 * Purchases are never retried. An indeterminate purchase is returned as
 * uncertain so NumberService can hold it for manual reconciliation instead
 * of buying again or pretending that HeroSMS rejected it.
 */
class HeroSmsAdapter implements NumberProviderInterface {
    const BASE_URL = 'https://hero-sms.com/api/v1';
    const COMPAT_URL = 'https://hero-sms.com/stubs/handler_api.php';

    // IDs from HeroSMS's getCountries and getServicesList. Only the panel's
    // existing catalogue is imported; extra countries/services can be mapped
    // in retry_policy.herosms or with the catalogue's vendor mapping fields.
    private static $countries = array(
        'NG' => '19', 'GH' => '38', 'KE' => '8', 'ZA' => '31',
        'GB' => '16', 'UK' => '16', 'US' => '187', 'CA' => '36',
        'IN' => '22', 'ID' => '6', 'BR' => '73', 'FR' => '78',
    );
    private static $services = array(
        'WHATSAPP' => 'wa', 'TELEGRAM' => 'tg', 'FACEBOOK' => 'fb',
        'INSTAGRAM' => 'ig', 'GOOGLE' => 'go', 'TWITTER' => 'tw',
        'TIKTOK' => 'lf', 'DISCORD' => 'ds', 'UBER' => 'ub',
        'AMAZON' => 'am', 'OTHER' => 'ot',
    );

    private $provider;
    private $http;
    private $base;
    private $config;
    private $country_map;
    private $service_map;
    private $currency;
    private $timeout_seconds;

    public function __construct($provider, $http = null) {
        $this->provider = $provider;
        // Provider_manager injects a shared HTTP client. Pass the configured
        // per-provider timeout on each request instead of relying only on the
        // client's constructor; curl's timeout here is in whole seconds.
        $timeout_ms = isset($provider->timeout_ms) ? (int)$provider->timeout_ms : 15000;
        $this->timeout_seconds = min(60, max(1, (int)ceil($timeout_ms / 1000)));
        $this->http = $http ?: new SecureHttpClient(array('timeout' => $this->timeout_seconds));
        $url = trim((string)($provider->api_url ?? ''));
        $this->base = self::normalize_base($url === '' ? self::BASE_URL : $url);
        $policy = json_decode((string)($provider->retry_policy ?? ''), true);
        $this->config = is_array($policy) && isset($policy['herosms']) && is_array($policy['herosms'])
            ? $policy['herosms'] : array();
        $this->country_map = array_merge(self::$countries, $this->upper_keys($this->config['countries'] ?? array()));
        $this->service_map = array_merge(self::$services, $this->upper_keys($this->config['services'] ?? array()));

        $currency = $this->env('HEROSMS_CURRENCY');
        if ($currency === '') $currency = (string)($this->config['currency'] ?? ($provider->currency ?? ''));
        $this->currency = strtoupper(trim($currency));
        if (!in_array($this->currency, array('USD', 'EUR', 'CNY'), true)) {
            throw new RuntimeException('Set the HeroSMS account currency to USD, EUR or CNY before syncing or buying.');
        }
    }

    /** Refuse partner URLs, arbitrary hosts, credentials, queries and redirects. */
    public static function normalize_base($url) {
        $p = parse_url(trim((string)$url));
        if (!is_array($p)
            || strtolower((string)($p['scheme'] ?? '')) !== 'https'
            || strtolower((string)($p['host'] ?? '')) !== 'hero-sms.com'
            || (isset($p['port']) && (int)$p['port'] !== 443)
            || isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment'])
            || !in_array(rtrim((string)($p['path'] ?? ''), '/'), array('', '/api/v1'), true)) {
            throw new RuntimeException('HeroSMS customer API URL must be https://hero-sms.com/api/v1 (not the partner dashboard).');
        }
        return self::BASE_URL;
    }

    /**
     * Bind a reservation to the credential that purchased it, without storing
     * the secret (or an offline-guessable hash of it) with the transaction.
     * A key rotation may represent a different customer account; in that case
     * a status/cancel against the new account cannot safely settle the old one.
     */
    public function credential_fingerprint() {
        $key = $this->key();
        if ($key === '') return null;
        require_once __DIR__.'/EncryptionService.php';
        return hash_hmac('sha256', 'herosms-customer-key:'.$key, EncryptionService::resolve_key());
    }

    /** Currency of the actual customer account, after environment overrides. */
    public function account_currency() { return $this->currency; }

    /** Exact country/service sent upstream, also snapshotted for recovery. */
    public function purchase_mapping(array $p) {
        $country = $this->country_id($p['provider_country'] ?? ($p['country'] ?? ''));
        $service = $this->service_id($p['product'] ?? ($p['service'] ?? ''));
        return $country === null || $service === null ? null : array('country' => $country, 'service' => $service);
    }

    public function reserve(array $p) {
        $mapping = $this->purchase_mapping($p);
        if ($mapping === null) {
            return $this->error('This country or service has no HeroSMS mapping.', 'BAD_MAPPING');
        }
        $country = $mapping['country'];
        $service = $mapping['service'];

        // Do not buy at an unlimited, changing upstream price. The panel's
        // selling price is in base currency; HeroSMS expects account currency.
        $rate = $this->rate_to_base();
        if ($rate === null) {
            return $this->error('Set a valid HeroSMS-to-base currency rate before selling numbers.', 'NO_RATE');
        }
        $max = trim((string)($p['max_price'] ?? ''));
        if (!preg_match('/^[0-9]{1,12}(?:\.[0-9]{1,8})?$/', $max) || bccomp($max, '0', 8) <= 0) {
            return $this->error('A positive amount charged is required to cap the HeroSMS purchase.', 'NO_PRICE_CAP');
        }
        // Round the cap DOWN, never up: the upstream purchase must not exceed
        // the customer's charge, including after a coupon discount.
        $max_vendor = bcdiv($max, $rate, 4);
        if (bccomp($max_vendor, '0.0067', 8) < 0) {
            return $this->error('The selling price is below the minimum HeroSMS purchase price.', 'PRICE_TOO_LOW');
        }

        $body = array('country' => (int)$country, 'service' => $service, 'amount' => 1,
                      'verificationType' => 'sms', 'maxPrice' => (float)$max_vendor);
        $operator = trim((string)($p['operator'] ?? ''));
        if ($operator !== '' && strtolower($operator) !== 'any') {
            if (!preg_match('/^([a-zA-Z0-9!_]{2,},)*[a-zA-Z0-9!_]{2,}$/', $operator)) {
                return $this->error('Invalid HeroSMS operator mapping.', 'BAD_MAPPING');
            }
            $body['operator'] = $operator;
        }
        $user_id = (string)($p['reseller_user_id'] ?? '');
        if ($user_id !== '' && preg_match('/^[a-zA-Z0-9_.@-]{1,36}$/', $user_id)) {
            $body['resellerUserId'] = $user_id;
        }

        $res = $this->rest('POST', '/activations', $body, true);
        if (empty($res['ok'])) return $res;
        $data = $res['data']['data'] ?? null;
        if (!is_array($data) || count($data) !== 1 || !isset($data[0]) || !is_array($data[0])) {
            return $this->uncertain();
        }
        $row = $data[0];
        $id = $this->activation_id($row['id'] ?? '');
        $phone = (string)($row['phone'] ?? '');
        if ($id === null || !preg_match('/^\+?[0-9]{6,20}$/', $phone)
            || (isset($row['country']) && $this->country_id($row['country']) !== $country)
            || (isset($row['service']) && $this->service_id($row['service']) !== $service)
            || (isset($row['verificationType']) && strtolower((string)$row['verificationType']) !== 'sms')
            || !$this->is_short_activation($row)) {
            // The purchase may already have succeeded. Preserve any usable ID
            // for staff, but never expose or automatically refund an activation
            // whose short-lived type and lifetime cannot be established.
            $review = $this->uncertain();
            if ($id !== null) $review['reference'] = $id;
            return $review;
        }
        $phone = ltrim($phone, '+');
        $messages = $this->activation_messages($row);
        if ($messages === null || !$this->valid_otp_total($row)
            || (isset($row['otpTotalCount']) && (int)$row['otpTotalCount'] > 0 && !$messages)) {
            $review = $this->uncertain(); $review['reference'] = $id; return $review;
        }
        return array(
            'ok' => true, 'reference' => $id, 'msisdn' => '+'.$phone,
            'operator' => isset($row['operator']) ? (string)$row['operator'] : null,
            'cost' => $this->to_base($row['price'] ?? null),
            'cost_vendor' => isset($row['price']) ? (string)$row['price'] : null,
            'expires_at' => $this->utc($row['expiredAt'] ?? null),
            'state' => $messages ? 'RECEIVED' : 'RESERVED', 'messages' => $messages,
        );
    }

    /**
     * Look up one staff-selected activation in the authenticated account's
     * active list. This is a positive match only: absence or partial pages do
     * not establish that a purchase failed. The staff member must separately
     * verify that the activation belongs to this customer; matching a country,
     * service and time alone cannot distinguish concurrent purchases.
     */
    public function lookup_active_activation($reference, array $expected, $transaction_created_at) {
        $id = $this->activation_id($reference);
        $country = $this->country_id($expected['country'] ?? '');
        $service = $this->service_id($expected['service'] ?? '');
        $tx_time = strtotime((string)$transaction_created_at.' UTC');
        if ($id === null || $country === null || $service === null || $tx_time === false) {
            return $this->error('The purchase has no verifiable HeroSMS mapping or reference.', 'BAD_MAPPING');
        }
        // The search contract does not promise unique results. Page through a
        // bounded set and compare the full ID, never a substring. If HeroSMS
        // cannot find it, staff must investigate rather than assume a refund.
        for ($page = 1; $page <= 10; $page++) {
            $res = $this->rest('GET', '/activations?size=25&page='.$page.'&search='.rawurlencode($id));
            if (empty($res['ok'])) return $res;
            $rows = $res['data']['data'] ?? null;
            if (!is_array($rows)) return $this->error('HeroSMS returned an unusable activation list.', 'BAD_RESPONSE');
            foreach ($rows as $row) {
                if (!is_array($row) || $this->activation_id($row['id'] ?? '') !== $id) continue;
                $phone = is_scalar($row['phone'] ?? null) ? (string)$row['phone'] : '';
                $created = $this->utc($row['createdAt'] ?? null);
                $expires = $this->utc($row['expiredAt'] ?? null);
                $created_ts = $created ? strtotime($created.' UTC') : false;
                $expires_ts = $expires ? strtotime($expires.' UTC') : false;
                if (!preg_match('/^\+?[0-9]{6,20}$/D', $phone)
                    || $this->country_id($row['country'] ?? '') !== $country
                    || $this->service_id($row['service'] ?? '') !== $service
                    || strtolower((string)($row['verificationType'] ?? '')) !== 'sms'
                    || !$this->is_short_activation($row)
                    || $created_ts === false || $created_ts < $tx_time - 180 || $created_ts > $tx_time + 1800
                    || $created_ts > time() + 180 || $expires_ts === false || $expires_ts <= time()) {
                    return $this->error('This activation does not match the purchase or is no longer live.', 'ACTIVATION_MISMATCH');
                }
                $recent = $this->activation_messages($row);
                if ($recent === null || !$this->valid_otp_total($row)) {
                    return $this->error('HeroSMS returned an unusable activation message.', 'BAD_RESPONSE');
                }
                // An observed code must settle before the number is exposed.
                // Read the complete inbox and preserve recent messages if they
                // arrived between the activation list and inbox calls.
                $inbox = $this->status($id);
                if (empty($inbox['ok'])) return $inbox;
                if (!empty($inbox['incomplete'])) {
                    return $this->error('HeroSMS returned an incomplete activation inbox.', 'BAD_RESPONSE');
                }
                if (!in_array($inbox['state'] ?? '', array('RESERVED', 'RECEIVED'), true)) {
                    return $this->error('The activation is no longer live.', 'ACTIVATION_MISMATCH');
                }
                $messages = $inbox['messages'] ?? array();
                foreach ($recent as $item) {
                    $seen = false;
                    foreach ($messages as $message) if (($message['id'] ?? null) === $item['id']) $seen = true;
                    if (!$seen) $messages[] = $item;
                }
                if (isset($row['otpTotalCount']) && (int)$row['otpTotalCount'] > count($messages)) {
                    return $this->error('HeroSMS returned an incomplete activation inbox.', 'BAD_RESPONSE');
                }
                $operator = is_scalar($row['operator'] ?? null) ? mb_substr((string)$row['operator'], 0, 48) : null;
                return array('ok' => true, 'reference' => $id, 'msisdn' => '+'.ltrim($phone, '+'),
                    'operator' => $operator, 'expires_at' => $expires,
                    'cost' => $this->to_base($row['price'] ?? null), 'messages' => $messages);
            }
            $meta = $res['data']['meta'] ?? null;
            if (!is_array($meta)) return $this->error('HeroSMS did not confirm activation pagination.', 'BAD_RESPONSE');
            if (array_key_exists('hasMore', $meta) && is_bool($meta['hasMore'])) {
                $more = $meta['hasMore'];
            } elseif (isset($meta['total']) && is_numeric($meta['total']) && (int)$meta['total'] >= 0) {
                $more = (int)$meta['total'] > $page * 25;
            } else {
                return $this->error('HeroSMS did not confirm activation pagination.', 'BAD_RESPONSE');
            }
            if (!$more) return $this->error('The activation was not found in the active account list; check with HeroSMS.', 'NOT_FOUND');
        }
        return $this->error('The activation search has too many pages; check with HeroSMS.', 'TOO_MANY_ACTIVATIONS');
    }

    public function status($reference) {
        $id = $this->activation_id($reference);
        if ($id === null) return $this->error('Invalid HeroSMS activation reference.', 'BAD_REFERENCE');

        // The REST inbox returns actual SMS IDs, so repeated polls are
        // idempotent in otp_messages. Fetch pages rather than dropping codes.
        $messages = array();
        for ($page = 1; $page <= 5; $page++) {
            $res = $this->rest('GET', '/activations/'.$id.'/otp?size=25&page='.$page);
            if (empty($res['ok'])) {
                // Once any usable SMS has been seen, return it even if a
                // later page fails. The service must settle that delivery
                // before another poll can use a terminal status to refund.
                if ($messages) return $this->partial_inbox($id, $messages);
                if (in_array($res['code'] ?? '', array('NOT_FOUND', 'ACTIVATION_NOT_ACTIVE'), true)) {
                    if ($page > 1) return $this->incomplete_inbox($id, $messages, 'HeroSMS returned an incomplete SMS list.');
                    return $this->compat_status($id);
                }
                return $res;
            }
            $rows = $res['data']['data'] ?? null;
            if (!is_array($rows)) return $messages ? $this->partial_inbox($id, $messages)
                : $this->error('HeroSMS returned an unusable SMS list.', 'BAD_RESPONSE');
            foreach ($rows as $row) {
                if (!is_array($row) || ($message = $this->message($row)) === null) {
                    // An unparseable OTP entry is not proof that no SMS was
                    // delivered. Do not let expiry convert it into a refund.
                    return $messages ? $this->partial_inbox($id, $messages)
                        : $this->error('HeroSMS returned an unusable SMS entry.', 'BAD_RESPONSE');
                }
                $messages[] = $message;
            }
            $meta = $res['data']['meta'] ?? null;
            if (!is_array($meta)) return $this->incomplete_inbox($id, $messages, 'HeroSMS did not confirm the complete SMS list.');
            $total = null;
            if (array_key_exists('total', $meta) && $meta['total'] !== null) {
                if ((!is_int($meta['total']) && !(is_string($meta['total']) && ctype_digit($meta['total'])))
                    || (int)$meta['total'] < 0) return $this->incomplete_inbox($id, $messages, 'HeroSMS returned invalid SMS pagination.');
                $total = (int)$meta['total'];
            }
            if (array_key_exists('hasMore', $meta)) {
                if (!is_bool($meta['hasMore'])) return $this->incomplete_inbox($id, $messages, 'HeroSMS returned invalid SMS pagination.');
                $more = $meta['hasMore'];
                if ($total !== null && ($more ? $total <= count($messages) : $total !== count($messages))) {
                    return $this->incomplete_inbox($id, $messages, 'HeroSMS returned inconsistent SMS pagination.');
                }
            } elseif ($total !== null) {
                // Use the actual cumulative rows, not the requested page
                // size: the service may return fewer than 25 per page.
                if ($total < count($messages)) return $this->incomplete_inbox($id, $messages, 'HeroSMS returned inconsistent SMS pagination.');
                $more = $total > count($messages);
            } else {
                return $this->incomplete_inbox($id, $messages, 'HeroSMS did not confirm the complete SMS list.');
            }
            if (!$more) return array('ok' => true, 'reference' => $id,
                'state' => $messages ? 'RECEIVED' : 'RESERVED', 'messages' => $messages);
            if (!$rows) return $this->incomplete_inbox($id, $messages, 'HeroSMS returned an incomplete SMS list.');
        }
        return $this->incomplete_inbox($id, $messages, 'HeroSMS returned too many messages to reconcile automatically.', 'TOO_MANY_MESSAGES');
    }

    private function partial_inbox($id, array $messages) {
        return array('ok' => true, 'reference' => $id, 'state' => 'RECEIVED',
            'messages' => $messages, 'incomplete' => true);
    }

    private function incomplete_inbox($id, array $messages, $message, $code = 'BAD_RESPONSE') {
        return $messages ? $this->partial_inbox($id, $messages) : $this->error($message, $code);
    }

    public function finish($reference) {
        return $this->close($reference, 'POST', '/finish', 'COMPLETED');
    }

    public function cancel($reference) {
        return $this->close($reference, 'DELETE', '', 'CANCELLED');
    }

    // HeroSMS has no ban endpoint for activations. Do not use /replace: that
    // buys a replacement. Reporting an unusable number cancels it instead.
    public function ban($reference) {
        return $this->cancel($reference);
    }

    private function close($reference, $method, $suffix, $state) {
        $id = $this->activation_id($reference);
        if ($id === null) return $this->error('Invalid HeroSMS activation reference.', 'BAD_REFERENCE');
        $res = $this->rest($method, '/activations/'.$id.$suffix, null, true);
        if (empty($res['ok'])) return $res;
        if (($res['http_code'] ?? 0) !== 204) {
            return $this->error('HeroSMS did not confirm the requested action. Please check again.', 'UNCONFIRMED');
        }
        return array('ok' => true, 'reference' => $id, 'state' => $state, 'messages' => array());
    }

    public function products($country) {
        $id = $this->country_id($country);
        if ($id === null) return $this->error('This country has no HeroSMS mapping.', 'BAD_MAPPING');
        $res = $this->rest('GET', '/activations/offers/sms?countries='.rawurlencode($id));
        if (empty($res['ok'])) return $res;
        $offers = $res['data']['data'] ?? null;
        if (!is_array($offers)) return $this->error('HeroSMS returned an unusable offer list.', 'BAD_RESPONSE');
        if (!empty($res['data']['meta']['hasMore'])) {
            // The documented offers operation exposes no page parameter.
            // Do not silently import a truncated catalogue as complete.
            return $this->error('HeroSMS returned an incomplete offer list. Try syncing again.', 'BAD_RESPONSE');
        }
        $reverse = array_flip(array_map('strtolower', $this->service_map));
        $out = array();
        foreach ($offers as $service_id => $countries) {
            $service_id = strtolower((string)$service_id);
            if (!preg_match('/^[a-z]{2,4}$/', $service_id) || !is_array($countries)) continue;
            $offer = $countries[$id] ?? null;
            if (!is_array($offer)) continue;
            $price = $offer['prices']['default'] ?? null;
            // Total is advisory; some stock may cost more than the default.
            // The per-purchase maxPrice is the authoritative price guard.
            $count = $offer['counts']['total'] ?? ($offer['counts']['defaultPrice'] ?? null);
            if (!is_numeric($price) || (float)$price <= 0) continue;
            $out[] = array(
                'service' => $reverse[$service_id] ?? strtoupper($service_id),
                'provider_product' => $service_id,
                'catalogue_code' => 'HEROSMS-'.strtoupper($service_id),
                'provider_country' => $id, 'operator' => 'any', 'ttl_minutes' => 20,
                'cost' => $this->to_base($price), 'cost_vendor' => (string)$price,
                'stock' => is_numeric($count) ? max(0, (int)$count) : null,
            );
        }
        return array('ok' => true, 'products' => $out);
    }

    public function balance() {
        $res = $this->compat('getBalance');
        if (empty($res['ok'])) return $res;
        $value = $res['data'];
        if (!is_string($value) || !preg_match('/^ACCESS_BALANCE:([0-9]+(?:\.[0-9]+)?)$/', trim($value), $m)) {
            return $this->error('HeroSMS returned an unusable balance.', 'BAD_RESPONSE');
        }
        return array('ok' => true, 'balance' => number_format((float)$m[1], 8, '.', ''),
                     'currency' => $this->currency);
    }

    private function compat_status($id) {
        $res = $this->compat('getStatusV2', array('id' => $id));
        if (empty($res['ok'])) return $res;
        $data = $res['data'];
        if (is_string($data)) {
            $value = trim($data);
            if ($value === 'STATUS_CANCEL') {
                return array('ok' => true, 'reference' => $id, 'state' => 'EXPIRED', 'messages' => array());
            }
            if (in_array($value, array('STATUS_WAIT_CODE', 'STATUS_WAIT_RESEND'), true)
                || strpos($value, 'STATUS_WAIT_RETRY') === 0) {
                return array('ok' => true, 'reference' => $id, 'state' => 'RESERVED', 'messages' => array());
            }
            if (strpos($value, 'STATUS_OK:') === 0) {
                $data = array('data' => array('code' => substr($value, 10)));
            } else {
                return $this->error('HeroSMS did not confirm the activation status.', 'BAD_RESPONSE');
            }
        }
        if (!is_array($data) || (!array_key_exists('data', $data) && !array_key_exists('sms', $data))) {
            return $this->error('HeroSMS returned an unusable activation status.', 'BAD_RESPONSE');
        }
        $item = $data['data'] ?? ($data['sms'] ?? null);
        $message = is_array($item) ? $this->message($item) : null;
        if ($message === null) {
            return $this->error('HeroSMS returned an unusable activation message.', 'BAD_RESPONSE');
        }
        return array('ok' => true, 'reference' => $id, 'state' => 'RECEIVED', 'messages' => array($message));
    }

    /** Extract every usable recent SMS from an activation-shaped response. */
    private function activation_messages(array $row) {
        // HeroSMS documents otpList as deprecated but still includes it on
        // older responses. Ignoring it can turn a delivered code into a refund.
        $items = array();
        if (array_key_exists('otpList', $row) && $row['otpList'] !== null) {
            if (!is_array($row['otpList']) || count($row['otpList']) > 10) return null;
            $items = $row['otpList'];
        }
        if (isset($row['otpLast'])) $items[] = $row['otpLast'];
        $messages = array();
        foreach ($items as $item) {
            $message = is_array($item) ? $this->message($item) : null;
            if ($message === null) return null;
            $messages[$message['id']] = $message;
        }
        return array_values($messages);
    }

    private function valid_otp_total(array $row) {
        if (!array_key_exists('otpTotalCount', $row)) return true;
        $value = $row['otpTotalCount'];
        return (is_int($value) && $value >= 0) || (is_string($value) && ctype_digit($value));
    }

    private function message(array $row) {
        if (isset($row['type']) && strtolower((string)$row['type']) !== 'sms') return null;
        $code = trim((string)($row['smsCode'] ?? ($row['code'] ?? '')));
        $text = trim((string)($row['smsText'] ?? ($row['text'] ?? '')));
        if ($code === '' && $text === '') return null;
        if ($text === '') $text = $code;
        $raw_id = (string)($row['id'] ?? '');
        $date = (string)($row['receivedAt'] ?? ($row['date'] ?? ''));
        $id = $raw_id !== '' && strlen($raw_id) <= 64 ? $raw_id : hash('sha256', $code.'|'.$text.'|'.$date);
        return array('id' => $id, 'sender' => (string)($row['phoneFrom'] ?? ''),
                     'text' => $text, 'code' => $code !== '' ? $code : null,
                     'received_at' => $this->utc($date));
    }

    private function rest($method, $path, $data = null, $mutating = false) {
        $key = $this->key();
        if ($key === '') return $this->error('HeroSMS customer API key is missing or invalid.', 'BAD_KEY');
        $headers = array('Authorization: ApiKey '.$key, 'Accept: application/json');
        $body = null;
        if ($data !== null) {
            $headers[] = 'Content-Type: application/json';
            $body = json_encode($data);
            if ($body === false) return $this->error('Could not encode the HeroSMS request.', 'BAD_REQUEST');
        }
        $options = array('follow_redirects' => false, 'max_retries' => $mutating ? 0 : 1,
                         'timeout' => $this->timeout_seconds);
        try {
            $res = $this->http->request($method, $this->base.$path, $body, $headers, $options);
        } catch (Throwable $e) {
            return $mutating && $method === 'POST' && $path === '/activations'
                ? $this->uncertain() : $this->error('Could not reach HeroSMS. Please try again.', 'NETWORK');
        }
        $http = (int)($res['http_code'] ?? 0);
        $decoded = json_decode((string)($res['body'] ?? ''), true, 512, JSON_BIGINT_AS_STRING);
        if ($http === 204) return array('ok' => true, 'http_code' => 204, 'data' => array());
        if ($http < 200 || $http >= 300 || !is_array($decoded) || isset($decoded['title']) || isset($decoded['error'])) {
            if ($mutating && $method === 'POST' && $path === '/activations') {
                // Only explicit client-side rejections establish that nothing
                // was bought. Redirects, server errors, throttles and opaque
                // or success-shaped responses can all hide a lost purchase.
                $explicit = in_array($http, array(400, 401, 402, 403, 404, 422), true)
                    && ($http === 401 || (is_array($decoded) && !empty($decoded['title'])
                        && array_key_exists('details', $decoded)));
                if (!$explicit) return $this->uncertain();
            }
            return $this->vendor_error(is_array($decoded) ? (string)($decoded['title'] ?? '') : '', $http);
        }
        return array('ok' => true, 'http_code' => $http, 'data' => $decoded);
    }

    private function compat($action, array $params = array()) {
        $key = $this->key();
        if ($key === '') return $this->error('HeroSMS customer API key is missing or invalid.', 'BAD_KEY');
        $query = http_build_query(array_merge(array('action' => $action, 'api_key' => $key), $params), '', '&', PHP_QUERY_RFC3986);
        try {
            $res = $this->http->request('GET', self::COMPAT_URL.'?'.$query, null,
                array('Accept: application/json'),
                array('follow_redirects' => false, 'sensitive_query' => true, 'max_retries' => 1,
                      'timeout' => $this->timeout_seconds));
        } catch (Throwable $e) {
            return $this->error('Could not reach HeroSMS. Please try again.', 'NETWORK');
        }
        $http = (int)($res['http_code'] ?? 0);
        $body = trim((string)($res['body'] ?? ''));
        $decoded = json_decode($body, true, 512, JSON_BIGINT_AS_STRING);
        $value = json_last_error() === JSON_ERROR_NONE ? $decoded : $body;
        if ($http < 200 || $http >= 300 || (is_array($value) && isset($value['title']))) {
            return $this->vendor_error(is_array($value) ? (string)($value['title'] ?? '') : $body, $http);
        }
        if (is_string($value) && in_array($value, array('BAD_KEY', 'NO_ACTIVATION', 'BAD_ACTION', 'NO_BALANCE'), true)) {
            return $this->vendor_error($value, $http);
        }
        return array('ok' => true, 'data' => $value);
    }

    private function vendor_error($title, $http) {
        $title = strtoupper(trim((string)$title));
        if ($http === 401 || $title === 'BAD_KEY') {
            return $this->error('HeroSMS rejected the customer API key. The partner API key is different.', 'BAD_KEY');
        }
        $map = array(
            'NO_NUMBERS' => array('No HeroSMS numbers are available at this price.', 'NO_STOCK'),
            'NO_BALANCE' => array('The HeroSMS account has insufficient funds.', 'NO_BALANCE'),
            'EARLY_CANCEL_DENIED' => array('HeroSMS allows cancellation after two minutes. Please wait and try again.', 'EARLY_CANCEL'),
            'OTP_RECEIVED' => array('An SMS has arrived; check for the code before cancelling.', 'HAS_CODE'),
            'NEW_OTP_RECEIVED' => array('An SMS has arrived; check for the code before cancelling.', 'HAS_CODE'),
            'FREE_CANCELLATION_EXPIRED' => array('HeroSMS did not confirm a cancellation. Contact support.', 'CANCEL_DENIED'),
            'NOT_FOUND' => array('HeroSMS could not find this activation.', 'NOT_FOUND'),
            'NO_ACTIVATION' => array('HeroSMS could not find this activation.', 'NOT_FOUND'),
            'ACTIVATION_NOT_ACTIVE' => array('HeroSMS says this activation is no longer active.', 'ACTIVATION_NOT_ACTIVE'),
            'RATE_LIMIT' => array('HeroSMS is rate-limiting requests. Please try again shortly.', 'RATE_LIMIT'),
        );
        if (isset($map[$title])) return $this->error($map[$title][0], $map[$title][1]);
        if ($http === 429) return $this->error('HeroSMS is rate-limiting requests. Please try again shortly.', 'RATE_LIMIT');
        if ($http === 404) return $this->error('HeroSMS could not find this activation or endpoint.', 'NOT_FOUND');
        if ($http === 0 || $http >= 500) return $this->error('Could not reach HeroSMS. Please try again.', 'NETWORK');
        return $this->error('HeroSMS rejected the request. Please try again or contact support.', 'PROVIDER_REJECTED');
    }

    private function uncertain() {
        return array('ok' => false, 'uncertain' => true, 'code' => 'RECONCILIATION_REQUIRED',
                     'error' => 'HeroSMS purchase outcome is unconfirmed; do not retry before support checks it.');
    }
    private function error($message, $code) { return array('ok' => false, 'error' => $message, 'code' => $code); }
    /**
     * The purchase API also supports rental durations of 24 hours or longer.
     * Its DELETE operation can refund those even after an OTP during the first
     * 20 minutes, unlike ordinary activations. Only attach a response when it
     * proves subtype 1 and a positive lifetime strictly shorter than 24 hours.
     * Missing/malformed fields are not proof: the buy may already be charged.
     */
    private function is_short_activation(array $row) {
        $subtype = $row['subtype'] ?? null;
        if ($subtype !== 1 && $subtype !== '1') return false;
        if (!is_string($row['createdAt'] ?? null) || !is_string($row['expiredAt'] ?? null)) return false;
        $created = $this->utc($row['createdAt']);
        $expires = $this->utc($row['expiredAt']);
        $created_ts = $created ? strtotime($created.' UTC') : false;
        $expires_ts = $expires ? strtotime($expires.' UTC') : false;
        return $created_ts !== false && $expires_ts !== false
            && $created_ts <= time() + 180 && $expires_ts > time()
            && $expires_ts > $created_ts && $expires_ts - $created_ts < 24 * 3600;
    }
    private function activation_id($value) {
        $id = (string)$value;
        if (!preg_match('/^[0-9]{1,64}$/D', $id)) return null;
        // HeroSMS defines activation IDs as integers. Canonicalize leading
        // zeroes so the same ID cannot acquire two ownership claims.
        $id = ltrim($id, '0');
        return $id === '' ? null : $id;
    }
    private function country_id($value) {
        $value = strtoupper(trim((string)$value));
        if (isset($this->country_map[$value])) $value = (string)$this->country_map[$value];
        return preg_match('/^[0-9]{1,3}$/', $value) && (int)$value <= 999 ? (string)(int)$value : null;
    }
    private function service_id($value) {
        $value = strtoupper(trim((string)$value));
        if (isset($this->service_map[$value])) $value = (string)$this->service_map[$value];
        $value = strtolower($value);
        return preg_match('/^[a-z]{2,4}$/', $value) ? $value : null;
    }
    private function upper_keys($map) {
        $out = array();
        if (is_array($map)) foreach ($map as $key => $value) $out[strtoupper((string)$key)] = (string)$value;
        return $out;
    }
    private function env($name) {
        foreach (array($name, 'VP_'.$name) as $key) {
            $value = getenv($key);
            if ($value !== false && trim((string)$value) !== '') return trim((string)$value);
        }
        return '';
    }
    private function key() {
        $key = $this->env('HEROSMS_API_KEY');
        if ($key === '' && !empty($this->provider->api_key_encrypted)) {
            $ci =& get_instance();
            $ci->load->library('EncryptionService');
            // HeroSMS providers are new and always encrypted on creation;
            // never treat corrupted ciphertext as a usable plaintext key.
            $key = (string)$ci->encryptionservice->open($this->provider->api_key_encrypted);
            $decoded = json_decode($key, true);
            if (is_array($decoded)) $key = (string)($decoded['api_key'] ?? '');
        }
        $key = trim($key);
        return $key !== '' && !preg_match('/[\r\n\x00]/', $key) ? $key : '';
    }
    private function rate_to_base() {
        if ($this->currency === marvy_base_currency()) return '1.00000000';
        $rate = $this->env('HEROSMS_RATE_TO_BASE');
        if ($rate === '' && isset($this->config['rate_to_base'])) $rate = (string)$this->config['rate_to_base'];
        if ($rate === '' && function_exists('marvy_to_base_money')) {
            $rate = (string)marvy_to_base_money('1', $this->currency);
        }
        if (!is_numeric($rate) || !is_finite((float)$rate) || (float)$rate <= 0) return null;
        $rate = number_format((float)$rate, 8, '.', '');
        return bccomp($rate, '0', 8) > 0 ? $rate : null;
    }
    private function to_base($value) {
        $rate = $this->rate_to_base();
        if ($rate === null || !is_numeric($value) || (float)$value < 0) return null;
        return bcmul(number_format((float)$value, 8, '.', ''), $rate, 8);
    }
    private function utc($value) {
        if ($value === null || trim((string)$value) === '') return null;
        try {
            $date = new DateTimeImmutable((string)$value);
            return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (Throwable $e) { return null; }
    }
}
