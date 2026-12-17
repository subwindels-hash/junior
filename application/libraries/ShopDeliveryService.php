<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * ShopDeliveryService — secure digital-file delivery for shop orders.
 *
 * Storage rule: an uploaded digital-product file lives under `storage/`,
 * outside the web root, exactly like every other private runtime file this
 * panel writes (see application/core/Env.php::writable_paths()). It is never
 * moved into `assets/` and never served by a direct URL — the only way to
 * reach the bytes is dashboard/Downloads::file(), which requires an
 * authenticated owner (or a signed, time-limited token for a redirect-style
 * link) and records the access.
 *
 * Fulfilment sequence once a marketplace order for a DIGITAL listing reaches
 * PAID (the same escrow state a license-key delivery already uses):
 *
 *   MarketplaceService::purchase() succeeds (order PAID)
 *     -> ShopDeliveryService::provision() creates ONE digital_deliveries row
 *        per unit-of-access the listing grants (a `digital_products` file
 *        attached to the listing) — never exposing the storage path itself,
 *        only a public_id the customer can ask to download through the
 *        audited endpoint.
 *
 * A gift-card-category listing does not go through this class at all: it
 * fulfils through the already-built GiftcardService, wired in
 * ShopCatalogueService::purchase_giftcard_listing().
 */
class ShopDeliveryService {

    /** Where uploaded digital-product files live, under the private storage/ root. */
    const DIR = 'digital_products';

    /** Sniffed MIME → the extension we store it under. Deliberately broader than images (MediaService's job). */
    const ALLOWED = array(
        'application/pdf' => 'pdf',
        'application/zip' => 'zip',
        'application/x-zip-compressed' => 'zip',
        'application/epub+zip' => 'epub',
        'text/plain' => 'txt',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'application/x-msdownload' => 'exe', // deliberately still name-randomised & never web-servable
        'application/octet-stream' => 'bin',
    );

    private $ci;

    public function __construct() {
        $this->ci =& get_instance();
        $this->ci->load->model(array('Digital_product_model', 'Digital_delivery_model', 'Marketplace_order_model'));
        $this->ci->load->library('SignedToken');
    }

    /** Largest digital-product upload, in bytes. */
    public function max_bytes() {
        return 200 * 1024 * 1024; // 200 MB
    }

    /** Only display/redirect well-formed HTTP(S) URLs with no embedded credentials. */
    public static function valid_external_url($url) {
        if (!is_string($url) || $url === '' || strlen($url) > 2048
            || preg_match('/[\x00-\x20\x7f\\\\]/', $url) || !filter_var($url, FILTER_VALIDATE_URL)) return false;
        $parts = parse_url($url);
        return is_array($parts) && in_array(strtolower((string)($parts['scheme'] ?? '')), array('http', 'https'), true)
            && !empty($parts['host']) && !isset($parts['user']) && !isset($parts['pass']);
    }

    /** Only the delivery owner with available access may see a direct URL. */
    public function external_url_for_display($delivery, $user_id) {
        if (!$delivery || (int)$user_id <= 0 || (int)$delivery->user_id !== (int)$user_id || (int)$delivery->revoked === 1
            || ($delivery->download_limit !== null && (int)$delivery->download_count >= (int)$delivery->download_limit)) return null;
        $url = (string)($delivery->download_url ?? '');
        return self::valid_external_url($url) ? $url : null;
    }

    /**
     * Attach an external download URL (e.g. a Google Drive share link) to a
     * DIGITAL listing. The link stays saved on the product so the vendor can
     * edit it at any time. If a stored file also exists, the external link
     * takes precedence as the delivery source.
     */
    public function set_external_link($listing_id, $url, $download_limit = null, $link_ttl_hours = 168) {
        $url = trim((string)$url);
        $existing = $this->ci->Digital_product_model->for_listing($listing_id);

        // Empty URL clears the external link (keeps any stored file/settings).
        if ($url === '') {
            if ($existing) {
                $this->ci->Digital_product_model->update_fields($existing->id, array(
                    'download_url' => null,
                    'download_limit' => ($download_limit !== null && $download_limit !== '') ? max(1, (int)$download_limit) : null,
                    'link_ttl_hours' => max(1, (int)$link_ttl_hours),
                ));
            }
            return array('ok' => true, 'digital_product_id' => $existing ? $existing->id : null, 'cleared' => true);
        }

        if (!self::valid_external_url($url)) {
            return array('ok' => false, 'error' => 'Enter a valid http or https download link without embedded credentials.');
        }

        $payload = array(
            'download_url' => $url,
            'download_limit' => ($download_limit !== null && $download_limit !== '') ? max(1, (int)$download_limit) : null,
            'link_ttl_hours' => max(1, (int)$link_ttl_hours),
        );

        if ($existing) {
            $this->ci->Digital_product_model->update_fields($existing->id, $payload);
            return array('ok' => true, 'digital_product_id' => $existing->id);
        }

        $payload['listing_id'] = (int)$listing_id;
        $payload['storage_key'] = null;
        $payload['original_filename'] = null;
        $payload['mime_type'] = null;
        $payload['size_bytes'] = null;
        $id = $this->ci->Digital_product_model->create($payload);
        return array('ok' => true, 'digital_product_id' => $id);
    }

