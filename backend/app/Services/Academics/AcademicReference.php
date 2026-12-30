<?php
namespace App\Services\Academics;

/** Deterministic authenticated references allow independently fetched dropdowns and rows to compare.
 * Nonces are derived with a separate key from the complete kind/id plaintext.
 * Equality is intentionally visible, but the identifier and purpose are authenticated and encrypted.
 */
class AcademicReference
{
    private const FIELDS=[
        'class_id'=>'class','class_section_id'=>'pair','class_section_ids'=>'pair','pair_id'=>'pair',
        'section_id'=>'section','section_ids'=>'section','subject_id'=>'subject','subject_ids'=>'subject',
        'staff_id'=>'teacher','staff_ids'=>'teacher','subject_group_id'=>'group','subject_group_subject_id'=>'course',
        'session_id'=>'session','target_session_id'=>'session','target_class_section_id'=>'pair','student_id'=>'student',
        'enrollment_id'=>'enrollment','category_id'=>'category','assignment'=>'membership',
    ];
    private const MODULES=['sessions'=>'session','classes'=>'class','sections'=>'section','class-sections'=>'pair','subjects'=>'subject','subject-groups'=>'group','group-assignments'=>'group-assignment','class-teachers'=>'class-teacher','timetable'=>'period','teacher-timetable'=>'period','timings'=>'timing','promotions'=>'enrollment'];
    private function key(string $info):string{return hash_hkdf('sha256',(string)config('app.key'),32,'school-academic-refs-v1:'.$info);}
    public function make(string $kind,int $id):string{
        $plain=$kind.':'.$id;$nonce=substr(hash_hmac('sha256',$plain,$this->key('nonce'),true),0,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return rtrim(strtr(base64_encode($nonce.sodium_crypto_secretbox($plain,$nonce,$this->key('box'))),'+/','-_'),'=');
    }
    public function resolve(string $kind,mixed $ref):int{
        abort_unless(is_string($ref)&&strlen($ref)<=250&&preg_match('/^[A-Za-z0-9_-]+$/D',$ref),404);
        $bytes=base64_decode(strtr($ref,'-_','+/'),true);abort_unless($bytes&&strlen($bytes)>SODIUM_CRYPTO_SECRETBOX_NONCEBYTES+SODIUM_CRYPTO_SECRETBOX_MACBYTES,404);
        $nonce=substr($bytes,0,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);$text=sodium_crypto_secretbox_open(substr($bytes,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),$nonce,$this->key('box'));
        abort_unless(is_string($text)&&preg_match('/^'.preg_quote($kind,'/').':([1-9][0-9]{0,14})$/D',$text,$m),404);
        abort_unless(hash_equals($this->make($kind,(int)$m[1]),$ref),404);return (int)$m[1];
    }
    public function kind(string $module):string{abort_unless(isset(self::MODULES[$module]),404);return self::MODULES[$module];}
    private function refName(string $name):string{return match($name){'assignment'=>'assignment_ref',default=>str_ends_with($name,'_ids')?substr($name,0,-4).'_refs':substr($name,0,-3).'_ref'};}
    public function output(array|object $data,string $kind):array{
        $out=[];foreach((array)$data as $key=>$value){
            if($key==='id'){$out['ref']=$this->make($kind,(int)$value);continue;}
            if(isset(self::FIELDS[$key])){$name=$this->refName($key);$k=self::FIELDS[$key];$out[$name]=is_array($value)?array_map(fn($id)=>$this->make($k,(int)$id),$value):($value?$this->make($k,(int)$value):null);continue;}
            // Database metadata and unrecognized foreign keys never leave this workspace.
            if(str_ends_with($key,'_id')||str_ends_with($key,'_ids')||in_array($key,['created_at','updated_at'],true))continue;
            if(in_array($key,['start_time','end_time','time'],true)&&is_string($value))$value=substr($value,0,5);
            $out[$key]=$value;
        }return $out;
    }
    public function input(array $data,string $kind):array{
        if(array_key_exists('id',$data))abort(404);
        if(array_key_exists('ref',$data)){$data['id']=$this->resolve($kind,$data['ref']);unset($data['ref']);}
        foreach(self::FIELDS as $key=>$k){
            abort_if(array_key_exists($key,$data),404);
            $name=$this->refName($key);
            if(!array_key_exists($name,$data))continue;
            $v=$data[$name];
            if(str_ends_with($key,'_ids')){abort_unless(is_array($v),422);$v=array_map(fn($ref)=>$this->resolve($k,$ref),$v);}
            else $v=$v===null?null:$this->resolve($k,$v);
            $data[$key]=$v;unset($data[$name]);
        }
        if(isset($data['rows'])){abort_unless(is_array($data['rows']),422);$data['rows']=array_map(fn($row)=>is_array($row)?$this->input($row,$kind):abort(422),$data['rows']);}
        if(isset($data['decisions'])){abort_unless(is_array($data['decisions']),422);$data['decisions']=array_map(fn($row)=>is_array($row)?$this->input($row,'enrollment'):abort(422),$data['decisions']);}
        if(isset($data['changes'])){abort_unless(is_array($data['changes']),422);$data['changes']=array_map(fn($row)=>is_array($row)?$this->input($row,'enrollment'):abort(422),$data['changes']);}
        return $data;
    }
    public function context(array $data):array{
        foreach(['current','default'] as $key)$data[$key]=$data[$key]?$this->make('session',$data[$key]):null;
        $data['sessions']=collect($data['sessions'])->map(fn($row)=>$this->output($row,'session'))->all();return $data;
    }
    public function options(array $data):array{
        $data['context']=$this->context($data['context']);
        foreach(['sections'=>'section','classes'=>'class','pairs'=>'pair','targets'=>'session','subjects'=>'subject','groups'=>'group','teachers'=>'teacher','courses'=>'course','categories'=>'category'] as $key=>$kind){
            if(!isset($data[$key]))continue;
            $data[$key]=collect($data[$key])->map(function($row)use($kind){$row=(array)$row;if(isset($row['pair'])){$row['pair_ref']=$this->make('pair',$row['pair']);unset($row['pair']);}return $this->output($row,$kind);})->values()->all();
        }return $data;
    }
    public function response(array $data,string $kind):array{
        if(isset($data['id'])){$data['ref']=$this->make($kind,$data['id']);unset($data['id']);}
        if(isset($data['ids'])){$data['refs']=array_map(fn($id)=>$this->make($kind,$id),$data['ids']);unset($data['ids']);}return $data;
    }
}



