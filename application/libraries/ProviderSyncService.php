<?php
defined('BASEPATH') OR exit('No direct script access allowed');

// The api_type whitelist and the family split are read straight off the
// registry, including from static context, so the class must be present even
// when CI has not loaded the library yet.
require_once __DIR__.'/Provider_manager.php';
// Instantiated directly in adapter(); plain library classes are not
// autoloaded by CI3, so an unrequired `new` fatals at the first real sync.
require_once __DIR__.'/MockProviderAdapter.php';
require_once __DIR__.'/StandardSmmAdapter.php';

/**
 * ProviderSyncService — adapter factory, connection test, service sync and
 * balance sync for providers (Session 08, extended in session 24).
 *
 * The service never logs the decrypted API key, always goes through
 * SecureHttpClient (TLS verify ON), and writes structured sync/health logs.
 *
 * Providers come in families. SMM panels answer getBalance()/getServices();
 * VTU vendors answer balance() and a per-service variation list. Rather than
 * pretend one is the other, everything here dispatches on the family the
 * api_type belongs to, and VTU adapters are built by Provider_manager so there
 * is still exactly one registry of integrations.
 */
class ProviderSyncService {

    /** Largest percentage markup the console offers (200% = sell at 3x cost). */
    const MAX_MARKUP_PERCENT = 200;

    private $ci;

    public function __construct() {
        $this->ci =& get_instance();
        $this->ci->load->model(array('Provider_model','Provider_service_model'));
        $this->ci->load->library(array('EncryptionService','SecureHttpClient'));
    }

    /**
     * Which family a provider row belongs to.
     *
     * MOCK is registered in both families and stays SMM here: it is the demo
     * seed's SMM panel, and VTU code reaches it through Provider_manager.
     */
    public static function family($provider) {
        $type = strtoupper(is_object($provider) ? ($provider->api_type ?? '') : (string)$provider);
        if ($type === 'MOCK') return Provider_manager::FAMILY_SMM;

        foreach (Provider_manager::families() as $family) {
            if ($family === Provider_manager::FAMILY_SMM) continue;
            if (in_array($type, Provider_manager::supported_types($family), true)) return $family;
        }
        return Provider_manager::FAMILY_SMM;
    }

    /** Every api_type this build can talk to, across all families. */
    public static function supported_types() {
        $types = array();
        foreach (Provider_manager::families() as $family) {
            foreach (Provider_manager::supported_types($family) as $type) {
                if (!in_array($type, $types, true)) $types[] = $type;
            }
        }
        return $types;
    }

    /**
     * Build the SMM adapter for a stored provider row.
     * MOCK providers use the offline adapter; everything else uses StandardSmmAdapter.
     */
    public function adapter($provider) {
        $type = strtoupper($provider->api_type ?? 'STANDARD_SMM');
        if ($type === 'MOCK') {
            // Same production rule as Provider_manager: never let an offline
            // double fulfil paid production traffic.
            Provider_manager::assert_mock_allowed($type);
            return new MockProviderAdapter();
        }
        return new StandardSmmAdapter($provider, $this->ci->securehttpclient);
    }

    /** Build the VTU adapter through the one registry (§14). */
    public function vtu_adapter($provider) {
        $this->ci->load->library('Provider_manager');
        return $this->ci->provider_manager->adapter($provider, Provider_manager::FAMILY_VTU);
    }

    /** Build the virtual-number adapter through the same registry (§10, §14). */
    public function number_adapter($provider) {
        $this->ci->load->library('Provider_manager');
        return $this->ci->provider_manager->adapter($provider, Provider_manager::FAMILY_NUMBER);
    }

    /** Build the identity/KYC adapter through the same registry (§14, §22). */
    public function identity_adapter($provider) {
        $this->ci->load->library('Provider_manager');
        return $this->ci->provider_manager->adapter($provider, Provider_manager::FAMILY_IDENTITY);
    }

    /** Build the gift card adapter through the same registry (§14, §23). */
    public function giftcard_adapter($provider) {
        $this->ci->load->library('Provider_manager');
        return $this->ci->provider_manager->adapter($provider, Provider_manager::FAMILY_GIFTCARD);
    }

    /**
     * Live connectivity + auth check via the adapter's balance call.
     *
     * @return array{ok:bool,balance?:string,currency?:string,latency_ms?:int,error?:string,http_code?:int}
     */
    public function test_connection($provider) {
        $family = self::family($provider);
        if ($family === Provider_manager::FAMILY_VTU) {
            return $this->test_vtu_connection($provider);
        }
        if ($family === Provider_manager::FAMILY_NUMBER) {
            return $this->test_number_connection($provider);
        }
        if ($family === Provider_manager::FAMILY_IDENTITY) {
            return $this->test_identity_connection($provider);
        }
        if ($family === Provider_manager::FAMILY_GIFTCARD) {
            return $this->test_giftcard_connection($provider);
        }
        $start = microtime(true);
        try {
            $adapter = $this->adapter($provider);
            $res = $adapter->getBalance();
            $latency = (int)round((microtime(true) - $start) * 1000);
        } catch (Exception $e) {
            $latency = (int)round((microtime(true) - $start) * 1000);
            $this->ci->Provider_model->record_health($provider->id, 'OFFLINE', $latency, $e->getMessage());
            return array('ok' => false, 'error' => $e->getMessage(), 'latency_ms' => $latency);
        }

        if (empty($res['ok'])) {
            $err = $res['error'] ?? 'Connection failed';
            $this->ci->Provider_model->record_health($provider->id, 'OFFLINE', $latency, $err);
            return array('ok' => false, 'error' => $err, 'latency_ms' => $latency);
        }

        $data = $res['data'] ?? array();
        // Standard SMM panel returns {balance, currency}; mock returns the same shape.
        $balance = isset($data['balance']) ? (string)$data['balance'] : null;
        $currency = $data['currency'] ?? ($provider->currency ?? marvy_base_currency());

        $this->ci->db->trans_start();
        $this->ci->Provider_model->record_health($provider->id, 'ONLINE', $latency, null);
        if ($balance !== null) {
            $this->ci->Provider_model->update_provider($provider->id, array(
                'balance' => number_format((float)$balance, 8, '.', ''),
                'currency' => $currency,
            ));
        }
        $this->ci->db->trans_complete();

        return array(
            'ok' => true,
            'balance' => $balance,
            'currency' => $currency,
            'latency_ms' => $latency,
        );
    }

    /**
     * Connectivity + auth check for a VTU vendor.
     *
     * Same contract as the SMM path — health row, balance refresh, latency —
     * but the adapter comes from Provider_manager and answers balance(), which
     * for VTpass is also the cheapest way to prove the api-key/public-key pair
     * is the right way round.
     */
    private function test_vtu_connection($provider) {
        $start = microtime(true);
        $adapter = null;
        try {
            $adapter = $this->vtu_adapter($provider);
            $res = $adapter->balance();
        } catch (Exception $e) {
            $latency = (int)round((microtime(true) - $start) * 1000);
            $this->ci->Provider_model->record_health($provider->id, 'OFFLINE', $latency, $e->getMessage());
            return array('ok' => false, 'error' => $e->getMessage(), 'latency_ms' => $latency);
        }
        $latency = (int)round((microtime(true) - $start) * 1000);

        if (empty($res['ok'])) {
            // A rejected key and a key for the other API version look identical
            // from the vendor's answer, so rule the second one out first.
            $versions = $this->retry_vtu_api_versions($provider, $res, $start);
            if ($versions !== null) return $versions;

            $err = $res['error'] ?? 'Connection failed';
            $this->ci->Provider_model->record_health($provider->id, 'OFFLINE', $latency, $err);
            return array('ok' => false, 'error' => $err, 'latency_ms' => $latency,
                         'endpoint' => $this->adapter_endpoint($adapter));
        }

        $balance  = isset($res['balance']) ? (string)$res['balance'] : null;
        $currency = $res['currency'] ?? ($provider->currency ?? marvy_base_currency());

        $this->ci->db->trans_start();
        $this->ci->Provider_model->record_health($provider->id, 'ONLINE', $latency, null);
        if ($balance !== null) {
            $this->ci->Provider_model->update_provider($provider->id, array(
                'balance'  => number_format((float)$balance, 8, '.', ''),
                'currency' => $currency,
            ));
        }
        $this->ci->db->trans_complete();

        return array('ok' => true, 'balance' => $balance, 'currency' => $currency,
                     'latency_ms' => $latency, 'endpoint' => $this->adapter_endpoint($adapter));
    }

