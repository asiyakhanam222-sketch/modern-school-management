<?php

namespace App\Http\Controllers\Academics;

use App\Http\Controllers\Controller;
use App\Http\Requests\AcademicRequest;
use App\Services\Academics\AcademicRead;
use App\Services\Academics\AcademicReference;
use App\Services\Academics\AcademicWrite;
use App\Services\Academics\HistoryGuard;
use App\Services\ReportExport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AcademicWorkspaceController extends Controller
{
    public function __construct(private AcademicRead $read, private AcademicWrite $write, private AcademicReference $refs) {}

    private function decoded(Request $r, string $kind): Request
    {
        $query = $r->query();
        unset($query['ref']);
        $r->query->replace($this->refs->input($query, $kind));
        if (! $r->isMethod('GET')) {
            $input = $r->isJson() ? $r->json()->all() : $r->request->all();
            $r->replace($this->refs->input($input, $kind));
        }

        return $r;
    }

    public function options(string $module): JsonResponse
    {
        $this->refs->kind($module);
        $this->read->ctx->policy->require($module);

        return response()->json($this->refs->options($this->read->options($module)));
    }

    public function index(Request $r, string $module): JsonResponse
    {
        $kind = $this->refs->kind($module);
        $this->read->ctx->policy->require($module);
        if ($r->query('ref')) {
            return response()->json(['data' => $this->refs->output($this->read->one($module, $this->refs->resolve($kind, $r->query('ref'))), $kind)]);
        }
        $this->decoded($r, $kind);
        $page = $this->read->list($module, $r);

        return response()->json(['data' => array_map(fn ($row) => $this->refs->output($row, $kind), $page->items()), 'meta' => ['total' => $page->total(), 'last_page' => $page->lastPage(), 'current_page' => $page->currentPage()]]);
    }

    public function change(Request $r, string $module): JsonResponse
    {
        $kind = $this->refs->kind($module);
        $ref = $r->query('ref');
        $id = $ref ? $this->refs->resolve($kind, $ref) : null;
        $delete = $r->isMethod('DELETE');
        abort_if(($delete || $r->isMethod('PATCH')) && ! $id, 404);
        $this->read->ctx->policy->require($module, $delete ? 'delete' : ($id ? 'edit' : 'add'));
        $this->decoded($r, $kind);
        $r->validate(['confirmed' => 'accepted']);
        if ($delete) {
            return response()->json($this->write->run($module, $id, [], true));
        }
        abort_if($module === 'teacher-timetable' || ($module === 'promotions' && $id), 405);
        $rules = AcademicRequest::fields($module, (bool) $id);
        if ($module === 'subjects') {
            $rules['code'] = 'required|string|max:100';
        }
        if (isset($r->rows)) {
            abort_unless(in_array($module, ['timetable', 'timings']), 422);
            $batch = ['rows' => 'required|array|min:1|max:100', 'rows.*.id' => 'nullable|integer|min:1|distinct'];
            foreach ($rules as $k => $rule) {
                $batch['rows.*.'.$k] = str_replace('after:start_time', 'after:rows.*.start_time', $rule);
            }
            $rules = $batch;
        }
        $data = $r->validate($rules);
        if (isset($data['rows']) && collect($data['rows'])->contains(fn ($row) => isset($row['id']))) {
            $this->read->ctx->policy->require($module, 'edit');
        }

        return response()->json($this->refs->response($this->write->run($module, $id, $data), $kind), $id ? 200 : 201);
    }

    public function members(Request $r, StudentSubjectGroupController $members): JsonResponse
    {
        $id = $this->refs->resolve('group', $r->query('ref'));
        $this->decoded($r, 'enrollment');
        if ($r->isMethod('POST')) {
            $r->validate(['confirmed' => 'accepted']);

            return $members->save($r, $id);
        }
        $response = $members->indexData($r, $id);
        $page = $response['students'];

        return response()->json(['students' => ['data' => array_map(fn ($row) => $this->refs->output($row, 'enrollment'), $page->items()), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()], 'categories' => collect($response['categories'])->map(fn ($row) => $this->refs->output($row, 'category'))->all()]);
    }

    public function teacherRoster(Request $r): JsonResponse
    {
        $ctx = $this->read->ctx;
        $ctx->policy->require('class-teachers', $r->isMethod('POST') ? 'edit' : 'view');
        $pair = $ctx->pair($this->refs->resolve('pair', $r->query('pair_ref')));
        $q = fn () => DB::table('class_teacher')->where(['class_id' => $pair->class_id, 'section_id' => $pair->section_id, 'session_id' => $ctx->required()]);
        if (! $r->isMethod('POST')) {
            return response()->json(['staff_refs' => $q()->pluck('staff_id')->map(fn ($id) => $this->refs->make('teacher', $id))->all(), 'can_edit' => $ctx->policy->allows('class-teachers', 'edit')]);
        }
        $this->decoded($r, 'class-teacher');
        $v = $r->validate(['confirmed' => 'accepted', 'session_id' => 'required|integer', 'staff_ids' => 'present|array|max:200', 'staff_ids.*' => 'required|integer|min:1|distinct']);

        return response()->json(DB::transaction(function () use ($ctx, $q, $v, $pair) {
            $ctx->lock();
            abort_unless($ctx->required() === (int) $v['session_id'], 409, 'Academic session changed.');
            $old = $q()->lockForUpdate()->get();
            $oldIds = $old->pluck('staff_id')->map(fn ($id) => (int) $id)->all();
            $selected = array_map('intval', $v['staff_ids']);
            $new = array_diff($selected, $oldIds);
            abort_unless($this->read->teachers()->whereIn('id', $new)->count() === count($new), 422, 'Select active teachers.');
            $remove = $old->filter(fn ($row) => ! in_array((int) $row->staff_id, $selected, true));
            if ($new) {
                $ctx->policy->require('class-teachers', 'add');
            }
            if ($remove->isNotEmpty()) {
                $ctx->policy->require('class-teachers', 'delete');
            }
            foreach ($remove as $row) {
                app(HistoryGuard::class)->remove('class_teacher', $row->id);
                $ctx->audit('delete', 'class-teachers', $row->id);
            }
            foreach ($new as $id) {
                $insert = DB::table('class_teacher')->insertGetId(['class_id' => $pair->class_id, 'section_id' => $pair->section_id, 'session_id' => $ctx->required(), 'staff_id' => $id]);
                $ctx->audit('create', 'class-teachers', $insert);
            }

            return ['message' => 'Class teacher assignments updated.'];
        }));
    }

    public function context(Request $r, SessionContextController $session): JsonResponse
    {
        if ($r->isMethod('POST')) {
            $this->decoded($r, 'session');
            $data = $session->selectData($r, $this->read->ctx);
        } else {
            $data = $session->showData($this->read->ctx);
        }

return response()->json($this->refs->context($data));
    }

    public function activate(Request $r, SessionContextController $session): JsonResponse
    {
        $id = $this->refs->resolve('session', $r->query('ref'));
        $r->validate(['confirmed' => 'accepted']);

        return response()->json($this->refs->context($session->activateData($this->read->ctx, $id)));
    }

    public function export(Request $r, string $module, string $format, ReportExport $export)
    {
        $kind = $this->refs->kind($module);
        $this->read->ctx->policy->require($module);
        $this->decoded($r, $kind);
        $page = $this->read->list($module, $r);
        $rows = [];
        $extra = match ($module) {
            'sessions' => ['is_default'],'classes' => ['section_ids'],'subject-groups' => ['class_section_ids', 'subject_ids'],'timetable','teacher-timetable' => ['start_time', 'end_time', 'group_name', 'subject', 'room_no'],default => []
        };
        $opts = $this->read->options($module);
        $lookup = ['section_ids' => collect($opts['sections'] ?? [])->pluck('label', 'id'), 'class_section_ids' => collect($opts['pairs'] ?? [])->pluck('label', 'id'), 'subject_ids' => collect($opts['subjects'] ?? [])->pluck('label', 'id')];
        foreach ($page->items() as $row) {
            $safe = [];
            foreach (array_unique(array_merge(AcademicRead::SORT[$module], $extra)) as $key) {
                $value = $row->$key ?? '';
                $name = match ($key) {
                    'section_ids' => 'Sections','class_section_ids' => 'Class sections','subject_ids' => 'Subjects','is_default' => 'School default',default => ucwords(str_replace('_', ' ', $key))
                };
                if (is_array($value)) {
                    $value = implode(', ', array_map(fn ($id) => $lookup[$key]->get($id,'Unavailable'), $value));
                }
                if (is_bool($value)) {
                    $value = $value ? 'Yes' : 'No';
                }
                $safe[$name] = $value;
            }$rows[] = $safe;
        }

        return $export->download('academics-'.$module,$format,['rows' => $rows],[]);
    }
}
