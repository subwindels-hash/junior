<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * PaymentService — wallet top-ups and webhook reconciliation (Session 11).
 *
 * Responsibilities:
 *   - create a PaymentTransaction (CREATED/PENDING) with idempotency
 *   - delegate to a GatewayInterface for initiation
 *   - on confirmed payment (manual approval or webhook) credit the wallet
 *     exactly once through LedgerService, recording the wallet_transaction_id
 *
 * Reconciliation is idempotent: a given (gateway, event_id) is stored once,
 * and a transaction can only move to SUCCESS once. No controller credits a
 * wallet directly.
 */
class PaymentService {

    const IDEM_SCOPE = 'payment:deposit';
    const STATUS_CREATED = 'CREATED';
    const STATUS_PENDING = 'PENDING';
    const STATUS_SUCCESS = 'SUCCESS';
    const STATUS_FAILED  = 'FAILED';

    /** Hosted card gateways the panel can route a card payment through. */
    const CARD_GATEWAY_CODES = array('paystack', 'flutterwave', 'razorpay', 'stripe');

    /**
     * Hosted gateways a marketplace checkout may use with an empty wallet.
     *
     * Card adapters plus Fundsvera, whose secured checkout is the Nigerian
     * bank-transfer route. These are the gateways where "the operator pasted
     * credentials" is enough to take the payment, so checkout offers them even
     * when their Add-funds tile is off.
     */
    const CHECKOUT_HOSTED_CODES = array('paystack', 'flutterwave', 'razorpay', 'stripe', 'fundsvera');

    /**
     * Deposit methods whose charge follows the panel default currency.
     *
     * These are the two bank-transfer choices shown on Add Funds. A caller may
     * not force either one back to the accounting/base currency by posting a
     * different `currency`: the amount field is labelled in the default
     * currency, so accepting that override would make the instructions and
     * the transaction disagree about what the customer owes.
     *
     * Manual / Bank Transfer collects the default currency itself. Fundsvera
     * is an NGN-only bank rail, so on a panel whose default is some other
     * currency the typed default-currency amount is CONVERTED into naira at
     * today's rate (see charge_currency_for() / deposit()) rather than the
     * whole method being refused.
     */
    const DEFAULT_CURRENCY_METHODS = array('manual', 'fundsvera');

    /** The only currency Fundsvera's bank rail can collect. */
    const FUNDSVERA_RAIL_CURRENCY = 'NGN';

    private $ci;

    public function __construct() {
        $this->ci =& get_instance();
        $this->ci->load->model(array(
            'Payment_transaction_model','Payment_webhook_model','Payment_event_model',
            'Wallet_model','Setting_model',
        ));
        $this->ci->load->library(array('LedgerService','EncryptionService'));
        // Gateway classes are plain (unnamespaced) library files: CI3 does not
        // autoload them and composer's PSR-4 prefix does not cover them, so
        // they must be required explicitly — `new ManualGateway` in deposit()/
        // record_webhook() fataled ("Class not found") on every live deposit.
        if (!interface_exists('GatewayInterface', false)) {
            require_once APPPATH.'libraries/GatewayInterface.php';
        }
        // Every hosted adapter extends HostedGateway, so the base class has to
        // be present before any of them is required.
        if (!class_exists('HostedGateway', false)) {
            require_once APPPATH.'libraries/HostedGateway.php';
        }
        if (!class_exists('ManualGateway', false)) {
            require_once APPPATH.'libraries/ManualGateway.php';
        }
        if (!class_exists('BlockonomicsGateway', false)) {
            require_once APPPATH.'libraries/BlockonomicsGateway.php';
        }
        if (!class_exists('FundsveraGateway', false)) {
            require_once APPPATH.'libraries/FundsveraGateway.php';
        }
        foreach (array('StripeGateway','PaypalGateway','FlutterwaveGateway','RazorpayGateway','PaystackGateway','CoinpaymentsGateway') as $gw) {
            if (!class_exists($gw, false) && is_file(APPPATH.'libraries/'.$gw.'.php')) {
                require_once APPPATH.'libraries/'.$gw.'.php';
            }
        }
    }

    /**
     * Initialise a deposit.
     *
     * ## Which currency the customer is charged in
     *
     * The amount the customer typed is in the PAY currency — the panel's
     * default display currency, the one every price on the site is quoted in
     * (`marvy_pay_currency()`). That is what the gateway is handed, so a
     * Nigerian customer reading ₦ prices is charged ₦ rather than being
     * bounced to a dollar checkout because the books happen to be kept in USD.
     *
     * The wallet is still credited in the BASE currency. The conversion
     * happens once, here, at a rate PINNED on the deposit row (`fx_rate`), and
     * `confirm()` credits `credited_base_amount` — never a figure re-derived
     * from the rate of the day. The customer pays at the rate they were shown
     * on Add Funds, whatever the market does between "Continue" and the
     * webhook.
     *
     * Deposit bounds (`payment_methods.min_amount` / `max_amount`) are stored
     * in the base currency like every other money column, so they are
     * compared against the base-currency leg, not the typed amount.
     *
     * @param object $user
     * @param array $input  payment_method (code), amount, currency, idempotency_key?
     * @return array{ok:bool, transaction?:object, redirect_url?:string, checkout?:array, error?:string, code?:string}
     */
    public function deposit($user, array $input) {
        $method = $this->resolve_method($input['payment_method'] ?? null);
        if (!$method) return array('ok'=>false,'error'=>'Unknown payment method','code'=>'NO_METHOD');
        // A marketplace checkout may pay with a hosted gateway whose tile the
        // operator never switched on in Admin -> Payments -> Deposit methods.
        // Working credentials are the thing that decides whether a payment can
        // be taken; leaving a customer who holds an empty wallet with no way to
        // pay is worse than honouring the credentials the operator supplied.
        // Add funds keeps the strict is_active rule — it only offers tiles that
        // are switched on.
        $allow_inactive = !empty($input['allow_inactive_gateway'])
            && in_array(strtolower((string)$method->code), self::CHECKOUT_HOSTED_CODES, true);
        if (!(int)$method->is_active && !$allow_inactive) {
            return array('ok'=>false,'error'=>'That payment method is unavailable','code'=>'METHOD_INACTIVE');
        }

        // Existing installations may still be on the pre-042 schema. Do not
        // take payments offline while an administrator schedules the SQL
        // upgrade: charge the default payment currency exactly the same way,
        // but mirror the settlement leg into metadata when the additive
        // base_* columns are not available yet. The helper is still used to
        // avoid INSERTs into columns that do not exist.
        $deposit_currency_schema_ready = $this->deposit_currency_schema_ready();

        $amount = $this->normalise_amount($input['amount'] ?? null);
        if ($amount === null) return array('ok'=>false,'error'=>'Invalid amount','code'=>'BAD_AMOUNT');

        // Manual / Bank Transfer and Fundsvera are bound to the panel default
        // here, inside the money service — not merely in the controller. That
        // makes the rule hold for dashboard forms, JSON API calls, retries and
        // any future caller, even if one posts the base currency explicitly.
        $currency = $this->charge_currency_for($method, $input['currency'] ?? null);
        if (!preg_match('/^[A-Z]{3}$/', $currency)) return array('ok'=>false,'error'=>'Bad currency','code'=>'BAD_CURRENCY');

        // What this method's rail actually collects for that charge currency.
        // Fundsvera is an NGN-only bank rail: when the panel default is some
        // other currency, the typed default-currency amount is converted into
        // naira at today's rate instead of refusing the deposit outright —
        // the default currency stays what the customer sees and types, and
        // the rail is handed the one currency it can move. The stored payment
        // remains in the default currency; the NGN provider leg is recorded in
        // metadata, so it also works while an existing database is waiting for
        // the additive migration-042 columns.
        $collection = null;
        $rail = $this->rail_charge($method, $amount, $currency);
        if (empty($rail['ok'])) return $rail;
        if (!empty($rail['converted'])) {
            // Keep amount/currency on the transaction in the panel's
            // DEFAULT payment currency. The provider's NGN leg is a
            // separate collection instruction, not a replacement for what
            // the customer entered. This is what lets a USD-default panel
            // use Fundsvera without treating the accounting/base currency
            // as the payment currency. On pre-042 databases the same
            // instruction is still persisted in metadata, because metadata
            // existed before the additive settlement columns did.
            $collection = array(
                'amount'   => $rail['amount'],
                'currency' => $rail['currency'],
                'rate'     => $rail['rail_rate'],
            );
        }
        if (!$this->method_supports_currency($method, $currency)) {
            return $this->unsupported_currency($method, $currency);
        }

        // Quote the amount the customer entered in the DEFAULT currency. The
        // Fundsvera collection conversion above must not rewrite this leg.
        $quote = $this->quote($amount, $currency);
        if (empty($quote['ok'])) return $quote;

        // Limits are base-currency amounts (BaseCurrencyService converts them
        // with every other money column), so they are checked on the base leg.
        if ($method->min_amount !== null && bccomp($quote['base_amount'], (string)$method->min_amount, 8) < 0)
            return array('ok'=>false,'code'=>'AMOUNT_TOO_LOW',
                'error'=>'Minimum is '.marvy_money($this->in_pay_currency($method->min_amount, $quote['fx_rate']), $currency));
        if ($method->max_amount !== null && bccomp($quote['base_amount'], (string)$method->max_amount, 8) > 0)
            return array('ok'=>false,'code'=>'AMOUNT_TOO_HIGH',
                'error'=>'Maximum is '.marvy_money($this->in_pay_currency($method->max_amount, $quote['fx_rate']), $currency));

        $idem = $this->normalise_idem($input['idempotency_key'] ?? null, $user);
        if ($idem) {
            $existing = $this->ci->Payment_transaction_model->find_by_idempotency_key($idem);
            if ($existing) return array('ok'=>true,'transaction'=>$existing,'duplicate'=>true);
        }

        // Fees and bonuses are percentages plus a base-currency fixed part, so
        // they are computed on the base leg and then expressed in the charge
        // currency — otherwise a ₦100 fixed fee would become a $100 one.
        $fee_base   = $this->calculate_fee($method, $quote['base_amount']);
        $bonus_base = $this->calculate_bonus($method, $quote['base_amount']);
        $credited_base = bcadd(bcsub($quote['base_amount'], $fee_base, 8), $bonus_base, 8);

        $fee      = $this->in_pay_currency($fee_base, $quote['fx_rate']);
        $bonus    = $this->in_pay_currency($bonus_base, $quote['fx_rate']);
        $credited = $this->in_pay_currency($credited_base, $quote['fx_rate']);

        $public_id = marvy_public_id();
        $tx = $this->persist_transaction(array(
            'base_currency'        => $quote['base_currency'],
            'base_amount'          => $quote['base_amount'],
            'credited_base_amount' => $credited_base,
            'fx_rate'              => $quote['fx_rate'],
            'public_id'          => $public_id,
            // Fundsvera requires a >= 20-character reference that is unique per
            // business; every provider gets the same stable value so support
            // can search one column regardless of gateway.
            'internal_reference' => 'MVS-'.strtoupper($public_id),
            'provider'           => $method->code,
            'payment_method'     => $method->type ? strtolower((string)$method->type) : null,
            'initiated_at'       => gmdate('Y-m-d H:i:s'),
            'user_id'            => $user->id,
            'payment_method_id'  => $method->id,
            'amount'             => $amount,
            'fee'                => $fee,
            'bonus'              => $bonus,
            'credited_amount'    => $credited,
            'currency'           => $currency,
            'status'             => self::STATUS_CREATED,
            'idempotency_key'    => $idem,
            'metadata'           => $this->initial_metadata($input, $collection,
                $deposit_currency_schema_ready ? null : array(
                    'base_currency'        => $quote['base_currency'],
                    'base_amount'          => $quote['base_amount'],
                    'credited_base_amount' => $credited_base,
                    'fx_rate'              => $quote['fx_rate'],
                )
            ),
            'created_at'         => gmdate('Y-m-d H:i:s'),
        ));

        $this->transition($tx->id, null, self::STATUS_CREATED, 'SYSTEM', 'Initialised');

        $gateway = $this->gateway_for($method);

        // Keep the stored payment in the panel default currency. Fundsvera
        // itself receives a copy carrying the converted NGN collection leg;
        // its id and references still point at the real transaction.
        $gateway_tx = $tx;
        if ($collection !== null) {
            $gateway_tx = clone $tx;
            $gateway_tx->amount   = $collection['amount'];
            $gateway_tx->currency = $collection['currency'];
        }
        $init = $gateway->initiate($gateway_tx, $user);
        if (empty($init['ok'])) {
            $this->mark_failed($tx->id, $init['error'] ?? 'Gateway error');
            return array(
                'ok'    => false,
                'error' => $init['error'] ?? 'Could not initiate payment',
                // Keep a specific adapter refusal (notably
                // CURRENCY_UNSUPPORTED) instead of flattening every failure
                // into GATEWAY_ERROR. The form can then explain the actual
                // configuration problem to the customer/operator.
                'code'  => $init['code'] ?? 'GATEWAY_ERROR',
            );
        }
        // Fundsvera's own checkout URL is a bank-transfer instructions page.
        // Always land the customer on our deposit page instead: it offers a
        // hosted card gateway when one is configured, shows the account
        // details we parsed, and keeps the Fundsvera checkout link as the
        // "open secure checkout" option. Jumping straight to the Fundsvera
        // link is how a customer who asked for card payment ends up staring at
        // a transfer page with no card option.
        if (strtolower((string)$method->code) === 'fundsvera') {
            $init['redirect_url'] = null;
        }
        $status = $init['status'] ?? self::STATUS_PENDING;
        // Hosted gateways echo the reference we gave them on their callback,
        // so store it now: without it the webhook has nothing to match on and
        // a paid deposit sits unreconciled.
        $post_init = array();
        if (!empty($init['provider_tx_id'])) {
            $post_init['provider_tx_id'] = substr((string)$init['provider_tx_id'], 0, 128);
        }
        // Keep the provider's own checkout payload (link, crypto address, coin
        // amount, expiry). A customer who closes the tab mid-payment can then
        // resume from Deposits instead of starting a second deposit — and
        // support can see exactly what the customer was shown.
        if (!empty($init['checkout']) || !empty($init['redirect_url'])) {
            $meta = json_decode((string)$tx->metadata, true);
            $meta = is_array($meta) ? $meta : array();
            $meta['checkout'] = array_merge(
                is_array($init['checkout'] ?? null) ? $init['checkout'] : array(),
                array('redirect_url' => $init['redirect_url'] ?? null)
            );
            $post_init['metadata'] = json_encode($meta, JSON_UNESCAPED_SLASHES);
        }
        if ($post_init) {
            $this->ci->Payment_transaction_model->update_status($tx->id, $post_init);
        }
        $this->transition($tx->id, self::STATUS_CREATED, $status, 'GATEWAY', 'Initiated');
        $tx = $this->ci->Payment_transaction_model->find_by_id($tx->id);

        return array(
            'ok' => true,
            'transaction' => $tx,
            'redirect_url' => $init['redirect_url'] ?? null,
            'checkout' => $init['checkout'] ?? null,
        );
    }

