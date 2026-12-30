<?php

namespace App\Models;

class StudentMasterRecord extends SchoolRecord
{
    public static function definitions(): array
    {
        $crud = ['add', 'edit', 'delete'];

        return [
            'categories' => ['categories', 'student_categories', [
                'category' => ['Category', 'required|string|max:100'],
            ], false, $crud, ['category']],
            'houses' => ['school_houses', 'student_houses', [
                'house_name' => ['House name', 'required|string|max:200'],
                'description' => ['Description', 'nullable|string|max:400'],
            ], false, $crud, ['house_name']],
            'disable-reasons' => ['disable_reason', 'disable_reason', [
                'reason' => ['Disable reason', 'required|string|max:255'],
            ], false, $crud, ['reason']],
        ];
    }
}
