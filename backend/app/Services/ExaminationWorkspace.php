<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Contracts\Encryption\DecryptException;

class ExaminationWorkspace
{
    public const FOREIGN = [
        'exam_group_id'=>['group_ref','groups'],
        'exam_group_class_batch_exams_id'=>['exam_ref','exams'],
        'exam_group_class_batch_exam_id'=>['exam_ref','exams'],
        'subject_id'=>['subject_ref','subjects'],
        'student_session_id'=>['student_ref','students'],
        'exam_group_class_batch_exam_student_id'=>['candidate_ref','candidates'],
        'exam_group_class_batch_exam_subject_id'=>['paper_ref','papers'],
    ];
    private array $refs=[];
    public function __construct(public ExaminationService $service) {}

    public function available(): array
    {
        $perm=['groups'=>'exam_group.view','exams'=>'exam.view','papers'=>'exam_schedule.view','candidates'=>'exam_assign_view_student.view','marks'=>'exam_marks.view','connections'=>'link_exam.view'];
        return array_keys(array_filter($perm,fn($g)=>$this->service->allow($g)));
    }

    public function markEntrySheet(Request $r): array
    {
        if(!$r->query('paper'))return ['rows'=>[],'max_marks'=>null];
        $this->authorize('exam_marks.view');
        $p=$this->service->query('papers')->where('id',$this->resolve('papers',$r->query('paper')))->firstOrFail();
        $students=$this->service->students();
        $admissions=$this->service->register->enrolled()->pluck('s.admission_no','e.id');
        $marks=$this->service->query('marks')->where('exam_group_class_batch_exam_subject_id',$p->id)->get()->keyBy('exam_group_class_batch_exam_student_id');
        $rows=$this->service->query('candidates')->where('exam_group_class_batch_exam_id',$p->exam_group_class_batch_exams_id)->orderBy('roll_no')->limit(301)->get();
        abort_if($rows->count()>300,422,'Select a smaller examination group for this mark entry sheet.');
        return ['max_marks'=>(float)$p->max_marks,'rows'=>$rows->map(function($c)use($students,$marks,$admissions){$m=$marks->get($c->id);return ['candidate_ref'=>$this->ref('candidates',$c->id),'name'=>$students[$c->student_session_id]??'Student','admission_no'=>$admissions[$c->student_session_id]??null,'roll'=>$c->roll_no,'get_marks'=>$m?->get_marks,'attendence'=>$m?->attendence??'present','note'=>$m?->note];})->all()];
    }

    public function export(Request $r,string $key,string $format,ReportExport $export)
    {
        if($key==='results'){
            $data=$this->results($r,'results',true);
            $columns=['Exam','Student','Admission no','Class','Section','Roll','Marks','Percentage','Grade','GPA','Division','Linked %','Rank','Result'];
            $rows=array_map(fn($r)=>array_intersect_key($r,array_flip($columns)),$data['rows']);
        }else{
            $data=$this->recordIndex($r,$key,true);
            $rows=[];foreach($data['rows'] as $row){
                $line=[];foreach($data['fields'] as $k=>$field){$v=$row[$k]??null;$line[$field[0]]=isset($field[2])?($data['choices'][$field[2]][$v]??null):$v;}
                $rows[]=$line;
            }
        }
        $school=DB::table('sch_settings')->orderBy('id')->first(['name','currency']);
        abort_unless($rows,422,'No matching examination records.');
        return $export->download('exam-'.$key,$format,['rows'=>$rows,'school'=>$school],[]);
    }