    /**
     * Store an uploaded file for a DIGITAL listing. Same principles as
     * MediaService::store() (random name, sniffed type, extension chosen by
     * us) but writing under the private storage/ directory instead of
     * assets/, because this file must never be reachable by a guessed or
     * shared URL.
     */
    public function attach_file(array $file, $listing_id, $mover = null) {
        $err = $this->upload_error($file);
        if ($err !== null) return array('ok' => false, 'error' => $err);

        $size = (int)($file['size'] ?? 0);
        if ($size <= 0) return array('ok' => false, 'error' => 'That file is empty.');
        if ($size > $this->max_bytes()) {
            return array('ok' => false, 'error' => 'That file is larger than the '
                .number_format($this->max_bytes() / 1048576, 0).' MB limit.');
        }

        $mime = $this->sniff($file['tmp_name']);
        $ext = self::ALLOWED[$mime] ?? null;
        if ($ext === null) {
            // Fall back to the submitted extension for archive/document types
            // finfo cannot always distinguish (e.g. some .epub/.docx
            // variants); the byte content is still what gets stored, under a
            // random name, so this never lets a client choose what runs.
            $orig_ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
            $safe_exts = array('pdf','zip','epub','txt','doc','docx','xls','xlsx','jpg','jpeg','png','bin','psd','ai','fig','sketch');
            $ext = in_array($orig_ext, $safe_exts, true) ? $orig_ext : 'bin';
        }

        $dir = $this->dir();
        if (!is_dir($dir) && !@mkdir($dir, 0750, true)) {
            return array('ok' => false, 'error' => 'The storage directory could not be created.');
        }
        $name = bin2hex(random_bytes(20)).'.'.$ext;
        $dest = $dir.'/'.$name;
        $ok = $mover ? call_user_func($mover, $file['tmp_name'], $dest) : @move_uploaded_file($file['tmp_name'], $dest);
        if (!$ok) return array('ok' => false, 'error' => 'The file could not be saved.');
        @chmod($dest, 0640);

        $existing = $this->ci->Digital_product_model->for_listing($listing_id);
        $storage_key = self::DIR.'/'.$name;
        $original_name = mb_substr($this->clean_name((string)($file['name'] ?? $name)), 0, 255);

        if ($existing) {
            // Replacing a file: remove the old one from disk so nothing orphaned
            // accumulates, and existing digital_deliveries rows simply point at
            // the same digital_product_id — customers see the newest file.
            // The external download link (if any) is kept so the vendor can edit
            // it at any time; delivery prefers the external link when present.
            $this->delete_file($existing->storage_key);
            $this->ci->Digital_product_model->update_fields($existing->id, array(
                'storage_key' => $storage_key,
                'original_filename' => $original_name,
                'mime_type' => $mime,
                'size_bytes' => $size,
            ));
            return array('ok' => true, 'digital_product_id' => $existing->id);
        }

        $id = $this->ci->Digital_product_model->create(array(
            'listing_id' => (int)$listing_id,
            'storage_key' => $storage_key,
            'original_filename' => $original_name,
            'mime_type' => $mime,
            'size_bytes' => $size,
        ));
        return array('ok' => true, 'digital_product_id' => $id);
    }

