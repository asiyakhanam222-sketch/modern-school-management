<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class AttendanceTypeSeeder extends Seeder
{
    public function run(): void
    {
        // Preserve installer IDs used in legacy reports. Never replace local definitions.
        DB::transaction(function () {
            DB::table('roles')->where('id', 7)->lockForUpdate()->firstOrFail();
            $rows = [
                [1, 'Present', '<b class="text text-success">P</b>', 'present', 'label label-success', 'yes', 1, 1],
                [2, 'Late With Excuse', '<b class="text text-warning">E</b>', 'late_with_excuse', 'label label-warning text-dark', 'no', 0, 0],
                [3, 'Late', '<b class="text text-warning">L</b>', 'late', 'label label-warning text-dark', 'yes', 1, 1],
                [4, 'Absent', '<b class="text text-danger">A</b>', 'absent', 'label label-danger', 'yes', 0, 0],
                [5, 'Holiday', 'H', 'holiday', 'label label-info', 'yes', 0, 0],
                [6, 'Half Day', '<b class="text text-warning">F</b>', 'half_day', 'label label-warning text-dark', 'yes', 1, 1],
            ];
            foreach ($rows as $row) {
                $existing = DB::table('attendence_type')->where('id', $row[0])->orWhere('type', $row[1])->get();
                if ($existing->isEmpty()) {
                    DB::table('attendence_type')->insert(array_combine(['id', 'type', 'key_value', 'long_lang_name', 'long_name_style', 'is_active', 'for_qr_attendance', 'for_schedule'], $row));
                } elseif ($existing->count() !== 1 || (int) $existing[0]->id !== $row[0] || $existing[0]->type !== $row[1]) {
                    throw new \RuntimeException('Attendance definitions conflict with installer. Review existing IDs.');
                }
            }
        });
    }
}
