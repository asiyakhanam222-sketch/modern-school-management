<?php
namespace App\Http\Requests;
use App\Policies\AcademicPolicy;
use Illuminate\Foundation\Http\FormRequest;

class AcademicRequest extends FormRequest{
 public function authorize(AcademicPolicy $policy):bool{
 $policy->require($this->segment(3),$this->route('id')?'edit':'add');
 return true;
 }
 public static function fields(string $key,bool $edit):array{
 $id='required|integer|min:1';
 $pair=['class_section_id'=>$id];
 $list='required|array|min:1|max:200';
 $item='integer|distinct|min:1';
 return match($key){
 'sessions'=>['session'=>'required|string|max:60'],
 'classes'=>['class'=>'required|string|max:60','section_ids'=>$list,'section_ids.*'=>$item],
 'sections'=>['section'=>'required|string|max:60'],
 'class-sections'=>['class_id'=>$id,'section_id'=>$id],
 'subjects'=>['name'=>'required|string|max:100','code'=>'nullable|string|max:100','type'=>'required|in:theory,practical'],
 'subject-groups'=>['name'=>'required|string|max:250','description'=>'nullable|string|max:10000','class_section_ids'=>$list,'class_section_ids.*'=>$item,'subject_ids'=>$list,'subject_ids.*'=>$item],
 'group-assignments'=>$pair+['subject_group_id'=>$id,'description'=>'nullable|string|max:10000'],
 'class-teachers'=>$pair+($edit?['staff_id'=>$id]:['staff_ids'=>$list,'staff_ids.*'=>$item]),
 'timings'=>$pair+['time'=>'required|date_format:H:i'],
 'timetable'=>$pair+['subject_group_subject_id'=>$id,'staff_id'=>$id,'day'=>'required|in:Monday,Tuesday,Wednesday,Thursday,Friday,Saturday,Sunday','start_time'=>'required|date_format:H:i','end_time'=>'required|date_format:H:i|after:start_time','room_no'=>'required|string|max:20'],
 'promotions'=>$pair+['target_session_id'=>$id,'target_class_section_id'=>$id,'decisions'=>$list,'decisions.*.enrollment_id'=>$item,'decisions.*.outcome'=>'required|in:pass,repeat,leave'],
 };
 }
 public function rules():array{
 $key=$this->segment(3);
 $rules=self::fields($key,(bool)$this->route('id'));
 if($this->segment(4)==='batch'){
 $batch=['rows'=>'required|array|min:1|max:100','rows.*.id'=>'nullable|integer|min:1|distinct'];
 foreach($rules as $k=>$rule)$batch['rows.*.'.$k]=str_replace('after:start_time','after:rows.*.start_time',$rule);
 return $batch;
 }
 return $rules;
 }
}