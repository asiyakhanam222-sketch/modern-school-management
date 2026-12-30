<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class SchoolAccessSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('testing') && DB::connection()->getDatabaseName() !== 'smart_school_modern') {
            throw new \RuntimeException('Unexpected database');
        }
        $ref = json_decode(file_get_contents(__DIR__.'/reference.json'), true, 512, JSON_THROW_ON_ERROR);
        DB::transaction(function () use ($ref) {
            foreach (['roles', 'permission_group', 'permission_category', 'roles_permissions', 'permission_student', 'languages', 'currencies', 'academic_sessions', 'captcha'] as $table) {
                $current = DB::table($table)->get()->keyBy('id');
                $pending = [];
                foreach ($ref[$table] as $row) {
                    $old = $current->get($row['id']);
                    if (! $old) {
                        $pending[] = $row;

                        continue;
                    }
                    foreach (['short_code', 'role_id', 'perm_cat_id', 'perm_group_id', 'is_superadmin', 'session', 'short_name'] as $key) {
                        if (array_key_exists($key, $row) && $row[$key] != $old->$key) {
                            throw new \RuntimeException("Conflicting reference $table #".$row['id']);
                        }
                    }
                    if ($table === 'roles' && $row['name'] !== $old->name) {
                        throw new \RuntimeException('Role mapping conflict');
                    }
                }
                foreach (array_chunk($pending, 70) as $chunk) {
                    DB::table($table)->insert($chunk);
                }
            }
        });
    }
}