    public function importMarks(Request $r): array
    {
        abort_unless(in_array('edit',$this->actions('marks'),true),403);
        $sheet=$this->markEntrySheet($r);
        abort_unless($sheet['max_marks']!==null,422,'Choose a subject paper.');
        $r->validate(['file'=>'required|file|max:1024']);
        $file=$r->file('file');
        $this->service->ensure(strtolower($file->getClientOriginalExtension())==='csv','Choose a CSV file.');
        $byAdmission=[];foreach($sheet['rows'] as $i=>$row){
            $no=trim((string)$row['admission_no']);if($no==='')continue;
            if(isset($byAdmission[$no]))$byAdmission[$no]=-1;else $byAdmission[$no]=$i;
        }
        $stream=fopen($file->getRealPath(),'rb');abort_unless($stream,422,'Unable to read CSV.');
        try{
            $header=fgetcsv($stream,10000,',','"','');
            $header=array_map(fn($v)=>strtolower(trim((string)$v,"\xEF\xBB\xBF \t\r\n")), $header?:[]);
            $this->service->ensure($header===['adm_no','status','marks','note'],'Use the original adm_no,status,marks,note CSV columns.');
            $seen=[];$count=0;$line=1;
            while(($row=fgetcsv($stream,10000,',','"',''))!==false){
                $line++;if(count($row)===1&&trim((string)$row[0])==='')continue;
                $this->service->ensure(count($row)===4&&$count<300,'Invalid or oversized CSV at row '.$line.'.');
                [$no,$status,$mark,$note]=array_map(fn($v)=>trim((string)$v),$row);
                $this->service->ensure(isset($byAdmission[$no])&&$byAdmission[$no]>=0&&!isset($seen[$no]),'Unknown, ambiguous or duplicate admission number at row '.$line.'.');
                $attendance=match(strtolower($status)){'1','present'=>'present','0','absent'=>'absent',default=>null};
                $this->service->ensure($attendance!==null&&preg_match('/^\d+(\.\d{1,2})?$/D',$mark)&&is_numeric($mark)&&(float)$mark<=$sheet['max_marks']&&($attendance==='present'||(float)$mark===0.0)&&mb_check_encoding($note,'UTF-8')&&mb_strlen($note)<=250,'Invalid attendance, marks or note at row '.$line.'.');
                $i=$byAdmission[$no];$sheet['rows'][$i]['get_marks']=$mark;$sheet['rows'][$i]['attendence']=$attendance;$sheet['rows'][$i]['note']=$note;
                $seen[$no]=true;$count++;
            }
            $this->service->ensure($count>0,'CSV contains no marks.');
        }finally{fclose($stream);}
        return $sheet+['imported'=>$count,'message'=>'CSV preview ready. Review before saving.'];
    }

    private function linkedPercentage(int $exam,int $enrollment,$connections,$papers,$marks,$allCandidates): ?float
    {
        $links=$connections->first(fn($list)=>$list->contains(fn($l)=>(int)$l->exam_group_class_batch_exams_id===$exam));
        if(!$links||$links->count()<2||abs($links->sum('exam_weightage')-100)>0.001)return null;
        $weighted=0.0;
        foreach($links as $link){
            $peer=$allCandidates->get($link->exam_group_class_batch_exams_id.':'.$enrollment);
            $subjects=$papers->get($link->exam_group_class_batch_exams_id);
            if(!$peer||!$subjects||$subjects->isEmpty())return null;
            $scores=($marks[$peer->id]??collect())->keyBy('exam_group_class_batch_exam_subject_id');$sum=0.0;$max=0.0;
            foreach($subjects as $p){$score=$scores[$p->id]??null;if(!$score)return null;$max+=(float)$p->max_marks;$sum+=$score->attendence==='absent'?0:(float)$score->get_marks;}
            if(!$max)return null;
            $weighted+=($sum/$max)*$link->exam_weightage;
        }
        return round($weighted,2);
    }

    public function rank(Request $r): array
    {
        $this->authorize('exam_result.view');
        abort_unless(!$this->service->register->context->restricted()&&($this->service->allow('exam_result.edit')||$this->service->allow('exam_publish.view')),403);
        $this->checkSession($r);$r->validate(['confirmed'=>'accepted']);
        $id=$this->resolve('exams',$r->query('exam'));
        $this->service->query('exams')->where('id',$id)->firstOrFail();
        return DB::transaction(function()use($id){
            $this->service->register->context->lock();
            $rows=$this->resultRows(['exam'=>$id]);
            $complete=array_values(array_filter($rows,fn($r)=>$r['Result']!=='Pending'));
            $this->service->ensure(count($complete)===count($rows)&&count($rows)>0,'Complete all examination marks before generating ranks.');
            usort($complete,fn($a,$b)=>($b['Percentage']??0)<=>($a['Percentage']??0));
            $rank=0;$prev=null;foreach($complete as $i=>$row){$pct=$row['Percentage'];if($prev!==$pct)$rank=$i+1;$prev=$pct;
                $this->service->query('candidates')->where('id',$this->resolve('candidates',$row['ref']))->update(['rank'=>$rank]);}
            $this->service->query('exams')->where('id',$id)->update(['is_rank_generated'=>1]);
            $this->service->register->context->audit('update','exam ranks',$id);
            return ['message'=>'Ranks generated','count'=>count($complete)];
        });
    }

    public function ref(string $kind,int $id): string
    {
        return $this->refs[$kind][$id] ??= Crypt::encryptString('examination:'.$kind.':'.$id);
    }

