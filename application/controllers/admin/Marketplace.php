<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Admin marketplace — the platform IS the seller, and there are no vendors.
 *
 * Staff with marketplace.manage post, price, promote, feature, categorise,
 * publish/unpublish and fulfil the storefront's listings from here.
 * Escrow reveal and resolution remain separate, sharper permissions.
 * Every mutation in this controller is permission-gated and POST-only.
 */
class Marketplace extends Admin_Controller {
    const PER_PAGE = 25;

    public function __construct() {
        parent::__construct();
        $this->require_perm('marketplace.view');
        $this->load->library(array('MarketplaceService', 'MediaService'));
        $this->load->model(array(
            'Marketplace_listing_model',
            'Marketplace_order_model', 'Marketplace_category_model', 'Shop_order_shipment_model', 'Audit_log_model', 'Currency_model',
            'Digital_delivery_model'
        ));
    }

    public function index() {
        $tab = strtolower((string)$this->input->get('tab', true));
        if (!in_array($tab, array('orders', 'listings', 'analytics', 'checkout-intents'), true)) $tab = 'orders';
        $page = max(1, (int)$this->input->get('page'));
        $filters = array(
            'status' => strtoupper((string)$this->input->get('status', true)),
            'payment' => strtoupper((string)$this->input->get('payment', true)),
            'manual_status' => strtoupper((string)$this->input->get('manual_status', true)),
            'execution' => strtoupper((string)$this->input->get('execution', true)),
            'search' => $this->input->get('q', true),
            'product_type' => strtoupper((string)$this->input->get('product_type', true)),
            'date_from' => $this->valid_order_date($this->input->get('date_from', true)),
            'date_to' => $this->valid_order_date($this->input->get('date_to', true)),
        );
        if (!in_array($filters['payment'], array('', 'PENDING', 'PAID', 'FAILED', 'REFUNDED', 'PARTIALLY_REFUNDED', 'UNKNOWN'), true)) {
            $filters['payment'] = '';
        }
        if (!in_array($filters['execution'], array('', 'NOT_ATTEMPTED', 'PROCESSING', 'REVIEW', 'NOT_SUPPORTED', 'COMPLETED'), true)) $filters['execution'] = '';
        $offset = ($page - 1) * self::PER_PAGE;
        $rows = array(); $total = 0; $analytics = null;
        if ($tab === 'listings') {
            $rows = $this->Marketplace_listing_model->admin_search($filters, self::PER_PAGE, $offset);
            $total = $this->Marketplace_listing_model->admin_count($filters);
        } elseif ($tab === 'checkout-intents') {
            $this->load->model('Shop_checkout_intent_model');
            $rows = $this->Shop_checkout_intent_model->admin_search($filters, self::PER_PAGE, $offset);
            $total = $this->Shop_checkout_intent_model->admin_count($filters);
        } elseif ($tab === 'analytics') {
            $analytics = $this->analytics();
        } else {
            $rows = $this->Marketplace_order_model->admin_search($filters, self::PER_PAGE, $offset);
            $total = $this->Marketplace_order_model->admin_count($filters);
        }
        $this->view('index', 'Marketplace operations', array(
            'tab' => $tab, 'rows' => $rows, 'total' => $total,
            'analytics' => $analytics,
            'can_manage' => $this->auth->can('marketplace.manage'),
            'listing_deletion_ready' => $tab !== 'listings' || $this->Marketplace_listing_model->deletion_schema_ready(),
            'page' => $page, 'per_page' => self::PER_PAGE, 'filters' => $filters,
        ));
    }

