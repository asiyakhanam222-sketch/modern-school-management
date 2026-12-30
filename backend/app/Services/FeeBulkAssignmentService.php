<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class FeeBulkAssignmentService
{
    public function __construct(private FinanceService $finance) {}

    private function spec(string $kind): array
    {
        return match($kind) {
            'groups'=>['fees_group_assign.view','assignments','student_fees_master','fee_session_group_id'],
            'discounts'=>['fees_discount_assign.view','concessions','student_fees_discounts','fees_discount_id'],
            default=>abort(404),
        };
    }

    private function resource(string $kind,int $id): object
    {
        [$grant]=$this->spec($kind);
        $this->finance->register->authorize($grant);
        if($kind==='groups') {
            $group=DB::table('fee_session_groups as sg')->join('fee_groups as g','g.id','=','sg.fee_groups_id')
                ->where('sg.id',$id)->where('sg.session_id',$this->finance->session())->where('g.is_system',0)->where('g.nature','!=','custom')->firstOrFail(['sg.id','g.name']);
            $this->finance->ensure($this->finance->query('structures')->where('fee_session_group_id',$id)->exists(),'This group has no fee structure in the current session.');
            return $group;
        }
        return DB::table('fees_discounts')->where('id',$id)->where('session_id',$this->finance->session())->firstOrFail();
    }

    private function assignments(string $kind,int $id,array $enrollments)
    {
        [,,$table,$column]=$this->spec($kind);
        return DB::table($table)->where($column,$id)->whereIn('student_session_id',$enrollments)->orderBy('id')->get()->groupBy('student_session_id');
    }

    private function locked(string $kind,?object $row): bool
    {
        if(!$row) return false;
        if($kind==='groups') {
            if($row->is_system) return true;
            foreach(['student_fees_deposite','student_fees_processing','offline_fees_payments'] as $table) {
                if(DB::table($table)->where('student_fees_master_id',$row->id)->exists()) return true;
            }
            return false;
        }
        return ($row->status!==null&&$row->status!=='assigned')||!empty($row->payment_id)
            ||DB::table('student_applied_discounts')->where('student_fees_discount_id',$row->id)->exists();
    }

    private function state(string $kind,$rows,int $enrollment): array
    {
        $assigned=$rows->isNotEmpty();
        $locked=FeeCarryForwardService::sourceIsForwarded($enrollment)||$rows->count()>1||($assigned&&$this->locked($kind,$rows->first()));
        $revision=hash('sha256',json_encode([$rows->pluck('id')->all(),$locked],JSON_THROW_ON_ERROR));
        return ['assigned'=>$assigned,'locked'=>$locked,'revision'=>$revision];
    }

    public function index(Request $request,string $kind,int $id): array
    {
        $resource=$this->resource($kind,$id);
        $data=$request->validate([
            'q'=>'nullable|string|max:100','class_id'=>'nullable|integer|min:1','pair'=>'nullable|integer|min:1',
            'category_id'=>'nullable|integer|min:1','gender'=>['nullable',Rule::in(['Male','Female','Other'])],
            'rte'=>['nullable',Rule::in(['Yes','No'])], 'page'=>'nullable|integer|min:1',
        ]);
        $query=$this->finance->register->enrolled();
        if(!empty($data['q'])) {
            $term='%'.$data['q'].'%';
            $query->where(fn($q)=>$q->where('s.firstname','like',$term)->orWhere('s.lastname','like',$term)->orWhere('s.admission_no','like',$term));
        }
        if(!empty($data['class_id']))$query->where('e.class_id',$data['class_id']);
        if(!empty($data['pair'])) {
            $pair=$this->finance->register->context->pair((int)$data['pair']);
            $query->where('e.class_id',$pair->class_id)->where('e.section_id',$pair->section_id);
        }
        if(!empty($data['category_id']))$query->where('s.category_id',$data['category_id']);
        if(!empty($data['gender']))$query->where('s.gender',$data['gender']);
        if(!empty($data['rte']))$query->where('s.rte',$data['rte']);
        $page=$query->orderBy('s.firstname')->orderBy('e.id')->paginate(25,['e.id','s.id as student_id','s.admission_no','s.firstname','s.middlename','s.lastname','s.father_name','s.gender','s.rte','s.category_id','p.class','p.section']);
        $assigned=$this->assignments($kind,$id,$page->getCollection()->pluck('id')->all());
        $categories=DB::table('categories')->pluck('category','id');
        $rows=$page->getCollection()->map(function($row)use($assigned,$kind,$categories) {
            return (array)$row+['category'=>$categories[$row->category_id]??null]+$this->state($kind,$assigned[$row->id]??collect(),(int)$row->id);
        });
        $details = $kind==='groups' ? DB::query()->fromSub($this->finance->query('structures')->where('fee_session_group_id',$id)->select(['feetype_id','amount']),'f')
            ->join('feetype as t','t.id','=','f.feetype_id')->get(['t.type','t.code','f.amount'])
            : collect([['type'=>$resource->type,'code'=>$resource->code,'amount'=>$resource->type==='percentage'?$resource->percentage:$resource->amount]]);
        return ['session_id'=>$this->finance->session(),'name'=>$resource->name,'details'=>$details,
            'can_assign'=>$kind==='groups'||($resource->expire_date>=today()->toDateString()&&(int)$resource->discount_limit>0),
            'rows'=>$rows,'total'=>$page->total(),'page'=>$page->currentPage(),'last_page'=>$page->lastPage(),
            'pairs'=>$this->finance->register->pairs()->orderBy('c.class')->orderBy('sec.section')->get(['cs.id','cs.class_id','cs.section_id','c.class','sec.section']),
            'categories'=>$categories];
    }

    public function save(Request $request,string $kind,int $id): array
    {
        [$grant,$resourceKey,,$foreignKey]=$this->spec($kind);
        $this->finance->register->authorize($grant);
        $input=$request->validate(['session_id'=>'required|integer','changes'=>'required|array|min:1|max:25',
            'changes.*.enrollment'=>'required|integer|min:1|distinct',
            'changes.*.assigned'=>'required|boolean','changes.*.revision'=>'required|string|size:64']);
        return DB::transaction(function()use($input,$kind,$id,$resourceKey,$foreignKey) {
            $this->finance->register->context->lock();
            $this->finance->ensure($this->finance->session()===(int)$input['session_id'],'Academic session changed. Reload before saving.');
            $resource=$this->resource($kind,$id);
            $added=$removed=0;
            foreach($input['changes'] as $change) {
                $enrollment=(int)$change['enrollment'];
                $this->finance->register->enrolled()->where('e.id',$enrollment)->firstOrFail(['e.id']);
                $existing=$this->assignments($kind,$id,[$enrollment])[$enrollment]??collect();
                $state=$this->state($kind,$existing,$enrollment);
                $this->finance->ensure(hash_equals($state['revision'],$change['revision']),'Assignments changed. Refresh before saving.');
                $desired=(bool)$change['assigned'];
                if($desired===$state['assigned']) continue;
                $this->finance->ensure(!$state['locked'],'This assignment has linked payment or discount history.');
                if($desired) {
                    if($kind==='discounts') {
                        $this->finance->ensure($resource->expire_date>=today()->toDateString()&&(int)$resource->discount_limit>0,'Expired or unavailable discount cannot be assigned.');
                    }
                    $this->finance->write($resourceKey,['_session'=>$input['session_id'],'student_session_id'=>$enrollment,$foreignKey=>$id]);
                    $added++;
                } else {
                    $this->finance->write($resourceKey,['_session'=>$input['session_id']],$existing->first()->id,true);
                    $removed++;
                }
            }
            return ['message'=>"$added assigned, $removed removed. No payment was posted.",'added'=>$added,'removed'=>$removed];
        });
    }
}
