<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Apply or reverse an assigned concession on an existing, active office receipt.
 * Received principal and fine are immutable here. Ledger amount_discount and the
 * original applied-discount relationship change together under the academic lock.
 */
class FeeDiscountAdjustmentService
{
    public function __construct(private FinanceService $finance) {}

    private function scope(int $enrollment, int $session): void
    {
        $this->finance->register->authorize('collect_fees.view');
        $this->finance->register->authorize('fees_discount_assign.view');
        abort_unless($this->finance->session() === $session, 409, 'Academic session changed. Reload the fee workspace.');
        $this->finance->register->enrolled()->where('e.id', $enrollment)->firstOrFail(['e.id']);
    }

    private function deposits(int $enrollment)
    {
        return DB::table('student_fees_deposite as p')
            ->join('student_fees_master as m','m.id','=','p.student_fees_master_id')
            ->join('fee_groups_feetype as f',fn($join)=>$join->on('f.id','=','p.fee_groups_feetype_id')
                ->on('f.fee_session_group_id','=','m.fee_session_group_id'))
            ->join('fee_groups as g','g.id','=','f.fee_groups_id')
            ->join('feetype as t','t.id','=','f.feetype_id')
            ->where('m.student_session_id',$enrollment)->where('f.session_id',$this->finance->session())
            ->where(fn($q)=>$q->whereNull('p.student_transport_fee_id')->orWhere('p.student_transport_fee_id',0))
            ->select(['p.*','m.student_session_id as enrollment','m.is_system as system_fee','m.amount as custom_amount',
                'm.fee_session_group_id as group_assignment','f.amount as fee_amount','g.name as fee_group','t.type as fee_type','t.code as fee_code']);
    }

    private function uniqueCharge(object $deposit, bool $lock=false): bool
    {
        // Count all linked rows, even mixed regular/transport links omitted from
        // the normal display. A corrupt duplicate must never be bypassed.
        $deposits=DB::table('student_fees_deposite')->where('student_fees_master_id',$deposit->student_fees_master_id)
            ->where('fee_groups_feetype_id',$deposit->fee_groups_feetype_id);
        $masters=DB::table('student_fees_master')->where('student_session_id',$deposit->enrollment)
            ->where('fee_session_group_id',$deposit->group_assignment);
        return $lock ? ($deposits->lockForUpdate()->get(['id'])->count()===1 && $masters->lockForUpdate()->get(['id'])->count()===1)
            : ($deposits->count()===1 && $masters->count()===1);
    }

    private function parse(object $deposit): array
    {
        $entries = json_decode((string)$deposit->amount_detail,true);
        $f = $this->finance;
        $f->ensure(is_array($entries),'Receipt history is unreadable. Reconcile this deposit.');
        $charge = FeeLedger::cents($deposit->system_fee ? $deposit->custom_amount : $deposit->fee_amount);
        $due = $charge;
        foreach($entries as $invoice=>$entry) {
            $f->ensure(is_array($entry) && ctype_digit((string)$invoice) && (int)$invoice>0
                && isset($entry['amount'],$entry['date']), 'Invalid receipt history. Reconcile this deposit.');
            $due -= FeeLedger::cents($entry['amount']) + FeeLedger::cents($entry['amount_discount'] ?? 0);
        }
        $f->ensure($due>=0,'Fee ledger is overpaid or overdiscounted. Reconcile it before making changes.');
        return [$entries,$charge,$due];
    }

    private function assignments(int $enrollment)
    {
        $uses = DB::table('student_applied_discounts')->selectRaw('student_fees_discount_id,count(*) as uses')->groupBy('student_fees_discount_id');
        return DB::table('student_fees_discounts as a')->join('fees_discounts as d','d.id','=','a.fees_discount_id')
            ->leftJoinSub($uses,'u','u.student_fees_discount_id','=','a.id')
            ->where('a.student_session_id',$enrollment)->where('d.session_id',$this->finance->session())
            ->get(['a.id','a.status','a.payment_id','d.id as catalog_id','d.name','d.code','d.type','d.amount','d.percentage',
                'd.expire_date','d.discount_limit',DB::raw('coalesce(u.uses,0) as uses')])->keyBy('id');
    }