    /**
     * Grant access for a PAID marketplace order of a digital listing. Called
     * right after MarketplaceService::purchase() succeeds for a listing that
     * has an attached digital_products file or external download link —
     * idempotent via the unique (order, product) key, so a retried/duplicate
     * purchase call never grants a second delivery row.
     */
    public function provision($order, $listing) {
        $product = $this->ci->Digital_product_model->for_listing($listing->id);
        $has_file = $product && !empty($product->storage_key);
        $has_link = $product && !empty($product->download_url);
        if (!$product || (!$has_file && !$has_link)) {
            return array('ok' => true, 'skipped' => 'no digital file or download link attached to this listing');
        }

        $existing = $this->ci->Digital_delivery_model->for_order_and_product($order->id, $product->id);
        if ($existing) return array('ok' => true, 'delivery' => $existing);

        $id = $this->ci->Digital_delivery_model->create(array(
            'marketplace_order_id' => $order->id,
            'digital_product_id'   => $product->id,
            'user_id'              => $order->buyer_id,
        ));

        if (!$id) return array('ok' => false, 'error' => 'Could not grant digital delivery.');
        $delivery = $this->ci->Digital_delivery_model->find_by_id($id);

        // Access granted — now the buyer has to learn about it. Both notices
        // fire exactly here, after the grant and before the return, so a
        // retried provision (duplicate webhook, replayed request) hits the
        // early-return above and neither duplicates nor re-notifies.
        $this->announce_delivery($order, $listing, $product, $delivery);

        return array('ok' => true, 'delivery_id' => $id);
    }

    /**
     * Staff recovery for an existing, wallet-paid digital marketplace order.
     * Never starts a payment or creates an order. Audit and the grant commit
     * together under the same order-row lock used by refunds.
     */
    public function retry_paid_delivery($order_public_id, $actor_id, $reason, $request_id = null) {
        $reason = trim((string)$reason);
        if ((int)$actor_id <= 0 || $reason === '' || mb_strlen($reason) > 500) {
            return array('ok' => false, 'error' => 'Enter a reason for the recovery (up to 500 characters).');
        }
        $this->ci->load->model(array('Marketplace_listing_model', 'Audit_log_model'));
        try {
            if (!$this->ci->db->trans_begin()) throw new ShopDeliveryRecoveryException('Could not begin recovery');
            $order = $this->ci->db->query('SELECT * FROM marketplace_orders WHERE public_id = ? FOR UPDATE', array((string)$order_public_id))->row();
            if (!$order || !in_array((string)$order->status, array('PAID', 'DELIVERED', 'COMPLETED'), true)) {
                throw new ShopDeliveryRecoveryException('Only an existing paid, non-held order can be recovered.');
            }
            $tx = $this->ci->db->where('id', (int)$order->service_transaction_id)->get('service_transactions')->row();
            if (!$tx || (int)$tx->user_id !== (int)$order->buyer_id || (int)$tx->service_id !== (int)$order->listing_id
                || $tx->service_domain !== 'MARKETPLACE' || $tx->service_type !== 'PURCHASE'
                || !in_array((string)$tx->status, array('PROCESSING', 'SUCCESSFUL'), true)
                || bccomp((string)$tx->amount, (string)$order->gross_amount, 8) !== 0
                || bccomp((string)$tx->amount, '0', 8) < 0
                || bccomp((string)($order->refunded_amount ?? '0'), '0', 8) > 0
                || (bccomp((string)$tx->amount, '0', 8) > 0 && empty($tx->wallet_transaction_id))) {
                throw new ShopDeliveryRecoveryException('The recorded order payment could not be confirmed; reconcile it before recovery.');
            }
            if (bccomp((string)$tx->amount, '0', 8) > 0) {
                $debit = $this->ci->db->where('id', (int)$tx->wallet_transaction_id)->get('wallet_transactions')->row();
                $wallet = $debit ? $this->ci->db->where('id', (int)$debit->wallet_id)->get('wallets')->row() : null;
                if (!$debit || !$wallet || (int)$wallet->user_id !== (int)$order->buyer_id
                    || $debit->type !== 'ORDER_CHARGE' || $debit->direction !== 'DEBIT'
                    || $debit->reference_type !== 'ServiceTransaction' || (string)$debit->reference_id !== (string)$tx->id) {
                    throw new ShopDeliveryRecoveryException('The recorded order debit could not be confirmed; reconcile it before recovery.');
                }
            }
            $listing = $this->ci->Marketplace_listing_model->find_id((int)$order->listing_id);
            if (!$listing || strtoupper((string)$listing->product_type) !== 'DIGITAL') {
                throw new ShopDeliveryRecoveryException('This is not a digital product order.');
            }
            $product = $this->ci->Digital_product_model->for_listing($listing->id);
            $url = $product ? trim((string)($product->download_url ?? '')) : '';
            $path = $product && !empty($product->storage_key) ? $this->path_for($product->storage_key) : null;
            if (!$product || ($url !== '' ? !self::valid_external_url($url) : (!$path || !is_file($path)))) {
                throw new ShopDeliveryRecoveryException('The digital file or download link is not available. Fix the product before retrying.');
            }
            $existing = $this->ci->Digital_delivery_model->for_order_and_product($order->id, $product->id);
            if ($existing && ((int)$existing->user_id !== (int)$order->buyer_id || (int)$existing->revoked === 1)) {
                throw new ShopDeliveryRecoveryException('Existing access is revoked or inconsistent; review it before making changes.');
            }
            $created = false;
            if (!$existing) {
                $id = $this->ci->Digital_delivery_model->create(array('marketplace_order_id' => (int)$order->id,
                    'digital_product_id' => (int)$product->id, 'user_id' => (int)$order->buyer_id));
                if (!$id) throw new ShopDeliveryRecoveryException('Could not grant digital access.');
                $existing = $this->ci->Digital_delivery_model->find_by_id($id);
                if (!$existing) throw new ShopDeliveryRecoveryException('Could not read digital access.');
                $created = true;
            }
            if (!$this->ci->Audit_log_model->record((int)$actor_id, 'shop.download.recovery', 'marketplace_order',
                (string)$order->public_id, null, array('reason' => $reason, 'created' => $created,
                    'delivery_id' => (string)$existing->public_id), null, null,
                $request_id === null ? null : mb_substr((string)$request_id, 0, 128))
                || !$this->ci->db->trans_status() || !$this->ci->db->trans_commit()) {
                throw new ShopDeliveryRecoveryException('Recovery could not be audited and committed.');
            }
            if ($created) $this->announce_delivery($order, $listing, $product, $existing);
            return array('ok' => true, 'created' => $created);
        } catch (Throwable $e) {
            try { $this->ci->db->trans_rollback(); } catch (Throwable $ignored) {}
            log_message('error', 'Digital delivery recovery failed.');
            return array('ok' => false, 'error' => $e instanceof ShopDeliveryRecoveryException ? $e->getMessage() : 'Digital delivery recovery is unavailable.');
        }
    }

