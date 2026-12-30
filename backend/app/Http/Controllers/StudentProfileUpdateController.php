<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicContext;
use App\Services\PortalDashboardSettings;
use App\Services\StudentCustomFields;
use App\Services\StudentFamilyService;
use App\Services\StudentRegister;
use App\Services\SystemFieldPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

class StudentProfileUpdateController extends Controller
{
    private const FIELDS = [
        'firstname' => ['firstname', 'First name', 'required|string|max:100|regex:/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u', 'text'],
        'admission_date' => ['admission_date', 'Admission date', 'nullable|date_format:Y-m-d', 'date'],
        'middlename' => ['middlename', 'Middle name', 'nullable|string|max:255|regex:/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u', 'text'],
        'lastname' => ['lastname', 'Last name', 'nullable|string|max:100|regex:/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u', 'text'],
        'rte' => ['rte', 'RTE', 'nullable|in:Yes,No', 'select'],
        'student_photo' => ['image', 'Student photo', 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048', 'photo'],
        'mobile_no' => ['mobileno', 'Mobile number', 'nullable|string|digits:10', 'tel'],
        'student_email' => ['email', 'Student email', 'nullable|email|max:100', 'email'],
        'religion' => ['religion', 'Religion', 'nullable|string|max:100', 'text'],
        'cast' => ['cast', 'Caste', 'nullable|string|max:50', 'text'],
        'dob' => ['dob', 'Date of birth', 'required|date_format:Y-m-d|before_or_equal:today', 'date'],
        'is_blood_group' => ['blood_group', 'Blood group', 'nullable|in:A+,A-,B+,B-,AB+,AB-,O+,O-', 'select'],
        'if_guardian_is' => ['guardian_is', 'Guardian is', 'required|in:father,mother,other', 'select'],
        'gender' => ['gender', 'Gender', 'required|in:Male,Female,Other', 'select'],
        'current_address' => ['current_address', 'Current address', 'nullable|string|max:4000', 'textarea'],
        'permanent_address' => ['permanent_address', 'Permanent address', 'nullable|string|max:4000', 'textarea'],
        'category' => ['category_id', 'Student category', 'nullable|integer|exists:categories,id', 'select'],
        'bank_account_no' => ['bank_account_no', 'Bank account number', 'nullable|string|max:100', 'text'],
        'bank_name' => ['bank_name', 'Bank name', 'nullable|string|max:100', 'text'],
        'ifsc_code' => ['ifsc_code', 'IFSC code', 'nullable|string|max:100', 'text'],
        'father_name' => ['father_name', 'Father name', 'nullable|string|max:100|regex:/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u', 'text'],
        'father_phone' => ['father_phone', 'Father phone', 'nullable|string|digits:10', 'tel'],
        'father_occupation' => ['father_occupation', 'Father occupation', 'nullable|string|max:100', 'text'],
        'mother_name' => ['mother_name', 'Mother name', 'nullable|string|max:100|regex:/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u', 'text'],
        'mother_phone' => ['mother_phone', 'Mother phone', 'nullable|string|digits:10', 'tel'],
        'is_student_house' => ['school_house_id', 'Student house', 'nullable|integer|exists:school_houses,id', 'select'],
        'mother_occupation' => ['mother_occupation', 'Mother occupation', 'nullable|string|max:100', 'text'],
        'guardian_name' => ['guardian_name', 'Guardian name', 'required|string|max:100|regex:/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u', 'text'],
        'guardian_relation' => ['guardian_relation', 'Guardian relation', 'nullable|string|max:100', 'text'],
        'guardian_phone' => ['guardian_phone', 'Guardian phone', 'required|string|digits:10', 'tel'],
        'guardian_occupation' => ['guardian_occupation', 'Guardian occupation', 'nullable|string|max:150', 'text'],
        'guardian_address' => ['guardian_address', 'Guardian address', 'nullable|string|max:4000', 'textarea'],
        'guardian_email' => ['guardian_email', 'Guardian email', 'nullable|email|max:100', 'email'],
        'national_identification_no' => ['adhar_no', 'National identification number', 'nullable|string|max:100', 'text'],
        'local_identification_no' => ['samagra_id', 'Local identification number', 'nullable|string|max:100', 'text'],
        'father_pic' => ['father_pic', 'Father photo', 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048', 'photo'],
        'mother_pic' => ['mother_pic', 'Mother photo', 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048', 'photo'],
        'guardian_pic' => ['guardian_pic', 'Guardian photo', 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048', 'photo'],
        'student_height' => ['height', 'Height', 'nullable|string|max:100', 'text'],
        'student_weight' => ['weight', 'Weight', 'nullable|string|max:100', 'text'],
        'previous_school_details' => ['previous_school', 'Previous school details', 'nullable|string|max:4000', 'textarea'],
    ];

    public function __construct(private AcademicContext $context, private StudentRegister $register, private StudentCustomFields $custom) {}

    private function school()
    {
        return DB::table('sch_settings')->orderBy('id')->first();
    }

    private function fieldSettings(): array
    {
        $hidden = app(SystemFieldPolicy::class)->hidden('student');
        $statuses = DB::table('student_edit_fields')->orderBy('id')->pluck('status', 'name');
        $fields = [];
        foreach (self::FIELDS as $code => [$column, $label]) {
            $fields[] = ['code' => $code, 'label' => $label, 'available' => ! in_array($column, $hidden, true), 'enabled' => (bool) ($statuses[$code] ?? false), 'custom' => false];
        }
        $definitions = DB::table('custom_fields')->where('belong_to', 'students')->orderBy('weight')->orderBy('id')->get();
        $counts = $definitions->countBy('name');
        foreach ($definitions as $definition) {
            $available = $definition->name !== '' && ! isset(self::FIELDS[$definition->name]) && $counts[$definition->name] === 1
                && in_array($definition->type, ['input', 'number', 'textarea', 'select', 'multiselect', 'checkbox', 'date_picker', 'date_picker_time', 'colorpicker', 'link'], true);
            $fields[] = ['code' => $definition->name, 'label' => $definition->name, 'available' => $available, 'enabled' => (bool) ($statuses[$definition->name] ?? false), 'custom' => true, 'definition_id' => (int) $definition->id];
        }

        return $fields;
    }

    private function authorizeSettings(string $action): void
    {
        abort_unless($this->context->policy->user()['portal'] === 'staff' && $this->context->policy->has('student_profile_update.view') && $this->context->policy->has('student_profile_update.'.$action), 403);
    }

    public function settings(): JsonResponse
    {
        $this->authorizeSettings('view');

        return response()->json([
            'enabled' => (bool) ($this->school()?->student_profile_edit ?? false),
            'fields' => $this->fieldSettings(),
            'can_edit' => $this->context->policy->has('student_profile_update.edit'),
            'dashboard' => app(PortalDashboardSettings::class)->settings(),
        ]);
    }

    public function configure(Request $request): JsonResponse
    {
        $this->authorizeSettings('edit');
        $data = $request->validate(['enabled' => 'required|boolean', 'code' => 'nullable|string|max:250', 'definition_id' => 'nullable|integer', 'dashboard_portal' => 'nullable|in:student,parent', 'confirmed' => 'required|accepted']);
        DB::transaction(function () use ($data) {
            $this->context->lock();
            $school = DB::table('sch_settings')->orderBy('id')->lockForUpdate()->firstOrFail(['id']);
            if (isset($data['dashboard_portal'])) {
                if (! array_key_exists($data['code'] ?? '', PortalDashboardSettings::WIDGETS)) {
                    throw ValidationException::withMessages(['code' => 'Choose a valid dashboard widget.']);
                }
                app(PortalDashboardSettings::class)->save($data['code'], $data['dashboard_portal'], $data['enabled']);
            } elseif (! isset($data['code'])) {
                DB::table('sch_settings')->where('id', $school->id)->update(['student_profile_edit' => (int) $data['enabled']]);
            } else {
                $field = collect($this->fieldSettings())->first(fn ($field) => $field['code'] === $data['code']
                    && ($field['definition_id'] ?? null) === ($data['definition_id'] ?? null));
                if (! $field || ! $field['available']) {
                    throw ValidationException::withMessages(['code' => 'This field is disabled in System Fields or has an ambiguous definition.']);
                }
                DB::table('student_edit_fields')->updateOrInsert(['name' => $field['code']], ['status' => (int) $data['enabled']]);
            }
            $this->context->audit('update', 'Student Profile Update / '.($data['code'] ?? 'master'), $school->id);
        });

        return response()->json(['message' => 'Profile setting saved.']);
    }

    private function student(): object
    {
        $identity = $this->context->policy->user();
        $id = (int) ($identity['selected_student_id'] ?? 0);
        abort_unless(in_array($identity['portal'], ['student', 'parent'], true) && $id > 0 && in_array($id, array_map('intval', array_column($identity['children'], 'id')), true), 403);

        return $this->register->enrolled()->where('s.id', $id)->firstOrFail(['s.*']);
    }

    private function choices(string $column): array
    {
        return match ($column) {
            'category_id' => DB::table('categories')->orderBy('category')->pluck('category', 'id')->all(),
            'school_house_id' => DB::table('school_houses')->orderBy('house_name')->pluck('house_name', 'id')->all(),
            'rte' => ['Yes' => 'Yes', 'No' => 'No'],
            'gender' => ['Male' => 'Male', 'Female' => 'Female', 'Other' => 'Other'],
            'guardian_is' => ['father' => 'Father', 'mother' => 'Mother', 'other' => 'Other'],
            'blood_group' => array_combine($blood = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'], $blood),
            default => [],
        };
    }

    private function enabledFields(): array
    {
        return array_values(array_filter($this->fieldSettings(), fn ($field) => $field['available'] && $field['enabled']));
    }

    public function show(): JsonResponse
    {
        $student = $this->student();
        if (! (bool) ($this->school()?->student_profile_edit ?? false)) {
            return response()->json(['enabled' => false, 'fields' => [], 'custom_fields' => []]);
        }
        $fields = [];
        $customIds = [];
        foreach ($this->enabledFields() as $field) {
            if ($field['custom']) {
                $customIds[] = $field['definition_id'];

                continue;
            }
            [$column, $label, $rule, $type] = self::FIELDS[$field['code']];
            $fields[] = ['name' => $column, 'label' => $label, 'type' => $type, 'required' => str_starts_with($rule, 'required'),
                'value' => $type === 'photo' ? '' : (string) $student->$column, 'has_photo' => $type === 'photo' && ! empty($student->$column), 'options' => (object) $this->choices($column)];
        }

        return response()->json(['enabled' => true, 'student_id' => (int) $student->id, 'student_name' => trim($student->firstname.' '.$student->lastname),
            'fields' => $fields, 'custom_fields' => $this->custom->portalFields((int) $student->id, $customIds)]);
    }

    private function validatePhoto($file, string $column): void
    {
        $settings = DB::table('filetypes')->orderBy('id')->first();
        if (! $settings) {
            return;
        }
        $list = fn ($value) => array_map(fn ($item) => strtolower(trim($item)), explode(',', (string) $value));
        if (! in_array(strtolower($file->getClientOriginalExtension()), $list($settings->image_extension), true)
            || ! in_array(strtolower($file->getMimeType()), $list($settings->image_mime), true)
            || $file->getSize() > (int) $settings->image_size) {
            throw ValidationException::withMessages([$column => 'This photo does not meet the school file type and size settings.']);
        }
    }

    public function save(Request $request): JsonResponse
    {
        $stored = [];
        try {
            DB::transaction(function () use ($request, &$stored) {
                $this->context->lock();
                abort_unless((bool) ($this->school()?->student_profile_edit ?? false), 403, 'Student profile editing is disabled.');
                $student = $this->student();
                $expected = $request->validate(['student_id' => 'required|integer', 'confirmed' => 'required|accepted']);
                abort_unless((int) $expected['student_id'] === (int) $student->id, 403, 'The selected student changed. Reload the profile.');
                $rules = [];
                $customIds = [];
                foreach ($this->enabledFields() as $field) {
                    if ($field['custom']) {
                        $customIds[] = $field['definition_id'];

                        continue;
                    }
                    [$column, , $rule] = self::FIELDS[$field['code']];
                    $rules[$column] = 'sometimes|'.$rule;
                }
                $allowed = array_merge(array_keys($rules), ['student_id', 'confirmed', 'custom_fields']);
                if (array_diff(array_keys($request->all()), $allowed)) {
                    throw ValidationException::withMessages(['fields' => 'Only school-approved profile fields can be changed.']);
                }
                $values = $request->validate($rules);
                StudentRegister::validateProfileValues($values, $student);
                foreach ($values as $column => $value) {
                    if ($request->hasFile($column)) {
                        $this->validatePhoto($value, $column);
                        $path = $value->store('student-information/photos', 'local');
                        abort_unless($path, 422, 'Unable to store photo.');
                        $stored[] = $path;
                        $values[$column] = $path;
                    } elseif (in_array($column, ['image', 'father_pic', 'mother_pic', 'guardian_pic'], true)) {
                        unset($values[$column]);
                    } elseif ($value === null && in_array($column, ['blood_group', 'guardian_occupation', 'height', 'weight'], true)) {
                        $values[$column] = '';
                    }
                }
                app(StudentFamilyService::class)->guardContactChanges((int) $student->id, $values);
                // A shared family must not silently acquire divergent guardian identity/contact details.
                if ($student->parent_id && DB::table('students')->where('parent_id', $student->parent_id)->where('id', '!=', $student->id)->exists()) {
                    foreach (['guardian_is', 'guardian_name', 'guardian_email', 'guardian_phone'] as $column) {
                        if (array_key_exists($column, $values) && (string) $values[$column] !== (string) $student->$column) {
                            throw ValidationException::withMessages([$column => 'Ask the school to update shared family contact details.']);
                        }
                    }
                }
                if ($values) {
                    DB::table('students')->where('id', $student->id)->update($values);
                }
                $this->custom->savePortalFields($request, (int) $student->id, $customIds);
                $this->context->audit('update', 'Student portal profile / '.$this->context->policy->user()['portal'], $student->id);
            });
        } catch (Throwable $error) {
            Storage::disk('local')->delete($stored);
            throw $error;
        }

        return response()->json(['message' => 'Student profile updated.']);
    }
}
