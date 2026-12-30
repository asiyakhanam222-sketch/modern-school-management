<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

class StudentProfileService
{
    public function __construct(private StudentRegister $register) {}

    private function can(string $permission): bool
    {
        return $this->register->context->policy->has($permission);
    }

    private function scope(int $student, int $enrollment, int $session, bool $write = false): object
    {
        $this->register->authorize('student.view');
        abort_if($session !== $this->register->context->required(), 409, 'The academic session changed. Open the profile again.');
        $record = $this->register->sessionRecords()->where('s.id', $student)->where('e.id', $enrollment)
            ->where('e.is_leave', 0)->firstOrFail(['e.id', 's.id as student_id', 's.is_active', 's.admission_no', 's.roll_no', 's.firstname', 's.middlename', 's.lastname', 's.dob',
                's.gender', 's.admission_date', 's.mobileno', 's.guardian_name', 's.guardian_phone', 'p.class', 'p.section']);
        if ($record->is_active !== 'yes') {
            abort_if($write, 403, 'Re-enable the student before making changes.');
            $this->register->authorize('disable_student.view');
        }

        return $record;
    }

    private function mayViewFees(): bool
    {
        foreach (['collect_fees.view', 'search_fees_payment.view', 'search_due_fees.view', 'fees_statement.view', 'balance_fees_report.view'] as $grant) {
            if ($this->can($grant)) return true;
        }
        return false;
    }

    public function show(int $student, int $enrollment, int $session, string $tab): array
    {
        $record = $this->scope($student, $enrollment, $session);
        $active = $record->is_active === 'yes';
        $permissions = [
            'fees' => $this->mayViewFees(),
            'exams' => $this->can('exam_result.view') || $this->can('print_marksheet.view'),
            'attendance' => $this->can('student_attendance.view'),
            'documents' => true,
            'timeline' => $this->can('student_timeline.view'),
        ];
        $actions = [
            'documents_add' => $active && $this->can('student.add'),
            'documents_edit' => $active && $this->can('student.edit'),
            'documents_delete' => $active && $this->can('student.delete'),
            'timeline_add' => $active && $permissions['timeline'] && $this->can('student_timeline.add'),
            'timeline_edit' => $active && $permissions['timeline'] && $this->can('student_timeline.edit'),
            'timeline_delete' => $active && $permissions['timeline'] && $this->can('student_timeline.delete'),
        ];
        if ($tab === 'print') return $this->printDetails($student, $enrollment, $session, $record);
        if ($tab === 'overview') {
            $school = DB::table('sch_settings')->first(['name', 'address', 'currency_symbol']);
            return ['student' => $record, 'school' => $school, 'permissions' => $permissions, 'actions' => $actions];
        }
        abort_unless($permissions[$tab] ?? false, 403);

        return match ($tab) {
            'fees' => $this->fees($enrollment, $session, $active),
            'exams' => $this->exams($enrollment, $session),
            'attendance' => $this->attendance($enrollment, $session),
            'documents' => ['rows' => $this->documents($student)],
            'timeline' => ['rows' => $this->timeline($student)],
            default => abort(404),
        };
    }