    /**
     * Tell the buyer their file is ready — twice, by design.
     *
     *   - a row in their dashboard inbox, whose durable pointer is the My
     *     Downloads page (never a token link: tokens expire, the page is
     *     theirs forever), written through InboxService::deliver() with the
     *     order id as the dedupe source;
     *   - the shop.digital_ready email, queued through NotificationService
     *     like every other customer-facing mail, so retries, the mail-queue
     *     screen and the operator's editable template all apply.
     *
     * Never throws: the grant is already made, and a notification problem
     * must not turn a completed purchase into an error.
     */
    private function announce_delivery($order, $listing, $product, $delivery) {
        try {
            $buyer = $this->ci->db->where('id', (int) $order->buyer_id)->get('users')->row();
            if (!$buyer || empty($buyer->email)) return;

            $title    = (string) $listing->title;
            $order_no = (string) $order->public_id;
            $site     = function_exists('marvy_site_name') ? marvy_site_name() : 'Windels Social Panel';
            $downloads = site_url('dashboard/downloads');

            $this->ci->load->library('InboxService');
            $body = 'Your purchase "'.$title.'" is ready. Download it any time from My Downloads: '
                .$downloads.' — order #'.$order_no.'.';
            // Never put the vendor's bearer URL or a signed token in a durable
            // message. The authenticated page rechecks the delivery on access.
            if ($product && !empty($product->download_url) && $delivery
                && preg_match('/^[A-Za-z0-9]{26}$/D', (string)$delivery->public_id)) {
                $body .= "\n\nSecure download: ".site_url('dashboard/downloads/'.$delivery->public_id)
                    ."\nSign in to check your access and open the external download.";
            }
            $this->ci->inboxservice->deliver(
                'USER', (int) $order->buyer_id, $buyer->email,
                $site, $this->ci->inboxservice->admin_address(),
                'Your download is ready: '.$title, $body,
                'shopdlv:'.(int) $order->id
            );

            $this->ci->load->library('NotificationService');
            $this->ci->notificationservice->notify(
                (int) $order->buyer_id, 'shop.digital_ready',
                'Your download for order #'.$order_no.' is ready.',
                array('order' => $order_no),
                array('product' => $title, 'order_id' => $order_no)
            );
        } catch (Throwable $e) {
            log_message('error', 'shop delivery notice failed: '.$e->getMessage());
        }
    }

