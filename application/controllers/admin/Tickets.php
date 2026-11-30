<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Admin/Tickets — the staff support queue (Session 15).
 *
 * Reading the queue requires `tickets.view` and replying requires
 * `tickets.reply`; assignment, priority and status changes require
 * `tickets.manage`. Every mutation is POST-only, CSRF-protected and
 * audit-logged.
 *
 * Staff see the full conversation including internal notes; the customer view
 * (dashboard/Tickets) filters `is_internal_note` out, so a note written here is
 * never visible to the requester.
 */
class Tickets extends Admin_Controller {

    const PER_PAGE = 25;

    public function __construct() {
        parent::__construct();
        $this->require_perm('tickets.view');
        $this->load->library(array('TicketService'));
        $this->load->model(array(
            'Ticket_model', 'Ticket_message_model', 'User_model',
            'Order_model', 'Audit_log_model',
        ));
    }

    /**
     * GET /admin/messages — the contact inbox.
     *
     * Anonymous visitors reach the panel through the public contact form;
     * their messages land in contact_messages (and the operator's mailbox).
     * This screen is the dashboard half: read the message, reply from here,
     * and see what was sent. Reply templates from Admin → Email templates
     * (keys starting "contact.reply") pre-fill the reply box.
     */
    public function messages() {
        $rows = array();
        if ($this->db->table_exists('contact_messages')) {
            $rows = $this->db->order_by('created_at', 'DESC')->limit(100)
                ->get('contact_messages')->result();
        }

        $templates = $this->db
            ->like('template_key', 'contact.reply', 'after')
            ->where('is_active', 1)
            ->order_by('template_key', 'ASC')
            ->get('email_templates')->result();
        if (function_exists('marvy_replace_legacy_brand_row')) {
            foreach ($templates as $tpl) {
                marvy_replace_legacy_brand_row($tpl, array('subject', 'body_html', 'body_text'));
            }
        }

        $this->load->view('layouts/app', array(
            'title'        => 'Customer messages',
            'nav_active'   => 'admin/tickets',
            'content_view' => 'admin/tickets/messages',
            'current_user' => $this->current_user,
            'permissions'  => $this->auth->permissions(),
            'rows'         => $rows,
            'templates'    => $templates,
            'page_description' => 'Messages from the public contact form. Signed-in customers open tickets instead.',
        ));
    }

    /**
     * POST /admin/messages/reply/:id — answer a visitor's message.
     *
     * The email is queued (never sent inline — same rule as every outbound
     * mail), the row records both halves of the conversation, and the action
     * is audited. Re-replying to an already-answered message is allowed: the
     * new reply replaces the stored one and the flash says which message.
     */
    public function message_reply($id) {
        $row = $this->guard_message($id, 'tickets.reply');

        $res = $this->ticketservice->contact_reply(
            $row,
            $this->current_user,
            (string)$this->input->post('subject', true),
            (string)$this->input->post('message', true)
        );
        if (empty($res['ok'])) {
            $this->session->set_flashdata('error', $res['error'] ?? 'Could not send the reply.');
            return redirect('admin/messages');
        }

        $this->audit('contact.replied', $res['row'], null, array(
            'to'     => $res['row']->email,
            'status' => 'REPLIED',
        ), 'contact_messages');
        $this->session->set_flashdata('success',
            (isset($this->mailservice) && $this->mailservice->last_send_was_immediate()
                ? 'Reply sent to ' : 'Reply queued for ')
            .htmlspecialchars($res['row']->email).'.');
        redirect('admin/messages');
    }

    public function index() {
        $filters = array(
            'status'     => $this->input->get('status', true),
            'priority'   => $this->input->get('priority', true),
            'department' => $this->input->get('department', true),
            'search'     => $this->input->get('q', true),
            'unassigned' => $this->input->get('unassigned') ? 1 : 0,
        );
        // "mine" is the queue a staff member lives in.
        if ($this->input->get('mine')) $filters['assigned_to_id'] = $this->current_user->id;

        $page  = max(1, (int)$this->input->get('page'));
        $limit = self::PER_PAGE;
        $total = $this->Ticket_model->admin_count($filters);

        $this->load->view('layouts/app', array(
            'title'        => 'Tickets',
            'nav_active'   => 'admin/tickets',
            'content_view' => 'admin/tickets/index',
            'current_user' => $this->current_user,
            'permissions'  => $this->auth->permissions(),
            'tickets'      => $this->Ticket_model->admin_search($filters, $limit, ($page - 1) * $limit),
            'counts'       => $this->Ticket_model->status_counts(),
            'filters'      => $filters,
            'mine'         => (bool)$this->input->get('mine'),
            'page'         => $page,
            'total'        => $total,
            'total_pages'  => max(1, (int)ceil($total / $limit)),
        ));
    }