    public function resolve(string $kind,mixed $ref): int
    {
        abort_unless(is_string($ref)&&strlen($ref)<=1024,404);
        try{$value=Crypt::decryptString($ref);}catch(DecryptException){abort(404);}
        abort_unless(preg_match('/^examination:'.preg_quote($kind,'/').':([1-9][0-9]{0,9})$/D',$value,$m),404);
        $id=(int)$m[1]; $this->refs[$kind][$id]=$ref;
        return $id;
    }

    public function context(): array
    {
        $id=$this->service->register->context->current();
        return ['session_ref'=>$id?$this->ref('session',$id):null,
            'session_label'=>$id?DB::table('academic_sessions')->where('id',$id)->value('session'):null];
    }

    public function checkSession(Request $r): int
    {
        $id=$this->resolve('session',$r->input('session_ref'));
        $this->service->ensure($id===$this->service->session(),'Academic session changed. Reload and retry.');
        return $id;
    }

    public function authorize(string $grant): void
    {
        $this->service->register->authorize($grant);
    }

    public function actions(string $key): array
    {
        if($key==='papers' && !$this->service->allow('exam_subject.view')){
            $this->authorize('exam_schedule.view');
            return [];
        }
        $a=$this->service->actions($key);
        if($this->service->register->context->restricted()&&!in_array($key,['candidates','marks'],true))return [];
        return $a;
    }

    private function encodeOptions(string $kind,array $options): array
    {
        if(in_array($kind,['systems','attendance','yes_no'],true))return $options;
        $result=[];
        foreach($options as $id=>$label)$result[$this->ref($kind,(int)$id)]=$label;
        return $result;
    }

    public function filters(Request $r): array
    {
        $f=$r->validate(['q'=>'nullable|string|max:150','group'=>'nullable|string|max:1024','exam'=>'nullable|string|max:1024',
            'class'=>'nullable|string|max:1024','section'=>'nullable|string|max:1024','paper'=>'nullable|string|max:1024',
            'page'=>'nullable|integer|min:1|max:100000','status'=>'nullable|in:Pass,Fail,Pending']);
        foreach(['group'=>'groups','exam'=>'exams','class'=>'classes','section'=>'sections','paper'=>'papers'] as $field=>$kind)
            if(!empty($f[$field]))$f[$field]=$this->resolve($kind,$f[$field]);
        return $f;
    }

    private function examIds(array $f)
    {
        return $this->service->query('exams')->when(!empty($f['group']),fn($q)=>$q->where('exam_group_id',$f['group']))
            ->when(!empty($f['exam']),fn($q)=>$q->where('id',$f['exam']))->select('id');
    }

    public function scopeCandidates(array $f)
    {
        $q=$this->service->query('candidates')->whereIn('exam_group_class_batch_exam_id',$this->examIds($f));
        if(!empty($f['class'])||!empty($f['section'])){
            $q->whereIn('student_session_id',$this->service->register->enrolled()
                ->when(!empty($f['class']),fn($s)=>$s->where('e.class_id',$f['class']))
                ->when(!empty($f['section']),fn($s)=>$s->where('e.section_id',$f['section']))->select('e.id'));
        }
        return $q;
    }

    public function filterOptions(bool $enrollment=true): array
    {
        $groups=$this->encodeOptions('groups',$this->service->options('groups'));
        $exams=$this->encodeOptions('exams',$this->service->options('exams'));
        $examGroups=[];
        foreach($this->service->query('exams')->get(['id','exam_group_id']) as $e)
            $examGroups[$this->ref('exams',$e->id)]=$this->ref('groups',$e->exam_group_id);
        $result=['groups'=>$groups,'exams'=>$exams,'exam_groups'=>$examGroups];
        if($enrollment){
            $pairs=$this->service->register->pairs()->get(['cs.class_id','cs.section_id','c.class','sec.section']);
            $result['classes']=$this->encodeOptions('classes',$pairs->pluck('class','class_id')->all());
            $result['sections']=$this->encodeOptions('sections',$pairs->pluck('section','section_id')->all());
            $result['class_sections']=[];
            foreach($pairs as $pair)$result['class_sections'][$this->ref('classes',$pair->class_id)][]=$this->ref('sections',$pair->section_id);
        }
        return $result;
    }

