<?php
/**
 * Turns WHMCS records into FirmVera sync requests.
 *
 * One public entry point, run($entity, $localId), used by the queue.
 * Every external ID is built from the WHMCS record ID, so it never changes
 * when names or emails change: {prefix}-client-12, {prefix}-invoice-1042 ...
 */

namespace FirmVera\Whmcs;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

class Sync
{
    const ZERO_DECIMAL = ['BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'UYI', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];
    const THREE_DECIMAL = ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'];

    const CYCLE_MONTHS = [
        'monthly' => 1,
        'quarterly' => 3,
        'semi-annually' => 6,
        'annually' => 12,
        'biennially' => 24,
        'triennially' => 36,
    ];

    /** @var Api */
    private $api;
    private $prefix;
    private $writes = 0;
    private $currencyCache = [];

    public function __construct(Api $api)
    {
        $this->api = $api;
        $this->prefix = Settings::prefix();
    }

    /**
     * @return array{result:string,writes:int,error:string,retryAfter:int}
     *   result: done, skip, retry, failed, needs_link, paused
     */
    public function run($entity, $localId, $linkId = null)
    {
        $this->writes = 0;
        try {
            switch ($entity) {
                case 'company':
                    $r = $this->company($localId, $linkId);
                    break;
                case 'contact_primary':
                    $r = $this->primaryContact($localId, $linkId);
                    break;
                case 'contact':
                    $r = $this->contact($localId, $linkId);
                    break;
                case 'invoice':
                    $r = $this->invoice($localId);
                    break;
                case 'credit':
                    $r = $this->credit($localId);
                    break;
                case 'payment':
                    $r = $this->payment($localId);
                    break;
                case 'refund':
                    $r = $this->refund($localId);
                    break;
                case 'service':
                    $r = $this->service($localId);
                    break;
                case 'renewal':
                    $r = $this->renewal($localId);
                    break;
                case 'domain_renewal':
                    $r = $this->domainRenewal($localId);
                    break;
                case 'event_ticket':
                    $r = $this->ticketEvent($localId);
                    break;
                case 'event_order':
                    $r = $this->orderEvent($localId);
                    break;
                default:
                    $r = $this->res('skip');
            }
        } catch (\Throwable $e) {
            $r = $this->res('retry', 'Internal error: ' . $e->getMessage());
            Log::error('Internal error: ' . $e->getMessage(), $entity, $localId);
        }
        $r['writes'] = $this->writes;
        return $r;
    }

    // ----------------------------------------------------------------- clients

    private function company($clientId, $linkId = null)
    {
        $client = Capsule::table('tblclients')->where('id', $clientId)->first();
        if (!$client) {
            return $this->res('skip');
        }

        $person = trim($client->firstname . ' ' . $client->lastname);
        $name = trim((string) $client->companyname) !== '' ? trim($client->companyname) : $person;
        if (mb_strlen($name) < 2) {
            $name = 'Client ' . $client->id;
        }

        $body = [
            'name' => $this->cut($name, 160),
            'legalName' => trim((string) $client->companyname) !== '' ? $this->cut($client->companyname, 160) : null,
            'email' => $this->email($client->email, 200),
            'phone' => $this->nullIfEmpty($this->cut($client->phonenumber, 50)),
            'status' => 'customer',
        ];
        if ($linkId) {
            $body['linkId'] = $linkId;
        }

        return $this->send('companies', 'company', $clientId, $this->ext('client', $clientId), $body);
    }

    private function primaryContact($clientId, $linkId = null)
    {
        $client = Capsule::table('tblclients')->where('id', $clientId)->first();
        if (!$client || trim((string) $client->firstname) === '') {
            return $this->res('skip');
        }
        $dep = $this->ensureCompany($clientId);
        if ($dep !== true) {
            return $dep;
        }
        $body = [
            'companyExternalId' => $this->ext('client', $clientId),
            'firstName' => $this->cut($client->firstname, 80),
            'lastName' => $this->nullIfEmpty($this->cut($client->lastname, 80)),
            'email' => $this->email($client->email, 200),
            'workPhone' => $this->nullIfEmpty($this->cut($client->phonenumber, 50)),
        ];
        if ($linkId) {
            $body['linkId'] = $linkId;
        }
        return $this->send('contacts', 'contact_primary', $clientId, $this->ext('client', $clientId) . '-primary', $body);
    }

    private function contact($contactId, $linkId = null)
    {
        $c = Capsule::table('tblcontacts')->where('id', $contactId)->first();
        if (!$c || trim((string) $c->firstname) === '') {
            return $this->res('skip');
        }
        $dep = $this->ensureCompany($c->userid);
        if ($dep !== true) {
            return $dep;
        }
        $body = [
            'companyExternalId' => $this->ext('client', $c->userid),
            'firstName' => $this->cut($c->firstname, 80),
            'lastName' => $this->nullIfEmpty($this->cut($c->lastname, 80)),
            'email' => $this->email($c->email, 200),
            'workPhone' => $this->nullIfEmpty($this->cut($c->phonenumber, 50)),
        ];
        if ($linkId) {
            $body['linkId'] = $linkId;
        }
        return $this->send('contacts', 'contact', $contactId, $this->ext('contact', $contactId), $body);
    }

    // ---------------------------------------------------------------- invoices

    private function invoice($invoiceId)
    {
        $inv = Capsule::table('tblinvoices')->where('id', $invoiceId)->first();
        if (!$inv) {
            return $this->res('skip');
        }
        $status = (string) $inv->status;
        $map = $this->map('invoice', $invoiceId);

        if ($status === 'Draft') {
            return $this->res('skip'); // sent once it is published
        }

        if ($status === 'Cancelled') {
            if (!$map || $map->remote_state === 'cancelled') {
                return $this->res('skip');
            }
            $r = $this->call('invoices', $this->ext('invoice', $invoiceId), ['status' => 'cancelled']);
            if ($r['ok']) {
                $this->saveMap('invoice', $invoiceId, $map->external_id, $map->remote_id, 'cancelled', $map->payload_hash, (int) $map->amount_cents);
                Log::debug('Cancelled invoices/' . $map->external_id, 'invoice', $invoiceId);
                return $this->res('done');
            }
            return $this->fromError($r, 'invoice', $invoiceId);
        }

        // Already issued in FirmVera: financial details are fixed there, so only
        // payments, credit and refunds follow from here.
        if ($map && $map->remote_state === 'issued') {
            $this->queueSettlements($invoiceId);
            return $this->res('skip');
        }

        $dep = $this->ensureCompany($inv->userid);
        if ($dep !== true) {
            return $dep;
        }

        $currency = $this->clientCurrency($inv->userid);
        $items = Capsule::table('tblinvoiceitems')->where('invoiceid', $invoiceId)->orderBy('id')->get();
        $lines = [];
        foreach ($items as $it) {
            $lines[] = [
                'description' => (string) $it->description,
                'cents' => $this->cents($it->amount, $currency),
            ];
        }
        $lines = $this->foldDiscounts($lines);
        if ($lines === null) {
            return $this->res('failed', 'Invoice lines add up to less than zero, so FirmVera cannot accept them.');
        }

        $subtotalCents = 0;
        foreach ($lines as $l) {
            $subtotalCents += $l['unitPriceCents'];
        }
        $taxCents = $this->cents((float) $inv->tax + (float) $inv->tax2, $currency);
        $taxRateBps = 0;
        if ($taxCents > 0 && $subtotalCents > 0) {
            $taxRateBps = (int) min(10000, round($taxCents / $subtotalCents * 10000));
        }

        $issuedAt = $this->ts($inv->date);
        $body = [
            'status' => 'issued',
            'companyExternalId' => $this->ext('client', $inv->userid),
            'number' => $this->cut($this->invoicePrefix() . (trim((string) $inv->invoicenum) !== '' ? $inv->invoicenum : (string) $inv->id), 80),
            'currency' => $currency,
            'issuedAt' => $issuedAt ? min($issuedAt, time()) : time(),
            'dueDate' => $this->ts($inv->duedate),
            'recipientEmail' => $this->clientEmail($inv->userid),
            'notes' => $this->nullIfEmpty($this->cut($inv->notes ?? '', 2000)),
            'taxRateBps' => $taxRateBps,
            'lines' => $lines,
        ];

        $r = $this->call('invoices', $this->ext('invoice', $invoiceId), $body);
        if (!$r['ok']) {
            return $this->fromError($r, 'invoice', $invoiceId);
        }
        $data = $this->data($r);
        $remoteTotal = isset($data['totalCents']) ? (int) $data['totalCents'] : $subtotalCents + $taxCents;
        $this->saveMap('invoice', $invoiceId, $this->ext('invoice', $invoiceId), $data['id'] ?? null, 'issued', self::hash($body), $remoteTotal);

        $whmcsTotal = $subtotalCents + $taxCents;
        if (abs($remoteTotal - $whmcsTotal) > 1) {
            Log::info('Invoice total differs: WHMCS ' . $whmcsTotal . ', FirmVera ' . $remoteTotal . ' (minor units). Usually a tax rounding difference.', 'invoice', $invoiceId);
        }

        Log::debug('Created invoices/' . $this->ext('invoice', $invoiceId) . ' (total ' . $remoteTotal . ')', 'invoice', $invoiceId);
        $this->queueSettlements($invoiceId);
        return $this->res('done');
    }

    /**
     * FirmVera lines can't be negative. WHMCS adds promotions as negative lines,
     * so each discount is taken off the item above it (or the largest items).
     *
     * @return array|null DraftLine list, or null when the total is below zero
     */
    private function foldDiscounts(array $raw)
    {
        $lines = [];
        $negatives = [];
        foreach ($raw as $l) {
            if ($l['cents'] < 0) {
                $negatives[] = ['at' => count($lines) - 1, 'cents' => -$l['cents'], 'description' => $l['description']];
            } else {
                $lines[] = $l;
            }
        }

        foreach ($negatives as $neg) {
            $left = $neg['cents'];
            $order = [];
            if ($neg['at'] >= 0) {
                $order[] = $neg['at'];
            }
            $byAmount = array_keys($lines);
            usort($byAmount, function ($a, $b) use ($lines) {
                return $lines[$b]['cents'] <=> $lines[$a]['cents'];
            });
            foreach ($byAmount as $i) {
                if (!in_array($i, $order, true)) {
                    $order[] = $i;
                }
            }
            foreach ($order as $i) {
                if ($left <= 0) {
                    break;
                }
                $take = min($left, $lines[$i]['cents']);
                if ($take <= 0) {
                    continue;
                }
                $lines[$i]['cents'] -= $take;
                $left -= $take;
                $label = trim(preg_replace('/\s+/', ' ', $neg['description']));
                $lines[$i]['description'] .= ' (less ' . ($label !== '' ? $label : 'discount') . ')';
            }
            if ($left > 0) {
                return null;
            }
        }

        if (!$lines) {
            $lines[] = ['description' => 'Invoice total', 'cents' => 0];
        }

        // FirmVera allows 100 lines; anything beyond that is combined into the last line.
        if (count($lines) > 100) {
            $extra = array_splice($lines, 99);
            $sum = 0;
            foreach ($extra as $e) {
                $sum += $e['cents'];
            }
            $lines[] = ['description' => count($extra) . ' more items', 'cents' => $sum];
        }

        $out = [];
        foreach ($lines as $l) {
            $desc = trim(preg_replace('/\s+/', ' ', strip_tags((string) $l['description'])));
            $out[] = [
                'description' => $this->cut($desc !== '' ? $desc : 'Item', 500),
                'quantity' => 1,
                'unitPriceCents' => max(0, min(100000000, (int) $l['cents'])),
            ];
        }
        return $out;
    }

    /** Queue everything paid against an invoice. Already-sent items are skipped without an API call. */
    private function queueSettlements($invoiceId)
    {
        if (Settings::enabled('sync_payments')) {
            $tx = Capsule::table('tblaccounts')->where('invoiceid', $invoiceId)->orderBy('id')->get();
            foreach ($tx as $t) {
                if ((float) $t->amountin > 0) {
                    Queue::add('payment', $t->id);
                } elseif ((float) $t->amountout > 0 && (int) $t->refundid > 0) {
                    Queue::add('refund', $t->id);
                }
            }
            if (Settings::enabled('sync_credit')) {
                $credit = Capsule::table('tblinvoices')->where('id', $invoiceId)->value('credit');
                if ((float) $credit > 0) {
                    Queue::add('credit', $invoiceId);
                }
            }
        }
    }

    // ------------------------------------------------------- payments & refunds

    private function payment($txId)
    {
        if ($this->map('payment', $txId)) {
            return $this->res('skip');
        }
        $t = Capsule::table('tblaccounts')->where('id', $txId)->first();
        if (!$t || (float) $t->amountin <= 0 || (int) $t->invoiceid <= 0) {
            return $this->res('skip');
        }
        $dep = $this->ensureInvoice($t->invoiceid);
        if ($dep !== true) {
            return $dep;
        }
        $inv = Capsule::table('tblinvoices')->where('id', $t->invoiceid)->first();
        $currency = $this->clientCurrency($inv->userid);
        $amount = $this->cents($t->amountin, $currency);
        $remaining = $this->remaining($t->invoiceid);
        if ($remaining <= 0) {
            Log::info('Payment not sent: the FirmVera invoice is already fully paid (WHMCS keeps overpayments as credit).', 'payment', $txId);
            return $this->res('skip');
        }
        if ($amount > $remaining) {
            Log::info('Payment capped at the invoice balance: ' . $amount . ' to ' . $remaining . ' (minor units).', 'payment', $txId);
            $amount = $remaining;
        }

        $ref = $this->prefix . '-tx-' . $t->id;
        if (trim((string) $t->transid) !== '') {
            $ref .= ':' . preg_replace('/\s+/', '', $t->transid);
        }
        $settled = $this->ts($t->date) ?: time();
        $body = [
            'invoiceExternalId' => $this->ext('invoice', $t->invoiceid),
            'status' => 'settled',
            'transactionReference' => $this->cut($ref, 160),
            'settledAt' => min($settled, time()),
            'amountCents' => $amount,
            'currency' => $currency,
        ];
        $ext = $this->ext('payment', $txId);
        $r = $this->call('payments', $ext, $body);
        if (!$r['ok']) {
            return $this->fromError($r, 'payment', $txId);
        }
        $data = $this->data($r);
        $this->saveMap('payment', $txId, $ext, $data['id'] ?? null, 'settled', null, $amount, (int) $t->invoiceid);
        Log::debug('Recorded payments/' . $ext . ' (' . $amount . ')', 'payment', $txId);
        return $this->res('done');
    }

    /** Credit applied from the client's credit balance is recorded as a settled payment. */
    private function credit($invoiceId)
    {
        $inv = Capsule::table('tblinvoices')->where('id', $invoiceId)->first();
        if (!$inv || (float) $inv->credit <= 0) {
            return $this->res('skip');
        }
        // Newer WHMCS versions record applied credit as a transaction ("Applied Credit
        // Note funded by Client Credit"). Those are sent as normal payments, so the
        // invoice credit field must not be counted a second time.
        $creditTx = Capsule::table('tblaccounts')
            ->where('invoiceid', $invoiceId)
            ->where('amountin', '>', 0)
            ->where('description', 'like', '%Credit%')
            ->where(function ($q) {
                $q->whereNull('gateway')->orWhere('gateway', '');
            })
            ->exists();
        if ($creditTx) {
            return $this->res('skip');
        }
        $dep = $this->ensureInvoice($invoiceId);
        if ($dep !== true) {
            return $dep;
        }
        $currency = $this->clientCurrency($inv->userid);
        $creditCents = $this->cents($inv->credit, $currency);
        $map = $this->map('credit', $invoiceId);
        $sent = $map ? (int) $map->amount_cents : 0;
        $delta = $creditCents - $sent;
        if ($delta <= 0) {
            if ($delta < 0) {
                Log::info('Credit on this invoice went down in WHMCS. FirmVera keeps payments already recorded, so check the invoice there.', 'credit', $invoiceId);
            }
            return $this->res('skip');
        }
        $remaining = $this->remaining($invoiceId);
        $amount = min($delta, $remaining);
        if ($amount <= 0) {
            return $this->res('skip');
        }
        $seq = $map ? ((int) $map->remote_state + 1) : 1;
        $ext = $this->ext('credit', $invoiceId) . '-' . $seq;
        $body = [
            'invoiceExternalId' => $this->ext('invoice', $invoiceId),
            'status' => 'settled',
            'transactionReference' => $ext,
            'settledAt' => time(),
            'amountCents' => $amount,
            'currency' => $currency,
        ];
        $r = $this->call('payments', $ext, $body);
        if (!$r['ok']) {
            return $this->fromError($r, 'credit', $invoiceId);
        }
        $this->saveMap('credit', $invoiceId, $this->ext('credit', $invoiceId), null, (string) $seq, null, $sent + $amount, $invoiceId);
        Log::debug('Recorded applied credit as payments/' . $ext . ' (' . $amount . ')', 'credit', $invoiceId);
        return $this->res('done');
    }

    private function refund($txId)
    {
        if ($this->map('refund', $txId)) {
            return $this->res('skip');
        }
        $t = Capsule::table('tblaccounts')->where('id', $txId)->first();
        if (!$t || (float) $t->amountout <= 0 || (int) $t->refundid <= 0 || (int) $t->invoiceid <= 0) {
            return $this->res('skip');
        }
        $paymentMap = $this->map('payment', $t->refundid);
        if (!$paymentMap) {
            Queue::add('payment', $t->refundid);
            return $this->res('retry', 'Waiting for the original payment to be sent first.');
        }
        $inv = Capsule::table('tblinvoices')->where('id', $t->invoiceid)->first();
        $currency = $this->clientCurrency($inv ? $inv->userid : 0);
        $amount = $this->cents($t->amountout, $currency);

        $alreadyRefunded = 0;
        $others = Capsule::table('mod_firmvera_map')->where('entity', 'refund')->where('parent_id', $t->invoiceid)->get();
        foreach ($others as $o) {
            $orig = Capsule::table('tblaccounts')->where('id', $o->local_id)->value('refundid');
            if ((int) $orig === (int) $t->refundid) {
                $alreadyRefunded += (int) $o->amount_cents;
            }
        }
        $refundable = (int) $paymentMap->amount_cents - $alreadyRefunded;
        if ($refundable <= 0) {
            return $this->res('skip');
        }
        $amount = min($amount, $refundable);

        $ref = $this->prefix . '-tx-' . $t->id;
        if (trim((string) $t->transid) !== '') {
            $ref .= ':' . preg_replace('/\s+/', '', $t->transid);
        }
        $settled = $this->ts($t->date) ?: time();
        $body = [
            'invoiceExternalId' => $this->ext('invoice', $t->invoiceid),
            'paymentExternalId' => $paymentMap->external_id,
            'status' => 'settled',
            'transactionReference' => $this->cut($ref, 160),
            'settledAt' => min($settled, time()),
            'amountCents' => $amount,
            'currency' => $currency,
            'reason' => $this->nullIfEmpty($this->cut($t->description, 500)),
        ];
        $ext = $this->ext('refund', $txId);
        $r = $this->call('refunds', $ext, $body);
        if (!$r['ok']) {
            return $this->fromError($r, 'refund', $txId);
        }
        $data = $this->data($r);
        $this->saveMap('refund', $txId, $ext, $data['id'] ?? null, 'settled', null, $amount, (int) $t->invoiceid);
        Log::debug('Recorded refunds/' . $ext . ' (' . $amount . ')', 'refund', $txId);
        return $this->res('done');
    }

    // ---------------------------------------------------- services & renewals

    private function serviceRow($serviceId)
    {
        return Capsule::table('tblhosting')
            ->leftJoin('tblproducts', 'tblproducts.id', '=', 'tblhosting.packageid')
            ->where('tblhosting.id', $serviceId)
            ->select('tblhosting.*', 'tblproducts.name as product_name', 'tblproducts.type as product_type')
            ->first();
    }

    private function serviceName($s)
    {
        $name = trim((string) $s->product_name) !== '' ? $s->product_name : 'Service ' . $s->id;
        if (trim((string) $s->domain) !== '') {
            $name .= ' - ' . $s->domain;
        }
        return $name;
    }

    private function monthlyCents($amount, $cycle, $currency)
    {
        $key = strtolower(trim((string) $cycle));
        if (!isset(self::CYCLE_MONTHS[$key])) {
            return 0; // one time, free
        }
        return (int) round($this->cents($amount, $currency) / self::CYCLE_MONTHS[$key]);
    }

    private function service($serviceId)
    {
        $s = $this->serviceRow($serviceId);
        if (!$s) {
            return $this->res('skip');
        }
        $map = $this->map('service', $serviceId);
        $statusMap = [
            'Active' => 'active',
            'Suspended' => 'paused',
            'Terminated' => 'cancelled',
            'Cancelled' => 'cancelled',
            'Completed' => 'cancelled',
            'Fraud' => 'cancelled',
        ];
        $status = $statusMap[$s->domainstatus] ?? null;
        if ($status === null || ($status === 'cancelled' && !$map)) {
            return $this->res('skip'); // pending, or closed before it was ever sent
        }

        $dep = $this->ensureCompany($s->userid);
        if ($dep !== true) {
            return $dep;
        }

        $currency = $this->clientCurrency($s->userid);
        $qty = isset($s->qty) && (int) $s->qty > 0 ? (int) $s->qty : 1;
        $monthly = $this->monthlyCents($s->amount, $s->billingcycle, $currency);
        $categories = [
            'hostingaccount' => 'hosting',
            'reselleraccount' => 'reseller_hosting',
            'server' => 'server',
        ];
        $body = [
            'companyExternalId' => $this->ext('client', $s->userid),
            'name' => $this->cut($this->serviceName($s), 180),
            'category' => $categories[$s->product_type] ?? 'managed_service',
            'currency' => $currency,
            'quantity' => min(100000, $qty),
            'unitPriceCents' => (int) round($monthly / $qty),
            'status' => $status,
            'startedAt' => $this->ts($s->regdate),
            'endedAt' => $status === 'cancelled' ? ($this->ts($s->termination_date ?? null) ?: time()) : null,
        ];
        return $this->send('services', 'service', $serviceId, $this->ext('service', $serviceId), $body);
    }

    private function renewal($serviceId)
    {
        $s = $this->serviceRow($serviceId);
        if (!$s) {
            return $this->res('skip');
        }
        $map = $this->map('renewal', $serviceId);
        $recurring = isset(self::CYCLE_MONTHS[strtolower(trim((string) $s->billingcycle))]);
        $closed = in_array($s->domainstatus, ['Terminated', 'Cancelled', 'Completed', 'Fraud'], true);
        if (!$recurring || (!in_array($s->domainstatus, ['Active', 'Suspended'], true) && !($closed && $map))) {
            return $this->res('skip');
        }
        $renewalDate = $this->ts($s->nextduedate);
        if (!$renewalDate) {
            return $this->res('skip');
        }
        $dep = $this->ensureCompany($s->userid);
        if ($dep !== true) {
            return $dep;
        }
        $currency = $this->clientCurrency($s->userid);
        $body = [
            'companyExternalId' => $this->ext('client', $s->userid),
            'contractName' => $this->cut($this->serviceName($s), 180),
            'renewalDate' => $renewalDate,
            'currency' => $currency,
            'currentMrrCents' => $this->monthlyCents($s->amount, $s->billingcycle, $currency),
        ];
        if ($closed) {
            $body['stage'] = 'cancelled';
        }
        return $this->send('renewals', 'renewal', $serviceId, $this->ext('renewal', $serviceId), $body);
    }

    private function domainRenewal($domainId)
    {
        $d = Capsule::table('tbldomains')->where('id', $domainId)->first();
        if (!$d) {
            return $this->res('skip');
        }
        $map = $this->map('domain_renewal', $domainId);
        $closed = in_array($d->status, ['Cancelled', 'Expired', 'Transferred Away', 'Fraud'], true);
        if ($d->status !== 'Active' && !($closed && $map)) {
            return $this->res('skip');
        }
        $renewalDate = $this->ts($d->nextduedate);
        if (!$renewalDate) {
            return $this->res('skip');
        }
        $dep = $this->ensureCompany($d->userid);
        if ($dep !== true) {
            return $dep;
        }
        $currency = $this->clientCurrency($d->userid);
        $years = max(1, (int) $d->registrationperiod);
        $body = [
            'companyExternalId' => $this->ext('client', $d->userid),
            'contractName' => $this->cut('Domain renewal - ' . $d->domain, 180),
            'renewalDate' => $renewalDate,
            'currency' => $currency,
            'currentMrrCents' => (int) round($this->cents($d->recurringamount, $currency) / (12 * $years)),
        ];
        if ($closed) {
            $body['stage'] = 'cancelled';
        }
        return $this->send('renewals', 'domain_renewal', $domainId, $this->ext('domain', $domainId), $body);
    }

    // ------------------------------------------------------------ timeline

    private function ticketEvent($ticketId)
    {
        if ($this->map('event_ticket', $ticketId)) {
            return $this->res('skip');
        }
        $t = Capsule::table('tbltickets')->where('id', $ticketId)->first();
        if (!$t || (int) $t->userid <= 0) {
            return $this->res('skip');
        }
        $dep = $this->ensureCompany($t->userid);
        if ($dep !== true) {
            return $dep;
        }
        $body = [
            'companyExternalId' => $this->ext('client', $t->userid),
            'eventType' => 'whmcs.ticket_opened',
            'subject' => $this->cut('Ticket #' . $t->tid . ' opened: ' . $t->title, 200),
            'occurredAt' => min($this->ts($t->date) ?: time(), time()),
        ];
        return $this->send('timeline-events', 'event_ticket', $ticketId, $this->ext('ticket', $ticketId), $body);
    }

    private function orderEvent($orderId)
    {
        if ($this->map('event_order', $orderId)) {
            return $this->res('skip');
        }
        $o = Capsule::table('tblorders')->where('id', $orderId)->first();
        if (!$o || (int) $o->userid <= 0) {
            return $this->res('skip');
        }
        $dep = $this->ensureCompany($o->userid);
        if ($dep !== true) {
            return $dep;
        }
        $currency = $this->clientCurrency($o->userid);
        $body = [
            'companyExternalId' => $this->ext('client', $o->userid),
            'eventType' => 'whmcs.order_placed',
            'subject' => $this->cut('Order #' . $o->ordernum . ' placed (' . number_format((float) $o->amount, 2) . ' ' . $currency . ')', 200),
            'occurredAt' => min($this->ts($o->date) ?: time(), time()),
        ];
        return $this->send('timeline-events', 'event_order', $orderId, $this->ext('order', $orderId), $body);
    }

    // ------------------------------------------------------------ helpers

    /** Make sure the client exists in FirmVera before something refers to it. */
    private function ensureCompany($clientId)
    {
        if ($this->map('company', $clientId)) {
            return true;
        }
        // Already waiting for the admin to link it: don't ask FirmVera again
        $waiting = Capsule::table('mod_firmvera_queue')->where('entity', 'company')
            ->where('local_id', (int) $clientId)->where('status', 'needs_link')->exists();
        if ($waiting) {
            return $this->res('retry', 'Waiting for client #' . $clientId . ' to be linked in FirmVera.');
        }
        $r = $this->company($clientId);
        if ($r['result'] === 'done' || $r['result'] === 'skip') {
            return $this->map('company', $clientId) ? true : $this->res('skip');
        }
        if ($r['result'] === 'needs_link') {
            Queue::add('company', $clientId);
            Capsule::table('mod_firmvera_queue')->where('entity', 'company')->where('local_id', $clientId)
                ->update(['status' => 'needs_link', 'last_error' => $r['error'], 'updated_at' => time()]);
            return $this->res('retry', 'Waiting for client #' . $clientId . ' to be linked in FirmVera.');
        }
        return $r;
    }

    private function ensureInvoice($invoiceId)
    {
        $map = $this->map('invoice', $invoiceId);
        if ($map && $map->remote_state === 'issued') {
            return true;
        }
        if ($map && $map->remote_state === 'cancelled') {
            return $this->res('skip');
        }
        $r = $this->invoice($invoiceId);
        $map = $this->map('invoice', $invoiceId);
        if ($map && $map->remote_state === 'issued') {
            return true;
        }
        if ($r['result'] === 'skip') {
            return $this->res('skip');
        }
        return $r;
    }

    /** What is still owed on the FirmVera invoice, from what this addon has sent. */
    private function remaining($invoiceId)
    {
        $map = $this->map('invoice', $invoiceId);
        $total = $map ? (int) $map->amount_cents : 0;
        $paid = (int) Capsule::table('mod_firmvera_map')
            ->where('parent_id', $invoiceId)
            ->whereIn('entity', ['payment', 'credit'])
            ->sum('amount_cents');
        return $total - $paid;
    }

    /** Send a create-or-update record, skipping the API call when nothing changed. */
    private function send($resource, $entity, $localId, $externalId, array $body)
    {
        $hash = self::hash($body);
        $map = $this->map($entity, $localId);
        if ($map && $map->payload_hash === $hash) {
            return $this->res('skip');
        }
        $r = $this->call($resource, $externalId, $body);
        if (!$r['ok']) {
            return $this->fromError($r, $entity, $localId);
        }
        $data = $this->data($r);
        $this->saveMap($entity, $localId, $externalId, $data['id'] ?? ($map->remote_id ?? null), 'synced', $hash, 0);
        Log::debug(($r['status'] === 201 ? 'Created' : 'Updated') . ' ' . $resource . '/' . $externalId, $entity, $localId);
        return $this->res('done');
    }

    private function call($resource, $externalId, array $body)
    {
        $this->writes++;
        return $this->api->sync($resource, $externalId, $body);
    }

    private function fromError(array $r, $entity, $localId)
    {
        $msg = 'HTTP ' . $r['status'] . ': ' . $r['error'] . ($r['code'] !== '' ? ' (' . $r['code'] . ')' : '');
        if ($r['status'] === 429) {
            $out = $this->res('paused', $msg);
            $out['retryAfter'] = $r['retryAfter'];
            return $out;
        }
        if ($r['status'] === 409 && stripos($r['error'], 'bound to another external ID') !== false) {
            Log::error('That FirmVera record is already linked to a different record on this API key. ' . $msg, $entity, $localId);
            return $this->res('needs_link', 'That FirmVera record is already linked to a different record on this API key. '
                . 'Use a separate FirmVera API key for each install, or link a different FirmVera record. ' . $msg);
        }
        if ($r['status'] === 409 && $entity === 'invoice' && stripos($r['error'], 'invoice number') !== false) {
            Log::error($msg, $entity, $localId);
            return $this->res('failed', 'Another invoice in FirmVera already uses this number. If another billing system '
                . 'also sends invoices to this workspace, set an Invoice number prefix in the addon settings, then click Retry. ' . $msg);
        }
        if ($r['status'] === 409 && in_array($entity, ['company', 'contact', 'contact_primary'], true)) {
            Log::info('Possible match already in FirmVera. Link it on the addon page. ' . $msg, $entity, $localId);
            return $this->res('needs_link', 'FirmVera already has a matching record. Enter its FirmVera ID to link it, or skip. ' . $msg);
        }
        if ($r['status'] === 0 || $r['status'] >= 500 || $r['status'] === 401 || $r['status'] === 403) {
            Log::error($msg, $entity, $localId);
            return $this->res('retry', $msg);
        }
        Log::error($msg, $entity, $localId);
        return $this->res('failed', $msg);
    }

    /** Change detection only (not security): first 40 hex chars of SHA-256. */
    private static function hash(array $body)
    {
        return substr(hash('sha256', (string) json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE)), 0, 40);
    }

