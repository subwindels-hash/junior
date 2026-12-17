<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Customer marketplace storefront and buyer-side escrow actions.
 *
 * Customers are BUYERS ONLY. There is deliberately no seller workspace, no
 * application form and no fulfilment endpoint here: the platform — and only the
 * platform, through admin/marketplace — sells. The service double-checks the
 * role so a direct POST to a removed route still cannot mint a seller.
 */
class Marketplace extends Auth_Controller {
    const PER_PAGE = 24;

    public function __construct() {
        parent::__construct();
        $this->load->library(array('MarketplaceService'));
        $this->load->model(array(
            'Marketplace_listing_model', 'Marketplace_order_model',
            'Marketplace_category_model', 'Wallet_model', 'Setting_model',
            'Shop_order_shipment_model', 'Digital_delivery_model'
        ));
        // 'orders' stays reachable even when the module is switched off, so a
        // customer's existing escrow/order history and downloads never
        // disappear — only browsing/buying new listings is blocked.
        $method = strtolower((string)$this->router->fetch_method());
        if (!marvy_feature_enabled('marketplace', true) && $method !== 'orders'
            && strpos($method, 'order') === false && strpos($method, 'reveal') === false
            && strpos($method, 'accept') === false && strpos($method, 'dispute') === false) {
            show_404();
        }
    }

    public function index() {
        $page = max(1, (int)$this->input->get('page'));
        $filters = array(
            'category' => $this->input->get('category', true),
            'search' => $this->input->get('q', true),
        );
        $offset = ($page - 1) * self::PER_PAGE;
        $this->view('index', 'Marketplace', array(
            'listings' => $this->Marketplace_listing_model->catalogue($filters, self::PER_PAGE, $offset),
            'total' => $this->Marketplace_listing_model->catalogue_count($filters),
            'featured' => $this->Marketplace_listing_model->featured(6),
            'categories' => $this->Marketplace_category_model->active(),
            'page' => $page, 'per_page' => self::PER_PAGE, 'filters' => $filters,
        ));
    }

    public function listing($public_id) {
        $listing = $this->Marketplace_listing_model->find_public($public_id, true);
        if (!$listing) show_404();
        $this->load->model('Marketplace_listing_image_model');
        $listing_images = $this->Marketplace_listing_image_model->for_listing_with_legacy($listing);
        // Wallet_model::for_user is a single-row accessor, not an unbounded
        // list query; keep that explicit for readers and source-level gates.
        $wallet = $this->Wallet_model->for_user($this->current_user->id);
        $on_sale = $listing->promo_price !== null && (float)$listing->promo_price > 0 && bccomp((string)$listing->promo_price, (string)$listing->price, 8) < 0;
        $this->view('listing', $listing->title, array(
            'listing' => $listing,
            'listing_images' => $listing_images,
            'wallet' => $wallet,
            'pixel_event' => array(
                'event' => 'ViewContent',
                'params' => array(
                    'content_ids' => array((string)$listing->public_id),
                    'content_type' => 'product',
                    'content_name' => (string)$listing->title,
                    'currency' => strtoupper((string)($listing->currency ?? (function_exists('marvy_base_currency') ? marvy_base_currency() : 'NGN'))),
                    'value' => round($on_sale ? (float)$listing->promo_price : (float)$listing->price, 2),
                ),
            ),
        ));
    }

    public function buy($public_id) {
        $this->post_only();
        $listing = $this->Marketplace_listing_model->find_public($public_id, true);
        if (!$listing) show_404();

        // Physical purchases need an address and a carrier quote, neither of
        // which belongs on the one-click marketplace form. Put the requested
        // quantity in the real cart and send the buyer through checkout rather
        // than creating a paid order with no shipment record.
        if (strtoupper((string)$listing->product_type) === 'PHYSICAL') {
            $this->load->library('CartService');
            $res = $this->cartservice->add(
                $this->current_user->id, $public_id,
                (int)$this->input->post('quantity', true)
            );
            if (empty($res['ok'])) {
                $this->session->set_flashdata('error', $res['error']);
                return redirect('dashboard/marketplace/'.$public_id);
            }
            $this->session->set_flashdata('success', 'Item added to your cart. Enter shipping details to continue.');
            return redirect('checkout');
        }

        $res = $this->marketplaceservice->purchase($this->current_user, array(
            'listing' => $public_id,
            // Quantity is the ONLY customer-chosen number; the price is looked
            // up server-side inside purchase().
            'quantity' => (int)$this->input->post('quantity', true),
            // Only a token the client actually sent can deduplicate anything.
            // Hashing an empty string gave every tokenless purchase by this
            // customer the SAME key, so their second one resolved to their
            // first as a "duplicate": they were shown an old order, no charge
            // was made and no new order existed. A missing token means no
            // double-click protection, not a permanent one-purchase limit.
            'idempotency_key' => $this->purchase_key(),
            'source' => 'WEB',
        ));
        if (empty($res['ok'])) {
            $this->session->set_flashdata('error', $res['error']);
            return redirect('dashboard/marketplace/'.$public_id);
        }
        $order = $res['order'];
        $pixel_value = 0.0;
        $pixel_currency = function_exists('marvy_base_currency') ? marvy_base_currency() : 'NGN';
        $pixel_ids = array();
        if (is_object($order)) {
            $pixel_value = (float)($order->gross_amount ?? 0) + (float)($order->shipping_cost ?? 0);
            if (!empty($order->currency)) $pixel_currency = (string)$order->currency;
            if (!empty($order->public_id)) $pixel_ids[] = (string)$order->public_id;
        }
        $this->session->set_flashdata('pixel_event', json_encode(array(
            'event' => 'Purchase',
            'params' => array(
                'content_ids' => $pixel_ids,
                'content_type' => 'product',
                'num_items' => 1,
                'currency' => strtoupper((string)$pixel_currency),
                'value' => round($pixel_value, 2),
            ),
        )));
        $this->session->set_flashdata('success', 'Payment secured. Your order is being fulfilled.');
        redirect('dashboard/marketplace/orders/'.$order->public_id);
    }