    public function recordIndex(Request $r,string $key,bool $all=false): array
    {
        $actions=$this->actions($key);
        $f=$this->filters($r); $session=$this->context();
        $spec=$this->service->spec($key); $fields=$spec[2]; $choice=$this->service->choices($fields);
        $labels=[];$publicFields=[];
        foreach($choice as $name=>$opts)$labels[$name]=$this->encodeOptions($name,$opts);
        foreach($fields as $name=>$field)$publicFields[self::FOREIGN[$name][0]??$name]=$field;
        $q=$this->service->query($key);
        if($key==='groups'&&!empty($f['group']))$q->where('id',$f['group']);
        if($key==='exams')$q->whereIn('id',$this->examIds($f));
        if($key==='papers')$q->whereIn('exam_group_class_batch_exams_id',$this->examIds($f))->when(!empty($f['paper']),fn($x)=>$x->where('id',$f['paper']));
        if($key==='candidates')$q=$this->scopeCandidates($f);
        if($key==='marks')$q->whereIn('exam_group_class_batch_exam_student_id',$this->scopeCandidates($f)->select('id'))->when(!empty($f['paper']),fn($x)=>$x->where('exam_group_class_batch_exam_subject_id',$f['paper']));
        $raw=$q->orderByDesc('id')->get(['id',...array_keys($fields)]);
        $rows=[];
        foreach($raw as $rrow){
            $row=['ref'=>$this->ref($key,$rrow->id)];$search=[];
            foreach($fields as $name=>$field){
                $v=$rrow->$name;
                if(isset(self::FOREIGN[$name])){
                    [$public,$kind]=self::FOREIGN[$name];$row[$public]=$v?$this->ref($kind,(int)$v):null;
                    $search[]=$choice[$kind][$v]??'';
                }else{$row[$name]=$v;$search[]=$choice[$field[2]??''][$v]??$v;}
            }
            if(empty($f['q'])||mb_stripos(implode(' ',$search),$f['q'])!==false)$rows[]=$row;
        }
        $filtered=in_array($key,['exams','papers','candidates','marks'],true)?$this->filterOptions(in_array($key,['candidates','marks'],true)):[];
        $pairs=[];
        if($key==='candidates')foreach($this->service->register->enrolled()->get(['e.id','e.class_id','e.section_id']) as $e)$pairs[$this->ref('students',$e->id)]=['class'=>$this->ref('classes',$e->class_id),'section'=>$this->ref('sections',$e->section_id)];
        $n=count($rows);$last=max(1,(int)ceil($n/20));$page=min($f['page']??1,$last);
        abort_if($all&&$n>3000,422,'Narrow the filter to export up to 3000 records.');
        return $session+['fields'=>$publicFields,'choices'=>$labels,'filters'=>$filtered,'rows'=>$all?$rows:array_slice($rows,($page-1)*20,20),'total'=>$n,'page'=>$page,'last_page'=>$last,'actions'=>$actions,'available'=>$this->available(),'enrollment_pairs'=>$pairs];
    }

    private function internal(string $key,array $input): array
    {
        $data=[];foreach($this->service->spec($key)[2] as $name=>$field){
            if(isset(self::FOREIGN[$name])){
                [$public,$kind]=self::FOREIGN[$name];
                if(array_key_exists($name,$input))abort(422,'Use opaque examination references.');
                if(array_key_exists($public,$input))$data[$name]=$this->resolve($kind,$input[$public]);
            }elseif(array_key_exists($name,$input))$data[$name]=$input[$name];
        }
        return $data;
    }

    public function write(Request $r,string $key,bool $delete=false): array
    {
        $id=$r->query('ref')!==null?$this->resolve($key,$r->query('ref')):null;
        $action=$delete?'delete':($id?'edit':'add');
        abort_unless(in_array($action,$this->actions($key),true),403);
        if($delete){abort_unless($id,404);$r->validate(['confirmed'=>'accepted']);}
        $spec=$this->service->spec($key);
        $input=$delete?[]:$this->internal($key,$r->all());
        if($spec[3]||($spec[6]??false))$input['_session']=$this->checkSession($r);
        $saved=$this->service->write($key,$input,$id,$delete);
        return ['ref'=>$this->ref($key,(int)$saved['id']),'message'=>$delete?'Record deleted':'Record saved'];
    }