    private function printDetails(int $student, int $enrollment, int $session, object $record): array
    {
        $fieldLabels = [
            'rte'=>'RTE','religion'=>'Religion','cast'=>'Caste','email'=>'Student email','note'=>'Note','state'=>'State','city'=>'City','pincode'=>'PIN code',
            'current_address'=>'Current address','permanent_address'=>'Permanent address','father_name'=>'Father name','father_phone'=>'Father phone',
            'father_occupation'=>'Father occupation','mother_name'=>'Mother name','mother_phone'=>'Mother phone','mother_occupation'=>'Mother occupation',
            'guardian_relation'=>'Guardian relation','guardian_email'=>'Guardian email','guardian_occupation'=>'Guardian occupation','guardian_address'=>'Guardian address',
            'blood_group'=>'Blood group','height'=>'Height','weight'=>'Weight','measurement_date'=>'Measurement date','previous_school'=>'Previous school',
            'adhar_no'=>'Aadhaar / national identification','samagra_id'=>'Local identification','bank_account_no'=>'Bank account number','bank_name'=>'Bank name','ifsc_code'=>'IFSC code',
        ];
        $detail = DB::table('students')->where('id',$student)->firstOrFail([...array_keys($fieldLabels), 'category_id','school_house_id']);
        $fields = [
            ['Category', DB::table('categories')->where('id',$detail->category_id)->value('category')],
            ['House', DB::table('school_houses')->where('id',$detail->school_house_id)->value('house_name')],
        ];
        foreach ($fieldLabels as $key => $label) $fields[] = [$label,$detail->$key];
        $transport = DB::table('student_session as e')->leftJoin('route_pickup_point as rp', function ($join) use ($session) {
            $join->on('rp.id','=','e.route_pickup_point_id')->where('rp.session_id',$session);
        })->leftJoin('pickup_point as pp','pp.id','=','rp.pickup_point_id')->leftJoin('vehicle_routes as vr','vr.id','=','e.vehroute_id')
            ->leftJoin('vehicles as v','v.id','=','vr.vehicle_id')->leftJoin('transport_route as tr','tr.id','=','vr.route_id')->where('e.id',$enrollment)
            ->first(['pp.name as pickup','v.vehicle_no','tr.route_title','e.hostel_room_id']);
        if ($transport) {
            $fields[] = ['Pickup point',$transport->pickup];
            $fields[] = ['Vehicle',$transport->vehicle_no];
            $fields[] = ['Transport route',$transport->route_title];
            $roomId = $transport->hostel_room_id;
            if (!$roomId && $session === $this->register->context->standard()) $roomId = DB::table('students')->where('id',$student)->value('hostel_room_id');
            $room = DB::table('hostel_rooms as r')->leftJoin('hostel as h','h.id','=','r.hostel_id')->leftJoin('room_types as t','t.id','=','r.room_type_id')
                ->where('r.id',$roomId)->first(['h.hostel_name','r.room_no','t.room_type']);
            if ($room) array_push($fields,['Hostel',$room->hostel_name],['Room no.',$room->room_no],['Room type',$room->room_type]);
        }
        $custom = DB::table('custom_fields as f')->leftJoin('custom_field_values as v', function ($join) use ($student) {
            $join->on('v.custom_field_id','=','f.id')->where('v.belong_table_id',$student);
        })->where('f.belong_to','students')->orderBy('f.weight')->get(['f.name','v.field_value']);
        foreach ($custom as $value) $fields[] = [$value->name,$value->field_value];
        return ['student'=>$record,'school'=>DB::table('sch_settings')->first(['name','address','currency_symbol']), 'details'=>$fields];
    }

    private function documents(int $student): array
    {
        return DB::table('student_doc')->where('student_id', $student)->orderByDesc('id')->get(['id', 'title', 'doc'])
            ->map(fn ($row) => ['id' => $row->id, 'title' => $row->title, 'attachment' => !empty($row->doc)])->all();
    }

    private function timeline(int $student): array
    {
        return DB::table('student_timeline')->where('student_id', $student)->orderByDesc('timeline_date')->orderByDesc('id')
            ->get(['id', 'title', 'description', 'timeline_date', 'status', 'document'])
            ->map(fn ($row) => ['id' => $row->id, 'title' => $row->title, 'description' => $row->description, 'date' => $row->timeline_date,
                'visible' => $row->status === 'yes', 'attachment' => !empty($row->document)])->all();
    }