    /** Read a single delivery only for its purchaser; no token is issued. */
    public function delivery_for_user($public_id, $user_id) {
        if (!is_string($public_id) || !preg_match('/^[A-Za-z0-9]{26}$/D', $public_id) || (int)$user_id <= 0) return null;
        $delivery = $this->ci->Digital_delivery_model->find_public($public_id);
        return $delivery && (int)$delivery->user_id === (int)$user_id ? $delivery : null;
    }

    /** Every download this user currently has (My Downloads). */
    public function for_user($user_id, $limit = 100, $offset = 0) {
        return $this->ci->Digital_delivery_model->for_user($user_id, $limit, $offset);
    }

    /**
     * Issue a short-lived signed download token for one delivery. The token
     * itself never contains the storage path — only the delivery's public_id
     * — so nothing about the file layout is exposed even if the link leaks in
     * a referer header or browser history before it expires.
     */
    public function issue_link($delivery_public_id, $user_id) {
        $delivery = $this->ci->Digital_delivery_model->find_public($delivery_public_id);
        if (!$delivery || (int)$delivery->user_id !== (int)$user_id) {
            return array('ok' => false, 'error' => 'Download not found.', 'code' => 'NOT_FOUND');
        }
        if ((int)$delivery->revoked === 1) {
            return array('ok' => false, 'error' => 'This download has been revoked. Contact support.', 'code' => 'REVOKED');
        }
        if ($delivery->download_limit !== null && (int)$delivery->download_count >= (int)$delivery->download_limit) {
            return array('ok' => false, 'error' => 'The download limit for this item has been reached.', 'code' => 'LIMIT_REACHED');
        }
        $ttl_hours = max(1, (int)$delivery->link_ttl_hours);
        $token = $this->ci->signedtoken->issue($delivery->public_id, 'shop.download', $ttl_hours * 3600);
        return array('ok' => true, 'token' => $token, 'delivery' => $delivery);
    }

    /**
     * Verify a download token and stream the file (or redirect to an external
     * download link). Returns an error array rather than streaming/redirecting
     * on any failure — the caller (controller) decides how to render that.
     */
    public function resolve_download($token, $ip, $user_id) {
        $payload = $this->ci->signedtoken->verify($token, 'shop.download');
        if (!$payload) return array('ok' => false, 'error' => 'This download link is invalid or has expired.', 'code' => 'BAD_TOKEN');

        $delivery = $this->ci->Digital_delivery_model->find_public($payload['sub']);
        if (!$delivery || (int)$user_id <= 0 || (int)$delivery->user_id !== (int)$user_id) {
            return array('ok' => false, 'error' => 'Download not found.', 'code' => 'NOT_FOUND');
        }
        if ((int)$delivery->revoked === 1) {
            return array('ok' => false, 'error' => 'This download has been revoked.', 'code' => 'REVOKED');
        }
        if ($delivery->download_limit !== null && (int)$delivery->download_count >= (int)$delivery->download_limit) {
            return array('ok' => false, 'error' => 'The download limit for this item has been reached.', 'code' => 'LIMIT_REACHED');
        }

        // External download link (e.g. Google Drive): validate scheme, record
        // the access, then hand the URL back for a redirect. The signed token,
        // revocation and download-limit checks above still gate access.
        $download_url = isset($delivery->download_url) ? trim((string)$delivery->download_url) : '';
        $download_url_ok = self::valid_external_url($download_url);

        // External link takes precedence when set (vendor-managed, editable anytime).
        if ($download_url_ok) {
            $this->ci->Digital_delivery_model->record_download($delivery->id, $ip);
            return array('ok' => true, 'redirect_url' => $download_url, 'filename' => $delivery->original_filename);
        }
        if ($download_url !== '' && !$download_url_ok) {
            return array('ok' => false, 'error' => 'The download link for this item is invalid.', 'code' => 'BAD_LINK');
        }

        // Stored-file delivery.
        $path = $this->path_for($delivery->storage_key);
        if ($path !== null && is_file($path)) {
            $this->ci->Digital_delivery_model->record_download($delivery->id, $ip);
            return array('ok' => true, 'path' => $path, 'filename' => $delivery->original_filename, 'mime' => $delivery->mime_type);
        }

        return array('ok' => false, 'error' => 'The file for this download is no longer available.', 'code' => 'MISSING_FILE');
    }