    public function bulkCandidates(Request $r): array
    {
        abort_unless(in_array('add',$this->actions('candidates'),true),403);
        $e=$this->resolve('exams',$r->query('exam'));$session=$this->checkSession($r);
        $this->service->query('exams')->where('id',$e)->firstOrFail();
        $v=$r->validate(['students'=>'required|array|min:1|max:300','students.*'=>'required|string|distinct|max:1024']);
        return DB::transaction(function()use($e,$session,$v){
            $this->service->register->context->lock();$count=0;
            foreach($v['students'] as $ref){
                $id=$this->resolve('students',$ref);
                $this->service->register->enrolled()->where('e.id',$id)->firstOrFail();
                if(DB::table('exam_group_class_batch_exam_students')->where('exam_group_class_batch_exam_id',$e)->where('student_session_id',$id)->exists())continue;
                $roll=(int)DB::table('exam_group_class_batch_exam_students')->where('exam_group_class_batch_exam_id',$e)->max('roll_no')+1;
                $this->service->write('candidates',['exam_group_class_batch_exam_id'=>$e,'student_session_id'=>$id,'roll_no'=>$roll,'_session'=>$session]);$count++;
            }
            return ['message'=>$count.' candidates assigned','count'=>$count];
        });
    }

    public function bulkMarks(Request $r): array
    {
        abort_unless(in_array('edit',$this->actions('marks'),true),403);
        $paper=$this->resolve('papers',$r->query('paper'));$session=$this->checkSession($r);
        $p=$this->service->query('papers')->where('id',$paper)->firstOrFail();
        $v=$r->validate(['marks'=>'required|array|min:1|max:300','marks.*.candidate_ref'=>'required|string|distinct|max:1024','marks.*.get_marks'=>'required|numeric|decimal:0,2|min:0','marks.*.attendence'=>'required|in:present,absent','marks.*.note'=>'nullable|string|max:250']);
        return DB::transaction(function()use($v,$paper,$session,$p){
            $this->service->register->context->lock();
            foreach($v['marks'] as $mark){
                $c=$this->resolve('candidates',$mark['candidate_ref']);$this->service->query('candidates')->where('exam_group_class_batch_exam_id',$p->exam_group_class_batch_exams_id)->where('id',$c)->firstOrFail();
                $id=$this->service->query('marks')->where('exam_group_class_batch_exam_student_id',$c)->where('exam_group_class_batch_exam_subject_id',$paper)->value('id');
                $this->service->write('marks',['exam_group_class_batch_exam_student_id'=>$c,'exam_group_class_batch_exam_subject_id'=>$paper,'get_marks'=>$mark['get_marks'],'attendence'=>$mark['attendence'],'note'=>$mark['note']??null,'_session'=>$session],$id);
            }
            return ['message'=>'Marks saved','count'=>count($v['marks'])];
        });
    }

    public function connections(Request $r,bool $save=false): array
    {
        $this->authorize('link_exam.view');
        $session=$this->service->session();
        $group=$r->query('group')?$this->resolve('groups',$r->query('group')):null;
        if($group)$this->service->query('groups')->where('id',$group)->firstOrFail();
        if($save){
            abort_unless($group&&!$this->service->register->context->restricted()&&($this->service->allow('link_exam.edit')||$this->service->allow('link_exam.add')),403);
            $this->checkSession($r);
            $v=$r->validate(['weights'=>'present|array|max:20','weights.*.exam_ref'=>'required|string|distinct|max:1024','weights.*.weight'=>'required|numeric|decimal:0,2|gt:0|lte:100','confirmed'=>'accepted']);
            DB::transaction(function()use($v,$group){
                $this->service->register->context->lock();
                $ids=[];$weights=[];$subjectSet=null;
                foreach($v['weights'] as $row){
                    $id=$this->resolve('exams',$row['exam_ref']); $this->service->query('exams')->where('exam_group_id',$group)->where('id',$id)->firstOrFail();
                    $subjects=$this->service->query('papers')->where('exam_group_class_batch_exams_id',$id)->orderBy('subject_id')->pluck('subject_id')->map(fn($v)=>(int)$v)->all();
                    $this->service->ensure($subjects&&($subjectSet===null||$subjectSet===$subjects),'Connected exams must have identical, nonempty subject lists.');
                    $subjectSet=$subjects;$ids[]=$id;$weights[]=['exam_group_id'=>$group,'exam_group_class_batch_exams_id'=>$id,'exam_weightage'=>$row['weight'],'is_active'=>1];
                }
                $this->service->ensure(!$ids||(count($ids)>=2&&count(array_unique($ids))===count($ids)&&round(array_sum(array_column($weights,'exam_weightage')),2)===100.0),'Select at least two distinct exams and weightages totaling 100%.');
                DB::table('exam_group_exam_connections')->where('exam_group_id',$group)->whereIn('exam_group_class_batch_exams_id',$this->service->query('exams')->select('id'))->delete();
                if($weights)DB::table('exam_group_exam_connections')->insert($weights);
                $this->service->register->context->audit('update','exam connections',$group);
            });
        }
        $rows=$group?DB::table('exam_group_exam_connections')->where('exam_group_id',$group)->whereIn('exam_group_class_batch_exams_id',$this->service->query('exams')->select('id'))->get()->map(fn($r)=>['exam_ref'=>$this->ref('exams',$r->exam_group_class_batch_exams_id),'weight'=>$r->exam_weightage])->all():[];
        return $this->context()+['filters'=>$this->filterOptions(false),'rows'=>$rows,'can_edit'=>!$this->service->register->context->restricted()&&($this->service->allow('link_exam.edit')||$this->service->allow('link_exam.add')),'message'=>$save?'Exam connections saved':null,'available'=>$this->available()];
    }

