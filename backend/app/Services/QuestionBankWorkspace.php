<?php
namespace App\Services;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class QuestionBankWorkspace
{
    public function __construct(public OnlineExamBase $base){}
    public function options():array
    {
        $creators=DB::table('staff')->whereIn('id',$this->base->questionQuery()->whereNotNull('q.staff_id')->select('q.staff_id'))->orderBy('name')->get(['id','name','surname','employee_id'])->map(fn($r)=>['ref'=>$this->base->ref('staff',$r->id),'name'=>trim($r->name.' '.$r->surname).' · '.$r->employee_id])->all();
        return ['classes'=>$this->base->classes(),'pairs'=>$this->base->pairs(),'subjects'=>$this->base->subjects(),'creators'=>$creators,'types'=>OnlineExamBase::TYPES,'levels'=>OnlineExamBase::LEVELS];
    }
    public function row(object $q,bool $correct=true):array
    {
        $out=['ref'=>$this->base->ref('question',$q->id),'class_ref'=>$this->base->ref('class',$q->class_id),'section_ref'=>$q->section_id?$this->base->ref('section',$q->section_id):null,'subject_ref'=>$q->subject_id?$this->base->ref('subject',$q->subject_id):null,'creator_ref'=>$q->staff_id?$this->base->ref('staff',$q->staff_id):null,'question'=>$this->base->plain($q->question),'question_type'=>$q->question_type,'level'=>$q->level,'word_limit'=>(int)($q->descriptive_word_limit??-1),'options'=>[]];
        foreach(OnlineExamBase::OPTIONS as $k)if(trim($this->base->plain($q->$k??null))!=='')$out['options'][$k]=$this->base->plain($q->$k);
        if($correct)$out['correct']=$q->question_type==='multichoice'?(json_decode((string)$q->correct,true)?:[]):($q->correct??'');
        return $out;
    }
    public function index(Request $r):array
    {
        $actions=$this->base->actions('question_bank');
        $f=$r->validate(['q'=>'nullable|string|max:150','class'=>'nullable|string|max:1024','section'=>'nullable|string|max:1024','subject'=>'nullable|string|max:1024','creator'=>'nullable|string|max:1024','type'=>'nullable|in:singlechoice,multichoice,true_false,descriptive','level'=>'nullable|in:low,medium,high','page'=>'nullable|integer|min:1|max:100000']);
        $q=$this->base->questionQuery();
        foreach(['class'=>['class','class_id'],'section'=>['section','section_id'],'subject'=>['subject','subject_id'],'creator'=>['staff','staff_id']] as $field=>[$kind,$col])
            if(!empty($f[$field]))$q->where('q.'.$col,$this->base->resolve($kind,$f[$field]));
        if(!empty($f['type']))$q->where('q.question_type',$f['type']);
        if(!empty($f['level']))$q->where('q.level',$f['level']);
        if(!empty($f['q']))$q->where('q.question','like','%'.$f['q'].'%');
        $total=$q->count();$last=max(1,(int)ceil($total/20));$page=min($f['page']??1,$last);
        $rows=$q->orderByDesc('q.id')->forPage($page,20)->get(['q.*'])->map(fn($x)=>$this->row($x))->all();
        return $this->base->session()+$this->options()+['rows'=>$rows,'actions'=>$actions,'total'=>$total,'page'=>$page,'last_page'=>$last];
    }
    private function validateRow(array $v):array
    {
        $rules=['class_ref'=>'required|string|max:1024','section_ref'=>'nullable|string|max:1024','subject_ref'=>'required|string|max:1024','question'=>'required|string|max:10000','question_type'=>'required|in:singlechoice,multichoice,true_false,descriptive','level'=>'required|in:low,medium,high','word_limit'=>'nullable|integer|min:-1|max:10000','options'=>'nullable|array','options.*'=>'nullable|string|max:2000','correct'=>'nullable'];
        $d=\Illuminate\Support\Facades\Validator::make($v,$rules)->validate();
        $class=$this->base->resolve('class',$d['class_ref']);$section=!empty($d['section_ref'])?$this->base->resolve('section',$d['section_ref']):null;$subject=$this->base->resolve('subject',$d['subject_ref']);
        abort_unless(DB::table('classes')->where('id',$class)->exists()&&DB::table('subjects')->where('id',$subject)->exists(),404);
        if($section||$this->base->restricted()){
            $pair=$this->base->register->context->pairs()->where('cs.class_id',$class)->when($section,fn($q)=>$q->where('cs.section_id',$section))->first();
            abort_unless($pair,403,'Select an authorized class and section.');
        }else $pair=null;
        $type=$d['question_type'];$opts=[];foreach(OnlineExamBase::OPTIONS as $k)$opts[$k]='';
        if(in_array($type,['singlechoice','multichoice'],true)){
            foreach($opts as $key=>$ignored)$opts[$key]=trim((string)($d['options'][$key]??''));
            $this->base->ensure($opts['opt_a']!==''&&$opts['opt_b']!=='','At least options A and B are required.');
            $answer=$type==='singlechoice'?[$d['correct']??null]:($d['correct']??[]);
            $this->base->ensure(is_array($answer)&&count($answer)>0&&count($answer)<=5,'Choose valid correct answers.');

            foreach($answer as $key)$this->base->ensure(is_string($key)&&isset($opts[$key])&&$opts[$key]!=='','Correct answers must refer to filled options.');
            $this->base->ensure(count(array_unique($answer))===count($answer),'Duplicate correct answer.');
            sort($answer);$correct=$type==='singlechoice'?$answer[0]:json_encode($answer);
        }elseif($type==='true_false'){$correct=$d['correct']??'';$this->base->ensure(in_array($correct,['true','false'],true),'Choose true or false.');}
        else{$correct='';}
        $this->base->ensure(trim($d['question'])!=='','Question is required.');
        return ['class_id'=>$class,'section_id'=>$section,'class_section_id'=>$section?($pair?->id):null,'subject_id'=>$subject,'question'=>$d['question'],'question_type'=>$type,'level'=>$d['level'],'descriptive_word_limit'=>$type==='descriptive'?($d['word_limit']??-1):-1,'correct'=>$correct]+$opts;
    }
    public function write(Request $r,bool $delete=false):array
    {
        $this->base->authorize('question_bank.view');
        $id=$r->query('ref')?$this->base->resolve('question',$r->query('ref')):null;
        if($delete||$r->isMethod('PATCH'))abort_unless($id,404);
        $action=$delete?'delete':($id?'edit':'add');$this->base->authorize('question_bank.'.$action);
        $r->validate(['confirmed'=>'accepted']);
        $d=$delete?[]:$this->validateRow($r->all());
        return DB::transaction(function()use($id,$action,$delete,$d,$r){
            $this->base->register->context->lock();
            if($id){
                $this->base->questionQuery()->where('q.id',$id)->lockForUpdate()->firstOrFail();
                $this->base->ensure(!DB::table('onlineexam_questions')->where('question_id',$id)->exists(),'Question is used by an exam. Preserve the original; create a new question instead.');
            }
            if($delete){DB::table('questions')->where('id',$id)->delete();$this->base->register->context->audit('delete','question bank',$id);return ['message'=>'Question deleted'];}
            if($id)DB::table('questions')->where('id',$id)->update($d);
            else $id=DB::table('questions')->insertGetId($d+['staff_id'=>$r->user()->staff_id]);
            $this->base->register->context->audit($action,'question bank',$id);
            return ['message'=>'Question saved','ref'=>$this->base->ref('question',$id)];
        });
    }
    public function bulkDelete(Request $r):array
    {
        $this->base->authorize('question_bank.view');$this->base->authorize('question_bank.delete');
        $v=$r->validate(['confirmed'=>'accepted','refs'=>'required|array|min:1|max:300','refs.*'=>'required|string|distinct|max:1024']);
        return DB::transaction(function()use($v){
            $this->base->register->context->lock();$ids=[];foreach($v['refs'] as $ref){$id=$this->base->resolve('question',$ref);$this->base->questionQuery()->where('q.id',$id)->firstOrFail();$this->base->ensure(!DB::table('onlineexam_questions')->where('question_id',$id)->exists(),'A selected question is used by an exam. No questions were deleted.');$ids[$id]=$id;}
            DB::table('questions')->whereIn('id',$ids)->delete();foreach($ids as $id)$this->base->register->context->audit('delete','question bank',$id);return ['message'=>count($ids).' questions deleted','count'=>count($ids)];
        });
    }
    public function import(Request $r):array
    {
        $this->base->authorize('question_bank.view');$this->base->authorize('question_bank.add');
        $v=$r->validate(['confirmed'=>'accepted','class_ref'=>'required|string|max:1024','section_ref'=>'nullable|string|max:1024','subject_ref'=>'required|string|max:1024','file'=>'required|file|max:2048']);
        $f=$r->file('file');$this->base->ensure(strtolower($f->getClientOriginalExtension())==='csv','Use a CSV file.');
        $stream=fopen($f->getRealPath(),'rb');abort_unless($stream,422);
        try{
            $header=fgetcsv($stream,20000,',','"','');$this->base->ensure(is_array($header)&&count($header)===9,'Use the original nine-column question CSV template.');
            $rows=[];$line=1;
            while(($row=fgetcsv($stream,20000,',','"',''))!==false){$line++;if(count($row)===1&&trim((string)$row[0])==='')continue;
                $this->base->ensure(count($row)===9&&count($rows)<300&&mb_check_encoding(implode('',$row),'UTF-8'),'Invalid CSV row '.$line.'.');
                [$type,$level,$question,$a,$b,$c,$d,$e,$answer]=$row;
                $rows[]=$this->validateRow(['class_ref'=>$v['class_ref'],'section_ref'=>$v['section_ref']??null,'subject_ref'=>$v['subject_ref'],'question_type'=>trim($type),'level'=>trim($level),'question'=>$question,'options'=>array_combine(OnlineExamBase::OPTIONS,[$a,$b,$c,$d,$e]),'correct'=>$type==='multichoice'?json_decode($answer,true):trim($answer)]);
            }
            $this->base->ensure(count($rows)>0,'No questions in CSV.');
        }finally{fclose($stream);}
        return DB::transaction(function()use($rows,$r){$this->base->register->context->lock();foreach($rows as $d){$id=DB::table('questions')->insertGetId($d+['staff_id'=>$r->user()->staff_id]);$this->base->register->context->audit('create','question bank',$id);}return ['message'=>count($rows).' questions imported','count'=>count($rows)];});
    }
}

