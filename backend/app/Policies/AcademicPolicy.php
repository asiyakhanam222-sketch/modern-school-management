<?php
namespace App\Policies;
use App\Models\Academics as M;
use Illuminate\Http\Request;
class AcademicPolicy{
 public const MODULES=[
'sessions'=>[M\AcademicSession::class,'session_setting'],
'classes'=>[M\SchoolClass::class,'class'],
'sections'=>[M\Section::class,'section'],
'class-sections'=>[M\ClassSection::class,'class'],
'subjects'=>[M\Subject::class,'subject'],
'subject-groups'=>[M\SubjectGroup::class,'subject_group'],
'group-assignments'=>[M\GroupAssignment::class,'subject_group'],
'class-teachers'=>[M\ClassTeacher::class,'assign_class_teacher'],
'timetable'=>[M\Timetable::class,'class_timetable'],
'teacher-timetable'=>[M\Timetable::class,'teachers_time_table'],
'timings'=>[M\ClassSectionTime::class,'general_setting'],
'promotions'=>[M\Promotion::class,'promote_student'],
 ];
 
 public function user():array{return request()->attributes->get('school');}
 public function has(string $key):bool{
 $p=$this->user()['permissions'];
 return in_array('*',$p,true)||in_array($key,$p,true);
 }
 public function allows(string $key,string $action):bool{
 if(!isset(self::MODULES[$key]))return false;
 if($this->user()['portal']!=='staff')return $key==='timetable'&&$action==='view'&&$this->has('class_timetable.view');
 if($key==='teacher-timetable'&&$action!=='view')return false;
 if($key==='promotions'&&$action==='add')$action='view';
 if(in_array($key,['timetable','timings','class-sections','group-assignments'])&&$action!=='view')$action='edit';
 return $this->has(self::MODULES[$key][1].'.'.$action);
 }
 public function require(string $key,string $action='view'):void{
 abort_unless($this->allows($key,'view')&&$this->allows($key,$action),403);
 }
 public function actions(string $key):array{
 return array_values(array_filter(['view','add','edit','delete'],fn($a)=>$this->allows($key,$a)));
 }
}