<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Legacy asynchronous gateway requests are NOT receipts. A persisted processing
 * row must be reviewed even if the linked provider status says success/failure:
 * only the original provider reconciliation can establish the final outcome.
 */
class FeeProcessingService
{
    public function __construct(private FinanceService $finance, private FeeLedger $ledger) {}

    private static function chargeKey(object $row): string
    {
        return ! empty($row->transport) ? 't:'.$row->transport : 'r:'.$row->master.':'.$row->line;
    }

    private static function byCharge(object $row)
    {
        $q = DB::table('student_fees_processing');
        return ! empty($row->transport)
            ? $q->where('student_transport_fee_id',$row->transport)
            : $q->where('student_fees_master_id',$row->master)->where('fee_groups_feetype_id',$row->line);
    }

    // Scope is established by the calling ledger before using this helper.
    // Any existing row blocks as in the legacy processing model. We don't trust
    // ambiguous is_active/status values to declare a transaction reconciled.
    public static function blocked(object $row, bool $lock = false): bool
    {
        $q = self::byCharge($row);
        return $lock ? (bool) $q->lockForUpdate()->first(['id']) : $q->exists();
    }

    /** Lookup all pending charges in one query, not one query per fee row. */
    public static function blockedKeys(iterable $charges): array
    {
        $masters = $transports = [];
        foreach ($charges as $row) {
            if (!empty($row->transport)) $transports[] = $row->transport;
            else $masters[] = $row->master;
        }
        if (!$masters && !$transports) return [];
        $keys = [];
        // Chunk the IN-list to preserve driver parameter limits for school-wide lists.
        foreach (array_chunk(array_unique($masters),500) as $ids) {
            foreach (DB::table('student_fees_processing')->whereIn('student_fees_master_id',$ids)
                ->get(['student_fees_master_id','fee_groups_feetype_id']) as $row) {
                $keys['r:'.$row->student_fees_master_id.':'.$row->fee_groups_feetype_id] = true;
            }
        }
        foreach (array_chunk(array_unique($transports),500) as $ids) {
            foreach (DB::table('student_fees_processing')->whereIn('student_transport_fee_id',$ids)
                ->pluck('student_transport_fee_id') as $id) {
                $keys['t:'.$id] = true;
            }
        }
        return $keys;
    }

    public static function inBlockedKeys(object $row, array $keys): bool
    {
        return isset($keys[self::chargeKey($row)]);
    }

    private function regular(int $enrollment, int $session)
    {
        return DB::table('student_fees_master as m')
            ->join('fee_groups_feetype as f','f.fee_session_group_id','=','m.fee_session_group_id')
            ->join('fee_groups as g','g.id','=','f.fee_groups_id')->join('feetype as t','t.id','=','f.feetype_id')
            ->join('student_fees_processing as p',fn($j)=>$j->on('p.student_fees_master_id','=','m.id')->on('p.fee_groups_feetype_id','=','f.id'))
            ->leftJoin('gateway_ins as gi','gi.id','=','p.gateway_ins_id')
            ->where('m.student_session_id',$enrollment)->where('f.session_id',$session)
            ->select(['p.id as processing_id','p.fee_category','p.student_transport_fee_id as conflicting_transport','p.amount_detail as request_detail',
                'gi.unique_id','gi.gateway_name','gi.payment_status','gi.module_type',
                'm.id as master','f.id as line',DB::raw('NULL as transport'),'m.is_system','m.amount as custom',
                'f.amount','f.due_date','g.name as group_name','t.type','t.code as fee_code']);
    }

