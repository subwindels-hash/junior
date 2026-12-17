<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Admin/Dashboard — admin landing with the operational widgets (Session 15).
 *
 * Read-only: it aggregates through AdminStats and links into the queues.
 * The `reports.view` permission gates the whole page.
 */
class Dashboard extends Admin_Controller {

    public function index() {
        $this->require_perm('reports.view');
        $this->load->library(array('AdminStats', 'ActivityFeed'));
        $permissions = $this->auth->permissions();

        // Today and the month come from one pass over each money table
        // instead of a query per window: this is the first screen every staff
        // member opens, and the two windows are nested anyway.
        $revenue = $this->adminstats->revenue_windows(array(1, 30));

        // Inbox widget: the staff inbox is a shared, read-only queue, so the
        // landing shows its latest mail with an unread count. Gated in the
        // view on settings.manage (the permission the Inbox screen itself
        // needs) so a reports-only viewer gets no link to a forbidden screen.
        $inbox_recent = array();
        $inbox_unread = 0;
        try {
            $this->load->library('InboxService');
            $inbox_recent = $this->inboxservice->for_admin('', 4, 0);
            $inbox_unread = $this->inboxservice->count_admin('UNREAD');
        } catch (Throwable $e) {
            $inbox_recent = array();
        }

        // Marketplace orders have their own authoritative table and are not
        // part of the SMM order queue/count. Surface them separately; never
        // fabricate a count when the query is unavailable.
        $shop_orders = null;
        if ($this->auth->can('marketplace.view')) {
            try {
                $this->load->model('Marketplace_order_model');
                $limit = 5;
                $shop_orders = array('total' => $this->Marketplace_order_model->admin_count(array()),
                    'recent' => $this->Marketplace_order_model->admin_search(array(), $limit, 0));
            } catch (Throwable $e) {
                log_message('error', 'Shop order dashboard is unavailable.');
            }
        }

        $this->load->view('layouts/app', array(
            'title'         => 'Admin',
            'nav_active'    => 'admin',
            'content_view'  => 'admin/dashboard',
            'current_user'  => $this->current_user,
            'permissions'   => $permissions,
            'overview'      => $this->adminstats->platform_overview(),
            'series'        => $this->adminstats->revenue_series(14),
            'today'         => $revenue[1],
            'month'         => $revenue[30],
            'queue'         => $this->adminstats->action_queue(),
            'customers'     => $this->adminstats->customers(),
            'health'        => $this->adminstats->provider_health(),
            'status_counts' => $this->adminstats->order_status_counts(),
            // Every domain, not just SMM. The feed decides which rows get a
            // link from the viewer's permissions, but shows all of them —
            // hiding a domain would under-report the business to whoever
            // happens to be logged in.
            'recent'        => $this->activityfeed->recent($permissions, 8),
            'domains'       => $this->adminstats->revenue_by_domain(30),
            'report_fresh'  => $this->adminstats->report_freshness(),
            'inbox_recent'  => $inbox_recent,
            'inbox_unread'  => $inbox_unread,
            'shop_orders'   => $shop_orders,
        ));
    }
}
