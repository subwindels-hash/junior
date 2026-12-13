<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Cart_model — one open shopping cart per customer.
 *
 * Carts are not append-only: unlike the money ledgers, a cart is a scratchpad
 * the customer edits until checkout replaces it with a real marketplace
 * order. There is exactly one cart row per user (unique key), created lazily
 * on first add-to-cart.
 */
class Cart_model extends MY_Model {
    protected $table = 'shopping_carts';

    public function for_user($user_id) {
        return $this->db->where('user_id', (int)$user_id)->get($this->table)->row();
    }

    public function find_or_create($user_id) {
        $cart = $this->for_user($user_id);
        if ($cart) return $cart;
        $this->db->insert($this->table, array(
            'public_id'  => $this->new_public_id(),
            'user_id'    => (int)$user_id,
            'currency'   => marvy_base_currency(),
            'created_at' => $this->now_utc(),
            'updated_at' => $this->now_utc(),
        ));
        return $this->for_user($user_id);
    }

    /**
     * Carts that currently hold at least one line, for Admin → Shop → Carts.
     *
     * Empty carts are excluded: a cart row is created lazily and never
     * deleted, so every customer who once opened the shop would otherwise
     * appear here forever.
     *
     * @param string $filter 'all' | 'blocked' (contains a line that cannot be
     *                       bought: delisted, deleted, unpriced or out of stock)
     */
    public function admin_search($filter = 'all', $limit = 50, $offset = 0) {
        $this->db
            ->select('shopping_carts.*, users.username, users.email, users.public_id AS user_public_id, '
                    .'COUNT(cart_items.id) AS line_count, '
                    .'MAX(cart_items.updated_at) AS last_touched', false)
            ->from($this->table)
            ->join('users', 'users.id = shopping_carts.user_id', 'inner')
            ->join('cart_items', 'cart_items.cart_id = shopping_carts.id', 'inner')
            // LEFT: a line whose listing was deleted must still surface here,
            // because that is exactly the cart the customer cannot fix alone.
            ->join('marketplace_listings', 'marketplace_listings.id = cart_items.listing_id', 'left')
            ->group_by('shopping_carts.id')
            ->order_by('last_touched', 'DESC')
            ->limit((int)$limit, (int)$offset);

        if ($filter === 'blocked') {
            // On a LEFT join a deleted listing yields NULL, and
            // `NULL != 'ACTIVE'` is NULL — not true — so the IS NULL arm is
            // what catches a deleted product. COALESCE would read better but
            // the test double treats unknown parenthesised fragments as
            // always-true, so the explicit OR is both correct SQL and testable.
            $this->db->where(
                "(marketplace_listings.id IS NULL OR marketplace_listings.status != 'ACTIVE')", null, false);
        }

        return $this->db->get()->result();
    }

    /**
     * Every cart holding at least one line — the total for the queue header.
     *
     * Counted by selecting the grouped id list rather than count_all_results():
     * the queue groups by cart, and counting rows would count LINES.
     */
    public function admin_count($filter = 'all') {
        $this->db->select('shopping_carts.id', false);
        $this->db
            ->from($this->table)
            ->join('users', 'users.id = shopping_carts.user_id', 'inner')
            ->join('cart_items', 'cart_items.cart_id = shopping_carts.id', 'inner')
            ->join('marketplace_listings', 'marketplace_listings.id = cart_items.listing_id', 'left')
            ->group_by('shopping_carts.id');
        if ($filter === 'blocked') {
            $this->db->where(
                "(marketplace_listings.id IS NULL OR marketplace_listings.status != 'ACTIVE')", null, false);
        }
        return count($this->db->get()->result());
    }

    public function set_coupon($cart_id, $code) {
        $this->db->where('id', (int)$cart_id)->update($this->table, array(
            'coupon_code' => $code,
            'updated_at'  => $this->now_utc(),
        ));
    }

    public function touch($cart_id) {
        $this->db->where('id', (int)$cart_id)->update($this->table, array('updated_at' => $this->now_utc()));
    }

    public function clear($cart_id) {
        $this->db->where('cart_id', (int)$cart_id)->delete('cart_items');
        $this->db->where('id', (int)$cart_id)->update($this->table, array(
            'coupon_code' => null, 'updated_at' => $this->now_utc(),
        ));
    }
}
