<?php
namespace App\Services\Academics;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
class PromotionService{
 public function __construct(private AcademicContext $ctx){}
 public function apply(array $data):array{
 $current=$this->ctx->required();
 $target=(int)$data['target_session_id'];
 if($current===$target||!DB::table('academic_sessions')->where('id',$target)->exists())throw ValidationException::withMessages(['target_session_id'=>'Choose a different existing academic session.']);
 $from=$this->ctx->pair($data['class_section_id']);
 $to=$this->ctx->pair($data['target_class_section_id']);
 $summary=['pass'=>0,'repeat'=>0,'leave'=>0];
 foreach($data['decisions'] as $item){
 $row=DB::table('student_session')->where(['id'=>$item['enrollment_id'],'session_id'=>$current,'class_id'=>$from->class_id,'section_id'=>$from->section_id,'is_leave'=>0])->where(fn($q)=>$q->where('is_alumni',0)->orWhereNull('is_alumni'))->lockForUpdate()->first();
 if(!$row||!DB::table('students')->where('id',$row->student_id)->where('is_active','yes')->lockForUpdate()->exists())throw ValidationException::withMessages(['decisions'=>'Enrollment is no longer eligible. Refresh the list.']);
 if(DB::table('student_session')->where('session_id',$target)->where('student_id',$row->student_id)->exists())throw ValidationException::withMessages(['decisions'=>'A destination enrollment already exists. No records were changed.']);
 $outcome=$item['outcome'];
 if($outcome==='leave'){
 DB::table('student_session')->where('id',$row->id)->update(['is_leave'=>1,'is_alumni'=>1]);
 $id=$row->id;
 }else{
 $pair=$outcome==='pass'?$to:$from;
 $id=DB::table('student_session')->insertGetId(['session_id'=>$target,'student_id'=>$row->student_id,'class_id'=>$pair->class_id,'section_id'=>$pair->section_id,'transport_fees'=>0,'fees_discount'=>0,'is_leave'=>0,'is_alumni'=>0]);
 }
 $this->ctx->audit($outcome,'promotions',$id);
 $summary[$outcome]++;
 }
 return $summary;
 }
}