    public function detail($public_id) {
        $ticket = $this->Ticket_model->admin_find($public_id);
        if (!$ticket) show_404();

        $this->load->view('layouts/app', array(
            'title'        => 'Ticket '.$ticket->public_id,
            'nav_active'   => 'admin/tickets',
            'content_view' => 'admin/tickets/detail',
            'current_user' => $this->current_user,
            'permissions'  => $this->auth->permissions(),
            'ticket'       => $ticket,
            // Staff see everything, internal notes included.
            'messages'     => $this->Ticket_message_model->for_ticket($ticket->id, true),
            'order'        => $ticket->order_id ? $this->Order_model->find_by_id($ticket->order_id) : null,
            'staff'        => $this->User_model->staff_members(),
        ));
    }

    /** POST /admin/tickets/:id/reply — public reply or internal note. */
    public function reply($public_id) {
        $ticket   = $this->guard($public_id, 'tickets.reply');
        $internal = (bool)$this->input->post('internal');
        $body     = (string)$this->input->post('message', true);

        $upload = $this->ticketservice->attachments_from_upload(
            $_FILES['attachments'] ?? null, $this->current_user->id);
        if ($upload['errors']) $this->session->set_flashdata('warning', implode(' ', $upload['errors']));
        $result = $this->ticketservice->staff_reply($public_id, $this->current_user, $body,
            $internal, $upload['files']);
        if (empty($result['ok'])) {
            $this->session->set_flashdata('error', $result['error'] ?? 'Could not save the reply.');
            return redirect('admin/tickets/'.$ticket->public_id);
        }

        $this->audit($internal ? 'ticket.note_added' : 'ticket.replied', $ticket, null, array(
            'is_internal_note' => $internal ? 1 : 0,
        ));
        $this->session->set_flashdata('success', $internal ? 'Internal note saved.' : 'Reply sent.');
        redirect('admin/tickets/'.$ticket->public_id);
    }

    /** POST /admin/tickets/:id/assign */
    public function assign($public_id) {
        $ticket   = $this->guard($public_id, 'tickets.manage');
        $staff_id = $this->input->post('assigned_to_id', true);

        $result = $this->ticketservice->assign($public_id, $staff_id ?: null);
        if (empty($result['ok'])) {
            $this->session->set_flashdata('error', $result['error'] ?? 'Could not assign the ticket.');
            return redirect('admin/tickets/'.$ticket->public_id);
        }

        $this->audit('ticket.assigned', $ticket,
            array('assigned_to_id' => $ticket->assigned_to_id),
            array('assigned_to_id' => $staff_id ?: null));
        $this->session->set_flashdata('success', $staff_id ? 'Ticket assigned.' : 'Ticket unassigned.');
        redirect('admin/tickets/'.$ticket->public_id);
    }

    /** POST /admin/tickets/:id/status */
    public function status($public_id) {
        $ticket = $this->guard($public_id, 'tickets.manage');
        $status = strtoupper((string)$this->input->post('status', true));

        $result = $this->ticketservice->set_status($public_id, $status);
        if (empty($result['ok'])) {
            $this->session->set_flashdata('error', $result['error'] ?? 'Could not change the status.');
            return redirect('admin/tickets/'.$ticket->public_id);
        }

        $this->audit('ticket.status_changed', $ticket,
            array('status' => $ticket->status), array('status' => $status));
        $this->session->set_flashdata('success', 'Ticket moved to '.$status.'.');
        redirect('admin/tickets/'.$ticket->public_id);
    }

    /** POST /admin/tickets/:id/priority */
    public function priority($public_id) {
        $ticket   = $this->guard($public_id, 'tickets.manage');
        $priority = strtoupper((string)$this->input->post('priority', true));
        if (!in_array($priority, array('LOW','MEDIUM','HIGH','URGENT'), true)) {
            $this->session->set_flashdata('error', 'Unknown priority.');
            return redirect('admin/tickets/'.$ticket->public_id);
        }

        $this->Ticket_model->set_priority($ticket->id, $priority);
        $this->audit('ticket.priority_changed', $ticket,
            array('priority' => $ticket->priority), array('priority' => $priority));
        $this->session->set_flashdata('success', 'Priority set to '.$priority.'.');
        redirect('admin/tickets/'.$ticket->public_id);
    }

    /* ----------------------------- helpers ----------------------------- */

    private function guard($public_id, $perm) {
        if ($this->input->method(true) !== 'POST') show_404();
        $this->require_perm($perm);
        $ticket = $this->Ticket_model->admin_find($public_id);
        if (!$ticket) show_404();
        return $ticket;
    }

    /** Same contract as guard(), for a contact_messages row. */
    private function guard_message($id, $perm) {
        if ($this->input->method(true) !== 'POST') show_404();
        $this->require_perm($perm);
        $row = $this->db->where('id', (int)$id)->get('contact_messages')->row();
        if (!$row) show_404();
        return $row;
    }

    private function audit($action, $ticket, $before, $after, $table = 'tickets') {
        $this->Audit_log_model->record(
            $this->current_user->id, $action, $table, (string)$ticket->id,
            $before, $after,
            $this->input->ip_address(), $this->input->user_agent(), $this->request_id
        );
    }
}