    /**
     * Try the provider's other documented API versions when the key is
     * rejected.
     *
     * StandardVTU documents `/api` in every example and `/api/v1` in its
     * version switcher, and a key issued for one is refused by the other with
     * "Invalid API secret key". Telling an operator to "check the key" when the
     * key is fine is a dead end, so the probe asks the other documented
     * versions — read-only `GET /balance`, never a purchase — and pins the one
     * that answers.
     *
     * @return array|null probe result when a version answered (or every
     *                    version failed), null when this is not a version issue
     */
    private function retry_vtu_api_versions($provider, array $first, $start) {
        if (self::family($provider) !== Provider_manager::FAMILY_VTU) return null;
        if (!$this->looks_like_auth_failure($first)) return null;

        $current = $this->current_api_version($provider);
        $tried = array(($current === '' ? 'api' : $current) => (string)($first['error'] ?? 'rejected'));
        $attempts = 1;
        $reason = null;

        foreach (array_merge(array(''), (array)$this->api_version_candidates($provider)) as $version) {
            if ($version === $current) continue;
            if ($attempts++ > 3) break;

            $candidate = clone $provider;
            $candidate->retry_policy = $this->with_api_version($provider->retry_policy, $version);
            // '/api' must win over an api_url that names /api/v1 or /v2.
            if ($version === '') $candidate->api_url = 'https://standardvtu.com.ng/api';

            try {
                $res = $this->vtu_adapter($candidate)->balance();
            } catch (Exception $e) {
                $tried[($version === '' ? 'api' : $version)] = $e->getMessage();
                continue;
            }
            $label = ($version === '' ? 'api' : $version);
            if (empty($res['ok'])) {
                $tried[$label] = (string)($res['error'] ?? 'rejected');
                $reason = $reason ?: $tried[$label];
                continue;
            }

            $latency = (int)round((microtime(true) - $start) * 1000);
            $this->pin_api_version($provider, $version, $tried);

            $balance  = isset($res['balance']) ? (string)$res['balance'] : null;
            $currency = $res['currency'] ?? ($provider->currency ?? marvy_base_currency());
            $this->ci->db->trans_start();
            $this->ci->Provider_model->record_health($provider->id, 'ONLINE', $latency, null);
            if ($balance !== null) {
                $this->ci->Provider_model->update_provider($provider->id, array(
                    'balance'  => number_format((float)$balance, 8, '.', ''),
                    'currency' => $currency,
                ));
            }
            $this->ci->db->trans_complete();

            return array('ok' => true, 'balance' => $balance, 'currency' => $currency,
                'latency_ms' => $latency,
                'endpoint' => 'https://standardvtu.com.ng/api'.($version === '' ? '' : '/'.$version),
                'api_version' => $version,
                'versions_tried' => $tried,
                'note' => 'The key was rejected on /api but works on /api/'
                    .($version === '' ? '' : $version)
                    .' — pinned to that API version for this provider.');
        }

        if (count($tried) < 2) return null;

        // Nothing answered: report the *original* rejection, plus the fact that
        // every documented version was tried, so "check the key" is honest.
        $latency = (int)round((microtime(true) - $start) * 1000);
        $error = (string)($first['error'] ?? 'Connection failed');
        $this->ci->Provider_model->record_health($provider->id, 'OFFLINE', $latency, $error);
        return array('ok' => false, 'error' => $error, 'latency_ms' => $latency,
                     'endpoint' => $this->adapter_endpoint(null, $provider),
                     'versions_tried' => $tried);
    }

    /**
     * Is this the vendor saying "that key is no good"?
     *
     * Only then is it worth asking a different API version. A timeout or a
     * 5xx must not trigger three more calls.
     */
    private function looks_like_auth_failure(array $res) {
        $code = (int)($res['http_code'] ?? 0);
        if ($code === 401 || $code === 403) return true;
        $message = strtolower((string)($res['error'] ?? ''));
        if ($message === '') return false;
        return (bool)preg_match('/(invalid|incorrect|bad|wrong)\s+(api[\s_-]*)?(secret|key|token|credential)'
            .'|unauthori[sz]ed|authentication failed|access denied|forbidden/', $message);
    }

    /** 'v1'/'v2' when the row is pinned to one, '' for the documented /api. */
    private function current_api_version($provider) {
        if (strtoupper((string)($provider->api_type ?? '')) !== 'STANDARDVTU_NG') return '';
        $cfg = json_decode((string)($provider->retry_policy ?? ''), true);
        $pinned = isset($cfg['standardvtu_ng']['api_version'])
            ? strtolower(trim((string)$cfg['standardvtu_ng']['api_version'])) : '';
        if (in_array($pinned, array('v1', 'v2'), true)) return $pinned;
        $path = rtrim((string)parse_url((string)($provider->api_url ?? ''), PHP_URL_PATH), '/');
        if (substr($path, -3) === '/v1') return 'v1';
        if (substr($path, -3) === '/v2') return 'v2';
        return '';
    }

    /** The other documented versions this row could use ('v1', 'v2'). */
    private function api_version_candidates($provider) {
        if (strtoupper((string)($provider->api_type ?? '')) !== 'STANDARDVTU_NG') return array();
        if (!class_exists('StandardVtuNgAdapter')) {
            require_once __DIR__.'/StandardVtuNgAdapter.php';
        }
        return StandardVtuNgAdapter::api_version_suffixes();
    }

    /** The provider's retry_policy JSON with an API version pinned. */
    private function with_api_version($retry_policy, $version) {
        $cfg = json_decode((string)$retry_policy, true);
        if (!is_array($cfg)) $cfg = array();
        if (!isset($cfg['standardvtu_ng']) || !is_array($cfg['standardvtu_ng'])) $cfg['standardvtu_ng'] = array();
        if ($version === '') unset($cfg['standardvtu_ng']['api_version']);
        else $cfg['standardvtu_ng']['api_version'] = $version;
        if (!$cfg['standardvtu_ng']) unset($cfg['standardvtu_ng']);
        if (!$cfg) return null;
        return json_encode($cfg);
    }

    /**
     * Save the version that answered, so purchases use it too — a probe that
     * only fixed the read would leave every sale pointed at the wrong base.
     */
    private function pin_api_version($provider, $version, array $tried) {
        $policy = $this->with_api_version($provider->retry_policy, $version);
        $this->ci->Provider_model->update_provider($provider->id, array(
            'retry_policy' => $policy,
            'updated_at'   => gmdate('Y-m-d H:i:s'),
        ));
        try {
            $this->ci->load->model('Audit_log_model');
            $this->ci->Audit_log_model->record(
                (isset($this->ci->authservice) && $this->ci->authservice) ? $this->ci->authservice->id() : null,
                'provider.api_version_pinned', 'providers', (string)($provider->public_id ?? $provider->id),
                array('api_version' => $this->current_api_version($provider)),
                array('api_version' => ($version === '' ? 'api' : $version), 'rejections' => $tried),
                $this->ci->input->ip_address(), $this->ci->input->user_agent(),
                method_exists($this->ci, 'request_id') ? $this->ci->request_id() : null
            );
        } catch (Throwable $e) {
            log_message('error', 'Could not audit an API-version pin: '.$e->getMessage());
        }
    }

    /** The base URL an adapter is really talking to, for the operator's screen. */
    private function adapter_endpoint($adapter, $provider = null) {
        if ($adapter && method_exists($adapter, 'base_url')) {
            try { return (string)$adapter->base_url(); } catch (Throwable $e) {}
        }
        if ($provider) {
            $type = strtoupper((string)($provider->api_type ?? ''));
            if ($type === 'STANDARDVTU_NG') {
                $version = $this->current_api_version($provider);
                return 'https://standardvtu.com.ng/api'.($version === '' ? '' : '/'.$version);
            }
            return (string)($provider->api_url ?? '');
        }
        return null;
    }

    /**
     * Connectivity + auth check for a virtual-number vendor.
     *
     * Identical contract to the other two families. Worth noting the currency:
     * a number vendor may bill in its own currency (5sim quotes roubles), and
     * the adapter says which — so the provider row records what it is really
     * denominated in rather than being relabelled to the panel's base.
     */
    private function test_number_connection($provider) {
        $start = microtime(true);
        try {
            $res = $this->number_adapter($provider)->balance();
        } catch (Exception $e) {
            $latency = (int)round((microtime(true) - $start) * 1000);
            $this->ci->Provider_model->record_health($provider->id, 'OFFLINE', $latency, $e->getMessage());
            return array('ok' => false, 'error' => $e->getMessage(), 'latency_ms' => $latency);
        }
        $latency = (int)round((microtime(true) - $start) * 1000);

        if (empty($res['ok'])) {
            $err = $res['error'] ?? 'Connection failed';
            $this->ci->Provider_model->record_health($provider->id, 'OFFLINE', $latency, $err);
            return array('ok' => false, 'error' => $err, 'latency_ms' => $latency);
        }

        $balance  = isset($res['balance']) ? (string)$res['balance'] : null;
        $currency = $res['currency'] ?? ($provider->currency ?? marvy_base_currency());

        $this->ci->db->trans_start();
        $this->ci->Provider_model->record_health($provider->id, 'ONLINE', $latency, null);
        if ($balance !== null) {
            $this->ci->Provider_model->update_provider($provider->id, array(
                'balance'  => number_format((float)$balance, 8, '.', ''),
                'currency' => $currency,
            ));
        }
        $this->ci->db->trans_complete();

        return array('ok' => true, 'balance' => $balance, 'currency' => $currency,
                     'latency_ms' => $latency);
    }

    /**
     * Connectivity check for an identity/KYC vendor (§22).
     *
     * Same shape as the number probe, and deliberately the *balance* call
     * rather than a sample lookup: a KYC vendor charges per query, so a test
     * button that ran a real NIN search would bill us every time an admin
     * clicked it — and would need somebody's actual NIN to click with.
     * Checking the wallet proves the key, the AppId and the network without
     * touching anybody's identity.
     */
    private function test_identity_connection($provider) {
        $start = microtime(true);
        try {
            $res = $this->identity_adapter($provider)->balance();
        } catch (Exception $e) {
            $latency = (int)round((microtime(true) - $start) * 1000);
            $this->ci->Provider_model->record_health($provider->id, 'OFFLINE', $latency, $e->getMessage());
            return array('ok' => false, 'error' => $e->getMessage(), 'latency_ms' => $latency);
        }
        $latency = (int)round((microtime(true) - $start) * 1000);

        if (empty($res['ok'])) {
            $err = $res['error'] ?? 'Connection failed';
            $this->ci->Provider_model->record_health($provider->id, 'OFFLINE', $latency, $err);
            return array('ok' => false, 'error' => $err, 'latency_ms' => $latency);
        }

        $balance  = isset($res['balance']) ? (string)$res['balance'] : null;
        $currency = $res['currency'] ?? ($provider->currency ?? marvy_base_currency());

        $this->ci->db->trans_start();
        $this->ci->Provider_model->record_health($provider->id, 'ONLINE', $latency, null);
        if ($balance !== null) {
            $this->ci->Provider_model->update_provider($provider->id, array(
                'balance'  => number_format((float)$balance, 8, '.', ''),
                'currency' => $currency,
            ));
        }
        $this->ci->db->trans_complete();

        return array('ok' => true, 'balance' => $balance, 'currency' => $currency,
                     'latency_ms' => $latency);
    }

