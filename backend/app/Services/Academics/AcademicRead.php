<?php
namespace App\Services\Academics;
use App\Policies\AcademicPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
class AcademicRead{
 public const SCOPED=['subject-groups','group-assignments','class-teachers','timetable','teacher-timetable','promotions'];
 public const SORT=[
 'sessions'=>['session'],'classes'=>['class'],'sections'=>['section'],'subjects'=>['name','code','type'],'subject-groups'=>['name','description'],
 'class-sections'=>['class','section'],'class-teachers'=>['class','section','teacher'],'timings'=>['class','section','time'],
 'group-assignments'=>['group_name','class','section'],'timetable'=>['day','start_time','class','section','teacher','subject','room_no'],'teacher-timetable'=>['day','start_time','teacher','class','section','subject','room_no'],
 'promotions'=>['admission_no','firstname','lastname','father_name','dob','class','section']
 ];
 public function __construct(public AcademicContext $ctx){}
 public function table(string $key):string{
 $model=AcademicPolicy::MODULES[$key][0];
 return (new $model)->getTable();
 }
 public function query(string $key):Builder{
 $q=DB::table($this->table($key).' as r')->select('r.*');
 if(in_array($key,self::SCOPED,true))$q->where('r.session_id',$this->ctx->required());
 $pairs=$this->ctx->pairs();
 if($key==='classes'&&$this->ctx->restricted())$q->whereIn('r.id',$pairs->select('cs.class_id'));
 if($key==='sections'&&$this->ctx->restricted())$q->whereIn('r.id',$pairs->select('cs.section_id'));
 if($key==='subject-groups'&&$this->ctx->restricted())$q->whereIn('r.id',DB::table('subject_group_class_sections')->select('subject_group_id')->whereIn('class_section_id',$pairs->select('cs.id')));
 if(in_array($key,['class-sections','class-teachers','timings','timetable','teacher-timetable','group-assignments','promotions'])){
 if(in_array($key,['timings','group-assignments']))$q->join('class_sections as p','p.id','=','r.class_section_id');
 elseif($key==='class-sections')$q->join('class_sections as p','p.id','=','r.id');
 else $q->join('class_sections as p',fn($j)=>$j->on('p.class_id','=','r.class_id')->on('p.section_id','=','r.section_id'));
 $q->whereIn('p.id',$pairs->select('cs.id'))->join('classes as c','p.class_id','=','c.id')->join('sections as s','p.section_id','=','s.id');
 if($key==='promotions'){
 $q->join('students as st','r.student_id','=','st.id')->where('st.is_active','yes')->where('r.is_leave',0)->where(fn($x)=>$x->where('r.is_alumni',0)->orWhereNull('r.is_alumni'))
 ->select(['r.id','r.session_id','st.firstname','st.lastname','st.admission_no','st.father_name','st.dob','r.student_id']);
 }
 $q->addSelect(['c.class','s.section','p.id as pair_id']);
 }
 if(in_array($key,['timetable','teacher-timetable','class-teachers'])){
 $q->join('staff as t','t.id','=','r.staff_id')->addSelect(['t.name as teacher','t.surname as surname']);
 if($key==='teacher-timetable'&&$this->ctx->teacher())$q->where('r.staff_id',request()->user()->staff_id);
 }
 if(in_array($key,['timetable','teacher-timetable','group-assignments']))$q->join('subject_groups as g','g.id','=','r.subject_group_id')->addSelect('g.name as group_name');
 if(in_array($key,['timetable','teacher-timetable'])){
 $q->join('subject_group_subjects as m','m.id','=','r.subject_group_subject_id')->join('subjects as u','u.id','=','m.subject_id')->addSelect(['u.name as subject','u.code as subject_code','u.id as subject_id']);
 }
 return DB::query()->fromSub($q,'records');
 }
 public function list(string $key,Request $request){
 $v=$request->validate(['q'=>'nullable|string|max:100','page'=>'sometimes|integer|min:1','per_page'=>'sometimes|integer|min:1|max:100','sort'=>'sometimes|in:id,'.implode(',',self::SORT[$key]),'direction'=>'sometimes|in:asc,desc','target_session_id'=>'sometimes|integer|min:1']);
 $q=$this->query($key);
 $fields=self::SORT[$key];
 if(trim($v['q']??'')!=='')$q->where(function($where)use($fields,$v){
 foreach($fields as $field)$where->orWhere($field,'like','%'.$v['q'].'%');
 if(in_array('teacher',$fields))$where->orWhere('surname','like','%'.$v['q'].'%');
 });
 $filters=match($key){
 'classes'=>['section_id'],'subjects'=>['type'],'class-sections'=>['class_id','section_id'],'class-teachers'=>['pair_id','staff_id'],'group-assignments'=>['pair_id','subject_group_id'],'timings','promotions'=>['pair_id'],'timetable','teacher-timetable'=>['pair_id','staff_id','subject_group_id','day','subject_id'],'subject-groups'=>['pair_id','subject_id'],default=>[]};
 foreach($filters as $f)if($request->filled($f)){
 $value=$request->validate([$f=>in_array($f,['day','type'])?'string|max:25':'integer|min:1'])[$f];
 if($key==='classes')$q->whereIn('id',DB::table('class_sections')->select('class_id')->where('section_id',$value));
 elseif($key==='subject-groups')$q->whereIn('id',DB::table($f==='pair_id'?'subject_group_class_sections':'subject_group_subjects')->select('subject_group_id')->where($f==='pair_id'?'class_section_id':$f,$value));
 else $q->where($f,$value);
 }
 if($key==='promotions'){
 $request->validate(['pair_id'=>'required|integer|min:1']);
 if(isset($v['target_session_id']))$q->whereNotIn('student_id',DB::table('student_session')->select('student_id')->whereNotNull('student_id')->where('session_id',$v['target_session_id']));
 }
 $sort=$v['sort']??$fields[0];$direction=$v['direction']??'asc';
 if($sort==='day'){
 $cases='CASE day ';
 foreach($this->days() as $i=>$day)$cases.="WHEN '$day' THEN $i ";
 $q->orderByRaw($cases.'END '.$direction)->orderBy('start_time',$direction);
 }else $q->orderBy($sort,$direction);
 $result=$q->orderBy('id')->paginate($v['per_page']??15);
 $this->decorate($key,$result->items());
 return $result;
 }
 public function one(string $key,int $id):object{
 $row=$this->query($key)->where('id',$id)->firstOrFail();
 $this->decorate($key,[$row]);return $row;
 }
 private function decorate(string $key,array $rows):void{
 $ids=array_column($rows,'id');
 if(!$ids)return;
 if($key==='classes'){
 $links=$this->ctx->pairs()->whereIn('cs.class_id',$ids)->get()->groupBy('class_id');
 foreach($rows as $r)$r->section_ids=$links->get($r->id,collect())->pluck('section_id')->all();
 }
 if($key==='subject-groups'){
 $links=DB::table('subject_group_class_sections')->whereIn('subject_group_id',$ids)->whereIn('class_section_id',$this->ctx->pairs()->select('cs.id'))->get()->groupBy('subject_group_id');
 $subjects=DB::table('subject_group_subjects')->whereIn('subject_group_id',$ids)->get()->groupBy('subject_group_id');
 foreach($rows as $r){
 $r->class_section_ids=$links->get($r->id,collect())->pluck('class_section_id')->all();
 $r->subject_ids=$subjects->get($r->id,collect())->pluck('subject_id')->all();
 }
 }
 foreach($rows as $r){
 if(isset($r->pair_id))$r->class_section_id=$r->pair_id;
 if(isset($r->teacher))$r->teacher=trim($r->teacher.' '.$r->surname);
 if($key==='sessions')$r->is_default=$r->id===$this->ctx->standard();
 }
 }
 public function days():array{
 $days=['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'];
 $start=array_search(ucfirst(strtolower((string)DB::table('sch_settings')->value('start_week'))),$days,true)?:0;
 return array_merge(array_slice($days,$start),array_slice($days,0,$start));
 }
 public function teachers(){
 return DB::table('staff')->where('is_active',1)->whereIn('id',DB::table('staff_roles')->select('staff_id')->where('role_id',2));
 }
 public function options(string $key):array{
 $out=['actions'=>$this->ctx->policy->actions($key),'sort'=>self::SORT[$key],'context'=>$this->ctx->summary()];
 if($key==='promotions')$out['targets']=DB::table('academic_sessions')->where('id','!=',$this->ctx->current())->orderByDesc('session')->get(['id','session as label']);
 if(in_array($key,['classes','class-sections']))$out['sections']=$this->query('sections')->orderBy('section')->get(['id','section as label']);
 if($key==='class-sections')$out['classes']=$this->query('classes')->orderBy('class')->get(['id','class as label']);
 if(!in_array($key,['classes','sections','subjects','sessions'])){
 $out['pairs']=$this->ctx->pairs()->join('classes as c','c.id','=','cs.class_id')->join('sections as s','s.id','=','cs.section_id')->orderBy('c.class')->orderBy('s.section')->get(['cs.id','cs.class_id','cs.section_id','c.class','s.section'])->map(fn($p)=>['id'=>$p->id,'class_id'=>$p->class_id,'section_id'=>$p->section_id,'class'=>$p->class,'section'=>$p->section,'label'=>$p->class.' / '.$p->section]);
 }
 if($key==='subject-groups')$out['subjects']=DB::table('subjects')->orderBy('name')->get(['id','name as label']);
 if(in_array($key,['group-assignments','timetable','teacher-timetable']))$out['groups']=$this->query('subject-groups')->orderBy('name')->get(['id','name as label']);
 if(in_array($key,['timetable','teacher-timetable','class-teachers'])){
 $t=$this->teachers();
 if($key==='teacher-timetable'&&$this->ctx->teacher())$t->where('id',request()->user()->staff_id);
 if($this->ctx->policy->user()['portal']==='staff')$out['teachers']=$t->orderBy('name')->get(['id','name','surname','employee_id'])->map(fn($r)=>['id'=>$r->id,'label'=>trim($r->name.' '.$r->surname).' ('.$r->employee_id.')']);
 }
 if(in_array($key,['timetable','teacher-timetable'])){
 $out['days']=$this->days();
 $out['subjects']=DB::table('subjects')->orderBy('name')->get(['id','name as label']);
 $out['courses']=DB::table('subject_group_class_sections as a')->join('subject_groups as g','g.id','=','a.subject_group_id')->join('subject_group_subjects as m','m.subject_group_id','=','g.id')->join('subjects as s','m.subject_id','=','s.id')->where('a.session_id',$this->ctx->current())->where('m.session_id',$this->ctx->current())->whereIn('a.class_section_id',$this->ctx->pairs()->select('cs.id'))->get(['m.id','a.class_section_id as pair','g.id as subject_group_id','g.name as group_name','s.id as subject_id','s.name as label','s.code']);
 }
 return $out;
 }
}
