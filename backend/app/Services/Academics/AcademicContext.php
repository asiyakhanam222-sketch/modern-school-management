<?php
namespace App\Services\Academics;
use App\Policies\AcademicPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
class AcademicContext{
 public function __construct(public AcademicPolicy $policy){}
 public function current():?int{
 $id=$this->policy->user()['portal']==='staff'&&$this->policy->has('quick_session_change.view')?request()->session()->get('academic_session'):null;
 if($id && DB::table('academic_sessions')->where('id',$id)->exists())return $id;
 return $this->standard();
 }
 public function standard():?int{
 return DB::table('sch_settings')->orderBy('id')->value('session_id')??DB::table('academic_sessions')->where('is_active','yes')->value('id');
 }
 public function required():int{
 return $this->current()??throw ValidationException::withMessages(['session_id'=>'Choose an academic session first.']);
 }
 public function summary():array{
 $switch=$this->policy->user()['portal']==='staff'&&$this->policy->has('quick_session_change.view');
 $id=$this->current();
 return ['current'=>$id,'default'=>$this->standard(),'can_switch'=>$switch,'sessions'=>DB::table('academic_sessions')->when(!$switch,fn($q)=>$q->where('id',$id))->orderByDesc('session')->get(['id','session'])];
 }
 public function teacher():bool{return $this->policy->user()['role']==='Teacher';}
 public function restricted():bool{return $this->teacher()&&DB::table('sch_settings')->value('class_teacher')==='yes';}
 public function pairs(){
 $q=DB::table('class_sections as cs');
 if($this->policy->user()['portal']!=='staff'){
 $q->whereExists(fn($s)=>$s->selectRaw('1')->from('student_session as e')->whereColumn('e.class_id','cs.class_id')->whereColumn('e.section_id','cs.section_id')->where('e.session_id',$this->required())->where('e.student_id',$this->policy->user()['selected_student_id'])->where('e.is_leave',0));
 }elseif($this->restricted()){
 $q->where(function($where){
 foreach(['class_teacher','subject_timetable'] as $t)$where->orWhereExists(fn($s)=>$s->selectRaw('1')->from($t.' as a')->whereColumn('a.class_id','cs.class_id')->whereColumn('a.section_id','cs.section_id')->where('a.session_id',$this->current())->where('a.staff_id',request()->user()->staff_id));
 });
 }
 return $q;
 }
 public function pair(int $id):object{
 return $this->pairs()->where('cs.id',$id)->first()??throw ValidationException::withMessages(['class_section_id'=>'Choose an assigned class and section.']);
 }
 public function audit(string $action,string $module,int $id):void{
 DB::table('logs')->insert(['action'=>$action,'message'=>'Academics / '.$module,'record_id'=>(string)$id,'user_id'=>request()->user()->staff_id,'ip_address'=>request()->ip(),'created_at'=>today()]);
 }
 public function lock():void{
 // Serialize academic mutations on an existing system row, including first inserts.
 DB::table('roles')->where('id',7)->lockForUpdate()->firstOrFail();
 }
}