    private function links(int $deposit, int $invoice)
    {
        // Left joins intentionally preserve broken legacy references for fail-closed reconciliation.
        return DB::table('student_applied_discounts as p')
            ->leftJoin('student_fees_discounts as a','a.id','=','p.student_fees_discount_id')
            ->leftJoin('fees_discounts as d','d.id','=','a.fees_discount_id')
            ->where('p.student_fees_deposite_id',$deposit)->where('p.sub_invoice_id',$invoice)
            ->get(['p.id','p.invoice_id','p.student_fees_discount_id','p.date','a.student_session_id',
                'a.status','a.payment_id','d.session_id','d.name','d.code']);
    }

    /**
     * Exact reversal is possible only if every active applied link corresponds
     * to either the original single collection discount or a recorded adjustment.
     * Historical/imported ambiguous data is intentionally read-only.
     */
    private function reconcile(object $deposit,int $invoice,array $entry,bool $lock=false): array
    {
        $f = $this->finance;
        $f->ensure(empty($entry['voided_at']) && ($entry['source'] ?? null)==='office',
            'Only active regular office receipts may be adjusted. Historical/external payments are protected.');
        $f->ensure(!FeeProcessingService::blocked((object)['master'=>$deposit->student_fees_master_id,'line'=>$deposit->fee_groups_feetype_id,'transport'=>null],$lock),
            'An online processing attempt is unresolved for this fee. Reconcile it before adjusting discounts.');
        $events = $entry['discount_events'] ?? [];
        $f->ensure(is_array($events) && array_is_list($events) && count($events)<200,'Discount adjustment history needs review.');
        $active = [];
        foreach($events as $event) {
            $f->ensure(is_array($event) && isset($event['application_id'],$event['assignment_id'],$event['amount'],$event['kind'],$event['action']),
                'Invalid adjustment history. Reconcile this receipt.');
            $id=(int)$event['application_id'];
            $amount=FeeLedger::cents($event['amount']);
            $f->ensure($id>0 && $amount>0 && in_array($event['kind'],['standalone','collection'],true)
                && in_array($event['action'],['apply','reverse'],true),'Invalid adjustment history. Reconcile this receipt.');
            if ($event['kind']==='standalone') {
                if($event['action']==='apply') {
                    $f->ensure(!isset($active[$id]),'Duplicate adjustment history.');
                    $active[$id]=['kind'=>'standalone','assignment'=>(int)$event['assignment_id'],'cents'=>$amount];
                } else {
                    $f->ensure(isset($active[$id]) && $active[$id]['assignment']===(int)$event['assignment_id']
                        && $active[$id]['cents']===$amount,'Adjustment reversal history does not match.');
                    unset($active[$id]);
                }
            } else {
                $f->ensure($event['action']==='reverse','Invalid collection adjustment history.');
            }
        }

        $actual = FeeLedger::cents($entry['amount_discount'] ?? 0);
        $baseline = $actual - array_sum(array_column($active,'cents'));
        $f->ensure($baseline>=0,'Stored discount no longer matches its adjustment history.');
        $links = $this->links((int)$deposit->id,$invoice);
        foreach($links as $link) {
            $f->ensure((int)$link->student_session_id===(int)$deposit->enrollment
                && (int)$link->session_id===$f->session() && (int)$link->invoice_id===(int)$deposit->id,
                'Discount relationship does not match the receipt and enrollment.');
            $f->ensure(($link->status===null || $link->status==='assigned') && ($link->payment_id===null || $link->payment_id===''),
                'Legacy discount status requires reconciliation before adjustment.');
            $id=(int)$link->id;
            if(isset($active[$id])) {
                $f->ensure($active[$id]['assignment']===(int)$link->student_fees_discount_id,'Discount assignment relationship has changed.');
            } else {
                $f->ensure($baseline>0 && (int)($entry['discount_id'] ?? 0)===(int)$link->student_fees_discount_id,
                    'Legacy discount cannot be itemized safely. Reconcile it before adjusting.');
                $active[$id]=['kind'=>'collection','assignment'=>(int)$link->student_fees_discount_id,'cents'=>$baseline];
                $baseline=0;
            }
            $active[$id] += ['id'=>$id,'name'=>$link->name,'code'=>$link->code,'date'=>$link->date];
        }
        $f->ensure($baseline===0 && count($active)===$links->count()
            && count(array_unique(array_column($active,'assignment')))==count($active)
            && count(array_filter($active,fn($discount)=>!isset($discount['id'])))===0,
            'The recorded discount amount does not match its assignments.');
        return [$active,$events];
    }

