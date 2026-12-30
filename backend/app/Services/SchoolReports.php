<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class SchoolReports
{
    public function __construct(private StudentRegister $register) {}

    public function read(string $page, array $range): array
    {
        $grant = match ($page) {
            'students' => 'student_report','attendance' => 'attendance_report','staff' => 'staff_report','staff-attendance' => 'staff_attendance_report','payroll' => 'payroll_report',default => abort(404)
        };
        $this->register->authorize($grant.'.view');
        $totals = [];
        if ($page === 'students' || $page === 'attendance') {
            $query = $page === 'attendance' ? $this->register->sessionRecords() : $this->register->enrolled();
            $columns = ['s.admission_no', 's.firstname', 's.lastname', 'p.class', 'p.section'];
            if ($page === 'attendance') {
                $query->join('student_attendences as a', 'a.student_session_id', '=', 'e.id')->join('attendence_type as t', 't.id', '=', 'a.attendence_type_id');
                $columns = [...$columns, 'a.date', 't.type', 'a.remark'];
                $this->period($query, 'a.date', $range);
            }
            $rows = $query->orderBy('s.firstname')->get($columns)->map(fn ($r) => ['Admission' => $r->admission_no, 'Student' => trim("$r->firstname $r->lastname"), 'Class' => $r->class, 'Section' => $r->section] + ($page === 'attendance' ? ['Date' => $r->date, 'Status' => $r->type, 'Remark' => $r->remark] : []));
        } else {
            $query = DB::table('staff as s')->leftJoin('department as d', 'd.id', '=', 's.department')->leftJoin('staff_designation as j', 'j.id', '=', 's.designation');
            $columns = ['s.employee_id', 's.name', 's.surname', 'd.department_name', 'j.designation', 's.is_active'];
            if ($page === 'staff-attendance') {
                $query->join('staff_attendance as a', 'a.staff_id', '=', 's.id')->join('staff_attendance_type as t', 't.id', '=', 'a.staff_attendance_type_id');
                $columns = [...$columns, 'a.date', 't.type', 'a.remark'];
                $this->period($query, 'a.date', $range);
            }
            if ($page === 'payroll') {
                $query->join('staff_payslip as p', 'p.staff_id', '=', 's.id');
                $columns = [...$columns, 'p.month', 'p.year', 'p.net_salary', 'p.status', 'p.payment_date'];
                $this->period($query, 'p.payment_date', $range);
            }
            $rows = $query->orderBy('s.name')->get($columns)->map(fn ($r) => ['Number' => $r->employee_id, 'Employee' => trim("$r->name $r->surname"), 'Department' => $r->department_name, 'Designation' => $r->designation] + match ($page) {
                'staff-attendance' => ['Date' => $r->date, 'Status' => $r->type, 'Remark' => $r->remark],
                'payroll' => ['Period' => $r->month.' '.$r->year, 'Date' => $r->payment_date, 'Net salary' => $r->net_salary, 'Status' => $r->status],
                default => ['Employment' => $r->is_active ? 'Active' : 'Inactive']
            });
        }
        $totals['Records'] = $rows->count();
        if (str_contains($page, 'attendance')) {
            $totals += $rows->countBy('Status')->all();
        }
        if ($page === 'payroll') {
            $totals['Paid'] = FeeLedger::money($rows->where('Status', 'paid')->sum(fn ($r) => FeeLedger::cents($r['Net salary'])));
        }

        return ['rows' => $rows->all(), 'totals' => $totals, 'school' => DB::table('sch_settings')->first(['name', 'currency'])];
    }

    private function period($query, string $column, array $range): void
    {
        if (! empty($range['from'])) {
            $query->where($column, '>=', $range['from']);
        }
        if (! empty($range['to'])) {
            $query->where($column,'<=',$range['to']);
        }
        $query->orderByDesc($column);
    }
}