    /* ------------------------------------------------------------------ */
    /* The charge / settlement currency split                              */
    /* ------------------------------------------------------------------ */

    /**
     * The currency a deposit is charged in — the default display currency.
     *
     * Falls back to the base currency whenever the display currency cannot be
     * resolved: a deposit must always be quotable in *something*, and the
     * accounting currency is the one figure that always exists.
     */
    public function pay_currency() {
        try {
            if (function_exists('marvy_pay_currency')) {
                $code = strtoupper((string)marvy_pay_currency());
                if (preg_match('/^[A-Z]{3}$/', $code)) return $code;
            }
        } catch (Throwable $e) {
            log_message('error', 'pay currency unavailable: '.$e->getMessage());
        }
        return marvy_base_currency();
    }

    /**
     * Resolve the charge currency for one payment method.
     *
     * Manual / Bank Transfer and Fundsvera always use the default currency,
     * regardless of a caller-supplied value. Other adapters retain the
     * existing extension point: an internal caller may request a particular
     * supported currency, while an omitted value still defaults to the panel
     * default.
     *
     * @param object|string $method payment-method row or code
     * @param string|null $requested caller-supplied charge currency
     */
    public function charge_currency_for($method, $requested = null) {
        $code = strtolower(trim((string)(is_object($method) ? ($method->code ?? '') : $method)));
        if (in_array($code, self::DEFAULT_CURRENCY_METHODS, true)) {
            return $this->pay_currency();
        }

        $currency = strtoupper(trim((string)($requested ?: $this->pay_currency())));
        return $currency;
    }

    /**
     * The single currency a method's bank rail can move, or NULL when the
     * rail simply collects whatever it is handed.
     *
     * Fundsvera's API has no currency field: every figure it receives is
     * naira. That constraint belongs to the RAIL, not to the panel's default
     * currency — a USD-default panel still uses Fundsvera by converting the
     * typed USD amount into NGN at today's rate (see rail_charge()).
     */
    public function rail_currency_for($method) {
        $code = strtolower(trim((string)(is_object($method) ? ($method->code ?? '') : $method)));
        return $code === 'fundsvera' ? self::FUNDSVERA_RAIL_CURRENCY : null;
    }

    /**
     * The currency a method's provider is actually handed for a deposit
     * charged in `$charge_currency` — the rail currency when a conversion
     * rate exists, otherwise the charge currency unchanged.
     */
    public function collect_currency_for($method, $charge_currency = null) {
        $charge = strtoupper(trim((string)($charge_currency ?: $this->charge_currency_for($method))));
        $rail = $this->rail_currency_for($method);
        if ($rail !== null && $charge !== $rail && $this->rail_rate($charge, $rail) !== null) {
            return $rail;
        }
        return $charge;
    }

    /**
     * Express a typed charge in the currency the method's rail can collect.
     *
     * The customer types an amount in the panel default currency; an NGN-only
     * rail (Fundsvera) is handed the naira equivalent at today's rate instead
     * of being refused because the default is not NGN. The typed figure is
     * returned alongside so the deposit can record what the customer asked
     * for; a missing conversion rate is refused loudly — a USD amount must
     * never be sent to a bank rail that will read it as the same number of
     * naira.
     *
     * @param object|string $method payment-method row or code
     * @param string $amount   normalised typed amount
     * @param string $currency the charge currency the amount was typed in
     * @return array{ok:bool, amount?:string, currency?:string, converted?:bool,
     *               typed_amount?:string, typed_currency?:string, rail_rate?:string,
     *               error?:string, code?:string}
     */
    public function rail_charge($method, $amount, $currency) {
        $currency = strtoupper(trim((string)$currency));
        $rail = $this->rail_currency_for($method);
        if ($rail === null || $currency === $rail) {
            return array('ok'=>true, 'amount'=>(string)$amount, 'currency'=>$currency, 'converted'=>false);
        }

        $rate = $this->rail_rate($currency, $rail);
        if ($rate === null) {
            return array('ok'=>false, 'code'=>'NO_RATE',
                'error'=>'This payment method collects '.$rail.', and no usable exchange rate is '
                    .'configured to convert '.$currency.' into '.$rail.'. Make sure both currencies '
                    .'are active with exchange rates under Admin → Currencies, or use another '
                    .'payment method.');
        }

        $converted = bcmul((string)$amount, $rate, 8);
        // Banks move two-decimal amounts and the provider validates a plain
        // number; quoting ₦12,345.6789 invites a reconciliation mismatch.
        $converted = number_format(round((float)$converted, 2), 8, '.', '');
        if (bccomp($converted, '0', 8) <= 0) {
            return array('ok'=>false, 'error'=>'Invalid amount', 'code'=>'BAD_AMOUNT');
        }

        return array(
            'ok'             => true,
            'amount'         => $converted,
            'currency'       => $rail,
            'converted'      => true,
            'typed_amount'   => (string)$amount,
            'typed_currency' => $currency,
            // Units of the rail currency per 1 unit of the typed currency.
            'rail_rate'      => $rate,
        );
    }

    /**
     * Units of `$to` per 1 unit of `$from`, composed through the base
     * currency, or NULL when either leg has no usable rate.
     */
    private function rail_rate($from, $to) {
        $from = strtoupper(trim((string)$from));
        $to   = strtoupper(trim((string)$to));
        if ($from === $to) return '1.00000000';
        $base = strtoupper((string)marvy_base_currency());
        $from_rate = $from === $base ? '1.00000000' : $this->fx_rate($from);
        $to_rate   = $to   === $base ? '1.00000000' : $this->fx_rate($to);
        if ($from_rate === null || $to_rate === null) return null;
        if (bccomp($from_rate, '0', 8) <= 0) return null;
        return bcdiv($to_rate, $from_rate, 8);
    }