    /** Checkout evidence is not an order and cannot initiate a purchase. */
    public function checkout_intent($public_id) {
        $this->load->model('Shop_checkout_intent_model');
        $this->load->library('EncryptionService');
        $row = $this->Shop_checkout_intent_model->admin_find($public_id);
        if (!$row) show_404();
        $plain = $this->encryptionservice->open($row->snapshot_encrypted);
        $snapshot = is_string($plain) && $this->encryptionservice->checkout_snapshot_matches($plain, (string)$row->snapshot_hash)
            ? json_decode($plain, true) : null;
        if (!is_array($snapshot)) {
            log_message('error', 'Shop checkout intent evidence could not be decrypted or verified: '.$row->public_id);
            $snapshot = null;
        }
        $this->view('checkout_intent', 'Checkout evidence', array('intent' => $row, 'snapshot' => $snapshot,
            'evidence' => $this->Shop_checkout_intent_model->reconciliation_evidence($row),
            'can_view_payments' => $this->auth->can('payments.view')));
    }

    /* ------------------------- listings (sell) -------------------------- */

    /** GET create/edit form. */
    public function listing_form($public_id = null) {
        $this->require_perm('marketplace.manage');
        $listing = null;
        $digital_product = null;
        $physical_product = null;
        $listing_images = array();
        if ($public_id !== null) {
            $listing = $this->Marketplace_listing_model->find_public($public_id, false);
            if (!$listing) show_404();
            $this->load->model('Marketplace_listing_image_model');
            $listing_images = $this->Marketplace_listing_image_model->for_listing($listing->id);
            // Backward compat: legacy single-image listings with no image rows.
            if (empty($listing_images) && !empty($listing->image)) {
                $listing_images = array((object)array('id' => 0, 'storage_key' => $listing->image, 'sort_order' => 0, 'legacy' => true));
            }
            if (strtoupper((string)$listing->product_type) === 'DIGITAL') {
                $this->load->model('Digital_product_model');
                $digital_product = $this->Digital_product_model->for_listing($listing->id);
            } elseif (strtoupper((string)$listing->product_type) === 'PHYSICAL') {
                $this->load->model('Physical_product_model');
                $physical_product = $this->Physical_product_model->for_listing($listing->id);
            }
        }
        $this->view('listing_form', $listing ? 'Edit listing' : 'New listing', array(
            'listing' => $listing,
            'listing_images' => $listing_images,
            'categories' => $this->Marketplace_category_model->active(),
            'digital_product' => $digital_product,
            'physical_product' => $physical_product,
            'currencies' => $this->Currency_model->active(),
        ));
    }

    /** POST /admin/marketplace/listings/:id/physical — save SKU, weight and dimensions. */
    public function physical_details($public_id) {
        $this->post_only();
        $this->require_perm('marketplace.manage');

        $listing = $this->Marketplace_listing_model->find_public($public_id, false);
        if (!$listing) show_404();
        if (strtoupper((string)$listing->product_type) !== 'PHYSICAL') {
            $this->session->set_flashdata('error', 'Only physical listings have shipping details.');
            return redirect('admin/marketplace/listings/'.$public_id.'/edit');
        }

        $sku = trim((string)$this->input->post('sku', true));
        if ($sku === '' || mb_strlen($sku) > 64) {
            $this->session->set_flashdata('error', 'SKU is required (max 64 characters).');
            return redirect('admin/marketplace/listings/'.$public_id.'/edit');
        }

        $this->load->model('Physical_product_model');
        $existing_sku = $this->Physical_product_model->find_by_sku($sku);
        if ($existing_sku && (int)$existing_sku->listing_id !== (int)$listing->id) {
            $this->session->set_flashdata('error', 'That SKU is already used by another listing.');
            return redirect('admin/marketplace/listings/'.$public_id.'/edit');
        }

        $to_int_or_null = function ($v) {
            $v = trim((string)$v);
            if ($v === '') return null;
            if (!preg_match('/^[0-9]+$/', $v) || (int)$v > 4294967295) return false;
            return (int)$v;
        };
        $to_dec_or_null = function ($v) {
            $v = trim((string)$v);
            if ($v === '') return null;
            if (!preg_match('/^[0-9]+(?:\.[0-9]{1,2})?$/', $v)) return false;
            $parts = explode('.', $v, 2);
            if (strlen(ltrim($parts[0], '0')) > 6) return false;
            return number_format((float)$v, 2, '.', '');
        };
        $weight = $to_int_or_null($this->input->post('weight_grams', true));
        $length = $to_dec_or_null($this->input->post('length_cm', true));
        $width = $to_dec_or_null($this->input->post('width_cm', true));
        $height = $to_dec_or_null($this->input->post('height_cm', true));
        if ($weight === false || $length === false || $width === false || $height === false) {
            $this->session->set_flashdata('error', 'Weight and dimensions must be non-negative numbers with at most two decimals.');
            return redirect('admin/marketplace/listings/'.$public_id.'/edit');
        }

        $before = $this->Physical_product_model->for_listing($listing->id);
        $this->Physical_product_model->upsert_for_listing($listing->id, array(
            'sku'               => $sku,
            'weight_grams'      => $weight,
            'length_cm'          => $length,
            'width_cm'           => $width,
            'height_cm'          => $height,
            // New physical items always ship. Preserve legacy non-shipping
            // rows: changing this flag can reclassify their existing orders.
            'requires_shipping' => $before ? (int)$before->requires_shipping : 1,
        ));

        $this->Audit_log_model->record(
            $this->current_user->id, 'marketplace.listing.physical_details_saved', 'marketplace_listing', $public_id,
            $before ? array('sku' => $before->sku) : null, array('sku' => $sku),
            $this->input->ip_address(), $this->input->user_agent(), $this->request_id
        );

        $this->session->set_flashdata('success', 'Shipping details saved.');
        redirect('admin/marketplace/listings/'.$public_id.'/edit');
    }

