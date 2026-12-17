<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * CartService — the shop's multi-item basket.
 *
 * The cart is a scratchpad: it never charges anything and never touches the
 * wallet. Prices shown here are always re-read from `marketplace_listings` at
 * render time (never trusted from the stored `quoted_unit_price`, which
 * exists only so the page renders instantly without a fresh query per row).
 * Checkout (ShopCheckoutService) re-validates every line the same way
 * MarketplaceService::purchase() already validates a single-item buy — the
 * cart does not introduce a second pricing authority.
 *
 * One open cart per user (unique key on shopping_carts.user_id) — there is no
 * multi-cart/save-for-later concept yet, matching the scope actually asked
 * for.
 */
class CartService {

    const MAX_QUANTITY_PER_LINE = 100;

    private $ci;

    public function __construct() {
        $this->ci =& get_instance();
        $this->ci->load->model(array('Cart_model', 'Cart_item_model', 'Marketplace_listing_model', 'Coupon_model'));
        $this->ci->load->library('CurrencyService');
    }

    /** The user's cart, creating an empty one if none exists yet. */
    public function cart_for($user_id) {
        return $this->ci->Cart_model->find_or_create($user_id);
    }

    /** Full cart contents plus computed totals, ready to render. */
    public function view($user_id) {
        $cart = $this->cart_for($user_id);
        $items = $this->ci->Cart_item_model->for_cart($cart->id);
        return $this->summarise($cart, $items);
    }

    /** Shared live-price calculation for account and session baskets. */
    private function summarise($cart, array $items) {
        $subtotal = '0.00000000';
        $lines = array();
        $has_physical = false;
        $shipping_line_count = 0;
        $currency = marvy_base_currency();

        foreach ($items as $item) {
            $unavailable = $item->listing_status !== 'ACTIVE';
            $unit_price = $this->effective_price($item);
            $price_error = $unit_price === null;
            $line_total = ($unavailable || $price_error)
                ? '0.00000000' : bcmul($unit_price, (string)$item->quantity, 8);
            if (!$unavailable && !$price_error) $subtotal = bcadd($subtotal, $line_total, 8);

            $is_physical = strtoupper((string)$item->product_type) === 'PHYSICAL';
            // A missing physical row is deliberately not treated as a free
            // pickup. The admin form promises that a physical listing has a
            // SKU before it is sold; checkout reports the incomplete row and
            // refuses to charge it in ShopCheckoutService::validate().
            $physical_details_missing = $is_physical
                && (empty($item->physical_product_id) || trim((string)($item->physical_sku ?? '')) === ''
                    || (int)($item->requires_shipping ?? 0) !== 1);
            $requires_shipping = $is_physical
                && !$physical_details_missing
                && (int)($item->requires_shipping ?? 1) === 1;
            if ($requires_shipping) {
                $has_physical = true;
                $shipping_line_count++;
            }

            $lines[] = array(
                'item' => $item,
                'unit_price' => $price_error ? '0.00000000' : $unit_price,
                'line_total' => $line_total,
                'unavailable' => $unavailable,
                'price_error' => $price_error,
                'out_of_stock' => $item->stock !== null && (int)$item->stock < (int)$item->quantity,
                'is_physical' => $is_physical,
                'requires_shipping' => $requires_shipping,
                'physical_details_missing' => $physical_details_missing,
            );
        }

        $coupon = null;
        $discount = '0.00000000';
        if (!empty($cart->coupon_code)) {
            // Re-validated against THIS customer and THIS subtotal every time
            // the cart is rendered or charged — not just when the code was
            // typed. Two rules were only ever checked at apply time:
            //
            //   · the per-customer usage cap, which nothing enforced at all;
            //   · the minimum spend, so a customer could apply a coupon that
            //     needed a ₦100 basket, remove everything down to ₦5 and still
            //     be charged the discounted total.
            $res = $this->ci->Coupon_model->find_valid($cart->coupon_code, $cart->user_id);
            $meets_minimum = $res && ($res->min_order_amount === null
                || bccomp($subtotal, (string)$res->min_order_amount, 8) >= 0);
            if ($res && $meets_minimum) {
                $coupon = $res;
                $discount = $this->compute_discount($res, $subtotal);
            }
        }

        $total = bcsub($subtotal, $discount, 8);
        if (bccomp($total, '0', 8) < 0) $total = '0.00000000';

        return array(
            'cart' => $cart,
            'lines' => $lines,
            'subtotal' => $subtotal,
            'discount' => $discount,
            'coupon' => $coupon,
            'total' => $total,
            'currency' => $currency,
            'has_physical' => $has_physical,
            'shipping_line_count' => $shipping_line_count,
            'count' => count($lines),
        );
    }