    /**
     * Connectivity check for a gift card vendor (§23).
     *
     * The balance call again, and here it earns its keep twice over: it proves
     * the OAuth handshake (a gift card token is minted against its own
     * audience, so a working airtime credential still fails this), and the
     * float it returns is the number that decides whether the next order can
     * be filled at all. A vendor wallet at zero is the commonest cause of a
     * gift card outage, and it is invisible from our side until an order
     * bounces.
     */
    private function test_giftcard_connection($provider) {
        $start = microtime(true);
        try {
            $res = $this->giftcard_adapter($provider)->balance();
        } catch (Exception $e) {
            $latency = (int)round((microtime(true) - $start) * 1000);
            $this->ci->Provider_model->record_health($provider->id, 'OFFLINE', $latency, $e->getMessage());
            return array('ok' => false, 'error' => $e->getMessage(), 'latency_ms' => $latency);
        }
        $latency = (int)round((microtime(true) - $start) * 1000);

        if (empty($res['ok'])) {
            $err = $res['error'] ?? 'Connection failed';
            $this->ci->Provider_model->record_health($provider->id, 'OFFLINE', $latency, $err);
            return array('ok' => false, 'error' => $err, 'latency_ms' => $latency);
        }

        $balance  = isset($res['balance']) ? (string)$res['balance'] : null;
        $currency = $res['currency'] ?? ($provider->currency ?? marvy_base_currency());

        $this->ci->db->trans_start();
        $this->ci->Provider_model->record_health($provider->id, 'ONLINE', $latency, null);
        if ($balance !== null) {
            $this->ci->Provider_model->update_provider($provider->id, array(
                'balance'  => number_format((float)$balance, 8, '.', ''),
                'currency' => $currency,
            ));
        }
        $this->ci->db->trans_complete();

        return array('ok' => true, 'balance' => $balance, 'currency' => $currency,
                     'latency_ms' => $latency);
    }

    /**
     * Pull the provider's service list and upsert into provider_services.
     *
     * @return array{ok:bool,inserted?:int,updated?:int,total?:int,error?:string,latency_ms?:int}
     */
    public function sync_services($provider) {
        $family = self::family($provider);
        if ($family === Provider_manager::FAMILY_VTU) {
            return $this->sync_vtu_catalogue($provider);
        }
        if ($family === Provider_manager::FAMILY_NUMBER) {
            return $this->sync_number_catalogue($provider);
        }
        if ($family === Provider_manager::FAMILY_GIFTCARD) {
            return $this->sync_giftcard_catalogue($provider);
        }
        if ($family === Provider_manager::FAMILY_IDENTITY) {
            // Identity vendors publish no catalogue to mirror: there are a
            // handful of lookup types, they do not change, and what they cost
            // the customer is our pricing decision, not theirs. Say so plainly
            // instead of falling through to the SMM path, which would call
            // getServices() on an adapter that has no such method.
            return array(
                'ok'    => false,
                'error' => 'Identity vendors have no catalogue to sync. '
                          .'Lookup types and prices are managed in the identity product list.',
            );
        }
        $start = microtime(true);
        try {
            $res = $this->adapter($provider)->getServices();
        } catch (Exception $e) {
            $latency = (int)round((microtime(true) - $start) * 1000);
            $this->ci->Provider_model->record_sync($provider->id, 'services', 'FAILED', $e->getMessage(), 0, $latency);
            return array('ok' => false, 'error' => $e->getMessage(), 'latency_ms' => $latency);
        }

        if (empty($res['ok']) || !is_array($res['data'] ?? null)) {
            $err = $res['error'] ?? 'Malformed response from provider';
            $latency = (int)round((microtime(true) - $start) * 1000);
            $this->ci->Provider_model->record_sync($provider->id, 'services', 'FAILED', $err, 0, $latency);
            return array('ok' => false, 'error' => $err, 'latency_ms' => $latency);
        }

        $inserted = 0; $updated = 0;
        $this->ci->db->trans_start();
        foreach ($res['data'] as $row) {
            $normalized = $this->normalize_service($row);
            if (!$normalized) continue;
            $outcome = $this->ci->Provider_service_model->upsert_service($provider->id, $normalized);
            if ($outcome === 'inserted') $inserted++;
            elseif ($outcome === 'updated') $updated++;
        }
        $this->ci->Provider_model->record_sync(
            $provider->id, 'services', 'SUCCESS', null,
            $inserted + $updated,
            (int)round((microtime(true) - $start) * 1000)
        );
        $this->ci->db->trans_complete();

        return array(
            'ok' => true,
            'inserted' => $inserted,
            'updated' => $updated,
            'total' => $inserted + $updated,
            'latency_ms' => (int)round((microtime(true) - $start) * 1000),
        );
    }

    /**
     * Pull a VTU vendor's price list into vtu_products.
     *
     * provider_services is an SMM-panel shape (rate per 1000, min/max
     * quantity) and means nothing for a data bundle, so VTU syncs land in the
     * VTU catalogue instead. Two rules make this safe to run on a live panel:
     *
     *   - it never overwrites a price we set. The vendor's amount becomes
     *     provider_cost; our selling price is only filled in when the row does
     *     not have one yet. A sync must not be able to move the panel onto a
     *     losing margin.
     *   - a network the vendor does not carry is skipped, not failed. One
     *     unsupported disco should not abort the other twenty.
     *
     * @return array{ok:bool,inserted?:int,updated?:int,total?:int,skipped?:int,error?:string,latency_ms?:int}
     */
    private function sync_vtu_catalogue($provider) {
        $this->ci->load->model(array('Vtu_network_model', 'Vtu_product_model'));
        $start = microtime(true);

        try {
            $adapter = $this->vtu_adapter($provider);
        } catch (Exception $e) {
            $latency = (int)round((microtime(true) - $start) * 1000);
            $this->ci->Provider_model->record_sync($provider->id, 'services', 'FAILED', $e->getMessage(), 0, $latency);
            return array('ok' => false, 'error' => $e->getMessage(), 'latency_ms' => $latency);
        }
        // Every adapter in the VTU registry answers variations() (see
        // VtuProviderInterface). Keep a guard for a third-party adapter built
        // against the old eight-method contract, but tell the operator what
        // is actually wrong instead of a dead-end "cannot list products".
        if (!is_callable(array($adapter, 'variations'))) {
            $latency = (int)round((microtime(true) - $start) * 1000);
            $type = strtoupper((string)($provider->api_type ?? 'VTU'));
            $err = 'The '.$type.' adapter has no product list: it does not implement '
                  .'variations(). Manage this provider\'s catalogue by hand in '
                  .'Admin > Catalogue, or register an adapter that implements '
                  .'the VTU catalogue contract.';
            $this->ci->Provider_model->record_sync($provider->id, 'services', 'FAILED', $err, 0, $latency);
            return array('ok' => false, 'error' => $err, 'latency_ms' => $latency);
        }

        // An adapter may declare which of our service types it can list.
        // Call it through the instance so both static and instance methods
        // work, and never let a broken declaration abort the whole sync.
        $default_types = array('DATA', 'CABLE', 'EXAM_PIN');
        $types = $default_types;
        if (is_callable(array($adapter, 'catalogue_types'))) {
            try {
                $declared = $adapter->catalogue_types();
                if (is_array($declared)) {
                    $known = array(
                        'AIRTIME', 'DATA', 'CABLE', 'ELECTRICITY', 'EXAM_PIN',
                        'RECHARGE_PIN', 'DATA_PIN', 'BULK_SMS', 'SMM', 'BETTING', 'VIRTUAL_CARD',
                    );
                    $clean = array_values(array_intersect(
                        array_filter($declared, 'is_string'), $known));
                    if ($clean) $types = $clean;
                }
            } catch (Exception $e) {
                $types = $default_types;
            }
        }

        // Vendor-driven coverage. `active()` only returns networks an operator
        // switched on, and a price list can only be mirrored into a network row
        // that exists — so a service the vendor sells for a network we do not
        // stock (Smile data, NBAIS/NABTEB result-checker PINs) was never asked
        // for its plan list at all: the sync reported success while those
        // services silently never arrived. Ask the adapter what it publishes
        // today, create the missing rows and import them in this same pass.
        $new_networks = array();
        $off_networks = array();
        $declared = array();
        $errors = array();
        if (is_callable(array($adapter, 'catalogue_networks'))) {
            try {
                $result = $adapter->catalogue_networks();
                if (is_array($result)) $declared = $result;
            } catch (Exception $e) {
                $errors[] = 'Vendor network discovery failed: '.$e->getMessage();
            }
        }

        // A vendor may also name networks for a service it has no price list
        // for (electricity: which discos it can pay). Those types join the walk
        // so the network and its one order row can be created, but only for the
        // declared entries — no variations() call is made for them.
        $loop_types = $types;
        foreach ($declared as $row) {
            if (!is_array($row) || empty($row['variable'])) continue;
            $decl_type = strtoupper(trim((string)($row['service_type'] ?? '')));
            if ($decl_type !== '' && !in_array($decl_type, $loop_types, true)) {
                $loop_types[] = $decl_type;
            }
        }

        $inserted = 0; $updated = 0; $unchanged = 0; $paused = 0; $skipped = 0;
        foreach ($loop_types as $type) {
            $claimed = in_array($type, $types, true);
            $networks = array();
            if ($claimed) {
                foreach ($this->ci->Vtu_network_model->active($type) as $network) {
                    $networks[(int)$network->id] = $network;
                }
            }
            foreach ($declared as $row) {
                if (!is_array($row)) continue;
                $code = strtoupper(trim((string)($row['code'] ?? '')));
                $decl_type = strtoupper(trim((string)($row['service_type'] ?? '')));
                if ($code === '' || $decl_type !== strtoupper($type)) continue;
                if (!$claimed && empty($row['variable'])) continue;
                $name = isset($row['name']) && is_scalar($row['name']) ? trim((string)$row['name']) : $code;
                try {
                    if (is_callable(array($this->ci->Vtu_network_model, 'ensure'))) {
                        $ensured = $this->ci->Vtu_network_model->ensure($code, $name, $type, 500);
                    } elseif (is_callable(array($this->ci->Vtu_network_model, 'find_by_code'))) {
                        $ensured = array($this->ci->Vtu_network_model->find_by_code($code), false);
                    } else {
                        $ensured = array(null, false);
                    }
                } catch (Exception $e) {
                    // `code` is UNIQUE: a concurrent sync may have created the
                    // row between our lookup and this insert. Its products are
                    // imported by that run, so skipping here loses nothing.
                    $errors[] = $code.': '.$e->getMessage();
                    continue;
                }
                $net = is_array($ensured) ? $ensured[0] : null;
                if (!$net) continue;
                if (!empty($ensured[1])) $new_networks[$code] = $type;

                // A variable-amount network (electricity) has no price list to
                // mirror: give it its one order row and move on. The row is
                // inactive and unpriced, so nothing is sellable until an
                // operator sets the bounds in Admin > Catalogue.
                if (!empty($row['variable'])) {
                    $varied = 'unchanged';
                    if (is_callable(array($this->ci->Vtu_product_model, 'ensure_variable'))) {
                        try {
                            $varied = $this->ci->Vtu_product_model->ensure_variable(
                                $provider->id, (int)$net->id, $code, $type, $name);
                        } catch (Exception $e) {
                            $errors[] = $code.': '.$e->getMessage();
                        }
                    }
                    if ($varied === 'inserted') $inserted++;
                    if (isset($net->is_active) && (int)$net->is_active !== 1) {
                        $off_networks[$code] = $type;
                    }
                    continue;
                }

                $networks[(int)$net->id] = $net;
            }
            foreach ($networks as $network) {
                try {
                    $res = $adapter->variations($network->code);
                } catch (Exception $e) {
                    $skipped++;
                    $errors[] = $network->code.': '.$e->getMessage();
                    continue;
                }
                if (!is_array($res) || empty($res['ok'])
                    || empty($res['variations']) || !is_array($res['variations'])) {
                    $skipped++;
                    if (is_array($res) && !empty($res['error'])) {
                        $errors[] = $network->code.': '.$res['error'];
                    }
                    continue;
                }
                // A network the operator switched off is mirrored anyway, so
                // nothing is quietly missing from Admin > Catalogue; only one
                // that really produced services is worth reporting as hidden.
                if (isset($network->is_active) && (int)$network->is_active !== 1) {
                    $off_networks[$network->code] = $type;
                }
                foreach ($res['variations'] as $i => $v) {
                    if (!is_array($v)) { $skipped++; continue; }
                    $outcome = $this->ci->Vtu_product_model->upsert_from_provider(
                        $provider->id, (int)$network->id, $type, $v, $i);
                    if ($outcome === 'inserted') {
                        $inserted++;
                    } elseif ($outcome === 'updated') {
                        $updated++;
                        if (!empty($this->ci->Vtu_product_model->last_upsert_paused)) {
                            $paused++;
                        }
                    } elseif ($outcome === 'unchanged' && !empty($v['variation_code'])) {
                        $unchanged++;
                    }
                }
            }
        }

        $seen_total = $inserted + $updated + $unchanged;
        $latency = (int)round((microtime(true) - $start) * 1000);
        // Nothing at all came back: that is a failed sync, not an empty one.
        if ($seen_total === 0 && $errors) {
            $message = implode(' | ', array_slice($errors, 0, 5));
            $this->ci->Provider_model->record_sync($provider->id, 'services', 'FAILED', $message, 0, $latency);
            return array('ok' => false, 'error' => $message, 'latency_ms' => $latency);
        }

        $notes = array();
        if ($new_networks) {
            $codes = array_keys($new_networks);
            $notes[] = 'Added '.count($codes).' vendor network'.(count($codes) === 1 ? '' : 's')
                .' that had no catalogue row ('.implode(', ', array_slice($codes, 0, 6))
                .') — price and activate their services in Admin > Catalogue';
        }
        if ($off_networks) {
            $codes = array_keys($off_networks);
            $notes[] = count($codes).' vendor network'.(count($codes) === 1 ? ' is' : 's are')
                .' switched off in Admin > Catalogue ('.implode(', ', array_slice($codes, 0, 6))
                .'), so their imported services stay hidden from customers';
        }
        if ($paused > 0) {
            $notes[] = 'Paused '.$paused.' active product'.($paused === 1 ? '' : 's').' whose vendor cost rose above selling price';
        }
        if ($errors) {
            $notes[] = 'Skipped: '.implode(' | ', array_slice($errors, 0, 5));
        }

        $this->ci->Provider_model->record_sync(
            $provider->id, 'services', 'SUCCESS',
            $notes ? implode(' · ', $notes) : null,
            $seen_total, $latency
        );

        return array(
            'ok'              => true,
            'inserted'        => $inserted,
            'updated'         => $updated,
            'unchanged'       => $unchanged,
            'paused'          => $paused,
            'total'           => $seen_total,
            'skipped'         => $skipped,
            'networks_created' => $new_networks ? count($new_networks) : 0,
            'networks_off'    => array_keys($off_networks),
            'latency_ms'      => $latency,
        );
    }

