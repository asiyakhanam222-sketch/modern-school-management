<?php

namespace App\Models;

/**
 * Operational Front Office resource definitions from the legacy controller forms and installer.
 * The setup reference records remain separate in FrontOfficeRecord.
 */
final class FrontOfficeEntry
{
    public const STATUSES = [
        'active' => 'Active',
        'passive' => 'Passive',
        'dead' => 'Dead',
        'won' => 'Won',
        'lost' => 'Lost',
    ];

    public static function definitions(): array
    {
        $name = ['Name', 'nullable|string|max:100|regex:/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u'];
        $phone = ['Phone', 'nullable|string|digits:10'];
        $date = ['Date', 'required|date_format:Y-m-d'];
        $note = ['Note', 'nullable|string|max:4000'];
        $postal = [
            'reference_no' => ['Reference no.', 'nullable|string|max:50'],
            'to_title' => ['To title', 'nullable|string|max:100'],
            'address' => ['Address', 'nullable|string|max:500'],
            'note' => ['Note', 'nullable|string|max:500'],
            'from_title' => ['From title', 'nullable|string|max:200'],
            'date' => ['Date', 'nullable|date_format:Y-m-d'],
        ];

        return [
            'enquiries' => [
                'table' => 'enquiry',
                'grant' => 'admission_enquiry',
                'fields' => [
                    'name' => ['Name', 'required|string|max:100|regex:/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u'],
                    'contact' => ['Phone', 'required|string|digits:10'],
                    'email' => ['Email', 'nullable|email|max:50'],
                    'address' => ['Address', 'nullable|string|max:4000'],
                    'reference' => ['Reference', 'nullable|string|max:20', 'references'],
                    'date' => $date,
                    'description' => ['Description', 'nullable|string|max:500'],
                    'follow_up_date' => ['Next follow-up date', 'required|date_format:Y-m-d'],
                    'note' => $note,
                    'source' => ['Source', 'required|string|max:50', 'sources'],
                    'assigned' => ['Assigned to', 'nullable|integer', 'staff'],
                    'class_id' => ['Class', 'nullable|integer', 'classes'],
                    'no_of_child' => ['Number of children', 'nullable|integer|min:0|max:1000'],
                    'status' => ['Status', 'nullable|string', 'statuses'],
                ],
                'columns' => ['name', 'contact', 'class_id', 'source', 'date', 'follow_up_date', 'status'],
            ],
            'visitors' => [
                'table' => 'visitors_book',
                'grant' => 'visitor_book',
                'fields' => [
                    'purpose' => ['Purpose', 'required|string|max:255', 'purposes'],
                    'meeting_with' => ['Meeting with', 'required|string', 'meeting'],
                    'staff_id' => ['Staff', 'nullable|integer', 'staff'],
                    'student_session_id' => ['Student', 'nullable|integer', 'students'],
                    'name' => ['Visitor name', 'required|string|max:100|regex:/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u'],
                    'contact' => $phone,
                    'id_proof' => ['ID proof', 'nullable|string|max:50'],
                    'no_of_people' => ['Number of people', 'nullable|integer|min:1|max:1000'],
                    'date' => $date,
                    'in_time' => ['In time', 'nullable|date_format:H:i'],
                    'out_time' => ['Out time', 'nullable|date_format:H:i'],
                    'note' => $note,
                ],
                'columns' => ['purpose', 'name', 'contact', 'meeting_with', 'date', 'in_time', 'out_time'],
                'attachment' => 'visitors',
            ],
            'calls' => [
                'table' => 'general_calls',
                'grant' => 'phone_call_log',
                'fields' => [
                    'name' => $name,
                    'contact' => ['Phone', 'required|string|digits:10'],
                    'date' => $date,
                    'description' => ['Description', 'nullable|string|max:500'],
                    'follow_up_date' => ['Follow-up date', 'nullable|date_format:Y-m-d'],
                    'call_duration' => ['Call duration', 'nullable|string|max:50'],
                    'note' => $note,
                    'call_type' => ['Call type', 'required|string', 'call_types'],
                ],
                'columns' => ['name', 'contact', 'date', 'follow_up_date', 'call_type'],
            ],
            'dispatch' => [
                'table' => 'dispatch_receive',
                'grant' => 'postal_dispatch',
                'type' => 'dispatch',
                'fields' => array_replace($postal, ['to_title' => ['To title', 'required|string|max:100']]),
                'columns' => ['to_title', 'reference_no', 'from_title', 'date'],
                'attachment' => 'dispatch_receive',
            ],
            'receive' => [
                'table' => 'dispatch_receive',
                'grant' => 'postal_receive',
                'type' => 'receive',
                'fields' => array_replace($postal, ['from_title' => ['From title', 'required|string|max:200']]),
                'columns' => ['from_title', 'reference_no', 'to_title', 'date'],
                'attachment' => 'dispatch_receive',
            ],
            'complaints' => [
                'table' => 'complaint',
                'grant' => 'complaint',
                'fields' => [
                    'complaint_type' => ['Complaint type', 'nullable|string|max:255', 'complaint_types'],
                    'source' => ['Source', 'nullable|string|max:255', 'sources'],
                    'name' => ['Complaint by', 'required|string|max:100|regex:/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u'],
                    'contact' => ['Phone', 'nullable|string|digits:10'],
                    'date' => $date,
                    'description' => ['Description', 'nullable|string|max:4000'],
                    'action_taken' => ['Action taken', 'nullable|string|max:200'],
                    'assigned' => ['Assigned to', 'nullable|string|max:50'],
                    'note' => $note,
                ],
                'columns' => ['complaint_type', 'name', 'contact', 'date', 'action_taken', 'assigned'],
                'attachment' => 'complaints',
            ],
        ];
    }

    public static function spec(string $resource): array
    {
        return self::definitions()[$resource] ?? abort(404);
    }
}