    public function resultRows(array $f): array
    {
        $students=$this->service->register->enrolled()->get(['e.id','e.class_id','e.section_id','s.firstname','s.lastname','s.admission_no','s.roll_no','s.father_name','s.mother_name','s.dob','s.gender','s.current_address','s.image','p.class','p.section'])->keyBy('id');
        $exams=$this->service->query('exams')->get()->keyBy('id');
        $groups=$this->service->query('groups')->get()->keyBy('id');
        $subjects=$this->service->options('subjects');
        $papers=$this->service->query('papers')->orderBy('id')->get()->groupBy('exam_group_class_batch_exams_id');
        $marks=$this->service->query('marks')->get()->groupBy('exam_group_class_batch_exam_student_id');
        $grades=$this->service->query('grades')->get()->groupBy('exam_type');
        $divisions=$this->service->query('divisions')->get();
        $connections=DB::table('exam_group_exam_connections')->whereIn('exam_group_class_batch_exams_id',$this->service->query('exams')->select('id'))->get()->groupBy('exam_group_id');
        $allCandidates=$this->service->query('candidates')->get()->keyBy(fn($c)=>$c->exam_group_class_batch_exam_id.':'.$c->student_session_id);
        $out=[];
        foreach($this->scopeCandidates($f)->get() as $candidate){
            $e=$exams[$candidate->exam_group_class_batch_exam_id]??null;$s=$students[$candidate->student_session_id]??null;
            if(!$e||!$s||!isset($groups[$e->exam_group_id]))continue;
            $g=$groups[$e->exam_group_id];$scores=($marks[$candidate->id]??collect())->keyBy('exam_group_class_batch_exam_subject_id');
            $total=0.0;$max=0.0;$quality=0.0;$hours=0.0;$gpaValid=true;$fail=false;$absent=false;$complete=isset($papers[$e->id]);$details=[];
            foreach($papers[$e->id]??[] as $p){
                $m=$scores[$p->id]??null;$max+=(float)$p->max_marks;
                if(!$m)$complete=false;
                if($m){$absent=$absent||$m->attendence==='absent';$total+=$m->attendence==='absent'?0:(float)$m->get_marks;$fail=$fail||$m->get_marks<$p->min_marks;}
                $subjectPct=$m&&$p->max_marks&&$m->attendence!=='absent'?round(100*$m->get_marks/$p->max_marks,2):null;
                $subjectGrade=$subjectPct===null?null:($grades[$g->exam_type]??collect())->first(fn($band)=>$band->mark_upto<=$subjectPct&&$subjectPct<=$band->mark_from);
                if($g->exam_type==='gpa'){if(!$m||$subjectGrade?->point===null||!$p->credit_hours)$gpaValid=false;else{$hours+=(float)$p->credit_hours;$quality+=(float)$subjectGrade->point*(float)$p->credit_hours;}}
                $details[]=['grade'=>$subjectGrade?->name,'point'=>$subjectGrade?->point,'subject'=>$subjects[$p->subject_id]??'Subject','date'=>$p->date_from,'time'=>substr((string)$p->time_from,0,5),'duration'=>$p->duration,'room'=>$p->room_no,'max_marks'=>$p->max_marks,'min_marks'=>$p->min_marks,'credit_hours'=>$p->credit_hours,'marks'=>$m?($m->attendence==='absent'?'Absent':$m->get_marks):'Pending','note'=>$m?->note];
            }
            $pct=$max?round(100*$total/$max,2):0;
            $status=!$complete||!$max?'Pending':(!$absent&&($g->exam_type==='average_passing'||!$fail)&&$pct>=(float)$e->passing_percentage?'Pass':'Fail');
            $grade=($grades[$g->exam_type]??collect())->first(fn($r)=>$r->mark_upto<=$pct&&$pct<=$r->mark_from);
            $division=$divisions->first(fn($r)=>$r->percentage_from<=$pct&&$pct<=$r->percentage_to);
            $name=trim($s->firstname.' '.$s->lastname);
            if(!empty($f['q'])&&mb_stripos($name.' '.$s->admission_no.' '.$candidate->roll_no.' '.$e->exam.' '.$g->name,$f['q'])===false)continue;
            if(!empty($f['status'])&&$status!==$f['status'])continue;
            $out[]=['ref'=>$this->ref('candidates',$candidate->id),'exam_ref'=>$this->ref('exams',$e->id),'Exam'=>$g->name.' · '.$e->exam,'Student'=>$name,'Admission no'=>$s->admission_no,'Class'=>$s->class,'Section'=>$s->section,'Roll'=>$e->use_exam_roll_no?$candidate->roll_no:$s->roll_no,'Marks'=>round($total,2).' / '.round($max,2),'Percentage'=>$status==='Pending'?null:$pct,'Grade'=>$status==='Pending'?null:$grade?->name,'Division'=>$status==='Pending'?null:$division?->name,'Rank'=>$candidate->rank?:null,'Linked %'=>$this->linkedPercentage((int)$e->id,(int)$candidate->student_session_id,$connections,$papers,$marks,$allCandidates),'GPA'=>$g->exam_type==='gpa'&&$gpaValid&&$hours&&$status!=='Pending'?round($quality/$hours,2):null,'Result'=>$status,'Published'=>(bool)$e->is_active,'_details'=>$details,'_student'=>['name'=>$name,'father'=>$s->father_name,'mother'=>$s->mother_name,'dob'=>$s->dob,'gender'=>$s->gender,'address'=>$s->current_address,'photo'=>$s->image,'student_internal'=>$candidate->student_id,'admission'=>$s->admission_no,'roll'=>$e->use_exam_roll_no?$candidate->roll_no:$s->roll_no,'class'=>$s->class,'section'=>$s->section],'_remark'=>$candidate->teacher_remark];
        }
        return $out;
    }