    /** Guest cart stores only public listing IDs and quantities in the session. */
    public function guest_items() {
        $items = $this->ci->session->userdata('guest_shop_cart');
        return is_array($items) ? $items : array();
    }

    public function guest_view() {
        $this->ci->load->model('Physical_product_model');
        $items = array();
        foreach ($this->guest_items() as $id => $qty) {
            if (!is_string($id) || !preg_match('/^[A-Za-z0-9]{26}$/D', $id)
                || !is_scalar($qty) || !preg_match('/^[0-9]{1,3}$/D', (string)$qty) || (int)$qty < 1 || (int)$qty > self::MAX_QUANTITY_PER_LINE) continue;
            $listing = $this->ci->Marketplace_listing_model->find_public($id, false);
            if (!$listing) {
                $items[] = (object)array('listing_public_id' => $id, 'title' => 'Unavailable product', 'image' => null,
                    'quantity' => (int)$qty, 'listing_status' => 'REMOVED', 'current_price' => '0', 'promo_price' => null,
                    'currency' => marvy_base_currency(), 'stock' => null, 'product_type' => 'DIGITAL');
                continue;
            }
            $physical = strtoupper((string)$listing->product_type) === 'PHYSICAL'
                ? $this->ci->Physical_product_model->for_listing($listing->id) : null;
            $items[] = (object)array('listing_public_id' => $id, 'listing_id' => $listing->id,
                'title' => $listing->title, 'image' => $listing->image, 'quantity' => (int)$qty,
                'listing_status' => $listing->status, 'current_price' => $listing->price,
                'promo_price' => $listing->promo_price, 'currency' => $listing->currency, 'stock' => $listing->stock,
                'product_type' => $listing->product_type, 'physical_product_id' => $physical->id ?? null,
                'physical_sku' => $physical->sku ?? null, 'requires_shipping' => $physical->requires_shipping ?? null);
        }
        return $this->summarise((object)array('id' => null, 'user_id' => null, 'coupon_code' => null), $items);
    }

    /** Add or set an item without ever trusting a submitted price. */
    public function guest_change($listing_public_id, $quantity, $increment = false) {
        if (!is_string($listing_public_id) || !preg_match('/^[A-Za-z0-9]{26}$/D', $listing_public_id)) return $this->err('NO_LISTING', 'That listing was not found.');
        if (!is_scalar($quantity) || !preg_match('/^[0-9]{1,3}$/D', (string)$quantity)
            || (int)$quantity > self::MAX_QUANTITY_PER_LINE || ($increment && (int)$quantity < 1)) {
            return $this->err('BAD_QUANTITY', 'Choose a valid quantity between 0 and 100.');
        }
        $items = $this->guest_items();
        if (!$increment && !array_key_exists($listing_public_id, $items)) return $this->err('NO_LISTING', 'That item is not in your cart.');
        $qty = (int)$quantity + ($increment ? (int)($items[$listing_public_id] ?? 0) : 0);
        if ($qty === 0) { unset($items[$listing_public_id]); $this->ci->session->set_userdata('guest_shop_cart', $items); return array('ok' => true); }
        if ($qty > self::MAX_QUANTITY_PER_LINE) return $this->err('BAD_QUANTITY', 'A cart line cannot contain more than 100 items.');
        if (!isset($items[$listing_public_id]) && count($items) >= 50) return $this->err('CART_FULL', 'Your cart can contain at most 50 products.');
        $listing = $this->ci->Marketplace_listing_model->find_public($listing_public_id, true);
        if (!$listing) return $this->err('NO_LISTING', 'That listing is not available.');
        if ($listing->stock !== null && (int)$listing->stock < $qty) return $this->err('OUT_OF_STOCK', 'Only '.(int)$listing->stock.' left in stock.');
        if ($this->effective_price_of($listing) === null) return $this->err('CURRENCY_RATE_MISSING', 'This item cannot be priced yet.');
        $items[$listing_public_id] = $qty;
        $this->ci->session->set_userdata('guest_shop_cart', $items);
        return array('ok' => true, 'listing' => $listing);
    }