    /**
     * Pull a number vendor's availability and pricing into number_products.
     *
     * Same two rules as the VTU sync, for the same reasons:
     *
     *   - the vendor owns cost and stock, never `price`. A number vendor's
     *     stock moves minute to minute and its price moves with it; letting a
     *     sync write our selling price would re-price the panel every hour.
     *   - a (country, service) pair the panel does not carry is skipped, not
     *     created. 5sim sells hundreds of services; the catalogue is an
     *     operator decision.
     *
     * A vendor cost that could not be converted into the base currency is
     * recorded as NULL rather than as a rouble figure sitting in a naira
     * column — see FiveSimAdapter's rate_to_base note.
     */
    private function sync_number_catalogue($provider) {
        $this->ci->load->model(array('Number_country_model', 'Number_service_model', 'Number_product_model'));
        $start = microtime(true);

        try {
            $adapter = $this->number_adapter($provider);
        } catch (Exception $e) {
            $latency = (int)round((microtime(true) - $start) * 1000);
            $this->ci->Provider_model->record_sync($provider->id, 'services', 'FAILED', $e->getMessage(), 0, $latency);
            return array('ok' => false, 'error' => $e->getMessage(), 'latency_ms' => $latency);
        }

        // Index our services by code once, so an unknown vendor product is a
        // cheap skip rather than a query each time.
        $services = array();
        foreach ($this->ci->Number_service_model->all() as $s) {
            $services[strtoupper($s->code)] = $s;
        }

        // Ask the vendor once which countries it actually carries (current
        // protocol: GET /guest/countries). A panel country the vendor has
        // dropped is then a local skip instead of a doomed HTTP call per
        // country — and the sync record says so, instead of a row of
        // identical "bad country" errors. If the list itself cannot be
        // fetched, sync the old way; the per-country products() call still
        // guards itself.
        $active_countries = $this->ci->Number_country_model->active();
        $vendor_countries = null;
        $vendor_country_codes = array();
        if ($active_countries && method_exists($adapter, 'countries')) {
            $list = $adapter->countries();
            if (!empty($list['ok']) && !empty($list['countries'])) {
                $vendor_countries = $list['countries'];
                $vendor_country_codes = $list['country_codes'] ?? array();
            }
        }

        $inserted = 0; $updated = 0; $skipped = 0; $errors = array();
        $empty_countries = 0; $unmatched = 0; $unmatched_codes = array();
        $not_imported = 0; $unconverted = 0; $inactive_services = 0;
        foreach ($active_countries as $country) {
            try {
                if ($vendor_countries !== null) {
                    $slug = strtolower($vendor_country_codes[strtoupper($country->code)] ?? $country->code);
                    if (!isset($vendor_countries[$slug])) {
                        $skipped++;
                        $errors[] = $country->code.': not carried by the vendor';
                        continue;
                    }
                }
                $res = $adapter->products($country->code);
            } catch (Exception $e) {
                $skipped++;
                $errors[] = $country->code.': '.$e->getMessage();
                continue;
            }
            if (empty($res['ok'])) {
                $skipped++;
                $errors[] = $country->code.': '.(!empty($res['error']) ? $res['error'] : 'vendor did not return offers');
                continue;
            }
            if (empty($res['products'])) {
                $skipped++;
                $empty_countries++;
                continue;
            }
            if (!is_array($res['products'])) {
                $skipped++;
                $errors[] = $country->code.': vendor returned an unusable offer list';
                continue;
            }
            foreach ($res['products'] as $i => $row) {
                if (!is_array($row)) { $skipped++; $not_imported++; continue; }
                $code = isset($row['service']) && is_scalar($row['service']) ? strtoupper((string)$row['service']) : '';
                if ($code === '' || !isset($services[$code])) {
                    $skipped++;
                    $unmatched++;
                    // Only display bounded, simple identifiers from a vendor.
                    if (count($unmatched_codes) < 5 && preg_match('/^[A-Z0-9._-]{1,32}$/D', $code)) {
                        $unmatched_codes[$code] = $code;
                    }
                    continue;
                }

                $outcome = $this->ci->Number_product_model->upsert_from_provider(
                    $provider->id, (int)$country->id, (int)$services[$code]->id, $row, $i);
                if ($outcome === 'inserted') $inserted++;
                elseif ($outcome === 'updated') $updated++;
                else { $skipped++; $not_imported++; continue; }
                if (!isset($row['cost']) || !is_numeric($row['cost'])) $unconverted++;
                if (isset($services[$code]->is_active) && !(int)$services[$code]->is_active) $inactive_services++;
            }
        }

        $latency = (int)round((microtime(true) - $start) * 1000);

        // A successful HTTP response is not the same as a populated or
        // sellable catalogue. Preserve useful explanations in the sync log as
        // well as the immediate result, without inventing services or prices.
        $warnings = array();
        if (!$active_countries) $warnings[] = 'No active number countries are configured.';
        if ($inserted + $updated === 0) {
            $warnings[] = 'No number offers were imported or updated. Check the vendor availability and panel country/service mappings.';
        }
        if ($empty_countries) {
            $warnings[] = $empty_countries.' active '.($empty_countries === 1 ? 'country returned' : 'countries returned').' no offers.';
        }
        if ($unmatched) {
            $warnings[] = 'Skipped '.$unmatched.' '.($unmatched === 1 ? 'offer' : 'offers').' with no matching panel service'
                .($unmatched_codes ? ' ('.implode(', ', $unmatched_codes).')' : '').'.';
        }
        if ($not_imported) {
            $warnings[] = $not_imported.' '.($not_imported === 1 ? 'offer could' : 'offers could')
                .' not be imported because the catalogue mapping was invalid or belonged to another provider.';
        }
        if ($unconverted) {
            $warnings[] = $unconverted.' imported or updated '.($unconverted === 1 ? 'offer has' : 'offers have')
                .' no converted cost. Set a current currency conversion rate before pricing or selling.';
        }
        if ($inactive_services) {
            $warnings[] = $inactive_services.' imported or updated '.($inactive_services === 1 ? 'offer belongs' : 'offers belong')
                .' to an inactive panel service and will not be visible to customers.';
        }
        if ($errors) $warnings[] = 'Some countries could not be synced: '.implode(' | ', array_slice($errors, 0, 5)).'.';
        if ($inserted === 0 && $updated === 0 && $errors) {
            $message = implode(' ', $warnings);
            $this->ci->Provider_model->record_sync($provider->id, 'services', 'FAILED', $message, 0, $latency);
            return array('ok' => false, 'error' => $message, 'latency_ms' => $latency);
        }

        $this->ci->Provider_model->record_sync(
            $provider->id, 'services', 'SUCCESS',
            $warnings ? implode(' ', $warnings) : null,
            $inserted + $updated, $latency
        );

        return array(
            'ok'       => true,
            'inserted' => $inserted,
            'updated'  => $updated,
            'total'    => $inserted + $updated,
            'skipped'  => $skipped,
            'warnings' => $warnings,
            'latency_ms' => $latency,
        );
    }

