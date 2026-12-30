<?php

namespace App\Services;

use App\Models\StudentMasterRecord;

class StudentMasterService extends RecordService
{
    protected const MODEL = StudentMasterRecord::class;

    public function options(string $key): array
    {
        return [];
    }

    public function prepare(string $key, array $data, ?object $old): array
    {
        if ($key === 'houses') {
            $data['description'] ??= '';
            $data['is_active'] = 'yes';
        }

        return $data;
    }

    public function guard(string $key, object $old, bool $delete): void
    {
        if (! $delete) {
            return;
        }

        $links = match ($key) {
            'categories' => ['students' => 'category_id', 'online_admissions' => 'category_id'],
            'houses' => ['students' => 'school_house_id', 'online_admissions' => 'school_house_id'],
            'disable-reasons' => ['students' => 'dis_reason'],
        };
        $this->unused($links, $old->id);
    }
}
