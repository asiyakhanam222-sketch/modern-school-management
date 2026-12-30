<?php
namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Validation\ValidationException;

class OnlineExamBase
{
    public const TYPES=['singlechoice'=>'Single choice','multichoice'=>'Multiple choice','true_false'=>'True / false','descriptive'=>'Descriptive'];
    public const LEVELS=['low'=>'Low','medium'=>'Medium','high'=>'High'];
    public const OPTIONS=['opt_a','opt_b','opt_c','opt_d','opt_e'];
    private array $refs=[];
    public function __construct(public StudentRegister $register){}
    public function ref(string $kind,int $id):string{return $this->refs[$kind][$id]??=Crypt::encryptString('online-exam:'.$kind.':'.$id);}
    public function resolve(string $kind,mixed $ref):int
    {
        abort_unless(is_string($ref)&&strlen($ref)<=1024,404);
        try{$v=Crypt::decryptString($ref);}catch(DecryptException){abort(404);}
        abort_unless(preg_match('/^online-exam:'.preg_quote($kind,'/').':([1-9][0-9]{0,15})$/D',$v,$m),404);
        $id=(int)$m[1];$this->refs[$kind][$id]=$ref;return $id;
    }
    public function ensure(bool $ok,string $msg):void{if(!$ok)throw ValidationException::withMessages(['record'=>$msg]);}
    public function authorize(string $grant):void{$this->register->authorize($grant);}
    public function allow(string $grant):bool{return $this->register->context->policy->user()['portal']==='staff'&&$this->register->context->policy->has($grant);}
    public function restricted():bool{return $this->register->context->restricted();}
    public function session():array{$id=$this->register->context->current();return ['session_ref'=>$id?$this->ref('session',$id):null,'session_label'=>$id?DB::table('academic_sessions')->where('id',$id)->value('session'):null,'now'=>$this->now()->toIso8601String(),'local_now'=>$this->now()->setTimezone($this->zone())->format('Y-m-d\TH:i')];}
    public function checkSession(mixed $ref):int{$id=$this->resolve('session',$ref);abort_unless($id===$this->register->context->required(),409,'Academic session changed. Reload and retry.');return $id;}
    public function now():CarbonImmutable{return CarbonImmutable::now('UTC');}
    public function zone():string{$zone=DB::table('sch_settings')->orderBy('id')->value('timezone');return in_array($zone,timezone_identifiers_list(),true)?$zone:config('app.timezone','UTC');}
    public function localTime(?string $date):?CarbonImmutable{return $date?CarbonImmutable::parse($date,$this->zone())->utc():null;}
    public function plain(?string $text):string{return trim(html_entity_decode(strip_tags(preg_replace('/<br\s*\/?>|<\/p>|<\/div>/i',"\n",$text??'')),ENT_QUOTES|ENT_HTML5,'UTF-8'));}
    public function classes():array{
        $q=DB::table('classes')->when($this->restricted(),fn($q)=>$q->whereIn('id',$this->register->context->pairs()->select('cs.class_id')));
        return $q->orderBy('class')->get(['id','class'])->map(fn($c)=>['ref'=>$this->ref('class',$c->id),'name'=>$c->class])->all();
    }
    public function pairs():array{return $this->register->pairs()->orderBy('c.class')->orderBy('sec.section')->get(['cs.id','cs.class_id','cs.section_id','c.class','sec.section'])->map(fn($p)=>['ref'=>$this->ref('pair',$p->id),'class_ref'=>$this->ref('class',$p->class_id),'section_ref'=>$this->ref('section',$p->section_id),'class'=>$p->class,'section'=>$p->section])->all();}
    public function subjects():array{return DB::table('subjects')->orderBy('name')->get(['id','name','code'])->map(fn($s)=>['ref'=>$this->ref('subject',$s->id),'name'=>$s->name.($s->code?' · '.$s->code:'')])->all();}
    public function scopeExam(int $id):object{return DB::table('onlineexam')->where('session_id',$this->register->context->required())->where('id',$id)->firstOrFail();}
    public function examRef(mixed $ref):object{return $this->scopeExam($this->resolve('exam',$ref));}
    public function questionQuery(){
        $q=DB::table('questions as q');
        if($this->restricted()){
            $q->whereExists(fn($s)=>$s->selectRaw('1')->fromSub($this->register->context->pairs()->select('cs.class_id','cs.section_id'),'scope')->whereColumn('scope.class_id','q.class_id')->where(fn($x)=>$x->whereNull('q.section_id')->orWhereColumn('scope.section_id','q.section_id')));
        }
        if($this->register->context->teacher()&&(string)DB::table('sch_settings')->value('my_question')==='1')$q->where('q.staff_id',request()->user()->staff_id);
        return $q;
    }
    public function studentAssignments(int $exam){
        return DB::table('onlineexam_students as a')->where('a.onlineexam_id',$exam)
            ->whereIn('a.student_session_id',$this->register->sessionRecords()->select('e.id'));
    }
    public function actions(string $grant):array{$this->authorize($grant.'.view');return array_values(array_filter(['add','edit','delete'],fn($a)=>$this->allow($grant.'.'.$a)));}
    public function ready():bool{return \Illuminate\Support\Facades\Schema::hasTable('onlineexam_attempt_states');}
    public function requireReady():void{abort_unless($this->ready(),503,'Online examination attempt storage is not initialized. Apply the online exam migration.');}
}

