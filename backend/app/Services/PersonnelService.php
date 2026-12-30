<?php

namespace App\Services;

use App\Models\PersonnelRecord;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class PersonnelService extends RecordService
{
    protected const MODEL = PersonnelRecord::class;

    public function actions(string $key): array
    {
        $a = parent::actions($key);
        if ($key === 'roles') {
            abort_unless($this->allow('*'), 403);

            return ['add', 'edit', 'delete'];
        }
        if ($key === 'payroll' && in_array('add', $a)) {
            $a[] = 'edit';
        }

        return $a;
    }

    public function query(string $key)
    {
        $q = parent::query($key);
        if ($key === 'requests') {
            $q->where('staff_id', request()->user()->staff_id);
        }
        if ($key === 'roles') {
            $q->whereIn('staff_id', array_keys($this->options('unlinked')))->where('role_id', '!=', 7);
        }

        return $q;
    }

    public function options(string $key): array
    {
        switch ($key) {
            case 'unlinked':
            case 'staff':
                $q = DB::table('staff');
                if ($key === 'unlinked') {
                    $q->whereNotIn('id', DB::table('users')->whereNotNull('staff_id')->select('staff_id'))->whereNotIn('id', DB::table('staff_roles')->where('role_id', 7)->select('staff_id'));
                }

                return $q->orderBy('name')->get(['id', 'employee_id', 'name', 'surname'])->mapWithKeys(fn ($r) => [$r->id => trim("$r->employee_id · $r->name $r->surname")])->all();
            case 'active':return [1 => 'Active', 0 => 'Inactive'];
            case 'roles':return DB::table('roles')->where('id', '!=', 7)->where('is_superadmin', 0)->pluck('name', 'id')->all();
            case 'departments':return $this->query($key)->pluck('department_name', 'id')->all();
            case 'designations':return $this->query($key)->pluck('designation', 'id')->all();
            case 'attendance-types':
            case 'leave-types':return $this->query($key)->where('is_active', 'yes')->pluck('type', 'id')->all();
            case 'status':return ['pending' => 'Pending', 'approved' => 'Approved', 'disapprove' => 'Declined'];
            case 'months':return collect(range(1, 12))->mapWithKeys(fn ($i) => [date('F', mktime(0, 0, 0, $i, 1)) => date('F', mktime(0, 0, 0, $i, 1))])->all();
            case 'payment':return ['generated' => 'Generated', 'paid' => 'Paid'];
            case 'methods':return ['Cash' => 'Cash', 'Bank Transfer' => 'Bank transfer', 'Cheque' => 'Cheque'];
        }
        abort(404);
    }

    public function index(string $key): array
    {
        $result = parent::index($key);
        if ($key === 'payroll') {
            $result['school'] = DB::table('sch_settings')->first(['name', 'currency']);
            $net = $this->query($key)->pluck('net_salary', 'id');
            foreach ($result['rows'] as $row) {
                $row->_extra = ['Net salary' => $net[$row->id]];
                $row->_document = ['Payslip' => $row->id, 'Employee' => $result['choices']['staff'][$row->staff_id], 'Period' => $row->month.' '.$row->year, 'Basic' => $row->basic, 'Allowances' => $row->total_allowance, 'Deductions' => $row->total_deduction, 'Leave included' => $row->leave_deduction, 'Tax' => $row->tax, 'Net salary' => $net[$row->id], 'Status' => $row->status, 'Date' => $row->payment_date, 'Method' => $row->payment_mode];
                $row->_locked = $row->status === 'paid';
            }
        }
        if (in_array($key, ['requests', 'leave'])) {
            $requests = $this->query($key)->get()->keyBy('id');
            foreach ($result['rows'] as $row) {
                $r = $requests[$row->id];
                $row->_extra = ['Days' => $r->leave_days] + ($key === 'requests' ? ['Status' => $r->status, 'Decision' => $r->admin_remark] : []);
                $row->_locked = $r->status !== 'pending' || $r->staff_id == request()->user()->staff_id;
            }
        }

        return $result;
    }

    public function guard(string $key, object $old, bool $delete): void
    {
        if ($key === 'payroll') {
            $this->ensure($old->status === 'generated', 'Paid salaries cannot be changed.');
            $this->unused(['payslip_allowance' => 'payslip_id'], $old->id);
        }
        if ($key === 'staff') {
            $this->ensure(! DB::table('staff_roles')->where('staff_id', $old->id)->where('role_id', 7)->exists(), 'Super Admin identities are protected.');
        }
        if ($key === 'allowances') {
            $this->ensure(! $this->query('leave')->where('staff_id', $old->staff_id)->where('leave_type_id', $old->leave_type_id)->whereIn('status', ['pending', 'approved'])->exists(), 'An allowance with leave activity cannot be removed or reassigned.');
        }
        if (! $delete) {
            return;
        }
        $this->unused(match ($key) {
            'departments' => ['staff' => 'department'],'designations' => ['staff' => 'designation'],
            'leave-types' => ['staff_leave_details' => 'leave_type_id', 'staff_leave_request' => 'leave_type_id'],default => []
        }, $old->id);
    }

    public function prepare(string $key, array $data, ?object $old): array
    {
        if (in_array($key, ['departments', 'designations', 'attendance-types', 'leave-types'])) {
            $data['is_active'] = 'yes';
        }
        if ($key === 'staff') {
            if (! $old) {
                $data += array_fill_keys(explode(' ', 'qualification work_exp father_name mother_name emergency_contact_no marital_status local_address permanent_address note image password gender account_title bank_account_no bank_name ifsc_code bank_branch payscale epf_no contract_type shift location facebook twitter linkedin instagram resume joining_letter resignation_letter other_document_name other_document_file verification_code'), '');
                $data += ['lang_id' => 4, 'user_id' => 0];
            } elseif ((int) $old->is_active !== (int) $data['is_active']) {
                $this->register->authorize('disable_staff.view');
                $this->ensure($old->id != request()->user()->staff_id, 'You cannot disable your own account.');
            }
        }
        if ($key === 'roles') {
            $this->ensure(! DB::table('staff_roles')->where('staff_id', $data['staff_id'])->when($old, fn ($q) => $q->where('id', '!=', $old->id))->exists(), 'Staff already has a role.');
            $data['is_active'] = 1;
        }
        if ($key === 'attendance') {
            if (! $old) {
                $data['created_at'] = now();
            }$data['is_active'] = 1;
            $data['remark'] ??= '';
        }
        if ($key === 'requests') {
            $staff = request()->user()->staff_id;
            $start = Carbon::parse($data['leave_from']);
            $days = 1 + (int) $start->diffInDays($data['leave_to']);
            $type = $data['leave_type_id'];
            $this->ensure(! $this->query('leave')->where('staff_id', $staff)->whereIn('status', ['approved', 'pending'])->where('leave_from', '<=', $data['leave_to'])->where('leave_to', '>=', $data['leave_from'])->exists(), 'Leave overlaps an existing request.');
            $quota = $this->query('allowances')->where('staff_id', $staff)->where('leave_type_id', $type)->value('alloted_leave');
            $used = $this->query('leave')->where('staff_id', $staff)->where('leave_type_id', $type)->whereIn('status', ['approved', 'pending'])->sum('leave_days');
            $this->ensure($quota !== null && $days + $used <= $quota, 'Leave exceeds the assigned allowance.');
            $data += ['staff_id' => $staff, 'applied_by' => $staff, 'date' => today(), 'document_file' => '', 'admin_remark' => '', 'status' => 'pending', 'leave_days' => $days];
        }
        if ($key === 'leave') {
            $this->ensure($old->status === 'pending' && $old->staff_id != request()->user()->staff_id, 'Only another staff member can decide a pending request.');
            $this->ensure($data['status'] !== 'pending', 'Select a final decision.');
            $data = ['status' => $data['status'], 'admin_remark' => $data['admin_remark'] ?? '', 'approve_date' => today()];
        }
        if ($key === 'payroll') {
            $net = FeeLedger::cents($data['basic']) + FeeLedger::cents($data['total_allowance']) - FeeLedger::cents($data['total_deduction']) - FeeLedger::cents($data['tax']);
            $this->ensure($net >= 0 && $net <= 9999999999,'Check deductions and net salary.');
            $data['net_salary'] = FeeLedger::money($net);
            $data['generated_by'] = request()->user()->staff_id;
            $data['remark'] ??= '';
        }

        return $data;
    }
}
