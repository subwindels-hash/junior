<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * NotificationService — tells a customer something happened.
 *
 * The panel had a notifications table, a notification_preferences table, a
 * bell in the topbar, a Notifications page and six seeded email templates —
 * and nothing that ever wrote a row or sent any of them except the email
 * verification link. Orders completed, deposits credited and support replies
 * arrived in total silence, and the bell was permanently empty.
 *
 * Everything customer-facing now goes through here, so there is exactly one
 * place that decides:
 *
 *   - what is written to the in-app inbox,
 *   - which email template goes with it,
 *   - what the customer's preferences allow,
 *   - and that a mail problem can never break the thing that just happened.
 *
 * That last rule matters most: notifying is always the LAST step of a business
 * action. An order is complete whether or not the mail server answers, so
 * every failure here is caught and logged, never thrown.
 */
class NotificationService {

    /**
     * The events this panel notifies on.
     *
     * Each entry is [in-app title, email template key]. The template key may
     * be null for events that belong in the inbox but not in someone's mailbox.
     */
    const EVENTS = array(
        'order.completed'  => array('Order completed',        'order.completed'),
        'order.partial'    => array('Order partially delivered', 'order.partial'),
        'order.canceled'   => array('Order cancelled',        null),
        'order.refunded'   => array('Order refunded',         null),
        // Marketplace order lifecycle: the buyer is told the moment money is
        // confirmed, the moment staff freeze the order for review, and the
        // moment it moves again — the three states where silence would have
        // the customer guessing. In-app only until an operator writes email
        // templates for them (the completed/partial emails above already
        // exist and are reused as-is).
        'order.paid'         => array('Payment confirmed',     null),
        'order.delivered'    => array('Order delivered',       null),
        'order.on_hold'      => array('Order on hold',         null),
        'order.hold_released'=> array('Order moving again',    null),
        // A refill is the customer's only remedy after a drop, and it costs
        // them nothing — which is exactly why silence about the outcome is so
        // damaging. Both endings are announced.
        'refill.completed' => array('Refill completed',       null),
        'refill.failed'    => array('Refill could not be completed', null),
        // Every non-SMM domain (VTU, numbers, identity, gift cards) returns
        // money through TransactionEngine. It used to do so in complete
        // silence: the customer saw a balance change and no explanation.
        'purchase.refunded' => array('Purchase refunded',    null),
        // A paid digital purchase is worthless if the buyer never learns
        // their file is waiting. ShopDeliveryService::provision() writes the
        // dashboard-inbox row (InboxService::deliver) and this is the email
        // half — a seeded, operator-editable template.
        'shop.digital_ready' => array('Your download is ready', 'shop.digital_ready'),
        'payment.credited' => array('Wallet credited',        'payment.credited'),
        // A customer-to-customer wallet transfer: the recipient is told money
        // arrived from a named sender, in-app only (no email template).
        'wallet.transfer_received' => array('Money received', null),
        // Selling a gift card is a wait of minutes to hours while staff and
        // the trading partner review it. Every ending is announced, and a
        // bank payout is announced again when the money actually moves.
        'giftcard.sale_credited'    => array('Gift card sale paid to wallet',     'giftcard.sale_credited'),
        'giftcard.sale_bank_queued' => array('Gift card sale approved for bank transfer', 'giftcard.sale_bank_queued'),
        'giftcard.sale_held'        => array('Gift card sale held — payout pending', 'giftcard.sale_held'),
        'giftcard.sale_rejected'    => array('Gift card sale not accepted',      'giftcard.sale_rejected'),
        'giftcard.payout_paid'      => array('Gift card bank transfer sent',     'giftcard.payout_paid'),
        'giftcard.payout_returned'  => array('Gift card bank transfer returned', 'giftcard.payout_returned'),
        'bank_account.verified' => array('Payout account verified', null),
        'bank_account.rejected' => array('Payout account rejected', null),
        'bank_account.review_required' => array('Payout account needs attention', null),
        'bank_account.revoked' => array('Payout account verification revoked', null),
        'ticket.replied'   => array('Support replied',        'ticket.replied'),
    );

    private $ci;

    public function __construct() {
        $this->ci =& get_instance();
        $this->ci->load->model('Notification_model');
    }

    /**
     * Notify a user of an event.
     *
     * @param int    $user_id
     * @param string $type      one of self::EVENTS
     * @param string $body      the sentence shown in the inbox
     * @param array  $data      link/reference data stored with the notification
     * @param array  $email_vars variables for the email template
     * @return array{in_app:bool, email:bool}
     */
    public function notify($user_id, $type, $body, array $data = array(), array $email_vars = array()) {
        $result = array('in_app' => false, 'email' => false);
        if (!$user_id || !isset(self::EVENTS[$type])) {
            log_message('error', 'notify: unknown notification type '.$type);
            return $result;
        }

        list($title, $template) = self::EVENTS[$type];
        $prefs = $this->preferences($user_id, $type);

        if ($prefs['in_app']) {
            $result['in_app'] = $this->write_in_app($user_id, $type, $title, $body, $data);
        }
        if ($prefs['email'] && $template !== null) {
            $result['email'] = $this->send_email($user_id, $template, $email_vars);
        }
        return $result;
    }