    /**
     * Pull a gift card vendor's catalogue into giftcard_brands/products (§23).
     *
     * The same rule as every other sync — the vendor owns cost, we own price —
     * with one addition that is specific to this domain: the catalogue is
     * *large*. Reloadly lists thousands of products across 140 countries, and
     * importing all of them would bury the operator's twenty real products in
     * a list nobody can price. So the sync is scoped to the countries the
     * panel has decided to sell (giftcard_countries in the config, defaulting
     * to the ones the seed ships), and anything outside that is never fetched.
     *
     * A country the vendor rejects is skipped, not failed: one unsupported
     * market must not abort the other five.
     *
     * @return array{ok:bool,inserted?:int,updated?:int,total?:int,skipped?:int,error?:string,latency_ms?:int}
     */
    private function sync_giftcard_catalogue($provider) {
        $this->ci->load->model(array('Giftcard_brand_model', 'Giftcard_product_model'));
        $start = microtime(true);

        try {
            $adapter = $this->giftcard_adapter($provider);
        } catch (Exception $e) {
            $latency = (int)round((microtime(true) - $start) * 1000);
            $this->ci->Provider_model->record_sync($provider->id, 'services', 'FAILED', $e->getMessage(), 0, $latency);
            return array('ok' => false, 'error' => $e->getMessage(), 'latency_ms' => $latency);
        }

        $inserted = 0; $updated = 0; $skipped = 0; $errors = array();
        // Brands are resolved once per name, not once per denomination: a
        // hundred Amazon products must not be a hundred brand upserts.
        $brands = array();

        foreach ($this->giftcard_countries() as $country) {
            try {
                $res = $adapter->products($country);
            } catch (Exception $e) {
                $skipped++;
                $errors[] = $country.': '.$e->getMessage();
                continue;
            }
            if (empty($res['ok']) || empty($res['products'])) {
                $skipped++;
                if (!empty($res['error'])) $errors[] = $country.': '.$res['error'];
                continue;
            }

            foreach ($res['products'] as $i => $row) {
                $name = trim((string)($row['brand_name'] ?? ''));
                if ($name === '') { $skipped++; continue; }

                if (!isset($brands[$name])) {
                    $brands[$name] = $this->ci->Giftcard_brand_model->upsert_from_provider($row, count($brands));
                }
                if (!$brands[$name]) { $skipped++; continue; }

                $outcome = $this->ci->Giftcard_product_model->upsert_from_provider(
                    $provider->id, $brands[$name], $row, $i);
                if ($outcome === 'inserted') $inserted++;
                elseif ($outcome === 'updated') $updated++;
                else $skipped++;
            }
        }

        $latency = (int)round((microtime(true) - $start) * 1000);
        if ($inserted === 0 && $updated === 0 && $errors) {
            $message = implode(' | ', array_slice($errors, 0, 5));
            $this->ci->Provider_model->record_sync($provider->id, 'services', 'FAILED', $message, 0, $latency);
            return array('ok' => false, 'error' => $message, 'latency_ms' => $latency);
        }

        $this->ci->Provider_model->record_sync(
            $provider->id, 'services', 'SUCCESS',
            $errors ? 'Skipped: '.implode(' | ', array_slice($errors, 0, 5)) : null,
            $inserted + $updated, $latency
        );

        return array(
            'ok'       => true,
            'inserted' => $inserted,
            'updated'  => $updated,
            'total'    => $inserted + $updated,
            'skipped'  => $skipped,
            'latency_ms' => $latency,
        );
    }

    /** Which markets the gift card sync imports, from config. */
    private function giftcard_countries() {
        $configured = $this->ci->config->item('giftcard_countries');
        if (is_string($configured) && trim($configured) !== '') {
            $configured = array_map('trim', explode(',', $configured));
        }
        if (!is_array($configured) || !$configured) return array('US');
        $out = array();
        foreach ($configured as $c) {
            $c = strtoupper(substr(trim((string)$c), 0, 2));
            if ($c !== '' && !in_array($c, $out, true)) $out[] = $c;
        }
        return $out ?: array('US');
    }

    /**
     * Pull the current provider balance and update the row.
     */
    public function sync_balance($provider) {
        $res = $this->test_connection($provider);
        if (!$res['ok']) return $res;
        return array(
            'ok' => true,
            'balance' => $res['balance'],
            'currency' => $res['currency'],
            'latency_ms' => $res['latency_ms'],
        );
    }

    /**
     * Normalize a provider service row into our canonical shape.
     * Tolerates the common SMM panel fields (service/service/ID, name, rate,
     * min/max, type, category) and ignores unknown columns.
     */
    public function normalize_service($row) {
        if (!is_array($row)) return null;
        // Panels differ in both key spelling and casing ('ID', 'Service',
        // 'minimum'), so match case-insensitively across the known aliases.
        $lower = array();
        foreach ($row as $k => $v) $lower[strtolower((string)$k)] = $v;
        $pick = function(array $keys) use ($lower) {
            foreach ($keys as $k) {
                if (isset($lower[$k]) && $lower[$k] !== '') return $lower[$k];
            }
            return null;
        };

        $id   = $pick(array('service', 'service_id', 'serviceid', 'id'));
        $name = $pick(array('name', 'title', 'service_name'));
        $rate = $pick(array('rate', 'cost', 'price', 'rate_per_1000'));
        if ($id === null || $name === null || $rate === null) return null;
        if (!is_numeric($rate) || $rate < 0) return null;

        return array(
            'provider_service_id' => (string)$id,
            'name'               => mb_substr((string)$name, 0, 255),
            'category'           => $pick(array('category', 'category_name')),
            'rate'               => number_format((float)$rate, 8, '.', ''),
            'min_quantity'       => (int)($pick(array('min', 'minimum', 'min_order')) ?? 1),
            'max_quantity'       => (int)($pick(array('max', 'maximum', 'max_order')) ?? 0),
            'service_type'       => $this->map_type($pick(array('type', 'service_type')) ?? 'DEFAULT'),
            'cancel'             => $this->flag($row, 'cancel'),
            'refill'             => $this->flag($row, 'refill'),
            'dripfeed'           => $this->flag($row, 'dripfeed'),
            'raw'                => $row,
        );
    }

    private function map_type($raw) {
        $t = strtoupper(str_replace(array('-', ' '), '_', (string)$raw));
        $allowed = array('DEFAULT','CUSTOM_COMMENTS','CUSTOM','PACKAGE','SUBSCRIPTION',
                         'MENTIONS_USER_FOLLOWERS','MENTIONS_HASHTAG','MENTIONS',
                         'COMMENT_LIKES','POLL_VOTES');
        // Common provider spellings that mean one of the canonical types.
        $aliases = array(
            'SUBSCRIPTIONS'          => 'SUBSCRIPTION',
            'DRIP_FEED'              => 'DEFAULT',
            'COMMENTS'               => 'CUSTOM_COMMENTS',
            'CUSTOM_COMMENT'         => 'CUSTOM_COMMENTS',
            'CUSTOM_COMMENTS_PACKAGE'=> 'CUSTOM_COMMENTS',
            'MENTIONS_CUSTOM_LIST'   => 'MENTIONS',
            'MENTIONS_USER_FOLLOWER' => 'MENTIONS_USER_FOLLOWERS',
            'MENTIONS_HASHTAGS'      => 'MENTIONS_HASHTAG',
            'POLL_VOTE'              => 'POLL_VOTES',
            'COMMENT_LIKE'           => 'COMMENT_LIKES',
            'PACKAGES'               => 'PACKAGE',
        );
        if (isset($aliases[$t])) $t = $aliases[$t];
        return in_array($t, $allowed, true) ? $t : 'DEFAULT';
    }

    private function flag($row, $key) {
        foreach (array($key, $key.'_supported') as $k) {
            if (isset($row[$k])) {
                $v = $row[$k];
                if (is_bool($v)) return $v;
                return in_array(strtolower((string)$v), array('1','true','yes','on'), true);
            }
        }
        return false;
    }

