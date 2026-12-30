<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class SystemFieldPolicy
{
    public const STUDENT = [
        'is_student_house' => ['school_house_id'],
        'roll_no' => ['roll_no'],
        'lastname' => ['lastname'],
        'middlename' => ['middlename'],
        'category' => ['category_id'],
        'religion' => ['religion'],
        'cast' => ['cast'],
        'mobile_no' => ['mobileno'],
        'student_email' => ['email'],
        'admission_date' => ['admission_date'],
        'student_photo' => ['image'],
        'is_blood_group' => ['blood_group'],
        'student_height' => ['height'],
        'student_weight' => ['weight'],
        'measurement_date' => ['measurement_date'],
        'father_name' => ['father_name'],
        'father_phone' => ['father_phone'],
        'father_occupation' => ['father_occupation'],
        'father_pic' => ['father_pic'],
        'mother_name' => ['mother_name'],
        'mother_phone' => ['mother_phone'],
        'mother_occupation' => ['mother_occupation'],
        'mother_pic' => ['mother_pic'],
        'guardian_name' => ['guardian_name', 'guardian_is'],
        'guardian_phone' => ['guardian_phone'],
        'guardian_occupation' => ['guardian_occupation'],
        'guardian_relation' => ['guardian_relation'],
        'guardian_email' => ['guardian_email'],
        'guardian_pic' => ['guardian_pic'],
        'guardian_address' => ['guardian_address'],
        'current_address' => ['current_address'],
        'permanent_address' => ['permanent_address'],
        'route_list' => ['campus_transport'],
        'hostel_id' => ['campus_hostel'],
        'bank_account_no' => ['bank_account_no'],
        'bank_name' => ['bank_name'],
        'ifsc_code' => ['ifsc_code'],
        'national_identification_no' => ['adhar_no'],
        'local_identification_no' => ['samagra_id'],
        'rte' => ['rte'],
        'previous_school_details' => ['previous_school'],
        'student_note' => ['note'],
        'upload_documents' => ['documents'],
        'student_barcode' => [],
    ];

    public const STAFF = [
        'staff_designation' => ['designation'],
        'staff_department' => ['department'],
        'staff_last_name' => ['surname'],
        'staff_father_name' => ['father_name'],
        'staff_mother_name' => ['mother_name'],
        'staff_date_of_joining' => ['date_of_joining'],
        'staff_phone' => ['contact_no'],
        'staff_emergency_contact' => ['emergency_contact_no'],
        'staff_marital_status' => ['marital_status'],
        'staff_photo' => ['image'],
        'staff_current_address' => ['local_address'],
        'staff_permanent_address' => ['permanent_address'],
        'staff_qualification' => ['qualification'],
        'staff_work_experience' => ['work_exp'],
        'staff_note' => ['note'],
        'staff_epf_no' => ['epf_no'],
        'staff_basic_salary' => ['basic_salary'],
        'staff_contract_type' => ['contract_type'],
        'staff_work_shift' => ['shift'],
        'staff_work_location' => ['location'],
        'staff_leaves' => [],
        'staff_account_details' => ['account_title', 'bank_account_no', 'bank_name', 'ifsc_code', 'bank_branch'],
        'staff_social_media' => ['facebook', 'twitter', 'linkedin', 'instagram'],
        'staff_upload_documents' => ['resume', 'joining_letter', 'resignation_letter', 'other_document_file', 'other_document_name'],
        'staff_barcode' => [],
    ];

    public function hidden(string $group): array
    {
        $cacheKey = 'system-field-hidden-'.$group;
        if (request()->attributes->has($cacheKey)) {
            return request()->attributes->get($cacheKey);
        }
        $fields = $group === 'staff' ? self::STAFF : self::STUDENT;
        $settings = DB::table('sch_settings')->orderBy('id')->first(array_keys($fields));
        $hidden = [];
        foreach ($fields as $code => $names) {
            if (isset($settings?->$code) && (int) $settings->$code === 0) {
                array_push($hidden, ...$names);
            }
        }

        request()->attributes->set($cacheKey, $hidden);

        return $hidden;
    }
}
