<?php

namespace App\Services;

use App\Services\Academics\AcademicContext;
use App\Services\Lessons\LessonBase;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class PortalDashboardSettings
{
    public const WIDGETS = [
        'welcome_student' => ['', '', 'Welcome student'],
        'notice_board' => ['communicate', 'notice_board', 'Notice board'],
        'subject_progress' => ['lesson_plan', 'syllabus_status', 'Subject progress'],
        'upcomming_class' => ['academics', 'class_timetable', 'Upcoming class'],
        'homework' => ['homework', 'homework', 'Homework'],
        'teacher_list' => ['human_resource', '', 'Teacher list'],
        'visitor_list' => ['front_office', 'visitor_book', 'Visitor list'],
        'library' => ['library', 'library', 'Library loans'],
    ];

    public function __construct(private AcademicContext $context, private LessonBase $lessons) {}

    public function settings(): array
    {
        $stored = DB::table('student_dashboard_settings')->orderBy('id')->get()->keyBy('name');
        $groups = DB::table('permission_group')->pluck('is_active', 'short_code');
        $result = [];
        foreach (self::WIDGETS as $name => [$group, , $label]) {
            $row = $stored->get($name);
            $result[] = [
                'name' => $name,
                'label' => $label,
                'is_student' => (bool) ($row->is_student ?? true),
                'is_parent' => (bool) ($row->is_parent ?? true),
                'module_active' => $group === '' || (bool) ($groups[$group] ?? false),
            ];
        }

        return $result;
    }

    public function visibility(string $portal): array
    {
        $column = $portal === 'parent' ? 'is_parent' : 'is_student';
        $result = [];
        foreach ($this->settings() as $row) {
            $permission = self::WIDGETS[$row['name']][1];
            $result[$row['name']] = $row['module_active'] && $row[$column]
                && ($permission === '' || $this->context->policy->has($permission.'.view'));
        }

        return $result;
    }

    public function save(string $name, string $portal, bool $enabled): void
    {
        $existing = DB::table('student_dashboard_settings')->where('name', $name);
        $column = $portal === 'parent' ? 'is_parent' : 'is_student';
        if ($existing->exists()) {
            $existing->update([$column => (int) $enabled]);
        } else {
            DB::table('student_dashboard_settings')->insert([
                'name' => $name, 'short_code' => self::WIDGETS[$name][0],
                'is_student' => 1, 'is_parent' => 1, $column => (int) $enabled,
            ]);
        }
    }

    private function scopedPair($query, string $alias, int $session, int $student)
    {
        return $query->where($alias.'.session_id', $session)
            ->whereExists(fn ($scope) => $scope->selectRaw('1')->from('student_session as e')
                ->where('e.student_id', $student)->where('e.session_id', $session)->where('e.is_leave', 0)
                ->whereColumn('e.class_id', $alias.'.class_id')->whereColumn('e.section_id', $alias.'.section_id'));
    }

    public function overview(?int $session, string $date): array
    {
        $identity = $this->context->policy->user();
        abort_unless(in_array($identity['portal'], ['student', 'parent'], true), 403);
        $student = (int) ($identity['selected_student_id'] ?? 0);
        abort_unless($student && in_array($student, array_map('intval', array_column($identity['children'], 'id')), true), 403);
        $visible = $this->visibility($identity['portal']);
        $result = ['portal_widgets' => $visible, 'portal_data' => []];
        if (! $session) {
            return $result;
        }
        $enrollments = DB::table('student_session')->where('student_id', $student)->where('session_id', $session)->where('is_leave', 0);
        $enrollmentIds = $enrollments->pluck('id');
        if ($enrollmentIds->isEmpty()) {
            return $result;
        }
        $data = [];
        if ($visible['welcome_student']) {
            $person = DB::table('students')->where('id', $student)->where('is_active', 'yes')->first(['firstname', 'lastname']);
            $attendance = DB::table('student_attendences')->whereIn('student_session_id', $enrollmentIds)->whereDate('date', '<=', $date)
                ->whereIn('attendence_type_id', [1, 2, 3, 4, 6])->orderByDesc('id')->get(['date', 'attendence_type_id'])->unique('date');
            $days = $attendance->count();
            $present = $attendance->whereIn('attendence_type_id', [1, 2, 3])->count() + $attendance->where('attendence_type_id', 6)->count() / 2;
            $data['welcome_student'] = ['name' => $person ? trim($person->firstname.' '.$person->lastname) : '', 'attendance' => $days ? round(100 * $present / $days, 1) : null];
        }
        if ($visible['subject_progress']) {
            $courses = $this->lessons->courses($session);
            $data['subject_progress'] = DB::query()->fromSub($courses, 'c')
                ->leftJoin('lesson as l', fn ($join) => $join->on('l.subject_group_class_sections_id', 'c.assignment_id')->on('l.subject_group_subject_id', 'c.course_id')->where('l.session_id', $session))
                ->leftJoin('topic as t', fn ($join) => $join->on('t.lesson_id', 'l.id')->where('t.session_id', $session))
                ->select('c.subject', 'c.class', 'c.section')
                ->selectRaw('count(t.id) as total, sum(case when t.status = 1 then 1 else 0 end) as completed')
                ->groupBy('c.subject', 'c.class', 'c.section')->orderBy('c.subject')->limit(100)->get()
                ->map(fn ($row) => ['subject' => $row->subject, 'class' => $row->class, 'section' => $row->section, 'total' => (int) $row->total, 'completed' => (int) $row->completed])->all();
        }
        if ($visible['upcomming_class'] || $visible['teacher_list']) {
            $timetable = $this->scopedPair(DB::table('subject_timetable as t'), 't', $session, $student)
                ->join('subject_group_subjects as m', 'm.id', '=', 't.subject_group_subject_id')
                ->join('subjects as sub', 'sub.id', '=', 'm.subject_id')
                ->join('staff as s', 's.id', '=', 't.staff_id')->where('s.is_active', 1);
            if ($visible['upcomming_class']) {
                $today = CarbonImmutable::parse($date)->format('l');
                $data['upcomming_class'] = (clone $timetable)->whereRaw('lower(t.day) = ?', [strtolower($today)])
                    ->orderBy('t.start_time')->limit(10)->get(['sub.name as subject', 's.name', 's.surname', 't.room_no', 't.time_from', 't.time_to'])->all();
            }
            if ($visible['teacher_list']) {
                $teacherIds = (clone $timetable)->distinct()->pluck('s.id');
                $classTeachers = $this->scopedPair(DB::table('class_teacher as ct'), 'ct', $session, $student)->distinct()->pluck('ct.staff_id');
                $data['teacher_list'] = DB::table('staff')->whereIn('id', $teacherIds->merge($classTeachers)->unique())->where('is_active', 1)
                    ->orderBy('name')->limit(100)->get(['id', 'name', 'surname', 'employee_id'])
                    ->map(fn ($row) => ['name' => trim($row->name.' '.$row->surname), 'employee_id' => $row->employee_id, 'class_teacher' => $classTeachers->contains($row->id)])->all();
            }
        }
        if ($visible['homework']) {
            $courses = $this->lessons->courses($session)->addSelect('m.subject_id as legacy_subject_id');
            $rows = DB::table('homework as h')->joinSub($courses, 'c', fn ($join) => $join->on('c.class_id', 'h.class_id')->on('c.section_id', 'h.section_id')
                ->where(fn ($condition) => $condition->on('c.course_id', 'h.subject_group_subject_id')->orWhere(fn ($legacy) => $legacy->whereNull('h.subject_group_subject_id')->on('c.legacy_subject_id', 'h.subject_id'))))
                ->where('h.session_id', $session)->whereDate('h.homework_date', '<=', $date)
                ->distinct()->orderByDesc('h.homework_date')->orderByDesc('h.id')->limit(5)->get(['h.id', 'c.subject', 'h.homework_date', 'h.submit_date']);
            $ids = $rows->pluck('id');
            $evaluated = DB::table('homework_evaluation')->whereIn('homework_id', $ids)->where('student_id', $student)
                ->where(fn ($query) => $query->whereNull('student_session_id')->orWhereIn('student_session_id', $enrollmentIds))->pluck('homework_id');
            $submitted = DB::table('submit_assignment')->whereIn('homework_id', $ids)->where('student_id', $student)->pluck('homework_id');
            $data['homework'] = $rows->map(fn ($row) => ['subject' => $row->subject, 'homework_date' => $row->homework_date, 'submit_date' => $row->submit_date,
                'status' => $evaluated->contains($row->id) ? 'Evaluated' : ($submitted->contains($row->id) ? 'Submitted' : 'Pending')])->all();
        }
        if ($visible['visitor_list']) {
            $data['visitor_list'] = DB::table('visitors_book')->whereIn('student_session_id', $enrollmentIds)
                ->orderByDesc('date')->orderByDesc('id')->limit(10)->get(['name', 'purpose', 'date'])->all();
        }
        if ($visible['library']) {
            $data['library'] = DB::table('book_issues as i')->join('libarary_members as m', 'm.id', '=', 'i.member_id')->join('books as b', 'b.id', '=', 'i.book_id')
                ->where('m.member_type', 'student')->where('m.member_id', $student)->where('i.is_returned', 0)
                ->orderByDesc('i.issue_date')->limit(30)->get(['b.book_no', 'b.book_title', 'b.author', 'i.issue_date', 'i.duereturn_date'])->all();
        }
        $result['portal_data'] = $data;

        return $result;
    }
}