    /** Idempotent merge: keep the greater quantity for overlapping lines. */
    public function merge_guest($user_id) {
        $items = $this->guest_items();
        if (!$items) return array('ok' => true);
        if ((int)$user_id <= 0 || count($items) > 50) return $this->err('BAD_CART', 'Your guest cart could not be merged.');
        try {
            if (!$this->ci->db->trans_begin()) throw new RuntimeException('Could not start merge');
            if (!$this->ci->db->query('SELECT * FROM users WHERE id = ? FOR UPDATE', array((int)$user_id))->row()) throw new RuntimeException('Account unavailable');
            $cart = $this->cart_for($user_id);
            if (!$cart) throw new RuntimeException('Cart unavailable');
            foreach ($items as $id => $qty) {
                if (!is_string($id) || !preg_match('/^[A-Za-z0-9]{26}$/D', $id) || !is_scalar($qty)
                    || !preg_match('/^[0-9]{1,3}$/D', (string)$qty) || (int)$qty < 1 || (int)$qty > 100) throw new RuntimeException('Invalid guest item');
                $listing = $this->ci->Marketplace_listing_model->find_public($id, true);
                if (!$listing) throw new RuntimeException('An item is unavailable');
                $existing = $this->ci->Cart_item_model->find_in_cart($cart->id, $listing->id);
                $wanted = max((int)$qty, $existing ? (int)$existing->quantity : 0);
                $res = $this->set_quantity($user_id, $id, $wanted);
                if (empty($res['ok'])) throw new RuntimeException('An item could not be merged');
                $saved = $this->ci->Cart_item_model->find_in_cart($cart->id, $listing->id);
                if (!$saved || (int)$saved->quantity !== $wanted) throw new RuntimeException('Cart write failed');
            }
            if (!$this->ci->db->trans_status() || !$this->ci->db->trans_commit()) throw new RuntimeException('Could not commit merge');
            $this->ci->session->unset_userdata('guest_shop_cart');
            return array('ok' => true);
        } catch (Throwable $e) {
            try { $this->ci->db->trans_rollback(); } catch (Throwable $ignored) {}
            return $this->err('MERGE_FAILED', 'Your guest cart could not be merged. Review item availability and try again.');
        }
    }

    /** How many distinct lines are in the cart — for a header badge. */
    public function count_for($user_id) {
        $cart = $this->ci->Cart_model->for_user($user_id);
        if (!$cart) return 0;
        return $this->ci->Cart_item_model->count_for_cart($cart->id);
    }

    /** Add (or update the quantity of) one listing in the cart. */
    public function add($user_id, $listing_public_id, $quantity = 1) {
        if ((int)$user_id <= 0 || !is_string($listing_public_id) || !preg_match('/^[A-Za-z0-9]{26}$/D', $listing_public_id)) {
            return $this->err('NO_LISTING', 'That listing is not available.');
        }
        if (!is_scalar($quantity) || !preg_match('/^[0-9]{1,3}$/D', (string)$quantity)
            || (int)$quantity < 1 || (int)$quantity > self::MAX_QUANTITY_PER_LINE) {
            return $this->err('BAD_QUANTITY', 'Choose a quantity between 1 and 100.');
        }
        $listing = $this->ci->Marketplace_listing_model->find_public($listing_public_id, true);
        if (!$listing) return $this->err('NO_LISTING', 'That listing is not available.');

        $quantity = (int)$quantity;
        if ($listing->stock !== null && $listing->stock < $quantity) {
            return $this->err('OUT_OF_STOCK', 'Only '.(int)$listing->stock.' left in stock.');
        }

        $cart = $this->cart_for($user_id);
        $existing = $this->ci->Cart_item_model->find_in_cart($cart->id, $listing->id);
        $new_quantity = $existing ? (int)$existing->quantity + $quantity : $quantity;
        if ($new_quantity > self::MAX_QUANTITY_PER_LINE) {
            return $this->err('BAD_QUANTITY', 'A cart line cannot contain more than 100 items.');
        }
        // Validate the resulting cart quantity, not just the increment. Adding
        // one item repeatedly must not produce a line larger than live stock.
        if ($listing->stock !== null && (int)$listing->stock < $new_quantity) {
            return $this->err('OUT_OF_STOCK', 'Only '.(int)$listing->stock.' left in stock.');
        }

        $unit_price = $this->effective_price_of($listing);
        if ($unit_price === null) {
            return $this->err('CURRENCY_RATE_MISSING',
                'This item cannot be priced in '.marvy_base_currency().' yet. Ask staff to set the '.strtoupper((string)($listing->currency ?? '')).' exchange rate.');
        }

        $this->ci->Cart_item_model->upsert($cart->id, $listing->id, $new_quantity, $unit_price);
        $this->ci->Cart_model->touch($cart->id);
        return array('ok' => true, 'listing' => $listing);
    }

