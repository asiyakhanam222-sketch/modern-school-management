<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FinanceCollectionDetail
{
    public function __construct(private StudentRegister $register, private FeeLedger $ledger) {}

    private function pairs()
    {
        return $this->register->pairs()->orderBy('c.class')->orderBy('sec.section')
            ->get(['cs.id','cs.class_id','cs.section_id','c.class','sec.section']);
    }

    private function school(): ?object
    {
        return DB::table('sch_settings')->first(['name','currency','currency_symbol']);
    }

    private function validateScope(array $input): ?object
    {
        if (isset($input['session']) && (int)$input['session'] !== $this->register->context->required()) {
            abort(409, 'Academic session changed. Reload the fee workspace.');
        }
        if (!empty($input['class_id'])) {
            $this->register->context->pairs()->where('cs.class_id',$input['class_id'])->firstOrFail(['cs.id']);
        }
        $pair = !empty($input['pair']) ? $this->register->context->pair((int)$input['pair']) : null;
        abort_if($pair && isset($input['class_id']) && (int)$pair->class_id !== (int)$input['class_id'],422,'Section does not belong to the selected class.');
        return $pair;
    }

    public function students(Request $request): array
    {
        $this->register->authorize('collect_fees.view');
        $input = $request->validate(['session'=>'nullable|integer','class_id'=>'nullable|integer|min:1','pair'=>'nullable|integer|min:1','q'=>'nullable|string|max:100','page'=>'nullable|integer|min:1|max:100000']);
        $pair = $this->validateScope($input);
        $query = $this->register->enrolled();
        if (!empty($input['class_id'])) $query->where('e.class_id',$input['class_id']);
        if ($pair) $query->where('e.class_id',$pair->class_id)->where('e.section_id',$pair->section_id);
        foreach (preg_split('/\s+/',trim((string)($input['q'] ?? '')),-1,PREG_SPLIT_NO_EMPTY) as $keyword) {
            $term = '%'.$keyword.'%';
            $query->where(fn ($w) => $w->where('s.admission_no','like',$term)->orWhere('s.firstname','like',$term)
                ->orWhere('s.middlename','like',$term)->orWhere('s.lastname','like',$term)->orWhere('s.father_name','like',$term)
                ->orWhere('s.mobileno','like',$term)->orWhere('s.guardian_phone','like',$term));
        }
        $page = $query->orderBy('s.firstname')->orderBy('e.id')->paginate(20,['e.id as enrollment','s.admission_no','s.firstname','s.middlename','s.lastname','p.class','p.section','s.dob','s.father_name','s.mobileno']);
        return ['session'=>$this->register->context->required(),'school'=>$this->school(),'pairs'=>$this->pairs(),
            'rows'=>$page->items(),'total'=>$page->total(),'last_page'=>$page->lastPage(),'page'=>$page->currentPage()];
    }

    private function enrollment(int $id): object
    {
        return $this->register->enrolled()->where('e.id',$id)->firstOrFail([
            'e.id as enrollment','s.id as student_id','s.admission_no','s.roll_no','s.firstname','s.middlename','s.lastname',
            's.dob','s.admission_date','s.father_name','s.mobileno','s.rte','s.category_id','p.class','p.section',
        ]);
    }

    public function detail(Request $request, int $id): array
    {
        $this->register->authorize('collect_fees.view');
        $input = $request->validate(['session'=>'required|integer']);
        $this->validateScope($input);
        $record = $this->enrollment($id);
        $record->category = DB::table('categories')->where('id',$record->category_id)->value('category');
        unset($record->category_id,$record->student_id);
        $data = $this->ledger->read('collect',['enrollment'=>$id,'include_settled'=>true]);
        $assigned = $principal = 0;
        foreach ($data['rows'] as $row) {
            $assigned += FeeLedger::cents($row['Charge']);
            $principal += FeeLedger::cents($row['Paid']);
        }
        $data['totals'] = ['Assigned fees'=>FeeLedger::money($assigned),'Principal paid'=>FeeLedger::money($principal)] + $data['totals'];
        $data['receipts'] = array_map(fn($row) => $row + ['Class / section'=>$record->class.' / '.$record->section], $data['receipts']);
        $receiptIds = array_fill_keys(array_column($data['receipts'],'Receipt'),true);
        $discountDetails = DB::table('student_applied_discounts as p')
            ->join('student_fees_discounts as a','a.id','=','p.student_fees_discount_id')
            ->join('fees_discounts as d','d.id','=','a.fees_discount_id')
            ->where('a.student_session_id',$id)->where('d.session_id',$input['session'])
            ->orderByDesc('p.date')->get(['p.date','p.student_fees_deposite_id','p.sub_invoice_id','d.name','d.code','d.type','d.amount','d.percentage'])
            ->map(function($discount){
                return ['date'=>$discount->date,'receipt'=>$discount->student_fees_deposite_id.'/'.$discount->sub_invoice_id,
                    'name'=>$discount->name,'code'=>$discount->code,'type'=>$discount->type,
                    'value'=>$discount->type==='percentage'?$discount->percentage:$discount->amount];
            })->filter(fn($discount)=>isset($receiptIds[$discount['receipt']]))->values();
        return array_replace($data,['student'=>$record,'school'=>$this->school(),'today'=>today()->toDateString(),'applied_discounts'=>$discountDetails,'can_view_processing'=>$this->register->context->policy->has('collect_fees.add'),'can_view_discount_adjustments'=>$this->register->context->policy->has('fees_discount_assign.view')]);
    }

    public function collect(Request $request,int $id): array
    {
        $this->register->authorize('collect_fees.view');
        $this->register->authorize('collect_fees.add');
        $rules = [
            'session'=>'required|integer','date'=>'nullable|date_format:Y-m-d|before_or_equal:today','mode'=>'required|in:Cash,Cheque,DD,Bank Transfer,UPI,Card','description'=>'nullable|string|max:500',
            'payments'=>'required|array|min:1|max:25', 'payments.*'=>'required|array:master,line,transport,revision,amount,fine,discount',
            'payments.*.master'=>'nullable|integer|min:1','payments.*.line'=>'nullable|integer|min:1','payments.*.transport'=>'nullable|integer|min:1',
            'payments.*.revision'=>'required|integer|min:0','payments.*.amount'=>'required|numeric|min:0|decimal:0,2|max:9999999999.99',
            'payments.*.fine'=>'nullable|numeric|min:0|decimal:0,2|max:9999999999.99','payments.*.discount'=>'nullable|integer|min:1',
        ];
        $input = $request->validate($rules);
        return DB::transaction(function () use ($id,$input) {
            $this->register->context->lock();
            $this->validateScope($input);
            $this->enrollment($id);
            $seen = [];
            $receipts = [];
            foreach ($input['payments'] as $payment) {
                $transport = !empty($payment['transport']);
                $regular = !empty($payment['master']) && !empty($payment['line']);
                if ($transport ? (!empty($payment['master']) || !empty($payment['line']) || !empty($payment['discount'])) : !$regular) {
                    throw ValidationException::withMessages(['payments'=>'Choose one exact regular or transport fee line. Transport fees have no assigned concessions.']);
                }
                $key = $transport ? 'transport:'.$payment['transport'] : 'regular:'.$payment['master'].'/'.$payment['line'];
                if (isset($seen[$key])) throw ValidationException::withMessages(['payments'=>'The same fee line was selected twice.']);
                $seen[$key] = true;
                $common = ['session'=>$input['session'],'date'=>$input['date'] ?? today()->toDateString(),'mode'=>$input['mode'],'description'=>$input['description'] ?? ''];
                if ($transport) {
                    DB::table('student_transport_fees as a')->join('transport_feemaster as t','t.id','=','a.transport_feemaster_id')
                        ->where('a.id',$payment['transport'])->where('a.student_session_id',$id)->where('t.session_id',$input['session'])
                        ->lockForUpdate()->firstOrFail(['a.id']);
                    $result = $this->ledger->postTransport(array_merge(array_intersect_key($payment,array_flip(['transport','revision','amount','fine'])), $common));
                } else {
                    $master = DB::table('student_fees_master')->where('id',$payment['master'])->where('student_session_id',$id)->lockForUpdate()->firstOrFail();
                    DB::table('fee_groups_feetype')->where('id',$payment['line'])->where('fee_session_group_id',$master->fee_session_group_id)
                        ->where('session_id',$input['session'])->firstOrFail();
                    $result = $this->ledger->post(array_merge(array_intersect_key($payment,array_flip(['master','line','revision','amount','fine','discount'])), $common));
                }
                $receipts[] = $result['receipt'];
            }
            return ['receipts'=>$receipts,'message'=>'Payment receipt(s) recorded.'];
        });
    }

    public function receipts(Request $request): array
    {
        $this->register->authorize('search_fees_payment.view');
        $input = $request->validate([
            'session'=>'nullable|integer','class_id'=>'nullable|integer|min:1','pair'=>'nullable|integer|min:1','q'=>'nullable|string|max:100',
            'payment_id'=>['nullable','string','regex:/^[1-9][0-9]{0,9}(\/[1-9][0-9]{0,9})?$/'],
            'from'=>'nullable|date_format:Y-m-d','to'=>'nullable|date_format:Y-m-d','mode'=>'nullable|string|max:80',
            'status'=>'nullable|in:Posted,Void','page'=>'nullable|integer|min:1|max:100000',
        ]);
        $pair = $this->validateScope($input);
        abort_if(!empty($input['from']) && !empty($input['to']) && $input['from']>$input['to'],422,'Date range is invalid.');
        $result = ['session'=>$this->register->context->required(),'school'=>$this->school(),'pairs'=>$this->pairs(),
            'rows'=>[],'total'=>0,'last_page'=>1,'page'=>(int)($input['page']??1),'totals'=>[]];
        if (!array_intersect(array_keys(array_filter($input,fn($value)=>$value!==null&&$value!=='')), ['class_id','pair','q','payment_id','from','to','mode','status'])) return $result;
        $range = array_intersect_key($input,array_flip(['from','to','q','class_id','pair']));
        if (!empty($input['payment_id'])) {
            $parts = explode('/',$input['payment_id']);
            $range['receipt_id'] = (int)$parts[0];
            if(isset($parts[1])) $range['invoice'] = (int)$parts[1];
        }
        // Never fetch arbitrary other-class receipts; FeeLedger restricts the current session and staff class scope.
        $data = $this->ledger->read('history',$range);
        $rows = array_values(array_filter($data['receipts'],function($row) use ($input,$pair) {
            if (!empty($input['mode'])) {
                $normalize = fn($value) => strtolower(str_replace(['_','-',' '],'',(string)$value));
                if ($normalize($row['Mode']??'') !== $normalize($input['mode'])) return false;
            }
            if (!empty($input['status']) && ($row['Status']??'') !== $input['status']) return false;
            if ($pair && ((int)($row['_class_id']??0)!==(int)$pair->class_id || (int)($row['_section_id']??0)!==(int)$pair->section_id)) return false;
            if (!empty($input['class_id']) && (int)($row['_class_id']??0)!==(int)$input['class_id']) return false;
            return true;
        }));
        $labels = $result['pairs']->mapWithKeys(fn($p) => [$p->class_id.':'.$p->section_id=>$p->class.' / '.$p->section])->all();
        $rows = array_map(fn($row) => $row + ['Class / section'=>$labels[($row['_class_id']??'').':'.($row['_section_id']??'')]??''], $rows);
        $totals = ['Received'=>0,'Discounts'=>0,'Fines'=>0];
        foreach ($rows as $row) {
            $totals['Received'] += FeeLedger::cents($row['Received']);
            $totals['Discounts'] += FeeLedger::cents($row['Discount']);
            $totals['Fines'] += FeeLedger::cents($row['Fine']);
        }
        $page = $result['page'];
        return array_replace($result,['rows'=>array_slice($rows,($page-1)*20,20),'total'=>count($rows),'last_page'=>max(1,(int)ceil(count($rows)/20)),
            'totals'=>array_map([FeeLedger::class,'money'],$totals)]);
    }
}