    private function attendance(int $enrollment, int $session): array
    {
        $daily = DB::table('student_attendences as a')->leftJoin('attendence_type as t', 't.id', '=', 'a.attendence_type_id')
            ->where('a.student_session_id', $enrollment)->orderByDesc('a.date')
            ->get(['a.date', 't.type as status', 'a.remark', 'a.in_time', 'a.out_time']);
        $subject = DB::table('student_subject_attendances as a')
            ->join('subject_timetable as tt', 'tt.id', '=', 'a.subject_timetable_id')
            ->leftJoin('subject_group_subjects as gs', 'gs.id', '=', 'tt.subject_group_subject_id')
            ->leftJoin('subjects as s', 's.id', '=', 'gs.subject_id')->leftJoin('attendence_type as t', 't.id', '=', 'a.attendence_type_id')
            ->where('a.student_session_id', $enrollment)->where('tt.session_id', $session)->orderByDesc('a.date')
            ->get(['a.date', 's.name as subject', 't.type as status', 'a.remark']);

        return ['daily' => $daily, 'subject' => $subject, 'totals' => $daily->groupBy(fn ($row) => $row->status ?? 'Unknown')->map(fn ($rows) => $rows->count())];
    }

    private function exams(int $enrollment, int $session): array
    {
        $candidates = DB::table('exam_group_class_batch_exam_students as c')->join('exam_group_class_batch_exams as x', 'x.id', '=', 'c.exam_group_class_batch_exam_id')
            ->join('exam_groups as g', 'g.id', '=', 'x.exam_group_id')->where('c.student_session_id', $enrollment)->where('x.session_id', $session)
            ->orderByDesc('x.date_from')->get(['c.id', 'x.id as exam_id', 'x.exam', 'x.passing_percentage', 'g.name as group', 'g.exam_type', 'c.teacher_remark', 'c.roll_no']);
        $out = [];
        foreach ($candidates as $c) {
            $papers = DB::table('exam_group_class_batch_exam_subjects as p')->join('subjects as s', 's.id', '=', 'p.subject_id')
                ->leftJoin('exam_group_exam_results as r', fn ($join) => $join->on('r.exam_group_class_batch_exam_subject_id', '=', 'p.id')->where('r.exam_group_class_batch_exam_student_id', $c->id))
                ->where('p.exam_group_class_batch_exams_id', $c->exam_id)->orderBy('p.date_from')
                ->get(['p.id', 's.name as subject', 'p.max_marks', 'p.min_marks', 'r.get_marks', 'r.attendence', 'r.note']);
            $total = $max = 0.0;
            $pending = $papers->isEmpty();
            $failed = false;
            $absent = false;
            $seen = [];
            foreach ($papers as $paper) {
                if (isset($seen[$paper->id])) { $pending = true; continue; }
                $seen[$paper->id] = true;
                $max += (float) $paper->max_marks;
                if ($paper->get_marks === null) { $pending = true; continue; }
                $missing = $paper->attendence === 'absent';
                $absent = $absent || $missing;
                $total += $missing ? 0 : (float) $paper->get_marks;
                $failed = $failed || ($paper->get_marks < $paper->min_marks);
            }
            $pct = $max > 0 ? round(100 * $total / $max, 2) : null;
            $result = $pending || $pct === null ? 'Pending' : (!$absent && (!$failed || $c->exam_type === 'average_passing') && $pct >= (float) $c->passing_percentage ? 'Pass' : 'Fail');
            $grade = $result === 'Pending' ? null : DB::table('grades')->where('exam_type', $c->exam_type)
                ->whereRaw('cast(mark_upto as decimal(10,2)) <= cast(? as decimal(10,2)) and cast(mark_from as decimal(10,2)) >= cast(? as decimal(10,2))', [$pct, $pct])->value('name');
            $out[] = ['id' => $c->id, 'exam' => $c->exam, 'group' => $c->group, 'roll' => $c->roll_no, 'remark' => $c->teacher_remark,
                'total' => round($total, 2), 'maximum' => round($max, 2), 'percentage' => $result === 'Pending' ? null : $pct, 'grade' => $grade, 'result' => $result, 'papers' => $papers];
        }
        return ['rows' => $out];
    }

