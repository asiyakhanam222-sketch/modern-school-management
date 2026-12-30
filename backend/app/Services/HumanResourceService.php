<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

/** Dedicated workspace settings; compatibility HR endpoints retain their existing contract. */
class HumanResourceService extends PersonnelService
{
    public function spec(string $key): array
    {
        $s=parent::spec($key);
        if($key==='staff'){
            foreach(['father_name'=>'Father name','mother_name'=>'Mother name','emergency_contact_no'=>'Emergency contact','qualification'=>'Qualification','work_exp'=>'Work experience','local_address'=>'Current address','permanent_address'=>'Permanent address','note'=>'Note','epf_no'=>'EPF number','payscale'=>'Pay scale','contract_type'=>'Contract type','shift'=>'Shift','location'=>'Location','account_title'=>'Account title','bank_account_no'=>'Bank account','bank_name'=>'Bank name','ifsc_code'=>'IFSC code','bank_branch'=>'Bank branch','facebook'=>'Facebook','twitter'=>'Twitter','linkedin'=>'LinkedIn','instagram'=>'Instagram','other_document_name'=>'Other document name'] as $field=>$label){
                $s[2][$field]=[$label,'nullable|string|max:'.($field==='local_address'?300:(in_array($field,['shift','location','contract_type','bank_branch'])?100:200))];
            }
            $s[2]['emergency_contact_no'] = ['Emergency contact', 'nullable|string|digits:10'];
            $s[2]['father_name'] = ['Father name', 'nullable|string|max:200|regex:/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u'];
            $s[2]['mother_name'] = ['Mother name', 'nullable|string|max:200|regex:/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u'];
            $s[2]['gender']=['Gender','required|string','genders'];
            $s[2]['marital_status']=['Marital status','nullable|string','marital'];
            $s[2]['basic_salary']=['Basic salary','nullable|integer|min:0|max:99999999'];
            $s[2]['date_of_leaving']=['Leaving date','nullable|date_format:Y-m-d|after_or_equal:date_of_joining'];
            $hidden = app(SystemFieldPolicy::class)->hidden('staff');
            if (in_array('date_of_joining', $hidden, true)) {
                $s[2]['date_of_leaving'] = ['Leaving date', 'nullable|date_format:Y-m-d'];
            }
            $s[2] = array_diff_key($s[2], array_flip($hidden));
        }
        if($key==='attendance'){
            $s[2]['in_time']=['In time','nullable|date_format:H:i'];
            $s[2]['out_time']=['Out time','nullable|date_format:H:i|after_or_equal:in_time'];
        }
        if($key==='requests'){
            $s[2]['date']=['Applied date','required|date_format:Y-m-d|before_or_equal:today'];
            $s[2]['half_day_leave']=['Half day','nullable|in:yes,no','yesno'];
            $s[4]=['add','edit','delete'];
        }

        if($key==='leave'){
            $s[2]['date']=['Applied date','required|date_format:Y-m-d|before_or_equal:today'];
            $s[2]['half_day_leave']=['Half day','nullable|in:yes,no,first_half,second_half','yesno'];
            $s[4]=['add','edit'];
        }
        if($key==='allowances')$s[2]['alloted_leave']=['Days allowed','required|numeric|decimal:0,2|min:0|max:366'];
        return $s;
    }
    public function options(string $key):array
    {
        return match($key){
            'genders'=>['Male'=>'Male','Female'=>'Female','Other'=>'Other'],
            'marital'=>['Single'=>'Single','Married'=>'Married','Widowed'=>'Widowed','Divorced'=>'Divorced','Not Specified'=>'Not specified'],
            'yesno'=>['yes'=>'Yes','no'=>'No'],
            default=>parent::options($key)
        };
    }
    public function prepare(string $key,array $data,?object $old):array
    {
        if($key==='staff'){
            if (! $old) {
                $data += ['surname' => '', 'contact_no' => ''];
            }
            if (in_array('date_of_joining', app(SystemFieldPolicy::class)->hidden('staff'), true) && ! empty($data['date_of_leaving']) && ! empty($old?->date_of_joining)) {
                $this->ensure($data['date_of_leaving'] >= $old->date_of_joining, 'Leaving date cannot precede the existing joining date.');
            }
            foreach($data as $field=>$value){
                if($value===null&&!in_array($field,['basic_salary','date_of_leaving']))$data[$field]='';
            }
            $this->ensure(!DB::table('staff')->where(fn($q)=>$q->where('employee_id',$data['employee_id'])->orWhere('email',$data['email']))->when($old,fn($q)=>$q->where('id','!=',$old->id))->exists(),'Employee number or email already exists.');
            if($old && (int)$old->is_active!==(int)$data['is_active'])$data['disable_at']=(int)$data['is_active']===0?today():null;
        }
        if($key==='requests'||($key==='leave'&&!$old)){
            $staff=$key==='leave'?(int)$data['staff_id']:request()->user()->staff_id;
            $days=1+(int)Carbon::parse($data['leave_from'])->diffInDays($data['leave_to']);
            $half=in_array($data['half_day_leave']??'no',['yes','first_half','second_half'],true);
            if($half){$this->ensure($days===1,'Half-day leave must be on one date.');$days=0.5;}
            $type=$data['leave_type_id'];
            $existing=$this->query('leave')->where('staff_id',$staff)->whereIn('status',['pending','approved'])->when($old,fn($q)=>$q->where('id','!=',$old->id));
            $this->ensure(!(clone $existing)->where('leave_from','<=',$data['leave_to'])->where('leave_to','>=',$data['leave_from'])->exists(),'Leave overlaps an existing request.');
            $quota=$this->query('allowances')->where('staff_id',$staff)->where('leave_type_id',$type)->value('alloted_leave');
            $this->ensure($quota!==null&&$days+(float)$existing->where('leave_type_id',$type)->sum('leave_days')<=(float)$quota,'Leave exceeds the assigned allowance.');
            if($key==='leave'){
                $this->ensure($staff!==request()->user()->staff_id||$data['status']==='pending','You cannot decide your own leave.');
                $data['approve_date']=$data['status']==='approved'?today()->toDateString():null;
            }
            return $data+['staff_id'=>$staff,'applied_by'=>request()->user()->staff_id,'document_file'=>$old?->document_file??'','admin_remark'=>'','status'=>'pending','leave_days'=>$days];
        }
        return parent::prepare($key,$data,$old);
    }
    public function guard(string $key,object $old,bool $delete):void
    {
        if($key==='attendance')$this->ensure(!($old->biometric_attendence||$old->qrcode_attendance),'Device-recorded attendance is protected.');
        if($key==='requests')$this->ensure($old->status==='pending' && $old->staff_id==request()->user()->staff_id,'Only your pending request can be changed.');
        if($key==='payroll'&&!$delete&&request()->has('components')){ $this->ensure($old->status==='generated','Paid salaries cannot be changed.');return; }
        parent::guard($key,$old,$delete);
    }
}
