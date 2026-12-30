<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StudentFeeAssignmentService
{
    public function __construct(private FinanceService $finance) {}

    private function permissions(): array
    {
        return [
            'groups' => $this->finance->allow('fees_group_assign.view'),
            'discounts' => $this->finance->allow('fees_discount_assign.view'),
        ];
    }

    private function checkSession(int $session): void
    {
        $this->finance->ensure($session === $this->finance->session(), 'Academic session changed. Reload before assigning fees.');
    }

    private function enrollment(int $student, int $enrollment): object
    {
        return $this->finance->register->enrolled()->where('s.id', $student)
            ->where('e.id', $enrollment)->firstOrFail(['e.id', 'p.class', 'p.section']);
    }

    private function groupOptions(): array
    {
        $groups = DB::table('fee_session_groups as sg')->join('fee_groups as g', 'g.id', '=', 'sg.fee_groups_id')
            ->where('sg.session_id', $this->finance->session())
            ->where('g.is_system', 0)->where('g.nature', '!=', 'custom')
            ->orderBy('g.name')->get(['sg.id', 'g.name', 'g.description', 'g.id as group_id']);
        $lines = DB::table('fee_groups_feetype as f')->join('feetype as t', 't.id', '=', 'f.feetype_id')
            ->where('f.session_id', $this->finance->session())
            ->whereIn('f.fee_session_group_id', $groups->pluck('id'))
            ->orderBy('f.due_date')->orderBy('f.id')->get(['f.id', 'f.fee_session_group_id', 'f.fee_groups_id', 't.type', 't.code', 'f.amount', 'f.due_date'])
            ->groupBy('fee_session_group_id');
        $out = [];
        foreach ($groups as $group) {
            $rows = $lines->get($group->id, collect());
            if ($rows->isEmpty() || $rows->contains(fn ($row) => (int) $row->fee_groups_id !== (int) $group->group_id)) {
                continue;
            }
            $total = 0;
            foreach ($rows as $line) {
                $total += FeeLedger::cents($line->amount);
                $line->amount = FeeLedger::money(FeeLedger::cents($line->amount));
            }
            // The ledger uses fee structures from the selected academic session.
            $out[$group->id] = ['id' => (int) $group->id, 'name' => $group->name, 'description' => $group->description,
                'amount' => FeeLedger::money($total), 'lines' => $rows->values(), 'selected' => false, 'locked' => false, 'reason' => null];
        }

        return $out;
    }

    private function discountOptions(): array
    {
        $out = [];
        foreach (DB::table('fees_discounts')->where('session_id', $this->finance->session())
            ->whereDate('expire_date', '>=', today())->where('discount_limit', '>', 0)
            ->orderBy('name')->get() as $row) {
            if (! in_array($row->type, ['fix', 'percentage'], true)) {
                continue;
            }
            $value = FeeLedger::cents($row->type === 'fix' ? $row->amount : $row->percentage);
            if ($value <= 0 || ($row->type === 'percentage' && $value > 10000)) {
                continue;
            }
            $out[$row->id] = $this->discountData($row);
        }

        return $out;
    }

    private function discountData(object $row): array
    {
        return ['id' => (int) $row->id, 'name' => $row->name, 'code' => $row->code,
            'type' => $row->type, 'amount' => (string) $row->amount, 'percentage' => (string) $row->percentage,
            'discount_limit' => (int) $row->discount_limit, 'expire_date' => $row->expire_date,
            'selected' => false, 'locked' => false, 'reason' => null];
    }

    private function assignedGroups(int $enrollment)
    {
        return DB::table('student_fees_master as a')->leftJoin('fee_session_groups as sg', 'sg.id', '=', 'a.fee_session_group_id')
            ->leftJoin('fee_groups as g', 'g.id', '=', 'sg.fee_groups_id')
            ->where('a.student_session_id', $enrollment)->orderBy('a.id')
            ->get(['a.id', 'a.is_system', 'a.amount', 'a.fee_session_group_id', 'sg.session_id', 'g.name', 'g.is_system as group_system', 'g.nature']);
    }

    private function assignedDiscounts(int $enrollment)
    {
        return DB::table('student_fees_discounts as a')->leftJoin('fees_discounts as d', 'd.id', '=', 'a.fees_discount_id')
            ->where('a.student_session_id', $enrollment)->orderBy('a.id')
            ->get(['a.id', 'a.fees_discount_id', 'a.status', 'a.payment_id', 'd.name', 'd.code', 'd.session_id',
                'd.type', 'd.amount', 'd.percentage', 'd.discount_limit', 'd.expire_date']);
    }

    private function lockedGroup(object $row): ?string
    {
        if ($row->is_system || $row->group_system || $row->nature === 'custom' || (int) $row->session_id !== $this->finance->session()) {
            return 'System, custom or historical assignment';
        }
        foreach (['student_fees_deposite', 'student_fees_processing', 'offline_fees_payments'] as $table) {
            if (DB::table($table)->where('student_fees_master_id', $row->id)->exists()) {
                return 'Linked payment history';
            }
        }

        return null;
    }

    private function lockedDiscount(object $row): ?string
    {
        if ((int) $row->session_id !== $this->finance->session() || ($row->status !== null && $row->status !== 'assigned')
            || ! empty($row->payment_id) || DB::table('student_applied_discounts')->where('student_fees_discount_id', $row->id)->exists()) {
            return 'Used or historical discount';
        }

        return null;
    }

    private function revision($groups, $discounts): string
    {
        return hash('sha256', json_encode([$groups->map(fn ($r) => [$r->id, $r->fee_session_group_id])->values(),
            $discounts->map(fn ($r) => [$r->id, $r->fees_discount_id])->values()], JSON_THROW_ON_ERROR));
    }

    public function admissionOptions(int $session): array
    {
        $this->finance->register->authorize('student.add');
        $this->checkSession($session);
        $can = $this->permissions();

        return ['session_id' => $session, 'permissions' => $can,
            'groups' => $can['groups'] ? array_values($this->groupOptions()) : [],
            'discounts' => $can['discounts'] ? array_values($this->discountOptions()) : []];
    }

    public function profile(int $student, int $enrollment, int $session): array
    {
        $this->finance->register->authorize('student.view');
        $this->checkSession($session);
        $entry = $this->enrollment($student, $enrollment);
        $forwarded = app(FeeCarryForwardService::class)->sourceIsForwarded($enrollment);
        $can = $this->permissions();
        $groups = $can['groups'] ? $this->groupOptions() : [];
        $discounts = $can['discounts'] ? $this->discountOptions() : [];
        $assignedGroups = $this->assignedGroups($enrollment);
        $assignedDiscounts = $this->assignedDiscounts($enrollment);
        if ($can['groups']) {
            foreach ($assignedGroups as $row) {
                $id = (int) $row->fee_session_group_id;
                $reason = $this->lockedGroup($row);
                $groups[$id] ??= ['id' => $id, 'name' => $row->name ?? 'Historical fee group #'.$id, 'description' => null,
                    'amount' => FeeLedger::money(FeeLedger::cents($row->amount)), 'lines' => []];
                $groups[$id]['selected'] = true;
                $groups[$id]['locked'] = ($groups[$id]['locked'] ?? false) || $reason !== null;
                $groups[$id]['reason'] = $reason ?? ($groups[$id]['reason'] ?? null);
            }
        }
        if ($can['discounts']) {
            foreach ($assignedDiscounts as $row) {
                $id = (int) $row->fees_discount_id;
                $reason = $this->lockedDiscount($row);
                $row->id = $id;
                $discounts[$id] ??= $this->discountData($row);
                $discounts[$id]['selected'] = true;
                $discounts[$id]['locked'] = ($discounts[$id]['locked'] ?? false) || $reason !== null;
                $discounts[$id]['reason'] = $reason ?? ($discounts[$id]['reason'] ?? null);
            }
        }

        $lockedReason = $forwarded ? 'The source enrollment balance was carried forward. Reconcile it before changing fee assignments.' : null;
        if ($forwarded) {
            $groups = array_filter($groups, fn ($row) => ! empty($row['selected']));
            $discounts = array_filter($discounts, fn ($row) => ! empty($row['selected']));
            foreach ($groups as &$row) { $row['locked'] = true; $row['reason'] = $lockedReason; }
            unset($row);
            foreach ($discounts as &$row) { $row['locked'] = true; $row['reason'] = $lockedReason; }
            unset($row);
        }
        // A scoped profile never exposes assignments from a different enrollment.
        return ['locked_reason' => $lockedReason, 'session_id' => $session, 'enrollment_id' => $enrollment, 'class' => $entry->class, 'section' => $entry->section,
            'permissions' => $can, 'revision' => $this->revision($this->assignedGroups($enrollment), $this->assignedDiscounts($enrollment)),
            'groups' => array_values($groups), 'discounts' => array_values($discounts)];
    }

    private function ids(Request $request): array
    {
        $input = $request->validate([
            'session_id' => 'required|integer|min:1',
            'fee_group_ids' => 'sometimes|array|max:500',
            'fee_group_ids.*' => 'required|integer|min:1|distinct',
            'fee_discount_ids' => 'sometimes|array|max:500',
            'fee_discount_ids.*' => 'required|integer|min:1|distinct',
        ]);

        return [(int) $input['session_id'], array_map('intval', $input['fee_group_ids'] ?? []),
            array_map('intval', $input['fee_discount_ids'] ?? [])];
    }

    public function saveFromAdmission(Request $request, int $studentId, int $enrollmentId): void
    {
        if (! $request->boolean('student_fee_assignment')) {
            return;
        }
        $this->finance->register->authorize('student.add');
        [$session, $groups, $discounts] = $this->ids($request);
        $this->sync($studentId, $enrollmentId, $session, $groups, $discounts, null, true);
    }

    public function update(Request $request, int $student, int $enrollment): array
    {
        $this->finance->register->authorize('student.view');
        [$session, $groups, $discounts] = $this->ids($request);
        $revision = $request->validate(['revision' => 'required|string|size:64'])['revision'];
        $this->sync($student, $enrollment, $session, $groups, $discounts, $revision, false);

        return ['message' => 'Fee groups and discounts saved. No payments were posted.'];
    }

    private function sync(int $student, int $enrollment, int $session, array $groups, array $discounts, ?string $revision, bool $addOnly): void
    {
        DB::transaction(function () use ($student, $enrollment, $session, $groups, $discounts, $revision, $addOnly) {
            $ctx = $this->finance->register->context;
            $ctx->lock();
            $this->checkSession($session);
            $this->enrollment($student, $enrollment);
            $this->finance->ensure(! app(FeeCarryForwardService::class)->sourceIsForwarded($enrollment),
                'This source enrollment balance was carried forward. Reconcile it before changing fee assignments.');
            $can = $this->permissions();
            abort_if(! $can['groups'] && $groups !== [], 403);
            abort_if(! $can['discounts'] && $discounts !== [], 403);
            $existingGroups = $this->assignedGroups($enrollment);
            $existingDiscounts = $this->assignedDiscounts($enrollment);
            if (! $addOnly) {
                abort_unless($can['groups'] || $can['discounts'], 403);
                $this->finance->ensure($revision === $this->revision($existingGroups, $existingDiscounts), 'Assignments changed. Refresh the profile and try again.');
            }

            if ($can['groups']) {
                $existing = $existingGroups->groupBy('fee_session_group_id');
                $available = $this->groupOptions();
                foreach ($groups as $id) {
                    if ($existing->has($id)) {
                        continue;
                    }
                    $this->finance->ensure(isset($available[$id]), 'Choose a valid fee group for this academic session.');
                    $created = DB::table('student_fees_master')->insertGetId(['student_session_id' => $enrollment,
                        'fee_session_group_id' => $id, 'is_system' => 0, 'amount' => '0.00', 'is_active' => 'yes']);
                    $ctx->audit('assign','student_fees_master',$created);
                }
                if (! $addOnly) {
                    foreach ($existingGroups as $row) {
                        if ((int) $row->fee_session_group_id <= 0 || in_array((int) $row->fee_session_group_id, $groups, true)) {
                            continue;
                        }
                        $this->finance->ensure($this->lockedGroup($row) === null, 'Fee groups linked to history or payments cannot be unassigned.');
                        DB::table('student_fees_master')->where('id', $row->id)->delete();
                        $ctx->audit('unassign','student_fees_master',$row->id);
                    }
                }
            }
            if ($can['discounts']) {
                $existing = $existingDiscounts->groupBy('fees_discount_id');
                $available = $this->discountOptions();
                foreach ($discounts as $id) {
                    if ($existing->has($id)) {
                        continue;
                    }
                    $this->finance->ensure(isset($available[$id]), 'Choose a valid unexpired discount for this academic session.');
                    $created = DB::table('student_fees_discounts')->insertGetId(['student_session_id' => $enrollment,
                        'fees_discount_id' => $id, 'status' => 'assigned', 'is_active' => 'yes']);
                    $ctx->audit('assign','student_fees_discounts',$created);
                }
                if (! $addOnly) {
                    foreach ($existingDiscounts as $row) {
                        if ((int) $row->fees_discount_id <= 0 || in_array((int) $row->fees_discount_id, $discounts, true)) {
                            continue;
                        }
                        $this->finance->ensure($this->lockedDiscount($row) === null, 'Used or historical discounts cannot be unassigned.');
                        DB::table('student_fees_discounts')->where('id', $row->id)->delete();
                        $ctx->audit('unassign','student_fees_discounts',$row->id);
                    }
                }
            }
        });
    }
}