    /** Whether this adapter can actually collect the selected charge currency. */
    public function method_supports_currency($method, $currency = null) {
        if (!$method) return false;
        $currency = strtoupper(trim((string)($currency ?: $this->charge_currency_for($method))));
        if (!preg_match('/^[A-Z]{3}$/', $currency)) return false;

        // An NGN-only rail still serves a panel whose default currency is
        // something else, provided the typed amount can be CONVERTED into the
        // rail currency at a real rate. Ask the adapter about the currency it
        // will actually be handed, not the one the customer types in. The
        // converted collection leg is stored in metadata even on pre-042
        // databases, so the check is no longer tied to the additive columns.
        $rail = $this->rail_currency_for($method);
        if ($rail !== null && $currency !== $rail
                && $this->rail_rate($currency, $rail) !== null) {
            $currency = $rail;
        }

        $gateway = $this->gateway_for_code(
            is_object($method) ? ($method->code ?? '') : $method,
            is_object($method) ? $method : null
        );
        if (!method_exists($gateway, 'supports_currency')) return true;

        try {
            return (bool)$gateway->supports_currency($currency);
        } catch (Throwable $e) {
            log_message('error', 'could not check payment currency support: '.$e->getMessage());
            return false;
        }
    }

    /**
     * The metadata JSON a deposit row is created with.
     *
     * Records the customer's note and, when the rail collects a different
     * currency (an NGN bank rail on a USD-default panel), the provider-facing
     * amount, currency and conversion rate. The transaction itself remains the
     * authoritative figure the customer entered in the default currency.
     */
    private function initial_metadata(array $input, $collection = null, $settlement = null) {
        $meta = array();
        if (!empty($input['note'])) $meta['note'] = $input['note'];
        if (is_array($collection) && $collection) $meta['collection'] = $collection;
        // Existing cPanel databases may not yet have migration 042's additive
        // settlement columns. Metadata did exist there, so keep the base leg
        // here too; confirm(), the API, and decorated model rows can still
        // credit and display the correct accounting amount instead of falling
        // back to the pre-042 base-currency charge.
        if (is_array($settlement) && $settlement) $meta['settlement'] = $settlement;
        return $meta ? json_encode($meta, JSON_UNESCAPED_SLASHES) : null;
    }

    /** A customer-facing refusal for a default currency the provider cannot collect. */
    private function unsupported_currency($method, $currency) {
        $code = strtolower((string)(is_object($method) ? ($method->code ?? '') : $method));
        if ($code === 'fundsvera') {
            // Reached only when the typed default-currency amount cannot be
            // converted into naira: the deposit path converts automatically
            // whenever an active NGN rate exists (see rail_charge()).
            return array(
                'ok'    => false,
                'code'  => 'CURRENCY_UNSUPPORTED',
                'error' => 'Fundsvera uses NGN bank transfers, but the default payment currency '
                    .$currency.' cannot be converted to NGN because no usable NGN exchange rate is '
                    .'configured. Add/activate NGN with an exchange rate under Admin → Currencies, '
                    .'or make NGN the default payment currency.',
            );
        }

        $name = is_object($method) && !empty($method->name) ? (string)$method->name : ucfirst($code);
        return array(
            'ok'    => false,
            'code'  => 'CURRENCY_UNSUPPORTED',
            'error' => $name.' cannot collect '.$currency.'. Choose another payment method.',
        );
    }

    /**
     * Price a deposit: what the customer pays, what the wallet gets, and the
     * rate that ties the two together.
     *
     * The rate is read once and returned so the caller can pin it on the row.
     * A charge currency with no usable rate is refused outright rather than
     * quietly treated as 1:1 — quoting "₦1,328" and crediting a ₦1,328 wallet
     * balance when the books are in dollars would hand the customer ~1,300x
     * the money they paid for.
     *
     * @return array{ok:bool, base_currency?:string, base_amount?:string,
     *               fx_rate?:string, error?:string, code?:string}
     */
    public function quote($pay_amount, $pay_currency = null) {
        $base = marvy_base_currency();
        $pay  = strtoupper((string)($pay_currency ?: $this->pay_currency()));

        if ($pay === $base) {
            return array('ok'=>true, 'base_currency'=>$base,
                'base_amount'=>number_format((float)$pay_amount, 8, '.', ''),
                'fx_rate'=>'1.00000000');
        }

        $rate = $this->fx_rate($pay);
        if ($rate === null) {
            return array('ok'=>false, 'code'=>'NO_RATE',
                'error'=>'No usable '.$pay.' exchange rate is configured, so this deposit cannot be '
                    .'priced right now. Please contact support.');
        }

        return array(
            'ok'            => true,
            'base_currency' => $base,
            // pay ÷ rate: the rate is units of the charge currency per 1 base.
            'base_amount'   => bcdiv((string)$pay_amount, $rate, 8),
            'fx_rate'       => $rate,
        );
    }

    /** A base-currency amount expressed in the charge currency at a pinned rate. */
    private function in_pay_currency($base_amount, $fx_rate) {
        return bcmul((string)$base_amount, (string)$fx_rate, 8);
    }

    /**
     * Units of `$code` per 1 unit of the base currency, or NULL when no
     * usable, active rate exists. Never invents one.
     */
    private function fx_rate($code) {
        try {
            $this->ci->load->model('Currency_model');
            $row = $this->ci->Currency_model->find($code);
            if ($row && (int)$row->is_active === 1 && is_numeric($row->exchange_rate)
                    && bccomp((string)$row->exchange_rate, '0', 8) > 0) {
                return (string)$row->exchange_rate;
            }
        } catch (Throwable $e) {
            log_message('error', 'fx rate lookup failed for '.$code.': '.$e->getMessage());
        }
        return null;
    }

    /**
     * Settlement leg stored in metadata for databases that predate migration 042.
     *
     * The live cPanel upgrade path can upload PHP files before importing the
     * additive SQL. Those old rows cannot hold base_currency/base_amount columns,
     * but they can still carry this JSON block. Reading it here keeps Manual /
     * Bank Transfer and Fundsvera on the DEFAULT payment currency without
     * crediting that charge amount as though it were already base money.
     *
     * @return array{base_currency:string,base_amount:string,credited_base_amount:string,fx_rate:string}|null
     */
    private function settlement_from_metadata($tx) {
        $meta = json_decode((string)($tx->metadata ?? ''), true);
        if (!is_array($meta) || !isset($meta['settlement']) || !is_array($meta['settlement'])) {
            return null;
        }
        $s = $meta['settlement'];
        $currency = strtoupper(trim((string)($s['base_currency'] ?? '')));
        $base_amount = (string)($s['base_amount'] ?? '');
        $credited = (string)($s['credited_base_amount'] ?? ($s['base_amount'] ?? ''));
        $rate = (string)($s['fx_rate'] ?? '');
        if (!preg_match('/^[A-Z]{3}$/', $currency)) return null;
        if (!is_numeric($base_amount) || !is_numeric($credited) || !is_numeric($rate)) return null;
        if (bccomp($rate, '0', 8) <= 0) return null;
        return array(
            'base_currency'        => $currency,
            'base_amount'          => $base_amount,
            'credited_base_amount' => $credited,
            'fx_rate'              => $rate,
        );
    }

    /**
     * What a deposit credits the wallet with, in the BASE currency.
     *
     * Prefers the figure pinned when the deposit was opened. On a legacy
     * database uploaded before migration 042, new default-currency deposits
     * pin that same settlement leg in metadata; genuinely old rows have no such
     * JSON block and were charged in the base currency by construction, so the
     * old charge columns remain the safe final fallback.
     */
    private function settlement_amount($tx) {
        $settlement = $this->settlement_from_metadata($tx);
        if ($settlement !== null) return $settlement['credited_base_amount'];
        if (isset($tx->credited_base_amount) && $tx->credited_base_amount !== null
                && $tx->credited_base_amount !== '') {
            return (string)$tx->credited_base_amount;
        }
        if (isset($tx->base_amount) && $tx->base_amount !== null && $tx->base_amount !== '') {
            return (string)$tx->base_amount;
        }
        return $tx->credited_amount !== null ? (string)$tx->credited_amount : (string)$tx->amount;
    }

    /**
     * Confirm a transaction and credit the wallet once.
     *
     * The wallet is credited in the BASE currency using the amount pinned at
     * initiation — not the charge amount, and not a figure re-derived from
     * today's rate. A customer who was quoted "$1 = ₦1,328" and paid ₦1,328
     * gets $1, even if the rate moved to 1,400 while the webhook was in
     * flight. LedgerService then does its own conversion if the wallet itself
     * holds a foreign currency; that boundary is unchanged.
     *
     * @param object $tx        the payment transaction
     * @param string $source    SYSTEM|ADMIN|WEBHOOK
     * @param string|null $provider_tx_id
     */
    public function confirm($tx, $source = 'SYSTEM', $provider_tx_id = null) {
        if (!$tx || $tx->status === self::STATUS_SUCCESS) return array('ok'=>true,'duplicate'=>true,'transaction'=>$tx);
        if (!in_array($tx->status, array(self::STATUS_CREATED, self::STATUS_PENDING), true)) {
            return array('ok'=>false,'error'=>'Transaction cannot be confirmed in '.$tx->status,'code'=>'BAD_STATE');
        }
        $wallet = $this->ci->Wallet_model->for_user($tx->user_id);
        // Base currency: LedgerService::credit() speaks base, always.
        $credited = $this->settlement_amount($tx);
        $idem = 'payment:credit:'.($tx->idempotency_key ?: $tx->public_id);

        $this->ci->db->trans_start();
        $credit = $this->ci->ledgerservice->credit(
            $wallet->id, $credited, 'DEPOSIT', 'PaymentTransaction', $tx->public_id, $idem,
            array('fee'=>(string)$tx->fee, 'bonus'=>(string)$tx->bonus, 'tx_id'=>$tx->public_id)
        );
        if (empty($credit['ok'])) {
            $this->ci->db->trans_complete();
            return array('ok'=>false,'error'=>$credit['error'] ?? 'Could not credit wallet','code'=>'CREDIT_FAILED');
        }
        // Find the wallet transaction we just created.
        $wt = $this->ci->db->where('idempotency_key', $idem)->get('wallet_transactions')->row();
        $update = array(
            'status' => self::STATUS_SUCCESS,
            'wallet_transaction_id' => $wt ? $wt->id : null,
            'verified_at' => gmdate('Y-m-d H:i:s'),
            'paid_at' => gmdate('Y-m-d H:i:s'),
        );
        if ($provider_tx_id) $update['provider_tx_id'] = substr((string)$provider_tx_id, 0, 128);
        $this->ci->Payment_transaction_model->update_status($tx->id, $update);
        $this->transition($tx->id, $tx->status, self::STATUS_SUCCESS, $source, 'Confirmed');
        $this->ci->db->trans_complete();

        // The customer asked for this money to arrive; tell them it has.
        // Outside the transaction and never fatal — the credit is already
        // committed and a mail problem must not undo it.
        try {
            $this->ci->load->library('NotificationService');
            // load->library() succeeding does not guarantee the property is
            // there (a test double, or a loader that resolved it under another
            // name); reading it blind raises a warning try/catch cannot see.
            if (isset($this->ci->notificationservice)) {
                $wallet_now = $this->ci->Wallet_model->for_user($tx->user_id);
                // $credited is a BASE-currency figure; label it as such rather
                // than with the charge currency, or a ₦1,328 payment would be
                // announced as "₦1.00 added to your wallet".
                $settlement = $this->settlement_from_metadata($tx);
                $credited_code = (string)(($settlement['base_currency'] ?? '')
                    ?: (($tx->base_currency ?? '') ?: marvy_base_currency()));
                // What they actually paid, when that is a different currency.
                $paid = marvy_money($tx->amount, $tx->currency);
                $line = marvy_money($credited, $credited_code).' has been added to your wallet';
                if (strtoupper((string)$tx->currency) !== strtoupper($credited_code)) {
                    $line .= ' ('.$paid.' paid)';
                }
                $this->ci->notificationservice->notify(
                    $tx->user_id, 'payment.credited',
                    $line.'.',
                    array('reference' => $tx->public_id, 'url' => 'dashboard/wallet/deposits/'.$tx->public_id),
                    array(
                        'amount'  => marvy_money($credited, $credited_code),
                        // The wallet may hold a different currency than the
                        // deposit; show the balance in what it actually holds.
                        'balance' => marvy_money($wallet_now->balance ?? '0',
                            $wallet_now->currency ?? $credited_code),
                    )
                );
            }
        } catch (Throwable $e) {
            log_message('error', 'deposit notification failed for '.$tx->public_id.': '.$e->getMessage());
        }

        // A confirmed deposit may be the event that qualifies a referral.
        // Outside the transaction and never fatal: the deposit has already
        // succeeded, and a referral bookkeeping problem must not roll it back.
        $this->referral_event($tx->user_id, 'FIRST_DEPOSIT');

        return array('ok'=>true,'transaction'=>$this->ci->Payment_transaction_model->find_by_id($tx->id));
    }