    /**
     * Create a provider from form input, encrypting the API key at rest.
     *
     * @return array{ok:bool,provider?:object,error?:string,errors?:array}
     */
    public function create_provider(array $input) {
        $errors = $this->validate($input);
        if ($errors) return array('ok' => false, 'errors' => $errors);

        $type = strtoupper($input['api_type'] ?? 'STANDARD_SMM');
        $hero_currency = $type === 'HEROSMS' ? $this->herosms_currency($input) : null;
        $data = array(
            'public_id'         => marvy_public_id(),
            'name'              => trim($input['name']),
            'api_url'           => rtrim(trim($input['api_url']), '/'),
            'api_key_encrypted' => $this->ci->encryptionservice->encrypt($this->credential_payload($input)),
            'api_type'          => strtoupper($input['api_type'] ?? 'STANDARD_SMM'),
            'status'            => $input['status'] ?? 'ACTIVE',
            'currency'          => $hero_currency ?: ($input['currency'] ?? marvy_base_currency()),
            'timeout_ms'        => (int)($input['timeout_ms'] ?? 15000),
            'sync_interval_minutes' => max(1, (int)($input['sync_interval_minutes'] ?? 60)),
            // The console asks for a percentage (0–200); a raw multiplier is
            // still accepted for API/CLI callers that already speak it.
            'rate_multiplier'   => isset($input['markup_percent']) && $input['markup_percent'] !== ''
                ? number_format(1 + (min(self::MAX_MARKUP_PERCENT, max(0, (float)$input['markup_percent'])) / 100), 8, '.', '')
                : number_format((float)($input['rate_multiplier'] ?? 1.0), 8, '.', ''),
            'markup'            => number_format((float)($input['markup'] ?? 0.0), 8, '.', ''),
            'notes'             => $input['notes'] ?? null,
            'created_at'        => gmdate('Y-m-d H:i:s'),
        );
        if ($type === 'HEROSMS') {
            $data['retry_policy'] = json_encode(array('herosms' => array('currency' => $hero_currency)));
        }
        $provider = $this->ci->Provider_model->create($data);
        $this->ci->load->model('Audit_log_model');
        // request_id is protected on MY_Controller: property_exists() reports
        // TRUE but reading it from here raises an Error. Use the accessor.
        $this->ci->Audit_log_model->record(
            (isset($this->ci->authservice) && $this->ci->authservice) ? $this->ci->authservice->id() : null,
            'provider.create', 'providers', $provider->public_id,
            null, array('name'=>$provider->name,'api_url'=>$provider->api_url),
            $this->ci->input->ip_address(), $this->ci->input->user_agent(),
            method_exists($this->ci, 'request_id') ? $this->ci->request_id() : null);
        return array('ok' => true, 'provider' => $provider);
    }

    /**
     * Percentage markup, the way an operator actually thinks about it.
     *
     * A provider row prices with `rate = vendor_rate * rate_multiplier + markup`.
     * Admins do not think in multipliers, they think "sell this vendor's stock
     * at 20% over cost", so the console offers 0–200% and this converts it:
     * 20% -> 1.20000000. Zero percent is legitimate (resell at cost).
     *
     * @param float $percent   0–200, the increase over the vendor's own rate
     * @param float $flat      optional flat amount added after the percentage
     * @param bool  $reprice   also re-price the services already mirrored from
     *                         this provider that opted into auto price sync
     */
    public function set_pricing_rule($provider, $percent, $flat = 0.0, $reprice = false) {
        if (!is_numeric($percent) || (float)$percent < 0 || (float)$percent > self::MAX_MARKUP_PERCENT) {
            return array('ok' => false, 'error' => 'Choose a markup between 0% and '.self::MAX_MARKUP_PERCENT.'%.');
        }
        if (!is_numeric($flat) || (float)$flat < 0) {
            return array('ok' => false, 'error' => 'The flat amount cannot be negative.');
        }

        $multiplier = number_format(1 + ((float)$percent / 100), 8, '.', '');
        $flat_value = number_format((float)$flat, 8, '.', '');
        $before = array(
            'rate_multiplier' => (string)$provider->rate_multiplier,
            'markup'          => (string)$provider->markup,
        );
        $after = array('rate_multiplier' => $multiplier, 'markup' => $flat_value);

        $this->ci->db->where('id', (int)$provider->id)->update('providers', array_merge($after, array(
            'updated_at' => gmdate('Y-m-d H:i:s'),
        )));

        $repriced = 0;
        if ($reprice) {
            $repriced = $this->reprice_auto_synced_services($provider->id, $multiplier, $flat_value);
        }

        $this->ci->load->model('Audit_log_model');
        $this->ci->Audit_log_model->record(
            (isset($this->ci->authservice) && $this->ci->authservice) ? $this->ci->authservice->id() : null,
            'provider.pricing_rule', 'providers', $provider->public_id,
            $before, array_merge($after, array('percent' => (float)$percent, 'repriced' => $repriced)),
            $this->ci->input->ip_address(), $this->ci->input->user_agent(),
            method_exists($this->ci, 'request_id') ? $this->ci->request_id() : null);

        return array('ok' => true, 'percent' => (float)$percent, 'multiplier' => $multiplier,
            'flat' => $flat_value, 'repriced' => $repriced, 'error' => null);
    }

    /**
     * Apply a new pricing rule to services already mirrored from a provider.
     *
     * Only rows that opted into `auto_price_sync` are touched: a rate an admin
     * typed by hand is never overwritten by a provider-level rule. The vendor
     * cost used is `services.provider_rate`, the last cost the sync recorded —
     * so this never invents a price out of a stale selling rate.
     */
    private function reprice_auto_synced_services($provider_id, $multiplier, $flat) {
        $rows = $this->ci->db->select('id, provider_rate', false)
            ->where('provider_id', (int)$provider_id)
            ->where('auto_price_sync', 1)
            ->where('provider_rate IS NOT NULL', null, false)
            ->get('services')->result();

        $count = 0;
        foreach ($rows as $row) {
            $rate = bcadd(bcmul((string)$row->provider_rate, (string)$multiplier, 8), (string)$flat, 8);
            if (!preg_match('/^(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{8})$/', $rate) || bccomp($rate, '0', 8) <= 0) {
                continue;
            }
            $this->ci->db->where('id', (int)$row->id)->update('services', array(
                'rate' => $rate,
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ));
            $count++;
        }
        return $count;
    }

    /** The percentage a provider's current multiplier represents. */
    public static function markup_percent($provider) {
        $multiplier = (float)(isset($provider->rate_multiplier) ? $provider->rate_multiplier : 1);
        return round(max(0, ($multiplier - 1) * 100), 2);
    }

    /**
     * Delete a provider and everything that only exists because of it.
     *
     * Until now a provider row was immortal: once added, the only way out was
     * SQL, because the schema (deliberately) has no ON DELETE path wired to a
     * screen. This is the screen half.
     *
     * What goes, what stays — spelled out because both halves are surprising:
     *
     *   - **Gone:** the provider row, its synced catalogue (provider_services),
     *     its panel services (`services` rows linked via `provider_id`, plus
     *     their dependent pricing/favorite rows), its provider-owned catalogue
     *     products (`vtu_products`, `number_products`, `identity_products`,
     *     `giftcard_products` where `provider_id = $id`), its sync/health logs,
     *     its provider_orders mapping rows and its provider_transactions ledger.
     *     Nothing is left orphaned.
     *   - **Kept, unlinked:** past orders (and refills, cancellation requests,
     *     subscriptions, service transactions) and seeded/manual products
     *     (`provider_id IS NULL`) stay intact.
     *   - **Protected:** if any of this provider's `services` rows is already
     *     referenced by `orders`, `dripfeed_orders`, or `subscriptions`, the
     *     entire delete rolls back with an actionable error so historical
     *     records remain intact (matching MySQL's `ON DELETE RESTRICT` FKs).
     *
     * Every step runs inside one database transaction under a `FOR UPDATE` lock
     * on the provider row, so either the provider and all of its services are
     * removed together or neither is.
     *
     * @return array{ok:bool, error?:string, counts?:array}
     */
    public function delete_provider($provider) {
        if (!$provider || empty($provider->id)) {
            return array('ok' => false, 'error' => 'Unknown provider.');
        }
        $id = (int)$provider->id;
        if (!$this->ci->db->trans_begin()) {
            return array('ok' => false, 'error' => 'The delete could not be started.');
        }
        try {
            // HeroSMS dispatch takes this same row lock before calling the
            // vendor. Check references only after acquiring it so a concurrent
            // purchase cannot be orphaned between the check and deletion.
            $current = $this->ci->Provider_model->find_for_update($id);
            if (!$current) {
                $this->ci->db->trans_rollback();
                return array('ok' => false, 'error' => 'Unknown provider.');
            }
            if (strtoupper((string)$current->api_type) === 'PRESTMIT'
                && $this->ci->db->where('provider_id', $id)->where('service_domain', 'GIFTCARD')
                    ->count_all_results('service_transactions') > 0) {
                $this->ci->db->trans_rollback();
                return array('ok' => false, 'error' => 'This Prestmit provider has gift-card purchase history. Disable it instead.');
            }
            if (strtoupper((string)$current->api_type) === 'HEROSMS'
                && (($this->ci->db->table_exists('number_products')
                        && $this->ci->db->where('provider_id', $id)->count_all_results('number_products') > 0)
                    || ($this->ci->db->table_exists('service_transactions')
                        && $this->ci->db->where('provider_id', $id)->where('service_domain', 'NUMBER')
                            ->count_all_results('service_transactions') > 0))) {
                $this->ci->db->trans_rollback();
                return array('ok' => false, 'error' => 'This HeroSMS provider has catalogue rows or number history. Deactivate or delete its number products in Admin > Catalogue before deleting it.');
            }
            if ($this->ci->db->table_exists('giftcard_sales')
                && $this->ci->db->where('provider_id', $id)->count_all_results('giftcard_sales') > 0) {
                $this->ci->db->trans_rollback();
                return array('ok' => false, 'error' => 'This provider has gift-card sale history and cannot be deleted. Disable it instead.');
            }

            $service_ids = array();
            if ($this->ci->db->table_exists('services')) {
                $rows = $this->ci->db->select('id')->where('provider_id', $id)->get('services')->result();
                foreach ($rows as $row) {
                    $service_ids[] = (int)$row->id;
                }
            }
            if (!empty($service_ids)) {
                foreach (array(
                    'orders'          => 'order',
                    'dripfeed_orders' => 'drip-feed',
                    'subscriptions'   => 'subscription',
                ) as $hist_table => $label) {
                    if (!$this->ci->db->table_exists($hist_table)) continue;
                    if ($this->ci->db->where_in('service_id', $service_ids)->count_all_results($hist_table) > 0) {
                        $this->ci->db->trans_rollback();
                        return array(
                            'ok'    => false,
                            'error' => 'This provider has services with '.$label
                                .' history and cannot be deleted without losing history. Disable it instead.',
                        );
                    }
                }
            }

            $catalogue_tables = array('vtu_products', 'number_products', 'identity_products', 'giftcard_products');
            $catalogue_count = 0;
            foreach ($catalogue_tables as $ct) {
                if (!$this->ci->db->table_exists($ct)) continue;
                $catalogue_count += (int)$this->ci->db->where('provider_id', $id)->count_all_results($ct);
            }

            $counts = array(
                'synced_services'    => $this->ci->db->table_exists('provider_services')
                    ? (int)$this->ci->db->where('provider_id', $id)->count_all_results('provider_services') : 0,
                'panel_services'     => count($service_ids),
                'catalogue_products' => $catalogue_count,
                'orders'             => $this->ci->db->table_exists('orders')
                    ? (int)$this->ci->db->where('provider_id', $id)->count_all_results('orders') : 0,
            );
            // Mirrors, linked panel services, and provider-owned catalogue
            // products are removed; customer history stays intact with provider_id unlinked.
            foreach (array('provider_services', 'provider_sync_logs', 'provider_health_logs',
                           'provider_orders', 'provider_transactions') as $table) {
                if (!$this->ci->db->table_exists($table)) continue;
                if (!$this->ci->db->where('provider_id', $id)->delete($table)) throw new RuntimeException('Delete failed');
            }
            foreach (array('orders', 'refills', 'cancellation_requests', 'subscriptions', 'service_transactions') as $table) {
                if (!$this->ci->db->table_exists($table)) continue;
                if (!$this->ci->db->where('provider_id', $id)->update($table, array('provider_id' => null))) {
                    throw new RuntimeException('Unlink failed');
                }
            }
            foreach ($catalogue_tables as $ct) {
                if (!$this->ci->db->table_exists($ct)) continue;
                if (!$this->ci->db->where('provider_id', $id)->delete($ct)) {
                    throw new RuntimeException('Catalogue product delete failed');
                }
            }
            // Clear service-level child rows explicitly so engines without FK
            // cascades (e.g. SQLite/FakeDb) leave no orphaned rows either.
            if (!empty($service_ids)) {
                foreach (array('service_prices', 'user_service_prices', 'service_favorites') as $child_table) {
                    if (!$this->ci->db->table_exists($child_table)) continue;
                    if (!$this->ci->db->where_in('service_id', $service_ids)->delete($child_table)) {
                        throw new RuntimeException('Service child delete failed');
                    }
                }
            }
            if ($this->ci->db->table_exists('services')
                && !$this->ci->db->where('provider_id', $id)->delete('services')) {
                throw new RuntimeException('Service delete failed');
            }
            if (!$this->ci->db->where('id', $id)->delete('providers')
                || $this->ci->db->trans_status() === false || !$this->ci->db->trans_commit()) {
                throw new RuntimeException('Delete failed');
            }
            return array('ok' => true, 'counts' => $counts, 'error' => null);
        } catch (Throwable $e) {
            $this->ci->db->trans_rollback();
            log_message('error', 'Provider delete failed');
            return array('ok' => false, 'error' => 'The delete failed and was rolled back.');
        }
    }