    /** Read-only legacy rank report. The selected session never changes the school session. */
    public function rankReport(Request $request, bool $export = false): array
    {
        $this->authorize('rank_report.view');
        $context = $this->service->register->context;
        $selectedSession = $request->query('session');
        $session = $selectedSession ? $this->resolve('session', $selectedSession) : $context->required();
        $sessions = DB::table('academic_sessions')
            ->when(! $context->policy->has('quick_session_change.view'), fn ($query) => $query->where('id', $context->required()))
            ->orderByDesc('session')->get(['id', 'session']);
        abort_unless($sessions->contains('id', $session), 404);

        $reportContext = new class($context->policy, $session) extends \App\Services\Academics\AcademicContext {
            public function __construct(\App\Policies\AcademicPolicy $policy, private int $reportSession)
            {
                parent::__construct($policy);
            }

            public function current(): ?int
            {
                return $this->reportSession;
            }
        };
        $report = new self(new ExaminationService(new StudentRegister($reportContext)));
        $filters = $report->filters($request);
        $choices = $report->filterOptions();
        $options = [
            'session' => $sessions->map(fn ($item) => ['ref' => $this->ref('session', $item->id), 'name' => $item->session])->all(),
            'group' => [],
            'exam' => [],
            'class' => [],
            'section' => [],
        ];
        foreach ($choices['groups'] as $ref => $label) {
            $options['group'][] = ['ref' => $ref, 'name' => $label];
        }
        foreach ($choices['exams'] as $ref => $label) {
            $options['exam'][] = ['ref' => $ref, 'name' => $label, 'group_ref' => $choices['exam_groups'][$ref]];
        }
        foreach ($choices['classes'] as $ref => $label) {
            $options['class'][] = ['ref' => $ref, 'name' => $label];
            foreach ($choices['class_sections'][$ref] ?? [] as $sectionRef) {
                $options['section'][] = ['ref' => $sectionRef, 'name' => $choices['sections'][$sectionRef], 'class_ref' => $ref];
            }
        }

        $ready = ! empty($filters['group']) && ! empty($filters['exam']) && ! empty($filters['class']) && ! empty($filters['section']);
        $prefix = ['Rank', 'Admission no', 'Roll', 'Student'];
        $headers = $prefix;
        $rows = [];
        if ($ready) {
            $exam = $report->service->query('exams')->where('exam_group_id', $filters['group'])->where('id', $filters['exam'])->firstOrFail();
            $group = $report->service->query('groups')->where('id', $exam->exam_group_id)->firstOrFail();
            $resultRows = $report->resultRows($filters);
            $subjects = $report->service->query('papers')->where('exam_group_class_batch_exams_id', $exam->id)
                ->join('subjects as subject', 'subject.id', '=', 'exam_group_class_batch_exam_subjects.subject_id')
                ->select('subject.name', 'subject.code', 'exam_group_class_batch_exam_subjects.max_marks', 'exam_group_class_batch_exam_subjects.min_marks')->orderBy('exam_group_class_batch_exam_subjects.id')->get();
            $subjectHeaders = $subjects->map(fn ($paper, $index) => $paper->name.' ('.$paper->min_marks.'/'.$paper->max_marks.($paper->code ? ' · '.$paper->code : '').')')->all();
            $headers = [...$prefix, ...$subjectHeaders, 'Marks', 'Percentage', ...($group->exam_type === 'gpa' ? ['GPA'] : []), 'Result'];
            usort($resultRows, fn ($a, $b) => ($a['Rank'] ?? PHP_INT_MAX) <=> ($b['Rank'] ?? PHP_INT_MAX));
            foreach ($resultRows as $result) {
                $row = array_intersect_key($result, array_flip($prefix));
                foreach ($subjectHeaders as $index => $header) {
                    $detail = $result['_details'][$index] ?? null;
                    $row[$header] = $detail ? (string) $detail['marks'].($detail['grade'] ? ' · '.$detail['grade'] : '').($group->exam_type === 'gpa' && $detail['point'] !== null ? ' ('.$detail['point'].' × '.$detail['credit_hours'].')' : '') : null;
                }
                foreach (['Marks', 'Percentage', 'GPA', 'Result'] as $column) {
                    if (in_array($column, $headers, true)) {
                        $row[$column] = $result[$column];
                    }
                }
                $rows[] = $row;
            }
        }
        $total = count($rows);
        $last = max(1, (int) ceil($total / 25));
        $page = min($last, $filters['page'] ?? 1);
        abort_if($export && ! $ready, 422, 'Select exam group, exam, class and section before exporting.');
        abort_if($export && $total > 3000, 422, 'Narrow the report before exporting.');
        return [
            'headers' => $headers,
            'rows' => $export ? $rows : array_slice($rows, ($page - 1) * 25, 25),
            'total' => $total,
            'page' => $page,
            'last_page' => $last,
            'options' => $options,
            'session_label' => $sessions->firstWhere('id', $session)->session,
            'school' => DB::table('sch_settings')->first(['name', 'currency']),
            'totals' => ['Candidates' => $total],
        ];
    }

