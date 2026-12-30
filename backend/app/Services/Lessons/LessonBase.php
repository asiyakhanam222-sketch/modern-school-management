<?php
namespace App\Services\Lessons;
use App\Services\Academics\{AcademicContext,AcademicReference};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Carbon\CarbonImmutable;

class LessonBase
{
 public function __construct(public AcademicContext $ctx,private AcademicReference $refs){}
 public function ref(string $kind,int $id):string{return $this->refs->make('lesson-plan-'.$kind,$id);}
 public function resolve(string $kind,mixed $ref):int{return $this->refs->resolve('lesson-plan-'.$kind,$ref);}
 public function staff(string $grant):void{abort_unless($this->ctx->policy->user()['portal']==='staff'&&$this->ctx->policy->has($grant),403);}
 public function can(string $grant):bool{return $this->ctx->policy->has($grant);}
 public function ensure(bool $ok,string $message):void{if(!$ok)throw ValidationException::withMessages(['record'=>$message]);}
 public function current():int{return $this->ctx->required();}
 public function verifySession(mixed $ref):int{$id=$this->resolve('session',$ref);abort_unless($id===$this->current(),409,'Academic session changed. Reload.');return $id;}
 public function zone():string{$zone=DB::table('sch_settings')->orderBy('id')->value('timezone');return in_array($zone,timezone_identifiers_list(),true)?$zone:config('app.timezone','UTC');}
 public function today():string{return CarbonImmutable::now($this->zone())->toDateString();}
 public function plain(?string $s):string{return trim(html_entity_decode(strip_tags(preg_replace('/<br\s*\/?>|<\/p>|<\/div>/i',"\n",$s??'')),ENT_QUOTES|ENT_HTML5,'UTF-8'));}
 public function time(?string $s):string{try{return CarbonImmutable::parse($s?:'00:00')->format('H:i');}catch(\Exception){return '';}}
 public function courses(int $session){
  $u=$this->ctx->policy->user();
  $q=DB::table('subject_group_class_sections as a')->join('subject_group_subjects as m','m.subject_group_id','=','a.subject_group_id')->join('subject_groups as g','g.id','=','a.subject_group_id')->join('class_sections as p','p.id','=','a.class_section_id')->join('classes as c','c.id','=','p.class_id')->join('sections as sec','sec.id','=','p.section_id')->join('subjects as sub','sub.id','=','m.subject_id')->where('a.session_id',$session)->where('m.session_id',$session)->where('g.session_id',$session);
  if($u['portal']!=='staff')$q->whereExists(fn($s)=>$s->selectRaw('1')->from('student_session as en')->where('en.student_id',$u['selected_student_id'])->where('en.session_id',$session)->where('en.is_leave',0)->whereColumn('en.class_id','p.class_id')->whereColumn('en.section_id','p.section_id'));
  elseif($this->ctx->restricted())$q->where(function($where)use($session){$staff=request()->user()->staff_id;$where->whereExists(fn($s)=>$s->selectRaw('1')->from('class_teacher as t')->where('t.session_id',$session)->where('t.staff_id',$staff)->whereColumn('t.class_id','p.class_id')->whereColumn('t.section_id','p.section_id'))->orWhereExists(fn($s)=>$s->selectRaw('1')->from('subject_timetable as t')->where('t.session_id',$session)->where('t.staff_id',$staff)->whereColumn('t.class_id','p.class_id')->whereColumn('t.section_id','p.section_id')->whereColumn('t.subject_group_subject_id','m.id'));});
  return $q->select(['a.id as assignment_id','m.id as course_id','p.id as pair_id','p.class_id','p.section_id','g.id as group_id','c.class','sec.section','g.name as group_name','sub.name as subject','sub.code']);
 }
 public function course(int $session,mixed $assignment,mixed $course):object{return $this->courses($session)->where('a.id',$this->resolve('assignment',$assignment))->where('m.id',$this->resolve('course',$course))->firstOrFail();}
 public function courseRow(object $c):array{return ['assignment_ref'=>$this->ref('assignment',$c->assignment_id),'course_ref'=>$this->ref('course',$c->course_id),'class_ref'=>$this->ref('class',$c->class_id),'section_ref'=>$this->ref('section',$c->section_id),'pair_ref'=>$this->ref('pair',$c->pair_id),'group_ref'=>$this->ref('group',$c->group_id),'class'=>$c->class,'section'=>$c->section,'group'=>$c->group_name,'subject'=>$c->subject.($c->code?' · '.$c->code:'')];}
 public function lessonQuery(int $session){return DB::table('lesson as l')->joinSub($this->courses($session),'scope',fn($j)=>$j->on('scope.assignment_id','=','l.subject_group_class_sections_id')->on('scope.course_id','=','l.subject_group_subject_id'))->where('l.session_id',$session);}
 public function topicQuery(int $session){
  return $this->lessonQuery($session)->join('topic as t','t.lesson_id','=','l.id')->where('t.session_id',$session);
 }
 public function lesson(int $id,?int $session=null):object{return $this->lessonQuery($session??$this->current())->where('l.id',$id)->firstOrFail(['l.id','l.name','scope.*']);}
 public function topic(int $id,?int $session=null):object{return $this->topicQuery($session??$this->current())->where('t.id',$id)->firstOrFail(['t.*','l.name as lesson_name','scope.*']);}
 public function topicRow(object $t):array{return ['ref'=>$this->ref('topic',$t->id),'name'=>$this->plain($t->name),'complete'=>(bool)$t->status,'complete_date'=>$t->complete_date&&$t->complete_date!=='0000-00-00'?$t->complete_date:null];}
 public function actions(string $grant):array{return array_values(array_filter(['add','edit','delete'],fn($a)=>$this->can($grant.'.'.$a)));}
 public function info(int $session):array{
  $sessions=DB::table('academic_sessions')->orderByDesc('session')->get(['id','session'])->map(fn($s)=>['ref'=>$this->ref('session',$s->id),'name'=>$s->session])->all();
  return ['session_ref'=>$this->ref('session',$this->current()),'session_label'=>DB::table('academic_sessions')->where('id',$this->current())->value('session'),'source_ref'=>$this->ref('session',$session),'sessions'=>$sessions,'courses'=>$this->courses($session)->orderBy('c.class')->orderBy('sec.section')->orderBy('g.name')->orderBy('sub.name')->get()->map(fn($c)=>$this->courseRow($c))->all(),'today'=>$this->today()];
 }
 public function audit(string $action,string $name,int $id):void{$this->ctx->audit($action,'lesson plan '.$name,$id);}
}