    private function fees(int $enrollment, int $session, bool $active): array
    {
        $items = DB::table('student_fees_master as m')->join('fee_groups_feetype as f', 'f.fee_session_group_id', '=', 'm.fee_session_group_id')
            ->join('feetype as t', 't.id', '=', 'f.feetype_id')->join('fee_groups as g', 'g.id', '=', 'f.fee_groups_id')
            ->where('m.student_session_id', $enrollment)->where('f.session_id', $session)->orderBy('f.due_date')
            ->get(['m.id as master', 'f.id as line', 'g.name as group', 't.type', 'f.due_date', 'f.amount', 'm.amount as custom', 'm.is_system']);
        $rows = $receipts = [];
        $totals = ['charge' => 0, 'paid' => 0, 'discount' => 0, 'fine' => 0, 'balance' => 0];
        foreach ($items as $item) {
            $deposits = DB::table('student_fees_deposite')->where('student_fees_master_id', $item->master)->where('fee_groups_feetype_id', $item->line)->get(['id', 'amount_detail']);
            $this->feeItem($rows, $receipts, $totals, $item->group, $item->type, $item->due_date, FeeLedger::cents($item->is_system ? $item->custom : $item->amount), $deposits, $active && $this->can('collect_fees.view') && $this->can('collect_fees.add') ? [$item->master,$item->line,$enrollment,$session] : null);
        }
        $transport = DB::table('student_transport_fees as a')->join('transport_feemaster as m', 'm.id', '=', 'a.transport_feemaster_id')
            ->leftJoin('route_pickup_point as p', 'p.id', '=', 'a.route_pickup_point_id')
            ->where('a.student_session_id', $enrollment)->where('m.session_id', $session)->orderBy('m.due_date')
            ->get(['a.id', 'm.month', 'm.due_date', 'p.fees']);
        foreach ($transport as $item) {
            $deposits = DB::table('student_fees_deposite')->where('student_transport_fee_id', $item->id)->get(['id', 'amount_detail']);
            abort_if($item->fees === null, 422, 'A transport charge has no pickup fee. Review the original assignment.');
            $this->feeItem($rows, $receipts, $totals, 'Transport', $item->month, $item->due_date, FeeLedger::cents($item->fees), $deposits);
        }

        return ['rows' => $rows, 'receipts' => $receipts, 'totals' => array_map([FeeLedger::class, 'money'], $totals)];
    }

    private function feeItem(array &$rows, array &$receipts, array &$totals, ?string $group, ?string $type, ?string $due, int $amount, object $deposits, ?array $collect = null): void
    {
        $paid = $discount = $fine = $revision = 0;
        foreach ($deposits as $deposit) {
            $entries = json_decode((string) $deposit->amount_detail, true);
            if (!is_array($entries)) throw ValidationException::withMessages(['ledger' => 'Unreadable payment history. Review receipt deposit #'.$deposit->id]);
            foreach ($entries as $invoice => $entry) {
                if (!is_array($entry) || !isset($entry['amount'], $entry['date'])) {
                    throw ValidationException::withMessages(['ledger' => 'Unreadable payment history. Review receipt deposit #'.$deposit->id]);
                }
                $void = isset($entry['voided_at']); $revision += $void ? 2 : 1;
                $p = $void ? 0 : FeeLedger::cents($entry['amount']);
                $d = $void ? 0 : FeeLedger::cents($entry['amount_discount'] ?? 0);
                $f = $void ? 0 : FeeLedger::cents($entry['amount_fine'] ?? 0);
                $paid += $p; $discount += $d; $fine += $f;
                $receipts[] = ['receipt' => $deposit->id.'/'.$invoice, 'date' => $entry['date'], 'group' => $group, 'type' => $type,
                    'paid' => FeeLedger::money($p), 'discount' => FeeLedger::money($d), 'fine' => FeeLedger::money($f), 'mode' => $entry['payment_mode'] ?? '', 'status' => $void ? 'Void' : 'Posted'];
            }
        }
        $raw = ['charge' => $amount, 'paid' => $paid, 'discount' => $discount, 'fine' => $fine, 'balance' => $amount - $paid - $discount];
        foreach ($raw as $key => $value) $totals[$key] += $value;
        $payment = null;
        if ($collect && $deposits->count() <= 1 && $raw['balance'] > 0) {
            [$master, $line, $enrollment, $session] = $collect;
            $used = DB::table('student_applied_discounts')->selectRaw('student_fees_discount_id,count(*) as uses')->groupBy('student_fees_discount_id');
            $available = DB::table('student_fees_discounts as a')->join('fees_discounts as d', 'd.id', '=', 'a.fees_discount_id')
                ->leftJoinSub($used, 'u', 'u.student_fees_discount_id', '=', 'a.id')->where('d.session_id', $session)
                ->where('a.student_session_id', $enrollment)->whereDate('d.expire_date','>=', today())->whereRaw('coalesce(u.uses,0)<d.discount_limit')
                ->get(['a.id','d.name','d.type','d.amount','d.percentage']);
            $offers = [];
            foreach ($available as $offer) {
                $value = $offer->type === 'percentage' ? intdiv($amount * FeeLedger::cents($offer->percentage) + 5000, 10000) : FeeLedger::cents($offer->amount);
                if ($value > 0) $offers[$offer->id] = ['name'=>$offer->name,'amount'=>FeeLedger::money(min($raw['balance'],$value))];
            }
            $payment = ['master'=>$master,'line'=>$line,'revision'=>$revision,'offers'=>(object)$offers];
        }
        $rows[] = ['group' => $group, 'type' => $type, 'due_date' => $due, 'payment' => $payment] + array_map([FeeLedger::class, 'money'], $raw);
    }

