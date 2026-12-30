<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Opt-in local QA fixtures only. Never runs from DatabaseSeeder.
 * Existing rows are never overwritten or removed.
 */
class LocalDemoDataSeeder extends Seeder
{
    private const PREFIX = 'QA Demo ';
    private array $created = [];

    public function run(): void
    {
        if (!app()->environment('local') || DB::connection()->getDriverName() !== 'mysql'
            || DB::connection()->getDatabaseName() !== 'smart_school_modern') {
            throw new RuntimeException('Demo fixtures are restricted to the local smart_school_modern database.');
        }

        $session = (int) getenv('SMART_SCHOOL_DEMO_SESSION');
        if (!$session || !DB::table('academic_sessions')->where('id', $session)->exists()) {
            throw new RuntimeException('Set SMART_SCHOOL_DEMO_SESSION to an existing academic session.');
        }
        $staff = DB::table('staff')->orderBy('id')->value('id');
        if (!$staff) {
            throw new RuntimeException('Create a local staff administrator before loading QA fixtures.');
        }

        DB::transaction(function () use ($session, $staff) {
            $classes = $sections = $pairs = $subjects = $groups = $enrollments = [];
            $today = now()->toDateString();
            $tomorrow = now()->addDay()->toDateString();
            $subjectNames = ['Science', 'Mathematics', 'English', 'Computer'];
            for ($i = 1; $i <= 4; $i++) {
                $classes[$i] = $this->ensure('classes', ['class' => self::PREFIX.'Class '.$i], ['is_active' => 'yes']);
                $sections[$i] = $this->ensure('sections', ['section' => self::PREFIX.chr(64 + $i)], ['is_active' => 'yes']);
                $pairs[$i] = $this->ensure('class_sections', ['class_id' => $classes[$i], 'section_id' => $sections[$i]], ['is_active' => 'yes']);
                $subjects[$i] = $this->ensure('subjects', ['code' => 'QA-SUB-'.$i], [
                    'name' => self::PREFIX.$subjectNames[$i - 1], 'type' => 'theory', 'is_active' => 'yes',
                ]);
                $groups[$i] = $this->ensure('subject_groups', ['name' => self::PREFIX.'Subject Group '.$i, 'session_id' => $session], ['description' => 'Synthetic QA fixture']);
                $this->ensure('subject_group_class_sections', ['subject_group_id' => $groups[$i], 'class_section_id' => $pairs[$i], 'session_id' => $session], ['is_active' => 1]);
            }

            for ($i = 1; $i <= 4; $i++) {
                $student = $this->ensure('students', ['admission_no' => 'QA-DEMO-00'.$i], [
                    'firstname' => 'QA Demo', 'lastname' => 'Student '.$i, 'roll_no' => 'QA-'.$i,
                    'admission_date' => $today, 'gender' => $i % 2 ? 'Female' : 'Male',
                    'parent_id' => 0, 'blood_group' => '', 'guardian_is' => '', 'guardian_occupation' => '',
                    'father_pic' => '', 'mother_pic' => '', 'guardian_pic' => '', 'height' => '', 'weight' => '',
                    'dis_reason' => 0, 'dis_note' => '', 'is_active' => 'yes', 'created_by' => $staff,
                ]);
                $enrollments[$i] = $this->ensure('student_session', ['student_id' => $student, 'session_id' => $session, 'class_id' => $classes[1], 'section_id' => $sections[1]], ['is_leave' => 0, 'is_alumni' => 0, 'is_active' => 'yes']);
                $type = [1, 2, 4, 6][$i - 1];
                if (DB::table('attendence_type')->where('id', $type)->where('is_active', 'yes')->exists()) {
                    $this->ensure('student_attendences', ['student_session_id' => $enrollments[$i], 'date' => $today], ['attendence_type_id' => $type, 'remark' => 'QA Demo attendance', 'is_active' => 'yes']);
                }
                $link = $this->ensure('subject_group_subjects', ['subject_group_id' => $groups[1], 'session_id' => $session, 'subject_id' => $subjects[$i]], []);
                if ($i > 1) {
                    $this->ensure('subject_group_subjects', ['subject_group_id' => $groups[$i], 'session_id' => $session, 'subject_id' => $subjects[$i]], []);
                }
                $groupClass = DB::table('subject_group_class_sections')->where('subject_group_id', $groups[1])->where('class_section_id', $pairs[1])->where('session_id', $session)->value('id');
                $lesson = $this->ensure('lesson', ['session_id' => $session, 'subject_group_subject_id' => $link, 'subject_group_class_sections_id' => $groupClass, 'name' => self::PREFIX.'Lesson '.$i], []);
                $this->ensure('topic', ['session_id' => $session, 'lesson_id' => $lesson, 'name' => self::PREFIX.'Topic '.$i], ['status' => 0]);
                $this->ensure('daily_assignment', ['student_session_id' => $enrollments[$i], 'subject_group_subject_id' => $link, 'title' => self::PREFIX.'Daily Assignment '.$i], [
                    'description' => 'Synthetic QA fixture', 'date' => $today, 'remark' => '',
                ]);
                $holiday = $this->ensure('holiday_type', ['type' => self::PREFIX.'Calendar Type '.$i], ['is_default' => 0]);
                $this->ensure('annual_calendar', ['session_id' => $session, 'holiday_type' => $holiday, 'description' => self::PREFIX.'Calendar Event '.$i], [
                    'from_date' => $tomorrow.' 00:00:00', 'to_date' => $tomorrow.' 23:59:00', 'is_active' => 0,
                    'holiday_color' => '#263B53', 'front_site' => 0, 'created_by' => $staff,
                ]);
                $this->ensure('department', ['department_name' => self::PREFIX.'Department '.$i], ['is_active' => 'yes']);
                $this->ensure('staff_designation', ['designation' => self::PREFIX.'Designation '.$i], ['is_active' => 'yes']);
                $this->ensure('leave_types', ['type' => self::PREFIX.'Leave Type '.$i], ['is_active' => 'yes']);
                $this->ensure('content_types', ['name' => self::PREFIX.'Content Type '.$i], ['description' => 'Synthetic QA fixture', 'is_active' => 1]);
                $this->ensure('email_template', ['title' => self::PREFIX.'Email Template '.$i], ['message' => 'Local QA template. Do not deliver.', 'created_at' => now()]);
                $this->ensure('sms_template', ['title' => self::PREFIX.'SMS Template '.$i], ['message' => 'Local QA template. Do not deliver.']);
                $this->ensure('homework', ['class_id' => $classes[1], 'section_id' => $sections[1], 'session_id' => $session, 'description' => self::PREFIX.'Homework '.$i], [
                    'staff_id' => $staff, 'subject_group_subject_id' => $link, 'subject_id' => $subjects[$i], 'homework_date' => $today, 'submit_date' => $tomorrow,
                    'marks' => 10, 'create_date' => $today, 'created_by' => $staff,
                ]);
                $question = $this->ensure('questions', ['question' => self::PREFIX.'Question '.$i.': select the number '.$i.'.', 'class_id' => $classes[1], 'section_id' => $sections[1]], [
                    'staff_id' => $staff, 'class_section_id' => $pairs[1], 'subject_id' => $subjects[$i], 'question_type' => 'singlechoice', 'level' => 'low',
                    'opt_a' => (string) $i, 'opt_b' => (string) ($i + 1), 'opt_c' => '', 'opt_d' => '', 'opt_e' => '', 'correct' => 'opt_a', 'descriptive_word_limit' => -1,
                ]);
                $exam = $this->ensure('onlineexam', ['exam' => self::PREFIX.'Online Exam '.$i, 'session_id' => $session], [
                    'attempt' => 2, 'exam_from' => $tomorrow.' 09:00:00', 'exam_to' => $tomorrow.' 10:00:00', 'time_from' => '09:00:00', 'time_to' => '10:00:00',
                    'duration' => '00:30:00', 'passing_percentage' => 40, 'description' => 'Synthetic QA draft; never publish automatically.',
                    'is_quiz' => 0, 'is_active' => 0, 'publish_result' => 0, 'answer_word_count' => -1, 'is_marks_display' => 1, 'is_neg_marking' => 0,
                    'is_random_question' => 0, 'is_rank_generated' => 0, 'publish_exam_notification' => 0, 'publish_result_notification' => 0,
                ]);
                $this->ensure('onlineexam_questions', ['onlineexam_id' => $exam, 'question_id' => $question, 'session_id' => $session], ['marks' => 5, 'neg_marks' => 0, 'is_active' => '1']);
                $this->ensure('onlineexam_students', ['onlineexam_id' => $exam, 'student_session_id' => $enrollments[$i]], ['is_attempted' => 0, 'rank' => 0, 'quiz_attempted' => 0]);

                $examGroup = $this->ensure('exam_groups', ['name' => self::PREFIX.'Examination Group '.$i], ['exam_type' => 'school_grade_system', 'description' => 'Synthetic QA fixture', 'is_active' => 1]);
                $this->ensure('exam_group_class_batch_exams', ['exam' => self::PREFIX.'Examination '.$i, 'exam_group_id' => $examGroup, 'session_id' => $session], [
                    'passing_percentage' => 40, 'date_from' => $tomorrow, 'date_to' => $tomorrow, 'use_exam_roll_no' => 1,
                    'is_publish' => 0, 'is_rank_generated' => 0, 'is_active' => 0, 'description' => 'Unpublished QA draft',
                ]);

                $feeGroup = $this->ensure('fee_groups', ['name' => self::PREFIX.'Fee Group '.$i], ['is_system' => 0, 'description' => 'Synthetic QA fixture', 'nature' => 'regular', 'is_active' => 'yes']);
                $feeType = $this->ensure('feetype', ['code' => 'QA-FEE-'.$i], ['type' => self::PREFIX.'Fee Type '.$i, 'is_system' => 0, 'nature' => 'regular', 'is_active' => 'yes', 'description' => 'Synthetic QA fixture']);
                $feeSession = $this->ensure('fee_session_groups', ['fee_groups_id' => $feeGroup, 'session_id' => $session], ['is_active' => 'yes']);
                $this->ensure('fee_groups_feetype', ['fee_session_group_id' => $feeSession, 'fee_groups_id' => $feeGroup, 'feetype_id' => $feeType, 'session_id' => $session], ['amount' => 100 * $i, 'due_date' => $tomorrow, 'fine_type' => 'none', 'is_active' => 'yes']);

                $incomeHead = $this->ensure('income_head', ['income_category' => self::PREFIX.'Income Head '.$i], ['description' => 'Synthetic QA fixture', 'is_active' => 'yes', 'is_deleted' => 'no']);
                $expenseHead = $this->ensure('expense_head', ['exp_category' => self::PREFIX.'Expense Head '.$i], ['description' => 'Synthetic QA fixture', 'is_active' => 'yes', 'is_deleted' => 'no']);
                // Clearly marked sample amounts in this local QA database. No actual payment,
                // receipt delivery or payroll action is performed; dashboard totals include these fixtures.
                $this->ensure('income', ['invoice_no' => 'QA-INCOME-'.$i, 'name' => self::PREFIX.'Income '.$i], [
                    'income_head_id' => $incomeHead, 'date' => $today, 'amount' => 10 * $i,
                    'note' => 'Synthetic test entry, not a real receipt.', 'is_active' => 'yes', 'is_deleted' => 'no',
                ]);
                $this->ensure('expenses', ['invoice_no' => 'QA-EXPENSE-'.$i, 'name' => self::PREFIX.'Expense '.$i], [
                    'exp_head_id' => $expenseHead, 'date' => $today, 'amount' => 10 * $i,
                    'note' => 'Synthetic test entry, not a real payment.', 'is_active' => 'yes', 'is_deleted' => 'no',
                ]);
                $source = self::PREFIX.'Source '.$i;
                $reference = self::PREFIX.'Ref '.$i;
                $purpose = self::PREFIX.'Visit '.$i;
                $complaint = self::PREFIX.'Complaint '.$i;
                $this->ensure('source', ['source' => $source], ['description' => 'Synthetic QA fixture']);
                $this->ensure('reference', ['reference' => $reference], ['description' => 'Synthetic QA fixture']);
                $this->ensure('visitors_purpose', ['visitors_purpose' => $purpose], ['description' => 'Synthetic QA fixture']);
                $this->ensure('complaint_type', ['complaint_type' => $complaint], ['description' => 'Synthetic QA fixture']);
                $this->ensure('enquiry', ['name' => self::PREFIX.'Enquiry '.$i], [
                    'contact' => '0000000000', 'address' => '', 'reference' => $reference, 'date' => $today, 'description' => 'Synthetic QA fixture',
                    'follow_up_date' => $tomorrow, 'note' => '', 'source' => $source, 'class_id' => $classes[$i], 'no_of_child' => 1,
                    'status' => 'active', 'created_by' => $staff,
                ]);
                $this->ensure('visitors_book', ['name' => self::PREFIX.'Visitor '.$i], [
                    'student_session_id' => $enrollments[$i], 'source' => '', 'purpose' => $purpose, 'contact' => '0000000000',
                    'id_proof' => '', 'no_of_people' => 1, 'date' => $today, 'in_time' => '10:00:00', 'out_time' => '10:20:00',
                    'note' => 'Synthetic QA fixture', 'meeting_with' => 'student',
                ]);
                $this->ensure('general_calls', ['name' => self::PREFIX.'Call '.$i], [
                    'contact' => '0000000000', 'date' => $today, 'description' => 'Synthetic QA fixture', 'follow_up_date' => $tomorrow,
                    'call_duration' => '00:02', 'note' => '', 'call_type' => $i % 2 ? 'Incoming' : 'Outgoing',
                ]);
                foreach (['dispatch', 'receive'] as $type) {
                    $this->ensure('dispatch_receive', ['reference_no' => 'QA-POST-'.$type.'-'.$i, 'type' => $type], [
                        'to_title' => self::PREFIX.'Recipient '.$i, 'from_title' => self::PREFIX.'Sender '.$i,
                        'address' => '', 'note' => 'Synthetic QA fixture', 'date' => $today,
                    ]);
                }
                $this->ensure('complaint', ['name' => self::PREFIX.'Complaint Reporter '.$i], [
                    'complaint_type' => $complaint, 'source' => $source, 'contact' => '0000000000', 'email' => '', 'date' => $today,
                    'description' => 'Synthetic QA fixture', 'action_taken' => '', 'assigned' => '', 'note' => '',
                ]);
            }
        });

        foreach ($this->created as $table => $count) {
            $this->command->info($table.': '.$count.' inserted');
        }
        if (!$this->created) {
            $this->command->info('QA fixtures already exist; no changes made.');
        }
    }

    private function ensure(string $table, array $match, array $values): int
    {
        $existing = DB::table($table)->where($match)->value('id');
        if ($existing !== null) {
            return (int) $existing;
        }

        $id = DB::table($table)->insertGetId($match + $values);
        $this->created[$table] = ($this->created[$table] ?? 0) + 1;
        return (int) $id;
    }
}

