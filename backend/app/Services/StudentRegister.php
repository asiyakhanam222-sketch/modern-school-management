<?php

namespace App\Services;

use App\Services\Academics\AcademicContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StudentRegister
{
    public function __construct(public AcademicContext $context) {}

    public function authorize(string $ability): void
    {
        $policy = $this->context->policy;
        abort_unless($policy->user()['portal'] === 'staff' && $policy->has($ability), 403);
    }

    public function pairs()
    {
        return $this->context->pairs()
            ->join('classes as c', 'c.id', '=', 'cs.class_id')
            ->join('sections as sec', 'sec.id', '=', 'cs.section_id');
    }

    public function enrolled()
    {
        return $this->sessionRecords()->where('s.is_active', 'yes')->where('e.is_leave', 0);
    }

    public function sessionRecords()
    {
        return DB::table('student_session as e')
            ->join('students as s', 's.id', '=', 'e.student_id')
            ->joinSub($this->pairs()->select('cs.class_id', 'cs.section_id', 'c.class', 'sec.section')->distinct(), 'p',
                fn ($join) => $join->on('p.class_id', '=', 'e.class_id')->on('p.section_id', '=', 'e.section_id'))
            ->where('e.session_id', $this->context->required());
    }

    public function admissionSettings(): array
    {
        $settings = DB::table('sch_settings')->orderBy('id')->first(['adm_auto_insert','adm_prefix','adm_start_from','adm_no_digit','student_form_multi_class']);
        return [
            'auto_admission' => (bool) ($settings->adm_auto_insert ?? false),
            'multi_class_enabled' => ($settings->student_form_multi_class ?? '') === 'enabled'
                && ! $this->context->restricted() && $this->context->policy->has('multi_class_student.add'),
        ];
    }

    private function nextAdmissionNumber(): string
    {
        $settings = DB::table('sch_settings')->orderBy('id')->lockForUpdate()->first(['adm_auto_insert','adm_prefix','adm_start_from','adm_no_digit']);
        if (! $settings || ! $settings->adm_auto_insert) {
            throw ValidationException::withMessages(['admission_no' => 'Admission number is required.']);
        }
        $prefix = (string) $settings->adm_prefix;
        $start = (string) $settings->adm_start_from;
        if (!ctype_digit($start) || strlen($start) > 11) {
            throw ValidationException::withMessages(['admission_no' => 'Configure a valid automatic admission number in School Settings.']);
        }
        $digits = min(20, max(1, (int) $settings->adm_no_digit, strlen($start)));
        $highest = (int) $start - 1;
        foreach (DB::table('students')->select('admission_no')->whereNotNull('admission_no')->cursor() as $record) {
            $number = (string) $record->admission_no;
            if (!str_starts_with($number, $prefix)) continue;
            $suffix = substr($number, strlen($prefix));
            if (ctype_digit($suffix) && strlen(ltrim($suffix, '0')) <= 15) $highest = max($highest, (int)$suffix);
        }
        $candidate = $prefix.str_pad((string)($highest+1),$digits,'0',STR_PAD_LEFT);
        if (strlen($candidate)>100) throw ValidationException::withMessages(['admission_no' => 'Automatic admission number exceeds the allowed length.']);
        return $candidate;
    }

    /**
     * Validate changed profile values without rewriting historical legacy records.
     */
    public static function validateUpload(\Illuminate\Http\UploadedFile $file, string $field, bool $image): void
    {
        $settings = DB::table('filetypes')->orderBy('id')->first();
        if (!$settings) {
            return;
        }

        $prefix = $image ? 'image' : 'file';
        $list = fn ($value) => array_map(fn ($item) => strtolower(trim($item)), explode(',', (string) $value));
        if (!in_array(strtolower($file->getClientOriginalExtension()), $list($settings->{$prefix.'_extension'}), true)
            || !in_array(strtolower($file->getMimeType()), $list($settings->{$prefix.'_mime'}), true)
            || $file->getSize() > (int) $settings->{$prefix.'_size'}) {
            throw ValidationException::withMessages([$field => 'Upload does not meet school file type and size settings.']);
        }
    }

    public static function validateProfileValues(array $values, ?object $existing = null): void
    {
        $changed = fn (string $field) => array_key_exists($field, $values)
            && (!$existing || (string) $values[$field] !== (string) ($existing->$field ?? ''));
        $effective = fn (string $field) => array_key_exists($field, $values)
            ? $values[$field] : ($existing->$field ?? null);

        $errors = [];
        foreach (['adhar_no' => ['12', 'Aadhaar number'], 'pincode' => ['6', 'PIN code']] as $field => [$length, $label]) {
            $value = $effective($field);
            if ($changed($field) && $value !== null && $value !== ''
                && !preg_match('/^[0-9]{'.$length.'}$/D', (string) $value)) {
                $errors[$field] = $label.' must contain exactly '.$length.' digits.';
            }
        }
        foreach (['religion', 'cast', 'state', 'city', 'guardian_relation'] as $field) {
            $value = $effective($field);
            if ($changed($field) && $value !== null && $value !== ''
                && !preg_match('/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u', (string) $value)) {
                $errors[$field] = 'Use letters, spaces, apostrophes, periods or hyphens.';
            }
        }
        foreach (['bank_account_no', 'height', 'weight'] as $field) {
            $value = $effective($field);
            $pattern = $field === 'bank_account_no' ? '/\A[0-9]+\z/D' : '/\A[0-9]+(?:\.[0-9]+)?\z/D';
            if ($changed($field) && $value !== null && $value !== '' && !preg_match($pattern, (string) $value)) {
                $errors[$field] = $field === 'bank_account_no' ? 'Use digits only.' : 'Enter a non-negative number.';
            }
        }
        $choices = [
            'gender' => ['male', 'female', 'other'],
            'rte' => ['yes', 'no'],
            'guardian_is' => ['father', 'mother', 'other'],
            'blood_group' => ['a+', 'a-', 'b+', 'b-', 'ab+', 'ab-', 'o+', 'o-'],
        ];
        foreach ($choices as $field => $allowed) {
            $value = $effective($field);
            if ($changed($field) && $value !== null && $value !== ''
                && !in_array(strtolower((string) $value), $allowed, true)) {
                $errors[$field] = 'Select a valid option.';
            }
        }
        $dob = $effective('dob');
        foreach (['admission_date' => 'Admission date', 'measurement_date' => 'Measurement date'] as $field => $label) {
            $value = $effective($field);
            if (($changed($field) || $changed('dob')) && $value && $dob && $value < $dob) {
                $errors[$field] = $label.' cannot be before date of birth.';
            }
            if ($field === 'measurement_date' && $changed($field) && $value && $value > today()->toDateString()) {
                $errors[$field] = 'Measurement date cannot be in the future.';
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }
    public function save(array $fields, ?int $id = null): int
    {
        return DB::transaction(function () use ($fields, $id) {
            $ctx = $this->context;
            $ctx->lock();
            foreach (['blood_group', 'guardian_is', 'guardian_occupation', 'height', 'weight'] as $column) {
                if (array_key_exists($column, $fields)) {
                    $fields[$column] ??= '';
                }
            }
            if ($id !== null) {
                $this->enrolled()->where('s.id', $id)->firstOrFail();
            }
            $existing = $id === null ? null : DB::table('students')->where('id', $id)->first();
            self::validateProfileValues($fields, $existing);
            if ($id === null && empty($fields['admission_no'])) {
                $fields['admission_no'] = $this->nextAdmissionNumber();
            }
            if (DB::table('students')->where('admission_no', $fields['admission_no'])
                ->when($id, fn ($q) => $q->where('id', '!=', $id))->exists()) {
                throw ValidationException::withMessages(['admission_no' => 'Admission number already in use.']);
            }
            if ($id !== null) {
                DB::table('students')->where('id', $id)->update($fields);
                $ctx->audit('update', 'students', $id);

                return $id;
            }
            $session = $ctx->required();
            $pair = $ctx->pair($fields['class_section_id']);
            $additional = $fields['additional_pair_ids'] ?? [];
            $extraPairs = [];
            if ($additional) {
                abort_unless($this->admissionSettings()['multi_class_enabled'], 403, 'Multi-class admission is not enabled or permitted.');
                foreach ($additional as $pairId) {
                    $extra = $ctx->pair((int) $pairId);
                    if ($extra->class_id === $pair->class_id && $extra->section_id === $pair->section_id) {
                        throw ValidationException::withMessages(['additional_pair_ids' => 'The primary class cannot be selected twice.']);
                    }
                    $key = $extra->class_id.':'.$extra->section_id;
                    if (isset($extraPairs[$key])) throw ValidationException::withMessages(['additional_pair_ids' => 'Duplicate class section.']);
                    $extraPairs[$key] = $extra;
                }
            }
            unset($fields['class_section_id'], $fields['additional_pair_ids']);
            $fields['admission_date'] ??= today()->toDateString();
            // Legacy required fields for an unlinked student without a parent account.
            $id = DB::table('students')->insertGetId($fields + [
                'parent_id' => 0, 'blood_group' => '', 'guardian_is' => '', 'guardian_occupation' => '',
                'father_pic' => '', 'mother_pic' => '', 'guardian_pic' => '', 'height' => '', 'weight' => '',
                'dis_reason' => 0, 'dis_note' => '', 'is_active' => 'yes', 'created_by' => request()->user()->staff_id,
            ]);
            DB::table('student_session')->insert([
                'student_id' => $id, 'session_id' => $session, 'class_id' => $pair->class_id,
                'section_id' => $pair->section_id, 'is_leave' => 0, 'is_alumni' => 0,
            ]);
            foreach ($extraPairs as $extra) {
                $enrollment = DB::table('student_session')->insertGetId([
                    'student_id' => $id, 'session_id' => $session, 'class_id' => $extra->class_id,
                    'section_id' => $extra->section_id, 'is_leave' => 0, 'is_alumni' => 0,
                ]);
                $ctx->audit('create enrollment','student_session',$enrollment);
            }
            $ctx->audit('create','students',$id);

            return $id;
        });
    }
}
