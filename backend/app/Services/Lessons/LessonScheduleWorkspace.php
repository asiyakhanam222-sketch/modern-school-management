<?php
namespace App\Services\Lessons;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Carbon\CarbonImmutable;

class LessonScheduleWorkspace
{
 public function __construct(private LessonBase $base){}
 private const TEXT=['sub_topic','teaching_method','general_objectives','previous_knowledge','comprehensive_questions','presentation'];
 private function viewer():array{
  $u=$this->base->ctx->policy->user();
  if($u['portal']==='staff')$this->base->staff('manage_lesson_plan.view');else abort_unless($this->base->can('lesson_plan.view'),403);
  return $u;
 }
 private function teachers(){
  $q=DB::table('staff')->where('is_active',1)->whereIn('id',DB::table('staff_roles')->where('role_id',2)->select('staff_id'));
  if($this->base->ctx->teacher())$q->where('id',request()->user()->staff_id);
  return $q;
 }
 private function periods(int $session){
  $q=DB::table('subject_timetable as p')->joinSub($this->base->courses($session),'scope',fn($j)=>$j->on('scope.class_id','=','p.class_id')->on('scope.section_id','=','p.section_id')->on('scope.course_id','=','p.subject_group_subject_id'))->join('staff as st','st.id','=','p.staff_id')->where('p.session_id',$session);
  if($this->base->ctx->teacher())$q->where('p.staff_id',request()->user()->staff_id);
  return $q;
 }
 private function planQuery(){
  $s=$this->base->current();$q=$this->base->topicQuery($s)->join('subject_syllabus as plan','plan.topic_id','=','t.id')->leftJoin('staff as st','st.id','=','plan.created_for')->where('plan.session_id',$s);
  if($this->base->ctx->teacher())$q->where('plan.created_for',request()->user()->staff_id);return $q;
 }
 private function planFields():array{return ['plan.*','t.name as topic','l.name as lesson','l.id as lesson_key','scope.*','st.name as teacher_name','st.surname as teacher_surname'];}
 private function findPlan(mixed $ref):object{return $this->planQuery()->where('plan.id',$this->base->resolve('plan',$ref))->firstOrFail($this->planFields());}
 private function publicPlan(object $p):array{
  $out=$this->base->courseRow($p)+['ref'=>$this->base->ref('plan',$p->id),'lesson_ref'=>$this->base->ref('lesson',$p->lesson_key),'topic_ref'=>$this->base->ref('topic',$p->topic_id),'lesson'=>$this->base->plain($p->lesson),'topic'=>$this->base->plain($p->topic),'teacher'=>trim(($p->teacher_name??'').' '.($p->teacher_surname??'')),'date'=>$p->date,'time_from'=>$this->base->time($p->time_from),'time_to'=>$this->base->time($p->time_to),'lacture_youtube_url'=>$this->safeLink($p->lacture_youtube_url),'attachment'=>$p->attachment?$this->fileName($p->attachment):null,'lacture_video'=>$p->lacture_video?$this->fileName($p->lacture_video):null];
  foreach(self::TEXT as $k)$out[$k]=$this->base->plain($p->$k);return $out;
 }
 private function fileName(string $path):string{return preg_replace('/^[a-f0-9]{32}-/','',basename($path));}
 private function releaseFile(string $kind,?string $path):void{
  if($path&&str_starts_with($path,'lesson-plan/'.$kind.'/'))DB::afterCommit(function()use($kind,$path){if(!DB::table('subject_syllabus')->where($kind,$path)->exists())Storage::disk('local')->delete($path);});
 }
 private function safeLink(?string $url):?string{if(!$url)return null;$parts=parse_url($url);return ($parts['scheme']??null)==='https'&&in_array(strtolower($parts['host']??''),['youtube.com','www.youtube.com','m.youtube.com','youtu.be'],true)?$url:null;}
 private function weekStart(string $day):CarbonImmutable{
  $d=CarbonImmutable::parse($day,$this->base->zone())->startOfDay();$days=['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];$start=array_search(ucfirst(strtolower((string)DB::table('sch_settings')->value('start_week'))),$days,true);if($start===false)$start=1;return $d->subDays(($d->dayOfWeek-$start+7)%7);
 }
 public function week(Request $r):array{
  $u=$this->viewer();$session=$this->base->current();$v=$r->validate(['date'=>'nullable|date_format:Y-m-d','teacher'=>'nullable|string|max:250']);
  $start=$this->weekStart($v['date']??$this->base->today());$end=$start->addDays(6);
  $staff=null;$teachers=[];
  if($u['portal']==='staff'){$teachers=$this->teachers()->orderBy('name')->get(['id','name','surname','employee_id'])->map(fn($t)=>['ref'=>$this->base->ref('teacher',$t->id),'name'=>trim($t->name.' '.$t->surname).' · '.$t->employee_id])->all();if(!empty($v['teacher'])){$staff=$this->base->resolve('teacher',$v['teacher']);$this->teachers()->where('id',$staff)->firstOrFail();}elseif($this->base->ctx->teacher())$staff=request()->user()->staff_id;else if($teachers)$staff=$this->base->resolve('teacher',$teachers[0]['ref']);}
  $periods=$this->periods($session)->when($staff,fn($q)=>$q->where('p.staff_id',$staff))->orderBy('p.start_time')->get(['p.id','p.day','p.start_time','p.end_time','p.time_from','p.time_to','p.staff_id','p.room_no','scope.*','st.name as teacher_name','st.surname as teacher_surname']);
  $plans=$this->planQuery()->whereBetween('plan.date',[$start->toDateString(),$end->toDateString()])->when($staff,fn($q)=>$q->where('plan.created_for',$staff))->get($this->planFields());$used=[];$days=[];
  for($i=0;$i<7;$i++){
   $day=$start->addDays($i);$slots=[];
   foreach($periods->where('day',$day->format('l')) as $p){
    $from=$this->base->time($p->start_time?:$p->time_from);$to=$this->base->time($p->end_time?:$p->time_to);
    $match=$plans->first(fn($m)=>$m->date===$day->toDateString()&&$m->assignment_id==$p->assignment_id&&$m->course_id==$p->course_id&&$m->created_for==$p->staff_id&&$this->base->time($m->time_from)===$from&&$this->base->time($m->time_to)===$to);
    if($match)$used[$match->id]=true;
    $slots[]=$this->base->courseRow($p)+['ref'=>$this->base->ref('period',$p->id),'date'=>$day->toDateString(),'time_from'=>$from,'time_to'=>$to,'teacher'=>trim($p->teacher_name.' '.$p->teacher_surname),'room'=>$p->room_no,'plan'=>$match?$this->publicPlan($match):null];
   }
   $days[]=['date'=>$day->toDateString(),'day'=>$day->format('l'),'slots'=>$slots];
  }
  return $this->base->info($session)+['week_start'=>$start->toDateString(),'week_end'=>$end->toDateString(),'previous'=>$start->subWeek()->toDateString(),'next'=>$start->addWeek()->toDateString(),'teachers'=>$teachers,'teacher_ref'=>$staff?$this->base->ref('teacher',$staff):null,'days'=>$days,'other_plans'=>$plans->reject(fn($p)=>isset($used[$p->id]))->map(fn($p)=>$this->publicPlan($p))->values()->all(),'actions'=>$u['portal']==='staff'?$this->base->actions('manage_lesson_plan'):[],'can_comments'=>$u['portal']!=='staff'||$this->base->can('lesson_plan_comments.view'),'can_delete'=>$u['portal']==='staff'&&$this->base->can('manage_lesson_plan.edit')];
 }
 public function choices(Request $r,bool $forTopics=false):array{
  if($forTopics)$this->base->staff('topic.view');else $this->viewer();$session=$this->base->current();$c=$this->base->course($session,$r->query('assignment'),$r->query('course'));
  $lessons=$this->base->lessonQuery($session)->where('scope.assignment_id',$c->assignment_id)->where('scope.course_id',$c->course_id)->orderBy('l.id')->get(['l.id','l.name']);
  $topics=DB::table('topic')->where('session_id',$session)->whereIn('lesson_id',$lessons->pluck('id'))->orderBy('id')->get()->groupBy('lesson_id');
  return ['lessons'=>$lessons->map(fn($l)=>['ref'=>$this->base->ref('lesson',$l->id),'name'=>$this->base->plain($l->name),'topics'=>$topics->get($l->id,collect())->map(fn($t)=>$this->base->topicRow($t))->all()])->all()];
 }
 public function detail(Request $r):array{$this->viewer();return $this->publicPlan($this->findPlan($r->query('ref')));}
 public function write(Request $r):array{
  $this->base->staff('manage_lesson_plan.view');$ref=$r->query('ref');$delete=$r->isMethod('DELETE');abort_if($delete&&!$ref,404);$this->base->staff('manage_lesson_plan.'.($ref?'edit':'add'));
  $rules=['confirmed'=>'accepted','session_ref'=>'required|string'];
  if(!$delete){$rules+=['period_ref'=>$ref?'nullable|string':'required|string','lesson_ref'=>'required|string','topic_ref'=>'required|string','date'=>'required|date_format:Y-m-d','time_from'=>'required|date_format:H:i','time_to'=>'required|date_format:H:i|after:time_from','lacture_youtube_url'=>'nullable|url|max:255','attachment'=>'nullable|file|mimes:pdf,doc,docx,ppt,pptx,txt,jpg,jpeg,png|max:10240','lacture_video'=>'nullable|file|mimes:mp4,webm,mov,mpeg|max:51200','remove_attachment'=>'nullable|boolean','remove_video'=>'nullable|boolean'];foreach(self::TEXT as $k)$rules[$k]='nullable|string|max:20000';}
  $v=$r->validate($rules);$uploads=[];
  try{return DB::transaction(function()use($r,$v,$ref,$delete,&$uploads){$this->base->ctx->lock();$session=$this->base->verifySession($v['session_ref']);$old=$ref?$this->findPlan($ref):null;
   if($delete){$this->base->ensure(!DB::table('lesson_plan_forum')->where('subject_syllabus_id',$old->id)->exists(),'Remove forum comments according to policy before deleting the plan.');DB::table('subject_syllabus')->where('id',$old->id)->delete();$this->releaseFile('attachment',$old->attachment);$this->releaseFile('lacture_video',$old->lacture_video);$this->base->audit('delete','schedule',$old->id);return ['message'=>'Lesson plan deleted'];}
   $t=$this->base->topic($this->base->resolve('topic',$v['topic_ref']));abort_unless($t->lesson_id===$this->base->resolve('lesson',$v['lesson_ref']),422,'Select a topic from the chosen lesson.');
   if($old){$assignment=$old->assignment_id;$course=$old->course_id;$teacher=$old->created_for;}
   else {$period=$this->periods($session)->where('p.id',$this->base->resolve('period',$v['period_ref']))->firstOrFail(['p.staff_id','scope.*']);$assignment=$period->assignment_id;$course=$period->course_id;$teacher=$period->staff_id;}
   abort_unless($t->assignment_id==$assignment&&$t->course_id==$course,403,'Topic is not in this period subject.');
   if(!empty($v['lacture_youtube_url']))$this->base->ensure($this->safeLink($v['lacture_youtube_url'])!==null,'Enter a valid HTTPS YouTube URL.');
   $existing=$this->planQuery()->where('plan.created_for',$teacher)->where('plan.date',$v['date'])->where('scope.assignment_id',$assignment)->where('scope.course_id',$course)->when($old,fn($q)=>$q->where('plan.id','!=',$old->id))->get($this->planFields());
   foreach($existing as $p)$this->base->ensure($this->base->time($p->time_from)!==$v['time_from']||$this->base->time($p->time_to)!==$v['time_to'],'A lesson plan already exists in this period.');
   $data=['session_id'=>$session,'topic_id'=>$t->id,'created_by'=>$old?->created_by??$r->user()->staff_id,'created_for'=>$teacher,'date'=>$v['date'],'time_from'=>$v['time_from'],'time_to'=>$v['time_to'],'lacture_youtube_url'=>$v['lacture_youtube_url']??'','status'=>$old?->status??0];
   foreach(self::TEXT as $k)$data[$k]=$v[$k]??'';
   foreach(['attachment'=>'remove_attachment','lacture_video'=>'remove_video'] as $k=>$remove){
    $data[$k]=$old?->$k??'';if(!empty($v[$remove]))$data[$k]='';
    if($r->hasFile($k)){$file=$r->file($k);$name=preg_replace('/[^a-zA-Z0-9._-]+/','_',basename($file->getClientOriginalName()));$name=substr($name,0,180)?:'document';$path=$file->storeAs('lesson-plan/'.$k,bin2hex(random_bytes(16)).'-'.$name,'local');abort_unless($path,500);$uploads[]=$path;$data[$k]=$path;}
   }
   if($old){DB::table('subject_syllabus')->where('id',$old->id)->update($data);foreach(['attachment','lacture_video'] as $kind)if($old->$kind!==$data[$kind])$this->releaseFile($kind,$old->$kind);$id=$old->id;}else $id=DB::table('subject_syllabus')->insertGetId($data);
   $this->base->audit($old?'update':'create','schedule',$id);return ['message'=>'Lesson plan saved','ref'=>$this->base->ref('plan',$id)];
  });}catch(\Throwable $e){foreach($uploads as $path)Storage::disk('local')->delete($path);throw $e;}
 }
 public function download(Request $r){
  $this->viewer();$p=$this->findPlan($r->query('ref'));$kind=$r->validate(['kind'=>'required|in:attachment,lacture_video'])['kind'];$path=$p->$kind;
  abort_unless(is_string($path)&&str_starts_with($path,'lesson-plan/'.$kind.'/')&&Storage::disk('local')->exists($path),404,'File not available in modern private storage.');return Storage::disk('local')->download($path,$this->fileName($path));
 }
 public function comments(Request $r):array{
  $u=$this->viewer();$p=$this->findPlan($r->query('ref'));if($u['portal']==='staff')$this->base->staff('lesson_plan_comments.view');
  if(!$r->isMethod('GET')){
   abort_if($u['portal']==='parent',403);$r->validate(['confirmed'=>'accepted']);
   if($r->isMethod('DELETE')){$comment=DB::table('lesson_plan_forum')->where('subject_syllabus_id',$p->id)->where('id',$this->base->resolve('comment',$r->query('comment')))->firstOrFail();if($u['portal']==='staff'){$this->base->staff('lesson_plan_comments.delete');abort_unless($comment->staff_id==$r->user()->staff_id||$this->base->can('*'),403);}else abort_unless($comment->type==='student'&&$comment->student_id==$u['selected_student_id'],403);DB::table('lesson_plan_forum')->where('id',$comment->id)->delete();return ['message'=>'Comment deleted'];}
   if($u['portal']==='staff')$this->base->staff('lesson_plan_comments.add');$v=$r->validate(['message'=>'required|string|max:4000']);
   DB::table('lesson_plan_forum')->insert(['subject_syllabus_id'=>$p->id,'type'=>$u['portal'],'staff_id'=>$u['portal']==='staff'?$r->user()->staff_id:null,'student_id'=>$u['portal']==='student'?$u['selected_student_id']:null,'message'=>$v['message'],'created_date'=>now()->toDateTimeString()]);return ['message'=>'Comment added'];
  }
  $rows=DB::table('lesson_plan_forum as f')->leftJoin('staff as st','st.id','=','f.staff_id')->leftJoin('students as s','s.id','=','f.student_id')->where('f.subject_syllabus_id',$p->id)->orderBy('f.id')->get(['f.*','st.name','st.surname','s.firstname','s.lastname'])->map(fn($c)=>['ref'=>$this->base->ref('comment',$c->id),'name'=>$c->type==='staff'?trim($c->name.' '.$c->surname):trim($c->firstname.' '.$c->lastname),'message'=>$this->base->plain($c->message),'date'=>$c->created_date,'can_delete'=>$u['portal']==='staff'?$this->base->can('lesson_plan_comments.delete')&&($c->staff_id==$r->user()->staff_id||$this->base->can('*')):($u['portal']==='student'&&$c->type==='student'&&$c->student_id==$u['selected_student_id'])])->all();
  return ['rows'=>$rows,'can_add'=>$u['portal']==='staff'?$this->base->can('lesson_plan_comments.add'):$u['portal']==='student'];
 }
}




