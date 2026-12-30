<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicContext;
use App\Services\Academics\AcademicReference;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CurrencySettingController extends Controller
{
    public function __construct(
        private AcademicContext $context,
        private AcademicReference $references,
    ) {}

    private function canView(): bool
    {
        return $this->context->policy->user()['portal'] === 'staff'
            && $this->context->policy->has('currency.view');
    }

    private function canEdit(): bool
    {
        return $this->canView() && ($this->context->policy->has('currency.edit')
            || $this->context->policy->has('general_setting.edit'));
    }

    private function school(bool $lock = false): ?object
    {
        $query = DB::table('sch_settings')->orderBy('id');

        return ($lock ? $query->lockForUpdate() : $query)->first(['id', 'currency', 'currency_symbol']);
    }

    private function hasFinancialData(): bool
    {
        foreach (['income', 'expenses', 'student_fees_deposite', 'student_fees_master', 'fee_groups_feetype', 'fees_discounts', 'staff_payroll', 'staff_payslip', 'offline_fees_payments', 'online_admission_payment', 'student_transport_fees', 'transport_feemaster'] as $table) {
            if (DB::table($table)->exists()) {
                return true;
            }
        }

        return false;
    }

    public function index(): JsonResponse
    {
        abort_unless($this->canView(), 403);
        $school = $this->school();
        $base = (int) ($school?->currency ?? 0);

        return response()->json([
            'configured' => $school !== null,
            'can_edit' => $this->canEdit(),
            'base_locked' => $school !== null && $this->hasFinancialData(),
            'currencies' => DB::table('currencies')->orderBy('name')->get()->map(fn ($row) => [
                'ref' => $this->references->make('currency', $row->id),
                'name' => $row->name,
                'code' => $row->short_name,
                'symbol' => $row->symbol,
                'rate' => (string) $row->base_price,
                'enabled' => (bool) $row->is_active || (int) $row->id === $base,
                'base' => (int) $row->id === $base,
            ]),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        abort_unless($this->canEdit(), 403);
        $data = $request->validate([
            'confirmed' => 'required|accepted',
            'currency_ref' => 'required|string|max:250',
            'operation' => 'required|in:details,enabled,base',
            'symbol' => ['required_if:operation,details', 'string', 'max:10', 'regex:/^[^\pC<>]+$/u'],
            'rate' => ['nullable', 'string', 'max:10', 'regex:/^\d+(\.\d+)?$/D'],
            'enabled' => 'required_if:operation,enabled|boolean',
        ]);
        DB::transaction(function () use ($data) {
            $this->context->lock();
            $school = $this->school(true);
            abort_unless($school, 409, 'Configure General Settings first.');
            $id = $this->references->resolve('currency', $data['currency_ref']);
            $row = DB::table('currencies')->where('id', $id)->lockForUpdate()->firstOrFail();
            $isBase = (int) $school->currency === $id;
            switch ($data['operation']) {
                case 'details':
                    $symbol = trim($data['symbol']);
                    if ($symbol === '') {
                        throw ValidationException::withMessages(['symbol' => 'Enter a currency symbol.']);
                    }
                    $updates = ['symbol' => $symbol, 'updated_at' => now()];
                    if (! $isBase) {
                        $rate = $data['rate'] ?? '';
                        if (! is_numeric($rate) || (float) $rate <= 0) {
                            throw ValidationException::withMessages(['rate' => 'Enter a positive conversion rate.']);
                        }
                        $updates['base_price'] = $rate;
                    }
                    DB::table('currencies')->where('id', $id)->update($updates);
                    if ($isBase) {
                        DB::table('sch_settings')->where('id', $school->id)->update(['currency_symbol' => $symbol]);
                    }
                    break;
                case 'enabled':
                    abort_if($isBase && ! $data['enabled'], 409, 'The base currency cannot be disabled.');
                    if (! $data['enabled']) {
                        $assigned = DB::table('staff')->where('currency_id', $id)->exists() || DB::table('portal_users')->where('currency_id', $id)->exists();
                        abort_if($assigned, 409, 'This currency is assigned to an account.');
                    }
                    DB::table('currencies')->where('id', $id)->update(['is_active' => (int) $data['enabled'], 'updated_at' => now()]);
                    break;
                case 'base':
                    if ($isBase) {
                        break;
                    }
                    abort_unless($row->is_active, 422, 'Enable the currency first.');
                    abort_if($this->hasFinancialData(), 409, 'Changing the base currency would relabel existing financial amounts. A reviewed currency migration is required.');
                    abort_unless(trim((string) $row->symbol) !== '', 422, 'Set a currency symbol first.');
                    DB::table('currencies')->where('id', $id)->update(['base_price' => '1', 'updated_at' => now()]);
                    DB::table('sch_settings')->where('id', $school->id)->update(['currency' => (string) $id, 'currency_symbol' => $row->symbol]);
                    break;
            }
        });

        return response()->json(['message' => 'Currency settings updated successfully.']);
    }
}
