<?php

namespace App\Models;

class ExaminationRecord extends SchoolRecord
{
    public static function definitions(): array
    {
        $crud = ['add', 'edit', 'delete'];
        $name = ['Name', 'required|string|max:80'];
        $note = ['Note', 'nullable|string|max:250'];
        $date = ['Date', 'required|date_format:Y-m-d'];

        return [

            'groups' => ['exam_groups', 'exam_group', ['name' => $name, 'exam_type' => ['System', 'required|string', 'systems'], 'description' => ['Description','nullable|string|max:4000']], false, $crud, ['name']],
            'exams' => ['exam_group_class_batch_exams', 'exam', ['exam_group_id' => ['Group', 'required|integer', 'groups'], 'exam' => $name, 'date_from' => ['Start', 'required|date_format:Y-m-d'], 'date_to' => ['End', 'required|date_format:Y-m-d|after_or_equal:date_from'], 'passing_percentage' => ['Pass percentage', 'required|numeric|decimal:0,2|between:0,100'], 'description' => ['Description','nullable|string|max:4000'], 'use_exam_roll_no' => ['Use exam roll number','nullable|integer|in:0,1','yes_no'], 'is_active' => ['Publish result','nullable|integer|in:0,1','yes_no'], 'is_publish' => ['Publish exam','nullable|integer|in:0,1','yes_no']], true, $crud, ['exam_group_id,exam']],
            'papers' => ['exam_group_class_batch_exam_subjects', 'exam_subject', [
                'exam_group_class_batch_exams_id' => ['Exam', 'required|integer', 'exams'], 'subject_id' => ['Subject', 'required|integer', 'subjects'], 'date_from' => $date, 'time_from' => ['Start (HH:MM)', 'required|date_format:H:i'], 'duration' => ['Minutes', 'required|integer|min:1|max:720'], 'room_no' => ['Room', 'required|string|max:80'], 'max_marks' => ['Maximum', 'required|numeric|decimal:0,2|gt:0|max:99999'], 'min_marks' => ['Pass mark', 'required|numeric|decimal:0,2|min:0|lte:max_marks'], 'credit_hours' => ['Credit hours','nullable|numeric|decimal:0,2|between:0,9999']], false, $crud, ['exam_group_class_batch_exams_id,subject_id'], true],
            'candidates' => ['exam_group_class_batch_exam_students', 'exam_assign_view_student', ['exam_group_class_batch_exam_id' => ['Exam', 'required|integer', 'exams'], 'student_session_id' => ['Enrollment', 'required|integer', 'students'], 'roll_no' => ['Roll number', 'required|integer|min:1|max:2147483647'], 'teacher_remark' => $note], false, $crud, ['exam_group_class_batch_exam_id,student_session_id', 'exam_group_class_batch_exam_id,roll_no'], true],
            'marks' => ['exam_group_exam_results', 'exam_marks', ['exam_group_class_batch_exam_student_id' => ['Candidate', 'required|integer', 'candidates'], 'exam_group_class_batch_exam_subject_id' => ['Paper', 'required|integer', 'papers'], 'attendence' => ['Attendance', 'required|string', 'attendance'], 'get_marks' => ['Marks', 'required|numeric|decimal:0,2|between:0,99999'], 'note' => $note], false, $crud, ['exam_group_class_batch_exam_student_id,exam_group_class_batch_exam_subject_id'], true],
            'grades' => ['grades', 'marks_grade', ['exam_type' => ['System', 'required|string', 'systems'], 'name' => $name, 'mark_upto' => ['Minimum %', 'required|numeric|decimal:0,2|between:0,100'], 'mark_from' => ['Maximum %', 'required|numeric|decimal:0,2|between:0,100|gte:mark_upto'], 'point' => ['Grade point', 'nullable|numeric|decimal:0,1|between:0,100'], 'description' => ['Description','nullable|string|max:4000']], false, $crud, ['exam_type,name']],
            'divisions' => ['mark_divisions','marks_division',['name'=>['Division name','required|string|max:200'],'percentage_from'=>['Percentage from','required|numeric|decimal:0,2|between:0,100'],'percentage_to'=>['Percentage up to','required|numeric|decimal:0,2|between:0,100|gte:percentage_from']],false,$crud,['name']],
        ];
    }
}
