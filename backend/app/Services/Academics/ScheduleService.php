<?php
namespace App\Services\Academics;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
class ScheduleService{
 public function __construct(private AcademicRead $read){}
 public function period(object $pair,array $data,?int $id):array{
 $course=DB::table('subject_group_subjects as m')->join('subject_group_class_sections as a','a.subject_group_id','=','m.subject_group_id')->join('subject_groups as g','g.id','=','m.subject_group_id')
 ->where('m.id',$data['subject_group_subject_id'])->where('a.class_section_id',$pair->id)
 ->where('m.session_id',$data['session_id'])->where('a.session_id',$data['session_id'])->where('g.session_id',$data['session_id'])->first(['g.id']);
 if(!$course)throw ValidationException::withMessages(['subject_group_subject_id'=>'Select a subject assigned to this class section and session.']);
 if(!$this->read->teachers()->where('id',$data['staff_id'])->exists())throw ValidationException::withMessages(['staff_id'=>'Select an active teacher.']);
 unset($data['class_section_id']);
 $data+=['class_id'=>$pair->class_id,'section_id'=>$pair->section_id,'subject_group_id'=>$course->id];
 $format=DB::table('sch_settings')->value('time_format');
 foreach(['start_time'=>'time_from','end_time'=>'time_to'] as $key=>$legacy){
 $data[$legacy]=$format==='12-hour'?date('h:i A',strtotime($data[$key])):$data[$key];
 $data[$key].=':00';
 }
 $overlap=DB::table('subject_timetable')->where('day',$data['day'])->where('session_id',$data['session_id'])
 ->when($id,fn($q)=>$q->where('id','!=',$id))
 ->where(fn($q)=>$q->where('start_time','<',$data['end_time'])->orWhereNull('start_time'))
 ->where(fn($q)=>$q->where('end_time','>',$data['start_time'])->orWhereNull('end_time'));
 foreach(['Teacher'=>['staff_id'=>$data['staff_id']],'Class section'=>['class_id'=>$pair->class_id,'section_id'=>$pair->section_id],'Room'=>['room_no'=>$data['room_no']]] as $label=>$where){
 if((clone $overlap)->where($where)->exists())throw ValidationException::withMessages(['start_time'=>"$label already scheduled in this time range."]);
 }
 return $data;
 }
}