    public function results(Request $r,string $mode,bool $all=false): array
    {
        $this->authorize(match($mode){'admitcards'=>'print_admit_card.view','marksheets'=>'print_marksheet.view',default=>'exam_result.view'});
        $f=$this->filters($r);$rows=$this->resultRows($f);
        $tot=['Candidates'=>count($rows),'Passed'=>count(array_filter($rows,fn($x)=>$x['Result']==='Pass')),'Pending'=>count(array_filter($rows,fn($x)=>$x['Result']==='Pending'))];
        $n=count($rows);$last=max(1,(int)ceil($n/20));$page=min($f['page']??1,$last);
        // Printable private fields are only included in the selected official PDF,
        // never the list response or an unrelated result search.
        $public=array_map(function($row)use($mode){
            if($mode==='admitcards'){
                $row=array_intersect_key($row,array_flip(['ref','exam_ref','Exam','Student','Admission no','Class','Section','Roll','_details']));
                $row['_details']=array_map(fn($d)=>array_intersect_key($d,array_flip(['subject','date','time','duration','room'])),$row['_details']);
                return $row;
            }
            return array_diff_key($row,array_flip(['_student','_remark']));
        },$all?$rows:array_slice($rows,($page-1)*20,20));
        abort_if($all&&$n>3000,422,'Narrow the filter to export up to 3000 records.');
        return $this->context()+['rows'=>$public,'totals'=>$mode==='admitcards'?['Candidates'=>$n]:$tot,'can_rank'=>$mode==='results'&&!$this->service->register->context->restricted()&&($this->service->allow('exam_result.edit')||$this->service->allow('exam_publish.view')),'filters'=>$this->filterOptions(),'page'=>$page,'last_page'=>$last,'total'=>$n];
    }
}
