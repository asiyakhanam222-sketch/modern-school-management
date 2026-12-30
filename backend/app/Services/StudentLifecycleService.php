<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StudentLifecycleService
{
    private const STUDENT_LINKS = [
        'alumni_students', 'chat_users', 'exam_group_class_batch_exam_students',
        'exam_group_students', 'homework_evaluation', 'lesson_plan_forum',
        'read_notification', 'share_content_for', 'student_doc',
        'student_educational_details', 'student_refrence', 'student_skills_detail',
        'student_timeline', 'student_work_experience', 'submit_assignment',
    ];

    private const ENROLLMENT_LINKS = [
        'daily_assignment', 'exam_group_class_batch_exam_students', 'exam_group_students',
        'feetype', 'homework_evaluation', 'offline_fees_payments', 'onlineexam_students',
        'student_applyleave', 'student_attendences', 'student_fees', 'student_fees_discounts',
        'student_fees_master', 'student_subject_attendances', 'student_transport_fees',
        'transfer_certificate_no', 'visitors_book', 'student_subject_groups',
    ];

    public function __construct(private StudentRegister $register) {}

    private function policy()
    {
        return $this->register->context->policy;
    }

    private function requireUnrestricted(): void
    {
        abort_if($this->register->context->restricted(), 403, 'School-wide student changes require unrestricted class access.');
    }

    private function ensure(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['record' => $message]);
        }
    }

    private function requireSession(int $session): void
    {
        abort_if($this->register->context->required() !== $session, 409, 'Academic session changed. Reload before saving.');
    }

    public function index(Request $request, string $mode): array
    {
        $grant = match ($mode) {
            'disabled' => 'disable_student.view',
            'multi-class' => 'multi_class_student.view',
            'bulk-delete' => 'student.delete',
            default => abort(404),
        };
        $this->register->authorize($grant);
        if ($mode === 'bulk-delete') {
            $this->register->authorize('student.view');
        }
        $input = $request->validate([
            'q' => 'nullable|string|max:100',
            'pair' => 'nullable|integer|min:1',
            'student_id'=>'nullable|integer|min:1',
            'class_id'=>'nullable|integer|min:1',
            'sort'=>'nullable|in:name,admission,newest',
            'state' => ['nullable', Rule::in(['active', 'disabled'])],
        ]);
        $ctx = $this->register->context;
        $state = $mode === 'disabled' ? ($input['state'] ?? 'disabled') : 'active';
        $query = $this->register->sessionRecords()->where('e.is_leave', 0)
            ->where('s.is_active', $state === 'disabled' ? 'no' : 'yes');
        if (! empty($input['q'])) {
            $term = '%'.$input['q'].'%';
            $query->where(fn ($q) => $q->where('s.firstname', 'like', $term)
                ->orWhere('s.lastname', 'like', $term)->orWhere('s.admission_no', 'like', $term)->orWhere('s.roll_no', 'like', $term)->orWhere('s.mobileno', 'like', $term)->orWhere('s.guardian_name', 'like', $term));
        }
        if (! empty($input['pair'])) {
            $pair = $ctx->pair((int) $input['pair']);
            $query->where('e.class_id', $pair->class_id)->where('e.section_id', $pair->section_id);
        }
        if (!empty($input['student_id'])) $query->where('s.id',$input['student_id']);
        if (!empty($input['class_id'])) $query->where('e.class_id',$input['class_id']);
        $columns = ['s.id', 's.admission_no', 's.firstname', 's.lastname', 's.gender', 's.is_active', 's.dis_reason', 's.dis_note', 's.disable_at', 's.dob', 's.mobileno', 's.father_name', 's.guardian_name', 's.guardian_phone', 's.current_address', 's.category_id'];
        match($input['sort']??'name') {'admission'=>$query->orderBy('s.admission_no'),'newest'=>$query->orderByDesc('s.id'),default=>$query->orderBy('s.firstname')};
        $page = $query->select($columns)->groupBy($columns)->orderBy('s.id')->paginate(20);
        $ids = $page->getCollection()->pluck('id')->all();
        $enrollments = $this->register->sessionRecords()->where('e.is_leave', 0)->whereIn('s.id', $ids)
            ->orderBy('e.id')->get(['s.id as student_id', 'e.id', 'e.class_id', 'e.section_id', 'p.class', 'p.section'])->groupBy('student_id');
        $pairs = $this->register->pairs()->orderBy('c.class')->orderBy('sec.section')
            ->get(['cs.id', 'cs.class_id', 'cs.section_id', 'c.class', 'sec.section']);
        $pairIds = $pairs->mapWithKeys(fn ($pair) => [$pair->class_id.':'.$pair->section_id => $pair->id])->all();
        $reasons = DB::table('disable_reason')->orderBy('reason')->pluck('reason', 'id');
        $categories = DB::table('categories')->pluck('category', 'id');
        $rows = $page->getCollection()->map(function ($row) use ($enrollments, $pairIds, $reasons, $categories) {
            $row->enrollments = ($enrollments[$row->id] ?? collect())->map(function ($enrollment) use ($pairIds) {
                $enrollment->pair_id = $pairIds[$enrollment->class_id.':'.$enrollment->section_id] ?? null;

                return $enrollment;
            })->values();
            $row->reason = $reasons[$row->dis_reason] ?? null;
            $row->category = $categories[$row->category_id] ?? null;
            // Internal foreign keys are not meaningful to the record display.
            return $row;
        });

        return [
            'session_id' => $ctx->required(),
            'state' => $state,
            'rows' => $rows,
            'pairs' => $pairs,
            'reasons' => $reasons,
            'categories'=>$categories,
            'houses'=>DB::table('school_houses')->pluck('house_name','id'),
            'page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
            'can_change_status' => ! $ctx->restricted() && $this->policy()->has('student.edit'),
            'can_change_classes' => ! $ctx->restricted() && $this->policy()->has('multi_class_student.edit'),
            'can_delete' => ! $ctx->restricted() && $this->policy()->has('student.delete'),
        ];
    }

    public function status(Request $request, int $id): array
    {
        $this->register->authorize('disable_student.view');
        $this->register->authorize('student.edit');
        $this->requireUnrestricted();
        $data = $request->validate([
            'session_id' => 'required|integer',
            'active' => 'required|boolean',
            'reason_id' => 'required_if:active,false|nullable|integer|exists:disable_reason,id',
            'date' => 'required_if:active,false|nullable|date_format:Y-m-d|before_or_equal:today',
            'note' => 'nullable|string|max:4000',
        ]);

        return DB::transaction(function () use ($id, $data) {
            $ctx = $this->register->context;
            $ctx->lock();
            $this->requireSession((int) $data['session_id']);
            $student = $this->register->sessionRecords()->where('s.id', $id)->where('e.is_leave', 0)
                ->firstOrFail(['s.id', 's.is_active']);
            $active = (bool) $data['active'];
            $this->ensure($student->is_active !== ($active ? 'yes' : 'no'), 'The student already has this status.');
            if ($active) {
                // Keep the previous disable reason in history; access is derived from is_active.
                $values = ['is_active' => 'yes'];
            } else {
                $this->ensure(! empty($data['reason_id']) && ! empty($data['date']), 'Select a disable reason and date.');
                $values = [
                    'is_active' => 'no', 'dis_reason' => $data['reason_id'],
                    'disable_at' => $data['date'], 'dis_note' => $data['note'] ?? '',
                ];
            }
            DB::table('students')->where('id', $id)->update($values);
            $ctx->audit($active ? 'enable' : 'disable', 'students', $id);

            return ['message' => $active ? 'Student re-enabled.' : 'Student disabled. Access is blocked; history is retained.'];
        });
    }

    public function saveClasses(Request $request, int $id): array
    {
        $this->register->authorize('multi_class_student.view');
        $this->register->authorize('multi_class_student.edit');
        $this->requireUnrestricted();
        $data = $request->validate([
            'session_id' => 'required|integer',
            'pair_ids' => 'required|array|min:1|max:20',
            'pair_ids.*' => 'required|integer|distinct|min:1',
        ]);

        return DB::transaction(function () use ($id, $data) {
            $ctx = $this->register->context;
            $ctx->lock();
            $this->requireSession((int) $data['session_id']);
            $this->register->enrolled()->where('s.id', $id)->firstOrFail(['s.id']);
            $existing = DB::table('student_session')->where('student_id', $id)
                ->where('session_id', $ctx->required())->lockForUpdate()->get();
            $requested = [];
            foreach ($data['pair_ids'] as $pairId) {
                $pair = $ctx->pair((int) $pairId);
                $requested[$pair->class_id.':'.$pair->section_id] = $pair;
            }
            $kept = [];
            foreach ($requested as $key => $pair) {
                $matches = $existing->filter(fn ($row) => ($row->class_id.':'.$row->section_id) === $key);
                $this->ensure($matches->count() <= 1, 'Duplicate historical enrollment needs review before changing classes.');
                $old = $matches->first();
                if ($old) {
                    if ((int) $old->is_leave === 1) {
                        $this->register->authorize('multi_class_student.add');
                        DB::table('student_session')->where('id', $old->id)->update(['is_leave' => 0, 'is_alumni' => 0]);
                        $ctx->audit('restore enrollment', 'student_session', $old->id);
                    }
                    $kept[] = $old->id;
                    continue;
                }
                $this->register->authorize('multi_class_student.add');
                $new = DB::table('student_session')->insertGetId([
                    'student_id' => $id, 'session_id' => $ctx->required(),
                    'class_id' => $pair->class_id, 'section_id' => $pair->section_id,
                    'is_leave' => 0, 'is_alumni' => 0,
                ]);
                $kept[] = $new;
                $ctx->audit('create enrollment', 'student_session', $new);
            }
            foreach ($existing as $old) {
                if ((int) $old->is_leave === 0 && ! in_array($old->id, $kept, true)) {
                    $this->register->authorize('multi_class_student.delete');
                    // Do not cascade-delete attendance, fee or examination history.
                    DB::table('student_session')->where('id', $old->id)->update(['is_leave' => 1, 'default_login' => 0]);
                    $ctx->audit('withdraw enrollment', 'student_session', $old->id);
                }
            }

            return ['message' => 'Class assignments saved. Removed enrollments are retained as history.'];
        });
    }

    public function bulkDelete(Request $request): array
    {
        $this->register->authorize('student.view');
        $this->register->authorize('student.delete');
        $this->requireUnrestricted();
        $data = $request->validate([
            'session_id' => 'required|integer',
            'student_ids' => 'required|array|min:1|max:25',
            'student_ids.*' => 'required|integer|distinct|min:1',
            'confirmation' => ['required', Rule::in(['DELETE'])],
        ]);

        return DB::transaction(function () use ($data) {
            $ctx = $this->register->context;
            $ctx->lock();
            $this->requireSession((int) $data['session_id']);
            $selected = [];
            foreach ($data['student_ids'] as $id) {
                $this->register->enrolled()->where('s.id', $id)->firstOrFail(['s.id']);
                $student = DB::table('students')->where('id', $id)->lockForUpdate()->firstOrFail();
                $enrollments = DB::table('student_session')->where('student_id', $id)->lockForUpdate()->get();
                $this->ensure($enrollments->count() === 1, 'A selected student has multiple or historical enrollments. Use withdrawal.');
                $enrollment = $enrollments->first();
                $this->ensure((int) $enrollment->session_id === $ctx->required(), 'A selected student belongs to another session.');
                $this->assertUnlinked($student, $enrollment);
                $selected[] = [$student->id, $enrollment->id];
            }
            // Every selected record is checked before any deletion; the whole batch is atomic.
            foreach ($selected as [$student, $enrollment]) {
                DB::table('student_session')->where('id', $enrollment)->delete();
                DB::table('students')->where('id', $student)->delete();
                $ctx->audit('bulk delete unused record', 'students', $student);
            }

            return ['deleted' => count($selected), 'message' => 'Unused student records deleted.'];
        });
    }

    private function assertUnlinked(object $student, object $enrollment): void
    {
        $message = 'A selected student has linked history or an account. Preserve the record and use withdrawal instead.';
        $this->ensure((int) $student->parent_id === 0, $message);
        $this->ensure(! DB::table('online_admissions')->where('admission_no', $student->admission_no)->where('is_enroll', 1)->exists(), $message);
        foreach (['image', 'father_pic', 'mother_pic', 'guardian_pic'] as $column) {
            $this->ensure(empty($student->$column), $message);
        }
        $this->ensure(! DB::table('portal_users')->where('role', 'student')->where('user_id', $student->id)->exists(), $message);
        $this->ensure(! DB::table('libarary_members')->where('member_id', $student->id)->where('member_type', 'student')->exists(), $message);
        $this->ensure(! DB::table('custom_field_values as v')->join('custom_fields as f', 'v.custom_field_id', '=', 'f.id')
            ->where('f.belong_to', 'students')->where('v.belong_table_id', $student->id)->exists(), $message);
        $this->ensure(! DB::table('chat_users')->where('create_student_id', $student->id)->exists(), $message);
        foreach (self::STUDENT_LINKS as $table) {
            $this->ensure(! DB::table($table)->where('student_id', $student->id)->exists(), $message);
        }
        foreach (self::ENROLLMENT_LINKS as $table) {
            $this->ensure(! DB::table($table)->where('student_session_id', $enrollment->id)->exists(), $message);
        }

        if (DB::connection()->getDriverName() === 'mysql') {
            // Check declared relationships as well as the original implicit joins,
            // so a new module cannot silently introduce destructive cascades.
            $links = DB::table('information_schema.KEY_COLUMN_USAGE')
                ->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())
                ->whereIn('REFERENCED_TABLE_NAME', ['students', 'student_session'])
                ->where('REFERENCED_COLUMN_NAME', 'id')
                ->where('TABLE_NAME', '!=', 'student_session')
                ->get(['TABLE_NAME', 'COLUMN_NAME', 'REFERENCED_TABLE_NAME']);
            foreach ($links as $link) {
                $id = $link->REFERENCED_TABLE_NAME === 'students' ? $student->id : $enrollment->id;
                $this->ensure(! DB::table($link->TABLE_NAME)->where($link->COLUMN_NAME, $id)->exists(), $message);
            }
        }
    }
}
