<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FeeLedger
{
    public function __construct(private FinanceService $finance) {}

    public static function cents($value): int
    {
        $raw = (string) ($value ?? 0);
        if (! preg_match('/^\d{1,10}(\.\d{1,2})?$/', $raw)) {
            throw ValidationException::withMessages(['amount' => 'Invalid stored payment amount. Review the ledger before posting.']);
        }
        $parts = explode('.', $raw);

        return (int) $parts[0] * 100 + (int) str_pad($parts[1] ?? '', 2, '0');
    }

    public static function money(int $cents): string
    {
        return ($cents < 0 ? '-' : '').intdiv(abs($cents), 100).'.'.str_pad(abs($cents) % 100, 2, '0', STR_PAD_LEFT);
    }

    private function charges()
    {
        $session = $this->finance->session();
        $pairs = $this->finance->register->context->pairs()->select('cs.class_id', 'cs.section_id')->distinct();

        return DB::table('student_fees_master as m')
            ->join('student_session as e', 'e.id', '=', 'm.student_session_id')
            ->joinSub($pairs, 'p', fn ($j) => $j->on('p.class_id', '=', 'e.class_id')->on('p.section_id', '=', 'e.section_id'))
            ->join('students as s', 's.id', '=', 'e.student_id')
            ->join('fee_groups_feetype as f', 'f.fee_session_group_id', '=', 'm.fee_session_group_id')
            ->join('feetype as t', 't.id', '=', 'f.feetype_id')->join('fee_groups as g', 'g.id', '=', 'f.fee_groups_id')
            ->leftJoin('student_fees_deposite as d', fn ($j) => $j->on('d.student_fees_master_id', '=', 'm.id')->on('d.fee_groups_feetype_id', '=', 'f.id'))
            ->where('e.session_id', $session)->where('f.session_id', $session)
            ->select(['m.id as master', 'f.id as line', 'e.id as enrollment', 'e.class_id', 'e.section_id', 's.firstname', 's.lastname', 's.admission_no', 's.admission_date', 'g.name as group_name', 't.type', 't.code as fee_code', 'f.due_date', 'm.is_system', 'm.amount as custom', 'f.amount', 'd.amount_detail', 'd.id as deposit', 'd.student_transport_fee_id as deposit_transport', 'f.fine_amount', 'f.fine_percentage', 'f.fine_type', 'f.fine_per_day', DB::raw('NULL as transport')]);
    }

    private function transportCharges()
    {
        $session = $this->finance->session();
        $pairs = $this->finance->register->context->pairs()->select('cs.class_id', 'cs.section_id')->distinct();

        return DB::table('student_transport_fees as a')
            ->join('student_session as e', 'e.id', '=', 'a.student_session_id')
            ->joinSub($pairs, 'p', fn ($j) => $j->on('p.class_id', '=', 'e.class_id')->on('p.section_id', '=', 'e.section_id'))
            ->join('students as s', 's.id', '=', 'e.student_id')
            ->join('transport_feemaster as t', 't.id', '=', 'a.transport_feemaster_id')
            ->join('route_pickup_point as rp', 'rp.id', '=', 'a.route_pickup_point_id')
            ->leftJoin('student_fees_deposite as d', 'd.student_transport_fee_id', '=', 'a.id')
            ->where('e.session_id', $session)->where('t.session_id', $session)
            ->where(fn ($q) => $q->whereNull('rp.session_id')->orWhere('rp.session_id', $session))
            ->select([DB::raw('NULL as master'), DB::raw('NULL as line'), 'a.id as transport', 'e.id as enrollment', 'e.class_id', 'e.section_id',
                's.firstname', 's.lastname', 's.admission_no', 's.admission_date', DB::raw("'Transport' as group_name"), 't.month as type', DB::raw('NULL as fee_code'),
                't.due_date', DB::raw('0 as is_system'), DB::raw('NULL as custom'), 'rp.fees as amount', 'd.amount_detail',
                'd.id as deposit', 'd.student_fees_master_id as deposit_master', 'd.fee_groups_feetype_id as deposit_line', 't.fine_amount', 't.fine_percentage', 't.fine_type', DB::raw('0 as fine_per_day')]);
    }

    /**
     * Offline requests refer to one exact regular fee line or one transport charge.
     * Both are looked up in the same scoped ledger used for reporting.
     */
    private function offlineCharge(object $payment, bool $lock = false): object
    {
        $transport = (int) $payment->student_transport_fee_id;
        $master = (int) $payment->student_fees_master_id;
        $line = (int) $payment->fee_groups_feetype_id;
        $this->finance->ensure($transport > 0 ? $master === 0 && $line === 0 : $master > 0 && $line > 0,
            'This payment request has an invalid or ambiguous fee assignment.');
        $query = $transport > 0
            ? $this->transportCharges()->where('a.id', $transport)
            : $this->charges()->where('m.id', $master)->where('f.id', $line);
        $query->where('e.id', $payment->student_session_id);
        if ($lock) $query->lockForUpdate();
        $rows = $query->get();
        $this->finance->ensure($rows->count() === 1, $rows->isEmpty()
            ? 'This fee assignment is missing or outside the selected academic session.'
            : 'Duplicate fee deposits require reconciliation before approving this request.');

        $row = $rows->first();
        if (! $row->transport) $this->ensureNotForwarded((int) $row->enrollment);

        return $row;
    }

    private function ensureNotForwarded(int $enrollment): void
    {
        $this->finance->ensure(! app(FeeCarryForwardService::class)->sourceIsForwarded($enrollment),
            'This source enrollment balance was carried forward. Reconcile the carry-forward record before changing fee payments.');
    }

    private function offlineAmounts(object $row, object $payment, array $entries): array
    {
        [$charge, $paid, $discount, $due] = $this->balance($row, $entries);
        $submitted = self::cents($payment->amount);
        $this->finance->ensure($submitted > 0, 'The original submitted amount is not positive.');
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $payment->payment_date);
        $this->finance->ensure($date && $date->format('Y-m-d') === $payment->payment_date
            && $payment->payment_date <= today()->toDateString(), 'The request has an invalid payment date.');
        $fine = FeePenalty::suggested($row, $entries, $payment->payment_date);

        // Never recommend a negative or zero principal. Any split is reviewed
        // explicitly and must preserve the amount already received.
        $suggestedFine = min($fine, max(0, $submitted - 1));
        return [
            'charge' => self::money($charge), 'paid' => self::money($paid), 'discount' => self::money($discount),
            'outstanding' => self::money($due), 'amount' => self::money($submitted - $suggestedFine),
            'fine' => self::money($suggestedFine), 'max_recommended_fine' => self::money($fine),
            'revision' => $this->revision($entries), 'can_approve' => $due > 0,
        ];
    }

    public function offlineQuote(object $payment): array
    {
        $this->finance->register->authorize('offline_bank_payments.view');
        $r = $this->offlineCharge($payment);
        $this->finance->ensure(! FeeProcessingService::blocked($r), 'An online payment for this fee is still processing. Reconcile it before approving another payment.');

        return $this->offlineAmounts($r, $payment, $this->entries($r));
    }

    /**
     * Called only by the offline review service inside its transaction, with
     * the pending request locked. Regular and transport deposits share the
     * original receipt format and the existing balance/revision arithmetic.
     */
    public function postOffline(object $payment, array $input): array
    {
        $f = $this->finance;
        $f->register->authorize('offline_bank_payments.view');
        $f->register->authorize('collect_fees.add');

        return DB::transaction(function () use ($f, $payment, $input) {
            $ctx = $f->register->context;
            $ctx->lock();
            $f->ensure((int) $input['session'] === $f->session(), 'Academic session changed. Reload before reviewing.');
            $f->ensure((string) $payment->is_active === '0' && empty($payment->invoice_id), 'This request has already been reviewed or linked to a receipt.');
            $row = $this->offlineCharge($payment, true);
            $f->ensure(! FeeProcessingService::blocked($row,true), 'An online payment for this fee is still processing. Reconcile it before approving another payment.');
            $entries = $this->entries($row);
            $quote = $this->offlineAmounts($row, $payment, $entries);
            $f->ensure($quote['revision'] === (int) $input['revision'], 'The fee ledger changed. Reload the request before approving.');
            $f->ensure($quote['can_approve'], 'The fee has no outstanding principal. Reconcile the transfer instead of posting again.');
            $amount = self::cents($input['amount']);
            $fine = self::cents($input['fine']);
            $f->ensure($amount > 0 && $amount <= self::cents($quote['outstanding']), 'Principal must be positive and cannot exceed the fee balance.');
            $f->ensure($amount + $fine === self::cents($payment->amount), 'Principal plus fine must equal the original submitted transfer amount.');
            $f->ensure($fine === self::cents($quote['fine']) || ! empty(trim((string) ($input['reply'] ?? ''))),
                'Add a review comment explaining the adjusted fine.');
            $description = 'Amount credited through offline bank payment Request ID : '.$payment->id;
            foreach ($entries as $entry) {
                $f->ensure((int) ($entry['offline_request_id'] ?? 0) !== (int) $payment->id
                    && trim((string) ($entry['description'] ?? '')) !== $description,
                    'This offline request has already been recorded in the ledger. Reconcile it before approving again.');
            }

            $i = $entries ? max(array_keys($entries)) + 1 : 1;
            $entries[$i] = ['source' => 'offline_bank', 'offline_request_id' => (int) $payment->id,
                'inv_no' => $i, 'date' => $payment->payment_date, 'amount' => self::money($amount),
                'amount_discount' => '0.00', 'amount_fine' => self::money($fine), 'payment_mode' => 'bank_payment',
                'description' => $description, 'received_by' => request()->user()->staff_id,
                'collected_by' => request()->user()->name];
            $payload = ['amount_detail' => json_encode((object) $entries, JSON_THROW_ON_ERROR)];
            $deposit = $row->deposit;
            if ($deposit) {
                DB::table('student_fees_deposite')->where('id', $deposit)->update($payload);
            } else {
                $deposit = DB::table('student_fees_deposite')->insertGetId($payload + [
                    'student_fees_master_id' => $row->master, 'fee_groups_feetype_id' => $row->line,
                    'student_transport_fee_id' => $row->transport,
                ]);
            }
            $ctx->audit('approve offline receipt','student_fees_deposite',$deposit);

            return ['receipt' => $deposit.'/'.$i];
        });
    }

    private function entries(object $row): array
    {
        if (! $row->deposit) {
            return [];
        }
        // Mixed regular/transport links are corrupt legacy data. Never count or
        // append to a receipt that belongs to two different charges.
        $this->finance->ensure(empty($row->deposit_transport) && empty($row->deposit_master) && empty($row->deposit_line),
            'Deposit #'.$row->deposit.' has conflicting fee assignment links. Reconcile it before posting or viewing totals.');
        $list = json_decode((string) $row->amount_detail, true);
        $this->finance->ensure(is_array($list), 'Unreadable payment history. Review deposit #'.$row->deposit);
        foreach ($list as $i => $entry) {
            $this->finance->ensure(is_array($entry) && isset($entry['amount'],$entry['date']) && (int) $i > 0, 'Invalid receipt in deposit #'.$row->deposit);
        }

        return $list;
    }

    public static function revisionOf(array $entries): int
    {
        return count($entries) + count(array_filter($entries, fn ($entry) => isset($entry['voided_at'])))
            + array_sum(array_map(fn ($entry) => is_array($entry['discount_events'] ?? null) ? count($entry['discount_events']) : 0, $entries));
    }

    private function revision(array $entries): int
    {
        return self::revisionOf($entries);
    }

    public function cancel(int $deposit, int $invoice, array $input): array
    {
        $f = $this->finance;
        $f->register->authorize('collect_fees.view');
        $f->register->authorize('collect_fees.delete');

        return DB::transaction(function () use ($f, $deposit, $invoice, $input) {
            $ctx = $f->register->context;
            $ctx->lock();
            $f->ensure((int) $input['session'] === $f->session(), 'Session changed. Reload before voiding.');
            $matches = $this->charges()->where('d.id', $deposit)->lockForUpdate()->get()
                ->concat($this->transportCharges()->where('d.id', $deposit)->lockForUpdate()->get());
            abort_if($matches->isEmpty(), 404);
            $f->ensure($matches->count() === 1, 'Conflicting deposit links require reconciliation before voiding.');
            $row = $matches->first();
            $f->ensure(! FeeProcessingService::blocked($row,true), 'An online payment for this fee is still processing. Reconcile it before changing the ledger.');
            if (! $row->transport) $this->ensureNotForwarded((int) $row->enrollment);
            $entries = $this->entries($row);
            $original = $entries[$invoice] ?? abort(404);
            $f->ensure(! isset($original['voided_at']) && ($original['source'] ?? null) === 'office', 'Only an active payment entered in this workspace can be voided.');
            $reason = trim($input['reason']);
            $entries[$invoice] = array_replace($original, [
                'amount' => '0.00', 'amount_discount' => '0.00', 'amount_fine' => '0.00',
                'description' => 'VOID: '.$reason, 'voided_at' => now()->toISOString(),
                'voided_by' => request()->user()->staff_id, 'original' => $original,
            ]);
            DB::table('student_fees_deposite')->where('id', $deposit)->update(['amount_detail' => json_encode((object) $entries, JSON_THROW_ON_ERROR)]);
            DB::table('student_applied_discounts')->where('student_fees_deposite_id', $deposit)->where('sub_invoice_id', $invoice)->delete();
            $ctx->audit('void', 'receipt '.$deposit.'/'.$invoice, $deposit);

            return ['message' => 'Receipt voided.'];
        });
    }

    private function discounts()
    {
        $used = DB::table('student_applied_discounts')->selectRaw('student_fees_discount_id,count(*) as uses')->groupBy('student_fees_discount_id');

        return DB::table('student_fees_discounts as a')->join('fees_discounts as d', 'd.id', '=', 'a.fees_discount_id')
            ->leftJoinSub($used, 'u', 'u.student_fees_discount_id', '=', 'a.id')->where('d.session_id', $this->finance->session())
            ->whereDate('d.expire_date', '>=', today())->whereRaw('coalesce(u.uses,0)<d.discount_limit')
            ->where(fn ($q) => $q->whereNull('a.status')->orWhere('a.status','assigned'))
            ->where(fn ($q) => $q->whereNull('a.payment_id')->orWhere('a.payment_id',''))
            ->get(['a.id', 'a.student_session_id', 'd.name', 'd.type', 'd.amount', 'd.percentage'])->groupBy('student_session_id');
    }

    private function balance(object $row, array $entries): array
    {
        $charge = self::cents($row->is_system ? $row->custom : $row->amount);
        $paid = $waived = 0;
        foreach ($entries as $entry) {
            $paid += self::cents($entry['amount']);
            $waived += self::cents($entry['amount_discount'] ?? 0);
        }

        return [$charge, $paid, $waived, $charge - $paid - $waived];
    }

    public function dueBalance(object $row): array
    {
        $entries = $this->entries($row);
        [$charge, $paid, $waived, $due] = $this->balance($row, $entries);
        $fine = array_sum(array_map(fn ($entry) => self::cents($entry['amount_fine'] ?? 0), $entries));

        return compact('charge', 'paid', 'waived', 'due', 'fine');
    }

    private function filterCharges($query, array $range)
    {
        $pair = ! empty($range['pair']) ? $this->finance->register->context->pair((int) $range['pair']) : null;
        foreach (['enrollment' => 'e.id', 'class_id' => 'e.class_id', 'section_id' => 'e.section_id',
            'receipt_id' => 'd.id'] as $key => $column) {
            if (! empty($range[$key])) $query->where($column, (int) $range[$key]);
        }
        if ($pair) $query->where('e.class_id', $pair->class_id)->where('e.section_id', $pair->section_id);
        foreach (preg_split('/\s+/', trim((string) ($range['q'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) as $term) {
            $query->where(fn ($q) => $q->where('s.admission_no', 'like', '%'.$term.'%')
                ->orWhere('s.firstname', 'like', '%'.$term.'%')->orWhere('s.middlename', 'like', '%'.$term.'%')
                ->orWhere('s.lastname', 'like', '%'.$term.'%'));
        }

        return $query;
    }

    private function offers($discounts, int $charge, int $due): array
    {
        $out = [];
        foreach ($discounts as $d) {
            $value = $d->type === 'percentage' ? intdiv($charge * self::cents($d->percentage) + 5000, 10000) : self::cents($d->amount);
            if ($value > 0 && $due > 0) {
                $out[$d->id] = ['name' => $d->name, 'amount' => self::money(min($due, $value))];
            }
        }

        return $out;
    }

    public function read(string $page, array $range): array
    {
        $f = $this->finance;
        $grant = match ($page) {
            'collect' => 'collect_fees','history' => 'search_fees_payment','dues' => 'search_due_fees','collections' => 'fees_collection_report',default => abort(404)
        };
        $f->register->authorize($grant.'.view');
        $can = $page === 'collect' && $f->allow('collect_fees.add');
        $discounts = $can ? $this->discounts() : collect();
        $rows = [];
        $receipts = [];
        $collected = $dueTotal = $discountTotal = $fines = 0;
        $charges = $this->filterCharges($this->charges(), $range)->orderBy('f.due_date')->get()
            ->concat($this->filterCharges($this->transportCharges(), $range)->orderBy('t.due_date')->get())->sortBy('due_date');
        $unique = $charges->groupBy(fn ($row) => $row->transport ? 'transport:'.$row->transport : 'regular:'.$row->master.':'.$row->line);
        $f->ensure(! $unique->contains(fn ($group) => $group->count() > 1), 'Duplicate fee deposits require reconciliation before viewing totals.');
        $forwarded = [];
        $blocked = $page === 'dues' ? [] : FeeProcessingService::blockedKeys($charges);
        foreach ($charges as $r) {
            $processing = FeeProcessingService::inBlockedKeys($r,$blocked);
            $sourceForwarded = ! $r->transport && ($forwarded[$r->enrollment] ??= app(FeeCarryForwardService::class)->sourceIsForwarded((int) $r->enrollment));
            $entries = $this->entries($r);
            [$charge,$paid,$waived,$due] = $this->balance($r, $entries);
            $base = ['Student' => trim("$r->admission_no · $r->firstname $r->lastname"), 'Group' => $r->group_name, 'Type' => $r->type, 'Fee code' => $r->fee_code,
                '_enrollment' => (int) $r->enrollment, '_class_id' => (int) $r->class_id, '_section_id' => (int) $r->section_id];
            if ((! $sourceForwarded && $due > 0) || (! empty($range['include_settled']) && $due <= 0)) {
                if ($due > 0) $dueTotal += $due;
                $finePaid = array_sum(array_map(fn ($entry) => self::cents($entry['amount_fine'] ?? 0), $entries));
                $rows[] = $base + ['Due date' => $r->due_date, 'Charge' => self::money($charge), 'Paid' => self::money($paid), 'Discount' => self::money($waived), 'Fine' => self::money($finePaid), 'Balance' => self::money($due),
                    '_processing' => $processing ? 1 : null, '_payment' => $can && ! $processing && $due > 0 ? (($r->transport ? ['transport' => (int) $r->transport] : ['master' => $r->master, 'line' => $r->line])
                        + ['revision' => $this->revision($entries), 'suggested_fine' => self::money(FeePenalty::suggested($r, $entries, today()->toDateString())),
                            'offers' => $r->transport ? (object) [] : $this->offers($discounts[$r->enrollment] ?? [], $charge, $due)]) : null];
            }
            if ($page === 'dues') {
                continue;
            }
            foreach ($entries as $i => $entry) {
                if (! empty($range['invoice']) && (int) $range['invoice'] !== (int) $i) continue;
                $date = $entry['date'];
                if ($date < ($range['from'] ?? '') || $date > ($range['to'] ?? '9999-12-31')) {
                    continue;
                }
                $amount = self::cents($entry['amount']);
                $fine = self::cents($entry['amount_fine'] ?? 0);
                $discount = self::cents($entry['amount_discount'] ?? 0);
                $collected += $amount + $fine;
                $discountTotal += $discount;
                $fines += $fine;
                $receipts[] = ['Receipt' => $r->deposit.'/'.$i, 'Date' => $date] + $base + ['Mode' => $entry['payment_mode'] ?? '', 'Principal' => self::money($amount), 'Discount' => self::money($discount), 'Fine' => self::money($fine), 'Received' => self::money($amount + $fine), 'Collector' => $entry['collected_by'] ?? '', 'Note' => $entry['description'] ?? '', 'Status' => isset($entry['voided_at']) ? 'Void' : 'Posted', '_void' => ! $sourceForwarded && ! $processing && $f->allow('collect_fees.view') && $f->allow('collect_fees.delete') && ($entry['source'] ?? null) === 'office' && ! isset($entry['voided_at']) ? 1 : null];
            }
        }
        usort($receipts, fn ($a, $b) => strcmp($b['Date'], $a['Date']));
        $school = DB::table('sch_settings')->first(['name', 'currency']);
        $totals = [];
        if (in_array($page, ['collect', 'dues'])) {
            $totals['Outstanding'] = self::money($dueTotal);
        }
        if ($page !== 'dues') {
            $totals += ['Received' => self::money($collected), 'Discounts' => self::money($discountTotal), 'Fines' => self::money($fines)];
        }

        return ['rows' => in_array($page, ['collect', 'dues']) ? $rows : [], 'receipts' => $receipts, 'totals' => $totals, 'session' => $f->session(), 'school' => $school];
    }


    /** Read-only financial report snapshot; uses the same scoped ledger and cent arithmetic as collection. */
    public function reportSnapshot(string $kind, array $filters): array
    {
        $grants = [
            'balance-statement' => 'balance_fees_statement',
            'daily-collection' => 'daily_collection_report',
            'fees-statement' => 'fees_statement',
            'balance-fees' => 'balance_fees_report',
            'fee-collections' => 'fees_collection_report',
            'online-fees' => 'online_fees_collection_report',
            'balance-remarks' => 'balance_fees_report_with_remark',
            'due-fees' => 'due_fees_report',
        ];
        $this->finance->register->authorize(($grants[$kind] ?? abort(404)).'.view');
        $charges = $this->filterCharges($this->charges(), $filters)->get()
            ->concat($this->filterCharges($this->transportCharges(), $filters)->get());
        $unique = $charges->groupBy(fn ($r) => $r->transport ? 'transport:'.$r->transport : 'regular:'.$r->master.':'.$r->line);
        $this->finance->ensure(! $unique->contains(fn ($group) => $group->count() > 1), 'Duplicate fee deposits require reconciliation before viewing totals.');
        $forwarded = [];
        $items = [];
        foreach ($charges as $row) {
            $entries = array_filter($this->entries($row), fn ($entry) => empty($entry['voided_at']));
            [$charge, $paid, $discount, $due] = $this->balance($row, $entries);
            $isForwarded = ! $row->transport && ($forwarded[$row->enrollment] ??= FeeCarryForwardService::sourceIsForwarded((int) $row->enrollment));
            $fine = array_sum(array_map(fn ($entry) => self::cents($entry['amount_fine'] ?? 0), $entries));
            $items[] = [
                'record' => $row, 'entries' => $entries, 'charge' => $charge, 'paid' => $paid,
                'discount' => $discount, 'fine' => $fine, 'due' => $isForwarded ? 0 : $due,
                'forwarded' => $isForwarded,
                'fine_due' => $kind === 'due-fees' && ! $isForwarded && $due > 0
                    ? FeePenalty::suggested($row, $entries, today()->toDateString()) : 0,
            ];
        }

        return $items;
    }

    /** Dashboard aggregates share the existing scoped ledger and cent arithmetic. No receipt IDs or personal data leave this method. */
    public function dashboardTotals(string $from, string $to, string $monthFrom, string $monthTo, bool $collect, bool $due): array
    {
        $policy = $this->finance->register->context->policy;
        abort_unless($policy->user()['portal'] === 'staff', 403);
        $collect = $collect && ($policy->has('Monthly fees_collection_widget.view') || $policy->has('fees_collection_and_expense_monthly_chart.view') || $policy->has('fees_collection_and_expense_yearly_chart.view'));
        $due = $due && ($policy->has('fees_awaiting_payment_widegts.view') || $policy->has('fees_overview_widegts.view'));
        $daily = [];
        $status = ['paid'=>0, 'partial'=>0, 'unpaid'=>0];
        $skipped = 0;
        if (!$collect && !$due) return compact('daily','status','skipped');
        $active = $due ? array_fill_keys($this->finance->register->enrolled()->pluck('e.id')->all(),true) : [];
        $charges = $this->charges()->get()->concat($this->transportCharges()->get());
        $groups = $charges->groupBy(fn($row)=>$row->transport ? 'transport:'.$row->transport : 'regular:'.$row->master.':'.$row->line);
        $forwarded = [];
        foreach ($groups as $group) {
            if ($group->count() !== 1) { $skipped++; continue; }
            $row = $group->first();
            try {
                $entries = $this->entries($row);
                // Validate an entire charge before adding any of its totals.
                [$charge,$paid,$waived,$balance] = $this->balance($row,$entries);
                $receiptDays = [];
                foreach ($entries as $entry) {
                    if (isset($entry['voided_at'])) continue;
                    $date = (string)$entry['date'];
                    $this->finance->ensure(preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date) && checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4)), 'Invalid stored receipt date.');
                    $amount = self::cents($entry['amount']) + self::cents($entry['amount_fine'] ?? 0);
                    if ($collect && $date >= $from && $date <= $to) $receiptDays[$date] = ($receiptDays[$date] ?? 0) + $amount;
                }
                if ($due && $charge > 0 && isset($active[$row->enrollment]) && $row->due_date >= $monthFrom && $row->due_date <= $monthTo) {
                    $sourceForwarded = !$row->transport && ($forwarded[$row->enrollment] ??= FeeCarryForwardService::sourceIsForwarded((int)$row->enrollment));
                    if (!$sourceForwarded) $status[$balance <= 0 ? 'paid' : ($paid + $waived > 0 ? 'partial' : 'unpaid')]++;
                }
                foreach ($receiptDays as $date=>$amount) $daily[$date] = ($daily[$date] ?? 0) + $amount;
            } catch (ValidationException) {
                $skipped++;
            }
        }
        return compact('daily','status','skipped');
    }


    private function receivedDate(array $input, object $row): string
    {
        $date = $input['date'] ?? today()->toDateString();
        $this->finance->ensure(is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) && checkdate((int) substr($date,5,2),(int) substr($date,8,2),(int) substr($date,0,4)) && $date <= today()->toDateString(), 'Payment date must be a valid date, no later than today.');
        $admitted = $row->admission_date ?? null;
        $this->finance->ensure(!$admitted || $admitted === '0000-00-00' || $date >= $admitted, 'Payment date cannot precede the admission date.');
        return $date;
    }

    /** Standalone manual transport collection. Regular fee API stays unchanged. */
    public function postTransport(array $input): array
    {
        $f = $this->finance;
        $f->register->authorize('collect_fees.view');
        $f->register->authorize('collect_fees.add');

        return DB::transaction(function () use ($f, $input) {
            $ctx = $f->register->context;
            $ctx->lock();
            $f->ensure($f->session() === (int) $input['session'], 'Session changed. Reload before collecting.');
            $rows = $this->transportCharges()->where('a.id', $input['transport'])->lockForUpdate()->get();
            abort_if($rows->isEmpty(), 404);
            $f->ensure($rows->count() === 1, 'Duplicate transport deposits require reconciliation.');
            $r = $rows->first();
            $f->ensure(! FeeProcessingService::blocked($r,true), 'An online payment for this fee is still processing. Reconcile it before collecting another payment.');
            $entries = $this->entries($r);
            $f->ensure($this->revision($entries) === (int) $input['revision'], 'Ledger changed. Reload before posting.');
            [, , , $due] = $this->balance($r, $entries);
            $amount = self::cents($input['amount']);
            $f->ensure($amount > 0 && $amount <= $due, 'Transport principal must be positive and cannot exceed the balance.');
            $f->ensure(empty($input['discount']), 'Transport discounts are not supported in this collection workflow.');
            $i = $entries ? max(array_keys($entries)) + 1 : 1;
            $entries[$i] = ['source' => 'office', 'inv_no' => $i, 'date' => $this->receivedDate($input, $r), 'recorded_at' => now()->toISOString(),
                'amount' => self::money($amount), 'amount_discount' => '0.00',
                'amount_fine' => self::money(self::cents($input['fine'] ?? 0)), 'payment_mode' => $input['mode'],
                'description' => $input['description'] ?? '', 'received_by' => request()->user()->staff_id,
                'collected_by' => request()->user()->name];
            $payload = ['amount_detail' => json_encode((object) $entries, JSON_THROW_ON_ERROR)];
            $id = $r->deposit;
            if ($id) {
                DB::table('student_fees_deposite')->where('id', $id)->update($payload);
            } else {
                $id = DB::table('student_fees_deposite')->insertGetId($payload + [
                    'student_transport_fee_id' => $r->transport, 'student_fees_master_id' => null, 'fee_groups_feetype_id' => null,
                ]);
            }
            $ctx->audit('collect transport','student_fees_deposite',$id);

            return ['receipt' => $id.'/'.$i];
        });
    }

    public function post(array $input): array
    {
        $f = $this->finance;
        $f->register->authorize('collect_fees.view');
        $f->register->authorize('collect_fees.add');

        return DB::transaction(function () use ($f, $input) {
            $ctx = $f->register->context;
            $ctx->lock();
            $f->ensure($f->session() === (int) $input['session'], 'Session changed. Reload before collecting.');
            $charges = $this->charges()->where('m.id', $input['master'])->where('f.id', $input['line'])->lockForUpdate()->get();
            abort_if($charges->isEmpty(), 404);
            $f->ensure($charges->count() === 1, 'Duplicate deposits require reconciliation.');
            $r = $charges->first();
            $f->ensure(! FeeProcessingService::blocked($r,true), 'An online payment for this fee is still processing. Reconcile it before collecting another payment.');
            $this->ensureNotForwarded((int) $r->enrollment);
            $entries = $this->entries($r);
            $f->ensure($this->revision($entries) === (int) $input['revision'], 'Ledger changed. Reload before posting.');
            [$charge,,,$due] = $this->balance($r, $entries);
            $discount = 0;
            if (! empty($input['discount'])) {
                $offers = $this->offers($this->discounts()[$r->enrollment] ?? [], $charge, $due);
                $f->ensure(isset($offers[$input['discount']]), 'Discount unavailable for this student.');
                $discount = self::cents($offers[$input['discount']]['amount']);
            }
            $amount = self::cents($input['amount']);
            $f->ensure($amount + $discount > 0 && $amount + $discount <= $due, 'Principal and discount must be positive in total and cannot exceed the balance.');
            $i = $entries ? max(array_keys($entries)) + 1 : 1;
            $entries[$i] = ['source' => 'office', 'discount_id' => $input['discount'] ?? null, 'inv_no' => $i, 'date' => $this->receivedDate($input, $r), 'recorded_at' => now()->toISOString(), 'amount' => self::money($amount), 'amount_discount' => self::money($discount),
                'amount_fine' => self::money(self::cents($input['fine'] ?? 0)), 'payment_mode' => $input['mode'], 'description' => $input['description'] ?? '',
                'received_by' => request()->user()->staff_id, 'collected_by' => request()->user()->name];
            $payload = ['amount_detail' => json_encode((object) $entries, JSON_THROW_ON_ERROR)];
            $id = $r->deposit;
            if ($id) {
                DB::table('student_fees_deposite')->where('id', $id)->update($payload);
            } else {
                $id = DB::table('student_fees_deposite')->insertGetId($payload + ['student_fees_master_id' => $r->master, 'fee_groups_feetype_id' => $r->line]);
            }
            if ($discount) {
                DB::table('student_applied_discounts')->insert(['student_fees_deposite_id' => $id, 'student_fees_discount_id' => $input['discount'], 'date' => today(), 'invoice_id' => $id, 'sub_invoice_id' => $i]);
            }
            $ctx->audit('collect','student_fees_deposite',$id);

            return ['receipt' => $id.'/'.$i];
        });
    }
}
