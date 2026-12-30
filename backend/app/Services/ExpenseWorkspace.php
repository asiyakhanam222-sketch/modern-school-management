<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ExpenseWorkspace
{
    public function __construct(private FinanceService $finance) {}

    private const PERIODS = ['today','this_week','last_week','this_month','last_month','last_3_month','last_6_month','last_12_month','this_year','last_year','period'];
    private const MIME = [
        'pdf'=>['application/pdf'], 'jpg'=>['image/jpeg'], 'jpeg'=>['image/jpeg'], 'png'=>['image/png'], 'webp'=>['image/webp'],
        'gif'=>['image/gif'], 'txt'=>['text/plain'], 'doc'=>['application/msword','application/x-ole-storage','application/CDFV2'],
        'docx'=>['application/vnd.openxmlformats-officedocument.wordprocessingml.document','application/zip'],
        'xls'=>['application/vnd.ms-excel','application/x-ole-storage','application/CDFV2'],
        'xlsx'=>['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','application/zip'],
    ];

    // A reference is opaque, integrity-protected and purpose-bound. Legacy primary
    // keys stay internal to existing accounting relationships.
    private function ref(string $kind,int $id): string
    {
        return Crypt::encryptString($kind.':'.$id);
    }

    public function resolve(string $kind,mixed $reference): int
    {
        abort_unless(is_string($reference)&&strlen($reference)<=1024,404);
        try{$decoded=Crypt::decryptString($reference);}catch(DecryptException){abort(404);}
        abort_unless(preg_match('/^'.preg_quote($kind,'/').':([1-9][0-9]{0,9})$/D',$decoded,$match),404);
        return (int)$match[1];
    }

    private function headOptions(array $d=[]): array
    {
        return DB::table('expense_head')->where('is_deleted','no')->orderBy('exp_category')->get(['id','exp_category'])
            ->mapWithKeys(fn($h)=>[(int)$h->id=>['ref'=>(int)($d['head']??0)===(int)$h->id?$d['_head_ref']:$this->ref('expense-head',(int)$h->id),'exp_category'=>$h->exp_category]])->all();
    }

    private function school(): object
    {
        return DB::table('sch_settings')->orderBy('id')->first(['name','currency','currency_symbol','timezone']) ?? (object)['name'=>null,'currency'=>null,'currency_symbol'=>null,'timezone'=>null];
    }

    private function today(): CarbonImmutable
    {
        $zone=$this->school()->timezone ?? config('app.timezone','UTC');
        return CarbonImmutable::today(in_array($zone,timezone_identifiers_list(),true)?$zone:config('app.timezone','UTC'));
    }

    private function authorize(bool $search): void
    {
        $this->finance->register->authorize(($search?'search_expense':'expense').'.view');
    }

    private function filters(Request $request, bool $search): array
    {
        $this->authorize($search);
        $d=$request->validate([
            'q'=>'nullable|string|max:150','head'=>'nullable|string|max:1024',
            'period'=>'nullable|in:'.implode(',',self::PERIODS), 'from'=>'nullable|date_format:Y-m-d',
            'to'=>'nullable|date_format:Y-m-d','page'=>'nullable|integer|min:1|max:100000',
            'sort'=>'nullable|in:newest,date,name,amount_asc,amount_desc',
        ]);
        if(!empty($d['head'])){$d['_head_ref']=$d['head'];$d['head']=$this->resolve('expense-head',$d['head']);}
        $today=$this->today();
        $period=$d['period']??null;
        if($period&&$period!=='period'){
            [$a,$b]=match($period){
                'today'=>[$today,$today],
                'this_week'=>[$today->startOfWeek(),$today->endOfWeek()],
                'last_week'=>[$today->subWeek()->startOfWeek(),$today->subWeek()->endOfWeek()],
                'this_month'=>[$today->startOfMonth(),$today->endOfMonth()],
                'last_month'=>[$today->subMonthNoOverflow()->startOfMonth(),$today->subMonthNoOverflow()->endOfMonth()],
                'last_3_month'=>[$today->startOfMonth()->subMonths(2),$today->endOfMonth()],
                'last_6_month'=>[$today->startOfMonth()->subMonths(5),$today->endOfMonth()],
                'last_12_month'=>[$today->startOfMonth()->subMonths(11),$today->endOfMonth()],
                'this_year'=>[$today->startOfYear(),$today->endOfYear()],
                'last_year'=>[$today->subYear()->startOfYear(),$today->subYear()->endOfYear()],
            };
            $d['from']=$a->toDateString();$d['to']=$b->toDateString();
        }
        if($period==='period'){
            $this->finance->ensure(!empty($d['from'])&&!empty($d['to']),'Select both dates for the custom period.');
        }
        $this->finance->ensure(empty($d['from'])||empty($d['to'])||$d['from']<=$d['to'],'From date must not be after To date.');
        $d['_include_note']=!$search||$this->finance->allow('expense.view');
        return $d;
    }

    private function query(array $d)
    {
        $q=DB::table('expenses as i')->leftJoin('expense_head as h','h.id','=','i.exp_head_id')->where('i.is_deleted','no');
        if(!empty($d['head']))$q->where('i.exp_head_id',$d['head']);
        if(!empty($d['from']))$q->whereDate('i.date','>=',$d['from']);
        if(!empty($d['to']))$q->whereDate('i.date','<=',$d['to']);
        foreach(preg_split('/\s+/',trim($d['q']??''),-1,PREG_SPLIT_NO_EMPTY) as $term){
            $like='%'.$term.'%';
            $q->where(fn($w)=>$w->where('i.name','like',$like)->orWhere('i.invoice_no','like',$like)
                ->when($d['_include_note']??false,fn($w)=>$w->orWhere('i.note','like',$like))->orWhere('h.exp_category','like',$like)
                ->orWhere('i.date','like',$like)->orWhere('i.amount','like',$like));
        }
        return $q;
    }

    private function sorted($q,array $d)
    {
        $sort=$d['sort']??'newest';
        return match($sort){
            'date'=>$q->orderByDesc('i.date')->orderByDesc('i.id'),
            'name'=>$q->orderBy('i.name')->orderByDesc('i.id'),
            'amount_asc'=>$q->orderBy('i.amount')->orderByDesc('i.id'),
            'amount_desc'=>$q->orderByDesc('i.amount')->orderByDesc('i.id'),
            default=>$q->orderByDesc('i.id'),
        };
    }

    private function columns(): array
    {
        return ['i.id','i.name','i.exp_head_id','h.exp_category as head','i.invoice_no','i.date','i.amount','i.note','i.documents','i.updated_at'];
    }

    private function row(object $r,bool $canView,array $heads): array
    {
        $revision=$this->revision($r);
        return ['ref'=>$this->ref('expense',(int)$r->id),'name'=>$r->name,'head_ref'=>$heads[(int)$r->exp_head_id]['ref']??null,
            'head'=>$r->head,'invoice_no'=>$r->invoice_no,'date'=>$r->date,
            'amount'=>FeeLedger::money(FeeLedger::cents((string)($r->amount??0))),
            'note'=>$canView?$r->note:null,'has_attachment'=>$canView&&!empty($r->documents),
            'revision'=>$canView?$revision:null];
    }

    private function revision(object $r): string
    {
        return hash('sha256',json_encode([$r->id,$r->name,$r->exp_head_id,$r->date,$r->invoice_no,
            (string)$r->amount,$r->note,$r->documents,$r->updated_at],JSON_THROW_ON_ERROR));
    }

    private function matching(array $d,bool $search): bool
    {
        return !$search || !empty($d['period']) || !empty($d['q']) || !empty($d['head']) || !empty($d['from']) || !empty($d['to']);
    }

    public function index(Request $request,bool $search): array
    {
        $d=$this->filters($request,$search);
        $q=$this->query($d);
        if(!$this->matching($d,$search))$q->whereRaw('1=0');
        $total=number_format((float)(clone $q)->sum('i.amount'),2,'.','');
        $page=$this->sorted($q,$d)->paginate(20,$this->columns());
        $canView=$this->finance->allow('expense.view');
        $heads=$this->headOptions($d);
        return ['rows'=>$page->getCollection()->map(fn($r)=>$this->row($r,$canView,$heads))->values(),
            'total'=>$page->total(),'page'=>$page->currentPage(),'last_page'=>$page->lastPage(),
            'amount_total'=>$total,'school'=>$this->school(),'today'=>$this->today()->toDateString(),
            'heads'=>array_values($heads),
            'actions'=>$search?[]:$this->finance->actions('expenses'),'can_view_attachment'=>$canView,
            'from'=>$d['from']??null,'to'=>$d['to']??null];
    }

    public function save(Request $request,?int $id=null): array
    {
        $this->authorize(false);
        $this->finance->register->authorize($id?'expense.edit':'expense.add');
        $input=$request->validate([
            'head_ref'=>'required|string|max:1024','name'=>'required|string|max:50','invoice_no'=>'nullable|string|max:200',
            'date'=>'required|date_format:Y-m-d|before_or_equal:'.$this->today()->toDateString(),
            'amount'=>'required|numeric|gt:0|'.\App\Http\Requests\RecordRules::MONEY, 'note'=>'nullable|string|max:2000',
            'document'=>'nullable|file|max:5120','revision'=>$id?'required|string|size:64':'prohibited'
        ]);
        $input['exp_head_id']=$this->resolve('expense-head',$input['head_ref']);
        $newPath=null;
        try{
            return DB::transaction(function()use($input,$id,$request,&$newPath){
                $this->finance->register->context->lock();
                $old=$id?$this->query([])->where('i.id',$id)->lockForUpdate()->firstOrFail($this->columns()):null;
                if($old)abort_unless(hash_equals($this->revision($old),$input['revision']),409,'Expense record changed. Reload before saving.');
                if($request->hasFile('document')){
                    $file=$request->file('document');
                    $ext=strtolower($file->getClientOriginalExtension());
                    $mime=$file->getMimeType();
                    $valid=isset(self::MIME[$ext])&&in_array($mime,self::MIME[$ext],true);
                    $policy=DB::table('filetypes')->orderBy('id')->first();
                    if($policy&&$policy->file_extension&&$policy->file_mime){
                        $valid=$valid&&in_array($ext,array_map('trim',explode(',',strtolower($policy->file_extension))),true)
                            &&in_array($mime,array_map('trim',explode(',',strtolower($policy->file_mime))),true)
                            &&$file->getSize()<=(int)$policy->file_size;
                    }
                    $this->finance->ensure($valid&&$file->getSize()>0,'File type, extension or size is not allowed by the school.');
                    $newPath=$file->storeAs('expense',Str::uuid().'.'.$ext,'local');
                    $this->finance->ensure(is_string($newPath)&&$newPath!=='','Unable to save attachment.');
                }
                $values=array_intersect_key($input,$this->finance->spec('expenses')[2]);
                $result=$this->finance->write('expenses',$values,$id);
                if($newPath)DB::table('expenses')->where('id',$result['id'])->update(['documents'=>$newPath]);
                return ['ref'=>$this->ref('expense',(int)$result['id'])];
            });
        }catch(\Throwable $error){
            if(is_string($newPath)&&preg_match('#^expense/[0-9a-f-]+\.[a-z0-9]+$#D',$newPath))Storage::disk('local')->delete($newPath);
            throw $error;
        }
    }

    public function delete(Request $request,int $id): array
    {
        $this->authorize(false);
        $this->finance->register->authorize('expense.delete');
        $data=$request->validate(['revision'=>'required|string|size:64','confirmed'=>'required|accepted']);
        return DB::transaction(function()use($data,$id){
            $this->finance->register->context->lock();
            $old=$this->query([])->where('i.id',$id)->lockForUpdate()->firstOrFail($this->columns());
            abort_unless(hash_equals($this->revision($old),$data['revision']),409,'Expense changed. Reload before deleting.');
            $this->finance->write('expenses',[],$id,true);
            return ['message'=>'Expense archived.'];
        });
    }

    public function download(int $id)
    {
        $this->authorize(false);
        $row=$this->query([])->where('i.id',$id)->firstOrFail(['i.documents']);
        $value=(string)$row->documents;
        abort_if($value===''||str_contains($value,'..'),404);
        $ext=strtolower(pathinfo($value,PATHINFO_EXTENSION));
        abort_unless(isset(self::MIME[$ext]),404);
        if(preg_match('#^expense/[A-Za-z0-9._-]+$#D',$value)){
            $folder=realpath(Storage::disk('local')->path('expense'));
        } elseif(preg_match('/^[A-Za-z0-9._-]+$/D',$value)){
            $folder=realpath(base_path('../smart_school_src/uploads/school_expense'));
        } else abort(404);
        $file=$folder?realpath($folder.DIRECTORY_SEPARATOR.basename($value)):false;
        abort_unless($file&&dirname($file)===$folder&&is_file($file)&&is_readable($file),404);
        $mime=(new \finfo(FILEINFO_MIME_TYPE))->file($file);
        abort_unless(in_array($mime,self::MIME[$ext],true),404);
        return response()->download($file,basename($value),['X-Content-Type-Options'=>'nosniff','Cache-Control'=>'private, no-store']);
    }

    public function heads(Request $request): array
    {
        $actions=$this->finance->actions('expense-heads');
        $data=$request->validate(['q'=>'nullable|string|max:150','sort'=>'nullable|in:name,newest','page'=>'nullable|integer|min:1|max:100000']);
        $query=DB::table('expense_head')->where('is_deleted','no');
        if(!empty($data['q'])){
            $like='%'.$data['q'].'%';
            $query->where(fn($w)=>$w->where('exp_category','like',$like)->orWhere('description','like',$like));
        }
        if(($data['sort']??'name')==='newest')$query->orderByDesc('id');else $query->orderBy('exp_category')->orderBy('id');
        $page=$query->paginate(20,['id','exp_category','description']);
        return ['rows'=>$page->getCollection()->map(fn($h)=>['ref'=>$this->ref('expense-head',(int)$h->id),'exp_category'=>$h->exp_category,'description'=>$h->description])->values(),
            'total'=>$page->total(),'page'=>$page->currentPage(),'last_page'=>$page->lastPage(),'actions'=>$actions];
    }

    public function saveHead(Request $request,?int $id=null): array
    {
        $result=$this->finance->write('expense-heads',$request->only(['exp_category','description']),$id);
        return ['ref'=>$this->ref('expense-head',(int)$result['id'])];
    }

    public function deleteHead(int $id): array
    {
        $this->finance->write('expense-heads',[],$id,true);
        return ['message'=>'Expense head archived.'];
    }

    public function exportHeads(Request $request,string $format,ReportExport $export)
    {
        $this->finance->register->authorize('expense_head.view');
        $input=$request->validate(['q'=>'nullable|string|max:150','sort'=>'nullable|in:name,newest']);
        $q=DB::table('expense_head')->where('is_deleted','no');
        if(!empty($input['q'])){
            $like='%'.$input['q'].'%';
            $q->where(fn($w)=>$w->where('exp_category','like',$like)->orWhere('description','like',$like));
        }
        abort_if($q->count()>3000,422,'Search to narrow the list to at most 3000 rows.');
        if(($input['sort']??'name')==='newest')$q->orderByDesc('id');else $q->orderBy('exp_category')->orderBy('id');
        $rows=$q->get(['exp_category','description'])->map(fn($row)=>['Expense head'=>$row->exp_category,'Description'=>$row->description])->all();
        if($format==='csv')return $this->csv($rows,'expense-heads');
        return $export->download('expense-head-list',$format,['rows'=>$rows,'school'=>$this->school(),'totals'=>[]],[]);
    }

    private function csv(array $rows,string $name,?array $footer=null)
    {
        abort_if(!$rows,422,'No records in this report.');
        $stream=fopen('php://temp','w+');
        fputcsv($stream,array_keys($rows[0]),',','"','');
        foreach($rows as $row)fputcsv($stream,array_map(fn($v)=>is_string($v)&&preg_match('/^[\s]*[=+\-@\t\r]/',$v)?"'".$v:$v,$row),',','"','');
        if($footer)fputcsv($stream,$footer,',','"','');
        rewind($stream);$csv=stream_get_contents($stream);fclose($stream);
        return response($csv,200,['Content-Type'=>'text/csv; charset=UTF-8','Content-Disposition'=>'attachment; filename="'.$name.'.csv"','Cache-Control'=>'private, no-store']);
    }

    public function export(Request $request,bool $search,string $format,ReportExport $export)
    {
        $d=$this->filters($request,$search);
        $q=$this->query($d);
        abort_unless($this->matching($d,$search),422,'Choose a search filter first.');
        abort_if($q->count()>3000,422,'Narrow the date or keyword filters to export up to 3000 rows.');
        $records=$this->sorted($q,$d)->get($this->columns());
        $canView=$this->finance->allow('expense.view');
        $total=0;
        $rows=$records->map(function($r)use(&$total,$search,$canView){
            $total+=FeeLedger::cents((string)($r->amount??0));
            return ['Name'=>$r->name,'Invoice number'=>$r->invoice_no,'Expense head'=>$r->head,'Date'=>$r->date,
                'Amount'=>FeeLedger::money(FeeLedger::cents((string)($r->amount??0)))]+(!$search&&$canView?['Description'=>$r->note]:[]);
        })->all();
        if($format==='csv')return $this->csv($rows,'expense',['Total','','','',FeeLedger::money($total)]);
        return $export->download($search?'search-expense':'expense-list',$format,['rows'=>$rows,'school'=>$this->school(),
            'totals'=>['Total expense'=>FeeLedger::money($total)]],['from'=>$d['from']??null,'to'=>$d['to']??null]);
    }
}
