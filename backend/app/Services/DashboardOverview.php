<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Permission-scoped dashboard projections of the existing Smart School records. */
class DashboardOverview
{
    public function __construct(private StudentRegister $register, private FeeLedger $ledger) {}

    private function has(string $widget): bool
    {
        return $this->register->context->policy->has($widget.'.view');
    }

    private function enabled(string $group): bool
    {
        return DB::table('permission_group')->where('short_code',$group)->where('is_active',1)->exists();
    }

    private function cash(string $kind, string $from, string $to): array
    {
        $income = $kind === 'income';
        $table = $income ? 'income' : 'expenses';
        $head = $income ? 'income_head' : 'expense_head';
        $fk = $income ? 'income_head_id' : 'exp_head_id';
        $name = $income ? 'income_category' : 'exp_category';
        $daily = $heads = [];
        $skipped = 0;
        foreach (DB::table($table.' as t')->leftJoin($head.' as h','h.id','=','t.'.$fk)->where('t.is_deleted','no')
            ->whereBetween('t.date',[$from,$to])->select('t.date','t.amount','h.'.$name.' as head')->cursor() as $row) {
            try { $cents = FeeLedger::cents($row->amount); }
            catch (ValidationException) { $skipped++; continue; }
            $date = (string)$row->date;
            $daily[$date] = ($daily[$date] ?? 0) + $cents;
            $label = trim((string)$row->head) ?: 'Uncategorized';
            $heads[$date][$label] = ($heads[$date][$label] ?? 0) + $cents;
        }
        return compact('daily','heads','skipped');
    }

    private function chart(array $fees,array $expenses,CarbonImmutable $start,CarbonImmutable $end,bool $monthly,bool $feeEnabled,bool $expenseEnabled): array
    {
        $rows = [];
        for ($day=$start; $day->lte($end); $day=$monthly ? $day->addMonthNoOverflow() : $day->addDay()) {
            $a=$day->toDateString(); $b=$monthly ? $day->endOfMonth()->toDateString() : $a;
            $point=['date'=>$monthly?$day->format('Y-m'):$a,'label'=>$monthly?$day->format('M y'):$day->format('d')];
            if ($feeEnabled) $point['fees']=FeeLedger::money($this->sumRange($fees,$a,$b));
            if ($expenseEnabled) $point['expenses']=FeeLedger::money($this->sumRange($expenses,$a,$b));
            $rows[]=$point;
        }
        return $rows;
    }

    private function sumRange(array $daily,string $a,string $b): int
    {
        $sum=0;
        foreach($daily as $date=>$cents) if($date >= $a && $date <= $b) $sum += $cents;
        return $sum;
    }

    private function heads(array $cash,string $a,string $b): array
    {
        $groups=[];
        foreach($cash['heads'] as $date=>$heads) if($date >= $a && $date <= $b)
            foreach($heads as $name=>$cents) $groups[$name]=($groups[$name]??0)+$cents;
        arsort($groups);
        return array_map(fn($name,$value)=>['name'=>(string)$name,'amount'=>FeeLedger::money($value)],array_keys($groups),array_values($groups));
    }

