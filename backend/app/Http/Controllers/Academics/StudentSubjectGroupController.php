<?php

namespace App\Http\Controllers\Academics;

use App\Models\Academics\StudentSubjectGroup;
use App\Services\Academics\AcademicRead;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StudentSubjectGroupController
{
    public function __construct(private AcademicRead $read) {}

    private function eligible(int $group)
    {
        $info = $this->read->one('subject-groups', $group);

        return DB::table('student_session as e')->join('students as s', 's.id', '=', 'e.student_id')
            ->join('class_sections as p', fn ($j) => $j->on('p.class_id', '=', 'e.class_id')->on('p.section_id', '=', 'e.section_id'))
            ->whereIn('p.id', $info->class_section_ids)->where('e.session_id', $this->read->ctx->required())->where('s.is_active', 'yes')->where('e.is_leave', 0)->where(fn ($q) => $q->where('e.is_alumni', 0)->orWhereNull('e.is_alumni'));
    }

    public function index(Request $request, int $id): JsonResponse
    {
        return response()->json($this->indexData($request, $id));
    }

    public function indexData(Request $request, int $id)
    {
        $this->read->ctx->policy->require('subject-groups', 'edit');
        $v = $request->validate(['q' => 'nullable|string|max:100', 'pair_id' => 'sometimes|integer', 'category_id' => 'sometimes|integer', 'gender' => 'sometimes|string|max:30', 'rte' => 'sometimes|in:Yes,No,yes,no', 'page' => 'sometimes|integer|min:1', 'direction' => 'sometimes|in:asc,desc']);
        $q = $this->eligible($id)->join('classes as c', 'c.id', '=', 'e.class_id')->join('sections as sec', 'sec.id', '=', 'e.section_id')
            ->leftJoin('student_subject_groups as g', fn ($j) => $j->on('g.student_session_id', '=', 'e.id')->where('g.subject_group_id', $id));
        foreach (['pair_id' => 'p.id', 'gender' => 's.gender', 'category_id' => 's.category_id', 'rte' => 's.rte'] as $key => $column) {
            if (isset($v[$key])) {
                $q->where($column, $v[$key]);
            }
        }
        if (! empty($v['q'])) {
            $q->where(function ($s) use ($v) {
                foreach (['firstname', 'lastname', 'admission_no'] as $field) {
                    $s->orWhere('s.'.$field, 'like', '%'.$v['q'].'%');
                }
            });
        }
        $page = $q->orderBy('s.firstname', $v['direction'] ?? 'asc')->orderBy('e.id')->paginate(25, ['e.id', 'c.class', 'sec.section', 's.firstname', 's.lastname', 's.admission_no', 'g.id as assignment']);

        return ['students' => $page, 'categories' => DB::table('categories')->orderBy('category')->get(['id', 'category as label'])];
    }

    public function save(Request $request, int $id): JsonResponse
    {
        $ctx = $this->read->ctx;
        $ctx->policy->require('subject-groups', 'edit');
        $v = $request->validate(['session_id' => 'required|integer', 'changes' => 'required|array|min:1|max:100', 'changes.*.id' => 'required|integer|distinct|min:1', 'changes.*.assigned' => 'required|boolean']);

        return response()->json(DB::transaction(function () use ($ctx, $v, $id) {
            $ctx->lock();
            $ids = array_column($v['changes'], 'id');
            if ($ctx->required() != (int) $v['session_id'] || $this->eligible($id)->whereIn('e.id', $ids)->lockForUpdate()->pluck('e.id')->unique()->count() !== count($ids)) {
                throw ValidationException::withMessages(['changes' => 'Check the current session and group eligibility.']);
            }
            foreach ($v['changes'] as $item) {
                $keys = ['subject_group_id' => $id, 'student_session_id' => $item['id']];
                if ($item['assigned']) {
                    StudentSubjectGroup::firstOrCreate($keys);
                } else {
                    StudentSubjectGroup::where($keys)->delete();
                }
            }
            $ctx->audit('membership','subject-groups',$id);

            return ['message' => 'Student assignments saved.'];
        }));
    }
}
