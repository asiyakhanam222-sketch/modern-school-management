<?php

namespace App\Models;

class PersonnelRecord extends SchoolRecord
{
    public static function definitions(): array
    {
        $crud = ['add', 'edit', 'delete'];
        $name = ['Name', 'required|string|max:80'];
        $note = ['Note', 'nullable|string|max:250'];
        $date = ['Date', 'required|date_format:Y-m-d'];

        return [

            'departments' => ['department', 'department', ['department_name' => $name], false, $crud, ['department_name']],
            'designations' => ['staff_designation', 'designation', ['designation' => $name], false, $crud, ['designation']],
            'staff' => ['staff', 'staff', ['employee_id' => ['Employee number', 'required|string|max:100'], 'name' => ['First name', 'required|string|max:100|regex:/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u'], 'surname' => ['Last name', 'required|string|max:100|regex:/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u'], 'email' => ['Email', 'required|email|max:150'], 'contact_no' => ['Phone', 'required|string|digits:10'], 'dob' => ['Birth date', 'required|date_format:Y-m-d|before:today'], 'date_of_joining' => ['Joined', 'required|date_format:Y-m-d|after:dob'], 'department' => ['Department', 'required|integer', 'departments'], 'designation' => ['Designation', 'required|integer', 'designations'], 'is_active' => ['Employment', 'required|integer', 'active']], false, ['add', 'edit'], ['employee_id', 'email']],
            'roles' => ['staff_roles', 'superadmin', ['staff_id' => ['Employee', 'required|integer', 'unlinked'], 'role_id' => ['Staff role', 'required|integer', 'roles']], false, ['add', 'edit', 'delete'], ['staff_id']],
            'attendance-types' => ['staff_attendance_type', 'staff_attendance', ['type' => $name, 'key_value' => ['Short label', 'required|alpha_num|max:8']], false, ['add', 'edit'], ['type', 'key_value']],
            'attendance' => ['staff_attendance', 'staff_attendance', ['staff_id' => ['Employee', 'required|integer', 'staff'], 'date' => ['Date', 'required|date_format:Y-m-d|before_or_equal:today'], 'staff_attendance_type_id' => ['Status', 'required|integer', 'attendance-types'], 'remark' => ['Remark', 'nullable|string|max:200']], false, ['add', 'edit'], ['staff_id,date']],
            'leave-types' => ['leave_types', 'leave_types', ['type' => $name], false, $crud, ['type']],
            'allowances' => ['staff_leave_details', 'approve_leave_request', ['staff_id' => ['Employee', 'required|integer', 'staff'], 'leave_type_id' => ['Leave type', 'required|integer', 'leave-types'], 'alloted_leave' => ['Days allowed', 'required|integer|min:0|max:366']], true, $crud, ['staff_id,leave_type_id']],
            'requests' => ['staff_leave_request', 'apply_leave', ['leave_type_id' => ['Leave type', 'required|integer', 'leave-types'], 'leave_from' => ['From', 'required|date_format:Y-m-d'], 'leave_to' => ['Through', 'required|date_format:Y-m-d|after_or_equal:leave_from'], 'employee_remark' => ['Reason', 'required|string|max:200']], true, ['add']],
            'leave' => ['staff_leave_request', 'approve_leave_request', ['staff_id' => ['Employee', 'required|integer', 'staff'], 'leave_type_id' => ['Leave type', 'required|integer', 'leave-types'], 'leave_from' => ['From', 'required|date_format:Y-m-d'], 'leave_to' => ['Through', 'required|date_format:Y-m-d|after_or_equal:leave_from'], 'employee_remark' => ['Reason', 'required|string|max:200'], 'status' => ['Decision', 'required|string', 'status'], 'admin_remark' => ['Decision note', 'nullable|string|max:200']], true, ['edit']],
            'payroll' => ['staff_payslip', 'staff_payroll', ['staff_id' => ['Employee', 'required|integer', 'staff'], 'month' => ['Month', 'required|string', 'months'], 'year' => ['Year', 'required|integer|min:1900|max:2200'], 'basic' => ['Basic', 'required|numeric|decimal:0,2|min:0|max:99999999'], 'total_allowance' => ['Allowances', 'required|numeric|decimal:0,2|min:0|max:99999999'], 'total_deduction' => ['Deductions including leave', 'required|numeric|decimal:0,2|min:0|max:99999999'], 'leave_deduction' => ['Leave portion', 'required|integer|min:0|lte:total_deduction'], 'tax' => ['Tax', 'required|numeric|decimal:0,2|min:0|max:99999999'], 'status' => ['Status', 'required|string', 'payment'], 'payment_mode' => ['Method', 'required|string', 'methods'], 'payment_date' => ['Statement or payment date', 'required|date_format:Y-m-d|before_or_equal:today'], 'remark' => ['Note', 'nullable|string|max:200']], false, $crud, ['staff_id,month,year']],
        ];
    }
}
