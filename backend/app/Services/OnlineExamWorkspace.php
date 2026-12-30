<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OnlineExamWorkspace
{
    public function __construct(public OnlineExamBase $base,private QuestionBankWorkspace $bank){}
    private function examQuery(){return DB::table('onlineexam')->where('session_id',$this->base->register->context->required());}
    private function examStatus(object $e, string $zone, CarbonImmutable $now): string
    {
        if (!$e->is_active) return 'Draft';
        $from=$e->exam_from?CarbonImmutable::parse($e->exam_from,$zone)->utc():null;
        $to=$e->exam_to?CarbonImmutable::parse($e->exam_to,$zone)->utc():null;
        return !$to||$to<=$now?'Closed':($from&&$from>$now?'Upcoming':'Ongoing');
    }

    public function publicExam(object $e, ?string $status=null):array
    {
        $status ??= $this->examStatus($e,$this->base->zone(),$this->base->now());
        return ['ref'=>$this->base->ref('exam',$e->id),'exam'=>$e->exam,'description'=>$this->base->plain($e->description),'attempt'=>(int)$e->attempt,'exam_from'=>$e->exam_from?substr(str_replace(' ','T',$e->exam_from),0,16):null,'exam_to'=>$e->exam_to?substr(str_replace(' ','T',$e->exam_to),0,16):null,'duration'=>substr((string)$e->duration,0,5),'passing_percentage'=>(float)$e->passing_percentage,'answer_word_count'=>(int)$e->answer_word_count,'is_quiz'=>(bool)$e->is_quiz,'is_active'=>(bool)$e->is_active,'publish_result'=>(bool)$e->publish_result,'is_marks_display'=>(bool)$e->is_marks_display,'is_neg_marking'=>(bool)$e->is_neg_marking,'is_random_question'=>(bool)$e->is_random_question,'auto_publish_date'=>$e->auto_publish_date?substr(str_replace(' ','T',$e->auto_publish_date),0,16):null,'status'=>$status];
    }
    public function index(Request $r):array
    {
        $actions=$this->base->actions('online_examination');if($this->base->restricted())$actions=[];
        $f=$r->validate(['q'=>'nullable|string|max:150','status'=>'nullable|in:Draft,Upcoming,Ongoing,Closed','page'=>'nullable|integer|min:1|max:100000']);
        $q=$this->examQuery()->when(!empty($f['q']),fn($q)=>$q->where('exam','like','%'.$f['q'].'%'));
        // Page in SQL by default; for status filters preserve the school-time
        // calculation while reading only scheduling fields for non-visible exams.
        $zone=$this->base->zone();$now=$this->base->now();
        $ordered=(clone $q)->orderByDesc('exam_from')->orderByDesc('id');
        if (!empty($f['status'])) {
            $matching=[];
            foreach ($ordered->get(['id','is_active','exam_from','exam_to']) as $exam) {
                if ($this->examStatus($exam,$zone,$now)===$f['status']) $matching[]=$exam->id;
            }
            $total=count($matching);$last=max(1,(int)ceil($total/20));$page=min($f['page']??1,$last);
            $exams=(clone $q)->whereIn('id',array_slice($matching,($page-1)*20,20))
                ->orderByDesc('exam_from')->orderByDesc('id')->get();
        } else {
            $total=$q->count();$last=max(1,(int)ceil($total/20));$page=min($f['page']??1,$last);
            $exams=$ordered->forPage($page,20)->get();
        }
        $visible=$exams->map(fn($e)=>['id'=>$e->id,'row'=>$this->publicExam($e,$this->examStatus($e,$zone,$now))])->all();
        $ids=array_column($visible,'id');
        $questionCounts=DB::table('onlineexam_questions')->whereIn('onlineexam_id',$ids)
            ->selectRaw('onlineexam_id, count(*) as question_count, coalesce(sum(marks),0) as total_marks')
            ->groupBy('onlineexam_id')->get()->keyBy('onlineexam_id');
        $studentCounts=DB::table('onlineexam_students as a')->whereIn('a.onlineexam_id',$ids)
            ->whereIn('a.student_session_id',$this->base->register->sessionRecords()->select('e.id'))
            ->selectRaw('a.onlineexam_id, count(*) as student_count, sum(case when a.is_attempted = 1 then 1 else 0 end) as attempted_count')
            ->groupBy('a.onlineexam_id')->get()->keyBy('onlineexam_id');
        $rows=array_map(function($item)use($questionCounts,$studentCounts){
            $id=$item['id'];$questions=$questionCounts->get($id);$students=$studentCounts->get($id);
            return $item['row']+['questions'=>(int)($questions->question_count??0),'students'=>(int)($students->student_count??0),'attempted'=>(int)($students->attempted_count??0),'total_marks'=>$questions->total_marks??0];
        },$visible);
        return $this->base->session()+['rows'=>$rows,'total'=>$total,'page'=>$page,'last_page'=>$last,'actions'=>$actions,'can_questions'=>$this->base->allow('add_questions_in_exam.view'),'can_assign'=>$this->base->allow('online_assign_view_student.view'),'can_evaluate'=>$this->base->allow('add_questions_in_exam.view')||$this->base->allow('online_examination.edit'),'attempt_storage_ready'=>$this->base->ready()];
    }
    private function hasAttempts(int $exam):bool
    {
        $ids=DB::table('onlineexam_students')->where('onlineexam_id',$exam)->select('id');
        return DB::table('onlineexam_attempts')->whereIn('onlineexam_student_id',$ids)->exists()||DB::table('onlineexam_student_results')->whereIn('onlineexam_student_id',$ids)->exists();
    }
    public function saveExam(Request $r,bool $delete=false):array
    {
        $this->base->authorize('online_examination.view');abort_if($this->base->restricted(),403);
        $id=$r->query('ref')?$this->base->resolve('exam',$r->query('ref')):null;
        if($delete||$r->isMethod('PATCH'))abort_unless($id,404);
        $this->base->authorize('online_examination.'.($delete?'delete':($id?'edit':'add')));
        $rules=['confirmed'=>'accepted','session_ref'=>'required|string|max:1024'];
        if(!$delete)$rules+=['exam'=>'required|string|max:200','description'=>'required|string|max:10000','attempt'=>'required|integer|between:1,20','exam_from'=>'required|date_format:Y-m-d\TH:i','exam_to'=>'required|date_format:Y-m-d\TH:i|after:exam_from','duration'=>'required|date_format:H:i','passing_percentage'=>'required|numeric|between:0,100','answer_word_count'=>'required|integer|between:-1,10000','is_quiz'=>'required|boolean','is_active'=>'required|boolean','publish_result'=>'required|boolean','is_marks_display'=>'required|boolean','is_neg_marking'=>'required|boolean','is_random_question'=>'required|boolean','auto_publish_date'=>'nullable|date_format:Y-m-d\TH:i|after_or_equal:exam_to'];
        $v=$r->validate($rules);
        return DB::transaction(function()use($v,$id,$delete,$r){
            $this->base->register->context->lock();$session=$this->base->checkSession($v['session_ref']);
            $old=$id?$this->examQuery()->where('id',$id)->lockForUpdate()->firstOrFail():null;
            if($delete){$this->base->ensure(!$this->hasAttempts($id)&&!DB::table('onlineexam_students')->where('onlineexam_id',$id)->exists()&&!DB::table('onlineexam_questions')->where('onlineexam_id',$id)->exists(),'Remove unused question/student assignments before deleting; preserve attempted exams.');DB::table('onlineexam')->where('id',$id)->delete();$this->base->register->context->audit('delete','online exam',$id);return ['message'=>'Exam deleted'];}
            $seconds=3600*(int)substr($v['duration'],0,2)+60*(int)substr($v['duration'],3,2);
            $from=$this->base->localTime($v['exam_from']);$to=$this->base->localTime($v['exam_to']);
            $this->base->ensure($seconds>=60&&$seconds<=$from->diffInSeconds($to),'Duration must fit the exam availability window.');
            $d=array_intersect_key($v,array_flip(['exam','description','attempt','passing_percentage','answer_word_count','is_quiz','is_active','publish_result','is_marks_display','is_neg_marking','is_random_question']));
            $d['exam_from']=str_replace('T',' ',$v['exam_from']).':00';$d['exam_to']=str_replace('T',' ',$v['exam_to']).':00';$d['duration']=$v['duration'].':00';
            $d['time_from']=substr($d['exam_from'],11,8);$d['time_to']=substr($d['exam_to'],11,8);$d['auto_publish_date']=empty($v['auto_publish_date'])?null:str_replace('T',' ',$v['auto_publish_date']).':00';
            if($d['is_quiz']){$d['publish_result']=0;$d['auto_publish_date']=null;}
            if($old&&$this->hasAttempts($id)){
                foreach(['exam_from','exam_to','duration','passing_percentage','answer_word_count','is_quiz','is_neg_marking','is_random_question'] as $key)$this->base->ensure((string)$old->$key===(string)$d[$key]||((is_numeric($old->$key)&&is_numeric($d[$key]))&&(float)$old->$key===(float)$d[$key]),'Attempted exams cannot change examination rules or time window.');
                $this->base->ensure((int)$d['attempt']>=(int)$old->attempt,'Attempt limit cannot be reduced after a student starts.');
            }
            if($d['is_active'])$this->base->ensure($id&&DB::table('onlineexam_questions')->where('onlineexam_id',$id)->exists(),'Add questions before publishing an online exam.');
            if($old)DB::table('onlineexam')->where('id',$id)->update($d);
            else $id=DB::table('onlineexam')->insertGetId($d+['session_id'=>$session,'publish_exam_notification'=>0,'publish_result_notification'=>0,'is_rank_generated'=>0]);
            $this->base->register->context->audit($old?'update':'create','online exam',$id);
            return ['ref'=>$this->base->ref('exam',$id),'message'=>'Exam saved'];
        });
    }
    private function examQuestionRows(int $exam):array
    {
        return DB::table('onlineexam_questions as eq')->join('questions as q','q.id','=','eq.question_id')->where('eq.onlineexam_id',$exam)->orderBy('eq.id')->get(['q.*','eq.id as link_id','eq.marks','eq.neg_marks'])->map(fn($r)=>$this->bank->row($r)+['link_ref'=>$this->base->ref('exam-question',$r->link_id),'marks'=>(string)$r->marks,'neg_marks'=>(string)$r->neg_marks])->all();
    }
    public function questions(Request $r):array
    {
        $this->base->authorize('online_examination.view');$this->base->authorize('add_questions_in_exam.view');
        $e=$this->base->examRef($r->query('exam'));
        $f=$r->validate(['q'=>'nullable|string|max:150','class'=>'nullable|string|max:1024','section'=>'nullable|string|max:1024','subject'=>'nullable|string|max:1024','type'=>'nullable|in:singlechoice,multichoice,true_false,descriptive','level'=>'nullable|in:low,medium,high','page'=>'nullable|integer|min:1|max:100000']);
        $q=$this->base->questionQuery();
        foreach(['class'=>['class','class_id'],'section'=>['section','section_id'],'subject'=>['subject','subject_id']] as $field=>[$kind,$col])if(!empty($f[$field]))$q->where('q.'.$col,$this->base->resolve($kind,$f[$field]));
        if(!empty($f['type']))$q->where('q.question_type',$f['type']);if(!empty($f['level']))$q->where('q.level',$f['level']);if(!empty($f['q']))$q->where('q.question','like','%'.$f['q'].'%');
        $q->whereNotIn('q.id',DB::table('onlineexam_questions')->where('onlineexam_id',$e->id)->whereNotNull('question_id')->select('question_id'));
        $total=$q->count();$last=max(1,(int)ceil($total/20));$page=min($last,$f['page']??1);
        return $this->base->session()+$this->bank->options()+['exam'=>$this->publicExam($e),'attached'=>$this->examQuestionRows($e->id),'available'=>$q->orderByDesc('q.id')->forPage($page,20)->get(['q.*'])->map(fn($r)=>$this->bank->row($r))->all(),'total'=>$total,'page'=>$page,'last_page'=>$last,'can_edit'=>!$this->base->restricted()&&$this->base->allow('add_questions_in_exam.edit')&&!$this->hasAttempts($e->id)];
    }
    public function saveQuestion(Request $r,bool $delete=false):array
    {
        $this->base->authorize('online_examination.view');$this->base->authorize('add_questions_in_exam.view');$this->base->authorize('add_questions_in_exam.edit');abort_if($this->base->restricted(),403);
        $e=$this->base->examRef($r->query('exam'));$link=$r->query('ref')?$this->base->resolve('exam-question',$r->query('ref')):null;
        $v=$r->validate(['confirmed'=>'accepted','session_ref'=>'required|string|max:1024']+($delete?[]:['question_ref'=>$link?'nullable|string|max:1024':'required|string|max:1024','marks'=>'required|numeric|decimal:0,2|gt:0|max:9999','neg_marks'=>'required|numeric|decimal:0,2|min:0|lte:marks']));
        return DB::transaction(function()use($e,$link,$v,$delete){
            $this->base->register->context->lock();$this->base->checkSession($v['session_ref']);
            $this->base->ensure(!$this->hasAttempts($e->id),'Students have started this exam. Preserve original questions.');
            $old=$link?DB::table('onlineexam_questions')->where('onlineexam_id',$e->id)->where('id',$link)->lockForUpdate()->firstOrFail():null;
            if($delete){abort_unless($old,404);$this->base->ensure(!$e->is_active||DB::table('onlineexam_questions')->where('onlineexam_id',$e->id)->count()>1,'Deactivate the exam before removing its final question.');DB::table('onlineexam_questions')->where('id',$link)->delete();}
            else{
                $question=$old?$old->question_id:$this->base->resolve('question',$v['question_ref']);$this->base->questionQuery()->where('q.id',$question)->firstOrFail();
                $this->base->ensure(!DB::table('onlineexam_questions')->where('onlineexam_id',$e->id)->where('question_id',$question)->when($link,fn($q)=>$q->where('id','!=',$link))->exists(),'Question already assigned.');
                $data=['marks'=>$v['marks'],'neg_marks'=>$v['neg_marks']];
                if($old)DB::table('onlineexam_questions')->where('id',$link)->update($data);
                else $link=DB::table('onlineexam_questions')->insertGetId($data+['question_id'=>$question,'onlineexam_id'=>$e->id,'session_id'=>$e->session_id,'is_active'=>'1']);
            }
            $this->base->register->context->audit($delete?'delete':($old?'update':'create'),'online exam question',$link);
            return ['message'=>$delete?'Question removed':'Question saved'];
        });
    }
    public function assignments(Request $r):array
    {
        $this->base->authorize('online_examination.view');$this->base->authorize('online_assign_view_student.view');
        $e=$this->base->examRef($r->query('exam'));$f=$r->validate(['pair'=>'nullable|string|max:1024','q'=>'nullable|string|max:150','page'=>'nullable|integer|min:1|max:100000']);
        $q=$this->base->register->enrolled();
        if(!empty($f['pair'])){$p=$this->base->register->context->pair($this->base->resolve('pair',$f['pair']));$q->where('e.class_id',$p->class_id)->where('e.section_id',$p->section_id);}
        if(!empty($f['q']))$q->where(fn($x)=>$x->where('s.firstname','like','%'.$f['q'].'%')->orWhere('s.lastname','like','%'.$f['q'].'%')->orWhere('s.admission_no','like','%'.$f['q'].'%'));
        $total=$q->count();$last=max(1,(int)ceil($total/50));$page=min($f['page']??1,$last);
        $assigned=$this->base->studentAssignments($e->id)->get()->keyBy('student_session_id');
        $rows=$q->orderBy('s.admission_no')->forPage($page,50)->get(['e.id','s.admission_no','s.firstname','s.middlename','s.lastname','p.class','p.section'])->map(function($s)use($assigned){$a=$assigned->get($s->id);return ['ref'=>$this->base->ref('enrollment',$s->id),'name'=>trim(implode(' ',array_filter([$s->firstname,$s->middlename,$s->lastname]))),'admission_no'=>$s->admission_no,'class'=>$s->class,'section'=>$s->section,'assigned'=>(bool)$a,'attempted'=>$a?(int)DB::table('onlineexam_attempts')->where('onlineexam_student_id',$a->id)->count():0];})->all();
        return $this->base->session()+['exam'=>$this->publicExam($e),'rows'=>$rows,'pairs'=>$this->base->pairs(),'total'=>$total,'page'=>$page,'last_page'=>$last,'can_edit'=>$this->base->allow('online_assign_view_student.edit')];
    }
    public function assign(Request $r):array
    {
        $this->base->authorize('online_examination.view');$this->base->authorize('online_assign_view_student.view');$this->base->authorize('online_assign_view_student.edit');
        $e=$this->base->examRef($r->query('exam'));$v=$r->validate(['confirmed'=>'accepted','session_ref'=>'required|string|max:1024','students'=>'required|array|min:1|max:500','students.*'=>'required|string|distinct|max:1024','assign'=>'required|boolean']);
        return DB::transaction(function()use($e,$v){
            $this->base->register->context->lock();$this->base->checkSession($v['session_ref']);$count=0;
            foreach($v['students'] as $ref){
                $id=$this->base->resolve('enrollment',$ref);$this->base->register->enrolled()->where('e.id',$id)->firstOrFail(['e.id']);
                $old=$this->base->studentAssignments($e->id)->where('a.student_session_id',$id)->first();
                if($v['assign']&&!$old){$a=DB::table('onlineexam_students')->insertGetId(['student_session_id'=>$id,'onlineexam_id'=>$e->id,'is_attempted'=>0,'quiz_attempted'=>0,'rank'=>0]);$this->base->register->context->audit('create','online exam candidate',$a);$count++;}
                elseif(!$v['assign']&&$old){$this->base->ensure(!DB::table('onlineexam_attempts')->where('onlineexam_student_id',$old->id)->exists()&&!DB::table('onlineexam_student_results')->where('onlineexam_student_id',$old->id)->exists(),'Students with attempts cannot be removed.');DB::table('onlineexam_students')->where('id',$old->id)->delete();$this->base->register->context->audit('delete','online exam candidate',$old->id);$count++;}
            }
            return ['message'=>$count.' student assignments updated','count'=>$count];
        });
    }
}

