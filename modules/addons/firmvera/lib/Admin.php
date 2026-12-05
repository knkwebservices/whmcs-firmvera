<?php
/**
 * Admin page: Addons > FirmVera
 */

namespace FirmVera\Whmcs;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

class Admin
{
    const LABELS = [
        'company' => 'Client',
        'contact_primary' => 'Client main contact',
        'contact' => 'Contact',
        'invoice' => 'Invoice',
        'credit' => 'Applied credit',
        'payment' => 'Payment',
        'refund' => 'Refund',
        'service' => 'Service',
        'renewal' => 'Service renewal',
        'domain_renewal' => 'Domain renewal',
        'event_ticket' => 'Ticket event',
        'event_order' => 'Order event',
    ];

    private $vars;
    private $link;
    private $notice = '';
    private $noticeType = 'info';

    public function __construct(array $vars)
    {
        $this->vars = $vars;
        $this->link = $vars['modulelink'];
    }

    public function render()
    {
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['fv_action'])) {
            if (function_exists('check_token')) {
                check_token('WHMCS.admin.default');
            }
            $this->handle((string) $_POST['fv_action']);
        }

        $counts = Queue::counts();
        $pauseUntil = (int) Settings::state('pause_until', 0);
        $lastRun = (int) Settings::state('last_run', 0);
        $synced = Capsule::table('mod_firmvera_map')->count();
        $configured = Settings::api()->isConfigured();

        echo '<style>
            .fv-cards{display:flex;gap:12px;flex-wrap:wrap;margin:10px 0 20px}
            .fv-card{flex:1;min-width:160px;background:#fff;border:1px solid #ddd;border-radius:6px;padding:14px}
            .fv-card b{display:block;font-size:24px;margin-top:4px}
            .fv-section{background:#fff;border:1px solid #ddd;border-radius:6px;padding:16px;margin-bottom:20px}
            .fv-section h3{margin-top:0}
            .fv-inline{display:inline-block;margin:0 6px 6px 0}
            .fv-small{color:#777;font-size:12px}
            .fv-table td{vertical-align:middle!important}
        </style>';

        if ($this->notice !== '') {
            echo '<div class="alert alert-' . $this->noticeType . '">' . $this->notice . '</div>';
        }
        if (Settings::api()->hasInvalidHost()) {
            echo '<div class="alert alert-danger">The workspace address is not valid. Enter just the address, for example yourcompany.firmvera.com, under System Settings, Addon Modules, FirmVera, Configure.</div>';
        } elseif (!$configured) {
            echo '<div class="alert alert-warning">Add your FirmVera workspace address and API key under System Settings, Addon Modules, FirmVera, Configure.</div>';
        }

        echo '<div class="fv-cards">';
        $this->card('Waiting to send', $counts['pending']);
        $this->card('Need your attention', $counts['failed'] + $counts['needs_link']);
        $this->card('Records in sync', $synced);
        $this->card('Last run', $lastRun ? date('M j, g:i a', $lastRun) : 'Never');
        echo '</div>';

        if ($pauseUntil > time()) {
            echo '<div class="alert alert-warning">FirmVera asked us to slow down. Sending resumes at ' . date('g:i:s a', $pauseUntil) . '. '
                . $this->button('resume', 'Resume now', 'default btn-xs') . '</div>';
        }

        // Actions
        echo '<div class="fv-section"><h3>Sync</h3>';
        echo '<p>The WHMCS cron sends up to 25 records every time it runs. Use <b>Send now</b> to send the next batch straight away.</p>';
        echo $this->button('test', 'Test connection', 'default');
        echo $this->button('run', 'Send now', 'primary');
        if ($counts['failed'] > 0) {
            echo $this->button('retry_failed', 'Retry all failed', 'warning');
        }
        echo '</div>';

        // Backfill
        echo '<div class="fv-section"><h3>Send existing WHMCS data</h3>';
        echo '<p>New changes are sent automatically. Use these once to send what is already in WHMCS. '
            . 'Records already in FirmVera with no changes are skipped without using the API.</p>';
        echo $this->button('backfill_clients', 'Queue all clients and contacts', 'default');
        echo $this->button('backfill_services', 'Queue all active services and renewals', 'default');
        echo $this->button('backfill_domains', 'Queue all active domains', 'default');
        echo '<form method="post" action="' . $this->h($this->link) . '" class="form-inline fv-inline">' . $this->token()
            . '<input type="hidden" name="fv_action" value="backfill_invoices">'
            . 'Invoices dated from <input type="date" name="since" class="form-control input-sm" value="' . date('Y-01-01') . '"> '
            . '<button class="btn btn-default">Queue invoices and their payments</button></form>';
        echo '<p class="fv-small">FirmVera accepts 30 writes a minute, so a large backfill takes a while. It keeps going on every cron run.</p>';
        echo '</div>';

        $this->attentionList();
        $this->logList();
    }

    private function handle($action)
    {
        $id = (int) ($_POST['id'] ?? 0);
        switch ($action) {
            case 'test':
                $r = Settings::api()->test();
                if ($r['ok']) {
                    $this->say('success', 'Connected to FirmVera.');
                } else {
                    $hint = $r['status'] === 401 ? ' Check the workspace address and that the key is active.'
                        : ($r['status'] === 403 ? ' The key needs the "Read billing customer records" permission and the Billing module.' : '');
                    $this->say('danger', 'Connection failed: ' . $this->h($r['error']) . $hint);
                }
                break;

            case 'run':
                @set_time_limit(180);
                $s = Queue::run(25, true, 120);
                $this->say('info', 'Sent ' . $s['done'] . ' item(s) using ' . $s['writes'] . ' API write(s). '
                    . ($s['failed'] ? $s['failed'] . ' need attention. ' : '')
                    . ($s['paused'] ? 'Paused by FirmVera rate limit.' : ''));
                break;

            case 'resume':
                Settings::setState('pause_until', 0);
                $this->say('success', 'Sending resumed.');
                break;

            case 'retry_failed':
                $n = Capsule::table('mod_firmvera_queue')->where('status', 'failed')
                    ->update(['status' => 'pending', 'attempts' => 0, 'available_at' => time(), 'updated_at' => time()]);
                $this->say('success', $n . ' item(s) will be retried.');
                break;

            case 'retry':
                Capsule::table('mod_firmvera_queue')->where('id', $id)
                    ->update(['status' => 'pending', 'attempts' => 0, 'available_at' => time(), 'updated_at' => time()]);
                $this->say('success', 'Item will be retried.');
                break;

            case 'skip':
                Capsule::table('mod_firmvera_queue')->where('id', $id)->delete();
                $this->say('success', 'Item removed from the queue.');
                break;

            case 'link':
                $linkId = trim((string) ($_POST['link_id'] ?? ''));
                if (!preg_match('/^(?!\.{1,2}$)[A-Za-z0-9_.:@-]{1,80}$/', $linkId)) {
                    $this->say('danger', 'That FirmVera ID is not valid.');
                    break;
                }
                Capsule::table('mod_firmvera_queue')->where('id', $id)->update([
                    'status' => 'pending', 'link_id' => $linkId, 'attempts' => 0, 'available_at' => time(), 'updated_at' => time(),
                ]);
                // Records that were waiting on this one can go straight away
                Capsule::table('mod_firmvera_queue')->where('status', 'pending')
                    ->update(['attempts' => 0, 'available_at' => time()]);
                $this->say('success', 'It will be linked to FirmVera record ' . $this->h($linkId) . ' on the next run.');
                break;

            case 'backfill_clients':
                $n = 0;
                foreach (Capsule::table('tblclients')->pluck('id') as $cid) {
                    Queue::add('company', $cid);
                    Queue::add('contact_primary', $cid);
                    $n++;
                }
                foreach (Capsule::table('tblcontacts')->pluck('id') as $ctid) {
                    Queue::add('contact', $ctid);
                }
                $this->say('success', $n . ' client(s) and their contacts queued.');
                break;

            case 'backfill_services':
                $n = 0;
                foreach (Capsule::table('tblhosting')->whereIn('domainstatus', ['Active', 'Suspended'])->pluck('id') as $sid) {
                    if (Settings::enabled('sync_services')) {
                        Queue::add('service', $sid);
                    }
                    if (Settings::enabled('sync_renewals')) {
                        Queue::add('renewal', $sid);
                    }
                    $n++;
                }
                $this->say('success', $n . ' service(s) queued.');
                break;

            case 'backfill_domains':
                $n = 0;
                foreach (Capsule::table('tbldomains')->where('status', 'Active')->pluck('id') as $did) {
                    Queue::add('domain_renewal', $did);
                    $n++;
                }
                $this->say('success', $n . ' domain(s) queued.');
                break;

            case 'backfill_invoices':
                $since = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_POST['since'] ?? '')) ? $_POST['since'] : '1970-01-01';
                $n = 0;
                $ids = Capsule::table('tblinvoices')->where('status', '!=', 'Draft')->where('status', '!=', 'Cancelled')
                    ->where('date', '>=', $since)->orderBy('id')->pluck('id');
                foreach ($ids as $iid) {
                    Queue::add('invoice', $iid);
                    $n++;
                }
                $this->say('success', $n . ' invoice(s) dated from ' . $this->h($since) . ' queued. Their payments, credit and refunds follow automatically.');
                break;
        }
    }

    private function attentionList()
    {
        $rows = Capsule::table('mod_firmvera_queue')->whereIn('status', ['failed', 'needs_link'])
            ->orderBy('updated_at', 'desc')->limit(100)->get();
        echo '<div class="fv-section"><h3>Needs your attention</h3>';
        if (!count($rows)) {
            echo '<p>Nothing needs attention.</p></div>';
            return;
        }
        echo '<table class="table table-condensed fv-table"><thead><tr><th>Record</th><th>Problem</th><th style="width:360px">Action</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            echo '<tr><td>' . $this->recordLink($r->entity, $r->local_id) . '</td>';
            echo '<td>' . $this->h($r->last_error) . '<br><span class="fv-small">Tried ' . (int) $r->attempts . ' time(s), '
                . date('M j, g:i a', (int) $r->updated_at) . '</span></td><td>';
            if ($r->status === 'needs_link') {
                echo '<form method="post" action="' . $this->h($this->link) . '" class="form-inline fv-inline">' . $this->token()
                    . '<input type="hidden" name="fv_action" value="link"><input type="hidden" name="id" value="' . (int) $r->id . '">'
                    . '<input type="text" name="link_id" class="form-control input-sm" placeholder="FirmVera ID" style="width:140px"> '
                    . '<button class="btn btn-sm btn-primary">Link</button></form>';
            }
            echo $this->button('retry', 'Retry', 'default btn-sm', $r->id);
            echo $this->button('skip', 'Remove', 'default btn-sm', $r->id);
            echo '</td></tr>';
        }
        echo '</tbody></table></div>';
    }

    private function logList()
    {
        $rows = Capsule::table('mod_firmvera_log')->orderBy('id', 'desc')->limit(100)->get();
        echo '<div class="fv-section"><h3>Recent activity</h3>';
        if (!count($rows)) {
            echo '<p>No activity yet.</p></div>';
            return;
        }
        echo '<table class="table table-condensed"><thead><tr><th style="width:140px">When</th><th style="width:70px">Level</th><th style="width:200px">Record</th><th>Message</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $cls = $r->level === 'error' ? 'danger' : '';
            echo '<tr class="' . $cls . '"><td>' . date('M j, g:i:s a', (int) $r->created_at) . '</td><td>' . $this->h($r->level) . '</td><td>'
                . ($r->entity ? $this->recordLink($r->entity, $r->local_id) : '') . '</td><td>' . $this->h($r->message) . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }

    private function recordLink($entity, $id)
    {
        $id = (int) $id;
        $label = (self::LABELS[$entity] ?? $entity) . ' #' . $id;
        switch ($entity) {
            case 'company':
            case 'contact_primary':
                $url = 'clientssummary.php?userid=' . $id;
                break;
            case 'invoice':
            case 'credit':
                $url = 'invoices.php?action=edit&id=' . $id;
                break;
            case 'service':
            case 'renewal':
                $url = 'clientsservices.php?id=' . $id;
                break;
            case 'domain_renewal':
                $url = 'clientsdomains.php?id=' . $id;
                break;
            case 'event_ticket':
                $url = 'supporttickets.php?action=view&id=' . $id;
                break;
            case 'event_order':
                $url = 'orders.php?action=view&id=' . $id;
                break;
            case 'payment':
            case 'refund':
                $url = 'transactions.php?action=edit&id=' . $id;
                break;
            default:
                return $this->h($label);
        }
        return '<a href="' . $this->h($url) . '">' . $this->h($label) . '</a>';
    }

    private function card($title, $value)
    {
        echo '<div class="fv-card">' . $this->h($title) . '<b>' . $this->h((string) $value) . '</b></div>';
    }

    private function button($action, $label, $style, $id = null)
    {
        return '<form method="post" action="' . $this->h($this->link) . '" class="fv-inline">' . $this->token()
            . '<input type="hidden" name="fv_action" value="' . $this->h($action) . '">'
            . ($id !== null ? '<input type="hidden" name="id" value="' . (int) $id . '">' : '')
            . '<button type="submit" class="btn btn-' . $this->h($style) . '">' . $this->h($label) . '</button></form>';
    }

    private function token()
    {
        return function_exists('generate_token') ? generate_token('form') : '';
    }

    private function say($type, $html)
    {
        $this->noticeType = $type;
        $this->notice = $html;
    }

    private function h($value)
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }
}