    /**
     * Notify the referral system, without ever affecting the caller.
     *
     * Its own method so an early return here cannot skip the calling method's
     * return value. load->library() succeeding does not guarantee the property
     * exists — under a test double, or a loader that resolved it under another
     * name, reading it blind raises a warning a try/catch cannot see.
     */
    private function referral_event($user_id, $event) {
        try {
            $this->ci->load->library('ReferralService');
            if (!isset($this->ci->referralservice)) return;
            $this->ci->referralservice->record_event($user_id, $event);
        } catch (Throwable $e) {
            log_message('error', 'referral '.$event.' hook failed: '.$e->getMessage());
        }
    }

    /**
     * Settle a deposit the moment the customer comes back from the provider.
     *
     * Hosted gateways land the customer on their deposit page after paying
     * (HostedGateway::return_url). Until now that page only re-read the row:
     * the wallet moved when the webhook arrived, or when reconciliation asked
     * the provider twenty minutes later, or when an admin clicked approve —
     * never at the moment the paying customer was actually looking at it.
     *
     * What happens here depends on how the gateway finishes a charge:
     *
     *   - A CAPTURE-step gateway (PayPal) has not taken the money at all when
     *     the customer returns: approval is only their signature. The return
     *     is the one moment the approved order can be captured, so we capture
     *     it and credit through confirm() — the webhook cannot do this for us
     *     because a webhook that arrives before capture would credit money
     *     PayPal never took (the approval event deliberately parses as
     *     PENDING for exactly that reason).
     *
     *   - A gateway that finishes the charge itself (Paystack, Stripe, …) is
     *     asked once, server-side, whether the payment completed. The webhook
     *     remains the primary truth; this single question closes the gap when
     *     it is late or was never configured. Nothing the customer's browser
     *     sent is trusted — only the provider's own answer.
     *
     *   - A gateway with no status call (manual bank transfer, crypto
     *     callbacks) is a quiet no-op: there is nothing to ask, and pretending
     *     otherwise would move money on a guess.
     *
     * Confirmation goes through confirm() in every case, which is idempotent
     * on the ledger — a webhook landing mid-settle cannot double-credit.
     *
     * @param object $tx     the payment transaction being viewed
     * @param string $source audit source recorded on the transition
     * @return array{ok:bool, transaction?:object, noop?:bool, captured?:bool,
     *               verified?:bool, error?:string, code?:string}
     */
    public function settle_hosted_return($tx, $source = 'RETURN') {
        if (!$tx) return array('ok'=>false,'error'=>'No deposit to settle','code'=>'NO_TRANSACTION');
        if ($tx->status === self::STATUS_SUCCESS) {
            return array('ok'=>true,'noop'=>true,'duplicate'=>true,'transaction'=>$tx);
        }
        if (!in_array($tx->status, array(self::STATUS_CREATED, self::STATUS_PENDING), true)) {
            return array('ok'=>false,'error'=>'This deposit cannot be settled in '.$tx->status,
                'code'=>'BAD_STATE');
        }

        $verifier = $this->return_verifier($tx);
        $gateway  = $verifier['gateway'];
        if (!$gateway) return array('ok'=>true,'noop'=>true,'transaction'=>$tx);
        if (method_exists($gateway, 'is_configured') && !$gateway->is_configured()) {
            return array('ok'=>true,'noop'=>true,'transaction'=>$tx);
        }
        $reference = $verifier['reference'];

        // 1) Capture-step gateway: the money only moves when we capture the
        //    approved order, and the customer's return is that moment.
        if (method_exists($gateway, 'capture')) {
            $capture = $gateway->capture($reference);
            if (!empty($capture['ok'])) {
                $coverage = $this->provider_payment_covers_deposit($tx, $capture);
                if (empty($coverage['ok'])) {
                    $this->record_shortfall($tx, $capture, $coverage);
                    return array('ok'=>false,'code'=>$coverage['code'],
                        'error'=>$coverage['message'].' Support will reconcile it.');
                }
                $res = $this->confirm($tx, $source, $capture['provider_tx_id'] ?? null);
                if (!empty($res['ok'])) return array_merge($res, array('captured'=>true));
                return $res;
            }
            // The capture can fail because the webhook won the race and
            // PayPal already captured the order — fall through and ask the
            // order's status before giving up. Anything else stays pending for
            // the reconciliation sweep, which retries through verify().
            log_message('error', 'settle_hosted_return: capture failed for '
                .$tx->public_id.': '.($capture['error'] ?? 'unknown error'));
        }

        // 2) Self-settling gateway: one server-side question, and the answer
        //    is the only thing that can credit anyone.
        if (method_exists($gateway, 'verify')) {
            $verdict = $gateway->verify($reference);
            if (!empty($verdict['ok']) && strtoupper((string)($verdict['status'] ?? '')) === 'SUCCESS') {
                $coverage = $this->provider_payment_covers_deposit($tx, $verdict);
                if (empty($coverage['ok'])) {
                    $this->record_shortfall($tx, $verdict, $coverage);
                    return array('ok'=>false,'code'=>$coverage['code'],
                        'error'=>$coverage['message'].' Support will reconcile it.');
                }
                $res = $this->confirm($tx, $source, $verdict['provider_tx_id'] ?? null);
                if (!empty($res['ok'])) return array_merge($res, array('verified'=>true));
                return $res;
            }
            // No answer, or not finished: quiet. The webhook may still land,
            // and reconciliation re-asks on its next sweep.
            return array('ok'=>true,'noop'=>true,'transaction'=>$tx);
        }

        // 3) Nothing to ask — a quiet no-op.
        return array('ok'=>true,'noop'=>true,'transaction'=>$tx);
    }

    /**
     * The adapter (and the reference it should be asked) for a deposit being
     * viewed on return.
     *
     * Resolution mirrors CronWorkers::verify_with_gateway() on purpose: a
     * Fundsvera deposit paid by hosted card must be asked at the CARD gateway
     * (Fundsvera never saw that charge), and PayPal is only addressable by its
     * own order id. The two copies are kept separate because each is pinned by
     * its own test suite (CronWorkersTest drives the worker against a service
     * double; PaymentsTest drives the service against a CI double) — change
     * one, change the other.
     *
     * @return array{gateway:?object, reference:?string}
     */
    private function return_verifier($tx) {
        $meta = json_decode((string)($tx->metadata ?? ''), true);
        $meta = is_array($meta) ? $meta : array();

        // A card checkout opened on this deposit (see card_checkout()): the
        // charge lives at the card gateway, so that is who gets asked, by the
        // session/link id the provider returned.
        if (!empty($meta['card_checkout']['provider'])) {
            $card_code = strtolower((string)$meta['card_checkout']['provider']);
            if (in_array($card_code, self::CARD_GATEWAY_CODES, true)) {
                $card_method = $this->resolve_method($card_code);
                if ($card_method) {
                    $card_checkout = is_array($meta['card_checkout']) ? $meta['card_checkout'] : array();
                    $key = $card_checkout['session_id'] ?? $card_checkout['link_id'] ?? null;
                    return array(
                        'gateway'   => $this->gateway_for_code($card_code, $card_method),
                        'reference' => ($key !== null && $key !== '') ? (string)$key
                            : (string)$tx->internal_reference,
                    );
                }
            }
        }

        $code = strtolower(trim((string)$tx->provider));
        if ($code === '' || !in_array($code, $this->implemented_gateways(), true)) {
            return array('gateway'=>null,'reference'=>null);
        }

        $reference = null;
        if ($code === 'paypal') {
            // PayPal knows its own order id; our reference 404s at their end.
            if (!empty($meta['checkout']['order_id'])) $reference = (string)$meta['checkout']['order_id'];
        }
        if ($reference === null) {
            $reference = (string)(($tx->provider_tx_id ?? '') ?: ($tx->internal_reference ?? ''));
        }
        if ($reference === '') return array('gateway'=>null,'reference'=>null);

        return array(
            'gateway'   => $this->gateway_for_code($code, $this->resolve_method($code)),
            'reference' => $reference,
        );
    }