    /** POST /admin/marketplace/listings/:id/digital-file — attach/replace the downloadable file. */
    public function digital_file($public_id) {
        $this->post_only();
        $this->require_perm('marketplace.manage');

        $listing = $this->Marketplace_listing_model->find_public($public_id, false);
        if (!$listing) show_404();
        if (strtoupper((string)$listing->product_type) !== 'DIGITAL') {
            $this->session->set_flashdata('error', 'Only digital listings can have a downloadable file.');
            return redirect('admin/marketplace/listings/'.$public_id.'/edit');
        }
        if (empty($_FILES['file']['name'])) {
            $this->session->set_flashdata('error', 'Choose a file to upload.');
            return redirect('admin/marketplace/listings/'.$public_id.'/edit');
        }

        $this->load->library('ShopDeliveryService');
        $res = $this->shopdeliveryservice->attach_file($_FILES['file'], $listing->id);
        if (empty($res['ok'])) {
            $this->session->set_flashdata('error', $res['error']);
            return redirect('admin/marketplace/listings/'.$public_id.'/edit');
        }

        $this->load->model('Digital_product_model');
        // A completely absent field and an explicitly empty one must both
        // mean "unlimited" — CI3's post() returns NULL for a missing key,
        // and NULL !== '' evaluates true, so checking only against '' here
        // previously defaulted every upload with no download_limit field at
        // all to a limit of 1 instead of leaving it unlimited.
        // The external download link (if any) is intentionally preserved so the
        // vendor can keep/edit it at any time.
        $limit_raw = $this->input->post('download_limit', true);
        $this->Digital_product_model->update_fields($res['digital_product_id'], array(
            'download_limit' => ($limit_raw !== null && $limit_raw !== '')
                ? max(1, (int)$limit_raw) : null,
            'link_ttl_hours' => max(1, (int)($this->input->post('link_ttl_hours', true) ?: 168)),
        ));

        $this->Audit_log_model->record(
            $this->current_user->id, 'marketplace.listing.digital_file_uploaded', 'marketplace_listing', $public_id,
            null, array('filename' => $_FILES['file']['name']),
            $this->input->ip_address(), $this->input->user_agent(), $this->request_id
        );

        $this->session->set_flashdata('success', 'File uploaded. It will be delivered automatically on the next purchase.');
        redirect('admin/marketplace/listings/'.$public_id.'/edit');
    }