    /**
     * What actually gets encrypted into providers.api_key_encrypted.
     *
     * Most vendors issue one key. VTpass issues three, split by method
     * (api-key always, public-key for GET, secret-key for POST), so those are
     * stored as a JSON blob in the same column rather than adding two more
     * secret columns for one integration. VtpassAdapter reads either shape.
     */
    private function credential_payload(array $input) {
        $type = strtoupper($input['api_type'] ?? '');
        // Store the secret, not the paste: an operator who copies the vendor's
        // `Authorization: Token …` line must not have that stored as the key.
        if (!class_exists('ProviderKey')) require_once __DIR__.'/ProviderKey.php';
        if ($type === 'VTPASS') {
            return json_encode(array(
                'api_key'    => ProviderKey::normalise($input['api_key'] ?? ''),
                'public_key' => trim((string)($input['public_key'] ?? '')),
                'secret_key' => trim((string)($input['secret_key'] ?? '')),
            ));
        }
        // Dojah signs every call with a secret key *and* an AppId; the AppId
        // is not really secret, but keeping the pair together in one blob
        // means a key rotation swaps one column and cannot leave the two
        // halves out of step.
        if ($type === 'DOJAH') {
            return json_encode(array(
                'api_key' => ProviderKey::normalise($input['api_key'] ?? ''),
                'app_id'  => trim((string)($input['app_id'] ?? '')),
            ));
        }
        // Reloadly is OAuth2: the pair is exchanged for a bearer token rather
        // than sent on each call. Both halves are secret and useless apart, so
        // they travel in one blob for the same reason Dojah's do. The create
        // form reuses the api_key field for the client id, which keeps one
        // form working for every vendor — see validate().
        if ($type === 'PRESTMIT') {
            return json_encode(array(
                'api_key' => ProviderKey::normalise($input['api_key'] ?? ''),
                'api_secret' => ProviderKey::normalise($input['prestmit_api_secret'] ?? ''),
                'account_pin' => trim((string)($input['prestmit_account_pin'] ?? '')),
            ));
        }
        if ($type === 'RELOADLY') {
            return json_encode(array(
                'client_id'     => ProviderKey::normalise($input['api_key'] ?? ''),
                'client_secret' => ProviderKey::normalise($input['client_secret'] ?? ''),
            ));
        }
        return ProviderKey::normalise($input['api_key'] ?? '');
    }

    /** The account's denomination must be chosen, never guessed from prices. */
    private function herosms_currency(array $input) {
        $value = trim((string)($input['herosms_currency'] ?? ''));
        if ($value === '') {
            foreach (array('HEROSMS_CURRENCY', 'VP_HEROSMS_CURRENCY') as $key) {
                $env = getenv($key);
                if ($env !== false && trim((string)$env) !== '') { $value = trim((string)$env); break; }
            }
        }
        if ($value === '') $value = trim((string)($input['currency'] ?? ''));
        return strtoupper($value);
    }

    /** Reloadly cannot mint a token without both halves of the pair. */
    private function reloadly_credential_errors(array $input) {
        $errors = array();
        if (trim((string)($input['client_secret'] ?? '')) === '') {
            $errors[] = 'Reloadly needs the client secret from your dashboard alongside the client id.';
        }
        return $errors;
    }

    /** Dojah returns 401 for every call if either half of the pair is missing. */
    private function dojah_credential_errors(array $input) {
        $errors = array();
        if (trim((string)($input['app_id'] ?? '')) === '') {
            $errors[] = 'Dojah needs the AppId from your dashboard alongside the secret key.';
        }
        return $errors;
    }

    /** VTpass is unusable without all three keys, so refuse to store a half-set. */
    private function vtpass_credential_errors(array $input) {
        $errors = array();
        $public = trim((string)($input['public_key'] ?? ''));
        $secret = trim((string)($input['secret_key'] ?? ''));
        if ($public === '') $errors[] = 'VTpass needs a public key (PK_...) for lookups.';
        elseif (stripos($public, 'PK_') !== 0) $errors[] = 'The VTpass public key should start with PK_.';
        if ($secret === '') $errors[] = 'VTpass needs a secret key (SK_...) for purchases.';
        elseif (stripos($secret, 'SK_') !== 0) $errors[] = 'The VTpass secret key should start with SK_.';
        return $errors;
    }

    private function validate(array $input) {
        $errors = array();
        if (empty($input['name']) || mb_strlen($input['name']) < 2) $errors[] = 'Name is required.';
        if (empty($input['api_url']) || !filter_var($input['api_url'], FILTER_VALIDATE_URL)) $errors[] = 'A valid API URL is required.';
        $hero_env_key = false;
        if (strtoupper((string)($input['api_type'] ?? '')) === 'HEROSMS') {
            foreach (array('HEROSMS_API_KEY', 'VP_HEROSMS_API_KEY') as $env_key) {
                $value = getenv($env_key);
                if ($value !== false && trim((string)$value) !== '') { $hero_env_key = true; break; }
            }
        }
        if (empty($input['api_key']) && !$hero_env_key) $errors[] = 'API key is required.';
        // The whitelist is the registry, not a second hardcoded list: adding
        // an adapter must not require remembering to edit this line.
        if (isset($input['api_type'])
            && !in_array(strtoupper($input['api_type']), self::supported_types(), true)) {
            $errors[] = 'API type must be one of: '.implode(', ', self::supported_types()).'.';
        }
        if (isset($input['api_type']) && strtoupper($input['api_type']) === 'VTPASS') {
            foreach ($this->vtpass_credential_errors($input) as $e) $errors[] = $e;
        }
        if (isset($input['api_type']) && strtoupper($input['api_type']) === 'DOJAH') {
            foreach ($this->dojah_credential_errors($input) as $e) $errors[] = $e;
        }
        if (isset($input['api_type']) && strtoupper($input['api_type']) === 'RELOADLY') {
            foreach ($this->reloadly_credential_errors($input) as $e) $errors[] = $e;
        }
        if (isset($input['api_type']) && strtoupper($input['api_type']) === 'PRESTMIT') {
            require_once __DIR__.'/PrestmitAdapter.php';
            if (!PrestmitAdapter::valid_url($input['api_url'] ?? '')) {
                $errors[] = 'Prestmit URL must be https://dev-api.prestmit.io/partners/v1 or https://api.prestmit.io/partners/v1.';
            }
            // URL-only rotation leaves the entire encrypted credential set intact.
            if (!empty($input['api_key'])) {
                if (trim((string)($input['prestmit_api_secret'] ?? '')) === '') {
                    $errors[] = 'Prestmit requires its API secret alongside the key.';
                }
                if (!preg_match('/^[0-9]{4,6}$/', trim((string)($input['prestmit_account_pin'] ?? '')))) {
                    $errors[] = 'Prestmit requires the account PIN (4 to 6 digits, including leading zeros).';
                }
                if (preg_match('/[\r\n]/', (string)$input['api_key'])) {
                    $errors[] = 'Prestmit key contains invalid header characters.';
                }
            } elseif (!empty($input['prestmit_api_secret']) || !empty($input['prestmit_account_pin'])) {
                $errors[] = 'To rotate Prestmit credentials, supply the key, secret and PIN together.';
            }
        }
        if (isset($input['api_type']) && strtoupper($input['api_type']) === 'FIVESIM') {
            foreach ($this->fivesim_url_errors($input) as $e) $errors[] = $e;
        }
        if (isset($input['api_type']) && strtoupper($input['api_type']) === 'HEROSMS') {
            require_once __DIR__.'/HeroSmsAdapter.php';
            try {
                HeroSmsAdapter::normalize_base($input['api_url'] ?? '');
            } catch (Exception $e) {
                $errors[] = $e->getMessage();
            }
            if (!empty($input['api_key']) && preg_match('/[\r\n\x00]/', (string)$input['api_key'])) {
                $errors[] = 'HeroSMS API key contains invalid characters.';
            }
            if (!in_array($this->herosms_currency($input), array('USD', 'EUR', 'CNY'), true)) {
                $errors[] = 'Choose the HeroSMS account currency (USD, EUR or CNY).';
            }
        }
        if (isset($input['timeout_ms']) && ((int)$input['timeout_ms'] < 1000 || (int)$input['timeout_ms'] > 60000)) {
            $errors[] = 'Timeout must be between 1000 and 60000 ms.';
        }
        if (isset($input['rate_multiplier']) && $input['rate_multiplier'] !== '' && (float)$input['rate_multiplier'] <= 0) {
            $errors[] = 'Rate multiplier must be greater than zero.';
        }
        if (isset($input['markup']) && (float)$input['markup'] < 0) {
            $errors[] = 'Markup cannot be negative.';
        }
        return $errors;
    }

