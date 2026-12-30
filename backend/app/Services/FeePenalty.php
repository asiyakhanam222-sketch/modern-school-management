<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Legacy configured fine schedule; calculated for review, never posts a payment. */
class FeePenalty
{
    public static function suggested(object $row, array $entries, string $asOf): int
    {
        $due = $row->due_date ?? null;
        if (!$due || $due === '0000-00-00' || $due >= $asOf) return 0;
        $type = $row->fine_type ?? 'none';
        if (!in_array($type, ['fix','percentage','cumulative'], true)) return 0;
        $days = (int) CarbonImmutable::parse($due)->diffInDays(CarbonImmutable::parse($asOf));
        $fine = 0;
        if ($type === 'cumulative' && empty($row->transport) && !empty($row->line)) {
            $tiers = DB::table('cumulative_fine')->where('fee_groups_feetype_id',$row->line)->orderBy('overdue_day')->get();
            foreach ($tiers as $index => $tier) {
                $threshold = (int) $tier->overdue_day;
                if ($days <= $threshold) continue;
                $amount = FeeLedger::cents($tier->fine_amount);
                if (!empty($row->fine_per_day)) {
                    $until = isset($tiers[$index+1]) ? min($days,(int)$tiers[$index+1]->overdue_day) : $days;
                    $fine += $amount * max(0,$until-$threshold);
                } else {
                    $fine = $amount;
                }
            }
        } elseif ($type === 'percentage') {
            $charge = FeeLedger::cents(!empty($row->is_system) ? $row->custom : $row->amount);
            $percentage = FeeLedger::cents($row->fine_percentage ?? 0);
            if ($percentage > 10000) throw ValidationException::withMessages(['fine'=>'Invalid stored fine percentage.']);
            $fine = intdiv($charge * $percentage + 5000,10000);
            if (!$percentage) $fine = FeeLedger::cents($row->fine_amount ?? 0);
        } elseif ($type === 'fix') {
            $fine = FeeLedger::cents($row->fine_amount ?? 0);
        }
        $received = 0;
        foreach ($entries as $entry) {
            if (!empty($entry['voided_at'])) continue;
            $received += FeeLedger::cents($entry['amount_fine'] ?? 0);
        }
        return max(0,$fine-$received);
    }
}
