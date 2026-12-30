<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class CashReport
{
    public function __construct(private FinanceService $finance) {}

    public function read(string $page, array $range): array
    {
        $grant = match ($page) {
            'balance' => 'income_expense_balance_report','income-report' => 'income_report','expense-report' => 'expense_report'
        };
        $this->finance->register->authorize($grant.'.view');
        $rows = [];
        $totals = [];
        $net = 0;
        foreach (['income', 'expenses'] as $key) {
            if ($page === 'income-report' && $key === 'expenses' || $page === 'expense-report' && $key === 'income') {
                continue;
            }
            $income = $key === 'income';
            $choices = $this->finance->options($income ? 'income-heads' : 'expense-heads');
            $total = 0;
            $q = $this->finance->query($key);
            if (! empty($range['from'])) {
                $q->where('date', '>=', $range['from']);
            }
            if (! empty($range['to'])) {
                $q->where('date', '<=', $range['to']);
            }
            foreach ($q->get() as $r) {
                $amount = FeeLedger::cents($r->amount);
                $total += $amount;
                $rows[] = ['Date' => $r->date, 'Category' => ucfirst($key), 'Head' => $choices[$income ? $r->income_head_id : $r->exp_head_id] ?? '', 'Name' => $r->name, 'Invoice' => $r->invoice_no, 'Amount' => FeeLedger::money($amount)];
            }
            $totals[ucfirst($key)] = FeeLedger::money($total);
            $net += $income ? $total : -$total;
        }
        if ($page === 'balance') {
            $totals['Net excluding fees'] = FeeLedger::money($net);
        }
        usort($rows, fn ($a, $b) => strcmp($b['Date'], $a['Date']));

        return compact('rows', 'totals') + ['school' => DB::table('sch_settings')->first(['name', 'currency'])];
    }
}
