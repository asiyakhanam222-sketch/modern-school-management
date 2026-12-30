<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Scoped read-only search over the original Regular / Transport fee assignments.
 * Balances and receipt validation use FeeLedger's accounting routine.
 */
class DueFeeSearch
{
    public function __construct(private StudentRegister $register, private FeeLedger $ledger) {}

    private function authorize(): void
    {
        $this->register->authorize('search_due_fees.view');
    }

    private function canViewCollection(): bool
    {
        return $this->register->context->policy->has('collect_fees.view');
    }

    private function canCollect(): bool
    {
        $policy = $this->register->context->policy;
        return $policy->has('collect_fees.view') && $policy->has('collect_fees.add');
    }

    private function transportEnabled(): bool
    {
        return DB::table('permission_group')->where('short_code','transport')->where('is_active',1)->exists();
    }

    private function school(): ?object
    {
        return DB::table('sch_settings')->orderBy('id')->first(['name','currency']);
    }

    private function pairs()
    {
        return $this->register->pairs()->orderBy('c.class')->orderBy('sec.section')
            ->get(['cs.id','cs.class_id','cs.section_id','c.class','sec.section']);
    }

    private function optionsFor(int $session): array
    {
        $groups = DB::table('fee_groups_feetype as f')
            ->join('fee_groups as g','g.id','=','f.fee_groups_id')
            ->join('feetype as t','t.id','=','f.feetype_id')
            ->where('f.session_id',$session)
            ->whereNotNull('t.type')
            ->orderBy('g.name')->orderBy('t.type')->orderBy('f.id')
            ->get(['f.id','f.fee_session_group_id','g.name','t.type','t.code','f.due_date'])
            ->groupBy('fee_session_group_id')
            ->map(function ($lines,$id) {
                return ['id'=>'regular-'.$id, 'name'=>$lines->first()->name, 'lines'=>$lines->map(fn($line)=>[
                    'key'=>'regular:'.$line->id, 'type'=>$line->type, 'code'=>$line->code, 'due_date'=>$line->due_date,
                ])->values()];
            })->values()->all();
        if ($this->transportEnabled()) {
            $months = DB::table('transport_feemaster')->where('session_id',$session)->orderBy('due_date')->orderBy('id')->get(['id','month','due_date']);
            if ($months->isNotEmpty()) {
                $groups[] = ['id'=>'transport','name'=>'Transport Fees','lines'=>$months->map(fn($month)=>[
                    'key'=>'transport:'.$month->id,'type'=>$this->monthName($month->month),'code'=>'Monthly fare','due_date'=>$month->due_date,
                ])->all()];
            }
        }
        return $groups;
    }

    private function monthName($month): string
    {
        $map = [1=>'January',2=>'February',3=>'March',4=>'April',5=>'May',6=>'June',7=>'July',8=>'August',9=>'September',10=>'October',11=>'November',12=>'December'];
        return ctype_digit((string)$month) ? ($map[(int)$month] ?? (string)$month) : ucfirst((string) $month);
    }

    public function options(): array
    {
        $this->authorize();
        $session = $this->register->context->required();
        return ['session_id'=>$session,'school'=>$this->school(),'pairs'=>$this->pairs(),'fee_groups'=>$this->optionsFor($session),'can_collect'=>$this->canCollect(),'can_view_collection'=>$this->canViewCollection()];
    }

    private function invalid(string $key,string $message): never
    {
        throw ValidationException::withMessages([$key=>$message]);
    }