    /**
     * Revoke every download granted by one order.
     *
     * Called when the money goes back. A refunded digital purchase used to
     * leave the file in the buyer's "My Downloads" indefinitely: they kept the
     * product *and* the payment, and nothing in the panel ever noticed. There
     * is no delivery to revoke for a physical order, so this is a no-op there.
     *
     * Never throws: it runs inside a refund, and a refund must not fail
     * because a download row would not update.
     *
     * @return int how many deliveries were revoked
     */
    public function revoke_for_order($order, $actor_id = null, $reason = 'Order refunded') {
        $revoked = 0;
        try {
            if (!$order || empty($order->id)) return 0;
            foreach ($this->ci->Digital_delivery_model->for_order($order->id) as $delivery) {
                if ((int)$delivery->revoked === 1) continue;
                $this->ci->Digital_delivery_model->revoke($delivery->id, $actor_id, $reason);
                $this->audit($actor_id, 'shop.download.revoked', $delivery->public_id,
                    array('reason' => $reason, 'order' => $order->public_id ?? null));
                $revoked++;
            }
        } catch (Throwable $e) {
            log_message('error', 'revoke_for_order failed: '.$e->getMessage());
        }
        return $revoked;
    }

    /** Admin: revoke a customer's access to a specific delivery. */
    public function revoke($delivery_public_id, $actor_id, $reason) {
        $delivery = $this->ci->Digital_delivery_model->find_public($delivery_public_id);
        if (!$delivery) return array('ok' => false, 'error' => 'Download not found.');
        $this->ci->Digital_delivery_model->revoke($delivery->id, $actor_id, $reason);
        $this->audit($actor_id, 'shop.download.revoked', $delivery_public_id, array('reason' => $reason));
        return array('ok' => true);
    }

    public function restore($delivery_public_id, $actor_id) {
        $delivery = $this->ci->Digital_delivery_model->find_public($delivery_public_id);
        if (!$delivery) return array('ok' => false, 'error' => 'Download not found.');
        $this->ci->Digital_delivery_model->restore($delivery->id);
        $this->audit($actor_id, 'shop.download.restored', $delivery_public_id);
        return array('ok' => true);
    }

    /* ------------------------------------------------------------------ */

    private function dir() {
        require_once APPPATH.'core/Env.php';
        $paths = Env::writable_paths();
        return rtrim($paths['storage'], '/\\').'/'.self::DIR;
    }

    /** Confines any path lookup to the digital_products directory. */
    private function path_for($storage_key) {
        $storage_key = ltrim(str_replace('\\', '/', (string)$storage_key), '/');
        if (strpos($storage_key, self::DIR.'/') !== 0) return null;
        $base = realpath($this->dir());
        if ($base === false) return null;
        $full = realpath($base.'/'.basename($storage_key));
        if ($full === false) return null;
        if (strpos($full, $base) !== 0) return null;
        return $full;
    }

    private function delete_file($storage_key) {
        $path = $this->path_for($storage_key);
        if ($path !== null && is_file($path)) @unlink($path);
    }

    private function sniff($tmp) {
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime = finfo_file($finfo, $tmp);
            finfo_close($finfo);
            if ($mime) return $mime;
        }
        return 'application/octet-stream';
    }

    private function clean_name($name) {
        $name = basename($name);
        return preg_replace('/[^a-zA-Z0-9 ._\-()]/', '', $name) ?: 'file';
    }

    private function upload_error(array $file) {
        $code = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        switch ($code) {
            case UPLOAD_ERR_OK: return null;
            case UPLOAD_ERR_NO_FILE: return 'Choose a file to upload.';
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE: return 'That file is too large.';
            default: return 'The upload failed. Try again.';
        }
    }

    private function audit($actor_id, $action, $entity, array $meta = array()) {
        try {
            $this->ci->load->model('Audit_log_model');
            $this->ci->Audit_log_model->record(
                $actor_id ?: null, $action, 'digital_deliveries', (string)$entity, null, $meta ?: null,
                isset($this->ci->input) ? $this->ci->input->ip_address() : null,
                isset($this->ci->input) ? $this->ci->input->user_agent() : null,
                method_exists($this->ci, 'request_id') ? $this->ci->request_id() : null
            );
        } catch (Throwable $e) {
            log_message('error', 'shop delivery audit failed: '.$e->getMessage());
        }
    }
}

/** Known, non-sensitive staff-facing recovery error. */
class ShopDeliveryRecoveryException extends RuntimeException {}