    private function offers($assignments,array $active,int $charge,int $due): array
    {
        if($due<=0) return [];
        $used = array_column($active,'assignment');
        $duplicates=$assignments->groupBy('catalog_id');
        $result=[];
        foreach($assignments as $a) {
            // Explicitly block legacy standalone status references without canonical links.
            if (($a->status!==null && $a->status!=='assigned') || ($a->payment_id!==null && $a->payment_id!=='') || $duplicates[$a->catalog_id]->count()!==1
                || in_array((int)$a->id,$used,true) || (int)$a->uses >= (int)$a->discount_limit
                || !$a->expire_date || $a->expire_date<today()->toDateString()) continue;
            if($a->type==='percentage') {
                $percentage=FeeLedger::cents($a->percentage);
                if($percentage<=0 || $percentage>10000) continue;
                $value=intdiv($charge*$percentage+5000,10000);
            } elseif($a->type==='fix') {
                $value=FeeLedger::cents($a->amount);
            } else continue;
            $value=min($value,$due);
            if($value>0) $result[(int)$a->id]=['assignment'=>(int)$a->id,'name'=>$a->name,'code'=>$a->code,
                'amount'=>FeeLedger::money($value),'remaining'=>(int)$a->discount_limit-(int)$a->uses,'expiry'=>$a->expire_date];
        }
        return $result;
    }

    public function index(Request $request,int $enrollment): array
    {
        $input=$request->validate(['session'=>'required|integer|min:1']);
        $this->scope($enrollment,(int)$input['session']);
        $assignments=$this->assignments($enrollment);
        $forwarded=FeeCarryForwardService::sourceIsForwarded($enrollment);
        $deposits=$this->deposits($enrollment)->orderBy('p.id')->get();
        $receipts=[];
        $canApply=$this->finance->allow('collect_fees.add');
        $canReverse=$this->finance->allow('collect_fees.delete');
        foreach($deposits as $deposit) {
            [$entries,$charge,$due]=$this->parse($deposit);
            foreach($entries as $invoice=>$entry) {
                $blocked=null;$active=[];$offers=[];$events=[];
                try {
                    $this->finance->ensure(!$forwarded,'This enrollment has been carried forward.');
                    $this->finance->ensure($this->uniqueCharge($deposit),'Duplicate fee deposits or assignments require reconciliation.');
                    [$active,$events]=$this->reconcile($deposit,(int)$invoice,$entry);
                    if($canApply) $offers=$this->offers($assignments,$active,$charge,$due);
                } catch(ValidationException $error) {
                    $blocked=collect($error->errors())->flatten()->first();
                }
                $receipts[]=['deposit'=>(int)$deposit->id,'invoice'=>(int)$invoice,'receipt'=>$deposit->id.'/'.$invoice,'date'=>$entry['date'],
                    'group'=>$deposit->fee_group,'type'=>$deposit->fee_type,'code'=>$deposit->fee_code,
                    'principal'=>FeeLedger::money(FeeLedger::cents($entry['amount'])),'fine'=>FeeLedger::money(FeeLedger::cents($entry['amount_fine'] ?? 0)),
                    'discount'=>FeeLedger::money(FeeLedger::cents($entry['amount_discount'] ?? 0)),'outstanding'=>FeeLedger::money($due),
                    'revision'=>FeeLedger::revisionOf($entries),'blocked'=>$blocked,'offers'=>array_values($offers),
                    'applied'=>array_values(array_map(fn($a)=>['id'=>$a['id'],'name'=>$a['name'],'code'=>$a['code'],'date'=>$a['date'],
                        'amount'=>FeeLedger::money($a['cents']),'kind'=>$a['kind'],'can_reverse'=>$canReverse && !$blocked],$active)),
                    'history'=>$events];
            }
        }
        return ['session'=>$this->finance->session(),'can_apply'=>$canApply,'can_reverse'=>$canReverse,'receipts'=>$receipts];
    }

