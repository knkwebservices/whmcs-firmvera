<?php
/**
 * Work queue. Hooks only add rows here, so WHMCS pages never wait on FirmVera.
 * The WHMCS cron (or the admin "Run now" button) sends them in priority order,
 * staying under FirmVera's limit of 30 writes per minute per key.
 */

namespace FirmVera\Whmcs;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

class Queue
{
    const PRIORITY = [
        'company' => 10,
        'contact_primary' => 20,
        'contact' => 21,
        'service' => 30,
        'renewal' => 35,
        'domain_renewal' => 36,
        'invoice' => 40,
        'credit' => 50,
        'payment' => 51,
        'refund' => 60,
        'event_ticket' => 70,
        'event_order' => 71,
    ];

    const MAX_ATTEMPTS = 8;

    /** Seconds between writes when running in a loop: 2.2s keeps us at about 27 writes a minute. */
    const WRITE_GAP_US = 2200000;

    public static function add($entity, $localId, $delaySeconds = 0)
    {
        $localId = (int) $localId;
        if ($localId <= 0 || !isset(self::PRIORITY[$entity])) {
            return;
        }
        try {
            $existing = Capsule::table('mod_firmvera_queue')
                ->where('entity', $entity)
                ->where('local_id', $localId)
                ->first();
            $now = time();
            if ($existing) {
                // Already waiting: a later change is picked up when it runs. A failed row is retried fresh.
                if ($existing->status === 'failed') {
                    Capsule::table('mod_firmvera_queue')->where('id', $existing->id)->update([
                        'status' => 'pending',
                        'attempts' => 0,
                        'available_at' => $now + $delaySeconds,
                        'updated_at' => $now,
                    ]);
                }
                return;
            }
            Capsule::table('mod_firmvera_queue')->insert([
                'entity' => $entity,
                'local_id' => $localId,
                'priority' => self::PRIORITY[$entity],
                'status' => 'pending',
                'attempts' => 0,
                'available_at' => $now + $delaySeconds,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (\Throwable $e) {
            Log::error('Could not queue ' . $entity . ' #' . $localId . ': ' . $e->getMessage());
        }
    }

    /**
     * Catch changes WHMCS has no hook for: partial refunds, credit applied to an
     * invoice, and payments added by gateways that skip AddInvoicePayment.
     * Runs before each queue run. Only looks at new transactions, and at credit on
     * invoices that are already in FirmVera, so it never starts an unwanted backfill.
     */
    public static function scan()
    {
        try {
            $maxTx = (int) Capsule::table('tblaccounts')->max('id');
            $last = Settings::state('last_tx_id', null);
            if ($last === null) {
                // First run: start from now. Older history is sent with the backfill buttons.
                Settings::setState('last_tx_id', $maxTx);
                return;
            }
            $last = (int) $last;

            if (Settings::enabled('sync_invoices') && Settings::enabled('sync_payments')) {
                if ($maxTx > $last) {
                    $rows = Capsule::table('tblaccounts')
                        ->where('id', '>', $last)
                        ->where('invoiceid', '>', 0)
                        ->orderBy('id')
                        ->get(['id', 'amountin', 'amountout', 'refundid', 'invoiceid']);
                    foreach ($rows as $t) {
                        if ((float) $t->amountin > 0) {
                            self::add('payment', $t->id);
                        } elseif ((float) $t->amountout > 0 && (int) $t->refundid > 0) {
                            self::add('refund', $t->id);
                        }
                    }
                }

                if (Settings::enabled('sync_credit')) {
                    $credit = Capsule::table('tblinvoices')
                        ->join('mod_firmvera_map as inv', function ($j) {
                            $j->on('inv.local_id', '=', 'tblinvoices.id')->where('inv.entity', '=', 'invoice');
                        })
                        ->leftJoin('mod_firmvera_map as cr', function ($j) {
                            $j->on('cr.local_id', '=', 'tblinvoices.id')->where('cr.entity', '=', 'credit');
                        })
                        // Already in the queue: one FirmVera rejected stays failed until staff click Retry
                        ->leftJoin('mod_firmvera_queue as q', function ($j) {
                            $j->on('q.local_id', '=', 'tblinvoices.id')->where('q.entity', '=', 'credit');
                        })
                        ->whereNull('q.id')
                        ->where('tblinvoices.credit', '>', 0)
                        ->where('inv.remote_state', 'issued')
                        ->whereRaw('ROUND(tblinvoices.credit * 100) > COALESCE(cr.amount_cents, 0)')
                        ->pluck('tblinvoices.id');
                    foreach ($credit as $iid) {
                        self::add('credit', $iid);
                    }
                }
            }
            Settings::setState('last_tx_id', max($last, $maxTx));
        } catch (\Throwable $e) {
            Log::error('Scan for new payments failed: ' . $e->getMessage());
        }
    }

    public static function counts()
    {
        $rows = Capsule::table('mod_firmvera_queue')
            ->select('status', Capsule::raw('COUNT(*) as n'))
            ->groupBy('status')
            ->get();
        $out = ['pending' => 0, 'failed' => 0, 'needs_link' => 0];
        foreach ($rows as $r) {
            $out[$r->status] = (int) $r->n;
        }
        return $out;
    }

    /**
     * Send queued work.
     *
     * @param int  $maxWrites  stop after this many API writes
     * @param bool $throttle   sleep between writes (for long runs from the admin page or CLI)
     * @param int  $maxSeconds stop after this many seconds
     * @return array{writes:int,done:int,failed:int,paused:bool}
     */
    public static function run($maxWrites = 25, $throttle = false, $maxSeconds = 50)
    {
        $summary = ['writes' => 0, 'done' => 0, 'failed' => 0, 'paused' => false];

        if (!Settings::api()->isConfigured()) {
            return $summary;
        }

        self::scan();

        $pauseUntil = (int) Settings::state('pause_until', 0);
        if ($pauseUntil > time()) {
            $summary['paused'] = true;
            return $summary;
        }

        // Simple lock so cron and the admin button never run at the same time.
        $lock = (int) Settings::state('lock', 0);
        if ($lock > time() - 600) {
            return $summary;
        }
        Settings::setState('lock', time());

        $started = time();
        $sync = new Sync(Settings::api());

        try {
            while ($summary['writes'] < $maxWrites && (time() - $started) < $maxSeconds) {
                $row = Capsule::table('mod_firmvera_queue')
                    ->where('status', 'pending')
                    ->where('available_at', '<=', time())
                    ->orderBy('priority')
                    ->orderBy('id')
                    ->first();
                if (!$row) {
                    break;
                }

                $res = $sync->run($row->entity, (int) $row->local_id, $row->link_id);
                $summary['writes'] += $res['writes'];

                switch ($res['result']) {
                    case 'done':
                    case 'skip':
                        Capsule::table('mod_firmvera_queue')->where('id', $row->id)->delete();
                        $summary['done']++;
                        break;

                    case 'paused':
                        // 429: stop everything until FirmVera says we can continue.
                        Settings::setState('pause_until', time() + max(60, (int) $res['retryAfter']));
                        Capsule::table('mod_firmvera_queue')->where('id', $row->id)->update([
                            'available_at' => time() + max(60, (int) $res['retryAfter']),
                            'updated_at' => time(),
                        ]);
                        Log::info('FirmVera rate limit reached. Pausing for ' . max(60, (int) $res['retryAfter']) . ' seconds.');
                        $summary['paused'] = true;
                        break 2;

                    case 'needs_link':
                        Capsule::table('mod_firmvera_queue')->where('id', $row->id)->update([
                            'status' => 'needs_link',
                            'last_error' => $res['error'],
                            'updated_at' => time(),
                        ]);
                        $summary['failed']++;
                        break;

                    case 'retry':
                        $attempts = (int) $row->attempts + 1;
                        $failed = $attempts >= self::MAX_ATTEMPTS;
                        Capsule::table('mod_firmvera_queue')->where('id', $row->id)->update([
                            'status' => $failed ? 'failed' : 'pending',
                            'attempts' => $attempts,
                            'last_error' => $res['error'],
                            // 1, 2, 4, 8 ... minutes, capped at 6 hours
                            'available_at' => time() + min(21600, 60 * (1 << min($attempts, 9))),
                            'updated_at' => time(),
                        ]);
                        if ($failed) {
                            $summary['failed']++;
                        }
                        break;

                    case 'failed':
                    default:
                        Capsule::table('mod_firmvera_queue')->where('id', $row->id)->update([
                            'status' => 'failed',
                            'attempts' => (int) $row->attempts + 1,
                            'last_error' => $res['error'],
                            'updated_at' => time(),
                        ]);
                        $summary['failed']++;
                        break;
                }

                if ($throttle && $res['writes'] > 0) {
                    usleep(self::WRITE_GAP_US * $res['writes']);
                }
                Settings::setState('lock', time());
            }
        } finally {
            Settings::setState('lock', 0);
            Settings::setState('last_run', time());
        }

        return $summary;
    }
}