    private function res($result, $error = '')
    {
        return ['result' => $result, 'writes' => 0, 'error' => $error, 'retryAfter' => 0];
    }

    private function data(array $r)
    {
        return is_array($r['body']) && isset($r['body']['data']) && is_array($r['body']['data']) ? $r['body']['data'] : [];
    }

    private function map($entity, $localId)
    {
        return Capsule::table('mod_firmvera_map')->where('entity', $entity)->where('local_id', (int) $localId)->first();
    }

    private function saveMap($entity, $localId, $externalId, $remoteId, $state, $hash, $amountCents, $parentId = 0)
    {
        $row = [
            'external_id' => $externalId,
            'remote_id' => $remoteId,
            'remote_state' => $state,
            'payload_hash' => $hash,
            'amount_cents' => (int) $amountCents,
            'parent_id' => (int) $parentId,
            'synced_at' => time(),
        ];
        $exists = Capsule::table('mod_firmvera_map')->where('entity', $entity)->where('local_id', (int) $localId)->exists();
        if ($exists) {
            Capsule::table('mod_firmvera_map')->where('entity', $entity)->where('local_id', (int) $localId)->update($row);
        } else {
            Capsule::table('mod_firmvera_map')->insert($row + ['entity' => $entity, 'local_id' => (int) $localId]);
        }
    }