    public function change(Request $request,int $enrollment,int $depositId,int $invoice,bool $reverse): array
    {
        $input=$request->validate([
            'session'=>'required|integer|min:1','revision'=>'required|integer|min:0',
            'assignment'=>$reverse?'prohibited':'required|integer|min:1',
            'application'=>$reverse?'required|integer|min:1':'prohibited',
            'amount'=>'required|numeric|gt:0|decimal:0,2|max:9999999999.99',
            'reason'=>'required|string|min:3|max:250','confirmed'=>'required|accepted',
        ]);
        return DB::transaction(function()use($input,$enrollment,$depositId,$invoice,$reverse){
            $f=$this->finance;
            $ctx=$f->register->context;
            $ctx->lock();
            $this->scope($enrollment,(int)$input['session']);
            $f->register->authorize($reverse?'collect_fees.delete':'collect_fees.add');
            $f->ensure(!FeeCarryForwardService::sourceIsForwarded($enrollment),'This enrollment has been carried forward.');
            $deposit=$this->deposits($enrollment)->where('p.id',$depositId)->lockForUpdate()->firstOrFail();
            $f->ensure($this->uniqueCharge($deposit,true),'Duplicate fee deposits or assignments require reconciliation.');
            [$entries,$charge,$due]=$this->parse($deposit);
            $f->ensure(FeeLedger::revisionOf($entries)===(int)$input['revision'],'Receipt changed. Reload before adjusting this discount.');
            $entry=$entries[$invoice] ?? abort(404);
            [$active,$events]=$this->reconcile($deposit,$invoice,$entry,true);
            $expected=FeeLedger::cents($input['amount']);
            $total=FeeLedger::cents($entry['amount_discount'] ?? 0);
            if($reverse) {
                $id=(int)$input['application'];
                $discount=$active[$id] ?? abort(404);
                $value=$discount['cents'];
                $f->ensure($expected===$value,'Discount amount changed. Reload.');
                $assignment=$discount['assignment'];
                $kind=$discount['kind'];
                $name=$discount['name'];$code=$discount['code'];
                if($kind==='collection') unset($entry['discount_id']);
                $entry['amount_discount']=FeeLedger::money($total-$value);
                DB::table('student_applied_discounts')->where('id',$id)->delete();
            } else {
                $assignment=(int)$input['assignment'];
                $offer=$this->offers($this->assignments($enrollment),$active,$charge,$due)[$assignment] ?? null;
                $f->ensure($offer!==null,'Discount is unavailable, already applied, expired, exhausted or outside the enrollment.');
                $value=FeeLedger::cents($offer['amount']);
                $f->ensure($expected===$value,'Discount amount changed. Reload.');
                $name=$offer['name'];$code=$offer['code'];$kind='standalone';
                $id=DB::table('student_applied_discounts')->insertGetId(['student_fees_deposite_id'=>$depositId,'student_fees_discount_id'=>$assignment,
                    'date'=>today()->toDateString(),'invoice_id'=>$depositId,'sub_invoice_id'=>$invoice]);
                $entry['amount_discount']=FeeLedger::money($total+$value);
            }
            $event=['application_id'=>$id,'assignment_id'=>$assignment,'action'=>$reverse?'reverse':'apply','kind'=>$kind,
                'amount'=>FeeLedger::money($value),'discount_name'=>$name,'discount_code'=>$code,'reason'=>trim($input['reason']),
                'recorded_at'=>now()->toISOString(),'staff_id'=>request()->user()->staff_id];
            $events[]=$event;
            $entry['discount_events']=$events;
            $entries[$invoice]=$entry;
            DB::table('student_fees_deposite')->where('id',$depositId)->update(['amount_detail'=>json_encode((object)$entries,JSON_THROW_ON_ERROR)]);
            $ctx->audit($reverse?'reverse discount':'apply discount','receipt '.$depositId.'/'.$invoice,$depositId);
            return ['message'=>$reverse?'Discount reversed. Received principal and fine are unchanged.':'Discount applied. Received principal and fine are unchanged.',
                'receipt'=>$depositId.'/'.$invoice,'revision'=>FeeLedger::revisionOf($entries)];
        });
    }
}