    /**
     * A 5sim URL must be on the current protocol before it is stored.
     *
     * This is the same check the adapter enforces at call time, run at save
     * time so a deprecated `handler_api.php` URL (or a docs example like
     * `/v1/user/profile`) is refused with a form error instead of surfacing
     * on the first customer purchase. The constructor's refusal message is
     * reused verbatim: it is written for operators, not for logs.
     */
    private function fivesim_url_errors(array $input) {
        if (empty($input['api_url'])) {
            return array('The 5sim API URL is required — use https://5sim.net/v1 '
                .'(the current 5sim protocol).');
        }
        // The adapter is loaded lazily by Provider_manager; reference it
        // explicitly so a plain provider save never trips over the class.
        if (!class_exists('FiveSimAdapter')) {
            require_once __DIR__.'/FiveSimAdapter.php';
        }
        try {
            FiveSimAdapter::current_protocol_base($input['api_url']);
        } catch (Exception $e) {
            return array($e->getMessage());
        }
        return array();
    }

    /**
     * Rotate a provider's credentials (API URL and key).
     *
     * The key is encrypted at rest exactly like a create. The URL is pinned
     * to the current protocol for the 5sim family before anything is written,
     * so a rotation can never quietly re-point the panel at the deprecated
     * API. Runs the same live probe as the "Test connection" button, so the
     * operator knows immediately whether the new key authenticates — but the
     * save succeeds either way, because a panel that refuses to store a key
     * it cannot verify yet (vendor outage) strands the operator mid-rotation.
     *
     * @return array{ok:bool,provider?:object,probe?:array,error?:string,errors?:array}
     */
    public function update_credentials($provider, array $input) {
        $input['name'] = $provider->name;
        $input['api_type'] = $provider->api_type;
        if (strtoupper((string)$provider->api_type) === 'HEROSMS') {
            $policy = json_decode((string)($provider->retry_policy ?? ''), true);
            $input['currency'] = $policy['herosms']['currency'] ?? ($provider->currency ?? '');
        }
        // An empty key field means "keep the stored key" (URL-only change).
        // The stored key is never echoed back, so rotation still requires
        // pasting the new one.
        $rotate_key = !empty($input['api_key']);
        if ($rotate_key) {
            $errors = $this->validate($input);
        } else {
            unset($input['api_key']);
            $errors = $this->validate($input);
            $errors = array_values(array_filter($errors, function ($e) {
                return stripos($e, 'API key') === false;
            }));
        }
        if (strtoupper($provider->api_type) === 'PRESTMIT' && !$rotate_key
            && rtrim(trim((string)($input['api_url'] ?? '')), '/') !== rtrim($provider->api_url, '/')) {
            $errors[] = 'Switching Prestmit environments requires that environment’s key, secret and PIN.';
        }
        if ($errors) return array('ok' => false, 'errors' => $errors);

        if (strtoupper((string)$provider->api_type) === 'HEROSMS') {
            return $this->update_hero_credentials($provider, $input, $rotate_key);
        }

        if (strtoupper($provider->api_type) === 'PRESTMIT'
            && rtrim(trim((string)$input['api_url']), '/') !== rtrim($provider->api_url, '/')
            && $this->ci->db->table_exists('giftcard_sales')
            && $this->ci->db->where('provider_id', $provider->id)
                ->where_in('status', array('QUOTED', 'REVIEW', 'SUBMITTING', 'PENDING'))
                ->count_all_results('giftcard_sales') > 0) {
            return array('ok' => false, 'errors' => array('This provider has open gift-card sales. Use a separate provider row for the other environment.'));
        }

        if (strtoupper($provider->api_type) === 'PRESTMIT'
            && rtrim(trim((string)$input['api_url']), '/') !== rtrim($provider->api_url, '/')
            && $this->ci->db->where('provider_id', $provider->id)->where('service_domain', 'GIFTCARD')
                ->where_in('status', array('PENDING', 'PROCESSING'))->count_all_results('service_transactions') > 0) {
            return array('ok' => false, 'errors' => array('This provider has unresolved gift-card purchases. Use a separate provider row for another environment.'));
        }

        $before = array('api_url' => $provider->api_url);

        $data = array(
            'api_url'    => rtrim(trim($input['api_url']), '/'),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        );
        if ($rotate_key) {
            $data['api_key_encrypted'] = $this->ci->encryptionservice->encrypt($this->credential_payload($input));
        }
        $this->ci->load->model('Audit_log_model');
        $this->ci->Provider_model->update_provider($provider->id, $data);
        $provider = $this->ci->Provider_model->find_by_id($provider->id);

        $this->ci->Audit_log_model->record(
            (isset($this->ci->authservice) && $this->ci->authservice) ? $this->ci->authservice->id() : null,
            'provider.credentials', 'providers', $provider->public_id,
            $before,
            array('api_url' => $provider->api_url, 'key_rotated' => $rotate_key), // the key itself is never recorded
            $this->ci->input->ip_address(), $this->ci->input->user_agent(),
            method_exists($this->ci, 'request_id') ? $this->ci->request_id() : null);

        $probe = $this->test_connection($provider);

        return array('ok' => true, 'provider' => $provider, 'probe' => $probe);
    }

    /**
     * Serialize an account change with the purchase dispatch marker. The lock
     * covers the fresh provider row, open-purchase check, live-reservation
     * check and update; the network probe happens only after commit.
     */
    private function update_hero_credentials($provider, array $input, $rotate_key) {
        if (!$this->ci->db->trans_begin()) {
            return array('ok' => false, 'errors' => array('Could not start the provider update.'));
        }
        try {
            $current = $this->ci->Provider_model->find_for_update($provider->id);
            if (!$current || strtoupper((string)$current->api_type) !== 'HEROSMS') {
                $this->ci->db->trans_rollback();
                return array('ok' => false, 'errors' => array('The provider changed; reload and try again.'));
            }
            $policy = json_decode((string)($current->retry_policy ?? ''), true);
            $policy = is_array($policy) ? $policy : array();
            $currency = $this->herosms_currency($input);
            $old_currency = strtoupper((string)($policy['herosms']['currency'] ?? ($current->currency ?? '')));
            $changing_account = $rotate_key || $currency !== $old_currency;
            if ($changing_account) {
                $unresolved = $this->ci->db->where('provider_id', $current->id)->where('service_domain', 'NUMBER')
                    ->where_in('status', array('PENDING', 'PROCESSING'))->count_all_results('service_transactions');
                // A SUCCESSFUL transaction can still hold an activation and
                // receive more codes. Check the reservation, not just the sale.
                $live = $this->ci->db->from('virtual_numbers')
                    ->join('service_transactions', 'service_transactions.id = virtual_numbers.service_transaction_id', 'inner')
                    ->where('service_transactions.provider_id', $current->id)
                    ->where('service_transactions.service_domain', 'NUMBER')
                    ->where_in('virtual_numbers.status', array('RESERVED', 'RECEIVED'))
                    ->where('virtual_numbers.provider_order_id IS NOT NULL', null, false)
                    ->count_all_results();
                if ($unresolved || $live) {
                    $this->ci->db->trans_rollback();
                    return array('ok' => false, 'errors' => array(
                        'This HeroSMS provider has unresolved purchases or live number reservations. Resolve them before changing its key or currency.'));
                }
            }
            $before = array('api_url' => $current->api_url);
            if (!isset($policy['herosms']) || !is_array($policy['herosms'])) $policy['herosms'] = array();
            $policy['herosms']['currency'] = $currency;
            $data = array('api_url' => rtrim(trim($input['api_url']), '/'), 'currency' => $currency,
                'retry_policy' => json_encode($policy), 'updated_at' => gmdate('Y-m-d H:i:s'));
            if ($rotate_key) $data['api_key_encrypted'] = $this->ci->encryptionservice->encrypt($this->credential_payload($input));
            $this->ci->load->model('Audit_log_model');
            if (!$this->ci->Provider_model->update_provider($current->id, $data)
                || !$this->ci->Audit_log_model->record(
                    (isset($this->ci->authservice) && $this->ci->authservice) ? $this->ci->authservice->id() : null,
                    'provider.credentials', 'providers', $current->public_id, $before,
                    array('api_url' => $data['api_url'], 'key_rotated' => $rotate_key),
                    $this->ci->input->ip_address(), $this->ci->input->user_agent(),
                    method_exists($this->ci, 'request_id') ? $this->ci->request_id() : null)
                || $this->ci->db->trans_status() === false || !$this->ci->db->trans_commit()) {
                $this->ci->db->trans_rollback();
                return array('ok' => false, 'errors' => array('Could not save and audit the provider update.'));
            }
        } catch (Throwable $e) {
            $this->ci->db->trans_rollback();
            log_message('error', 'Could not update HeroSMS credentials');
            return array('ok' => false, 'errors' => array('Could not save and audit the provider update.'));
        }
        $updated = $this->ci->Provider_model->find_by_id($provider->id);
        return array('ok' => true, 'provider' => $updated, 'probe' => $this->test_connection($updated));
    }
}