    /** Set an exact quantity (0 removes the line). */
    public function set_quantity($user_id, $listing_public_id, $quantity) {
        if ((int)$user_id <= 0 || !is_string($listing_public_id) || !preg_match('/^[A-Za-z0-9]{26}$/D', $listing_public_id)) {
            return $this->err('NO_LISTING', 'That listing was not found.');
        }
        if (!is_scalar($quantity) || !preg_match('/^[0-9]{1,3}$/D', (string)$quantity)
            || (int)$quantity > self::MAX_QUANTITY_PER_LINE) {
            return $this->err('BAD_QUANTITY', 'Choose a quantity between 0 and 100.');
        }
        $listing = $this->ci->Marketplace_listing_model->find_public($listing_public_id, false);
        if (!$listing) return $this->err('NO_LISTING', 'That listing was not found.');
        if ((int)$quantity > 0 && $listing->status !== 'ACTIVE') {
            return $this->err('NO_LISTING', 'That listing is no longer available.');
        }

        $cart = $this->cart_for($user_id);
        $quantity = (int)$quantity;
        if ($quantity <= 0) {
            $this->ci->Cart_item_model->remove($cart->id, $listing->id);
            $this->ci->Cart_model->touch($cart->id);
            return array('ok' => true, 'removed' => true);
        }
        $quantity = min(self::MAX_QUANTITY_PER_LINE, $quantity);
        if ($listing->stock !== null && $listing->stock < $quantity) {
            return $this->err('OUT_OF_STOCK', 'Only '.(int)$listing->stock.' left in stock.');
        }
        $unit_price = $this->effective_price_of($listing);
        if ($unit_price === null) {
            return $this->err('CURRENCY_RATE_MISSING',
                'This item cannot be priced in '.marvy_base_currency().' yet. Ask staff to set the '.strtoupper((string)($listing->currency ?? '')).' exchange rate.');
        }

        $this->ci->Cart_item_model->upsert($cart->id, $listing->id, $quantity, $unit_price);
        $this->ci->Cart_model->touch($cart->id);
        return array('ok' => true);
    }

    public function remove($user_id, $listing_public_id) {
        $listing = $this->ci->Marketplace_listing_model->find_public($listing_public_id, false);
        if (!$listing) return $this->err('NO_LISTING', 'That listing was not found.');
        $cart = $this->cart_for($user_id);
        $this->ci->Cart_item_model->remove($cart->id, $listing->id);
        $this->ci->Cart_model->touch($cart->id);
        return array('ok' => true);
    }

    /**
     * Every line in a customer's cart, for the staff view.
     *
     * Same shape as view() but WITHOUT creating a cart: an operator opening a
     * customer file must not quietly add a shopping_carts row to an account
     * that never used the shop. A missing cart is simply an empty list.
     */
    public function staff_view($user_id) {
        $cart = $this->ci->Cart_model->for_user($user_id);
        if (!$cart) {
            return array('cart' => null, 'lines' => array(), 'count' => 0,
                'subtotal' => '0.00000000', 'currency' => marvy_base_currency());
        }
        $view = $this->view($user_id);
        $view['count'] = count($view['lines']);
        return $view;
    }

    /**
     * Remove one line from a customer's cart BY CART, not by user.
     *
     * The customer path (remove()) resolves the listing through find_public()
     * and then deletes by (cart_id, listing_id). Staff need the same guarantee
     * but must also be able to remove a line whose listing has been deleted
     * outright: find_public() returns null then, so the customer path can no
     * longer reach that row at all and the item is stuck in the cart forever.
     * Here the id comes from the cart_items row itself, already scoped to the
     * cart being viewed, so a delisted/deleted product is removable too.
     *
     * @return array{ok:bool,error?:string,removed?:array}
     */
    public function staff_remove_line($cart_id, $item_id, $user_id) {
        $cart = $this->ci->Cart_model->for_user($user_id);
        if (!$cart || (int)$cart->id !== (int)$cart_id) {
            return $this->err('NO_CART', 'That customer has no cart.');
        }

        // Scoped to this cart: an id from another customer's cart simply does
        // not resolve, so a guessed id cannot remove somebody else's line.
        $item = $this->ci->db->where('id', (int)$item_id)
            ->where('cart_id', (int)$cart->id)
            ->get('cart_items')->row();
        if (!$item) return $this->err('NO_ITEM', 'That item is no longer in the cart.');

        $listing = $this->ci->db->where('id', (int)$item->listing_id)
            ->get('marketplace_listings')->row();

        $this->ci->Cart_item_model->remove($cart->id, (int)$item->listing_id);
        $this->ci->Cart_model->touch($cart->id);

        return array('ok' => true, 'removed' => array(
            'item_id'    => (int)$item->id,
            'listing_id' => (int)$item->listing_id,
            'title'      => $listing ? (string)$listing->title : null,
            'quantity'   => (int)$item->quantity,
        ));
    }