    public function collect(int $student, int $enrollment, array $input, FeeLedger $ledger): array
    {
        $this->register->authorize('collect_fees.view');
        $this->register->authorize('collect_fees.add');
        return DB::transaction(function () use ($student, $enrollment, $input, $ledger) {
            $this->register->context->lock();
            $this->scope($student, $enrollment, (int)$input['session'], true);
            // A receipt can only be posted for the specific selected student and enrollment.
            $master = DB::table('student_fees_master')->where('student_session_id',$enrollment)->where('id',$input['master'])->firstOrFail();
            DB::table('fee_groups_feetype')->where('fee_session_group_id',$master->fee_session_group_id)->where('session_id',$input['session'])->where('id',$input['line'])->firstOrFail();
            return $ledger->post($input);
        });
    }

    private function mutationGrant(string $kind, string $action): void
    {
        abort_unless(in_array($kind, ['documents', 'timeline'], true), 404);
        if ($kind === 'timeline') {
            $this->register->authorize('student_timeline.view');
        }
        $this->register->authorize(($kind === 'documents' ? 'student' : 'student_timeline').'.'.$action);
    }

    private function table(string $kind): string
    {
        return match ($kind) { 'documents' => 'student_doc', 'timeline' => 'student_timeline', default => abort(404) };
    }

    private function local(string $kind, ?string $path): bool
    {
        $folder = $kind === 'documents' ? 'documents' : 'timeline';
        return is_string($path) && preg_match('#^student-information/'.$folder.'/[A-Za-z0-9._-]+$#D', $path) && !str_contains($path, '..');
    }

