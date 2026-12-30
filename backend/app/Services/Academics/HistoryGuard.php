<?php
namespace App\Services\Academics;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
class HistoryGuard{
 // Include implicit model joins as well as references declared with cascading deletes.
 private const LINKS=[
 'academic_sessions'=>['session_id'=>'alumni_events annual_calendar class_teacher exam_group_class_batch_exams exam_schedules feemasters fees_discounts feetype fee_groups_feetype fee_session_groups homework lesson onlineexam onlineexam_questions route_pickup_point sch_settings staff_leave_details staff_leave_request student_session subject_groups subject_group_class_sections subject_group_subjects subject_syllabus subject_timetable topic transport_feemaster','sesion_id'=>'exams'],
 'classes'=>['class_id'=>'alumni_events class_sections class_teacher contents enquiry feemasters homework questions student_session subject_timetable'],
 'sections'=>['section_id'=>'class_sections class_teacher homework questions student_session subject_timetable'],
 'class_sections'=>['class_section_id'=>'class_section_times online_admissions questions share_content_for student_attendence_schedules subject_group_class_sections userlog video_tutorial_class_sections','cls_sec_id'=>'contents'],
 'subjects'=>['subject_id'=>'exam_group_class_batch_exam_subjects homework questions subject_group_subjects'],
 'subject_groups'=>['subject_group_id'=>'subject_group_class_sections subject_group_subjects subject_timetable student_subject_groups'],
 'subject_group_subjects'=>['subject_group_subject_id'=>'daily_assignment homework lesson subject_timetable'],
 'subject_group_class_sections'=>['subject_group_class_sections_id'=>'lesson'],
 'subject_timetable'=>['subject_timetable_id'=>'student_subject_attendances'],
 ];
 public function check(string $table,int $id):void{
 $row=DB::table($table)->where('id',$id)->lockForUpdate()->firstOrFail();
 foreach(self::LINKS[$table]??[] as $field=>$tables)foreach(explode(' ',$tables) as $child){
 if(DB::table($child)->where($field,$id)->exists())$this->blocked($child);
 }
 if($table==='class_sections'){
 foreach(['class_teacher','homework','questions','student_session','subject_timetable'] as $child){
 if(DB::table($child)->where('class_id',$row->class_id)->where('section_id',$row->section_id)->exists())$this->blocked($child);
 }
 }
 if($table==='subject_group_class_sections'){
 $pair=DB::table('class_sections')->find($row->class_section_id);
 if($pair && DB::table('student_subject_groups as sg')->join('student_session as e','sg.student_session_id','=','e.id')->where('sg.subject_group_id',$row->subject_group_id)->where('e.class_id',$pair->class_id)->where('e.section_id',$pair->section_id)->exists())$this->blocked('student_subject_groups');
 if(!$pair||DB::table('subject_timetable')->where('subject_group_id',$row->subject_group_id)->where('class_id',$pair->class_id)->where('section_id',$pair->section_id)->exists())$this->blocked('subject_timetable');
 }
 }
 private function blocked(string $table):never{
 throw ValidationException::withMessages(['record'=>'This change would affect linked '.str_replace('_',' ',$table).'. Preserve the existing record.']);
 }
 public function remove(string $table,int $id):void{
 $this->check($table,$id);
 DB::table($table)->where('id',$id)->delete();
 }
}