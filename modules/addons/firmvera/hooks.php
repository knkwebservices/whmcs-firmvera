<?php
/**
 * FirmVera for WHMCS: hooks.
 *
 * Hooks only queue work. Nothing here calls FirmVera directly, so a slow or
 * offline FirmVera never slows down checkout, invoices or the admin area.
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/lib/bootstrap.php';

use FirmVera\Whmcs\Queue;
use FirmVera\Whmcs\Settings;
use FirmVera\Whmcs\Log;
use WHMCS\Database\Capsule;

if (!function_exists('firmvera_active')) {
    function firmvera_active()
    {
        try {
            return Capsule::schema()->hasTable('mod_firmvera_queue')
                && Settings::get('workspace_host', '') !== '';
        } catch (\Throwable $e) {
            return false;
        }
    }

    function firmvera_queue_client($clientId)
    {
        if (!Settings::enabled('sync_clients')) {
            return;
        }
        Queue::add('company', $clientId);
        Queue::add('contact_primary', $clientId);
    }

    function firmvera_queue_invoice($invoiceId)
    {
        if (!Settings::enabled('sync_invoices')) {
            return;
        }
        Queue::add('invoice', $invoiceId);
    }

    function firmvera_queue_service($serviceId)
    {
        if (Settings::enabled('sync_services')) {
            Queue::add('service', $serviceId);
        }
        if (Settings::enabled('sync_renewals')) {
            Queue::add('renewal', $serviceId);
        }
    }
}

// Clients and contacts -------------------------------------------------------

add_hook('ClientAdd', 1, function ($vars) {
    if (firmvera_active()) {
        firmvera_queue_client($vars['client_id'] ?? ($vars['userid'] ?? 0));
    }
});

add_hook('ClientEdit', 1, function ($vars) {
    if (firmvera_active()) {
        firmvera_queue_client($vars['userid'] ?? ($vars['client_id'] ?? 0));
    }
});

add_hook('ContactAdd', 1, function ($vars) {
    if (firmvera_active() && Settings::enabled('sync_clients')) {
        Queue::add('contact', $vars['contactid'] ?? 0);
    }
});

add_hook('ContactEdit', 1, function ($vars) {
    if (firmvera_active() && Settings::enabled('sync_clients')) {
        Queue::add('contact', $vars['contactid'] ?? 0);
    }
});

// Invoices, payments, credit and refunds ------------------------------------

foreach (['InvoiceCreation', 'InvoicePaid', 'InvoiceUnpaid', 'InvoiceCancelled', 'InvoiceRefunded', 'AddInvoicePayment', 'UpdateInvoiceTotal'] as $hookName) {
    add_hook($hookName, 1, function ($vars) {
        if (firmvera_active()) {
            firmvera_queue_invoice($vars['invoiceid'] ?? 0);
        }
    });
}

// Services and domains --------------------------------------------------------

foreach (['AfterModuleCreate', 'AfterModuleSuspend', 'AfterModuleUnsuspend', 'AfterModuleTerminate', 'AfterModuleChangePackage'] as $hookName) {
    add_hook($hookName, 1, function ($vars) {
        if (firmvera_active()) {
            firmvera_queue_service($vars['params']['serviceid'] ?? 0);
        }
    });
}

add_hook('ServiceEdit', 1, function ($vars) {
    if (firmvera_active()) {
        firmvera_queue_service($vars['serviceid'] ?? 0);
    }
});

add_hook('AfterShoppingCartCheckout', 1, function ($vars) {
    if (!firmvera_active()) {
        return;
    }
    $orderId = (int) ($vars['OrderID'] ?? 0);
    $clientId = (int) Capsule::table('tblorders')->where('id', $orderId)->value('userid');
    if ($clientId) {
        firmvera_queue_client($clientId);
    }
    foreach ((array) ($vars['ServiceIDs'] ?? []) as $sid) {
        firmvera_queue_service($sid);
    }
    if (Settings::enabled('sync_domains')) {
        foreach ((array) ($vars['DomainIDs'] ?? []) as $did) {
            Queue::add('domain_renewal', $did);
        }
    }
    if (!empty($vars['InvoiceID'])) {
        firmvera_queue_invoice($vars['InvoiceID']);
    }
    if (Settings::enabled('sync_timeline') && $orderId) {
        Queue::add('event_order', $orderId);
    }
});

// Timeline -----------------------------------------------------------------

foreach (['TicketOpen', 'TicketOpenAdmin'] as $hookName) {
    add_hook($hookName, 1, function ($vars) {
        if (firmvera_active() && Settings::enabled('sync_timeline')) {
            Queue::add('event_ticket', $vars['ticketid'] ?? 0);
        }
    });
}

// Cron ---------------------------------------------------------------------

add_hook('AfterCronJob', 1, function ($vars) {
    if (!firmvera_active()) {
        return;
    }
    try {
        Queue::run(25, false, 50);
    } catch (\Throwable $e) {
        Log::error('Queue run failed: ' . $e->getMessage());
    }
});

add_hook('DailyCronJob', 1, function ($vars) {
    if (!firmvera_active()) {
        return;
    }
    try {
        Log::prune(30);
        // Renewal dates and service status change during the daily cron.
        // Unchanged records are skipped without calling FirmVera.
        if (Settings::enabled('sync_services') || Settings::enabled('sync_renewals')) {
            $ids = Capsule::table('tblhosting')->whereIn('domainstatus', ['Active', 'Suspended'])->pluck('id');
            foreach ($ids as $id) {
                firmvera_queue_service($id);
            }
            // Services that closed since they were last sent.
            $closed = Capsule::table('mod_firmvera_map')
                ->join('tblhosting', 'tblhosting.id', '=', 'mod_firmvera_map.local_id')
                ->where('mod_firmvera_map.entity', 'service')
                ->whereNotIn('tblhosting.domainstatus', ['Active', 'Suspended'])
                ->pluck('tblhosting.id');
            foreach ($closed as $id) {
                firmvera_queue_service($id);
            }
        }
        if (Settings::enabled('sync_domains')) {
            $ids = Capsule::table('tbldomains')->where('status', 'Active')->pluck('id');
            foreach ($ids as $id) {
                Queue::add('domain_renewal', $id);
            }
        }
    } catch (\Throwable $e) {
        Log::error('Daily refresh failed: ' . $e->getMessage());
    }
});