    public function save(Request $request, int $student, int $enrollment, string $kind, ?int $id = null): array
    {
        $this->mutationGrant($kind, $id ? 'edit' : 'add');
        $table = $this->table($kind);
        $rules = ['session_id' => 'required|integer', 'title' => 'required|string|max:200', 'file' => ($kind === 'documents' && !$id ? 'required' : 'nullable').'|file|mimes:pdf,jpg,jpeg,png,webp,doc,docx,txt|max:5120'];
        if ($kind === 'timeline') $rules += ['date' => 'required|date_format:Y-m-d', 'description' => 'nullable|string|max:10000', 'visible' => 'required|boolean'];
        $input = $request->validate($rules);
        $newPath = $oldPath = null;
        $fileColumn = $kind === 'documents' ? 'doc' : 'document';
        try {
            $result = DB::transaction(function () use ($input, $student, $enrollment, $kind, $id, $table, $fileColumn, &$newPath, &$oldPath, $request) {
                $this->register->context->lock();
                $this->scope($student, $enrollment, (int) $input['session_id'], true);
                if ($id) {
                    $old = DB::table($table)->where('student_id', $student)->where('id', $id)->lockForUpdate()->firstOrFail();
                    $oldPath = $old->{$fileColumn};
                }
                $data = ['title' => $input['title']];
                if ($kind === 'timeline') {
                    $data += ['description' => $input['description'] ?? '', 'timeline_date' => $input['date'], 'status' => $input['visible'] ? 'yes' : '',
                        'date' => today()->toDateString()];
                    if (!$id) $data += ['created_student_id' => 0, 'document' => ''];
                }
                if ($request->hasFile('file')) {
                    StudentRegister::validateUpload($request->file('file'), 'file', false);
                    $newPath = $request->file('file')->store('student-information/'.$kind, 'local');
                    abort_unless($newPath, 422, 'Unable to store the file.');
                    $data[$fileColumn] = $newPath;
                }
                if ($id) {
                    DB::table($table)->where('student_id', $student)->where('id', $id)->update($data);
                    $record = $id;
                } else {
                    $record = DB::table($table)->insertGetId($data + ['student_id' => $student]);
                }
                $this->register->context->audit($id ? 'update' : 'create', $table, $record);
                return ['id' => $record];
            });
        } catch (Throwable $e) {
            if ($newPath) Storage::disk('local')->delete($newPath);
            throw $e;
        }
        if ($newPath && $this->local($kind, $oldPath) && !DB::table($table)->where($fileColumn, $oldPath)->exists()) {
            Storage::disk('local')->delete($oldPath);
        }
        return $result;
    }

    public function destroy(int $student, int $enrollment, string $kind, int $id, int $session): array
    {
        $this->mutationGrant($kind, 'delete');
        $table = $this->table($kind);
        $fileColumn = $kind === 'documents' ? 'doc' : 'document';
        $old = DB::transaction(function () use ($student, $enrollment, $id, $session, $table, $fileColumn) {
            $this->register->context->lock();
            $this->scope($student, $enrollment, $session, true);
            $old = DB::table($table)->where('student_id', $student)->where('id', $id)->lockForUpdate()->firstOrFail();
            DB::table($table)->where('student_id', $student)->where('id', $id)->delete();
            $this->register->context->audit('delete', $table, $id);
            return $old->{$fileColumn};
        });
        // Never delete files from the original source tree; local files are removed only when unreferenced.
        if ($this->local($kind, $old) && !DB::table($table)->where($fileColumn, $old)->exists()) Storage::disk('local')->delete($old);
        return ['deleted' => true];
    }

    public function download(int $student, int $enrollment, string $kind, int $id, int $session)
    {
        $this->scope($student, $enrollment, $session);
        if ($kind === 'timeline') $this->register->authorize('student_timeline.view');
        $table = $this->table($kind);
        $row = DB::table($table)->where('student_id', $student)->where('id', $id)->firstOrFail();
        $path = $kind === 'documents' ? $row->doc : $row->document;
        abort_if(empty($path), 404);
        if ($this->local($kind, $path)) {
            abort_unless(Storage::disk('local')->exists($path), 404);
            return Storage::disk('local')->download($path, basename($path), ['X-Content-Type-Options' => 'nosniff']);
        }
        $name = basename($path);
        abort_unless(preg_match('#^[A-Za-z0-9._-]+$#D', $name) && !str_contains($name, '..'), 404);
        abort_unless(in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['pdf','jpg','jpeg','png','webp','doc','docx','txt'], true), 404);
        $dir = realpath(base_path('../smart_school_src/uploads/'.($kind === 'documents' ? 'student_documents/'.$student : 'student_timeline')));
        $file = $dir ? realpath($dir.DIRECTORY_SEPARATOR.$name) : false;
        abort_unless($file && dirname($file) === $dir && is_file($file), 404);
        return response()->download($file, $name, ['X-Content-Type-Options' => 'nosniff']);
    }
}