    private function ext($type, $id)
    {
        return $this->prefix . '-' . $type . '-' . (int) $id;
    }

    private function invoicePrefix()
    {
        $p = trim((string) Settings::get('invoice_prefix', ''));
        return preg_match('/^[A-Za-z0-9_.\/#-]{1,20}$/', $p) ? $p : '';
    }

    private function clientCurrency($clientId)
    {
        $clientId = (int) $clientId;
        if (isset($this->currencyCache[$clientId])) {
            return $this->currencyCache[$clientId];
        }
        $code = null;
        $currencyId = (int) Capsule::table('tblclients')->where('id', $clientId)->value('currency');
        if ($currencyId > 0) {
            $code = Capsule::table('tblcurrencies')->where('id', $currencyId)->value('code');
        }
        if (!$code) {
            $code = Capsule::table('tblcurrencies')->where('default', 1)->value('code');
        }
        $code = strtoupper(trim((string) $code));
        if (!preg_match('/^[A-Z]{3}$/', $code)) {
            $code = strtoupper((string) Settings::get('default_currency', 'USD')) ?: 'USD';
        }
        return $this->currencyCache[$clientId] = $code;
    }

    private function clientEmail($clientId)
    {
        return $this->email(Capsule::table('tblclients')->where('id', $clientId)->value('email'), 254);
    }

    private function cents($amount, $currency)
    {
        $decimals = 2;
        if (in_array($currency, self::ZERO_DECIMAL, true)) {
            $decimals = 0;
        } elseif (in_array($currency, self::THREE_DECIMAL, true)) {
            $decimals = 3;
        }
        return (int) round((float) $amount * (10 ** $decimals));
    }

    /** WHMCS dates are Y-m-d (or Y-m-d H:i:s). Empty and zero dates return null. */
    private function ts($date)
    {
        $date = trim((string) $date);
        if ($date === '' || strpos($date, '0000-00-00') === 0) {
            return null;
        }
        $t = strtotime($date);
        return $t && $t > 0 ? $t : null;
    }

    private function email($value, $max)
    {
        $value = trim((string) $value);
        if ($value === '' || strlen($value) > $max || !filter_var($value, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        return $value;
    }

    private function cut($value, $max)
    {
        $value = trim(html_entity_decode((string) $value, ENT_QUOTES, 'UTF-8'));
        return mb_strlen($value) > $max ? mb_substr($value, 0, $max) : $value;
    }

    private function nullIfEmpty($value)
    {
        return ($value === null || $value === '') ? null : $value;
    }
}