    /**
     * Whether what the provider says arrived covers what we expected.
     *
     * A gateway that reports no amount is trusted on the deposit row, because
     * some providers only sign the status/reference and the amount is already
     * the row we created. Once a provider *does* report amount or currency,
     * both must agree with the transaction before a webhook can credit the
     * wallet: a USD success callback must never satisfy an NGN deposit, and a
     * partial payment must never become full wallet balance. Crypto adapters
     * that validate a coin amount against their stored quote mark the metadata
     * with `provider_amount_validated`, because their callback currency (BTC,
     * USDT) is intentionally different from the fiat deposit row.
     */
    private function provider_payment_covers_deposit($tx, array $res) {
        $metadata = isset($res['metadata']) && is_array($res['metadata']) ? $res['metadata'] : array();
        if (!empty($metadata['provider_amount_validated'])) {
            return array('ok' => true);
        }

        $reported_currency = isset($res['currency']) ? strtoupper(trim((string)$res['currency'])) : '';
        $expected = $this->provider_expected_money($tx, $reported_currency);
        $expected_currency = $expected['currency'];
        if ($reported_currency !== '' && $expected_currency !== '' && $reported_currency !== $expected_currency) {
            return array(
                'ok' => false,
                'code' => 'CURRENCY_MISMATCH',
                'message' => 'The provider reported '.$reported_currency.' for a '.$expected_currency.' deposit.',
            );
        }

        if (array_key_exists('amount', $res) && $res['amount'] !== null && $res['amount'] !== '') {
            if (!is_numeric($res['amount'])) {
                return array(
                    'ok' => false,
                    'code' => 'BAD_PROVIDER_AMOUNT',
                    'message' => 'The provider reported an invalid payment amount.',
                );
            }
            if (bccomp((string)$res['amount'], $expected['amount'], 8) < 0) {
                return array(
                    'ok' => false,
                    'code' => 'UNDERPAID',
                    'message' => 'The provider reports less money than this deposit was for.',
                );
            }
        }

        return array('ok' => true);
    }

    /**
     * Money the provider was instructed to collect.
     *
     * Normally this is the transaction's default-currency amount. Fundsvera
     * stores its converted NGN rail leg in metadata so its NGN webhook is
     * compared with NGN while the customer-facing payment remains in the
     * configured default currency.
     */
    private function provider_expected_money($tx, $reported_currency = '') {
        $amount = (string)($tx->amount ?? '0');
        $currency = strtoupper(trim((string)($tx->currency
            ?? (function_exists('marvy_base_currency') ? marvy_base_currency() : 'NGN'))));
        $reported_currency = strtoupper(trim((string)$reported_currency));
        // A Fundsvera deposit may alternatively be completed through the card
        // button. Card gateways collect the stored default-currency leg, so a
        // callback explicitly reporting that currency must not be compared
        // with Fundsvera's unused NGN transfer instruction.
        if ($reported_currency !== '' && $reported_currency === $currency) {
            return array('amount' => $amount, 'currency' => $currency);
        }
        $meta = json_decode((string)($tx->metadata ?? ''), true);
        $collection = is_array($meta) && isset($meta['collection']) && is_array($meta['collection'])
            ? $meta['collection'] : null;
        if ($collection && isset($collection['amount'], $collection['currency'])
                && is_numeric($collection['amount'])
                && preg_match('/^[A-Z]{3}$/', strtoupper((string)$collection['currency']))) {
            $amount = (string)$collection['amount'];
            $currency = strtoupper((string)$collection['currency']);
        }
        return array('amount' => $amount, 'currency' => $currency);
    }

    /** Backwards-compatible boolean for older source-level tests and comments. */
    private function amount_covers_deposit($tx, array $res) {
        $coverage = $this->provider_payment_covers_deposit($tx, $res);
        return !empty($coverage['ok']);
    }

    /** Record a provider-reported shortfall/currency mismatch on the transaction for staff. */
    private function record_shortfall($tx, array $res, array $coverage = array()) {
        $meta = json_decode((string)($tx->metadata ?? ''), true);
        $meta = is_array($meta) ? $meta : array();
        $code = (string)($coverage['code'] ?? 'UNDERPAID');
        $expected = $this->provider_expected_money($tx, $res['currency'] ?? '');
        $meta['reconciliation'] = array(
            'underpaid'         => $code === 'UNDERPAID',
            'currency_mismatch'=> $code === 'CURRENCY_MISMATCH',
            'invalid_amount'    => $code === 'BAD_PROVIDER_AMOUNT',
            'expected'          => $expected['amount'],
            'expected_currency' => $expected['currency'],
            'provider_amount'   => (string)($res['amount'] ?? ''),
            'provider_currency' => (string)($res['currency'] ?? ''),
            'checked_at'        => gmdate('Y-m-d H:i:s'),
        );
        $this->ci->Payment_transaction_model->update_status($tx->id,
            array('metadata' => json_encode($meta, JSON_UNESCAPED_SLASHES)));
        log_message('error', 'payment confirmation refused for '.$tx->public_id.' — '
            .($coverage['message'] ?? 'provider amount did not cover the deposit').' left for staff');
    }

    /** Mark a transaction failed (terminal). */
    public function mark_failed($tx_id, $reason = null) {
        $tx = $this->ci->Payment_transaction_model->find_by_id($tx_id);
        if (!$tx || in_array($tx->status, array(self::STATUS_SUCCESS, self::STATUS_FAILED), true)) return;
        $this->ci->Payment_transaction_model->update_status($tx->id,
            array('failed_at' => gmdate('Y-m-d H:i:s')));
        $this->transition($tx->id, $tx->status, self::STATUS_FAILED, 'SYSTEM', $reason);
    }

    /**
     * Record and process an incoming webhook (idempotent on gateway+event_id).
     *
     * @return array{ok:bool, already_seen?:bool, transaction?:object, error?:string}
     */
    public function record_webhook($gateway_type, $raw_body, array $headers) {
        // Gateways with a real adapter verify and parse their own callbacks.
        // Anything else goes through the generic HMAC envelope, which is
        // fail-closed: no configured secret means the event is stored but no
        // money moves.
        $gateway = in_array($gateway_type, $this->implemented_gateways(), true)
            ? $this->gateway_for_code($gateway_type)
            : null;

        $sig_ok = $gateway
            ? $gateway->verify_webhook($raw_body, $headers)
            : $this->verify_generic_signature($gateway_type, $raw_body, $headers);

        if ($gateway instanceof BlockonomicsGateway) {
            // Blockonomics reports progress in the query string, so its parser
            // needs the headers too.
            $event = $gateway->parse_event($raw_body, $headers);
        } elseif ($gateway) {
            $event = $gateway->parse_event($raw_body);
        } else {
            $event = $this->parse_generic_event($raw_body);
        }

        $id = $this->ci->Payment_webhook_model->record_once(
            $gateway_type,
            $event['event_id'] ?? null,
            $raw_body,
            $sig_ok,
            $event['type'] ?? null
        );
        if ($id === false) {
            return array('ok'=>true,'already_seen'=>true); // duplicate, do not reprocess
        }

        // Only process when signature is valid AND the event indicates success.
        if ($sig_ok === false) {
            $this->ci->db->where('id', $id)->update('payment_webhooks',
                array('processed'=>1,'processed_at'=>gmdate('Y-m-d H:i:s'),'error'=>'invalid signature'));
            return array('ok'=>false,'error'=>'Invalid signature');
        }
        // null means "no secret configured, cannot verify": store the event for
        // the operator to inspect but never move money on it.
        if ($sig_ok === null) {
            $this->ci->db->where('id', $id)->update('payment_webhooks', array(
                'processed' => 1,
                'processed_at' => gmdate('Y-m-d H:i:s'),
                'error' => 'unverified: no webhook secret configured for '.$gateway_type,
            ));
            return array('ok'=>true,'unverified'=>true);
        }

        return $this->process_event($id, $event);
    }

    /**
     * Re-run a callback that was stored, verified, but never finished.
     *
     * Replaying the raw body through record_webhook() cannot work: webhook
     * signatures live in HTTP headers we did not keep, so re-verification
     * would fail and a genuine, already-verified event would be closed as
     * "invalid signature". This picks up from the point verification had
     * already reached — which is exactly what a retry needs, and why both the
     * reconciliation sweep and the admin "reprocess" button use it.
     *
     * @param object $row a payment_webhooks row with signature_valid = 1
     */
    public function reprocess_stored_webhook($row) {
        if (!$row || (int)$row->signature_valid !== 1) {
            return array('ok' => false, 'error' => 'That event never passed signature verification.');
        }

        $gateway_type = strtolower((string)$row->gateway_type);
        $gateway = in_array($gateway_type, $this->implemented_gateways(), true)
            ? $this->gateway_for_code($gateway_type)
            : null;

        $event = $gateway
            ? ($gateway instanceof BlockonomicsGateway
                ? $gateway->parse_event((string)$row->payload, array())
                : $gateway->parse_event((string)$row->payload))
            : $this->parse_generic_event((string)$row->payload);

        // Reopen the row so the outcome of this attempt is what gets stored.
        $this->ci->db->where('id', $row->id)->update('payment_webhooks',
            array('processed' => 0, 'error' => null));

        return $this->process_event((int)$row->id, $event);
    }

