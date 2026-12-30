<?php

namespace App\Services;

use Dompdf\Dompdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ExamDocuments
{
    public function __construct(private ExaminationWorkspace $workspace) {}

    public function spec(string $kind): array
    {
        $base=['template'=>'Template name','heading'=>'Heading','title'=>'Title','school_name'=>'School name','exam_name'=>'Exam name','exam_center'=>'Exam center','content_footer'=>'Footer content'];
        $flags=['is_name'=>'Student name','is_father_name'=>'Father name','is_mother_name'=>'Mother name','is_dob'=>'Date of birth','is_admission_no'=>'Admission number','is_roll_no'=>'Roll number','is_photo'=>'Student photo','is_class'=>'Class','is_section'=>'Section'];
        $images=['left_logo'=>'Left logo','right_logo'=>'Right logo','background_img'=>'Background image'];
        return match($kind){
            'admitcard'=>['table'=>'template_admitcards','grant'=>'design_admit_card','fields'=>$base,'flags'=>$flags+['is_address'=>'Address','is_gender'=>'Gender','is_active'=>'Active admit card'],'images'=>$images+['sign'=>'Signature']],
            'marksheet'=>['table'=>'template_marksheets','grant'=>'design_marksheet','fields'=>$base+['content'=>'Content','date'=>'Date'],'flags'=>$flags+['exam_session'=>'Academic session','is_division'=>'Division','is_rank'=>'Rank','is_teacher_remark'=>'Teacher remark','is_customfield'=>'Custom fields'],'images'=>$images+['header_image'=>'Header image','left_sign'=>'Left signature','middle_sign'=>'Middle signature','right_sign'=>'Right signature']],
            default=>abort(404)
        };
    }

    private function actions(string $kind): array
    {
        $s=$this->spec($kind);$g=$s['grant'];
        $this->workspace->authorize($g.'.view');
        if($this->workspace->service->register->context->restricted())return [];
        return array_values(array_filter(['add','edit','delete'],fn($a)=>$this->workspace->service->allow($g.'.'.$a)));
    }

    private function safeRow(string $kind,object $row): array
    {
        $s=$this->spec($kind);$fields=array_keys($s['fields']+$s['flags']);
        $data=array_intersect_key((array)$row,array_flip($fields));
        $data['ref']=$this->workspace->ref('template-'.$kind,$row->id);
        $data['images']=array_map(fn($v)=>!empty($v),array_intersect_key((array)$row,$s['images']));
        return $data;
    }

    public function index(Request $r,string $kind): array
    {
        $a=$this->actions($kind);$s=$this->spec($kind);
        $f=$r->validate(['q'=>'nullable|string|max:150','page'=>'nullable|integer|min:1|max:100000']);
        $q=DB::table($s['table'])->when(!empty($f['q']),fn($q)=>$q->where('template','like','%'.$f['q'].'%'));
        $total=$q->count();$last=max(1,(int)ceil($total/20));$page=min($f['page']??1,$last);
        return ['rows'=>$q->orderByDesc('id')->forPage($page,20)->get()->map(fn($row)=>$this->safeRow($kind,$row))->all(),'actions'=>$a,'fields'=>$s['fields'],'flags'=>$s['flags'],'images'=>$s['images'],'total'=>$total,'page'=>$page,'last_page'=>$last];
    }

    public function choices(string $kind): array
    {
        $this->workspace->authorize($kind==='admitcard'?'print_admit_card.view':'print_marksheet.view');
        $s=$this->spec($kind);$rows=DB::table($s['table'])->when($kind==='admitcard',fn($q)=>$q->where('is_active',1))->orderBy('template')->get(['id','template']);
        return $rows->map(fn($x)=>['ref'=>$this->workspace->ref('template-'.$kind,$x->id),'name'=>$x->template])->all();
    }

    private function find(string $kind,mixed $ref): object
    {
        return DB::table($this->spec($kind)['table'])->where('id',$this->workspace->resolve('template-'.$kind,$ref))->firstOrFail();
    }

    public function save(Request $r,string $kind,bool $delete=false): array
    {
        $s=$this->spec($kind);$id=$r->query('ref')?$this->workspace->resolve('template-'.$kind,$r->query('ref')):null;
        if($delete||$r->isMethod('PATCH'))abort_unless($id,404);
        $action=$delete?'delete':($id?'edit':'add');
        abort_unless(in_array($action,$this->actions($kind),true),403);
        if($delete)$r->validate(['confirmed'=>'accepted']);
        $rules=[];
        foreach($s['fields'] as $name=>$label)$rules[$name]=$name==='template'?'required|string|max:200':($name==='date'?'nullable|date_format:Y-m-d':(in_array($name,['school_name','exam_name','exam_center'],true)?'nullable|string|max:200':'nullable|string|max:3000'));
        foreach($s['flags'] as $name=>$label)$rules[$name]='nullable|in:0,1';
        foreach($s['images'] as $name=>$label)$rules[$name]='nullable|file|mimes:jpg,jpeg,png,gif|max:1536';
        $input=$delete?[]:$r->validate($rules);
        $paths=[];
        try{
            return DB::transaction(function()use($r,$kind,$s,$id,$input,$action,$delete,&$paths){
                $this->workspace->service->register->context->lock();
                $old=$id?DB::table($s['table'])->where('id',$id)->lockForUpdate()->firstOrFail():null;
                if($delete){
                    DB::table($s['table'])->where('id',$id)->delete();
                    $this->workspace->service->register->context->audit('delete',$s['table'],$id);
                    return ['message'=>'Template deleted'];
                }
                $data=array_intersect_key($input,$s['fields']);
                foreach($s['flags'] as $name=>$label)$data[$name]=(int)($input[$name]??$old?->$name??0);
                $this->workspace->service->ensure(!DB::table($s['table'])->where('template',$data['template'])->when($id,fn($q)=>$q->where('id','!=',$id))->exists(),'Template name is already in use.');
                foreach($s['images'] as $name=>$label){
                    if(!$r->hasFile($name))continue;
                    $file=$r->file($name);$mime=$file->getMimeType();$ext=match($mime){'image/jpeg'=>'jpg','image/png'=>'png','image/gif'=>'gif',default=>null};
                    $info=@getimagesize($file->getRealPath());
                    $this->workspace->service->ensure($ext!==null&&$info!==false&&$info[0]*$info[1]<=12000000,'Choose a JPEG, PNG or GIF image up to 1.5 MB and 12 megapixels.');
                    $path=$file->storeAs('exam-templates',Str::uuid().'.'.$ext,'local');
                    $this->workspace->service->ensure(is_string($path),'Unable to save image.');
                    $paths[]=$path;$data[$name]=$path;
                }
                if($kind==='admitcard'&&!empty($data['is_active']))DB::table($s['table'])->when($id,fn($q)=>$q->where('id','!=',$id))->update(['is_active'=>0]);
                if($old)DB::table($s['table'])->where('id',$id)->update($data);
                else $id=DB::table($s['table'])->insertGetId($data);
                $this->workspace->service->register->context->audit($action,$s['table'],$id);
                return ['message'=>'Template saved','ref'=>$this->workspace->ref('template-'.$kind,$id)];
            });
        }catch(\Throwable $e){foreach($paths as $path)Storage::disk('local')->delete($path);throw $e;}
    }

    // Legacy filenames are read from their exact local uploads folder only.
    // New template images are private and never exposed as URLs or filesystem paths.
    public function image(?string $value,string $kind): ?string
    {
        if(!$value)return null;
        if(preg_match('#^exam-templates/[0-9a-f-]+\.(jpg|png|gif)$#D',$value)){
            $folder=realpath(Storage::disk('local')->path('exam-templates'));
        }elseif($kind==='student'&&preg_match('#^student-information/photos/[A-Za-z0-9._-]+$#D',$value)){
            $folder=realpath(Storage::disk('local')->path('student-information/photos'));
        }elseif(preg_match('/^[A-Za-z0-9._-]+$/D',$value)){
            $folder=realpath(base_path('../smart_school_src/uploads/'.match($kind){'admitcard'=>'admit_card','marksheet'=>'marksheet','student'=>'student_images'}));
        }elseif($kind==='student'&&preg_match('#^uploads/student_images/([A-Za-z0-9._-]+)$#D',$value)){
            $folder=realpath(base_path('../smart_school_src/uploads/student_images'));
        }else return null;
        $file=$folder?realpath($folder.DIRECTORY_SEPARATOR.basename($value)):false;
        if(!$file||dirname($file)!==$folder||!is_file($file)||!is_readable($file)||filesize($file)>1572864)return null;
        $mime=(new \finfo(FILEINFO_MIME_TYPE))->file($file);
        if(!in_array($mime,['image/jpeg','image/png','image/gif'],true))return null;
        $dimensions=@getimagesize($file);
        if(!$dimensions||$dimensions[0]*$dimensions[1]>12000000)return null;
        return 'data:'.$mime.';base64,'.base64_encode(file_get_contents($file));
    }

    private function render(string $kind,object $template,array $rows,bool $preview)
    {
        $images=[];
        foreach($this->spec($kind)['images'] as $field=>$label)$images[$field]=$this->image($template->$field??null,$kind);
        foreach($rows as &$row){
            if($kind==='marksheet'&&!empty($template->is_customfield)&&!$preview){
                $row['_custom']=DB::table('custom_field_values as cv')->join('custom_fields as cf','cf.id','=','cv.custom_field_id')->where('cf.belong_to','students')->where('cv.belong_table_id',$row['_student']['student_internal'])->orderBy('cf.weight')->get(['cf.name','cv.field_value'])->toArray();
            }
            $row['_student']['photo']=!empty($template->is_photo)&&!$preview?$this->image($row['_student']['photo']??null,'student'):null;
        }
        unset($row);
        $session=$this->workspace->context()['session_label'];
        $school=DB::table('sch_settings')->orderBy('id')->value('name');
        $pdf=new Dompdf(['isRemoteEnabled'=>false,'isPhpEnabled'=>false,'isJavascriptEnabled'=>false]);
        $pdf->setPaper('A4','portrait');
        $pdf->loadHtml(view('exports.exam-document',compact('kind','template','images','rows','school','session','preview'))->render(),'UTF-8');
        $pdf->render();
        return response($pdf->output(),200,['Content-Type'=>'application/pdf','Content-Disposition'=>'inline; filename="'.$kind.($preview?'-preview':'').'.pdf"','Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff']);
    }

    public function preview(Request $r,string $kind)
    {
        $this->actions($kind);$template=$this->find($kind,$r->query('ref'));
        $sample=['Exam'=>'Sample exam','Student'=>'Sample Student','Marks'=>'80 / 100','Percentage'=>80,'Grade'=>'A','Division'=>'First','Rank'=>1,'Result'=>'Pass','_remark'=>'Sample remark','_student'=>['name'=>'Sample Student','father'=>'Sample guardian','mother'=>'Sample guardian','dob'=>'2012-01-01','gender'=>'Female','address'=>'Sample address','admission'=>'ADM-SAMPLE','roll'=>1,'class'=>'Class 6','section'=>'A','photo'=>null],'_details'=>[['subject'=>'Sample subject','date'=>'2026-01-01','time'=>'09:00','duration'=>60,'room'=>'Room A','max_marks'=>100,'min_marks'=>35,'credit_hours'=>1,'marks'=>80,'note'=>'Sample note']]];
        return $this->render($kind,$template,[$sample],true);
    }

    public function print(Request $r,string $kind)
    {
        $this->workspace->authorize($kind==='admitcard'?'print_admit_card.view':'print_marksheet.view');
        $template=$this->find($kind,$r->query('template'));
        if($kind==='admitcard')abort_unless($template->is_active,422,'Select an active admit card template.');
        $exam=$this->workspace->resolve('exams',$r->query('exam'));
        $this->workspace->service->query('exams')->where('id',$exam)->firstOrFail();
        $v=$r->validate(['candidates'=>'required|array|min:1|max:30','candidates.*'=>'required|string|distinct|max:1024','session_ref'=>'required|string']);
        $this->workspace->checkSession($r);
        $ids=array_map(fn($ref)=>$this->workspace->resolve('candidates',$ref),$v['candidates']);
        $rows=array_values(array_filter($this->workspace->resultRows(['exam'=>$exam]),fn($row)=>in_array($this->workspace->resolve('candidates',$row['ref']),$ids,true)));
        abort_unless(count($rows)===count($ids),404);
        if($kind==='marksheet')foreach($rows as $row)abort_if($row['Result']==='Pending',422,'Complete all selected student marks before printing.');
        return $this->render($kind,$template,$rows,false);
    }
}
