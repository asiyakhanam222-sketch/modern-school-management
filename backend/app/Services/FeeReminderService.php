<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FeeReminderService
{
    public function __construct(private StudentRegister $register) {}

    private function mayEdit(): bool
    {
        return !$this->register->context->restricted()
            && $this->register->context->policy->has('fees_reminder.edit');
    }

    private function mayPreview(): bool
    {
        $policy = $this->register->context->policy;
        return $policy->has('search_due_fees.view') || $policy->has('collect_fees.view');
    }

    public function school(): object
    {
        return DB::table('sch_settings')->orderBy('id')->first(['name', 'timezone', 'currency', 'currency_symbol']) ?? (object) [];
    }

    public function today(): string
    {
        $zone = $this->school()->timezone ?? config('app.timezone');
        if (!in_array($zone, timezone_identifiers_list(), true)) $zone = config('app.timezone', 'UTC');
        return CarbonImmutable::today($zone)->toDateString();
    }

    private function flag(mixed $value): bool
    {
        // Only the original enabled value (1) is accepted. Unknown legacy
        // strings such as "no" must never turn on a delivery preference.
        return $value === true || (string)$value === '1';
    }

    public function rules(): array
    {
        return DB::table('fees_reminder')->orderBy('id')->get(['id', 'reminder_type', 'day', 'is_active'])
            ->map(fn ($row) => ['id' => (int) $row->id, 'reminder_type' => $row->reminder_type,
                'day' => $row->day !== null && filter_var($row->day, FILTER_VALIDATE_INT) !== false ? (int) $row->day : null,
                'is_active' => $this->flag($row->is_active)])->all();
    }

    private function revision(array $rules): string
    {
        return hash('sha256', json_encode($rules, JSON_THROW_ON_ERROR));
    }

    public function template(): array
    {
        $row = DB::table('notification_setting')->where('type', 'fees_reminder')->orderBy('id')->first([
            'subject','template','is_mail','is_sms','is_whatsapp','is_notification','is_student_recipient','is_guardian_recipient',
        ]);
        return ['configured' => (bool) $row, 'subject' => (string) ($row->subject ?? ''), 'message' => (string) ($row->template ?? ''),
            'channels' => ['email' => $this->flag($row->is_mail ?? false), 'sms' => $this->flag($row->is_sms ?? false),
                'whatsapp' => $this->flag($row->is_whatsapp ?? false), 'portal' => $this->flag($row->is_notification ?? false)],
            'recipients' => ['student' => $this->flag($row->is_student_recipient ?? false), 'guardian' => $this->flag($row->is_guardian_recipient ?? false)]];
    }

    public function index(): array
    {
        $this->register->authorize('fees_reminder.view');
        $rules = $this->rules();
        $school = $this->school();
        return ['rules' => $rules, 'revision' => $this->revision($rules), 'can_edit' => $this->mayEdit(),
            'can_preview' => $this->mayPreview(), 'as_of' => $this->today(), 'template' => $this->template(),
            'currency' => $school->currency_symbol ?? $school->currency ?? '',
            'delivery_available' => app(FeeReminderDispatch::class)->state()['effective']];
    }

    public function initialize(): array
    {
        $this->register->authorize('fees_reminder.view');
        $this->register->authorize('fees_reminder.edit');
        abort_unless($this->mayEdit(), 403);
        return DB::transaction(function () {
            $context = $this->register->context;
            $context->lock();
            abort_if(DB::table('fees_reminder')->exists(), 409, 'Reminder rules already exist. Reload the settings.');
            foreach ([['before',2], ['before',5], ['after',2], ['after',5]] as [$type,$day]) {
                $id = DB::table('fees_reminder')->insertGetId(['reminder_type'=>$type,'day'=>$day,'is_active'=>0,'created_at'=>now(),'updated_at'=>now()]);
                $context->audit('create inactive default', 'fees_reminder', $id);
            }
            return $this->index();
        });
    }

    public function update(Request $request): array
    {
        $this->register->authorize('fees_reminder.view');
        $this->register->authorize('fees_reminder.edit');
        abort_unless($this->mayEdit(), 403);
        $input = $request->validate([
            'revision' => 'required|string|size:64',
            'rules' => 'required|array|min:1|max:100',
            'rules.*.id' => 'required|integer|distinct|min:1',
            'rules.*.day' => 'required|integer|min:0|max:3650',
            'rules.*.is_active' => 'required|boolean',
        ]);
        return DB::transaction(function () use ($input) {
            $context = $this->register->context;
            $context->lock();
            $existing = $this->rules();
            abort_unless(hash_equals($this->revision($existing), $input['revision']), 409, 'Reminder settings changed. Reload before saving.');
            $submitted = collect($input['rules'])->keyBy('id');
            $existingIds = array_column($existing, 'id');
            if (count($existing) !== $submitted->count() || array_diff($existingIds, $submitted->keys()->all())) {
                throw ValidationException::withMessages(['rules' => 'Submit every existing reminder rule. Reload the current settings.']);
            }
            foreach ($existing as $old) {
                $new = $submitted->get($old['id']);
                if (!in_array($old['reminder_type'], ['before','after'], true)) {
                    throw ValidationException::withMessages(['rules' => 'An unrecognized legacy reminder type must be reviewed before editing.']);
                }
                if ($old['day'] === (int) $new['day'] && $old['is_active'] === (bool) $new['is_active']) continue;
                DB::table('fees_reminder')->where('id', $old['id'])->update([
                    'day' => (int) $new['day'], 'is_active' => (bool) $new['is_active'] ? 1 : 0, 'updated_at' => now(),
                ]);
                $context->audit('update', 'fees_reminder', $old['id']);
            }
            return $this->index();
        });
    }

    private function enrolled(int $session, bool $schoolWide)
    {
        // Dispatch deliberately uses the school's standard session, not any staff
        // session-preview override and not an impersonated HTTP request.
        $query = $schoolWide
            ? DB::table('student_session as e')
                ->join('students as s','s.id','=','e.student_id')
                ->joinSub(DB::table('class_sections as cs')->join('classes as c','c.id','=','cs.class_id')
                    ->join('sections as sec','sec.id','=','cs.section_id')
                    ->select('cs.class_id','cs.section_id','c.class','sec.section')->distinct(),'p',
                    fn ($join) => $join->on('p.class_id','=','e.class_id')->on('p.section_id','=','e.section_id'))
                ->where('e.session_id',$session)->where('e.is_leave',0)->where('s.is_active','yes')
            : $this->register->enrolled();
        return $query->select(['e.id as enrollment', 's.id as student_id', 's.firstname', 's.middlename', 's.lastname', 's.admission_no', 'p.class', 'p.section']);
    }

    private function schoolCharges(array $dates, int $session, bool $schoolWide, ?string $key = null)
    {
        $parts = [];
        if ($key !== null && !preg_match('/^fee:(\d+):(\d+)$/D',$key,$parts)) return collect();
        return DB::table('student_fees_master as m')
            ->joinSub($this->enrolled($session,$schoolWide), 'a', 'a.enrollment', '=', 'm.student_session_id')
            ->join('fee_groups_feetype as f', 'f.fee_session_group_id', '=', 'm.fee_session_group_id')
            ->join('fee_groups as g', 'g.id', '=', 'f.fee_groups_id')
            ->join('feetype as t', 't.id', '=', 'f.feetype_id')
            ->leftJoin('student_fees_deposite as d', fn ($join) => $join->on('d.student_fees_master_id', '=', 'm.id')->on('d.fee_groups_feetype_id', '=', 'f.id'))
            ->where('f.session_id', $session)->whereIn('f.due_date', $dates)
            ->when($key !== null,fn($q)=>$q->whereIn('m.student_session_id',DB::table('student_fees_master')->where('id',(int)$parts[1])->select('student_session_id'))->where('f.id',(int)$parts[2]))
            ->get(['a.*','m.id as master','f.id as line','m.is_system','m.amount as custom_amount','f.amount','f.due_date',
                'g.name as group_name','t.type as fee_type','t.code as fee_code','d.id as deposit','d.amount_detail','d.student_transport_fee_id as conflict'])
            ->map(function ($row) {
                $row->key = 'fee:'.$row->master.':'.$row->line;
                $row->identity = 'fee:'.$row->enrollment.':'.$row->line;
                $row->category = 'fees';
                $row->charge = $row->is_system ? $row->custom_amount : $row->amount;
                return $row;
            });
    }

    private function transportCharges(array $dates, int $session, bool $schoolWide, ?string $key = null)
    {
        $parts = [];
        if ($key !== null && !preg_match('/^transport:(\d+)$/D',$key,$parts)) return collect();
        return DB::table('student_transport_fees as t')
            ->joinSub($this->enrolled($session,$schoolWide), 'a', 'a.enrollment', '=', 't.student_session_id')
            ->join('transport_feemaster as m', 'm.id', '=', 't.transport_feemaster_id')
            ->leftJoin('route_pickup_point as r', 'r.id', '=', 't.route_pickup_point_id')
            ->leftJoin('student_fees_deposite as d', 'd.student_transport_fee_id', '=', 't.id')
            ->where('m.session_id', $session)->whereIn('m.due_date', $dates)
            ->when($key !== null,fn($q)=>$q
                ->whereIn('m.id',DB::table('student_transport_fees')->where('id',(int)$parts[1])->select('transport_feemaster_id'))
                ->whereIn('a.student_id',DB::table('student_session as e2')->join('student_transport_fees as t2','t2.student_session_id','=','e2.id')->where('t2.id',(int)$parts[1])->select('e2.student_id')))
            ->get(['a.*','t.id as transport_id','m.id as month_id','r.session_id as pickup_session','r.fees as charge','m.due_date','m.month as fee_type','d.id as deposit','d.amount_detail','d.student_fees_master_id as conflict','d.fee_groups_feetype_id as conflict_line'])
            ->map(function ($row) use ($session) {
                $row->key = 'transport:'.$row->transport_id;
                $row->identity = 'transport:'.$row->student_id.':'.$row->month_id;
                if ((int) $row->pickup_session !== $session) $row->charge = null;
                $row->category = 'transport';
                $row->group_name = 'Transport';
                $row->fee_code = '-';
                return $row;
            });
    }

    private function paymentHold(object $row): ?string
    {
        $charge = $row->category==='fees'
            ? (object)['master'=>$row->master,'line'=>$row->line,'transport'=>null]
            : (object)['transport'=>$row->transport_id];
        if(FeeProcessingService::blocked($charge)) return 'online_payment_pending';
        $offline = DB::table('offline_fees_payments')->where('student_session_id',$row->enrollment)
            ->where(fn($q)=>$q->whereNull('is_active')->orWhereNotIn('is_active',['1','2'])
                ->orWhere(fn($approved)=>$approved->where('is_active','1')->where(fn($receipt)=>$receipt->whereNull('invoice_id')->orWhere('invoice_id',''))));
        if($row->category==='fees') $offline->where('student_fees_master_id',$row->master)->where('fee_groups_feetype_id',$row->line);
        else $offline->where('student_transport_fee_id',$row->transport_id);
        return $offline->exists() ? 'offline_payment_pending' : null;
    }

    private function balance(object $row): array
    {
        if ($row->charge === null || !empty($row->conflict) || !empty($row->conflict_line)) {
            throw ValidationException::withMessages(['amount' => 'The charge amount is missing or payment links conflict.']);
        }
        $charge = FeeLedger::cents($row->charge);
        $paid = $discount = 0;
        if ($row->deposit !== null) {
            $entries = json_decode((string) $row->amount_detail, true);
            if (!is_array($entries)) throw ValidationException::withMessages(['amount' => 'Unreadable payment ledger.']);
            foreach ($entries as $invoice => $entry) {
                if ((int) $invoice <= 0 || !is_array($entry) || !isset($entry['amount'], $entry['date'])) {
                    throw ValidationException::withMessages(['amount' => 'Invalid payment ledger.']);
                }
                if (isset($entry['voided_at'])) continue;
                $paid += FeeLedger::cents($entry['amount']);
                $discount += FeeLedger::cents($entry['amount_discount'] ?? 0);
            }
        }
        return [$charge, $paid, $discount, $charge - $paid - $discount];
    }

    /** Read-only reminder candidate calculation; it never sends messages. */
    public function preview(Request $request): array
    {
        $this->register->authorize('fees_reminder.view');
        abort_unless($this->mayPreview(), 403, 'Fee collection or fee dues permission is required to view student-level reminders.');
        $input = $request->validate(['as_of' => 'nullable|date_format:Y-m-d', 'page' => 'nullable|integer|min:1|max:100000']);
        $result = $this->calculate($input['as_of'] ?? $this->today(),$this->register->context->required(),false);
        $page = (int) ($input['page'] ?? 1);
        return array_replace($result,['page'=>$page,'rows'=>array_slice($result['rows'],($page-1)*25,25)]);
    }

    /** Internal use only: no student contact data is returned by the preview. */
    public function dispatchCandidates(string $reference, int $session, ?string $key = null): array
    {
        return $this->calculate($reference,$session,true,$key);
    }

    private function calculate(string $reference, int $session, bool $schoolWide, ?string $key = null): array
    {
        $asOf = CarbonImmutable::createFromFormat('!Y-m-d', $reference);
        $matchedDates = [];
        $skippedRules = 0;
        foreach ($this->rules() as $rule) {
            if (!$rule['is_active']) continue;
            if (!in_array($rule['reminder_type'], ['before','after'], true) || $rule['day'] === null || $rule['day'] < 0 || $rule['day'] > 3650) {
                $skippedRules++;
                continue;
            }
            $date = $asOf->addDays($rule['reminder_type'] === 'before' ? $rule['day'] : -$rule['day'])->toDateString();
            $matchedDates[$date][] = $rule;
        }
        $template = $this->template();
        $school = $this->school();
        $rows = [];
        $skipped = $totalDue = 0;
        $forwarded = [];
        if ($matchedDates) {
            $dates = array_keys($matchedDates);
            // Original transport cron used a hardcoded 2022 date. Compare the
            // real transport fee due date instead, using the same rule window.
            $charges = $this->schoolCharges($dates,$session,$schoolWide,$key)->concat($this->transportCharges($dates,$session,$schoolWide,$key))->groupBy('identity');
            foreach ($charges as $group) {
                if ($group->count() !== 1) { $skipped++; continue; } // duplicate deposits require reconciliation
                $row = $group->first();
                if ($row->category === 'fees' && ($forwarded[$row->enrollment] ??= FeeCarryForwardService::sourceIsForwarded((int)$row->enrollment))) continue;
                try {
                    [$charge,$paid,$discount,$due] = $this->balance($row);
                } catch (ValidationException $exception) {
                    $skipped++;
                    continue;
                }
                if ($due <= 0) continue;
                $studentName = trim(implode(' ', array_filter([$row->firstname,$row->middlename,$row->lastname])));
                $replace = [
                    '{{fee_type}}' => (string) $row->fee_type, '{{fee_code}}' => (string) $row->fee_code,
                    '{{due_date}}' => $row->due_date, '{{student_name}}' => $studentName,
                    '{{school_name}}' => (string) ($school->name ?? ''), '{{fee_amount}}' => FeeLedger::money($charge),
                    '{{due_amount}}' => FeeLedger::money($due), '{{deposit_amount}}' => FeeLedger::money($paid+$discount),
                ];
                $rows[] = [
                    'key'=>$row->key,'admission_no'=>$row->admission_no,'student_name'=>$studentName,'class'=>$row->class,'section'=>$row->section,
                    'category'=>$row->category,'group'=>$row->group_name,'fee_type'=>$row->fee_type,'fee_code'=>$row->fee_code,
                    'due_date'=>$row->due_date,'amount'=>FeeLedger::money($charge),'paid'=>FeeLedger::money($paid),
                    'discount'=>FeeLedger::money($discount),'balance'=>FeeLedger::money($due),
                    'matched_rules'=>$matchedDates[$row->due_date], 'message'=>strtr($template['message'], $replace),
                    'payment_hold'=>$this->paymentHold($row),
                ] + ($schoolWide ? ['enrollment'=>(int)$row->enrollment,'student_id'=>(int)$row->student_id,
                    'subject'=>strtr($template['subject'],$replace)] : []);
                $totalDue += $due;
            }
        }
        usort($rows, fn ($a,$b) => [$a['due_date'],$a['student_name'],$a['key']] <=> [$b['due_date'],$b['student_name'],$b['key']]);
        return [
            'as_of'=>$reference,'session'=>$session,'page'=>1,
            'total'=>count($rows),'last_page'=>max(1,(int) ceil(count($rows)/25)), 'total_due'=>FeeLedger::money($totalDue),
            'rows'=>$rows,'matched_dates'=>$matchedDates,'skipped_charges'=>$skipped,'skipped_rules'=>$skippedRules,
            'template'=>$template,'currency'=>$school->currency_symbol ?? $school->currency ?? '', 'delivery_available'=>false,
        ];
    }
}