    /**
     * The double-click key for one purchase attempt, or null when the client
     * did not supply a token to deduplicate against.
     */
    private function purchase_key() {
        $token = trim((string)$this->input->post('form_token', true));
        if ($token === '') return null;
        return 'marketplace:'.$this->current_user->id.':'.substr(sha1($token), 0, 32);
    }

    public function orders() {
        // Filter chips: only a status the vocabulary actually knows is
        // honoured — anything else falls back to the full list rather than
        // silently rendering an empty page the buyer cannot explain.
        $known = array('PENDING', 'PAID', 'ON_HOLD', 'DELIVERED', 'DISPUTED',
                       'COMPLETED', 'REFUNDED', 'PARTIALLY_REFUNDED', 'CANCELLED');
        $status = strtoupper((string) $this->input->get('status', true));
        if (!in_array($status, $known, true)) $status = null;
        $this->view('orders', 'Marketplace orders', array(
            'orders' => $this->Marketplace_order_model->for_user($this->current_user->id, 50, 0, $status),
            'filter_status' => $status,
            'known_statuses' => $known,
        ));
    }

    /**
     * The buyer's receipt: printable purchase order with the PO number, the
     * money split and the status axes side by side. No PDF engine exists in
     * this stack (and none may be added casually), so the page is plain
     * HTML with a print button — the browser's own "Save as PDF" is the
     * download path, exactly as on the rest of the dashboard.
     */
    public function receipt($public_id) {
        $order = $this->owned_order($public_id);
        $shipment = $this->Shop_order_shipment_model->for_order($order->id);
        $digital = $this->Digital_delivery_model->for_order($order->id);
        $this->view('receipt', 'Purchase receipt', array(
            'order' => $order,
            'events' => $this->Marketplace_order_model->events($order->id),
            'payment_status' => Marketplace_order_model::payment_status($order),
            'fulfilment_status' => Marketplace_order_model::fulfilment_status($order, $shipment, $digital),
        ));
    }

    public function order($public_id) {
        $order = $this->owned_order($public_id);
        $this->render_order($order, null);
    }

    public function reveal($public_id) {
        $this->post_only();
        $this->owned_order($public_id);
        $res = $this->marketplaceservice->reveal($this->current_user, $public_id, false);
        if (empty($res['ok'])) {
            $this->session->set_flashdata('error', $res['error']);
            return redirect('dashboard/marketplace/orders/'.$public_id);
        }
        // Never flash delivery plaintext into the session. It exists for this
        // one audited response only.
        $this->render_order($this->Marketplace_order_model->detail_public($public_id), $res['delivery']);
    }

    public function accept($public_id) {
        $this->post_only();
        $res = $this->marketplaceservice->accept($this->current_user, $public_id);
        $this->flash_result($res, 'Order completed.');
        redirect('dashboard/marketplace/orders/'.$public_id);
    }

    public function dispute($public_id) {
        $this->post_only();
        $res = $this->marketplaceservice->dispute(
            $this->current_user, $public_id, $this->input->post('reason', true)
        );
        $this->flash_result($res, 'Dispute opened. Escrow will not auto-release while it is reviewed.');
        redirect('dashboard/marketplace/orders/'.$public_id);
    }

    /* ------------------------------ helpers ----------------------------- */

    /** Buyers only ever see orders they bought. */
    private function owned_order($public_id) {
        $order = $this->Marketplace_order_model->detail_public($public_id);
        if (!$order || (int)$order->buyer_id !== (int)$this->current_user->id) show_404();
        return $order;
    }

    private function render_order($order, $plain) {
        $shipment = $this->Shop_order_shipment_model->for_order($order->id);
        $digital = $this->Digital_delivery_model->for_order($order->id);
        $events = $this->Marketplace_order_model->events($order->id);
        // The reason the order is frozen, taken from the hold event itself —
        // the timeline already carries it, this just surfaces it as an alert.
        $hold_reason = null;
        if ($order->status === 'ON_HOLD') {
            for ($i = count($events) - 1; $i >= 0; $i--) {
                if ($events[$i]->to_status === 'ON_HOLD') { $hold_reason = $events[$i]->note; break; }
            }
        }
        $this->view('order', 'Marketplace order', array(
            'order' => $order,
            'shipment' => $shipment,
            'events' => $events,
            // The digital delivery granted at payment time, so the buyer sees
            // their download (or the external vendor link) on the page the
            // checkout lands on — not only after a trip through My Downloads.
            'digital' => $digital,
            // Three axes, never one: what the money is doing, what the order
            // is doing, what the goods are doing.
            'payment_status' => Marketplace_order_model::payment_status($order),
            'fulfilment_status' => Marketplace_order_model::fulfilment_status($order, $shipment, $digital),
            'hold_reason' => $hold_reason,
            'plain' => $plain,
            'is_buyer' => true,
        ));
    }

    private function post_only() {
        if ($this->input->method() !== 'post') show_404();
    }

    private function flash_result(array $res, $success) {
        $this->session->set_flashdata(empty($res['ok']) ? 'error' : 'success',
            empty($res['ok']) ? $res['error'] : $success);
    }

    private function view($view, $title, array $data) {
        $this->load->view('layouts/app', array_merge(array(
            'title' => $title,
            'nav_active' => 'dashboard/marketplace',
            'content_view' => 'dashboard/marketplace/'.$view,
            'current_user' => $this->current_user,
            'permissions' => $this->auth->permissions(),
        ), $data));
    }
}