    public function read(Request $request): array
    {
        $data=$request->validate(['month'=>['nullable','regex:/^(19[0-9]{2}|20[0-9]{2}|21[0-9]{2}|2200)-(0[1-9]|1[0-2])$/D']]);
        $ctx=$this->register->context;
        $school=DB::table('sch_settings')->orderBy('id')->first(['name','currency','currency_symbol','timezone','start_month']);
        $zone=(string)($school->timezone??config('app.timezone','UTC'));
        if(!in_array($zone,timezone_identifiers_list(),true))$zone=config('app.timezone','UTC');
        $today=CarbonImmutable::today($zone);
        $month=isset($data['month'])?CarbonImmutable::createFromFormat('!Y-m',$data['month'],$zone):$today->startOfMonth();
        $a=$month->toDateString();$b=$month->endOfMonth()->toDateString();
        $session=$ctx->current();
        $label=$session?DB::table('academic_sessions')->where('id',$session)->value('session'):null;
        $result=['has_session'=>!!$session,'session_label'=>$label,'date'=>$today->toDateString(),'month'=>$month->format('Y-m'),
            'month_label'=>$month->format('F Y'),'currency'=>$school->currency??'','currency_symbol'=>$school->currency_symbol??'','metrics'=>[],'progress'=>[],'breakdowns'=>[],'charts'=>[]];
        if ($ctx->policy->user()['portal'] !== 'staff') {
            return $result + app(PortalDashboardSettings::class)->overview($session, $today->toDateString());
        }
        if (!$session) return $result;
        $metric=function(string $key,string $label,$value,string $caption,string $kind='count')use(&$result){
            $result['metrics'][]=compact('key','label','value','caption','kind');
        };
        $progress=function(string $key,string $label,int $value,int $total,string $caption)use(&$result){
            $result['progress'][]=compact('key','label','value','total','caption');
        };
        $breakdown=function(string $key,string $title,array $rows)use(&$result){
            $result['breakdowns'][$key]=['title'=>$title,'rows'=>array_map(fn($name,$value)=>['label'=>(string)$name,'value'=>(int)$value],array_keys($rows),array_values($rows))];
        };
        $monthChart=$this->has('fees_collection_and_expense_monthly_chart');
        $yearChart=$this->has('fees_collection_and_expense_yearly_chart');
        $feesEnabled=$this->enabled('fees_collection');
        $expenseEnabled=$this->enabled('expense');
        $receipt=$feesEnabled&&($this->has('Monthly fees_collection_widget')||$monthChart||$yearChart);
        $due=$feesEnabled&&($this->has('fees_awaiting_payment_widegts')||$this->has('fees_overview_widegts'));
        $expense=$expenseEnabled&&($this->has('monthly_expense_widget')||$this->has('expense_donut_graph')||$monthChart||$yearChart);
        $income=$this->enabled('income')&&$this->has('income_donut_graph');
        $sessionStart=$sessionEnd=null;
        if(preg_match('/^(\d{4})-(\d{2}|\d{4})$/D',(string)$label,$m)){
            $year=(int)$m[1];$startMonth=max(1,min(12,(int)(($school->start_month??1)?:1)));
            if($year>=1900&&$year<=2200){$sessionStart=CarbonImmutable::create($year,$startMonth,1,0,0,0,$zone);$sessionEnd=$sessionStart->addYear()->subDay();}
        }
        $from=$sessionStart?min($a,$sessionStart->toDateString()):$a;
        $to=$sessionEnd?max($b,$sessionEnd->toDateString()):$b;
        $fee=$receipt||$due?$this->ledger->dashboardTotals($from,$to,$a,$b,$receipt,$due):['daily'=>[],'status'=>[],'skipped'=>0];
        $exp=$expense?$this->cash('expense',$from,$to):['daily'=>[],'heads'=>[],'skipped'=>0];
        $inc=$income?$this->cash('income',$a,$b):['daily'=>[],'heads'=>[],'skipped'=>0];
        if($feesEnabled && $this->has('Monthly fees_collection_widget'))$metric('monthly_fees','Monthly fees collection',FeeLedger::money($this->sumRange($fee['daily'],$a,$b)),'Principal + fines, selected session','money');
        if($expenseEnabled && $this->has('monthly_expense_widget'))$metric('monthly_expenses','Monthly expenses',FeeLedger::money($this->sumRange($exp['daily'],$a,$b)),'Recorded expenses, selected month','money');
        if($income)$result['charts']['income_heads']=$this->heads($inc,$a,$b);
        if($expenseEnabled&&$this->has('expense_donut_graph'))$result['charts']['expense_heads']=$this->heads($exp,$a,$b);
        if($monthChart&&($feesEnabled||$expenseEnabled))$result['charts']['daily']=$this->chart($fee['daily'],$exp['daily'],$month,$month->endOfMonth(),false,$feesEnabled,$expenseEnabled);
        if($yearChart&&$sessionStart&&$sessionEnd&&($feesEnabled||$expenseEnabled))$result['charts']['session']=$this->chart($fee['daily'],$exp['daily'],$sessionStart,$sessionEnd,true,$feesEnabled,$expenseEnabled);
        if($due){
            if($this->has('fees_awaiting_payment_widegts'))$progress('fees_awaiting','Fees awaiting payment',$fee['status']['paid'],array_sum($fee['status']),'Paid scheduled charges / all due this month');
            if($this->has('fees_overview_widegts'))$breakdown('fees','Fees overview',array_combine(['Paid','Partial','Unpaid'],array_values($fee['status'])));
        }
        $warning=$fee['skipped']+$exp['skipped']+$inc['skipped'];
        if($warning)$result['data_warning']=$warning.' inconsistent ledger record(s) excluded. Reconcile before relying on financial totals.';
        $enrollment=(int)$this->register->enrolled()->count('e.id');
        $headCount=(int)$this->register->enrolled()->distinct()->count('s.id');
        if($this->has('student_count_widget'))$metric('students','Student enrollments',$enrollment,'Active enrollments in selected session');
        if($this->has('student_head_count_widget'))$metric('head_count','Student head count',$headCount,'Distinct active students');
        if($this->has('staff_role_count_widget')){
            $roles=DB::table('roles as r')->leftJoin('staff_roles as sr','r.id','=','sr.role_id')->leftJoin('staff as s',fn($j)=>$j->on('s.id','=','sr.staff_id')->where('s.is_active',1))->groupBy('r.id','r.name')->select('r.name')->selectRaw('count(distinct s.id) as total')->orderBy('r.name')->get();
            foreach($roles as $r)$result['metrics'][]=['key'=>'role:'.$r->name,'label'=>$r->name,'value'=>(int)$r->total,'caption'=>'Active staff role','kind'=>'count'];
        }
        if($this->has('today_attendance_widegts')||$this->has('student_present_today_widegts')||$ctx->policy->has('student_attendance.view')){
            $attendance=$this->register->enrolled()->join('student_attendences as a','a.student_session_id','=','e.id')->join('attendence_type as t','t.id','=','a.attendence_type_id')->whereDate('a.date',$today->toDateString())->groupBy('t.type')->select('t.type')->selectRaw('count(distinct e.id) as total')->get();
            if($this->has('today_attendance_widegts')||$ctx->policy->has('student_attendance.view'))$result['attendance']=$attendance;
            if($this->has('student_present_today_widegts')){
                $present=$this->register->enrolled()->join('student_attendences as a','a.student_session_id','=','e.id')->join('attendence_type as t','t.id','=','a.attendence_type_id')->whereDate('a.date',$today->toDateString())->whereIn('t.type',['Present','Late','Late With Excuse','Half Day','Half day'])->distinct()->count('e.id');
                $progress('student_present','Students present today',(int)$present,$enrollment,'Present, late and half-day enrollments');
            }
        }
        if($this->has('staff_present_today_widegts')){
            $total=DB::table('staff')->where('is_active',1)->count();
            $present=DB::table('staff_attendance as a')->join('staff as s','s.id','=','a.staff_id')->where('s.is_active',1)->whereDate('a.date',$today->toDateString())->whereIn('a.staff_attendance_type_id',[1,2,4])->distinct()->count('a.staff_id');
            $progress('staff_present','Staff present today',(int)$present,(int)$total,'Present, late and half-day staff');
        }
        if($this->has('staff_approved_leave_widegts')){
            $q=DB::table('staff_leave_request as l')->join('staff as s','s.id','=','l.staff_id')->where('s.is_active',1)->where('l.session_id',$session)->whereBetween('l.leave_from',[$a,$b]);
            $progress('staff_leave','Staff approved leave',(clone $q)->where('l.status','approved')->count(),$q->count(),'Approved requests starting in selected month');
        }
        if($this->has('student_approved_leave_widegts')){
            $q=$this->register->enrolled()->join('student_applyleave as l','l.student_session_id','=','e.id')->whereBetween('l.from_date',[$a,$b]);
            $progress('student_leave','Student approved leave',(clone $q)->where('l.status',1)->count(),$q->count(),'Approved requests starting in selected month');
        }
        if($this->enabled('front_office')&&($this->has('conveted_leads_widegts')||$this->has('enquiry_overview_widegts'))){
            $q=DB::table('enquiry')->whereBetween('date',[$a,$b]);
            if($ctx->restricted())$q->whereIn('class_id',$ctx->pairs()->select('cs.class_id'));
            $counts=array_fill_keys(['active','won','passive','lost','dead'],0);
            foreach((clone $q)->groupBy('status')->select('status')->selectRaw('count(*) as total')->get() as $r)if(isset($counts[$r->status]))$counts[$r->status]=(int)$r->total;
            if($this->has('conveted_leads_widegts'))$progress('converted','Converted leads',$counts['won'],(int)$q->count(),'Won admission enquiries / all this month');
            if($this->has('enquiry_overview_widegts'))$breakdown('enquiries','Enquiry overview',array_combine(['Active','Won','Passive','Lost','Dead'],array_values($counts)));
        }
        if($this->enabled('library')&&$this->has('book_overview_widegts')){
            $books=DB::table('books')->whereBetween('postdate',[$a,$b]);
            $total=(int)(clone $books)->sum('qty');
            $issued=(int)DB::table('book_issues')->where('is_returned',0)->whereIn('book_id',(clone $books)->select('id'))->count();
            $issue=DB::table('book_issues')->whereBetween('duereturn_date',[$a,$b]);
            $result['library']=['total'=>$total,'issued'=>$issued,'available'=>max(0,$total-$issued),'due_for_return'=>(clone $issue)->where('is_returned',0)->count(),'returned'=>(clone $issue)->where('is_returned',1)->count()];
        }
        return $result;
    }
}
