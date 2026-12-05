<?php
/**
 * FirmVera for WHMCS
 *
 * Keeps FirmVera (firmvera.com) up to date with WHMCS: clients and contacts,
 * invoices, payments, applied credit, refunds, services, renewals and
 * timeline events, through the FirmVera Workspace Billing API.
 *
 * Built by K & K Web Services (https://knkws.com) for FirmVera.
 * Open source under the MIT License. See LICENSE.
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/lib/bootstrap.php';

use FirmVera\Whmcs\Schema;
use FirmVera\Whmcs\Settings;
use FirmVera\Whmcs\Admin;

function firmvera_config()
{
    return [
        'name' => 'FirmVera',
        'description' => 'Sync WHMCS clients, invoices, payments, refunds, services and renewals to FirmVera.',
        'version' => '1.0.0',
        'author' => '<a href="https://knkws.com" target="_blank">K &amp; K Web Services</a>',
        'language' => 'english',
        'fields' => [
            'workspace_host' => [
                'FriendlyName' => 'Workspace address',
                'Type' => 'text',
                'Size' => '40',
                'Description' => 'The address you use to open FirmVera, for example yourcompany.firmvera.com',
            ],
            'api_key' => [
                'FriendlyName' => 'API key',
                'Type' => 'password',
                'Size' => '60',
                'Description' => 'From FirmVera: Billing, Workspace billing API, Create API key. Needs the sync permissions.',
            ],
            'sync_clients' => [
                'FriendlyName' => 'Clients and contacts',
                'Type' => 'yesno',
                'Default' => 'yes',
                'Description' => 'Send clients as FirmVera companies, with their contacts',
            ],
            'sync_invoices' => [
                'FriendlyName' => 'Invoices',
                'Type' => 'yesno',
                'Default' => 'yes',
                'Description' => 'Send invoices once they are published (WHMCS drafts are not sent)',
            ],
            'sync_payments' => [
                'FriendlyName' => 'Payments and refunds',
                'Type' => 'yesno',
                'Default' => 'yes',
                'Description' => 'Record payments and refunds against the FirmVera invoice',
            ],
            'sync_credit' => [
                'FriendlyName' => 'Applied credit',
                'Type' => 'yesno',
                'Default' => 'yes',
                'Description' => 'Record credit applied to an invoice as a payment, so balances match',
            ],
            'sync_services' => [
                'FriendlyName' => 'Products and services',
                'Type' => 'yesno',
                'Default' => 'yes',
                'Description' => 'Send active products and services (monthly price)',
            ],
            'sync_renewals' => [
                'FriendlyName' => 'Service renewals',
                'Type' => 'yesno',
                'Default' => 'yes',
                'Description' => 'Send next due dates of recurring services as renewals',
            ],
            'sync_domains' => [
                'FriendlyName' => 'Domain renewals',
                'Type' => 'yesno',
                'Default' => 'yes',
                'Description' => 'Send active domains as renewals',
            ],
            'sync_timeline' => [
                'FriendlyName' => 'Timeline events',
                'Type' => 'yesno',
                'Description' => 'Add new tickets and new orders to the company timeline',
            ],
            'id_prefix' => [
                'FriendlyName' => 'External ID prefix',
                'Type' => 'text',
                'Size' => '15',
                'Default' => 'whmcs',
                'Description' => 'Starts every ID sent to FirmVera. Change it only before the first sync, and use a different one for each WHMCS install.',
            ],
            'invoice_prefix' => [
                'FriendlyName' => 'Invoice number prefix',
                'Type' => 'text',
                'Size' => '10',
                'Description' => 'Optional. Added in front of invoice numbers in FirmVera, for example W- . Use it when another billing system also sends invoices to the same workspace.',
            ],
            'default_currency' => [
                'FriendlyName' => 'Fallback currency',
                'Type' => 'text',
                'Size' => '5',
                'Default' => 'USD',
                'Description' => 'Used only if a client has no valid WHMCS currency',
            ],
            'debug_log' => [
                'FriendlyName' => 'Detailed log',
                'Type' => 'yesno',
                'Description' => 'Log every record sent, not just errors',
            ],
            'delete_data' => [
                'FriendlyName' => 'Delete data on deactivate',
                'Type' => 'yesno',
                'Description' => 'Remove the queue, sync history and log when the addon is deactivated',
            ],
        ],
    ];
}

function firmvera_activate()
{
    try {
        Schema::install();
        return ['status' => 'success', 'description' => 'FirmVera is active. Open Addons, FirmVera to test the connection.'];
    } catch (\Throwable $e) {
        return ['status' => 'error', 'description' => 'Could not create the addon tables: ' . $e->getMessage()];
    }
}

function firmvera_deactivate()
{
    try {
        if (Settings::enabled('delete_data')) {
            Schema::uninstall();
        }
        return ['status' => 'success', 'description' => 'FirmVera has been deactivated.'];
    } catch (\Throwable $e) {
        return ['status' => 'error', 'description' => $e->getMessage()];
    }
}

function firmvera_upgrade($vars)
{
    Schema::install();
}

function firmvera_output($vars)
{
    Schema::install();
    (new Admin($vars))->render();
}