    /**
     * Act on a verified, parsed gateway event: match the deposit and credit it
     * exactly once, recording the outcome on the webhook row.
     */
    private function process_event($id, array $event) {
        $terminal = strtolower($event['status'] ?? '');

        // A confirmed-but-short payment is a real event that must be visible to
        // staff, and must never credit as though it were complete.
        if ($terminal === 'underpaid') {
            $this->ci->db->where('id', $id)->update('payment_webhooks', array(
                'processed' => 1,
                'processed_at' => gmdate('Y-m-d H:i:s'),
                'error' => 'underpaid: amount received is less than the amount quoted',
            ));
            return array('ok'=>true,'underpaid'=>true);
        }

        if (!in_array($terminal, array('success','succeeded','completed','paid','approved'), true)) {
            $this->ci->db->where('id', $id)->update('payment_webhooks', array('processed'=>1,'processed_at'=>gmdate('Y-m-d H:i:s')));
            return array('ok'=>true,'ignored'=>true);
        }

        // Resolution order matters. An adapter that can name the transaction
        // directly (a crypto callback resolves it from the receive address it
        // issued) is authoritative and is tried first: matching on
        // provider_tx_id alone can land on a *different, older* transaction
        // that happens to carry the same id, and silently no-op because that
        // one is already SUCCESS.
        $tx = null;
        if (!empty($event['metadata']['payment_transaction_id'])) {
            $tx = $this->ci->Payment_transaction_model->find_by_id(
                (int) $event['metadata']['payment_transaction_id']
            );
        }
        if (!$tx && !empty($event['provider_tx_id'])) {
            $tx = $this->ci->Payment_transaction_model->find_by_provider_tx($event['provider_tx_id']);
        }
        if (!$tx && !empty($event['metadata']['idempotency_key'])) {
            $tx = $this->ci->Payment_transaction_model->find_by_idempotency_key($event['metadata']['idempotency_key']);
        }
        if (!$tx && !empty($event['metadata']['wallet_user_id'])) {
            // A virtual-account credit: the customer pushed money to their
            // standing bank account without opening a deposit first, so there
            // is no transaction to match — FundsveraGateway resolved the
            // account's OWNER instead. Record a deposit for exactly what the
            // provider says arrived and credit it below, once.
            $tx = $this->virtual_account_credit($event);
            if (!$tx) {
                $this->ci->db->where('id', $id)->update('payment_webhooks', array(
                    'error' => 'retryable: could not record the virtual-account credit',
                ));
                return array('ok'=>false,'retryable'=>true,'error'=>'Could not record the virtual-account credit');
            }
        }
        if (!$tx) {
            // Accepted and logged, but there is nothing to reconcile — the
            // event references no transaction of ours. Treat it as processed
            // so the gateway stops retrying; the error column flags it for the
            // operator.
            $this->ci->db->where('id', $id)->update('payment_webhooks', array(
                'processed' => 1,
                'processed_at' => gmdate('Y-m-d H:i:s'),
                'error' => 'no matching transaction',
            ));
            return array('ok'=>true,'unmatched'=>true,'error'=>'No matching transaction');
        }

        $coverage = $this->provider_payment_covers_deposit($tx, $event);
        if (empty($coverage['ok'])) {
            $this->record_shortfall($tx, $event, $coverage);
            $this->ci->db->where('id', $id)->update('payment_webhooks', array(
                'payment_transaction_id' => $tx->id,
                'processed' => 1,
                'processed_at' => gmdate('Y-m-d H:i:s'),
                'error' => substr($coverage['message'], 0, 250),
            ));
            $flag = strtolower((string)$coverage['code']);
            return array('ok'=>true, $flag=>true, 'error'=>$coverage['message']);
        }

        $res = $this->confirm($tx, 'WEBHOOK', $event['provider_tx_id'] ?? null);
        if (empty($res['ok'])) {
            // Transient processing failure (e.g. the ledger write rolled
            // back). Leave the row UNPROCESSED so the gateway's retry — and
            // the reconciliation sweep over unprocessed() — re-runs it, and
            // flag it retryable so the controller answers 503 (which real
            // gateways retry) instead of a swallowed 200.
            $this->ci->db->where('id', $id)->update('payment_webhooks', array(
                'payment_transaction_id' => $tx->id,
                'error' => substr('retryable: '.($res['error'] ?? 'confirmation failed'), 0, 250),
            ));
            return array('ok'=>false,'retryable'=>true,'error'=>$res['error'] ?? 'Payment processing failed');
        }
        $this->ci->db->where('id', $id)->update('payment_webhooks', array(
            'payment_transaction_id' => $tx->id,
            'processed' => 1,
            'processed_at' => gmdate('Y-m-d H:i:s'),
        ));
        return $res;
    }

    /* -------------------------------------------------------------- */

    /**
     * Record the deposit behind a spontaneous virtual-account credit.
     *
     * The amount is what the PROVIDER says arrived, never a figure the
     * customer typed — a standing account has no quoted amount to check
     * against. Exactly-once is anchored on the provider's own transaction
     * reference (the webhook table already de-duplicates the event itself;
     * this idempotency key additionally protects the replay path, where a
     * stored-but-unprocessed event is re-run without record_once()).
     *
     * @return object|null the payment transaction, or null when the event
     *                     carries no usable amount
     */
    private function virtual_account_credit(array $event) {
        $user_id = (int)($event['metadata']['wallet_user_id'] ?? 0);
        if ($user_id <= 0) return null;

        $amount = $this->normalise_amount($event['amount'] ?? null);
        if ($amount === null) {
            log_message('error', 'fundsvera virtual-account credit without a usable amount: '
                .json_encode($event['metadata']));
            return null;
        }

        $trx_ref = trim((string)($event['provider_tx_id'] ?? ''));
        $idem = 'payment:va:'.($trx_ref !== '' ? $trx_ref : $user_id.':'.($event['event_id'] ?? marvy_public_id()));

        $existing = $this->ci->Payment_transaction_model->find_by_idempotency_key($idem);
        if ($existing) return $existing;

        // The bank reported an amount in ITS currency (Fundsvera is a Nigerian
        // bank rail, so naira). Price it the same way a declared deposit is
        // priced: the reported figure is the charge, and the base leg is what
        // the wallet gets. No rate means no credit — a spontaneous transfer is
        // never worth guessing at.
        $deposit_currency_schema_ready = $this->deposit_currency_schema_ready();
        $currency = strtoupper(trim((string)($event['currency'] ?? '')));
        if ($currency === '') $currency = self::FUNDSVERA_RAIL_CURRENCY;
        $quote = $this->quote($amount, $currency);
        if (empty($quote['ok'])) {
            log_message('error', 'virtual-account credit for user '.$user_id
                .' cannot be priced: '.$quote['error']);
            return null;
        }

        // The method's fee/bonus rules apply to a bank-transfer credit exactly
        // as they would to a declared deposit, when the row can be found.
        $method     = $this->resolve_method('fundsvera');
        $fee_base   = $method ? $this->calculate_fee($method, $quote['base_amount']) : '0.00000000';
        $bonus_base = $method ? $this->calculate_bonus($method, $quote['base_amount']) : '0.00000000';
        $credited_base = bcadd(bcsub($quote['base_amount'], $fee_base, 8), $bonus_base, 8);

        $public_id = marvy_public_id();
        $tx = $this->persist_transaction(array(
            'public_id'          => $public_id,
            'internal_reference' => 'MVS-'.strtoupper($public_id),
            'provider'           => 'fundsvera',
            'payment_method'     => 'virtual_account',
            'initiated_at'       => gmdate('Y-m-d H:i:s'),
            'user_id'            => $user_id,
            'payment_method_id'  => $method ? (int)$method->id : null,
            'amount'             => $amount,
            'fee'                => $this->in_pay_currency($fee_base, $quote['fx_rate']),
            'bonus'              => $this->in_pay_currency($bonus_base, $quote['fx_rate']),
            'credited_amount'    => $this->in_pay_currency($credited_base, $quote['fx_rate']),
            'currency'           => $currency,
            'base_currency'        => $quote['base_currency'],
            'base_amount'          => $quote['base_amount'],
            'credited_base_amount' => $credited_base,
            'fx_rate'              => $quote['fx_rate'],
            'status'             => self::STATUS_PENDING,
            'idempotency_key'    => $idem,
            'metadata'           => json_encode(array_merge(array(
                'virtual_account_no' => $event['metadata']['virtual_account_no'] ?? null,
                'customer_email'     => $event['metadata']['customer_email'] ?? null,
                'trx_ref'            => $trx_ref !== '' ? $trx_ref : null,
                'purpose'            => 'virtual_account',
            ), $deposit_currency_schema_ready ? array() : array('settlement' => array(
                'base_currency'        => $quote['base_currency'],
                'base_amount'          => $quote['base_amount'],
                'credited_base_amount' => $credited_base,
                'fx_rate'              => $quote['fx_rate'],
            ))), JSON_UNESCAPED_SLASHES),
            'created_at'         => gmdate('Y-m-d H:i:s'),
        ));
        $this->transition($tx->id, null, self::STATUS_PENDING, 'WEBHOOK', 'Virtual account credit received');

        return $this->ci->Payment_transaction_model->find_by_id($tx->id);
    }

    public function calculate_fee($method, $amount) {
        $pct = (float)$method->fee_percent;
        $fixed = (float)$method->fee_fixed;
        $fee = bcadd(bcmul($amount, (string)($pct/100), 8), (string)$fixed, 8);
        return bccomp($fee, '0', 8) > 0 ? number_format((float)$fee, 8, '.', '') : '0.00000000';
    }

    public function calculate_bonus($method, $amount) {
        $pct = (float)$method->bonus_percent;
        if ($pct <= 0) return '0.00000000';
        return number_format((float)bcmul($amount, (string)($pct/100), 8), 8, '.', '');
    }

    private function resolve_method($code) {
        if (!$code) return null;
        return $this->ci->db->where('code', $code)->get('payment_methods')->row();
    }

    private function gateway_for($method) {
        return $this->gateway_for_code($method->code, $method);
    }

    /**
     * The adapter that serves a payment-method row.
     *
     * Public because reconciliation has to ask a gateway what happened to a
     * deposit whose webhook never arrived, and building the adapter itself
     * would duplicate the routing table.
     */
    public function adapter_for($method) {
        return $this->gateway_for_code($method->code ?? '', $method);
    }

    /**
     * The adapter that handles a payment-method code.
     *
     * Only adapters that are actually implemented and wired are routed here.
     * Everything else falls back to ManualGateway, which marks the deposit
     * PENDING for admin review — a deposit that waits for a human is always
     * safer than one handed to an untested integration.
     */
    private function gateway_for_code($code, $method_row = null) {
        $code = strtolower((string)$code);
        switch ($code) {
            case 'blockonomics':
            case 'btc':
                return new BlockonomicsGateway($method_row);
            case 'fundsvera':
                return new FundsveraGateway($method_row);
            case 'stripe':
                return new StripeGateway($method_row);
            case 'paypal':
                return new PaypalGateway($method_row);
            case 'flutterwave':
                return new FlutterwaveGateway($method_row);
            case 'razorpay':
                return new RazorpayGateway($method_row);
            case 'paystack':
                return new PaystackGateway($method_row);
            case 'coinpayments':
                return new CoinpaymentsGateway($method_row);
            case 'manual':
            default:
                return new ManualGateway($method_row);
        }
    }

