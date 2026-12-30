<?php
namespace App\Services\Academics;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use App\Http\Requests\AcademicRequest;
use Illuminate\Support\Arr;

class AcademicWrite{
 public function __construct(public AcademicRead $read,public AcademicContext $ctx,public HistoryGuard $history,public ScheduleService $schedule,public PromotionService $promotions){}
 private function fail(string $msg):never{throw ValidationException::withMessages(['record'=>$msg]);}
 public function run(string $key,?int $id,array $data,bool $delete=false):array{
 return DB::transaction(function()use($key,$id,$data,$delete){
 $this->ctx->lock();
 if(in_array($key,AcademicRead::SCOPED,true)){
 $session=$this->ctx->required();
 if(request()->has('session_id')&&request()->integer('session_id')!==$session)$this->fail('Academic session changed. Reload and retry.');
 }
 if($key==='promotions')return $this->promotions->apply($data);
 if(isset($data['rows'])){
 $ids=[];
 foreach($data['rows'] as $row){
 $rowId=isset($row['id'])?(int)$row['id']:null;
 $clean=Arr::only($row,array_keys(AcademicRequest::fields($key,(bool)$rowId)));
 $ids[]=$this->save($key,$rowId,$clean);
 }
 return ['ids'=>$ids];
 }
 if($delete){
 $this->read->one($key,$id);
 $this->remove($key,$id);
 $this->ctx->audit('delete',$key,$id);
 return ['message'=>'Record removed.'];
 }
 return ['id'=>$this->save($key,$id,$data)];
 },3);
 }
 private function remove(string $key,int $id):void{
 if($key==='sessions'&&in_array($id,[$this->ctx->current(),$this->ctx->standard()],true))$this->fail('Choose a different current and default session before removing this one.');
 if($key==='classes'||$key==='subject-groups'){
 if($this->ctx->restricted())abort(403);
 foreach($key==='classes'?['class_sections']:['subject_group_class_sections','subject_group_subjects'] as $table){
 foreach(DB::table($table)->where($key==='classes'?'class_id':'subject_group_id',$id)->pluck('id') as $child)$this->history->remove($table,$child);
 }
 }
 if($key==='group-assignments'){
 $group=DB::table('subject_group_class_sections')->find($id);
 if(DB::table('subject_group_class_sections')->where('subject_group_id',$group->subject_group_id)->count()<=1)$this->fail('A subject group needs at least one section. Edit the group to replace it.');
 }
 if($key==='class-sections')$this->retainClass(DB::table('class_sections')->find($id)->class_id);
 $this->history->remove($this->read->table($key),$id);
 }
 private function retainClass(int $id):void{
 if(DB::table('class_sections')->where('class_id',$id)->count()<=1)$this->fail('A class needs at least one section. Edit the class to replace it.');
 }
 private function unique(string $table,array $fields,?int $id):void{
 $q=DB::table($table);
 if($id)$q->where('id','!=',$id);
 foreach($fields as $field=>$value){
 if(in_array($field,['class','section','name','code','session']))$q->whereRaw("LOWER(TRIM(`$field`)) = LOWER(?)",[$value]);
 else $q->where($field,$value);
 }
 if($q->exists())$this->fail('Duplicate '.str_replace('_',' ',array_key_first($fields)).' or assignment.');
 }
 private function persist(string $table,?int $id,array $values):int{
 if(!$id)return DB::table($table)->insertGetId($values);
 DB::table($table)->where('id',$id)->update($values);
 return $id;
 }
 private function sync(string $table,array $parent,string $column,array $values):void{
 $old=DB::table($table)->where($parent)->pluck('id',$column)->all();
 foreach(array_diff(array_keys($old),$values) as $removed)$this->history->remove($table,$old[$removed]);
 foreach(array_diff($values,array_keys($old)) as $value)DB::table($table)->insert($parent+[$column=>$value]);
 }
 private function checkIds(string $table,array $ids):void{
 if(DB::table($table)->whereIn('id',$ids)->count()!==count($ids))$this->fail('Invalid or repeated selection.');
 }
 private function save(string $key,?int $id,array $data):int{
 $table=$this->read->table($key);
 $old=$id?$this->read->one($key,$id):null;
 if(in_array($key,AcademicRead::SCOPED))$data['session_id']=$this->ctx->required();
 $pair=isset($data['class_section_id'])?$this->ctx->pair((int)$data['class_section_id']):null;
 switch($key){
 case 'sessions':
 case 'sections':
 case 'subjects':
 case 'classes':
 $field=['sessions'=>'session','sections'=>'section','subjects'=>'name','classes'=>'class'][$key];
 $this->unique($table,[$field=>$data[$field]],$id);
 if($key==='subjects'){
 $data['code']=$data['code']??'';
 if($data['code']!=='')$this->unique($table,['code'=>$data['code']],$id);
 }
 if($key==='classes'){
 abort_if($this->ctx->restricted(),403);
 $this->checkIds('sections',$data['section_ids']);
 $id=$this->persist($table,$id,['class'=>$data['class']]);
 $this->sync('class_sections',['class_id'=>$id],'section_id',$data['section_ids']);
 }else $id=$this->persist($table,$id,$data);
 break;
 case 'class-sections':
 abort_if($this->ctx->restricted(),403);
 $this->checkIds('classes',[$data['class_id']]);
 $this->checkIds('sections',[$data['section_id']]);
 $this->unique($table,$data,$id);
 if($old&&($old->class_id!=$data['class_id']||$old->section_id!=$data['section_id'])){
 if($old->class_id!=$data['class_id'])$this->retainClass($old->class_id);
 $this->history->check($table,$id);
 }
 $id=$this->persist($table,$id,$data);
 break;
 case 'subject-groups':
 abort_if($this->ctx->restricted(),403);
 $this->unique($table,Arr::only($data,['name','session_id']),$id);
 $this->checkIds('subjects',$data['subject_ids']);
 $this->checkIds('class_sections',$data['class_section_ids']);
 if(DB::table('class_sections')->whereIn('id',$data['class_section_ids'])->distinct()->count('class_id')!==1)$this->fail('Select sections of a single class.');
 if(DB::table('subject_group_class_sections')->where('session_id',$data['session_id'])->whereIn('class_section_id',$data['class_section_ids'])->when($id,fn($q)=>$q->where('subject_group_id','!=',$id))->exists())$this->fail('A selected section already has a subject group in this session.');
 $id=$this->persist($table,$id,Arr::only($data,['session_id','name','description']));
 $parent=['subject_group_id'=>$id,'session_id'=>$data['session_id']];
 $this->sync('subject_group_subjects',$parent,'subject_id',$data['subject_ids']);
 $this->sync('subject_group_class_sections',$parent,'class_section_id',$data['class_section_ids']);
 break;
 case 'group-assignments':
 $this->read->one('subject-groups',(int)$data['subject_group_id']);
 $this->unique($table,Arr::only($data,['class_section_id','session_id']),$id);
 if($old&&($old->class_section_id!=$pair->id||$old->subject_group_id!=$data['subject_group_id'])){
 $this->history->check($table,$id);
 if($old->subject_group_id!=$data['subject_group_id']&&DB::table($table)->where('subject_group_id',$old->subject_group_id)->count()===1)$this->fail('Cannot leave the original group empty.');
 }
 if(DB::table($table.' as a')->join('class_sections as c','a.class_section_id','=','c.id')->where('a.subject_group_id',$data['subject_group_id'])->where('c.class_id','!=',$pair->class_id)->when($id,fn($q)=>$q->where('a.id','!=',$id))->exists())$this->fail('Use sections from the same class.');
 $id=$this->persist($table,$id,$data);
 break;
 case 'class-teachers':
 $teachers=$old?[$data['staff_id']]:$data['staff_ids'];
 if($this->read->teachers()->whereIn('id',$teachers)->count()!==count($teachers))$this->fail('Choose active teachers only.');
 foreach($teachers as $staff){
 $values=['session_id'=>$data['session_id'],'staff_id'=>$staff,'class_id'=>$pair->class_id,'section_id'=>$pair->section_id];
 $this->unique($table,$values,$old?->id);
 $id=$this->persist($table,$old?->id,$values);
 $this->ctx->audit($old?'update':'create',$key,$id);
 }
 return $id;
 case 'timings':
 $this->unique($table,['class_section_id'=>$pair->id],$id);
 $data['time'].=':00';
 $id=$this->persist($table,$id,$data);
 break;
 case 'timetable':
 if($old)$this->history->check($table,$id);
 $id=$this->persist($table,$id,$this->schedule->period($pair,$data,$id));
 break;
 default:abort(404);
 }
 $this->ctx->audit($old?'update':'create',$key,$id);
 return $id;
 }
}