    private function validated(Request $request): array
    {
        $this->authorize();
        $data = $request->validate([
            'session_id'=>'required|integer|min:1',
            'all_fees'=>'required|boolean',
            'fee_keys'=>'nullable|array|max:1000',
            'fee_keys.*'=>['required','string','distinct','regex:/^(regular|transport):[1-9][0-9]{0,9}$/D'],
            'class_id'=>'nullable|integer|min:1',
            'section_id'=>'nullable|integer|min:1',
            'keyword'=>'nullable|string|max:100',
            'due_from'=>'nullable|date_format:Y-m-d',
            'due_to'=>'nullable|date_format:Y-m-d',
            'page'=>'nullable|integer|min:1|max:100000',
        ]);
        $session = $this->register->context->required();
        abort_if((int)$data['session_id'] !== $session,409,'Academic session changed. Reload your filters.');
        $allowed = collect($this->optionsFor($session))->flatMap(fn($g)=>$g['lines'])->pluck('key')->all();
        $keys = $data['all_fees'] ? $allowed : ($data['fee_keys'] ?? []);
        if (!$keys) $this->invalid('fee_keys','Select at least one available fee group/type or transport month.');
        if (array_diff($keys,$allowed)) $this->invalid('fee_keys','One or more selected fees do not belong to this session or are no longer available.');
        if (!empty($data['due_from']) && !empty($data['due_to']) && $data['due_from'] > $data['due_to']) $this->invalid('due_to','Due date range is invalid.');
        $pairs = $this->register->context->pairs();
        if (!empty($data['class_id'])) {
            $pairs->where('cs.class_id',$data['class_id']);
            if (!empty($data['section_id'])) $pairs->where('cs.section_id',$data['section_id']);
            if (!$pairs->exists()) $this->invalid('class_id','Choose a class and section available to your account.');
        } elseif (!empty($data['section_id'])) {
            $this->invalid('section_id','Choose a class before filtering by section.');
        }
        $data['regular'] = $data['transport'] = [];
        foreach ($keys as $key) {
            [$kind,$id] = explode(':',$key);
            $data[$kind][] = (int)$id;
        }
        return $data;
    }

    private function enrolled(array $data)
    {
        $query = $this->register->enrolled()
            ->when(!empty($data['class_id']),fn($q)=>$q->where('e.class_id',$data['class_id']))
            ->when(!empty($data['section_id']),fn($q)=>$q->where('e.section_id',$data['section_id']));
        if (!empty($data['keyword'])) {
            // Every word must match one of the student identifiers; all values are bound.
            foreach (preg_split('/\s+/',trim($data['keyword'])) ?: [] as $word) {
                $term = '%'.$word.'%';
                $query->where(fn($q)=>$q->where('s.firstname','like',$term)->orWhere('s.middlename','like',$term)
                    ->orWhere('s.lastname','like',$term)->orWhere('s.admission_no','like',$term));
            }
        }
        return $query;
    }

    private function dateFilter($query, string $column, array $data)
    {
        return $query
            ->when(!empty($data['due_from']),fn($q)=>$q->whereDate($column,'>=',$data['due_from']))
            ->when(!empty($data['due_to']),fn($q)=>$q->whereDate($column,'<=',$data['due_to']));
    }

    private function regular(array $data)
    {
        if (!$data['regular']) return collect();
        $query = $this->enrolled($data)
            ->join('student_fees_master as m','m.student_session_id','=','e.id')
            ->join('fee_groups_feetype as f','f.fee_session_group_id','=','m.fee_session_group_id')
            ->join('fee_groups as g','g.id','=','f.fee_groups_id')
            ->join('feetype as t','t.id','=','f.feetype_id')
            ->leftJoin('student_fees_deposite as d',fn($j)=>$j->on('d.student_fees_master_id','=','m.id')->on('d.fee_groups_feetype_id','=','f.id'))
            ->where('f.session_id',$data['session_id'])->whereIn('f.id',$data['regular']);
        return $this->dateFilter($query,'f.due_date',$data)->select([
            'e.id as enrollment','s.id as student_id','s.admission_no','s.firstname','s.middlename','s.lastname','p.class','p.section',
            'm.id as master','f.id as line','m.is_system','m.amount as custom','f.amount','g.name as group_name','t.type','t.code','f.due_date',
            'd.id as deposit','d.amount_detail',
        ])->orderBy('e.id')->orderBy('f.id')->get()->each(fn($r)=>$r->kind='regular');
    }

    private function transport(array $data)
    {
        if (!$data['transport']) return collect();
        $query = $this->enrolled($data)
            ->join('student_transport_fees as a','a.student_session_id','=','e.id')
            ->join('transport_feemaster as t','t.id','=','a.transport_feemaster_id')
            ->join('route_pickup_point as rp','rp.id','=','a.route_pickup_point_id')
            ->leftJoin('student_fees_deposite as d','d.student_transport_fee_id','=','a.id')
            ->where('t.session_id',$data['session_id'])->whereIn('t.id',$data['transport']);
        return $this->dateFilter($query,'t.due_date',$data)->select([
            'e.id as enrollment','s.id as student_id','s.admission_no','s.firstname','s.middlename','s.lastname','p.class','p.section',
            'a.id as master','t.id as line','rp.fees as amount','t.month','t.due_date','d.id as deposit','d.amount_detail',
        ])->orderBy('e.id')->orderBy('t.id')->get()->each(function($r) {
            $r->kind='transport'; $r->is_system=0; $r->custom=null; $r->group_name='Transport Fees';
            $r->type=$this->monthName($r->month); $r->code='Monthly fare';
        });
    }