    /**
     * Empty a customer's cart (and release any coupon it was holding).
     *
     * Returns what was in it so the audit trail can record the detail rather
     * than just "cleared".
     */
    public function staff_clear($cart_id, $user_id) {
        $cart = $this->ci->Cart_model->for_user($user_id);
        if (!$cart || (int)$cart->id !== (int)$cart_id) {
            return $this->err('NO_CART', 'That customer has no cart.');
        }

        $before = $this->staff_view($user_id);
        $lines = array();
        foreach ($before['lines'] as $line) {
            $lines[] = array(
                'item_id'    => (int)$line['item']->id,
                'listing_id' => (int)$line['item']->listing_id,
                'title'      => (string)($line['item']->title ?? ''),
                'quantity'   => (int)$line['item']->quantity,
            );
        }
        $coupon = (string)($cart->coupon_code ?? '');

        $this->ci->Cart_model->clear($cart->id);

        return array('ok' => true, 'removed' => array(
            'lines'  => $lines,
            'count'  => count($lines),
            'coupon' => $coupon ?: null,
        ));
    }

    /** Apply a coupon code to the cart. Validity is re-checked at checkout too. */
    public function apply_coupon($user_id, $code) {
        $code = strtoupper(trim((string)$code));
        if ($code === '') return $this->err('NO_CODE', 'Enter a coupon code.');
        $coupon = $this->ci->Coupon_model->find_valid($code);
        if (!$coupon) return $this->err('INVALID_COUPON', 'That coupon is not valid or has expired.');
        if (!$this->ci->Coupon_model->within_user_limit($coupon, $user_id)) {
            return $this->err('ALREADY_USED', 'You have already used this coupon.');
        }

        $view = $this->view($user_id);
        if ($coupon->min_order_amount !== null && bccomp($view['subtotal'], $coupon->min_order_amount, 8) < 0) {
            return $this->err('BELOW_MINIMUM', 'This coupon requires a subtotal of at least '.marvy_money($coupon->min_order_amount).'.');
        }

        $cart = $this->cart_for($user_id);
        $this->ci->Cart_model->set_coupon($cart->id, $code);
        return array('ok' => true);
    }

    public function remove_coupon($user_id) {
        $cart = $this->cart_for($user_id);
        $this->ci->Cart_model->set_coupon($cart->id, null);
        return array('ok' => true);
    }

    /**
     * Compute the discount a coupon applies to a given subtotal.
     *
     * Thin delegate: since module 36 the single implementation lives in
     * CouponService::compute_discount() so the shop cart, SMM orders, VTU,
     * number rentals, identity checks and gift cards all share one set of
     * maths (PERCENT, the absolute cap, FIXED) and cannot drift apart.
     * Kept public because cartservice->view() and the checkout both call it
     * through this class.
     */
    public function compute_discount($coupon, $subtotal) {
        $this->ci->load->library('CouponService');
        return $this->ci->couponservice->compute_discount($coupon, $subtotal);
    }

    /** The shelf price right now: a valid promotion wins over the list price. */
    private function effective_price($item) {
        return $this->effective_price_of((object)array(
            'price' => $item->current_price,
            'promo_price' => $item->promo_price,
            'currency' => $item->currency ?? marvy_base_currency(),
        ));
    }

    private function effective_price_of($listing) {
        $list = (string)$listing->price;
        $promo = isset($listing->promo_price) && $listing->promo_price !== null ? (string)$listing->promo_price : null;
        $source_amount = ($promo !== null && bccomp($promo, '0', 8) > 0 && bccomp($promo, $list, 8) < 0)
            ? $promo : $list;
        $currency = strtoupper((string)($listing->currency ?? marvy_base_currency()));
        if ($currency === marvy_base_currency()) return $source_amount;
        try {
            $converted = $this->ci->currencyservice->to_base($source_amount, $currency);
            return $converted === null ? null : number_format((float)$converted, 8, '.', '');
        } catch (Throwable $e) {
            log_message('error', 'cart currency conversion failed: '.$e->getMessage());
            return null;
        }
    }

    private function err($code, $message) {
        return array('ok' => false, 'code' => $code, 'error' => $message);
    }
}
