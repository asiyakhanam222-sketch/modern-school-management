<?php

namespace App\Services;

use App\Models\ExaminationRecord;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class ExaminationService extends RecordService
{
    protected const MODEL = ExaminationRecord::class;

    public function actions(string $key): array
    {
        $actions = parent::actions($key);
        if (in_array($key, ['marks', 'papers', 'candidates'])) {
            return in_array('edit', $actions) ? ['add', 'edit', 'delete'] : [];
        }

        return $actions;
    }

    public function query(string $key)
    {
        $q = parent::query($key);

        return match ($key) {
            'papers' => $q->whereIn('exam_group_class_batch_exams_id', $this->query('exams')->select('id')),
            'candidates' => $q->whereIn('exam_group_class_batch_exam_id', $this->query('exams')->select('id'))->whereIn('student_session_id', $this->register->enrolled()->select('e.id')),
            'marks' => $q->whereIn('exam_group_class_batch_exam_student_id', $this->query('candidates')->select('id')),
            default => $q,
        };
    }

    public function options(string $key): array
    {
        switch ($key) {
            case 'yes_no':return [0 => 'No', 1 => 'Yes'];
            case 'systems':return ['basic_system' => 'Basic', 'school_grade_system' => 'School grades', 'coll_grade_system'=>'College grading','gpa'=>'GPA grading', 'average_passing' => 'Average passing'];
            case 'students':return $this->students();
            case 'attendance':return ['present' => 'Present', 'absent' => 'Absent'];
            case 'subjects':return DB::table('subjects')->pluck('name', 'id')->all();
            case 'groups':return $this->query('groups')->pluck('name', 'id')->all();
            case 'exams':
                $groups = $this->options('groups');

                return $this->query('exams')->get()->mapWithKeys(fn ($r) => [$r->id => ($groups[$r->exam_group_id]??'Exam group').' · '.$r->exam])->all();
            case 'papers':
                $subjects = $this->options('subjects');
                $exams = $this->options('exams');

                return $this->query('papers')->get()->mapWithKeys(fn ($r) => [$r->id => ($exams[$r->exam_group_class_batch_exams_id]??'Exam').' · '.($subjects[$r->subject_id]??'Subject').' / '.$r->max_marks])->all();
            case 'candidates':
                $students = $this->students();
                $exams = $this->options('exams');

                return $this->query('candidates')->get()->mapWithKeys(fn ($r) => [$r->id => ($exams[$r->exam_group_class_batch_exam_id]??'Exam').' · '.($students[$r->student_session_id]??'Student')])->all();
        }
        abort(404);
    }

    private function invalidateExamRank(int $exam): void
    {
        DB::table('exam_group_class_batch_exams')->where('id',$exam)->update(['is_rank_generated'=>0]);
        DB::table('exam_group_class_batch_exam_students')->where('exam_group_class_batch_exam_id',$exam)->update(['rank'=>0]);
    }

    protected function saved(string $key,int $id,array $values): void
    {
        if($key==='marks'){
            $exam=$this->query('candidates')->where('id',$values['exam_group_class_batch_exam_student_id'])->value('exam_group_class_batch_exam_id');
            if($exam)$this->invalidateExamRank((int)$exam);
        }elseif($key==='candidates')$this->invalidateExamRank((int)$values['exam_group_class_batch_exam_id']);
        elseif($key==='papers')$this->invalidateExamRank((int)$values['exam_group_class_batch_exams_id']);
    }

    public function guard(string $key, object $old, bool $delete): void
    {
        $links = match ($key) {
            'groups' => ['exam_group_class_batch_exams' => 'exam_group_id', 'exam_group_students' => 'exam_group_id', 'exam_group_exam_connections' => 'exam_group_id'],
            'exams' => ['exam_group_class_batch_exam_students' => 'exam_group_class_batch_exam_id', 'exam_group_class_batch_exam_subjects' => 'exam_group_class_batch_exams_id', 'exam_group_exam_connections' => 'exam_group_class_batch_exams_id'],
            'papers' => ['exam_group_exam_results' => 'exam_group_class_batch_exam_subject_id'],
            'candidates' => ['exam_group_exam_results' => 'exam_group_class_batch_exam_student_id'],
            default => []
        };
        if ($delete || !in_array($key,['groups','exams','candidates'],true)) $this->unused($links,$old->id);
        if($delete&&$key==='marks'){
            $exam=$this->query('candidates')->where('id',$old->exam_group_class_batch_exam_student_id)->value('exam_group_class_batch_exam_id');
            if($exam)$this->invalidateExamRank((int)$exam);
        }elseif($delete&&$key==='candidates')$this->invalidateExamRank((int)$old->exam_group_class_batch_exam_id);
        elseif($delete&&$key==='papers')$this->invalidateExamRank((int)$old->exam_group_class_batch_exams_id);
    }

    public function prepare(string $key, array $data, ?object $old): array
    {
        if ($key === 'exams') {
            $data['is_active'] = (int) ($data['is_active'] ?? $old?->is_active ?? 0);
            $data['is_publish'] = (int) ($data['is_publish'] ?? $old?->is_publish ?? 0);
            $data['use_exam_roll_no'] = (int) ($data['use_exam_roll_no'] ?? $old?->use_exam_roll_no ?? 1);
            if ($old && ($old->is_active != $data['is_active'] || $old->is_publish != $data['is_publish'])) abort_unless($this->allow('exam_publish.view'),403);
            if (!$old && ($data['is_active'] || $data['is_publish'])) abort_unless($this->allow('exam_publish.view'),403);
        } elseif (! $old) {
            $data['is_active'] = $key === 'grades' ? 'yes' : 1;
        }
        if ($key === 'divisions') {
            $this->ensure(!$this->query($key)->whereRaw('cast(percentage_from as decimal(10,2)) <= cast(? as decimal(10,2)) and cast(percentage_to as decimal(10,2)) >= cast(? as decimal(10,2))', [$data['percentage_to'], $data['percentage_from']])->when($old, fn ($q) => $q->where('id','!=',$old->id))->exists(),'Division bands cannot overlap.');
        }
        if ($old && $key === 'groups' && $old->exam_type !== $data['exam_type']) $this->unused(['exam_group_class_batch_exams'=>'exam_group_id'],$old->id);
        if ($old && $key === 'exams') {
            if ($old->exam_group_id != $data['exam_group_id']) $this->unused(['exam_group_class_batch_exam_students'=>'exam_group_class_batch_exam_id','exam_group_class_batch_exam_subjects'=>'exam_group_class_batch_exams_id'],$old->id);
            $this->ensure(!$this->query('papers')->where('exam_group_class_batch_exams_id',$old->id)->where(fn($q)=>$q->where('date_from','<',$data['date_from'])->orWhere('date_from','>',$data['date_to']))->exists(),'Existing papers must remain inside the exam window.');
        }
        if ($key === 'grades') {
            $this->ensure(! $this->query($key)->where('exam_type', $data['exam_type'])->whereRaw('cast(mark_upto as decimal(10,2)) <= cast(? as decimal(10,2)) and cast(mark_from as decimal(10,2)) >= cast(? as decimal(10,2))', [$data['mark_from'], $data['mark_upto']])->when($old, fn ($q) => $q->where('id', '!=', $old->id))->exists(), 'Grade bands cannot overlap.');
        }
        if ($key === 'candidates') {
            if ($old && ($old->exam_group_class_batch_exam_id != $data['exam_group_class_batch_exam_id'] || $old->student_session_id != $data['student_session_id'])) $this->unused(['exam_group_exam_results'=>'exam_group_class_batch_exam_student_id'],$old->id);
            $data['student_id'] = DB::table('student_session')->where('id', $data['student_session_id'])->value('student_id');
            $this->ensure(! DB::table('exam_group_class_batch_exam_students')->where('exam_group_class_batch_exam_id', $data['exam_group_class_batch_exam_id'])->where('roll_no', $data['roll_no'])->when($old, fn ($q) => $q->where('id', '!=', $old->id))->exists(), 'Roll number is already assigned.');
        }
        if ($key === 'papers') {
            $data['credit_hours'] = $data['credit_hours'] ?? $old?->credit_hours ?? 0;
            $id = $data['exam_group_class_batch_exams_id'];
            $exam = $this->query('exams')->where('id', $id)->firstOrFail();
            if($this->query('groups')->where('id',$exam->exam_group_id)->value('exam_type')==='gpa')$this->ensure((float)$data['credit_hours']>0,'GPA subjects require positive credit hours.');
            $this->ensure($data['date_from'] >= $exam->date_from && $data['date_from'] <= $exam->date_to, 'Paper date must be inside the exam window.');
            $start = Carbon::parse($data['date_from'].' '.$data['time_from']);
            $end = $start->copy()->addMinutes((int) $data['duration']);
            $this->ensure($start->isSameDay($end), 'Paper must finish on the scheduled date.');
            foreach ($this->query('papers')->where('date_from', $data['date_from'])->where(fn ($q) => $q->where('exam_group_class_batch_exams_id', $id)->orWhere('room_no', $data['room_no']))->when($old, fn ($q) => $q->where('id', '!=', $old->id))->get() as $r) {
                $other = Carbon::parse($r->date_from.' '.$r->time_from);
                $this->ensure($end <= $other || $start >= $other->copy()->addMinutes((int) $r->duration), 'Room or exam schedule conflict.');
            }
            $data['date_to'] = $end;
        }
        if ($key === 'marks') {
            if($old)$this->ensure($old->exam_group_class_batch_exam_student_id==$data['exam_group_class_batch_exam_student_id']&&$old->exam_group_class_batch_exam_subject_id==$data['exam_group_class_batch_exam_subject_id'],'Edit marks, not the candidate or subject of an existing result.');
            $paper = $this->query('papers')->where('id', $data['exam_group_class_batch_exam_subject_id'])->firstOrFail();
            $candidate = $this->query('candidates')->where('id', $data['exam_group_class_batch_exam_student_id'])->firstOrFail();
            $this->ensure($candidate->exam_group_class_batch_exam_id == $paper->exam_group_class_batch_exams_id, 'Candidate and paper belong to different exams.');
            $this->ensure($data['get_marks'] <= $paper->max_marks && ($data['attendence'] === 'present' || $data['get_marks'] == 0), 'Check maximum marks and absence.');
        }

        return $data;
    }

    public function results(string $page): array
    {
        $this->register->authorize(($page === 'marksheets' ? 'print_marksheet' : 'exam_result').'.view');
        $students = $this->students();
        $subjects = $this->options('subjects');
        $labels = $this->options('exams');
        $exams = $this->query('exams')->get()->keyBy('id');
        $groups = $this->query('groups')->pluck('exam_type', 'id');
        $papers = $this->query('papers')->get()->groupBy('exam_group_class_batch_exams_id');
        $marks = $this->query('marks')->get()->groupBy('exam_group_class_batch_exam_student_id');
        $grades = $this->query('grades')->get()->groupBy('exam_type');
        $rows = [];
        $passed = 0;
        $pending = 0;
        foreach ($this->query('candidates')->get() as $c) {
            $id = $c->exam_group_class_batch_exam_id;
            $exam = $exams[$id];
            $system = $groups[$exam->exam_group_id];
            $scores = ($marks[$c->id] ?? collect())->keyBy('exam_group_class_batch_exam_subject_id');
            $total = $max = 0;
            $fail = $absent = false;
            $complete = isset($papers[$id]);
            $detail = [];
            foreach ($papers[$id] ?? [] as $p) {
                $score = $scores[$p->id] ?? null;
                $max += (float) $p->max_marks;
                $value = $score?->attendence === 'absent' ? 'Absent' : ($score->get_marks ?? 'Pending');
                $detail[$subjects[$p->subject_id].' #'.$p->id] = $value.' / '.$p->max_marks;
                if (! $score) {
                    $complete = false;

                    continue;
                }
                $absent = $absent || $score->attendence === 'absent';
                $total += $score->attendence === 'absent' ? 0 : (float) $score->get_marks;
                $fail = $fail || $score->get_marks < $p->min_marks;
            }
            $pct = $max ? round(100 * $total / $max, 2) : 0;
            $ok = ! $absent && ($system === 'average_passing' || ! $fail) && $pct >= (float) $exam->passing_percentage;
            $status = ! $complete || ! $max ? 'Pending' : ($ok ? 'Pass' : 'Fail');
            if ($status === 'Pass') {
                $passed++;
            }
            if ($status === 'Pending') {
                $pending++;
            }
            $grade = ($grades[$system] ?? collect())->first(fn ($g) => $g->mark_upto <= $pct && $pct <= $g->mark_from);
            $row = ['Exam' => $labels[$id], 'Student' => $students[$c->student_session_id], 'Roll' => $c->roll_no, 'Marks' => round($total, 2).' / '.round($max, 2), 'Percentage' => $status === 'Pending' ? null : $pct, 'Grade' => $status === 'Pending' ? null : $grade?->name, 'Result' => $status];
            if ($page === 'marksheets') {
                $row['_document'] = $row + $detail + ['Teacher remark' => $c->teacher_remark];
            }
            $rows[] = $row;
        }

        return ['rows' => $rows, 'totals' => ['Candidates' => count($rows), 'Passed' => $passed, 'Pending' => $pending], 'school' => DB::table('sch_settings')->first(['name'])];
    }
}