    private function build(array $data): array
    {
        $rows = $totals = [];
        $amounts = ['charge','paid','discount','fine','balance'];
        $totals = array_fill_keys($amounts,0);
        $seen = [];
        $forwarded = [];
        foreach ($this->regular($data)->concat($this->transport($data)) as $r) {
            if ($r->kind === 'regular') {
                $id = (int)$r->enrollment;
                $forwarded[$id] ??= FeeCarryForwardService::sourceIsForwarded($id);
                if ($forwarded[$id]) continue;
            }
            $key = $r->kind.':'.$r->enrollment.':'.$r->line;
            if (isset($seen[$key])) $this->invalid('ledger','Duplicate deposit records detected. Review the fee ledger before searching.');
            $seen[$key] = true;
            ['charge'=>$charge,'paid'=>$paid,'waived'=>$discount,'due'=>$balance,'fine'=>$fine] = $this->ledger->dueBalance($r);
            if ($balance <= 0) continue;
            $enrollment = (int)$r->enrollment;
            if (!isset($rows[$enrollment])) {
                $rows[$enrollment] = [
                    'enrollment_id'=>$enrollment,'student_id'=>(int)$r->student_id,'admission_no'=>$r->admission_no,
                    'student_name'=>trim(implode(' ',array_filter([$r->firstname,$r->middlename,$r->lastname]))),
                    'class'=>$r->class,'section'=>$r->section,'fees'=>[],
                ] + array_fill_keys($amounts,0);
            }
            $values = compact('charge','paid','discount','fine','balance');
            foreach ($values as $label=>$value) {
                $rows[$enrollment][$label] += $value;
                $totals[$label] += $value;
            }
            $rows[$enrollment]['fees'][] = [
                'kind'=>$r->kind,'group'=>$r->group_name,'type'=>$r->type,'code'=>$r->code,'due_date'=>$r->due_date,
            ] + array_map(fn($v)=>FeeLedger::money($v),$values);
        }
        $rows = array_values($rows);
        usort($rows,fn($a,$b)=>strnatcasecmp($a['class'].' '.$a['section'],$b['class'].' '.$b['section']) ?: strnatcasecmp($a['student_name'],$b['student_name']) ?: $a['enrollment_id'] <=> $b['enrollment_id']);
        foreach ($rows as &$row) {
            foreach ($amounts as $label) $row[$label] = FeeLedger::money($row[$label]);
        }
        unset($row);
        return ['rows'=>$rows,'totals'=>array_map(fn($v)=>FeeLedger::money($v),$totals),'school'=>$this->school()];
    }

    public function search(Request $request): array
    {
        $data = $this->validated($request);
        $result = $this->build($data);
        $total = count($result['rows']);
        $last = max(1,(int)ceil($total/20));
        $page = min((int)($data['page'] ?? 1),$last);
        $result['rows'] = array_slice($result['rows'],($page-1)*20,20);
        return $result + ['page'=>$page,'last_page'=>$last,'total'=>$total,'session_id'=>$data['session_id'],'can_collect'=>$this->canCollect(),'can_view_collection'=>$this->canViewCollection()];
    }

    public function export(Request $request,string $format,ReportExport $export)
    {
        $data = $this->validated($request);
        $result = $this->build($data);
        abort_if(count($result['rows'])>3000,422,'Too many students to export at once. Narrow the class or date filters.');
        $rows = array_map(fn($row)=>[
            'Class'=>$row['class'].' / '.$row['section'],'Admission no.'=>$row['admission_no'],'Student'=>$row['student_name'],
            'Fee groups'=>implode('; ',array_map(fn($f)=>$f['group'].' ('.$f['type'].' : '.$f['code'].')',$row['fees'])),
            'Charge'=>$row['charge'],'Paid'=>$row['paid'],'Discount'=>$row['discount'],'Fine'=>$row['fine'],'Balance'=>$row['balance'],
        ],$result['rows']);
        return $export->download('search-due-fees',$format,[
            'rows'=>$rows,'school'=>$result['school'],
            'totals'=>array_combine(['Charge','Paid','Discount','Fine','Outstanding'],array_values($result['totals'])),
        ],['from'=>$data['due_from'] ?? null,'to'=>$data['due_to'] ?? null]);
    }
}