    /** POST /admin/marketplace/listings/:id/digital-link — set an external download link (e.g. Google Drive). */
    public function digital_link($public_id) {
        $this->post_only();
        $this->require_perm('marketplace.manage');

        $listing = $this->Marketplace_listing_model->find_public($public_id, false);
        if (!$listing) show_404();
        if (strtoupper((string)$listing->product_type) !== 'DIGITAL') {
            $this->session->set_flashdata('error', 'Only digital listings can have a download link.');
            return redirect('admin/marketplace/listings/'.$public_id.'/edit');
        }

        $this->load->library('ShopDeliveryService');
        $limit_raw = $this->input->post('download_limit', true);
        $raw_url = trim((string)$this->input->post('download_url')); // validated as http(s) URL below/in service
        $res = $this->shopdeliveryservice->set_external_link(
            $listing->id,
            $raw_url,
            ($limit_raw !== null && $limit_raw !== '') ? (int)$limit_raw : null,
            (int)($this->input->post('link_ttl_hours', true) ?: 168)
        );
        if (empty($res['ok'])) {
            $this->session->set_flashdata('error', $res['error']);
            return redirect('admin/marketplace/listings/'.$public_id.'/edit');
        }

        $safe_url = mb_substr($raw_url, 0, 2048);
        $cleared = !empty($res['cleared']);
        $this->Audit_log_model->record(
            $this->current_user->id, $cleared ? 'marketplace.listing.digital_link_cleared' : 'marketplace.listing.digital_link_saved', 'marketplace_listing', $public_id,
            null, array('download_url' => $cleared ? null : $safe_url),
            $this->input->ip_address(), $this->input->user_agent(), $this->request_id
        );

        $this->session->set_flashdata('success', $cleared
            ? 'External download link removed.'
            : 'Download link saved. It will be delivered automatically on the next purchase.');
        redirect('admin/marketplace/listings/'.$public_id.'/edit');
    }

    /** POST create/update. Price and ownership are server-side throughout. */
    public function save_listing($public_id = null) {
        $this->post_only();
        $this->require_perm('marketplace.manage');

        // Optional shelf images — sniffed, re-named and polyglot-proofed by
        // MediaService; uploader filenames are never trusted.
        $new_images = array();
        $uploads = $this->collect_uploads('images');
        // Backward compat: legacy single-file field name.
        if (empty($uploads) && !empty($_FILES['image']['name'])) {
            $uploads = array($_FILES['image']);
        }
        foreach ($uploads as $file) {
            $up = $this->mediaservice->store($file, 'marketplace', $this->current_user->id);
            if (empty($up['ok'])) {
                $this->session->set_flashdata('error', $up['error']);
                return redirect($public_id
                    ? 'admin/marketplace/listings/'.$public_id.'/edit'
                    : 'admin/marketplace/listings/new');
            }
            $new_images[] = $up['media']->storage_key;
        }

        $remove_image_ids = $this->input->post('remove_image_ids');
        $remove_image_ids = is_array($remove_image_ids) ? array_values(array_filter(array_map('intval', $remove_image_ids))) : array();

        $res = $this->marketplaceservice->save_listing($this->current_user, array(
            'title' => $this->input->post('title', true),
            'category' => $this->input->post('category', true),
            // Raw HTML allowed (rich editor). Sanitized server-side in MarketplaceService.
            'description' => $this->input->post('description'),
            'price' => $this->input->post('price', true),
            'promo_price' => $this->input->post('promo_price', true),
            'currency' => $this->input->post('currency', true),
            'stock' => $this->input->post('stock', true),
            'delivery_days' => $this->input->post('delivery_days', true),
            'product_type' => $this->input->post('product_type', true),
            'initial_status' => $this->input->post('initial_status', true),
            'sku' => $this->input->post('sku', true),
            'weight_grams' => $this->input->post('weight_grams', true),
            'length_cm' => $this->input->post('length_cm', true),
            'width_cm' => $this->input->post('width_cm', true),
            'height_cm' => $this->input->post('height_cm', true),
            'is_featured' => (bool)$this->input->post('is_featured'),
            'new_images' => $new_images,
            'remove_image_ids' => $remove_image_ids,
        ), $public_id);
        if (!$public_id && !empty($res['ok']) && strtoupper((string)$res['listing']->product_type) === 'PHYSICAL') {
            $this->session->set_flashdata('success', strtoupper((string)$res['listing']->status) === 'PAUSED'
                ? 'Physical product saved as paused. Publish it when ready.'
                : 'Physical product saved with its shipping details.');
            return redirect('admin/marketplace/listings/'.$res['listing']->public_id.'/edit');
        }
        $this->flash_result($res, 'Listing saved to the storefront.');
        redirect('admin/marketplace?tab=listings');
    }

