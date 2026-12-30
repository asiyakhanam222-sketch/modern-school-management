<?php

namespace App\Models;

class FrontOfficeRecord extends SchoolRecord
{
    public static function definitions(): array
    {
        $resources = [
            'purpose' => ['visitors_purpose', 'visitors_purpose', 'Visitor purpose'],
            'complaint-types' => ['complaint_type', 'complaint_type', 'Complaint type'],
            'sources' => ['source', 'source', 'Source'],
            'references' => ['reference', 'reference', 'Reference'],
        ];

        $definitions = [];

        foreach ($resources as $key => [$table, $column, $label]) {
            $definitions[$key] = [
                $table,
                'setup_font_office',
                [
                    $column => [$label, 'required|string|max:100'],
                    'description' => ['Description', 'nullable|string|max:2000'],
                ],
                false,
                ['add', 'edit', 'delete'],
                [$column],
            ];
        }

        return $definitions;
    }
}
