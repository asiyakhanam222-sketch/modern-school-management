<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicReference;
use App\Services\Lessons\LessonBase;
use App\Services\ReportExport;
use App\Services\StudentRegister;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class HomeworkController extends Controller
{
    public function __construct(private LessonBase $base, private AcademicReference $refs, private StudentRegister $register) {}

    private function ref(string $kind, int $id): string
    {
        return $this->refs->make('homework-'.$kind, $id);
    }

    private function id(string $kind, mixed $ref): int
    {
        return $this->refs->resolve('homework-'.$kind, $ref);
    }

    private function user(): array
    {
        return $this->base->ctx->policy->user();
    }

    private function staff(): bool
    {
        return $this->user()['portal'] === 'staff';
    }

    private function grant(string $mode, string $action = 'view'): void
    {
        abort_unless(in_array($mode, ['homework', 'daily'], true), 404);
        if ($this->staff()) {
            $g = $mode === 'homework' ? 'homework' : 'daily_assignment';
            $this->base->staff($g.'.view');
            if ($action !== 'view') {
                $this->base->staff($g.'.'.$action);
            }
        } else {
            abort_unless($this->base->can('homework.view') && $action === 'view', 403);
        }
    }

    private function check(bool $ok, string $message): void
    {
        if (! $ok) {
            throw ValidationException::withMessages(['record' => $message]);
        }
    }

    private function session(): int
    {
        return $this->base->current();
    }

    private function verify(Request $r): void
    {
        $r->validate(['confirmed' => 'accepted', 'session_ref' => 'required|string']);
        abort_unless($this->id('session', $r->input('session_ref')) === $this->session(), 409, 'Academic session changed. Reload.');
    }

    private function courses()
    {
        return $this->base->courses($this->session())->addSelect('m.subject_id as legacy_subject_id');
    }

    private function course(mixed $pair, mixed $course): object
    {
        return $this->courses()->where('p.id', $this->id('pair', $pair))->where('m.id', $this->id('course', $course))->firstOrFail();
    }

    private function courseRow(object $c): array
    {
        return ['pair_ref' => $this->ref('pair', $c->pair_id), 'class_ref' => $this->ref('class', $c->class_id), 'section_ref' => $this->ref('section', $c->section_id), 'group_ref' => $this->ref('group', $c->group_id), 'course_ref' => $this->ref('course', $c->course_id), 'class' => $c->class, 'section' => $c->section, 'group' => $c->group_name, 'subject' => $c->subject];
    }

    private function info(): array
    {
        return ['session_ref' => $this->ref('session', $this->session()), 'session_label' => DB::table('academic_sessions')->where('id', $this->session())->value('session'), 'today' => $this->base->today(), 'courses' => $this->courses()->orderBy('c.class')->orderBy('sec.section')->orderBy('g.name')->orderBy('sub.name')->get()->map(fn ($c) => $this->courseRow($c))->all(), 'portal' => $this->user()['portal']];
    }

    private function scopedHomework()
    {
        return DB::table('homework as h')->joinSub($this->courses(), 'co', fn ($j) => $j->on('co.class_id', '=', 'h.class_id')->on('co.section_id', '=', 'h.section_id')->where(fn ($x) => $x->on('co.course_id', '=', 'h.subject_group_subject_id')->orWhere(fn ($y) => $y->whereNull('h.subject_group_subject_id')->on('co.legacy_subject_id', '=', 'h.subject_id'))))->where('h.session_id', $this->session());
    }

    private function scopedDaily()
    {
        return DB::table('daily_assignment as d')->join('student_session as e', 'e.id', '=', 'd.student_session_id')->join('students as s', 's.id', '=', 'e.student_id')->joinSub($this->courses(), 'co', fn ($j) => $j->on('co.class_id', '=', 'e.class_id')->on('co.section_id', '=', 'e.section_id')->on('co.course_id', '=', 'd.subject_group_subject_id'))->where('e.session_id', $this->session())->when(! $this->staff(), fn ($q) => $q->where('s.id', $this->user()['selected_student_id']));
    }

    private function homework(mixed $ref): object
    {
        return $this->scopedHomework()->where('h.id', $this->id('record', $ref))->firstOrFail(['h.*', 'co.pair_id', 'co.course_id', 'co.group_id', 'co.class', 'co.section', 'co.subject']);
    }

    private function daily(mixed $ref): object
    {
        return $this->scopedDaily()->where('d.id', $this->id('daily', $ref))->firstOrFail(['d.*', 'e.student_id', 'co.pair_id', 'co.course_id', 'co.group_id', 'co.class', 'co.section', 'co.subject', 's.firstname', 's.lastname', 's.admission_no']);
    }

    private function staffName(?int $id): string
    {
        if (! $id) {
            return '';
        }
        if (DB::table('sch_settings')->value('superadmin_restriction') === 'disabled' && ! $this->base->can('*') && DB::table('staff_roles')->where('staff_id', $id)->where('role_id', 7)->exists()) {
            return '';
        }
        $r = DB::table('staff')->where('id', $id)->first(['name', 'surname', 'employee_id']);

        return $r ? trim($r->name.' '.$r->surname).' ('.$r->employee_id.')' : '';
    }

    private function roster(object $h)
    {
        return $this->register->sessionRecords()->where('e.class_id', $h->class_id)->where('e.section_id', $h->section_id)->where('e.is_leave', 0)->where('s.is_active', 'yes')->when(! $this->staff(), fn ($q) => $q->where('s.id', $this->user()['selected_student_id']));
    }

    private function evaluations(object $h): array
    {
        $en = $this->roster($h)->get(['e.id', 's.id as student_id', 's.firstname', 's.lastname', 's.admission_no']);
        $eval = DB::table('homework_evaluation')->where('homework_id', $h->id)->whereIn('student_id', $en->pluck('student_id'))->get();
        $sub = DB::table('submit_assignment')->where('homework_id', $h->id)->whereIn('student_id', $en->pluck('student_id'))->orderByDesc('id')->get()->unique('student_id')->keyBy('student_id');

        return $en->map(function ($s) use ($eval, $sub) {
            $e = $eval->firstWhere('student_session_id', $s->id) ?? $eval->whereNull('student_session_id')->firstWhere('student_id', $s->student_id);
            $f = $sub->get($s->student_id);

            return ['ref' => $this->ref('enrollment', $s->id), 'student' => trim($s->firstname.' '.$s->lastname), 'admission' => $s->admission_no, 'status' => $e ? ($e->status === 'completed' ? 'completed' : 'incomplete') : ($f ? 'submitted' : 'pending'), 'marks' => $e && $e->marks !== null ? (string) $e->marks : null, 'note' => $e ? $this->base->plain($e->note) : '', 'evaluation_date' => $e?->date, 'submission' => $f ? ['ref' => $this->ref('submission', $f->id), 'message' => $this->base->plain($f->message), 'file' => (bool) $f->docs, 'file_name' => $f->file_name ?: 'Assignment', 'date' => substr((string) $f->created_at, 0, 10)] : null];
        })->all();
    }

    private function hwRow(object $h, bool $details = false): array
    {
        $roster = $this->evaluations($h);
        $completed = count(array_filter($roster, fn ($x) => $x['status'] === 'completed'));
        $self = $this->staff() ? null : ($roster[0] ?? null);

        return ['ref' => $this->ref('record', $h->id), 'pair_ref' => $this->ref('pair', $h->pair_id), 'course_ref' => $this->ref('course', $h->course_id), 'group_ref' => $this->ref('group', $h->group_id), 'class' => $h->class, 'section' => $h->section, 'subject' => $h->subject, 'homework_date' => $h->homework_date, 'submit_date' => $h->submit_date, 'marks' => $h->marks !== null ? (string) $h->marks : null, 'description' => $this->base->plain($h->description), 'create_date' => $h->create_date, 'evaluation_date' => $h->evaluation_date, 'created_by' => $this->staffName($h->created_by), 'evaluated_by' => $this->staffName($h->evaluated_by), 'file' => (bool) $h->document, 'count' => count($roster), 'completed' => $completed, 'status' => $self ? ($self['status']) : ($h->evaluation_date ? 'evaluated' : ($h->submit_date < $this->base->today() ? 'closed' : 'open')), 'self' => $self, 'roster' => $details && $this->staff() ? $roster : [], 'can_submit' => ! $this->staff() && $this->user()['portal'] === 'student' && $self && $self['status'] !== 'completed' && $self['status'] !== 'incomplete'];
    }

    private function dailyRow(object $d): array
    {
        return ['ref' => $this->ref('daily', $d->id), 'pair_ref' => $this->ref('pair', $d->pair_id), 'course_ref' => $this->ref('course', $d->course_id), 'group_ref' => $this->ref('group', $d->group_id), 'class' => $d->class, 'section' => $d->section, 'subject' => $d->subject, 'student' => trim($d->firstname.' '.$d->lastname), 'admission' => $d->admission_no, 'title' => $d->title, 'description' => $this->base->plain($d->description), 'date' => $d->date, 'evaluation_date' => $d->evaluation_date, 'remark' => $this->base->plain($d->remark), 'evaluated_by' => $this->staffName($d->evaluated_by), 'file' => (bool) $d->attachment, 'editable' => ! $d->evaluation_date];
    }

    public function index(Request $r, string $mode): JsonResponse
    {
        return response()->json($this->indexData($r, $mode));
    }

    private function indexData(Request $r, string $mode): array
    {
        $this->grant($mode);
        $v = $r->validate(['q' => 'nullable|string|max:150', 'page' => 'nullable|integer|min:1|max:10000', 'pair' => 'nullable|string', 'class' => 'nullable|string', 'section' => 'nullable|string', 'group' => 'nullable|string', 'course' => 'nullable|string', 'date' => 'nullable|date_format:Y-m-d', 'state' => 'nullable|in:open,closed,evaluated,submitted,pending,incomplete,completed']);
        $daily = $mode === 'daily';
        $q = $daily ? $this->scopedDaily() : $this->scopedHomework();
        foreach (['pair' => 'pair_id', 'class' => 'class_id', 'section' => 'section_id', 'group' => 'group_id', 'course' => 'course_id'] as $k => $col) {
            if (! empty($v[$k])) {
                $q->where('co.'.$col, $this->id($k, $v[$k]));
            }
        }
        if (! empty($v['date'])) {
            $q->where($daily ? 'd.date' : 'h.homework_date', $v['date']);
        }
        if (! empty($v['q'])) {
            $q->where(function ($x) use ($daily, $v) {
                $s = '%'.$v['q'].'%';
                $x->where('co.subject', 'like', $s)->orWhere($daily ? 'd.description' : 'h.description', 'like', $s);
                if ($daily) {
                    $x->orWhere('d.title', 'like', $s)->orWhere('s.firstname', 'like', $s)->orWhere('s.admission_no', 'like', $s);
                }
            });
        }
        if (! empty($v['state']) && $daily && in_array($v['state'], ['evaluated', 'pending'])) {
            $v['state'] === 'evaluated' ? $q->whereNotNull('d.evaluation_date') : $q->whereNull('d.evaluation_date');
        }
        if (! empty($v['state']) && ! $daily && $this->staff()) {
            match ($v['state']) {
                'open' => $q->whereNull('h.evaluation_date')->where('h.submit_date', '>=', $this->base->today()),'closed' => $q->whereNull('h.evaluation_date')->where('h.submit_date', '<', $this->base->today()),'evaluated' => $q->whereNotNull('h.evaluation_date'),default => null
            };
        }
        $fields = $daily ? ['d.*', 'e.student_id', 'co.pair_id', 'co.course_id', 'co.group_id', 'co.class', 'co.section', 'co.subject', 's.firstname', 's.lastname', 's.admission_no'] : ['h.*', 'co.pair_id', 'co.course_id', 'co.group_id', 'co.class', 'co.section', 'co.subject'];
        // Page staff and daily lists in SQL before loading evaluation rosters; portal status is student-specific.
        if ($daily || $this->staff() || empty($v['state'])) {
            $total = (clone $q)->distinct()->count($daily ? 'd.id' : 'h.id');
            $last = max(1, (int) ceil($total / 25));
            $page = min($last, $v['page'] ?? 1);
            $all = $q->distinct()->orderByDesc($daily ? 'd.id' : 'h.id')->forPage($page, 25)->get($fields)->unique('id')->map(fn ($x) => $daily ? $this->dailyRow($x) : $this->hwRow($x))->values();
        } else {
            $all = $q->distinct()->orderByDesc('h.id')->get($fields)->unique('id')->map(fn ($x) => $this->hwRow($x))->where('status', $v['state'])->values();
            $total = $all->count();
            $last = max(1, (int) ceil($total / 25));
            $page = min($last, $v['page'] ?? 1);
            $all = $all->forPage($page, 25)->values();
        }
        $actions = $this->staff() ? ($daily ? ['evaluate'] : array_values(array_filter(['add', 'edit', 'delete'], fn ($a) => $this->base->can('homework.'.$a)))) : ($this->user()['portal'] === 'student' ? ($daily ? ['add', 'edit', 'delete'] : ['submit']) : []);

        return $this->info() + ['rows' => $all->values()->all(), 'total' => $total, 'page' => $page, 'last_page' => $last, 'actions' => $actions, 'can_evaluate' => $this->staff() && $this->base->can('homework_evaluation.view') && $this->base->can('homework_evaluation.add')];
    }

    public function detail(Request $r, string $mode): JsonResponse
    {
        $this->grant($mode);
        if ($mode === 'daily') {
            return response()->json($this->dailyRow($this->daily($r->query('ref'))));
        }
        $h = $this->homework($r->query('ref'));
        $details = $this->staff() && $this->base->can('homework_evaluation.view');

        return response()->json($this->hwRow($h, $details));
    }

    private function file(Request $r): ?string
    {
        $r->validate(['file' => 'nullable|file|max:10240|mimes:pdf,png,jpg,jpeg,webp,gif,doc,docx,xls,xlsx,ppt,pptx,txt,csv']);

        return $r->hasFile('file') ? $r->file('file')->store('homework', 'local') : null;
    }

    public function change(Request $r, string $mode): JsonResponse
    {
        $this->grant($mode);
        $this->verify($r);
        $ref = $r->query('ref');
        $delete = $r->isMethod('DELETE');
        abort_if($delete && ! $ref, 404);
        if ($mode === 'daily') {
            return response()->json($this->writeDaily($r, $ref, $delete));
        }
        abort_unless($this->staff(), 403);
        $this->grant($mode, $delete ? 'delete' : ($ref ? 'edit' : 'add'));

        return response()->json(DB::transaction(function () use ($r, $ref, $delete) {
            $this->base->ctx->lock();
            $old = $ref ? $this->homework($ref) : null;
            if ($old) {
                $this->check(! DB::table('homework_evaluation')->where('homework_id', $old->id)->exists() && ! DB::table('submit_assignment')->where('homework_id', $old->id)->exists(), 'Submitted or evaluated homework is retained; create a new assignment instead.');
            }
            if ($delete) {
                DB::table('homework')->where('id', $old->id)->delete();
                $this->base->ctx->audit('delete', 'homework', $old->id);

                return ['message' => 'Homework deleted'];
            }
            $v = $r->validate(['pair_ref' => 'required|string', 'course_ref' => 'required|string', 'homework_date' => 'required|date_format:Y-m-d', 'submit_date' => 'required|date_format:Y-m-d|after_or_equal:homework_date', 'marks' => 'nullable|numeric|min:0|max:99999999', 'description' => 'required|string|max:16000']);
            $c = $this->course($v['pair_ref'], $v['course_ref']);
            $description = $this->base->plain($v['description']);
            $this->check($description !== '', 'Homework description required.');
            $data = ['class_id' => $c->class_id, 'section_id' => $c->section_id, 'session_id' => $this->session(), 'subject_group_subject_id' => $c->course_id, 'subject_id' => $c->legacy_subject_id, 'homework_date' => $v['homework_date'], 'submit_date' => $v['submit_date'], 'marks' => $v['marks'] ?? null, 'description' => $description];
            if ($file = $this->file($r)) {
                $data['document'] = $file;
            }
            if ($old) {
                DB::table('homework')->where('id', $old->id)->update($data);
                $id = $old->id;
            } else {
                $id = DB::table('homework')->insertGetId($data + ['document' => null, 'created_by' => $r->user()->staff_id, 'staff_id' => $r->user()->staff_id, 'create_date' => $this->base->today()]);
            }
            $this->base->ctx->audit($old ? 'update' : 'create', 'homework', $id);

            return ['message' => 'Homework saved', 'ref' => $this->ref('record', $id)];
        }));
    }

    private function writeDaily(Request $r, mixed $ref, bool $delete): array
    {
        abort_unless(! $this->staff() && $this->user()['portal'] === 'student', 403);

        return DB::transaction(function () use ($r, $ref, $delete) {
            $this->base->ctx->lock();
            $old = $ref ? $this->daily($ref) : null;
            if ($old) {
                $this->check(! $old->evaluation_date, 'Evaluated assignments are retained.');
            }
            if ($delete) {
                DB::table('daily_assignment')->where('id', $old->id)->delete();

                return ['message' => 'Assignment deleted'];
            }
            $v = $r->validate(['title' => 'required|string|max:255', 'pair_ref' => 'required|string', 'course_ref' => 'required|string', 'description' => 'nullable|string|max:16000']);
            $c = $this->course($v['pair_ref'], $v['course_ref']);
            $en = $this->register->enrolled()->where('s.id', $this->user()['selected_student_id'])->where('e.class_id', $c->class_id)->where('e.section_id', $c->section_id)->firstOrFail(['e.id']);
            $data = ['title' => $this->base->plain($v['title']), 'description' => $this->base->plain($v['description'] ?? ''), 'student_session_id' => $en->id, 'subject_group_subject_id' => $c->course_id, 'date' => $this->base->today()];
            $this->check($data['title'] !== '', 'Title is required.');
            if ($f = $this->file($r)) {
                $data['attachment'] = $f;
            }
            if ($old) {
                DB::table('daily_assignment')->where('id', $old->id)->update($data);
                $id = $old->id;
            } else {
                $id = DB::table('daily_assignment')->insertGetId($data + ['remark' => '', 'attachment' => null]);
            }

            return ['message' => 'Daily assignment saved', 'ref' => $this->ref('daily', $id)];
        });
    }

    public function submit(Request $r): JsonResponse
    {
        $this->grant('homework');
        $this->verify($r);
        abort_unless($this->user()['portal'] === 'student', 403);

        return response()->json(DB::transaction(function () use ($r) {
            $this->base->ctx->lock();
            $h = $this->homework($r->query('ref'));
            $student = $this->user()['selected_student_id'];
            $this->check($this->roster($h)->exists(), 'Student is not enrolled for this homework.');
            $this->check(! DB::table('homework_evaluation')->where('homework_id', $h->id)->where('student_id', $student)->exists(), 'Evaluated homework cannot be changed.');
            $v = $r->validate(['message' => 'required|string|max:8000']);
            $message = $this->base->plain($v['message']);
            $this->check($message !== '', 'Message required.');
            $old = DB::table('submit_assignment')->where('homework_id', $h->id)->where('student_id', $student)->lockForUpdate()->orderByDesc('id')->first();
            $data = ['message' => $message, 'updated_at' => now()];
            if ($file = $this->file($r)) {
                $data['docs'] = $file;
                $data['file_name'] = mb_substr(basename($r->file('file')->getClientOriginalName()), 0, 180);
            }if ($old) {
                DB::table('submit_assignment')->where('id', $old->id)->update($data);
            } else {
                DB::table('submit_assignment')->insert($data + ['homework_id' => $h->id, 'student_id' => $student, 'docs' => '', 'created_at' => now()]);
            }

return ['message' => 'Homework submitted'];
        }));
    }

    public function evaluate(Request $r, string $mode): JsonResponse
    {
        $this->grant($mode);
        $this->verify($r);
        abort_unless($this->staff(), 403);
        if ($mode === 'daily') {
            return response()->json(DB::transaction(function () use ($r) {
                $this->base->ctx->lock();
                $d = $this->daily($r->query('ref'));
                $v = $r->validate(['evaluation_date' => 'required|date_format:Y-m-d', 'remark' => 'nullable|string|max:8000']);
                DB::table('daily_assignment')->where('id', $d->id)->update(['evaluation_date' => $v['evaluation_date'], 'remark' => $this->base->plain($v['remark'] ?? ''), 'evaluated_by' => $r->user()->staff_id]);
                $this->base->ctx->audit('evaluate', 'daily assignment', $d->id);

                return ['message' => 'Assignment evaluated'];
            }));
        }
        $this->base->staff('homework_evaluation.view');
        $this->base->staff('homework_evaluation.add');

        return response()->json(DB::transaction(function () use ($r) {
            $this->base->ctx->lock();
            $h = $this->homework($r->query('ref'));
            $v = $r->validate(['evaluation_date' => 'required|date_format:Y-m-d', 'rows' => 'required|array|min:1|max:1000', 'rows.*.ref' => 'required|string|distinct', 'rows.*.marks' => 'nullable|numeric|min:0', 'rows.*.note' => 'nullable|string|max:255', 'rows.*.status' => 'required|in:completed,incomplete']);
            $en = $this->roster($h)->get(['e.id', 's.id as student_id'])->keyBy('id');
            foreach ($v['rows'] as $row) {
                $e = $en->get($this->id('enrollment', $row['ref']));
                abort_unless($e, 404);
                $this->check(! isset($row['marks']) || ($h->marks !== null && (float) $row['marks'] <= (float) $h->marks), 'Marks cannot exceed assigned maximum.');
                $data = ['homework_id' => $h->id, 'student_id' => $e->student_id, 'student_session_id' => $e->id, 'marks' => $row['marks'] ?? null, 'note' => $this->base->plain($row['note'] ?? ''), 'date' => $v['evaluation_date'], 'status' => $row['status']];
                $old = DB::table('homework_evaluation')->where('homework_id', $h->id)->where('student_id', $e->student_id)->where(fn ($q) => $q->where('student_session_id', $e->id)->orWhereNull('student_session_id'))->lockForUpdate()->first();
                if ($old) {
                    DB::table('homework_evaluation')->where('id', $old->id)->update($data);
                } else {
                    DB::table('homework_evaluation')->insert($data);
                }
            }
            DB::table('homework')->where('id', $h->id)->update(['evaluation_date' => $v['evaluation_date'], 'evaluated_by' => $r->user()->staff_id]);
            $this->base->ctx->audit('evaluate', 'homework', $h->id);

            return ['message' => 'Homework evaluation saved'];
        }));
    }

    public function download(Request $r)
    {
        $kind = $r->query('kind');
        $ref = $r->query('ref');
        $name = null;
        if ($kind === 'homework') {
            $this->grant('homework');
            $h = $this->homework($ref);
            $file = $h->document;
        } elseif ($kind === 'daily') {
            $this->grant('daily');
            $d = $this->daily($ref);
            $file = $d->attachment;
        } elseif ($kind === 'submission') {
            $this->grant('homework');
            if ($this->staff()) {
                $this->base->staff('homework_evaluation.view');
            }
            $s = DB::table('submit_assignment')->where('id', $this->id('submission', $ref))->firstOrFail();
            $h = $this->homework($this->ref('record', $s->homework_id));
            abort_unless($this->roster($h)->where('s.id', $s->student_id)->exists(), 404);
            $file = $s->docs;
            $name = $s->file_name;
        } else {
            abort(404);
        }
        abort_unless(is_string($file) && preg_match('~^homework/[A-Za-z0-9_.-]+$~D', $file) && Storage::disk('local')->exists($file), 404, 'File unavailable; legacy attachments must be imported separately.');

        return Storage::disk('local')->download($file, $name ? basename($name) : basename($file));
    }

    public function bulk(Request $r): JsonResponse
    {
        $this->grant('homework', 'delete');
        $this->verify($r);
        $v = $r->validate(['refs' => 'required|array|min:1|max:100', 'refs.*' => 'required|string|distinct']);

        return response()->json(DB::transaction(function () use ($v) {
            $this->base->ctx->lock();
            $items = array_map(fn ($r) => $this->homework($r), $v['refs']);
            foreach ($items as $h) {
                $this->check(! DB::table('homework_evaluation')->where('homework_id', $h->id)->exists() && ! DB::table('submit_assignment')->where('homework_id', $h->id)->exists(), 'Submitted and evaluated homework is retained.');
            }foreach ($items as $h) {
                DB::table('homework')->where('id', $h->id)->delete();
                $this->base->ctx->audit('delete', 'homework', $h->id);
            }

return ['message' => 'Selected homework deleted'];
        }));
    }

    public function export(Request $r,string $mode,string $format,ReportExport $export)
    {
        $d = $this->indexData($r,$mode);
        $rows = array_map(fn ($x) => ['Class' => $x['class'], 'Section' => $x['section'], 'Subject' => $x['subject'], 'Title' => $x['title'] ?? $x['description'], 'Student' => $x['student'] ?? '', 'Assigned' => $x['homework_date'] ?? $x['date'], 'Due' => $x['submit_date'] ?? '', 'Evaluated' => $x['evaluation_date'] ?? '', 'Status' => $x['status'] ?? ($x['evaluation_date'] ? 'Evaluated' : 'Pending')],$d['rows']);

        return $export->download('homework-'.$mode,$format,['rows' => $rows],[]);
    }
}