    /** JSON image upload for the listing description rich editor. */
    public function upload_description_image() {
        $this->post_only();
        $this->require_perm('marketplace.manage');

        $file = isset($_FILES['file']) ? $_FILES['file'] : array();
        $res  = $this->mediaservice->store($file, 'marketplace', $this->current_user->id);
        if (empty($res['ok'])) {
            return $this->output->set_content_type('application/json')
                ->set_status_header(400)
                ->set_output(json_encode(array('ok' => false, 'error' => $res['error'])));
        }

        $url = base_url($res['media']->storage_key);
        $this->audit('media.uploaded', $res['media']->id, null, array(
            'storage_key' => $res['media']->storage_key,
            'purpose'     => 'marketplace',
            'context'     => 'listing_description',
        ));

        return $this->output->set_content_type('application/json')
            ->set_output(json_encode(array('ok' => true, 'url' => $url)));
    }

    /** Publish / unpublish / archive any platform listing. */
    public function listing_status($public_id) {
        $this->post_only();
        $this->require_perm('marketplace.manage');
        $res = $this->marketplaceservice->moderate_listing(
            $public_id, $this->input->post('status', true), $this->current_user->id,
            $this->input->post('note', true)
        );
        $this->flash_result($res, 'Listing updated.');
        redirect('admin/marketplace?tab=listings');
    }

    /** POST-only soft deletion retains historical orders and deliveries. */
    public function delete_listing($public_id) {
        $this->post_only();
        $this->require_perm('marketplace.manage');
        $res = $this->marketplaceservice->delete_listing($public_id, $this->current_user->id);
        $this->flash_result($res, 'Listing deleted. Existing orders are retained.');
        redirect('admin/marketplace?tab=listings');
    }

    /** POST /admin/marketplace/listings/:id/feature — toggle the featured shelf. */
    public function listing_feature($public_id) {
        $this->post_only();
        $this->require_perm('marketplace.manage');
        $featured = $this->input->post('featured', true) === '1';
        $res = $this->marketplaceservice->set_featured($public_id, $featured, $this->current_user->id);
        $this->flash_result($res, $featured ? 'Listing featured.' : 'Listing unfeatured.');
        redirect('admin/marketplace?tab=listings');
    }

    /** POST /admin/marketplace/listings/bulk — apply one action to many checked rows. */
    public function listings_bulk() {
        $this->post_only();
        $this->require_perm('marketplace.manage');
        $ids = $this->input->post('listing_ids');
        $ids = is_array($ids) ? array_map('strval', $ids) : array();
        $action = (string)$this->input->post('bulk_action', true);
        if (!$ids) {
            $this->session->set_flashdata('error', 'Select at least one listing first.');
            return redirect('admin/marketplace?tab=listings');
        }
        $res = $this->marketplaceservice->bulk_listing_action($ids, $action, $this->current_user->id);
        if (empty($res['ok'])) {
            $this->session->set_flashdata('error', $res['error'] ?? 'Could not apply that action.');
        } else {
            $msg = $res['applied'].' listing(s) updated.';
            if (!empty($res['failed'])) $msg .= ' '.count($res['failed']).' failed.';
            $this->session->set_flashdata(empty($res['failed']) ? 'success' : 'warning', $msg);
        }
        redirect('admin/marketplace?tab=listings');
    }