    /** Operational alert addressed to a super admin; in-app and not an opt-out event. */
    public function notify_bank_review_needed($user_id, $customer_public_id, $customer_name) {
        if ((int)$user_id <= 0 || !preg_match('/^[A-Za-z0-9]{26}$/D', (string)$customer_public_id)) return false;
        $name = trim((string)$customer_name);
        if ($name === '') $name = 'A customer';
        $body = mb_substr($name, 0, 80).' added or updated a payout bank account. Review it in Customers.';
        return $this->write_in_app((int)$user_id, 'bank_account.review_needed',
            'Payout account needs verification', $body,
            array('customer_public_id' => (string)$customer_public_id));
    }

    /**
     * A message from the team, addressed to specific users.
     *
     * This is not an "event that happened to you" (notify above) — it is the
     * admin composing words for chosen recipients: a maintenance window, a
     * new payment method, or one customer's question being looked at. Two
     * differences follow from that:
     *
     *   - it is in-app only. A broadcast that respected nobody's inbox rules
     *     and mailed every user would be the spam button no operator means
     *     to press; the bell and the Notifications page are the surface
     *     every signed-in customer already reads;
     *   - it bypasses notification_preferences, which exist to let a user
     *     opt out of *event* noise (order completed, wallet credited). A
     *     message addressed to them by name is not noise, and there is no
     *     'admin.broadcast' row to opt out of anyway.
     *
     * Never throws: a broadcast must not take the panel down with it.
     *
     * @param array  $user_ids  the recipients
     * @param string $title
     * @param string $body
     * @return int    how many rows were written
     */
    public function broadcast(array $user_ids, $title, $body) {
        $title = trim((string) $title);
        $body  = trim((string) $body);
        if ($title === '' || $body === '' || empty($user_ids)) return 0;

        $written = 0;
        foreach (array_unique(array_map('intval', $user_ids)) as $user_id) {
            if ($user_id <= 0) continue;
            if ($this->write_in_app($user_id, 'admin.broadcast', $title, $body, array())) {
                $written++;
            }
        }
        return $written;
    }

    /**
     * Recent broadcasts, newest first, with the recipient named — the
     * "what has the team already said" list under the compose form.
     */
    public function recent_broadcasts($limit = 50) {
        try {
            return $this->ci->db
                ->select('notifications.id AS sort_id, notifications.*, users.email', false)
                ->from('notifications')
                ->join('users', 'users.id = notifications.user_id', 'left')
                ->where('notifications.type', 'admin.broadcast')
                ->order_by('sort_id', 'DESC')
                ->limit(max(1, (int) $limit))
                ->get()->result();
        } catch (Throwable $e) {
            log_message('error', 'recent_broadcasts failed: '.$e->getMessage());
            return array();
        }
    }

    /* ------------------------------------------------------------------ */

    /** Write the inbox row. Never throws: the caller's work is already done. */
    private function write_in_app($user_id, $type, $title, $body, array $data) {
        try {
            $ok = $this->ci->db->insert('notifications', array(
                'public_id'  => marvy_public_id(),
                'user_id'    => (int)$user_id,
                'type'       => $type,
                'channel'    => 'IN_APP',
                'title'      => mb_substr((string)$title, 0, 255),
                'body'       => $body,
                'data'       => $data ? json_encode($data, JSON_UNESCAPED_SLASHES) : null,
                'is_read'    => 0,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ));
            // insert() returns false on a rejected write; reporting success
            // there would hide an empty inbox behind a green result.
            return (bool)$ok;
        } catch (Throwable $e) {
            log_message('error', 'notify: could not write notification: '.$e->getMessage());
            return false;
        }
    }

    /** Queue the matching email. Never throws, for the same reason. */
    private function send_email($user_id, $template_key, array $vars) {
        try {
            if (!$this->emails_enabled()) return false;

            $user = $this->ci->db->select('email, username, first_name, last_name', false)
                ->where('id', (int)$user_id)->get('users')->row();
            if (!$user || empty($user->email)) return false;

            $this->ci->load->library('MailService');
            return (bool)$this->ci->mailservice->enqueue_template(
                $user->email, $template_key,
                array_merge(array('username' => $user->username), $vars),
                trim((string)($user->first_name ?? '').' '.(string)($user->last_name ?? '')) ?: $user->username
            );
        } catch (Throwable $e) {
            log_message('error', 'notify: could not queue '.$template_key.': '.$e->getMessage());
            return false;
        }
    }

    /**
     * What this user wants for this event.
     *
     * A missing row means "both on" — the documented default, and the reason
     * notification_preferences is empty on a fresh install rather than being
     * back-filled for every user × event pair.
     */
    public function preferences($user_id, $type) {
        $defaults = array('in_app' => true, 'email' => true);
        try {
            $row = $this->ci->db->where(array('user_id' => (int)$user_id, 'type' => $type))
                ->get('notification_preferences')->row();
        } catch (Throwable $e) {
            return $defaults;
        }
        if (!$row) return $defaults;
        return array('in_app' => (int)$row->in_app === 1, 'email' => (int)$row->email === 1);
    }

    /** Global kill switch for outbound notification email. */
    private function emails_enabled() {
        try {
            $this->ci->load->model('Setting_model');
            $value = $this->ci->Setting_model->get('notification_emails_enabled', true);
        } catch (Throwable $e) {
            return true;
        }
        if ($value === null || $value === '') return true;
        if (is_bool($value)) return $value;
        return !in_array(strtolower((string)$value), array('0', 'false', 'no', 'off'), true);
    }
}