    private function transport(int $enrollment, int $session)
    {
        // Match all actual transport assignments in this enrollment/session;
        // do not hide a pending request if the pickup point changed meanwhile.
        return DB::table('student_transport_fees as a')
            ->join('transport_feemaster as t','t.id','=','a.transport_feemaster_id')
            ->join('route_pickup_point as rp','rp.id','=','a.route_pickup_point_id')
            ->join('student_fees_processing as p','p.student_transport_fee_id','=','a.id')
            ->leftJoin('gateway_ins as gi','gi.id','=','p.gateway_ins_id')
            ->where('a.student_session_id',$enrollment)->where('t.session_id',$session)
            ->where(fn($q)=>$q->whereNull('rp.session_id')->orWhere('rp.session_id',$session))
            ->select(['p.id as processing_id','p.fee_category','p.student_fees_master_id as conflicting_master',
                'p.fee_groups_feetype_id as conflicting_line','p.amount_detail as request_detail',
                'gi.unique_id','gi.gateway_name','gi.payment_status','gi.module_type',
                DB::raw('NULL as master'),DB::raw('NULL as line'),'a.id as transport',DB::raw('0 as is_system'),
                DB::raw('NULL as custom'),'rp.fees as amount','t.due_date',DB::raw("'Transport' as group_name"),
                't.month as type','t.month as fee_code']);
    }

    private function text($value, int $limit = 500): ?string
    {
        return is_string($value) && $value !== '' ? mb_substr(trim(strip_tags($value)),0,$limit) : null;
    }

