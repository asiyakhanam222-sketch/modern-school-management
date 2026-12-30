<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class FeeCarryForwardService
{
    private const GROUP = 'Balance Master';
    private const TYPE = 'Previous Session Balance';

    public function __construct(private StudentRegister $register) {}

    private function ensure(bool $condition, string $field, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }

    public static function ready(): bool
    {
        return Schema::hasTable('fee_carry_forwards');
    }

    /**
     * Read-only shared financial guard. Deliberately independent of the
     * request's selected session. Legacy balance assignments lack provenance:
     * conservatively protect the immediately preceding enrollment from
     * further collection as long as a positive system balance exists.
     */
    public static function sourceIsForwarded(int $enrollmentId): bool
    {
        if (self::ready() && DB::table('fee_carry_forwards')->where('active_source_enrollment_id', $enrollmentId)->exists()) {
            return true;
        }
        $source = DB::table('student_session')->where('id', $enrollmentId)->first(['student_id', 'session_id']);
        if (! $source || ! $source->session_id) {
            return false;
        }
        $next = DB::table('academic_sessions')->where('id', '>', $source->session_id)->min('id');
        if (! $next) return false;
        return DB::table('student_fees_master as m')
            ->join('student_session as e', 'e.id', '=', 'm.student_session_id')
            ->join('fee_session_groups as sg', 'sg.id', '=', 'm.fee_session_group_id')
            ->join('fee_groups as g', 'g.id', '=', 'sg.fee_groups_id')
            ->where('e.student_id', $source->student_id)->where('e.session_id', $next)->where('sg.session_id', $next)
            ->where('g.name', self::GROUP)->where('g.is_system', 1)->where('m.is_system', 1)
            ->whereRaw('CAST(m.amount AS DECIMAL(10,2)) > 0')->exists();
    }

    private function sessions(): array
    {
        $target = $this->register->context->required();
        $current = DB::table('academic_sessions')->where('id', $target)->firstOrFail(['id', 'session']);
        // Exact original getPreSession order (previous existing session ID).
        $previous = DB::table('academic_sessions')->where('id', '<', $target)->orderByDesc('id')->first(['id', 'session']);
        return [$current, $previous];
    }

    private function authorize(bool $write = false): void
    {
        $this->register->authorize('fees_carry_forward.view');
        if ($write) {
            abort_if($this->register->context->restricted(), 403, 'Carry-forward posting requires unrestricted school accounting access.');
            abort_unless(self::ready(), 503, 'Carry-forward accounting setup is awaiting its database migration.');
        }
    }

    private function config(int $target): array
    {
        $groups = DB::table('fee_groups')->where('name', self::GROUP)->get(['id', 'is_system']);
        $types = DB::table('feetype')->where(fn ($q) => $q->where('type', self::TYPE)->orWhere('code', self::TYPE))->get(['id', 'is_system', 'type', 'code']);
        $this->ensure($groups->count() <= 1 && $types->count() <= 1, 'configuration', 'Duplicate system balance fee definitions need finance review.');
        $group = $groups->first();
        $type = $types->first();
        $this->ensure(! $group || (int) $group->is_system === 1, 'configuration', 'The balance group name is already used by a regular fee.');
        $this->ensure(! $type || ((int) $type->is_system === 1 && $type->type === self::TYPE && $type->code === self::TYPE), 'configuration', 'The balance type or code is already used by an incompatible fee.');
        $sessionGroup = $group ? DB::table('fee_session_groups')->where('fee_groups_id', $group->id)->where('session_id', $target)->get(['id'])->all() : [];
        $this->ensure(count($sessionGroup) <= 1, 'configuration', 'Duplicate target system fee groups require finance review.');
        $sg = $sessionGroup[0] ?? null;
        $line = $sg ? DB::table('fee_groups_feetype')->where('fee_session_group_id', $sg->id)->get(['id', 'session_id', 'fee_groups_id', 'feetype_id', 'due_date'])->all() : [];
        $this->ensure(count($line) <= 1, 'configuration', 'The target balance group has multiple fee lines; reconcile before carrying.');
        $line = $line[0] ?? null;
        $this->ensure(! $line || ($type && (int) $line->session_id === $target && (int) $line->fee_groups_id === (int) $group->id && (int) $line->feetype_id === (int) $type->id),
            'configuration', 'An incompatible target balance fee line exists.');
        if ($sg && ! $line) {
            $this->ensure(! DB::table('student_fees_master')->where('fee_session_group_id', $sg->id)->exists(),
                'configuration', 'Existing balance assignments lack their fee line. Reconcile before carrying.');
        }
        if ($line) {
            $this->ensure(is_string($line->due_date) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $line->due_date), 'configuration', 'Existing balance fee has no valid due date. Reconcile before carrying.');
        }
        return ['group' => $group?->id, 'type' => $type?->id, 'session_group' => $sg?->id, 'line' => $line?->id,
            'due_date' => $line?->due_date];
    }

    private function createConfig(int $target, string $due): array
    {
        $cfg = $this->config($target);
        if ($cfg['line']) {
            $this->ensure($cfg['due_date'] === $due, 'due_date', 'This session already has one shared carry-forward due date. Existing charges were not changed.');
            return $cfg;
        }
        $group = $cfg['group'] ?? DB::table('fee_groups')->insertGetId(['name' => self::GROUP, 'is_system' => 1, 'nature' => 'regular', 'is_active' => 'yes']);
        $type = $cfg['type'] ?? DB::table('feetype')->insertGetId(['type' => self::TYPE, 'code' => self::TYPE, 'is_system' => 1, 'nature' => 'regular', 'is_active' => 'yes']);
        $sg = $cfg['session_group'] ?? DB::table('fee_session_groups')->insertGetId(['fee_groups_id' => $group, 'session_id' => $target, 'is_active' => 'yes']);
        $line = DB::table('fee_groups_feetype')->insertGetId(['fee_session_group_id' => $sg, 'fee_groups_id' => $group, 'feetype_id' => $type,
            'session_id' => $target, 'amount' => '0.00', 'due_date' => $due, 'is_active' => 'yes']);
        return ['group' => $group, 'type' => $type, 'session_group' => $sg, 'line' => $line, 'due_date' => $due];
    }

    private function hash(array $value): string
    {
        return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR));
    }

    private function pending(array $masters): bool
    {
        if (! $masters) return false;
        return DB::table('offline_fees_payments')->whereIn('student_fees_master_id', $masters)
                ->where(fn ($q) => $q->whereNull('is_active')->orWhere('is_active', '0'))->exists()
            || DB::table('student_fees_processing')->whereIn('student_fees_master_id', $masters)->exists();
    }

    private function referenced(int $master): bool
    {
        foreach (['student_fees_deposite', 'student_fees_processing', 'offline_fees_payments'] as $table) {
            if (DB::table($table)->where('student_fees_master_id', $master)->exists()) return true;
        }
        return false;
    }

    /** Original carry-forward: regular assigned assessment incl. a prior
     * system balance, less received principal + discounts; excludes fines,
     * transport fee rows and unapplied discounts. Use integer cents only. */
    private function sourceBalance(int $source, int $session): array
    {
        $masters = DB::table('student_fees_master')->where('student_session_id', $source)->orderBy('id')
            ->get(['id', 'fee_session_group_id', 'is_system', 'amount']);
        $seen = [];
        $snapshot = [];
        $assessed = $paid = $discount = 0;
        foreach ($masters as $master) {
            $gid = (int) $master->fee_session_group_id;
            $this->ensure($gid > 0 && ! isset($seen[$gid]), 'fees', 'Missing or duplicate source fee assignments.');
            $seen[$gid] = true;
            $group = DB::table('fee_session_groups as sg')->join('fee_groups as g', 'g.id', '=', 'sg.fee_groups_id')
                ->where('sg.id', $gid)->where('sg.session_id', $session)->first(['g.id', 'g.is_system']);
            $this->ensure($group !== null && (int) $group->is_system === (int) $master->is_system, 'fees', 'Inconsistent source fee group or session.');
            $lines = DB::table('fee_groups_feetype')->where('fee_session_group_id', $gid)->orderBy('id')
                ->get(['id', 'session_id', 'fee_groups_id', 'feetype_id', 'amount', 'due_date']);
            $this->ensure($lines->isNotEmpty() && (! $master->is_system || $lines->count() === 1), 'fees', 'Invalid source fee structure.');
            $deposits = DB::table('student_fees_deposite')->where('student_fees_master_id', $master->id)->orderBy('id')
                ->get(['id', 'fee_groups_feetype_id', 'student_transport_fee_id', 'amount_detail']);
            foreach ($deposits as $deposit) {
                $this->ensure(empty($deposit->student_transport_fee_id) && $lines->contains(fn ($line) => (int) $line->id === (int) $deposit->fee_groups_feetype_id),
                    'fees', 'Unmatched source payment history.');
            }
            foreach ($lines as $line) {
                $this->ensure((int) $line->session_id === $session && (int) $line->fee_groups_id === (int) $group->id
                    && DB::table('feetype')->where('id', $line->feetype_id)->exists(), 'fees', 'Invalid source fee line.');
                $principal = FeeLedger::cents($master->is_system ? $master->amount : $line->amount);
                $assessed += $principal;
                $deposit = $deposits->filter(fn ($d) => (int) $d->fee_groups_feetype_id === (int) $line->id)->values();
                $this->ensure($deposit->count() <= 1, 'fees', 'Duplicate receipts require reconciliation.');
                $entries = [];
                if ($deposit->isNotEmpty()) {
                    $entries = json_decode((string) $deposit[0]->amount_detail, true);
                    $this->ensure(is_array($entries), 'fees', 'Unreadable source payment history.');
                    foreach ($entries as $i => $entry) {
                        $this->ensure(is_array($entry) && ctype_digit((string) $i) && (int) $i > 0 && isset($entry['amount'], $entry['date']), 'fees', 'Invalid source receipt.');
                        $p = FeeLedger::cents($entry['amount']);
                        $d = FeeLedger::cents($entry['amount_discount'] ?? 0);
                        $this->ensure(!isset($entry['voided_at']) || ($p === 0 && $d === 0), 'fees', 'Void receipt requires reconciliation.');
                        $paid += $p;
                        $discount += $d;
                    }
                }
                $snapshot[] = ['master' => (int) $master->id, 'group' => $gid, 'line' => (int) $line->id,
                    'charge' => $principal, 'due_date' => $line->due_date, 'receipt_id' => $deposit[0]->id ?? null, 'entries' => $entries];
            }
        }
        $balance = $assessed - $paid - $discount;
        $this->ensure($balance <= 9999999999, 'fees', 'Source balance exceeds the supported fee amount limit.');
        $this->ensure(! $this->pending($masters->pluck('id')->all()), 'fees', 'Resolve pending offline or online payment processing before carrying this balance.');
        return ['assessed' => $assessed, 'paid' => $paid, 'discount' => $discount, 'balance' => $balance, 'revision' => $this->hash($snapshot)];
    }

    private function rows(int $pair, int $target)
    {
        $pairRow = $this->register->context->pair($pair);
        return $this->register->enrolled()->where('e.session_id', $target)->where('e.class_id', $pairRow->class_id)
            ->where('e.section_id', $pairRow->section_id)->orderBy('s.firstname')->orderBy('s.id')->orderBy('e.id')
            ->select(['s.id as student_id', 's.admission_no', 's.firstname', 's.middlename', 's.lastname', 's.roll_no', 's.father_name', 's.admission_date', 'e.id as enrollment_id']);
    }

    private function row(object $student, int $target, ?int $source, array $cfg): array
    {
        $row = ['enrollment_id' => (int) $student->enrollment_id, 'student_id' => (int) $student->student_id,
            'admission_no' => $student->admission_no, 'name' => trim(implode(' ', array_filter([$student->firstname, $student->middlename, $student->lastname]))),
            'roll_no' => $student->roll_no, 'father_name' => $student->father_name, 'admission_date' => $student->admission_date,
            'source_enrollment_id' => null, 'assessed' => null, 'paid' => null, 'discount' => null, 'balance' => null,
            'carried' => null, 'source_revision' => null, 'revision' => null, 'carry_id' => null, 'can_reverse' => false, 'status' => 'blocked', 'reason' => null];
        $active = self::ready() ? DB::table('fee_carry_forwards')->where('active_target_enrollment_id', $student->enrollment_id)->first() : null;
        $last = self::ready() ? DB::table('fee_carry_forwards')->where('target_enrollment_id', $student->enrollment_id)->orderByDesc('id')->first() : null;
        $assigned = $cfg['session_group'] ? DB::table('student_fees_master')->where('student_session_id', $student->enrollment_id)
            ->where('fee_session_group_id', $cfg['session_group'])->get(['id', 'is_system', 'amount']) : collect();
        if ($assigned->count() > 1 || ($assigned->isNotEmpty() && (int) $assigned[0]->is_system !== 1)) {
            return array_replace($row, ['reason' => 'Duplicate or incompatible target assignments require finance review.']);
        }
        $master = $assigned->first();
        $masterAmount = null;
        if ($master) {
            try {
                $masterAmount = FeeLedger::cents($master->amount);
                $row['carried'] = FeeLedger::money($masterAmount);
            } catch (ValidationException $error) {
                return array_replace($row, ['reason' => 'Invalid target balance amount. Review in Finance.']);
            }
        }
        if ($active) {
            $row['carry_id'] = (int) $active->id;
            $row['status'] = 'assigned';
            $row['can_reverse'] = $master && (int) $master->id === (int) $active->target_fee_master_id
                && $masterAmount === FeeLedger::cents($active->amount) && $cfg['due_date'] === $active->due_date
                && ! $this->referenced((int) $master->id) && ! self::sourceIsForwarded((int) $student->enrollment_id);
            $row['reason'] = $row['can_reverse'] ? 'Previously assigned. A reviewed, uncollected carry may be reversed.' : 'Assigned; receipt, payment or later carry history prevents reversal.';
        } elseif ($master && (! $last || ! $last->cancelled_at || (int) $last->target_fee_master_id !== (int) $master->id || $masterAmount !== 0)) {
            $row['status'] = 'legacy';
            $row['reason'] = 'Existing legacy or untracked balance assignment. Finance must reconcile it; no overwrite permitted.';
        }
        if ($source === null) {
            if ($row['status'] === 'blocked') $row['reason'] = 'No previous academic session.';
            return $row;
        }
        $previous = DB::table('student_session')->where('student_id', $student->student_id)->where('session_id', $source)->get(['id']);
        $targetCount = DB::table('student_session')->where('student_id', $student->student_id)->where('session_id', $target)->where('is_leave', 0)->count();
        if ($previous->count() !== 1 || $targetCount !== 1) {
            if ($row['status'] === 'blocked') {
                $row['status'] = $previous->isEmpty() ? 'no_source' : 'blocked';
                $row['reason'] = $previous->isEmpty() ? 'No previous-session enrollment.' : 'Multiple source or active target enrollments require finance review.';
            }
            return $row;
        }
        $sourceId = (int) $previous[0]->id;
        $row['source_enrollment_id'] = $sourceId;
        try {
            $calc = $this->sourceBalance($sourceId, $source);
        } catch (ValidationException $error) {
            if ($row['status'] === 'blocked') $row['reason'] = collect($error->errors())->flatten()->first();
            return $row;
        }
        foreach (['assessed','paid','discount','balance'] as $key) $row[$key] = FeeLedger::money($calc[$key]);
        $row['source_revision'] = $calc['revision'];
        $row['revision'] = $this->hash([$target, $source, (int) $student->enrollment_id, $sourceId, $calc['revision'], $cfg,
            $master ? [(int) $master->id, (string) $master->amount] : null, $last ? [(int) $last->id, $last->cancelled_at] : null]);
        if (in_array($row['status'], ['assigned','legacy'], true)) {
            if ($active && $active->source_revision !== $calc['revision']) {
                $row['reason'] = 'Source ledger differs from the confirmed carry snapshot. Finance review required before collecting further.';
            }
            return $row;
        }
        if (self::sourceIsForwarded($sourceId)) {
            $row['reason'] = 'Source balance is already carried to another enrollment.';
            return $row;
        }
        if ($master && $this->referenced((int) $master->id)) {
            $row['reason'] = 'Target balance has linked financial records.';
            return $row;
        }
        if ($calc['balance'] <= 0) {
            $row['status'] = 'clear';
            $row['reason'] = $calc['balance'] < 0 ? 'Net credit; review separately, no negative carry.' : 'No outstanding regular fees.';
            return $row;
        }
        $row['status'] = 'eligible';
        $row['reason'] = 'Outstanding balance may be carried.';
        return $row;
    }

    private function reverseRevision(object $carry): string
    {
        return $this->hash([(int) $carry->id, (string) $carry->amount, $carry->due_date,
            $carry->cancelled_at, (int) $carry->target_fee_master_id]);
    }

    public function preview(Request $request): array
    {
        $this->authorize();
        $data = $request->validate(['pair' => 'nullable|integer|min:1', 'q' => 'nullable|string|max:100', 'page' => 'nullable|integer|min:1|max:100000']);
        [$current,$previous] = $this->sessions();
        $target = (int) $current->id;
        $source = $previous ? (int) $previous->id : null;
        $cfg = $this->config($target);
        $days = (int) (DB::table('sch_settings')->orderBy('id')->value('fee_due_days') ?? 0);
        $rows = [];
        $total = 0;
        $page = 1;
        $last = 1;
        if (! empty($data['pair'])) {
            $q = $this->rows((int) $data['pair'], $target);
            if (! empty($data['q'])) {
                $term = '%'.$data['q'].'%';
                $q->where(fn ($w) => $w->where('s.firstname', 'like', $term)->orWhere('s.lastname', 'like', $term)->orWhere('s.admission_no', 'like', $term));
            }
            $result = $q->paginate(25);
            $total = $result->total();
            $page = $result->currentPage();
            $last = $result->lastPage();
            foreach ($result->items() as $student) {
                $row = $this->row($student, $target, $source, $cfg);
                if ($row['carry_id'] !== null) {
                    $carry = DB::table('fee_carry_forwards')->where('id', $row['carry_id'])->first();
                    $row['reverse_revision'] = $this->reverseRevision($carry);
                }
                $rows[] = $row;
            }
        }
        return ['target_session' => $current, 'source_session' => $previous, 'migration_ready' => self::ready(),
            'can_write' => self::ready() && ! $this->register->context->restricted(),
            'default_due_date' => $cfg['due_date'] ?? today()->addDays(max(0,min(3650,$days)))->toDateString(),
            'shared_due_date' => $cfg['due_date'], 'pairs' => $this->register->pairs()->orderBy('c.class')->orderBy('sec.section')->get(['cs.id','c.class','sec.section']),
            'rows' => $rows, 'total' => $total, 'page' => $page, 'last_page' => $last];
    }

    public function apply(Request $request): array
    {
        $this->authorize(true);
        $data = $request->validate([
            'session_id' => 'required|integer', 'source_session_id' => 'required|integer', 'pair' => 'required|integer|min:1',
            'due_date' => 'required|date_format:Y-m-d', 'confirmation' => 'required|in:CARRY',
            'rows' => 'required|array|min:1|max:25', 'rows.*.enrollment_id' => 'required|integer|distinct|min:1',
            'rows.*.revision' => 'required|string|regex:/^[a-f0-9]{64}$/D',
        ]);
        return DB::transaction(function () use ($data) {
            $ctx = $this->register->context;
            $ctx->lock();
            [$current,$previous] = $this->sessions();
            abort_if((int) $current->id !== (int) $data['session_id'] || ! $previous || (int) $previous->id !== (int) $data['source_session_id'], 409, 'Academic session changed. Reload before carrying.');
            $target = (int) $current->id;
            $source = (int) $previous->id;
            $cfg = $this->config($target);
            if ($cfg['due_date']) {
                $this->ensure($cfg['due_date'] === $data['due_date'], 'due_date', 'This session already has a shared carry-forward due date.');
            }
            $plan = [];
            $skipped = 0;
            foreach ($data['rows'] as $item) {
                $student = $this->rows((int) $data['pair'], $target)->where('e.id', $item['enrollment_id'])->firstOrFail();
                $already = DB::table('fee_carry_forwards')->where('active_target_enrollment_id', $student->enrollment_id)->first();
                if ($already && hash_equals($already->preview_revision, $item['revision'])
                    && (int) $already->source_session_id === $source && $already->due_date === $data['due_date']) {
                    // Exact retry of a previously confirmed operation only.
                    $skipped++;
                    continue;
                }
                $row = $this->row($student, $target, $source, $cfg);
                $this->ensure($row['status'] === 'eligible', 'rows', ($row['reason'] ?? 'Not eligible').' '.$row['admission_no']);
                $this->ensure(is_string($row['revision']) && hash_equals($row['revision'], $item['revision']), 'rows', 'Ledger changed. Refresh preview before carrying '.$row['admission_no'].'.');
                $plan[] = $row;
            }
            if (! $plan) return ['created' => 0, 'already_applied' => $skipped, 'message' => 'Requested balances were already carried.'];
            $cfg = $this->createConfig($target, $data['due_date']);
            $total = 0;
            foreach ($plan as $row) {
                $existing = DB::table('student_fees_master')->where('student_session_id', $row['enrollment_id'])
                    ->where('fee_session_group_id', $cfg['session_group'])->first();
                if ($existing) {
                    // Only an explicitly cancelled, unreferenced zero master
                    // could have passed row() eligibility. Retain its ID.
                    DB::table('student_fees_master')->where('id', $existing->id)->update(['amount' => $row['balance'], 'is_active' => 'yes']);
                    $master = $existing->id;
                } else {
                    $master = DB::table('student_fees_master')->insertGetId(['student_session_id' => $row['enrollment_id'],
                        'fee_session_group_id' => $cfg['session_group'], 'is_system' => 1, 'amount' => $row['balance'], 'is_active' => 'yes']);
                }
                $id = DB::table('fee_carry_forwards')->insertGetId([
                    'source_session_id' => $source, 'target_session_id' => $target,
                    'source_enrollment_id' => $row['source_enrollment_id'], 'target_enrollment_id' => $row['enrollment_id'],
                    'active_source_enrollment_id' => $row['source_enrollment_id'], 'active_target_enrollment_id' => $row['enrollment_id'],
                    'target_fee_master_id' => $master, 'amount' => $row['balance'], 'due_date' => $data['due_date'],
                    'source_revision' => $row['source_revision'], 'preview_revision' => $row['revision'], 'created_by' => request()->user()->staff_id,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $ctx->audit('carry forward', 'fee_carry_forwards', $id);
                $total += FeeLedger::cents($row['balance']);
            }
            return ['created' => count($plan), 'already_applied' => $skipped, 'amount' => FeeLedger::money($total), 'message' => 'Outstanding fees carried to the destination session. Source regular charges are locked.'];
        });
    }

    public function reverse(Request $request, int $id): array
    {
        $this->authorize(true);
        $data = $request->validate(['session_id' => 'required|integer', 'pair' => 'required|integer|min:1',
            'revision' => 'required|string|regex:/^[a-f0-9]{64}$/D', 'reason' => 'required|string|min:5|max:500', 'confirmation' => 'required|in:REVERSE']);
        return DB::transaction(function () use ($id, $data) {
            $ctx = $this->register->context;
            $ctx->lock();
            $target = $ctx->required();
            abort_if($target !== (int) $data['session_id'], 409, 'Academic session changed.');
            $carry = DB::table('fee_carry_forwards')->where('id', $id)->where('target_session_id', $target)->firstOrFail();
            $this->rows((int) $data['pair'], $target)->where('e.id', $carry->target_enrollment_id)->firstOrFail();
            if ($carry->cancelled_at) return ['message' => 'Carry-forward was already reversed.'];
            $this->ensure(hash_equals($this->reverseRevision($carry), $data['revision']), 'revision', 'Carry-forward status changed. Refresh before reversing.');
            $this->ensure(! self::sourceIsForwarded((int) $carry->target_enrollment_id), 'record', 'This balance was carried onward; reverse the later carry first.');
            $master = DB::table('student_fees_master')->where('id', $carry->target_fee_master_id)->where('student_session_id', $carry->target_enrollment_id)->firstOrFail();
            $cfg = $this->config($target);
            $this->ensure((int) $master->is_system === 1 && (int) $master->fee_session_group_id === (int) $cfg['session_group']
                && $cfg['due_date'] === $carry->due_date && FeeLedger::cents($master->amount) === FeeLedger::cents($carry->amount),
                'record', 'Target balance was changed outside this workflow. Reconcile before reversal.');
            $this->ensure(! $this->referenced((int) $master->id), 'record', 'Linked receipt, payment or processing history prevents reversal.');
            // Keep the system fee assignment and provenance, but remove its
            // outstanding amount. No source or target receipt is edited.
            DB::table('student_fees_master')->where('id', $master->id)->update(['amount' => '0.00']);
            DB::table('fee_carry_forwards')->where('id', $id)->update([
                'active_source_enrollment_id' => null, 'active_target_enrollment_id' => null,
                'cancelled_at' => now(), 'cancelled_by' => request()->user()->staff_id, 'cancel_reason' => trim($data['reason']), 'updated_at' => now(),
            ]);
            $ctx->audit('reverse carry forward', 'fee_carry_forwards', $id);
            return ['message' => 'Uncollected carry-forward reversed; source balance is available again.'];
        });
    }
}
