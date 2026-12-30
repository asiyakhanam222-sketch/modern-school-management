<?php

namespace App\Services;

use App\Models\FinanceRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class FinanceService extends RecordService
{
    protected const MODEL = FinanceRecord::class;

    public function actions(string $key): array
    {
        $actions = parent::actions($key);

        // Legacy assignment permissions have only a view switch.
        return in_array($key, ['assignments', 'concessions']) ? ['add', 'delete'] : $actions;
    }

    public function query(string $key)
    {
        $q = parent::query($key);

        return match ($key) {
            'types','groups' => $q->where('is_system', 0)->where('nature', '!=', 'custom'),
            'structures' => $q->whereIn('fee_groups_id', DB::table('fee_groups')->where('is_system',0)->where('nature','!=','custom')->select('id')), 
            'assignments','concessions' => $q->whereIn('student_session_id', $this->register->enrolled()->select('e.id')),
            'income','expenses','income-heads','expense-heads' => $q->where('is_deleted', 'no'),
            default => $q,
        };
    }

    public function options(string $key): array
    {
        return match ($key) {
            'students' => $this->students(),
            'methods' => ['fix' => 'Fixed', 'percentage' => 'Percentage'],
            'fine-types' => ['none'=>'None','fix'=>'Fixed amount','percentage'=>'Percentage','cumulative'=>'Cumulative tiers'],
            'types' => $this->query('types')->get(['id','type','code'])->mapWithKeys(fn($type)=>[$type->id=>$type->type.($type->code ? ' · '.$type->code : '')])->all(),
            'structures' => $this->query('structures')->join('fee_groups as g', 'g.id', '=', 'fee_groups_feetype.fee_groups_id')
                ->where('g.is_system', 0)->where('g.nature', '!=', 'custom')->pluck('g.name', 'fee_session_group_id')->all(),
            default => $this->query($key)->pluck(match ($key) {
                'income-heads' => 'income_category','expense-heads' => 'exp_category','types' => 'type',default => 'name',
            }, 'id')->all(),
        };
    }

    public function index(string $key): array
    {
        $result = parent::index($key);
        if ($key === 'structures') {
            $ids = $result['rows']->pluck('id');
            $tiers = DB::table('cumulative_fine')->whereIn('fee_groups_feetype_id',$ids)
                ->orderBy('overdue_day')->get(['id','fee_groups_feetype_id','overdue_day','fine_amount'])->groupBy('fee_groups_feetype_id');
            $groups = DB::table('fee_groups_feetype')->whereIn('id',$ids)->pluck('fee_session_group_id','id');
            foreach ($result['rows'] as $row) {
                $row->fee_session_group_id = $groups[$row->id] ?? null;
                $row->fine_tiers = ($tiers[$row->id] ?? collect())->values()->all();
            }
            $result['can_assign'] = $this->allow('fees_group_assign.view');
        } elseif ($key === 'discounts') {
            $result['can_assign'] = $this->allow('fees_discount_assign.view');
        }
        return $result;
    }

    public function write(string $key, array $input, ?int $id = null, bool $delete = false): array
    {
        if ($delete && in_array($key,['income','income-heads','expenses','expense-heads'],true)) {
            abort_unless(in_array('delete',$this->actions($key),true),403);
            return DB::transaction(function()use($key,$id){
                $this->register->context->lock();
                $old=$this->query($key)->where('id',$id)->lockForUpdate()->firstOrFail();
                $this->guard($key,$old,true);
                DB::table($this->spec($key)[0])->where('id',$id)->update(['is_deleted'=>'yes','updated_at'=>now()]);
                $this->register->context->audit('archive',$this->spec($key)[0],$id);
                return ['id'=>$id];
            });
        }
        if ($key !== 'structures') return parent::write($key,$input,$id,$delete);
        abort_unless(in_array($delete?'delete':($id?'edit':'add'),$this->actions('structures'),true),403);
        return DB::transaction(function () use ($input,$id,$delete) {
            $this->register->context->lock();
            if ($delete) {
                // Ensure every ledger/dependency guard has passed before deleting unused fine schedule.
                abort_unless(in_array('delete',$this->actions('structures'),true),403);
                $this->ensure((int)($input['_session'] ?? 0)===$this->session(),'Academic session changed. Reload and retry.');
                $old=$this->query('structures')->where('id',$id)->lockForUpdate()->firstOrFail();
                $this->guard('structures',$old,true);
                DB::table('cumulative_fine')->where('fee_groups_feetype_id',$id)->delete();
                return parent::write('structures',$input,$id,true);
            }
            $tiers = null;
            if (array_key_exists('fine_type',$input)) {
                $type=$input['fine_type'] ?: 'none';
                $input['fine_type']=$type;
                $tiers=[];
                if ($type==='cumulative') {
                    $tiers=Validator::make($input,[
                        'fine_tiers'=>'required|array|min:1|max:30',
                        'fine_tiers.*.overdue_day'=>'required|integer|min:0|max:3650|distinct',
                        'fine_tiers.*.fine_amount'=>'required|numeric|gt:0|'.\App\Http\Requests\RecordRules::MONEY
                    ])->validate()['fine_tiers'];
                    usort($tiers,fn($a,$b)=>(int)$a['overdue_day']<=>(int)$b['overdue_day']);
                    if (empty($input['fine_per_day'])) {
                        $last=0;
                        foreach($tiers as $tier) {
                            $amount=FeeLedger::cents($tier['fine_amount']);
                            $this->ensure($amount >= $last,'Cumulative fixed tiers must not decrease.');
                            $last=$amount;
                        }
                    }
                }
            }
            $result=parent::write('structures',$input,$id,false);
            if ($tiers!==null) {
                $row=$this->query('structures')->where('id',$result['id'])->firstOrFail();
                DB::table('cumulative_fine')->where('fee_groups_feetype_id',$row->id)->delete();
                foreach ($tiers as $tier) DB::table('cumulative_fine')->insert([
                    'fee_groups_feetype_id'=>$row->id,'fee_session_group_id'=>$row->fee_session_group_id,
                    'overdue_day'=>(int)$tier['overdue_day'],'fine_amount'=>FeeLedger::money(FeeLedger::cents($tier['fine_amount'])),
                ]);
            }
            return $result;
        });
    }

    public function guard(string $key, object $old, bool $delete): void
    {
        $id = $old->id;
        switch ($key) {
            case 'groups':
                $this->unused(['fee_groups_feetype' => 'fee_groups_id'], $id);
                if ($delete) {
                    $links = DB::table('fee_session_groups')->where('fee_groups_id', $id);
                    foreach ($links->pluck('id') as $link) {
                        $this->unused(['student_fees_master' => 'fee_session_group_id', 'fee_groups_feetype' => 'fee_session_group_id'], $link);
                    }
                    $links->delete();
                }
                break;
            case 'types':$this->unused(['fee_groups_feetype' => 'feetype_id', 'feemasters' => 'feetype_id'], $id);
                break;
            case 'structures':
                $this->unused(['student_fees_master' => 'fee_session_group_id'], $old->fee_session_group_id);
                $this->unused(['student_fees_deposite' => 'fee_groups_feetype_id', 'student_fees_processing' => 'fee_groups_feetype_id', 'offline_fees_payments' => 'fee_groups_feetype_id'], $id);
                break;
            case 'assignments':
                $this->ensure(! FeeCarryForwardService::sourceIsForwarded((int)$old->student_session_id), 'Source balance has been carried forward. Reverse or reconcile it before changing fee assignments.');
                $this->ensure(! $old->is_system, 'System assignments are protected.');
                $this->unused(['student_fees_deposite' => 'student_fees_master_id', 'student_fees_processing' => 'student_fees_master_id', 'offline_fees_payments' => 'student_fees_master_id'], $id);
                break;
            case 'discounts':$this->unused(['student_fees_discounts' => 'fees_discount_id'], $id);
                break;
            case 'concessions':
                $this->ensure(! FeeCarryForwardService::sourceIsForwarded((int)$old->student_session_id), 'Source balance has been carried forward. Reverse or reconcile it before changing concessions.');
                $this->ensure(($old->status===null||$old->status==='assigned')&&empty($old->payment_id),'Used or historical discounts are protected.');
                $this->unused(['student_applied_discounts' => 'student_fees_discount_id'], $id);
                break;
            case 'income-heads':if ($delete) {
                $this->unused(['income' => 'income_head_id'], $id);
            }break;
            case 'expense-heads':if ($delete) {
                $this->unused(['expenses' => 'exp_head_id'], $id);
            }break;
        }
    }

    public function prepare(string $key, array $data, ?object $old): array
    {
        if (! $old) {
            $data['is_active'] = 'yes';
        }
        if (in_array($key, ['groups', 'types', 'assignments']) && ! $old) {
            $data['is_system'] = 0;
        }
        if (in_array($key, ['groups', 'types']) && ! $old) {
            $data['nature'] = 'regular';
        }
        if (in_array($key, ['income', 'expenses', 'income-heads', 'expense-heads'])) {
            $data['is_deleted'] = 'no';
        }
        if ($key === 'structures') {
            if (array_key_exists('fine_type',$data) || !$old) {
                $type = $data['fine_type'] ?? 'none';
                $data['fine_type']=$type;
                if ($type==='fix') {
                    $this->ensure(FeeLedger::cents($data['fine_amount']??0)>0,'Enter the fixed fine amount.');
                    $data['fine_percentage']='0.00';
                    $data['fine_per_day']=0;
                } elseif ($type==='percentage') {
                    $percentage=FeeLedger::cents($data['fine_percentage']??0);
                    $this->ensure($percentage>0 && $percentage<=10000,'Enter a fine percentage between 0.01 and 100.');
                    $data['fine_amount']=FeeLedger::money(intdiv(FeeLedger::cents($data['amount'])*$percentage+5000,10000));
                    $data['fine_per_day']=0;
                } else {
                    $data['fine_percentage']='0.00';
                    $data['fine_amount']='0.00';
                    $data['fine_per_day']=$type==='cumulative'&&!empty($data['fine_per_day'])?1:0;
                }
            } else {
                // Existing callers that update only base fields preserve configured penalties.
                unset($data['fine_amount'],$data['fine_percentage'],$data['fine_per_day']);
                if($old->fine_type==='percentage') {
                    $data['fine_amount']=FeeLedger::money(intdiv(FeeLedger::cents($data['amount'])*FeeLedger::cents($old->fine_percentage)+5000,10000));
                }
            }
            $pair = ['session_id' => $this->session(), 'fee_groups_id' => $data['fee_groups_id']];
            $group = DB::table('fee_session_groups')->where($pair)->value('id');
            if ($group) {
                $this->unused(['student_fees_master' => 'fee_session_group_id'], $group);
            }
            $data['fee_session_group_id'] = $group ?? DB::table('fee_session_groups')->insertGetId($pair + ['is_active' => 'yes']);
        }
        if ($key === 'discounts') {
            $fixed = $data['type'] === 'fix';
            $this->ensure(! empty($data[$fixed ? 'amount' : 'percentage']) && empty($data[$fixed ? 'percentage' : 'amount']), 'Enter only the value matching the concession type.');
        }
        if (in_array($key,['assignments','concessions'],true)) {
            $this->ensure(!FeeCarryForwardService::sourceIsForwarded((int)$data['student_session_id']),'Source balance has been carried forward. Reverse or reconcile it before changing assignments.');
        }
        if ($key === 'concessions') {
            $discount=DB::table('fees_discounts')->where('id',$data['fees_discount_id'])->where('session_id',$this->session())->firstOrFail();
            $this->ensure($discount->expire_date>=today()->toDateString()&&(int)$discount->discount_limit>0,'Choose an eligible current-session discount.');
            $data['status'] = 'assigned';
        }

        return $data;
    }
}
