<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AttendanceWorkspace
{
    private array $refs=[];
    private const LEAVE_STATUS=[0=>'Pending',1=>'Approved',2=>'Disapproved'];
    private const MIME=[
        'pdf'=>['application/pdf'],'jpg'=>['image/jpeg'],'jpeg'=>['image/jpeg'],'png'=>['image/png'],'gif'=>['image/gif'],'webp'=>['image/webp'],
        'txt'=>['text/plain'],'doc'=>['application/msword','application/x-ole-storage','application/CDFV2'],
        'docx'=>['application/vnd.openxmlformats-officedocument.wordprocessingml.document','application/zip'],
        'xls'=>['application/vnd.ms-excel','application/x-ole-storage','application/CDFV2'],'xlsx'=>['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','application/zip'],
    ];
    public function __construct(public StudentRegister $register){}
    private function ref(string $kind,int $id): string
    {
        return $this->refs[$kind][$id]??=Crypt::encryptString('attendance:'.$kind.':'.$id);
    }
    private function resolve(string $kind,mixed $ref): int
    {
        abort_unless(is_string($ref)&&strlen($ref)<=1024,404);
        try{$value=Crypt::decryptString($ref);}catch(DecryptException){abort(404);}
        abort_unless(preg_match('/^attendance:'.preg_quote($kind,'/').':([1-9][0-9]{0,9})$/D',$value,$m),404);
        $id=(int)$m[1];$this->refs[$kind][$id]=$ref;return $id;
    }
    private function ensure(bool $ok,string $message): void
    {
        if(!$ok)throw ValidationException::withMessages(['record'=>$message]);
    }
    private function allow(string $grant): bool
    {
        return $this->register->context->policy->user()['portal']==='staff'&&$this->register->context->policy->has($grant);
    }
    private function today(): string
    {
        $zone=DB::table('sch_settings')->orderBy('id')->value('timezone');
        return CarbonImmutable::today(in_array($zone,timezone_identifiers_list(),true)?$zone:config('app.timezone'))->toDateString();
    }
    private function session():array
    {
        $id=$this->register->context->current();
        return ['session_ref'=>$id?$this->ref('session',$id):null,
            'session_label'=>$id?DB::table('academic_sessions')->where('id',$id)->value('session'):null,'today'=>$this->today()];
    }
    private function checkSession(mixed $ref):int
    {
        $id=$this->resolve('session',$ref);
        abort_unless($id===$this->register->context->required(),409,'Academic session changed. Reload the roster.');
        return $id;
    }
    private function pairOptions():array
    {
        $pairs=$this->register->pairs()->orderBy('c.class')->orderBy('sec.section')->get(['cs.id','cs.class_id','cs.section_id','c.class','sec.section']);
        return $pairs->map(fn($p)=>['ref'=>$this->ref('pair',$p->id),'class_ref'=>$this->ref('class',$p->class_id),'section_ref'=>$this->ref('section',$p->section_id),'class'=>$p->class,'section'=>$p->section])->all();
    }
    private function date(Request $r):string
    {
        $data=$r->validate(['date'=>'nullable|date_format:Y-m-d']);$date=$data['date']??$this->today();
        $this->ensure($date<=$this->today(),'Attendance date cannot be in the future.');
        return $date;
    }
    private function selectedPair(Request $r):?object
    {
        $pair=$r->query('pair');
        if($pair===null||$pair==='')return null;
        $id=$this->resolve('pair',$pair);
        return $this->register->context->pair($id);
    }
    private function types():array
    {
        return DB::table('attendence_type')->where('is_active','yes')->orderBy('id')->get(['id','type','long_lang_name'])->map(fn($t)=>['ref'=>$this->ref('type',$t->id),'type'=>$t->type,'key'=>$t->long_lang_name,'no_time'=>in_array($t->id,[4,5])||in_array($t->long_lang_name,['absent','holiday'])])->all();
    }
    private function revision(?object $mark):?string
    {
        return $mark?hash_hmac('sha256',json_encode([(string)$mark->id,(string)$mark->student_session_id,(string)$mark->date,(string)$mark->attendence_type_id,(string)$mark->remark,(string)$mark->in_time,(string)$mark->out_time,(string)$mark->biometric_attendence,(string)$mark->qrcode_attendance]),config('app.key')):null;
    }
    private function time(?string $value):?string
    {
        return $value!==null&&$value!==''?substr($value,0,5):null;
    }
    private function source(?object $m):string
    {
        if(!$m)return 'Not marked';
        if($m->biometric_attendence)return 'Biometric';
        if($m->qrcode_attendance)return 'QR code / Barcode';
        return 'Manual';
    }
    private function roster(object $pair,string $date,bool $report):array
    {
        $enroll=($report?$this->register->sessionRecords():$this->register->enrolled())
            ->where('e.class_id',$pair->class_id)->where('e.section_id',$pair->section_id)
            ->orderBy('s.admission_no')->orderBy('e.id')
            ->get(['e.id','s.admission_no','s.roll_no','s.firstname','s.middlename','s.lastname']);
        $ids=$enroll->pluck('id');
        $marks=DB::table('student_attendences')->where('date',$date)->whereIn('student_session_id',$ids)->get()->groupBy('student_session_id');
        $types=DB::table('attendence_type')->get(['id','type','long_lang_name','is_active'])->keyBy('id');
        $out=[];
        foreach($enroll as $e){
            $list=$marks->get($e->id,collect());$m=$list->first();
            if($report&&!$m)continue;
            $type=$m?$types->get($m->attendence_type_id):null;
            $out[]=['ref'=>$this->ref('enrollment',$e->id),'name'=>trim(implode(' ',array_filter([$e->firstname,$e->middlename,$e->lastname]))),
                'admission_no'=>$e->admission_no,'roll_no'=>$e->roll_no,'status_ref'=>$type?$this->ref('type',$type->id):null,'status'=>$type?->type??($m?'Unknown status':'Not marked'),'status_key'=>$type?->long_lang_name,'status_active'=>$type?->is_active==='yes',
                'date'=>$date,'source'=>$this->source($m),'in_time'=>$this->time($m?->in_time),'out_time'=>$this->time($m?->out_time),'remark'=>$m?->remark,'revision'=>$list->count()===1?$this->revision($m):null,
                'duplicate'=>$list->count()>1,'marked'=>$list->isNotEmpty(),'can_edit'=>!$report&&$list->count()<=1&&$this->allow('student_attendance.'.($m?'edit':'add'))];
        }
        return $out;
    }
    public function index(Request $r,bool $report=false):array
    {
        $this->register->authorize($report?'attendance_by_date.view':'student_attendance.view');
        $date=$this->date($r);$session=$this->session();$pair=$this->selectedPair($r);
        $rows=$pair?$this->roster($pair,$date,$report):[];
        $stats=['Students'=>count($rows),'Marked'=>count(array_filter($rows,fn($x)=>$x['marked'])),'Unmarked'=>count(array_filter($rows,fn($x)=>!$x['marked']))];
        foreach($this->types() as $type)$stats[$type['type']]=count(array_filter($rows,fn($x)=>$x['status']===$type['type']&&!$x['duplicate']));
        $settings=[];
        if($pair&&!$report)foreach(DB::table('student_attendence_schedules')->where('class_section_id',$pair->id)->orderBy('id')->get() as $s){
            if(!$s->attendence_type_id)continue;$settings[$this->ref('type',$s->attendence_type_id)]=['in_time'=>$this->time($s->entry_time_from),'out_time'=>$this->time($s->entry_time_to)];
        }
        return $session+['date'=>$date,'pairs'=>$this->pairOptions(),'types'=>$this->types(),'rows'=>$rows,'totals'=>$stats,
            'schedules'=>$settings,'selected_pair'=>$pair?$this->ref('pair',$pair->id):null];
    }
    public function save(Request $r,bool $bulk=false):array
    {
        $this->register->authorize('student_attendance.view');
        abort_unless(is_string($r->query('date'))&&$r->query('date')!=='',422,'Choose an attendance date.');
        $date=$this->date($r);$this->ensure($date===$r->query('date'),'Use the attendance date search parameter.');$pair=$this->selectedPair($r);abort_unless($pair,422,'Choose a class and section.');
        $r->validate(['confirmed'=>'accepted','session_ref'=>'required|string|max:1024']);
        $rules=['status_ref'=>'required|string|max:1024','revision'=>'present|nullable|string|size:64','in_time'=>'nullable|date_format:H:i','out_time'=>'nullable|date_format:H:i','remark'=>'nullable|string|max:200'];
        if($bulk){
            $f=$r->validate(['rows'=>'required|array|min:1|max:500','rows.*.ref'=>'required|string|distinct|max:1024']+collect($rules)->mapWithKeys(fn($value,$key)=>['rows.*.'.$key=>$value])->all());
            $rows=$f['rows'];
        }else{$rows=[$r->validate($rules)+['ref'=>$r->query('ref')]];}
        return DB::transaction(function()use($r,$rows,$date,$pair){
            $this->register->context->lock();$this->checkSession($r->input('session_ref'));$seen=[];$count=0;
            foreach($rows as $row){
                $id=$this->resolve('enrollment',$row['ref']);$this->ensure(!isset($seen[$id]),'Duplicate student in batch.');$seen[$id]=true;
                $this->register->enrolled()->where('e.class_id',$pair->class_id)->where('e.section_id',$pair->section_id)->where('e.id',$id)->firstOrFail(['e.id']);
                $marks=DB::table('student_attendences')->where('student_session_id',$id)->where('date',$date)->lockForUpdate()->get();
                abort_if($marks->count()>1,409,'Duplicate attendance records. Review before changing.');
                $old=$marks->first();$expected=$this->revision($old);
                abort_if($expected!==($row['revision']??null),409,'Attendance changed. Reload the roster.');
                $this->register->authorize('student_attendance.'.($old?'edit':'add'));
                $type=DB::table('attendence_type')->where('id',$this->resolve('type',$row['status_ref']))->where('is_active','yes')->first();
                $this->ensure((bool)$type,'Select an active attendance type.');
                $none=in_array((int)$type->id,[4,5],true)||in_array($type->long_lang_name,['absent','holiday'],true);
                $in=$none?null:($row['in_time']??null);$out=$none?null:($row['out_time']??null);
                $this->ensure(!$in||!$out||$in<=$out,'Exit time cannot be before entry time.');
                $values=['attendence_type_id'=>$type->id,'remark'=>$row['remark']??'','in_time'=>$in?($in.':00'):null,'out_time'=>$out?($out.':00'):null];
                if($old){DB::table('student_attendences')->where('id',$old->id)->update($values);$idMark=$old->id;}
                else $idMark=DB::table('student_attendences')->insertGetId($values+['student_session_id'=>$id,'date'=>$date,'biometric_attendence'=>0,'qrcode_attendance'=>0,'is_active'=>'yes']);
                $this->register->context->audit($old?'update':'create','attendance',$idMark);$count++;
            }
            return ['message'=>$count.' attendance records saved','count'=>$count];
        });
    }
    public function exportAttendance(Request $r,string $format,ReportExport $export)
    {
        $data=$this->index($r,true);abort_unless($data['selected_pair'],422,'Choose a class section and date.');
        $rows=array_map(fn($x)=>['Admission no'=>$x['admission_no'],'Roll number'=>$x['roll_no'],'Name'=>$x['name'],'Date'=>$x['date'],'Attendance'=>$x['status'],'Source'=>$x['source'],'Entry time'=>$x['in_time'],'Exit time'=>$x['out_time'],'Note'=>$x['remark']],$data['rows']);
        return $export->download('attendance-by-date',$format,['rows'=>$rows,'school'=>DB::table('sch_settings')->orderBy('id')->first(['name','currency'])],[]);
    }
    private function leaveRevision(object $row):string
    {
        return hash_hmac('sha256',json_encode([(string)$row->id,(string)$row->student_session_id,(string)$row->apply_date,(string)$row->from_date,(string)$row->to_date,(string)$row->status,(string)$row->reason,(string)$row->docs,(string)$row->approve_by,(string)$row->approve_date]),config('app.key'));
    }
    private function leavesQuery()
    {
        return DB::table('student_applyleave as l')->whereIn('l.student_session_id',$this->register->sessionRecords()->select('e.id'));
    }
    public function leaves(Request $r,bool $all=false):array
    {
        $this->register->authorize('approve_leave.view');$session=$this->session();
        $f=$r->validate(['q'=>'nullable|string|max:150','pair'=>'nullable|string|max:1024','status'=>'nullable|in:0,1,2','page'=>'nullable|integer|min:1|max:100000']);
        $pair=$this->selectedPair($r);
        $students=$this->register->sessionRecords()->get(['e.id','e.class_id','e.section_id','s.admission_no','s.firstname','s.middlename','s.lastname','p.class','p.section','s.is_active','e.is_leave'])->keyBy('id');
        $pairs=$this->pairOptions();$pairMap=[];foreach($pairs as $p)$pairMap[$p['class_ref'].':'.$p['section_ref']]=$p['ref'];
        $people=[];foreach($students as $e)if($e->is_active==='yes'&&!$e->is_leave){
            $key=$this->ref('class',$e->class_id).':'.$this->ref('section',$e->section_id);
            $people[]=['ref'=>$this->ref('enrollment',$e->id),'pair_ref'=>$pairMap[$key]??null,'name'=>trim(implode(' ',array_filter([$e->firstname,$e->middlename,$e->lastname]))),'admission_no'=>$e->admission_no,'class'=>$e->class,'section'=>$e->section];
        }
        $q=$this->leavesQuery()->when(isset($f['status'])&&$f['status']!=='',fn($x)=>$x->where('l.status',$f['status']));
        if($pair)$q->whereIn('l.student_session_id',$this->register->sessionRecords()->where('e.class_id',$pair->class_id)->where('e.section_id',$pair->section_id)->select('e.id'));
        $rows=[];
        $records=$q->leftJoin('staff as actor','actor.id','=','l.approve_by')->orderByDesc('l.apply_date')->orderByDesc('l.id')->get(['l.*','actor.name as actor_name','actor.surname as actor_surname','actor.employee_id as actor_employee']);
        foreach($records as $l){
            $student=$students->get($l->student_session_id);if(!$student)continue;
            $name=trim(implode(' ',array_filter([$student->firstname,$student->middlename,$student->lastname])));
            if(!empty($f['q'])&&mb_stripos($name.' '.$student->admission_no.' '.$l->reason,$f['q'])===false)continue;
            $key=$this->ref('class',$student->class_id).':'.$this->ref('section',$student->section_id);
            $rows[]=['ref'=>$this->ref('leave',$l->id),'revision'=>$this->leaveRevision($l),'student_ref'=>$this->ref('enrollment',$l->student_session_id),'pair_ref'=>$pairMap[$key]??null,'name'=>$name,'admission_no'=>$student->admission_no,'class'=>$student->class,'section'=>$student->section,'apply_date'=>$l->apply_date,'from_date'=>$l->from_date,'to_date'=>$l->to_date,
                'reason'=>$l->reason,'status'=>(int)$l->status,'status_label'=>self::LEAVE_STATUS[$l->status]??'Unknown','approve_by'=>trim($l->actor_name.' '.$l->actor_surname),'approve_date'=>$l->approve_date,'request_type'=>$l->request_type==1?'Staff':'Student / parent','has_document'=>!empty($l->docs),'can_edit'=>$this->allow('approve_leave.edit')&&$student->is_active==='yes'&&!$student->is_leave,'can_delete'=>$this->allow('approve_leave.delete')];
        }
        $total=count($rows);abort_if($all&&$total>3000,422,'Narrow filters to export up to 3000 records.');
        $last=max(1,(int)ceil($total/20));$page=min($last,$f['page']??1);
        return $session+['pairs'=>$pairs,'students'=>$people,'rows'=>$all?$rows:array_slice($rows,($page-1)*20,20),'total'=>$total,'page'=>$page,'last_page'=>$last,'can_add'=>$this->allow('approve_leave.add'),'totals'=>['Requests'=>$total,'Approved'=>count(array_filter($rows,fn($x)=>$x['status']===1)),'Pending'=>count(array_filter($rows,fn($x)=>$x['status']===0)),'Disapproved'=>count(array_filter($rows,fn($x)=>$x['status']===2))]];
    }
    private function upload(Request $r):?string
    {
        if(!$r->hasFile('document'))return null;
        $f=$r->file('document');$ext=strtolower($f->getClientOriginalExtension());$mime=$f->getMimeType();
        $ok=isset(self::MIME[$ext])&&in_array($mime,self::MIME[$ext],true)&&$f->getSize()>0;
        $policy=DB::table('filetypes')->orderBy('id')->first();
        if($policy&&$policy->file_extension&&$policy->file_mime)$ok=$ok&&in_array($ext,array_map('trim',explode(',',strtolower($policy->file_extension))),true)&&in_array($mime,array_map('trim',explode(',',strtolower($policy->file_mime))),true)&&$f->getSize()<=(int)$policy->file_size;
        $this->ensure($ok,'Document type or size is not allowed by the school.');
        $path=$f->storeAs('student-leave',Str::uuid().'.'.$ext,'local');
        $this->ensure(is_string($path),'Unable to save document.');return $path;
    }
    public function saveLeave(Request $r,bool $delete=false):array
    {
        $this->register->authorize('approve_leave.view');
        $id=$r->query('ref')?$this->resolve('leave',$r->query('ref')):null;
        if($delete||$r->isMethod('PATCH'))abort_unless($id,404);
        $action=$delete?'delete':($id?'edit':'add');$this->register->authorize('approve_leave.'.$action);
        $rules=['confirmed'=>'accepted','session_ref'=>'required|string|max:1024','revision'=>$id?'required|string|size:64':'nullable|string|size:64'];
        if(!$delete)$rules+=['student_ref'=>'required|string|max:1024','pair_ref'=>'required|string|max:1024','apply_date'=>'required|date_format:Y-m-d','from_date'=>'required|date_format:Y-m-d','to_date'=>'required|date_format:Y-m-d|after_or_equal:from_date','reason'=>'nullable|string|max:4000','status'=>'required|in:0,1,2','document'=>'nullable|file|max:5120'];
        $f=$r->validate($rules);$path=null;
        try{return DB::transaction(function()use($r,$f,$id,$delete,$action,&$path){
            $this->register->context->lock();$this->checkSession($f['session_ref']);
            $old=$id?$this->leavesQuery()->where('l.id',$id)->lockForUpdate()->first(['l.*']):null;
            if($id)abort_unless($old,404);
            if($old)abort_unless(hash_equals($this->leaveRevision($old),$f['revision']),409,'Leave record changed. Reload before editing.');
            if($delete){DB::table('student_applyleave')->where('id',$id)->delete();$this->register->context->audit('delete','student leave',$id);return ['message'=>'Leave request deleted'];}
            $student=$this->resolve('enrollment',$f['student_ref']);$pair=$this->register->context->pair($this->resolve('pair',$f['pair_ref']));
            $this->register->enrolled()->where('e.id',$student)->where('e.class_id',$pair->class_id)->where('e.section_id',$pair->section_id)->firstOrFail(['e.id']);
            $this->ensure(!$old||(int)$old->student_session_id===$student,'An existing leave request cannot be moved to another student.');
            $this->ensure($f['apply_date']<=$this->today(),'Apply date cannot be in the future.');
            $status=(int)$f['status'];
            if($status!==2)$this->ensure(!DB::table('student_applyleave')->where('student_session_id',$student)->whereIn('status',[0,1])->where('from_date','<=',$f['to_date'])->where('to_date','>=',$f['from_date'])->when($id,fn($q)=>$q->where('id','!=',$id))->exists(),'This student already has a pending or approved leave in the selected dates.');
            $path=$this->upload($r);
            $values=['student_session_id'=>$student,'apply_date'=>$f['apply_date'],'from_date'=>$f['from_date'],'to_date'=>$f['to_date'],'reason'=>$f['reason']??'','status'=>$status,'docs'=>$path??$old?->docs??'','request_type'=>$old?->request_type??1];
            if(!$status){$values['approve_by']=null;$values['approve_date']=null;}
            elseif(!$old||(int)$old->status!==$status||$old->from_date!==$f['from_date']||$old->to_date!==$f['to_date']){$values['approve_by']=$r->user()->staff_id;$values['approve_date']=$this->today();}
            if($old)DB::table('student_applyleave')->where('id',$id)->update($values);
            else $id=DB::table('student_applyleave')->insertGetId($values);
            $this->register->context->audit($action,'student leave',$id);
            return ['ref'=>$this->ref('leave',$id),'message'=>'Leave saved'];
        });}catch(\Throwable $e){if($path)Storage::disk('local')->delete($path);throw $e;}
    }
    public function attachment(Request $r)
    {
        $this->register->authorize('approve_leave.view');
        $id=$this->resolve('leave',$r->query('ref'));
        $value=$this->leavesQuery()->where('l.id',$id)->value('l.docs');abort_unless($value,404);
        $ext=strtolower(pathinfo($value,PATHINFO_EXTENSION));abort_unless(isset(self::MIME[$ext]),404);
        if(preg_match('#^student-leave/[0-9a-f-]+\.[a-z0-9]+$#D',$value))$folder=realpath(Storage::disk('local')->path('student-leave'));
        elseif(preg_match('/^[A-Za-z0-9._-]+$/D',$value))$folder=realpath(base_path('../smart_school_src/uploads/student_leavedocuments'));
        else abort(404);
        $file=$folder?realpath($folder.DIRECTORY_SEPARATOR.basename($value)):false;
        abort_unless($file&&dirname($file)===$folder&&is_file($file)&&is_readable($file),404);
        $mime=(new \finfo(FILEINFO_MIME_TYPE))->file($file);abort_unless(in_array($mime,self::MIME[$ext],true),404);
        return response()->download($file,basename($value),['Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff']);
    }
    public function exportLeave(Request $r,string $format,ReportExport $export)
    {
        $data=$this->leaves($r,true);
        $rows=array_map(fn($x)=>['Student'=>$x['name'],'Admission no'=>$x['admission_no'],'Class'=>$x['class'],'Section'=>$x['section'],'Apply date'=>$x['apply_date'],'From date'=>$x['from_date'],'To date'=>$x['to_date'],'Status'=>$x['status_label'],'Approved / disapproved by'=>$x['approve_by'],'Decision date'=>$x['approve_date']],$data['rows']);
        return $export->download('student-leave',$format,['rows'=>$rows,'school'=>DB::table('sch_settings')->orderBy('id')->first(['name','currency'])],[]);
    }
}