    /**
     * Payment methods a customer can actually pay with right now.
     *
     * `is_active` is the operator's intent; being *configured* is whether the
     * adapter has credentials. Offering a method that will fail at the last
     * step — after the customer has typed an amount and pressed Pay — is worse
     * than not offering it, so an active-but-unconfigured gateway is hidden
     * from Add funds and flagged in the admin console instead.
     */
    public function payable_methods() {
        $rows = $this->ci->db->where('is_active', 1)->order_by('sorting', 'ASC')
            ->get('payment_methods')->result();

        $out = array();
        foreach ($rows as $row) {
            // A configured provider that cannot collect the current default
            // currency — directly or via rail conversion — is still not
            // payable. Fundsvera is an NGN bank rail: on a non-NGN-default
            // panel it stays payable as long as an NGN rate exists to convert
            // the typed amount with; with no usable rate it is hidden, or the
            // customer would complete the form only to fail at the provider.
            $currency = $this->charge_currency_for($row);
            if ($this->method_is_configured($row)
                    && $this->method_supports_currency($row, $currency)) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /**
     * Card gateways a marketplace checkout may offer right now.
     *
     * `payable_methods()` answers "which tiles does the operator show on Add
     * funds". That is the wrong question at checkout: a customer buying a
     * marketplace product with an empty wallet needs a way to pay, and a card
     * gateway whose API credentials are present can take that payment even if
     * its Add-funds tile was never switched on. This returns those rows so
     * checkout can offer card / ATM next to (or instead of) wallet balance.
     *
     * It still fails closed: no credentials, no row; a gateway that cannot
     * collect the panel's payment currency is left out rather than offered and
     * then refused at the provider.
     *
     * @return array payment_methods rows, in CARD_GATEWAY_CODES order
     */
    public function checkout_card_methods() {
        return $this->checkout_gateway_methods(self::CARD_GATEWAY_CODES);
    }

    /**
     * Every hosted gateway a marketplace checkout can pay through right now.
     *
     * Card adapters first, then Fundsvera's bank-transfer checkout — the
     * provider most Nigerian operators start with. Same rule as the card list:
     * credentials decide, not the Add-funds tile.
     *
     * @return array payment_methods rows
     */
    public function checkout_hosted_methods() {
        return $this->checkout_gateway_methods(self::CHECKOUT_HOSTED_CODES);
    }

    /**
     * Resolve configured, payable rows for the given gateway codes.
     *
     * `method_accepts_payments()` is used rather than `method_is_configured()`
     * so a gateway whose own "enabled" switch is off (Fundsvera defaults to
     * off) is not offered and then refused at the first click.
     *
     * @param array $codes lower-case gateway codes
     * @return array payment_methods rows
     */
    private function checkout_gateway_methods(array $codes) {
        $out = array();
        foreach ($codes as $code) {
            $row = $this->resolve_method($code);
            if (!$row) continue;
            if (!$this->method_accepts_payments($row)) continue;
            if (!$this->method_supports_currency($row, $this->charge_currency_for($row))) continue;
            $out[] = $row;
        }
        return $out;
    }

    /**
     * The first configured hosted card gateway for a card fallback.
     *
     * Fundsvera is a bank-transfer provider; its checkout URL is a transfer
     * instructions page, not a card form. To still let a Fundsvera deposit be
     * paid by card, the deposit page can hand the exact same transaction to a
     * hosted card gateway (Paystack / Flutterwave / Razorpay / Stripe). This
     * helper answers which one is actually ready — configured — so the page
     * never offers a card button that fails at the first click.
     *
     * @return object|null a payment_methods row for the card gateway
     */
    public function card_method_for_deposit() {
        // A configured card gateway is enough for the Fundsvera fallback even
        // when its own method row is not shown on Add funds — the operator has
        // supplied working credentials, and the fallback is the only way a
        // customer can pay that deposit by card.
        foreach (self::CARD_GATEWAY_CODES as $code) {
            $row = $this->resolve_method($code);
            if ($row && $this->method_is_configured($row)) return $row;
        }
        return null;
    }

    /**
     * Start (or resume) a card checkout against an existing pending deposit.
     *
     * The deposit was created as a Fundsvera bank-transfer payment. This does
     * not create a second deposit: it asks a hosted card gateway for a
     * checkout URL using the SAME transaction, so a successful card webhook
     * credits the same deposit exactly once. The card URL is stored on the
     * transaction metadata so a customer who closes the tab can resume it.
     *
     * @param object $tx   an existing PaymentTransaction
     * @param object $user the signed-in customer
     * @return array{ok:bool, redirect_url?:string, checkout?:array, method?:object, error?:string, code?:string}
     */
    public function card_checkout($tx, $user) {
        if (!$tx) {
            return array('ok' => false, 'error' => 'No deposit to pay for', 'code' => 'NO_TRANSACTION');
        }
        if ($tx->status === self::STATUS_SUCCESS) {
            return array('ok' => false, 'error' => 'This deposit is already completed', 'code' => 'ALREADY_COMPLETE');
        }
        if ($tx->status === self::STATUS_FAILED) {
            return array('ok' => false, 'error' => 'This deposit has already failed — start a new deposit',
                'code' => 'ALREADY_FAILED');
        }
        if (!in_array($tx->status, array(self::STATUS_CREATED, self::STATUS_PENDING), true)) {
            return array('ok' => false, 'error' => 'This deposit cannot be paid now', 'code' => 'BAD_STATE');
        }

        // Reuse an already-created card checkout rather than opening a second
        // one on every page refresh.
        $meta = json_decode((string)$tx->metadata, true);
        if (is_array($meta) && !empty($meta['card_checkout']['redirect_url'])) {
            return array(
                'ok'           => true,
                'redirect_url' => (string)$meta['card_checkout']['redirect_url'],
                'checkout'     => $meta['card_checkout'],
            );
        }

        $method = $this->card_method_for_deposit();
        if (!$method) {
            return array('ok' => false,
                'error' => 'Card payment is not available yet. Enable Paystack, Flutterwave, '
                    .'Razorpay or Stripe in Admin → Settings, or use bank transfer.',
                'code' => 'CARD_UNAVAILABLE');
        }

        $gateway = $this->gateway_for($method);
        $init = $gateway->initiate($tx, $user);
        if (empty($init['ok'])) {
            return array('ok' => false,
                'error' => $init['error'] ?? 'Could not start the card payment',
                'code' => $init['code'] ?? 'CARD_INIT_FAILED');
        }

        $this->store_card_checkout($tx, $init);
        return array(
            'ok'           => true,
            'redirect_url' => $init['redirect_url'] ?? null,
            'checkout'     => $init['checkout'] ?? null,
            'method'       => $method,
        );
    }

    /** Persist the card checkout URL on the transaction so it can be resumed. */
    private function store_card_checkout($tx, array $init) {
        $meta = json_decode((string)$tx->metadata, true);
        $meta = is_array($meta) ? $meta : array();
        $checkout = is_array($init['checkout'] ?? null) ? $init['checkout'] : array();
        $meta['card_checkout'] = array_merge(
            $checkout,
            array(
                'redirect_url' => $init['redirect_url'] ?? null,
                'provider'     => $checkout['provider'] ?? '',
            )
        );
        $this->ci->Payment_transaction_model->update_status($tx->id, array(
            'metadata'   => json_encode($meta, JSON_UNESCAPED_SLASHES),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ));
    }

    /**
     * The customer's standing Fundsvera virtual account — created on first
     * use, returned unchanged afterwards (their API does the same).
     *
     * A virtual account is "pay into this any time" banking: unlike a deposit
     * there is nothing to initiate, and unlike a checkout there is no expiry.
     * Every credit the bank reports against it is settled by the webhook
     * through confirm() — see FundsveraGateway::parse_event, which resolves
     * the account number to its owner.
     *
     * @return array{ok:bool, account?:object, existing?:bool, error?:string, code?:string}
     */
    public function virtual_account($user) {
        $method = $this->resolve_method('fundsvera');
        if (!$method || !(int)$method->is_active) {
            return array('ok'=>false,'error'=>'Bank transfer deposits are not available right now.',
                'code'=>'METHOD_INACTIVE');
        }
        $currency = $this->charge_currency_for($method);
        if (!$this->method_supports_currency($method, $currency)) {
            return $this->unsupported_currency($method, $currency);
        }

        $gateway = $this->gateway_for_code('fundsvera', $method);
        if (method_exists($gateway, 'is_configured') && !$gateway->is_configured()) {
            return array('ok'=>false,'error'=>'Bank transfer deposits are not configured yet.',
                'code'=>'METHOD_INACTIVE');
        }
        return $gateway->create_virtual_account($user);
    }

    /**
     * Open a deposit the customer intends to settle into their standing
     * virtual account.
     *
     * No provider call is made — the account already exists, so there is
     * nothing to initiate. What this does is record the intent so the payment
     * has a quoted amount to be checked against: the fundsvera_checkouts row
     * (marked as a virtual-account row by its missing expiry) is what the
     * webhook matches and amount-checks, exactly as it does for a
     * secured-checkout deposit. A credit that arrives with no open intent
     * still credits the owner — see virtual_account_credit().
     *
     * @param object $user
     * @param string|float $amount
     * @return array{ok:bool, transaction?:object, account?:object, error?:string, code?:string}
     */
    public function open_virtual_account_deposit($user, $amount) {
        $method = $this->resolve_method('fundsvera');
        if (!$method || !(int)$method->is_active) {
            return array('ok'=>false,'error'=>'Bank transfer deposits are not available right now.',
                'code'=>'METHOD_INACTIVE');
        }

        $amount = $this->normalise_amount($amount);
        if ($amount === null) return array('ok'=>false,'error'=>'Invalid amount','code'=>'BAD_AMOUNT');

        // Typed by the customer, so it is in the default currency shown on
        // Add Funds. Resolve it through the same method policy as an ordinary
        // Fundsvera checkout rather than maintaining a second currency rule.
        // This must not fall back to the accounting/base currency on an older
        // database; the settlement leg is mirrored into metadata below until
        // the additive migration-042 columns are imported.
        $deposit_currency_schema_ready = $this->deposit_currency_schema_ready();
        $currency = $this->charge_currency_for($method);
        // The bank credits this standing account in naira only. A non-NGN
        // default currency is converted at today's rate — the same rule the
        // checkout path applies — so the webhook's amount check compares
        // naira with naira.
        $collection = null;
        $rail = $this->rail_charge($method, $amount, $currency);
        if (empty($rail['ok'])) return $rail;
        if (!empty($rail['converted'])) {
            $collection = array(
                'amount'   => $rail['amount'],
                'currency' => $rail['currency'],
                'rate'     => $rail['rail_rate'],
            );
        }
        if (!$this->method_supports_currency($method, $currency)) {
            return $this->unsupported_currency($method, $currency);
        }
        $quote = $this->quote($amount, $currency);
        if (empty($quote['ok'])) return $quote;

        if ($method->min_amount !== null && bccomp($quote['base_amount'], (string)$method->min_amount, 8) < 0)
            return array('ok'=>false,'code'=>'AMOUNT_TOO_LOW',
                'error'=>'Minimum is '.marvy_money($this->in_pay_currency($method->min_amount, $quote['fx_rate']), $currency));
        if ($method->max_amount !== null && bccomp($quote['base_amount'], (string)$method->max_amount, 8) > 0)
            return array('ok'=>false,'code'=>'AMOUNT_TOO_HIGH',
                'error'=>'Maximum is '.marvy_money($this->in_pay_currency($method->max_amount, $quote['fx_rate']), $currency));

        // The account the customer will pay into — created on first use.
        $va = $this->virtual_account($user);
        if (empty($va['ok'])) return $va;
        $account = $va['account'];

        $fee_base   = $this->calculate_fee($method, $quote['base_amount']);
        $bonus_base = $this->calculate_bonus($method, $quote['base_amount']);
        $credited_base = bcadd(bcsub($quote['base_amount'], $fee_base, 8), $bonus_base, 8);

        $public_id = marvy_public_id();
        $tx = $this->persist_transaction(array(
            'public_id'          => $public_id,
            'internal_reference' => 'MVS-'.strtoupper($public_id),
            'provider'           => 'fundsvera',
            'payment_method'     => 'virtual_account',
            'initiated_at'       => gmdate('Y-m-d H:i:s'),
            'user_id'            => $user->id,
            'payment_method_id'  => (int)$method->id,
            'amount'             => $amount,
            'fee'                => $this->in_pay_currency($fee_base, $quote['fx_rate']),
            'bonus'              => $this->in_pay_currency($bonus_base, $quote['fx_rate']),
            'credited_amount'    => $this->in_pay_currency($credited_base, $quote['fx_rate']),
            'currency'           => $currency,
            'base_currency'        => $quote['base_currency'],
            'base_amount'          => $quote['base_amount'],
            'credited_base_amount' => $credited_base,
            'fx_rate'              => $quote['fx_rate'],
            'status'             => self::STATUS_PENDING,
            'idempotency_key'    => 'va-deposit:'.$user->id.':'.$public_id,
            'metadata'           => json_encode(array_merge(array(
                'virtual_account' => $account->account_number ?? null,
                'purpose'         => 'virtual_account',
            ), $collection ? array('collection' => $collection) : array(),
               $deposit_currency_schema_ready ? array() : array('settlement' => array(
                    'base_currency'        => $quote['base_currency'],
                    'base_amount'          => $quote['base_amount'],
                    'credited_base_amount' => $credited_base,
                    'fx_rate'              => $quote['fx_rate'],
               ))), JSON_UNESCAPED_SLASHES),
            'created_at'         => gmdate('Y-m-d H:i:s'),
        ));
        $this->transition($tx->id, null, self::STATUS_PENDING, 'SYSTEM', 'Virtual account deposit opened');

        // The row the webhook validates against. No checkout_url and no
        // expires_at — a standing account never closes — which is exactly how
        // Fundsvera_checkout_model::open_virtual_account_for_user() finds it.
        $this->ci->load->model('Fundsvera_checkout_model');
        $this->ci->Fundsvera_checkout_model->open(array(
            'payment_transaction_id' => $tx->id,
            'user_id'                => $user->id,
            'request_id'             => 'MVS-'.strtoupper($public_id),
            // What the BANK must report, so it is the charge currency.
            'expected_amount'        => $collection ? $collection['amount'] : $amount,
            'currency'               => $collection ? $collection['currency'] : $currency,
            'account_number'         => $account->account_number ?? null,
            'account_name'           => $account->account_name ?? null,
            'bank_name'              => $account->bank_name ?? null,
        ));

        return array(
            'ok'          => true,
            'transaction' => $this->ci->Payment_transaction_model->find_by_id($tx->id),
            'account'     => $account,
        );
    }

    /**
     * Whether the adapter behind a payment method can take a payment.
     *
     * Manual bank transfer needs no credentials — a human reconciles it — so
     * it is always considered configured.
     */
    public function method_is_configured($method) {
        $code = strtolower((string)$method->code);
        if (!in_array($code, $this->implemented_gateways(), true)) return true;

        $gateway = $this->gateway_for_code($code, $method);
        if (!method_exists($gateway, 'is_configured')) return true;

        try {
            return (bool)$gateway->is_configured();
        } catch (Throwable $e) {
            log_message('error', 'could not read '.$code.' configuration: '.$e->getMessage());
            return false;
        }
    }

    /**
     * Whether this method's adapter needs API credentials at all.
     *
     * Manual bank transfer does not: a human reads the bank statement and
     * approves the deposit. Reporting it as "not configured" would send an
     * operator hunting for keys that do not exist.
     */
    public function method_needs_credentials($method) {
        $code = strtolower((string)$method->code);
        if (!in_array($code, $this->implemented_gateways(), true)) return false;
        return method_exists($this->gateway_for_code($code, $method), 'is_configured');
    }

    /**
     * Whether a gateway is configured AND switched on in its own settings.
     *
     * "Credentials are present" is not the same as "this adapter will take a
     * payment": every hosted adapter also carries an `enabled` flag from the
     * environment/settings (Fundsvera defaults to false). Offering a method
     * that fails on the first click is worse than hiding it, so checkout asks
     * this question before it shows one.
     */
    public function method_accepts_payments($method) {
        if (!$method || !$this->method_is_configured($method)) return false;
        $code = strtolower((string)$method->code);
        if (!in_array($code, $this->implemented_gateways(), true)) return true;
        $gateway = $this->gateway_for_code($code, $method);
        if (!method_exists($gateway, 'config')) return true;
        try {
            $cfg = $gateway->config();
            if (is_array($cfg) && array_key_exists('enabled', $cfg)) return !empty($cfg['enabled']);
        } catch (Throwable $e) {
            log_message('error', 'could not read '.$code.' enabled flag: '.$e->getMessage());
            return false;
        }
        return true;
    }

    /**
     * Payment-method codes whose adapter is wired and trusted to verify its
     * own callbacks.
     *
     * Every adapter here calls the provider's real API and verifies the
     * provider's real signature. An adapter with no credentials configured
     * answers null from verify_webhook() — "cannot verify" — which stores the
     * event for the operator without moving money, instead of discarding a
     * genuine callback or crediting an unverified one.
     */
    public function implemented_gateways() {
        return array('manual', 'blockonomics', 'fundsvera',
                     'paystack', 'flutterwave', 'stripe', 'paypal', 'razorpay', 'coinpayments');
    }

    /**
     * Whether the live payment table can store migration 042's settlement leg.
     *
     * PaymentService is also used by public webhooks and cron workers, not only
     * controllers that explicitly load Payment_transaction_model. Keep the
     * compatibility decision here as a final guard so every caller follows the
     * same safe rule. If metadata cannot be read, return false: the legacy
     * insert is safer than an INSERT containing unknown columns.
     */
    private function deposit_currency_schema_ready() {
        if (isset($this->ci->Payment_transaction_model)
                && method_exists($this->ci->Payment_transaction_model, 'deposit_currency_schema_ready')) {
            return (bool)$this->ci->Payment_transaction_model->deposit_currency_schema_ready();
        }

        try {
            $have = array();
            foreach ((array)$this->ci->db->field_data('payment_transactions') as $field) {
                $name = is_object($field) ? ($field->name ?? '') : ($field['name'] ?? '');
                if ($name !== '') $have[strtolower((string)$name)] = true;
            }
            foreach (array('base_currency', 'base_amount', 'credited_base_amount', 'fx_rate') as $column) {
                if (!isset($have[$column])) return false;
            }
            return true;
        } catch (Throwable $e) {
            log_message('debug', 'payment schema metadata unavailable; using legacy deposit path: '
                .$e->getMessage());
            return false;
        }
    }

    private function persist_transaction(array $data) {
        // The four migration-042 fields are additive. On an older live
        // database, discard only those fields and retain the legacy columns;
        // all old payment and webhook flows can then continue normally.
        if (!$this->deposit_currency_schema_ready()) {
            foreach (array('base_currency', 'base_amount', 'credited_base_amount', 'fx_rate') as $column) {
                unset($data[$column]);
            }
        }
        $this->ci->db->insert('payment_transactions', $data);
        return $this->ci->Payment_transaction_model->find_by_id($this->ci->db->insert_id());
    }

    private function transition($tx_id, $from, $to, $source, $reason = null) {
        // Persist the new state first, then append to the (append-only) event
        // log. Writing only the log would leave the transaction stuck in its
        // previous status forever.
        if ($from !== $to) {
            $this->ci->Payment_transaction_model->update_status($tx_id, array(
                'status'     => $to,
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ));
        }
        $this->ci->db->insert('payment_events', array(
            'payment_transaction_id' => $tx_id,
            'from_status' => $from,
            'to_status' => $to,
            'source' => $source,
            'reason' => $reason,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ));
    }

    /**
     * Verify an HMAC-SHA256 signature header against the configured secret.
     *
     * @return bool|null true/false when we can decide, null when no secret is
     *                   configured (the caller must not process the event).
     */
    private function verify_generic_signature($gateway_type, $raw_body, array $headers) {
        $sig = null;
        foreach ($headers as $name => $value) {
            if (stripos((string)$name, 'signature') !== false) { $sig = trim((string)$value); break; }
        }
        // An unsigned callback is always rejected.
        if ($sig === null || $sig === '') return false;

        $secret = $this->ci->Setting_model->get('payments.'.$gateway_type.'.webhook_secret');
        if (!$secret) $secret = getenv('MARVYSOCIALS_'.strtoupper($gateway_type).'_WEBHOOK_SECRET') ?: null;
        if (!$secret) return null;

        $expected = hash_hmac('sha256', (string)$raw_body, (string)$secret);
        // Strip an optional "sha256=" / "v1=" prefix before comparing.
        if (strpos($sig, '=') !== false) {
            $parts = explode('=', $sig, 2);
            if (ctype_alnum($parts[0])) $sig = $parts[1];
        }
        return hash_equals($expected, $sig);
    }

    /** Parse a plain JSON webhook envelope into the normalised event shape. */
    private function parse_generic_event($raw_body) {
        $data = json_decode((string)$raw_body, true);
        if (!is_array($data)) return array('event_id'=>null,'type'=>'unknown');
        $pick = function(array $keys) use ($data) {
            foreach ($keys as $k) {
                if (isset($data[$k]) && $data[$k] !== '') return $data[$k];
            }
            return null;
        };
        return array(
            'event_id'       => $pick(array('id','event_id','eventId')),
            'type'           => $pick(array('type','event','event_type')) ?: 'unknown',
            'provider_tx_id' => $pick(array('provider_tx_id','transaction_id','reference','txn_id')),
            'status'         => $pick(array('status','state','result')),
            'amount'         => $pick(array('amount','value')),
            'currency'       => $pick(array('currency','currency_code')),
            'metadata'       => isset($data['metadata']) && is_array($data['metadata']) ? $data['metadata'] : array(),
        );
    }

    private function normalise_amount($v) {
        if ($v === null || $v === '' || !is_numeric($v)) return null;
        $f = (float)$v;
        if ($f <= 0 || !is_finite($f)) return null;
        return number_format($f, 8, '.', '');
    }

    private function normalise_idem($key, $user) {
        if (!$key) return 'deposit:'.$user->id.':'.marvy_public_id();
        $clean = preg_replace('/[^a-zA-Z0-9._\-]/', '', (string)$key);
        return substr(self::IDEM_SCOPE.':'.$clean, 0, 128);
    }
}