    /**
     * Normalize a (possibly multiple) file upload field into a list of
     * single-file arrays that MediaService::store() understands.
     */
    private function collect_uploads($field) {
        if (empty($_FILES[$field])) return array();
        $f = $_FILES[$field];
        if (!is_array($f['name'])) {
            return ($f['name'] !== '' && $f['name'] !== null) ? array($f) : array();
        }
        $out = array();
        $count = count($f['name']);
        for ($i = 0; $i < $count; $i++) {
            $name = $f['name'][$i];
            if ($name === '' || $name === null) continue;
            $out[] = array(
                'name'     => $name,
                'type'     => isset($f['type'][$i]) ? $f['type'][$i] : '',
                'tmp_name' => isset($f['tmp_name'][$i]) ? $f['tmp_name'][$i] : '',
                'error'    => isset($f['error'][$i]) ? $f['error'][$i] : UPLOAD_ERR_NO_FILE,
                'size'     => isset($f['size'][$i]) ? $f['size'][$i] : 0,
            );
        }
        return $out;
    }

    /* -------------------------- categories ------------------------------ */

    public function categories() {
        $this->require_perm('marketplace.manage');
        $this->view('categories', 'Marketplace categories', array(
            'categories' => $this->Marketplace_category_model->all(),
        ));
    }

