<?php
namespace App\Services\Lessons;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CurriculumWorkspace
{
 public function __construct(public LessonBase $base){}
 private const GRANTS=['lessons'=>'lesson','topics'=>'topic','status'=>'manage_syllabus_status','copy'=>'copy_old_lesson'];
 private function grant(string $kind):string{abort_unless(isset(self::GRANTS[$kind]),404);return self::GRANTS[$kind];}
 public function listing(Request $r,string $kind):array{
  $grant=$this->grant($kind);$u=$this->base->ctx->policy->user();
  if($u['portal']==='staff')$this->base->staff($grant.'.view');else abort_unless($kind==='status'&&$this->base->can('lesson_plan.view'),403);
  $session=$kind==='copy'&&$r->filled('source')?$this->base->resolve('session',$r->query('source')):$this->base->current();
  abort_unless(DB::table('academic_sessions')->where('id',$session)->exists(),404);
  $v=$r->validate(['q'=>'nullable|string|max:150','page'=>'nullable|integer|min:1|max:100000','assignment'=>'nullable|string','course'=>'nullable|string','lesson'=>'nullable|string','state'=>'nullable|in:complete,incomplete']);
  $q=$this->base->lessonQuery($session);
  if(!empty($v['assignment'])||!empty($v['course'])){
   $c=$this->base->course($session,$v['assignment']??null,$v['course']??null);$q->where('scope.assignment_id',$c->assignment_id)->where('scope.course_id',$c->course_id);
  }
  if(!empty($v['lesson']))$q->where('l.id',$this->base->resolve('lesson',$v['lesson']));
  if(!empty($v['q']))$q->where(fn($x)=>$x->where('l.name','like','%'.$v['q'].'%')->orWhereExists(fn($t)=>$t->selectRaw('1')->from('topic as tt')->whereColumn('tt.lesson_id','l.id')->where('tt.name','like','%'.$v['q'].'%')));
  $topicTotal=DB::table('topic')->where('session_id',$session)->whereIn('lesson_id',(clone $q)->select('l.id'))->when(!empty($v['state']),fn($t)=>$t->where('status',$v['state']==='complete'?1:0))->count();
  $total=$q->count();$last=max(1,(int)ceil($total/25));$page=min($last,$v['page']??1);
  $records=$q->orderBy('l.id')->forPage($page,25)->get(['l.id','l.name','scope.*']);
  $topics=DB::table('topic')->where('session_id',$session)->whereIn('lesson_id',$records->pluck('id'))->orderBy('id')->get()->groupBy('lesson_id');
  $rows=$records->map(function($l)use($topics,$v){$all=$topics->get($l->id,collect());$filtered=$all->filter(fn($t)=>empty($v['state'])||((bool)$t->status===($v['state']==='complete')));return $this->base->courseRow($l)+['ref'=>$this->base->ref('lesson',$l->id),'name'=>$this->base->plain($l->name),'topics'=>$filtered->map(fn($t)=>$this->base->topicRow($t))->values()->all(),'topic_count'=>$all->count(),'completed'=>$all->where('status',1)->count()];})->all();
  $info=$this->base->info($session);return $info+['rows'=>$rows,'total'=>$total,'topic_total'=>$topicTotal,'page'=>$page,'last_page'=>$last,'actions'=>$u['portal']==='staff'?$this->base->actions($grant):[],'destination_courses'=>$kind==='copy'?$this->base->info($this->base->current())['courses']:[],'can_copy'=>$kind==='copy'&&$u['portal']==='staff'];
 }
 private function duplicate(string $table,array $where,string $name,?int $id=null):bool{return DB::table($table)->where($where)->whereRaw('LOWER(TRIM(name)) = LOWER(?)',[trim($name)])->when($id,fn($q)=>$q->where('id','!=',$id))->exists();}
 public function write(Request $r,string $kind):array{
  abort_unless(in_array($kind,['lessons','topics']),404);$g=$this->grant($kind);$this->base->staff($g.'.view');
  $type=$kind==='lessons'?'lesson':'topic';$ref=$r->query('ref');$id=$ref?$this->base->resolve($type,$ref):null;$delete=$r->isMethod('DELETE');
  abort_if(($delete||$r->isMethod('PATCH'))&&!$id,404);
  $this->base->staff($g.'.'.($delete?'delete':($id?'edit':'add')));
  $rules=['confirmed'=>'accepted','session_ref'=>'required|string'];
  if(!$delete)$rules+=($id?['name'=>'required|string|max:255']:['names'=>'required|array|min:1|max:100','names.*'=>'required|string|max:255'])+($kind==='lessons'?['assignment_ref'=>'required|string','course_ref'=>'required|string']:['lesson_ref'=>'required|string']);
  $v=$r->validate($rules);
  return DB::transaction(function()use($v,$kind,$id,$type,$delete){
   $this->base->ctx->lock();$session=$this->base->verifySession($v['session_ref']);
   $old=$id?($type==='lesson'?$this->base->lesson($id):$this->base->topic($id)):null;
   if($delete){$this->remove($type,$id);return ['message'=>ucfirst($type).' deleted'];}
   if($type==='lesson'){
    $c=$this->base->course($session,$v['assignment_ref'],$v['course_ref']);$where=['session_id'=>$session,'subject_group_subject_id'=>$c->course_id,'subject_group_class_sections_id'=>$c->assignment_id];
    if($old&&($old->assignment_id!=$c->assignment_id||$old->course_id!=$c->course_id))$this->base->ensure(!DB::table('topic')->where('lesson_id',$id)->exists(),'Remove or reassign topics before changing a lesson subject.');
   }else{
    $l=$this->base->lesson($this->base->resolve('lesson',$v['lesson_ref']));$where=['session_id'=>$session,'lesson_id'=>$l->id];
    if($old&&$old->lesson_id!=$l->id)$this->base->ensure(!DB::table('subject_syllabus')->where('topic_id',$id)->exists(),'A scheduled topic cannot move between lessons.');
   }
   $names=$id?[$v['name']]:$v['names'];$saved=[];
   foreach($names as $name){$name=trim($name);$this->base->ensure($name!==''&&!$this->duplicate($type,$where,$name,$id),'A lesson/topic with that name already exists.');
    if($id){DB::table($type)->where('id',$id)->update($where+['name'=>$name]);$record=$id;}else $record=DB::table($type)->insertGetId($where+['name'=>$name]+($type==='topic'?['status'=>0,'complete_date'=>null]:[]));
    $this->base->audit($id?'update':'create',$type,$record);$saved[]=$this->base->ref($type,$record);
   }return ['message'=>count($saved).' record(s) saved','refs'=>$saved];
  });
 }
 private function remove(string $type,int $id):void{
  if($type==='lesson'){$this->base->lesson($id);$this->base->ensure(!DB::table('topic')->where('lesson_id',$id)->exists(),'Remove unused topics first; retain scheduled history.');}
  else {$this->base->topic($id);$this->base->ensure(!DB::table('subject_syllabus')->where('topic_id',$id)->exists(),'This topic is linked to lesson plan history.');}
  DB::table($type)->where('id',$id)->delete();$this->base->audit('delete',$type,$id);
 }
 public function bulk(Request $r,string $kind):array{
  abort_unless(in_array($kind,['lessons','topics']),404);$g=$this->grant($kind);$this->base->staff($g.'.view');$this->base->staff($g.'.delete');$type=$kind==='lessons'?'lesson':'topic';
  $v=$r->validate(['confirmed'=>'accepted','session_ref'=>'required|string','refs'=>'required|array|min:1|max:100','refs.*'=>'required|string|distinct']);
  return DB::transaction(function()use($type,$v){$this->base->ctx->lock();$this->base->verifySession($v['session_ref']);foreach($v['refs'] as $ref)$this->remove($type,$this->base->resolve($type,$ref));return ['message'=>count($v['refs']).' records deleted'];});
 }
 public function status(Request $r):array{
  $this->base->staff('manage_syllabus_status.view');$this->base->staff('manage_syllabus_status.edit');
  $v=$r->validate(['confirmed'=>'accepted','session_ref'=>'required|string','complete'=>'required|boolean','complete_date'=>'required_if:complete,true|nullable|date_format:Y-m-d']);
  return DB::transaction(function()use($r,$v){$this->base->ctx->lock();$this->base->verifySession($v['session_ref']);$t=$this->base->topic($this->base->resolve('topic',$r->query('ref')));$this->base->ensure(!$v['complete']||!empty($v['complete_date']),'Choose completion date.');DB::table('topic')->where('id',$t->id)->update(['status'=>$v['complete']?1:0,'complete_date'=>$v['complete']?$v['complete_date']:null]);$this->base->audit('update','topic status',$t->id);return ['message'=>'Syllabus status updated'];});
 }
 public function copy(Request $r):array{
  $this->base->staff('copy_old_lesson.view');
  $v=$r->validate(['confirmed'=>'accepted','session_ref'=>'required|string','source_ref'=>'required|string','source_assignment'=>'required|string','source_course'=>'required|string','assignment_ref'=>'required|string','course_ref'=>'required|string','topics'=>'required|array|min:1|max:500','topics.*'=>'required|string|distinct']);
  return DB::transaction(function()use($v){$this->base->ctx->lock();$current=$this->base->verifySession($v['session_ref']);$source=$this->base->resolve('session',$v['source_ref']);$from=$this->base->course($source,$v['source_assignment'],$v['source_course']);$to=$this->base->course($current,$v['assignment_ref'],$v['course_ref']);$this->base->ensure($source!==$current||$from->assignment_id!=$to->assignment_id||$from->course_id!=$to->course_id,'Choose a different destination.');
   $count=0;$skipped=0;
   foreach($v['topics'] as $ref){$t=$this->base->topic($this->base->resolve('topic',$ref),$source);abort_unless($t->assignment_id==$from->assignment_id&&$t->course_id==$from->course_id,403);
    $where=['session_id'=>$current,'subject_group_subject_id'=>$to->course_id,'subject_group_class_sections_id'=>$to->assignment_id];$name=$this->base->plain($t->lesson_name);
    $l=DB::table('lesson')->where($where)->whereRaw('LOWER(TRIM(name)) = LOWER(?)',[$name])->first();$lesson=$l?$l->id:DB::table('lesson')->insertGetId($where+['name'=>$name]);
    $parent=['session_id'=>$current,'lesson_id'=>$lesson];$name=$this->base->plain($t->name);if($this->duplicate('topic',$parent,$name)){$skipped++;continue;}$id=DB::table('topic')->insertGetId($parent+['name'=>$name,'status'=>0,'complete_date'=>null]);$this->base->audit('copy','topic',$id);$count++;
   }return ['message'=>"$count topics copied; $skipped existing topics skipped.",'copied'=>$count,'skipped'=>$skipped];
  });
 }
}