    private function date($value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value)
            && checkdate((int)substr($value,5,2),(int)substr($value,8,2),(int)substr($value,0,4)) ? $value : null;
    }

    private function attempts(object $row): array
    {
        $validLink = ! empty($row->transport)
            ? $row->fee_category === 'transport' && empty($row->conflicting_master) && empty($row->conflicting_line)
            : $row->fee_category === 'fees' && empty($row->conflicting_transport);
        if (!$validLink || $row->module_type !== 'fees' || empty($row->unique_id)) {
            // A mixed or foreign-module row could include another payer's
            // information. Keep it blocked, without disclosing request data.
            return ['status'=>'Needs review','provider_status'=>null,'payment_id'=>null,'mode'=>null,'date'=>null,
                'description'=>null,'principal'=>null,'discount'=>null,'fine'=>null,
                'reason'=>'Invalid fee / gateway relationship. Reconcile the original processing record.'];
        }
        $detail = json_decode((string)$row->request_detail,true);
        try {
            if (!is_array($detail) || !isset($detail['amount'],$detail['date']) || ! $this->date($detail['date'])) {
                throw ValidationException::withMessages(['payment'=>'Invalid request detail.']);
            }
            $principal = FeeLedger::cents($detail['amount']);
            $discount = FeeLedger::cents($detail['amount_discount'] ?? '0.00');
            $fine = FeeLedger::cents($detail['amount_fine'] ?? '0.00');
        } catch (ValidationException) {
            return ['status'=>'Needs review','provider_status'=>$this->text($row->payment_status,80),
                'payment_id'=>$this->text($row->unique_id,255),'mode'=>$this->text($row->gateway_name,80),
                'date'=>null,'description'=>null,'principal'=>null,'discount'=>null,'fine'=>null,
                'reason'=>'The stored request amount or date is unreadable. Verify it with the payment provider.'];
        }
        $gatewayStatus = $this->text($row->payment_status,80);
        $stillProcessing = strtolower($gatewayStatus ?? '') === 'processing';
        return ['status'=>$stillProcessing?'Processing':'Needs review',
            'provider_status'=>$gatewayStatus,'payment_id'=>$this->text($row->unique_id,255),
            'mode'=>$this->text($detail['payment_mode'] ?? null,80) ?? $this->text($row->gateway_name,80),
            'date'=>$this->date($detail['date']),'description'=>$this->text($detail['description'] ?? null),
            'principal'=>$principal,'discount'=>$discount,'fine'=>$fine,
            'reason'=>$stillProcessing?null:'The request still exists; its final settlement is not verified here.'];
    }

    private function confirmed(object $row): array
    {
        try {
            $query = DB::table('student_fees_deposite');
            $deposits = !empty($row->transport)
                ? $query->where('student_transport_fee_id',$row->transport)->get()
                : $query->where('student_fees_master_id',$row->master)->where('fee_groups_feetype_id',$row->line)->get();
            if ($deposits->count()>1) throw ValidationException::withMessages(['payment'=>'Duplicate deposits.']);
            $deposit = $deposits->first();
            $charge = clone $row;
            $charge->deposit = $deposit?->id;
            $charge->amount_detail = $deposit?->amount_detail;
            $charge->deposit_transport = !empty($row->transport) ? null : $deposit?->student_transport_fee_id;
            $charge->deposit_master = !empty($row->transport) ? $deposit?->student_fees_master_id : null;
            $charge->deposit_line = !empty($row->transport) ? $deposit?->fee_groups_feetype_id : null;
            return $this->ledger->dueBalance($charge);
        } catch (ValidationException) {
            try {
                $charge = FeeLedger::cents($row->is_system ? $row->custom : $row->amount);
            } catch (ValidationException) {
                $charge = null;
            }
            return ['charge'=>$charge,'paid'=>null,'waived'=>null,'due'=>null,'fine'=>null];
        }
    }

    public function details(int $enrollment, int $session): array
    {
        $register = $this->finance->register;
        $register->authorize('collect_fees.view');
        $register->authorize('collect_fees.add');
        abort_if($session !== $this->finance->session(),409,'Academic session changed. Refresh the fees statement.');
        $student = $register->enrolled()->where('e.id',$enrollment)
            ->firstOrFail(['s.admission_no','s.firstname','s.middlename','s.lastname','p.class','p.section']);
        $rows = $this->regular($enrollment,$session)->get()
            ->concat($this->transport($enrollment,$session)->get())->sortBy([['due_date','asc'],['processing_id','asc']]);
        $confirmed = $attemptsSeen = [];
        $totals = ['Assigned charges'=>0,'Confirmed principal paid'=>0,'Confirmed outstanding'=>0,
            'Pending principal (requests)'=>0,'Pending discounts (requests)'=>0,'Pending fines (requests)'=>0];
        $add = function(string $key, ?int $amount) use (&$totals) {
            $totals[$key] = $totals[$key] === null || $amount === null ? null : $totals[$key]+$amount;
        };
        $money = fn(?int $value) => $value===null?null:FeeLedger::money($value);
        $out = [];
        foreach ($rows as $row) {
            $key = self::chargeKey($row);
            if (!isset($confirmed[$key])) {
                $confirmed[$key] = $this->confirmed($row);
                $add('Assigned charges',$confirmed[$key]['charge']);
                $add('Confirmed principal paid',$confirmed[$key]['paid']);
                $add('Confirmed outstanding',$confirmed[$key]['due']);
            }
            $balance = $confirmed[$key];
            $attempt = $this->attempts($row);
            if (!isset($attemptsSeen[$row->processing_id])) {
                $attemptsSeen[$row->processing_id] = true;
                $add('Pending principal (requests)',$attempt['principal']);
                $add('Pending discounts (requests)',$attempt['discount']);
                $add('Pending fines (requests)',$attempt['fine']);
            }
            $out[] = ['id'=>(int)$row->processing_id,'kind'=>empty($row->transport)?'regular':'transport',
                'group'=>$row->group_name,'type'=>$row->type,'code'=>$row->fee_code,'due_date'=>$this->date($row->due_date),
                'charge'=>$money($balance['charge']),'confirmed_paid'=>$money($balance['paid']),
                'confirmed_discount'=>$money($balance['waived']),'confirmed_fine'=>$money($balance['fine']),
                'balance'=>$money($balance['due']),
                'status'=>$attempt['status'],'provider_status'=>$attempt['provider_status'],
                'payment_id'=>$attempt['payment_id'],'mode'=>$attempt['mode'],'date'=>$attempt['date'],
                'description'=>$attempt['description'],'pending_principal'=>$money($attempt['principal']),
                'pending_discount'=>$money($attempt['discount']),'pending_fine'=>$money($attempt['fine']),
                'reason'=>$attempt['reason'] ?? ($balance['due']===null?'The confirmed ledger requires reconciliation.':null)];
        }
        return ['session'=>$session,'student'=>$student,'rows'=>$out,'total'=>count($attemptsSeen),
            'totals'=>array_map($money,$totals),'reconciliation_available'=>false];
    }
}