    public function save_category($public_id = null) {
        $this->post_only();
        $this->require_perm('marketplace.manage');
        $name = trim((string)$this->input->post('name', true));
        $slug = strtoupper(trim((string)$this->input->post('slug', true)));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 80
            || !Marketplace_category_model::valid_slug($slug)) {
            $this->session->set_flashdata('error', 'Give a 2–80 character name and an A–Z/0–9 slug.');
            return redirect('admin/marketplace/categories');
        }
        if ($public_id !== null) {
            $cat = $this->Marketplace_category_model->find_public($public_id);
            if (!$cat) show_404();
            $dupe = $this->Marketplace_category_model->find_active($slug);
            if ($dupe && (int)$dupe->id !== (int)$cat->id) {
                $this->session->set_flashdata('error', 'That slug is already in use.');
                return redirect('admin/marketplace/categories');
            }
            $this->Marketplace_category_model->update_fields($cat->id, array(
                'name' => $name, 'slug' => $slug,
            ));
            $this->audit('marketplace.category.update', $cat->id, null, array('name' => $name, 'slug' => $slug));
        } else {
            if ($this->Marketplace_category_model->find_active($slug)) {
                $this->session->set_flashdata('error', 'That slug is already in use.');
                return redirect('admin/marketplace/categories');
            }
            $id = $this->Marketplace_category_model->create(array(
                'public_id' => marvy_public_id(),
                'name' => $name, 'slug' => $slug, 'status' => 'ACTIVE',
                'sort_order' => (int)$this->input->post('sort_order', true),
                'created_at' => gmdate('Y-m-d H:i:s'),
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ));
            $this->audit('marketplace.category.create', $id, null, array('name' => $name, 'slug' => $slug));
        }
        $this->session->set_flashdata('success', 'Category saved.');
        redirect('admin/marketplace/categories');
    }

    public function category_status($public_id) {
        $this->post_only();
        $this->require_perm('marketplace.manage');
        $cat = $this->Marketplace_category_model->find_public($public_id);
        if (!$cat) show_404();
        $status = strtoupper((string)$this->input->post('status', true));
        if (!in_array($status, array('ACTIVE', 'ARCHIVED'), true)) show_404();
        $this->Marketplace_category_model->update_fields($cat->id, array('status' => $status));
        $this->audit('marketplace.category.status', $cat->id, array('status' => $cat->status), array('status' => $status));
        $this->session->set_flashdata('success', 'Category updated.');
        redirect('admin/marketplace/categories');
    }

    /* ------------------------- orders / escrow --------------------------- */

    public function order($public_id) {
        $order = $this->Marketplace_order_model->detail_public($public_id);
        if (!$order) show_404();
        $this->render_order($order, null);
    }

    /** Fulfil an order on the platform's behalf (any operator with manage). */
    public function deliver($public_id) {
        $this->post_only();
        $this->require_perm('marketplace.manage');
        $order = $this->Marketplace_order_model->find_public($public_id);
        if ($order && ($shipment = $this->Shop_order_shipment_model->for_order($order->id))) {
            $this->session->set_flashdata('error', 'Physical orders are managed from their shipment record.');
            return redirect('admin/shop/shipments/'.$shipment->public_id);
        }
        $res = $this->marketplaceservice->deliver(
            $this->current_user, $public_id, $this->input->post('delivery', false), true
        );
        $this->flash_result($res, 'Delivery submitted securely.');
        redirect('admin/marketplace/orders/'.$public_id);
    }

    /** Retry an existing paid digital order without any payment or new order. */
    public function retry_digital($public_id) {
        $this->post_only();
        $this->require_perm('marketplace.manage');
        $this->load->library('ShopDeliveryService');
        $res = $this->shopdeliveryservice->retry_paid_delivery($public_id, $this->current_user->id,
            $this->input->post('reason', true), $this->request_id);
        $this->flash_result($res, empty($res['created']) ? 'Access already exists; no duplicate was created.' : 'Digital access granted; no new payment was taken.');
        redirect('admin/marketplace/orders/'.$public_id);
    }

    public function reveal($public_id) {
        $this->post_only();
        $this->require_perm('marketplace.reveal');
        $res = $this->marketplaceservice->reveal($this->current_user, $public_id, true);
        if (empty($res['ok'])) {
            $this->session->set_flashdata('error', $res['error']);
            return redirect('admin/marketplace/orders/'.$public_id);
        }
        $this->render_order($this->Marketplace_order_model->detail_public($public_id), $res['delivery']);
    }

    /**
     * Place a paid or delivered order on hold — the admin's own review
     * freeze. Backed by marketplace.manage (it is an operations action, not
     * an escrow resolution), POST-only, reason mandatory, audited by the
     * service, and it never touches the payment.
     */
    public function hold($public_id) {
        $this->post_only();
        $this->require_perm('marketplace.manage');
        $order = $this->Marketplace_order_model->find_public($public_id);
        if (!$order) show_404();
        $res = $this->marketplaceservice->hold(
            $order, $this->current_user->id, $this->input->post('reason', true)
        );
        $this->flash_result($res, 'Order placed on hold.');
        redirect('admin/marketplace/orders/'.$public_id);
    }

    /** Let a held order continue from where it was frozen. */
    public function release_hold($public_id) {
        $this->post_only();
        $this->require_perm('marketplace.manage');
        $order = $this->Marketplace_order_model->find_public($public_id);
        if (!$order) show_404();
        $res = $this->marketplaceservice->release_hold(
            $order, $this->current_user->id, $this->input->post('note', true)
        );
        $this->flash_result($res, 'Hold released; the order continues.');
        redirect('admin/marketplace/orders/'.$public_id);
    }

    public function manual_status($public_id) {
        $this->post_only();
        if (!$this->current_user || $this->current_user->role !== 'SUPER_ADMIN') show_error('Forbidden — Super Admin only', 403);
        $this->load->library('ShopOrderStatusOverrideService');
        $res = $this->shoporderstatusoverrideservice->change(
            $this->current_user->id, $public_id, $this->input->post('manual_status', true),
            $this->input->post('reason', true), $this->input->post('confirm', true),
            $this->input->post('expected_status', true), function_exists('marvy_request_id') ? marvy_request_id() : null
        );
        $this->flash_result($res, 'Manual classification saved. Payment and fulfilment were not changed.');
        redirect('admin/marketplace/orders/'.$public_id);
    }

    public function resolve($public_id) {
        $this->post_only();
        $this->require_perm('marketplace.resolve');
        $order = $this->Marketplace_order_model->find_public($public_id);
        if (!$order) show_404();
        $resolution = strtoupper((string)$this->input->post('resolution', true));
        $reason = $this->input->post('reason', true);
        if ($resolution === 'RELEASE') {
            $res = $this->marketplaceservice->release($order, 'ADMIN', $this->current_user->id);
            $success = 'Sale completed; escrow closed in the platform favour.';
        } elseif ($resolution === 'REFUND') {
            $res = $this->marketplaceservice->refund($order, $this->current_user->id, $reason);
            $success = 'Buyer refunded from escrow.';
        } elseif ($resolution === 'PARTIAL_REFUND') {
            // A part refund needs an amount, and the amount is the whole
            // decision: two dead keys out of five is not the same as a
            // goodwill discount, and only a human knows which this is.
            $res = $this->marketplaceservice->refund_partial(
                $order, (string)$this->input->post('amount', true), $this->current_user->id,
                $reason, (int)$this->input->post('restock', true)
            );
            $success = empty($res['ok']) ? '' :
                'Refunded '.$res['refunded'].' to the buyer; '.$res['remaining'].' still in escrow.';
        } else {
            $res = array('ok' => false, 'error' => 'Choose a valid resolution.');
            $success = '';
        }
        $this->flash_result($res, $success);
        redirect('admin/marketplace/orders/'.$public_id);
    }

    public function moderate_listing($public_id) {
        $this->post_only();
        $this->require_perm('marketplace.moderate_listings');
        $res = $this->marketplaceservice->moderate_listing(
            $public_id, $this->input->post('status', true), $this->current_user->id,
            $this->input->post('note', true)
        );
        $this->flash_result($res, 'Listing moderation saved.');
        redirect('admin/marketplace?tab=listings');
    }

    /* ------------------------------ helpers ----------------------------- */

    private function audit($action, $resource_id, $before, $after) {
        $this->Audit_log_model->record(
            $this->current_user->id, $action, 'marketplace_category', (string)$resource_id,
            $before, $after,
            $this->input->ip_address(), $this->input->user_agent(),
            function_exists('marvy_request_id') ? marvy_request_id() : null
        );
    }

    private function analytics() {
        $db = $this->db;
        $by_status = $db->select('status, COUNT(*) AS n')->group_by('status')
            ->get('marketplace_orders')->result();
        $gmv = $db->select("COALESCE(SUM(gross_amount),0) AS gmv")->get('marketplace_orders')->row();
        $released = $db->select("COALESCE(SUM(gross_amount),0) AS v")
            ->where('status', 'COMPLETED')->get('marketplace_orders')->row();
        $top = $db->select('marketplace_listings.title, COUNT(*) AS n')
            ->from('marketplace_orders')
            ->join('marketplace_listings', 'marketplace_listings.id = marketplace_orders.listing_id', 'inner')
            ->group_by('marketplace_orders.listing_id')
            ->order_by('n', 'DESC')->limit(5)->get()->result();
        $listings = $db->select('status, COUNT(*) AS n')->group_by('status')
            ->get('marketplace_listings')->result();
        return array('by_status' => $by_status, 'gmv' => $gmv->gmv,
            'released' => $released->v, 'top_listings' => $top, 'listings' => $listings);
    }

    private function render_order($order, $plain) {
        $shipment = $this->Shop_order_shipment_model->for_order($order->id);
        $digital = $this->Digital_delivery_model->for_order($order->id);
        $events = $this->Marketplace_order_model->events($order->id);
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
            'manual_status_history' => $this->Marketplace_order_model->manual_status_history($order->id),
            'plain' => $plain,
            'payment_status' => Marketplace_order_model::payment_status($order),
            'fulfilment_status' => Marketplace_order_model::fulfilment_status($order, $shipment, $digital),
            'hold_reason' => $hold_reason,
            // What is still returnable, computed once by the service that
            // enforces the ceiling — the screen must never show a figure the
            // refund would refuse.
            'refundable' => $this->marketplaceservice->refundable($order),
            'can_manage' => $this->auth->can('marketplace.manage'),
        ));
    }

    /** Only accept exact calendar dates for indexed UTC date filters. */
    private function valid_order_date($input) {
        if (!is_string($input) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $input)) return '';
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $input, new DateTimeZone('UTC'));
        return $date && $date->format('Y-m-d') === $input ? $input : '';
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
            'nav_active' => 'admin/marketplace',
            'content_view' => 'admin/marketplace/'.$view,
            'current_user' => $this->current_user,
            'permissions' => $this->auth->permissions(),
        ), $data));
    }
}
