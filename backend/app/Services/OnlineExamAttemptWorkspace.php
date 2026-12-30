<?php
namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class OnlineExamAttemptWorkspace
{
    public function __construct(private OnlineExamBase $base,private OnlineExamWorkspace $exams,private QuestionBankWorkspace $bank){}
    private function portal(bool $write=false):array
    {
        $u=$this->base->register->context->policy->user();
        abort_unless(in_array($u['portal'],['student','parent'],true)&&$u['selected_student_id']&&$this->base->register->context->policy->has('online_examination.view'),403);
        abort_if($write&&$u['portal']!=='student',403);
        $this->base->requireReady();return $u;
    }
    private function portalAssignments(){
        $u=$this->portal();
        return DB::table('onlineexam_students as a')->join('student_session as s','s.id','=','a.student_session_id')
            ->join('onlineexam as e','e.id','=','a.onlineexam_id')
            ->where('s.student_id',$u['selected_student_id'])->where('s.session_id',$this->base->register->context->required())->where('e.session_id',$this->base->register->context->required())->where('s.is_leave',0);
    }
    private function registration(int $id):object{return $this->portalAssignments()->where('a.id',$id)->firstOrFail(['a.*']);}
    private function state(int $id):object{return DB::table('onlineexam_attempt_states')->where('id',$id)->firstOrFail();}
    private function states(int $registration){return DB::table('onlineexam_attempt_states')->where('registration_id',$registration);}
    private function visible(object $exam):bool{
        return (bool)$exam->is_quiz||(($this->base->localTime($exam->exam_to)?->lte($this->base->now())??false)&&($exam->publish_result||($this->base->localTime($exam->auto_publish_date)?->lte($this->base->now())??false)));
    }
    private function date(string $value):CarbonImmutable{return CarbonImmutable::parse($value,'UTC');}
    private function json(mixed $value):array{return json_decode((string)$value,true,512,JSON_THROW_ON_ERROR);}
    private function attemptRow(object $s,object $exam,bool $staff=false):array{
        $visible=$staff||($s->status!=='in_progress'&&$this->visible($exam));
        $show=$staff||($visible&&(bool)$exam->is_marks_display);
        return ['ref'=>$this->base->ref('attempt',$s->id),'status'=>$s->status,'started_at'=>$this->date($s->started_at)->toIso8601String(),'expires_at'=>$this->date($s->expires_at)->toIso8601String(),'submitted_at'=>$s->submitted_at?$this->date($s->submitted_at)->toIso8601String():null,'visible'=>$visible,'score'=>$show&&$s->score!==null?(float)$s->score:null,'total'=>$show?(float)$s->total:null,'passed'=>$visible&&$s->status==='graded'&&$s->total>0?100*$s->score/$s->total>=$exam->passing_percentage:null];
    }
    private function detail(object $s,object $exam,bool $staff=false):array
    {
        $row=$this->attemptRow($s,$exam,$staff);$snap=$this->json($s->snapshot);$answers=$this->json($s->answers);
        $questions=[];
        foreach($snap as $q){
            $a=$answers[(string)$q['link']]??[];$out=['ref'=>$this->base->ref('exam-question',$q['link']),'question'=>$q['question'],'question_type'=>$q['question_type'],'options'=>$q['options'],'word_limit'=>$q['word_limit'],'marks'=>$q['marks'],'neg_marks'=>$q['neg_marks'],'answer'=>$a['answer']??null,'attachment'=>$a['name']??null];
            if($staff||($row['visible']&&$s->status==='graded'&&$exam->is_marks_display))$out+=['correct'=>$q['correct'],'score'=>$a['score']??null,'remark'=>$a['remark']??''];
            $questions[]=$out;
        }
        return $row+['exam'=>$this->exams->publicExam($exam),'questions'=>$questions,'server_now'=>$this->base->now()->toIso8601String()];
    }
    private function expire(object $s,object $e):object{
        if($s->status==='in_progress'&&$this->date($s->expires_at)->lte($this->base->now()))return $this->finish($s,$e,$this->json($s->answers));return $s;
    }
    public function portalList():array
    {
        $u=$this->portal();$rows=[];
        foreach($this->portalAssignments()->where(fn($q)=>$q->where('e.is_active','1')->orWhereExists(fn($h)=>$h->selectRaw('1')->from('onlineexam_attempt_states as st')->whereColumn('st.registration_id','a.id')))->orderByDesc('e.exam_from')->get(['a.id','a.onlineexam_id','a.rank']) as $a){
            $e=$this->base->scopeExam($a->onlineexam_id);$exam=$this->exams->publicExam($e);
            $history=DB::transaction(function()use($a,$e){return $this->states($a->id)->orderByDesc('id')->lockForUpdate()->get()->map(fn($s)=>$this->expire($s,$e));});
            $count=DB::table('onlineexam_attempts')->where('onlineexam_student_id',$a->id)->count();
            $open=$history->firstWhere('status','in_progress');$can=$u['portal']==='student'&&($open||($exam['status']==='Ongoing'&&$count<(int)$e->attempt));
            $rows[]=$exam+['registration_ref'=>$this->base->ref('registration',$a->id),'used_attempts'=>$count,'can_take'=>(bool)$can,'rank'=>$this->visible($e)&&$e->is_rank_generated?$a->rank:null,'history'=>$history->filter(fn($s)=>$u['portal']==='student'||$s->status!=='in_progress')->map(fn($s)=>$this->attemptRow($s,$e))->values()->all()];
        }
        return ['rows'=>$rows,'portal'=>$u['portal'],'server_now'=>$this->base->now()->toIso8601String()];
    }
    public function start(Request $r):array
    {
        $this->portal(true);$r->validate(['confirmed'=>'accepted']);$a=$this->registration($this->base->resolve('registration',$r->query('registration')));
        return DB::transaction(function()use($a){
            $this->base->register->context->lock();$a=$this->registration($a->id);$e=$this->base->scopeExam($a->onlineexam_id);
            $old=$this->states($a->id)->where('status','in_progress')->lockForUpdate()->first();
            if($old){$old=$this->expire($old,$e);if($old->status==='in_progress')return $this->detail($old,$e);}
            $this->base->ensure($this->exams->publicExam($e)['status']==='Ongoing','Exam is not open.');
            $this->base->ensure(DB::table('onlineexam_attempts')->where('onlineexam_student_id',$a->id)->count()<(int)$e->attempt,'Attempt limit reached.');
            $questions=DB::table('onlineexam_questions as eq')->join('questions as q','q.id','=','eq.question_id')->where('eq.onlineexam_id',$e->id)->orderBy('eq.id')->get(['q.*','eq.id as link_id','eq.marks','eq.neg_marks']);
            $this->base->ensure($questions->isNotEmpty(),'No questions available.');
            $snapshot=$questions->map(function($q)use($e){$row=$this->bank->row($q);return ['link'=>$q->link_id,'question'=>$row['question'],'question_type'=>$row['question_type'],'options'=>$row['options'],'correct'=>$row['correct'],'word_limit'=>$row['word_limit']>0?$row['word_limit']:(int)$e->answer_word_count,'marks'=>(float)$q->marks,'neg_marks'=>$e->is_neg_marking?(float)$q->neg_marks:0];})->all();
            $previous=$this->states($a->id)->orderBy('id')->first();
            $legacyMirror=$previous?($this->json($previous->snapshot)[0]['legacy_mirror']??true):!DB::table('onlineexam_student_results')->where('onlineexam_student_id',$a->id)->exists();
            foreach($snapshot as &$item)$item['legacy_mirror']=$legacyMirror;
            unset($item);
            if($e->is_random_question)shuffle($snapshot);
            $now=$this->base->now();$seconds=3600*(int)substr($e->duration,0,2)+60*(int)substr($e->duration,3,2);$end=$now->addSeconds($seconds);$close=$this->base->localTime($e->exam_to);if($close<$end)$end=$close;
            $this->base->ensure($end>$now,'The examination has ended.');
            $legacy=DB::table('onlineexam_attempts')->insertGetId(['onlineexam_student_id'=>$a->id]);
            $id=DB::table('onlineexam_attempt_states')->insertGetId(['legacy_attempt_id'=>$legacy,'registration_id'=>$a->id,'started_at'=>$now->toDateTimeString(),'expires_at'=>$end->toDateTimeString(),'status'=>'in_progress','snapshot'=>json_encode($snapshot,JSON_THROW_ON_ERROR),'answers'=>'{}','total'=>array_sum(array_column($snapshot,'marks')),'created_at'=>$now,'updated_at'=>$now]);
            DB::table('onlineexam_students')->where('id',$a->id)->update(['is_attempted'=>1]);
            DB::table('onlineexam')->where('id',$e->id)->update(['is_rank_generated'=>0]);return $this->detail($this->state($id),$e);
        });
    }
    private function portalState(Request $r,bool $write=false):array{
        $u=$this->portal($write);$s=$this->state($this->base->resolve('attempt',$r->query('ref')));$a=$this->registration($s->registration_id);$e=$this->base->scopeExam($a->onlineexam_id);
        abort_if($u['portal']==='parent'&&$s->status==='in_progress',403);return [$s,$e];
    }
    public function portalAttempt(Request $r):array{
        [$s,$e]=$this->portalState($r);
        return DB::transaction(function()use($s,$e){$s=$this->states($s->registration_id)->where('id',$s->id)->lockForUpdate()->firstOrFail();return $this->detail($this->expire($s,$e),$e);});
    }
    private function normalized(array $q,mixed $value):mixed{
        if($value===null||$value==='')return null;
        $type=$q['question_type'];if($type==='descriptive'){
            $this->base->ensure(is_string($value)&&mb_strlen($value)<=50000,'Answer is too long.');
            $this->base->ensure($q['word_limit']<=0||count(preg_split('/\s+/u',trim($value),-1,PREG_SPLIT_NO_EMPTY))<=$q['word_limit'],'Answer exceeds the word limit.');return $value;
        }
        if($type==='true_false'){$this->base->ensure(in_array($value,['true','false'],true),'Choose true or false.');return $value;}
        $choices=$type==='multichoice'?$value:[$value];$this->base->ensure(is_array($choices)&&count($choices)<=5,'Choose valid options.');
        foreach($choices as $c)$this->base->ensure(is_string($c)&&array_key_exists($c,$q['options']),'Invalid answer option.');
        $choices=array_values(array_unique($choices));sort($choices);return $type==='multichoice'?$choices:($choices[0]??null);
    }
    public function save(Request $r,bool $submit=false):array
    {
        [$s,$e]=$this->portalState($r,true);$v=$r->validate(['answers'=>'nullable|array|max:500']+($submit?['confirmed'=>'accepted']:[]));
        return DB::transaction(function()use($s,$e,$v,$submit){
            $s=$this->states($s->registration_id)->where('id',$s->id)->lockForUpdate()->firstOrFail();$s=$this->expire($s,$e);if($s->status!=='in_progress')return $this->detail($s,$e);
            $snapshot=array_column($this->json($s->snapshot),null,'link');$answers=$this->json($s->answers);
            foreach($v['answers']??[] as $ref=>$value){$id=$this->base->resolve('exam-question',$ref);abort_unless(isset($snapshot[$id]),404);$answers[$id]['answer']=$this->normalized($snapshot[$id],$value);}
            if($submit)$s=$this->finish($s,$e,$answers);
            else{DB::table('onlineexam_attempt_states')->where('id',$s->id)->update(['answers'=>json_encode($answers,JSON_THROW_ON_ERROR),'updated_at'=>$this->base->now()]);$s=$this->state($s->id);}
            return $this->detail($s,$e);
        });
    }
    private function finish(object $s,object $e,array $answers):object{
        $pending=false;$score=0;
        foreach($this->json($s->snapshot) as $q){
            $id=$q['link'];$answer=$answers[$id]['answer']??null;
            if($q['question_type']==='descriptive'){if(trim((string)$answer)!==''||isset($answers[$id]['path'])){$pending=true;$marks=null;}else $marks=0;}
            elseif($answer===null||$answer===[])$marks=0;
            else{$correct=$q['correct'];if(is_array($correct))sort($correct);$marks=$correct===$answer?$q['marks']:-$q['neg_marks'];}
            $answers[$id]['score']=$marks;$score+=$marks??0;
        }
        $now=$this->base->now();DB::table('onlineexam_attempt_states')->where('id',$s->id)->update(['answers'=>json_encode($answers,JSON_THROW_ON_ERROR),'score'=>$pending?null:max(0,$score),'status'=>$pending?'submitted':'graded','submitted_at'=>$now->min($this->date($s->expires_at))->toDateTimeString(),'updated_at'=>$now]);
        DB::table('onlineexam_students')->where('id',$s->registration_id)->update(['is_attempted'=>1,'quiz_attempted'=>$e->is_quiz?1:0]);$s=$this->state($s->id);$this->mirror($s);return $s;
    }
    private function mirror(object $s):void{
        $legacy=DB::table('onlineexam_attempts')->where('onlineexam_student_id',$s->registration_id)->count();
        $modern=$this->states($s->registration_id)->count();
        if($legacy!==$modern||$this->states($s->registration_id)->where('id','>',$s->id)->exists()||($this->json($s->snapshot)[0]['legacy_mirror']??true)===false)return;
        $answers=$this->json($s->answers);
        foreach($this->json($s->snapshot) as $q){$a=$answers[$q['link']]??[];$value=$a['answer']??null;
            DB::table('onlineexam_student_results')->updateOrInsert(['onlineexam_student_id'=>$s->registration_id,'onlineexam_question_id'=>$q['link']],['select_option'=>is_array($value)?json_encode($value):$value,'marks'=>$a['score']??0,'remark'=>$a['remark']??null,'attachment_name'=>$a['name']??null,'attachment_upload_name'=>$a['path']??null]);}
    }
    public function upload(Request $r):array{
        [$s,$e]=$this->portalState($r,true);$v=$r->validate(['file'=>'required|file|mimes:pdf,doc,docx,txt,jpg,jpeg,png|max:10240']);$id=$this->base->resolve('exam-question',$r->query('question'));
        return DB::transaction(function()use($s,$e,$r,$id){
            $s=$this->states($s->registration_id)->where('id',$s->id)->lockForUpdate()->firstOrFail();
            $this->base->ensure($s->status==='in_progress'&&$this->date($s->expires_at)>$this->base->now(),'The attempt has ended.');
            $q=array_column($this->json($s->snapshot),null,'link')[$id]??null;abort_unless($q&&$q['question_type']==='descriptive',404);
            $answers=$this->json($s->answers);$old=$answers[$id]['path']??null;$file=$r->file('file');$path=$file->store('online-exam-answers','local');abort_unless($path,500);
            $answers[$id]['path']=$path;$answers[$id]['name']=basename($file->getClientOriginalName());
            DB::table('onlineexam_attempt_states')->where('id',$s->id)->update(['answers'=>json_encode($answers,JSON_THROW_ON_ERROR),'updated_at'=>$this->base->now()]);
            if($old)DB::afterCommit(fn()=>Storage::disk('local')->delete($old));
            return $this->detail($this->state($s->id),$e);
        });
    }
    private function staff(Request $r,bool $edit=false):object{
        $this->base->authorize('online_examination.view');abort_unless($this->base->allow($edit?'add_questions_in_exam.edit':'add_questions_in_exam.view')||$this->base->allow('online_examination.edit'),403);$this->base->requireReady();return $this->base->examRef($r->query('exam'));
    }
    private function staffState(Request $r,bool $edit=false):array{
        $e=$this->staff($r,$edit);$s=$this->state($this->base->resolve('attempt',$r->query('ref')));$this->base->studentAssignments($e->id)->where('a.id',$s->registration_id)->firstOrFail();return [$s,$e];
    }
    public function staffResults(Request $r):array{
        $e=$this->staff($r);$f=$r->validate(['q'=>'nullable|string|max:150','pair'=>'nullable|string|max:1024']);
        $q=$this->base->studentAssignments($e->id)->join('student_session as en','en.id','=','a.student_session_id')->join('students as s','s.id','=','en.student_id')->join('classes as c','c.id','=','en.class_id')->join('sections as sec','sec.id','=','en.section_id');
        if(!empty($f['pair'])){$p=$this->base->register->context->pair($this->base->resolve('pair',$f['pair']));$q->where('en.class_id',$p->class_id)->where('en.section_id',$p->section_id);}
        if(!empty($f['q']))$q->where(fn($x)=>$x->where('s.firstname','like','%'.$f['q'].'%')->orWhere('s.lastname','like','%'.$f['q'].'%')->orWhere('s.admission_no','like','%'.$f['q'].'%'));
        $rows=[];foreach($q->orderBy('s.admission_no')->get(['a.id','a.rank','s.firstname','s.lastname','s.admission_no','c.class','sec.section']) as $a){
            $history=DB::transaction(fn()=>$this->states($a->id)->orderByDesc('id')->lockForUpdate()->get()->map(fn($s)=>$this->expire($s,$e)));
            $rows[]=['name'=>trim($a->firstname.' '.$a->lastname),'admission_no'=>$a->admission_no,'class'=>$a->class,'section'=>$a->section,'rank'=>$e->is_rank_generated?$a->rank:null,'used_attempts'=>DB::table('onlineexam_attempts')->where('onlineexam_student_id',$a->id)->count(),'history'=>$history->map(fn($s)=>$this->attemptRow($s,$e,true))->all()];
        }
        return ['exam'=>$this->exams->publicExam($e),'rows'=>$rows,'pairs'=>$this->base->pairs(),'can_grade'=>$this->base->allow('online_examination.edit')||$this->base->allow('add_questions_in_exam.edit'),'can_rank'=>!$this->base->restricted()&&$this->base->allow('online_examination.edit')];
    }
    public function review(Request $r):array{
        [$s,$e]=$this->staffState($r);abort_if($s->status==='in_progress',409,'Student is still taking the exam.');return $this->detail($s,$e,true);
    }
    public function grade(Request $r):array{
        [$s,$e]=$this->staffState($r,true);$v=$r->validate(['confirmed'=>'accepted','marks'=>'required|numeric|min:0','remark'=>'nullable|string|max:5000']);$id=$this->base->resolve('exam-question',$r->query('question'));
        return DB::transaction(function()use($s,$e,$v,$id){
            $s=$this->states($s->registration_id)->where('id',$s->id)->lockForUpdate()->firstOrFail();abort_if($s->status==='in_progress',409);
            $snapshot=array_column($this->json($s->snapshot),null,'link');$q=$snapshot[$id]??null;abort_unless($q&&$q['question_type']==='descriptive',404);
            $this->base->ensure($v['marks']<=$q['marks'],'Marks exceed maximum.');$answers=$this->json($s->answers);$answers[$id]['score']=(float)$v['marks'];$answers[$id]['remark']=$v['remark']??'';
            $pending=false;$score=0;foreach($snapshot as $link=>$question){$mark=$answers[$link]['score']??null;if($mark===null)$pending=true;else $score+=$mark;}
            DB::table('onlineexam_attempt_states')->where('id',$s->id)->update(['answers'=>json_encode($answers,JSON_THROW_ON_ERROR),'score'=>$pending?null:max(0,$score),'status'=>$pending?'submitted':'graded','updated_at'=>$this->base->now()]);
            DB::table('onlineexam')->where('id',$e->id)->update(['is_rank_generated'=>0]);$s=$this->state($s->id);$this->mirror($s);return $this->detail($s,$e,true);
        });
    }
    public function rank(Request $r):array{
        $e=$this->staff($r,true);$this->base->authorize('online_examination.edit');abort_if($this->base->restricted(),403);$r->validate(['confirmed'=>'accepted']);$this->base->ensure($this->base->localTime($e->exam_to)?->lte($this->base->now())??false,'Ranking is available after the exam closes.');
        return DB::transaction(function()use($e){
            $this->base->register->context->lock();$a=$this->base->studentAssignments($e->id)->get();$scores=[];
            foreach($a as $row){$states=$this->states($row->id)->lockForUpdate()->get()->map(fn($s)=>$this->expire($s,$e));$this->base->ensure(!$states->contains(fn($s)=>$s->status!=='graded'),'Finish all evaluations first.');
                $legacy=DB::table('onlineexam_attempts')->where('onlineexam_student_id',$row->id)->count();$this->base->ensure($legacy===$states->count(),'Imported attempt history requires separate review.');
                if($states->count())$scores[$row->id]=$states->max('score');}
            arsort($scores,SORT_NUMERIC);$i=0;$rank=0;$previous=null;foreach($scores as $id=>$score){$i++;if($previous===null||(float)$previous!==(float)$score)$rank=$i;$previous=$score;DB::table('onlineexam_students')->where('id',$id)->update(['rank'=>$rank]);}
            DB::table('onlineexam')->where('id',$e->id)->update(['is_rank_generated'=>1]);return ['message'=>'Rank generated','count'=>count($scores)];
        });
    }
    public function attachment(Request $r,bool $staff=false){
        [$s,$e]=$staff?$this->staffState($r):$this->portalState($r);$id=$this->base->resolve('exam-question',$r->query('question'));$a=$this->json($s->answers)[$id]??null;abort_unless($a&&isset($a['path'])&&str_starts_with($a['path'],'online-exam-answers/')&&Storage::disk('local')->exists($a['path']),404);return Storage::disk('local')->download($a['path'],$a['name']??'answer');
    }
}



