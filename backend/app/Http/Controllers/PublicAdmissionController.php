<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicContext;
use App\Services\LoginChallenge;
use App\Services\StudentCustomFields;
use App\Services\StudentRegister;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

class PublicAdmissionController extends Controller
{
    private const PHOTOS = ['image', 'father_pic', 'mother_pic', 'guardian_pic'];

    private const REQUIRED = ['firstname' => 'required|string|max:100|regex:/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u', 'dob' => 'required|date_format:Y-m-d|before:today',
        'gender' => 'required|in:Male,Female,Other', 'class_section_id' => 'required|integer|exists:class_sections,id'];

    private function school()
    {
        return DB::table('sch_settings')->orderBy('id')->firstOrFail();
    }

    private function ensureOpen(object $school): void
    {
        abort_unless((bool) $school->online_admission, 403, 'Online admission is currently closed.');
        abort_if($school->online_admission_payment === 'yes', 503, 'Paid online admission is currently unavailable. Please contact the school office.');
    }

    private function fields(): array
    {
        return array_values(array_filter(OnlineAdmissionSettingController::fields(), fn ($field) => $field['available'] && $field['enabled']));
    }

    private function options(): array
    {
        return [
            'classes' => DB::table('class_sections as cs')->join('classes as c', 'c.id', '=', 'cs.class_id')
                ->join('sections as s', 's.id', '=', 'cs.section_id')->orderBy('c.class')->orderBy('s.section')->get(['cs.id', 'c.id as class_id', 'c.class', 's.section']),
            'category_id' => DB::table('categories')->orderBy('category')->get(['id', 'category as label']),
            'school_house_id' => DB::table('school_houses')->orderBy('house_name')->get(['id', 'house_name as label']),
        ];
    }

    private function customDefinitions(array $fields)
    {
        return DB::table('custom_fields')->where('belong_to', 'students')
            ->whereIn('id', collect($fields)->where('custom', true)->pluck('definition_id'))->orderBy('weight')->orderBy('id')->get();
    }

    public function config(Request $request, LoginChallenge $challenge): JsonResponse
    {
        $school = $this->school();
        $fields = $this->fields();
        $open = (bool) $school->online_admission && $school->online_admission_payment !== 'yes';

        return response()->json([
            'open' => $open, 'payment_required' => $school->online_admission_payment === 'yes',
            'instruction' => strip_tags((string) $school->online_admission_instruction),
            'conditions' => strip_tags((string) $school->online_admission_conditions),
            'has_form' => OnlineAdmissionSettingController::formPath((string) $school->online_admission_application_form) !== null,
            'fields' => $open ? array_values(array_filter($fields, fn ($field) => ! $field['custom'])) : [],
            'custom_fields' => $open ? $this->customDefinitions($fields)->map(fn ($field) => [
                'id' => (int) $field->id, 'name' => $field->name, 'type' => $field->type,
                'required' => (bool) $field->validation,
                'options' => array_values(array_filter(array_map('trim', explode(',', (string) $field->field_values)))),
            ]) : [],
            'options' => $this->options(),
            'captcha' => $open ? $challenge->issue($request, 'admission')['image'] : null,
        ]);
    }

    public function form()
    {
        $school = $this->school();
        $this->ensureOpen($school);
        $file = OnlineAdmissionSettingController::formPath((string) $school->online_admission_application_form);
        abort_unless($file, 404, 'Application form unavailable.');

        return response()->download($file, 'application-form.'.strtolower(pathinfo($file, PATHINFO_EXTENSION)), ['X-Content-Type-Options' => 'nosniff']);
    }

    private function rules(array $fields): array
    {
        $rules = self::REQUIRED;
        foreach ($fields as $field) {
            if ($field['custom']) {
                continue;
            }
            $column = $field['column'] === 'documents' ? 'document' : $field['column'];
            $rules[$column] = match ($column) {
                'category_id' => 'nullable|integer|exists:categories,id',
                'school_house_id' => 'nullable|integer|exists:school_houses,id',
                'email' => 'required|email|max:100',
                'guardian_email' => 'nullable|email|max:100',
                'measurement_date' => 'nullable|date_format:Y-m-d|before_or_equal:today',
                'guardian_is' => 'nullable|in:father,mother,other',
                'rte' => 'nullable|in:Yes,No',
                'blood_group' => 'nullable|in:A+,A-,B+,B-,AB+,AB-,O+,O-',
                'cast' => 'nullable|string|max:50',
                'firstname' => 'required|string|max:100|regex:/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u',
                'middlename' => 'nullable|string|max:255|regex:/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u',
                'lastname', 'father_name', 'mother_name', 'guardian_name' => 'nullable|string|max:100|regex:/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u',
                'mobileno', 'father_phone', 'mother_phone', 'guardian_phone' => 'nullable|string|digits:10',
                'guardian_occupation' => 'nullable|string|max:150',
                'current_address', 'permanent_address', 'guardian_address', 'previous_school', 'note' => 'nullable|string|max:4000',
                'image', 'father_pic', 'mother_pic', 'guardian_pic' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
                'document' => 'nullable|file|mimes:pdf,jpg,jpeg,png,webp,doc,docx,txt|max:5120',
                default => 'nullable|string|max:100',
            };
        }

        if (isset($rules['guardian_is'])) {
            $rules['guardian_is'] = 'required|in:father,mother,other';
            foreach (['guardian_name', 'guardian_relation'] as $column) {
                if (isset($rules[$column])) {
                    $rules[$column] = $column === 'guardian_name' ? 'required|string|max:100|regex:/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u' : 'required|string|max:100';
                }
            }
        }

        return $rules;
    }

    private function checkFile($file, string $column): void
    {
        $settings = DB::table('filetypes')->orderBy('id')->first();
        if (! $settings) {
            return;
        }
        $prefix = in_array($column, self::PHOTOS, true) ? 'image' : 'file';
        $list = fn ($value) => array_map(fn ($part) => strtolower(trim($part)), explode(',', (string) $value));
        if (! in_array(strtolower($file->getClientOriginalExtension()), $list($settings->{$prefix.'_extension'}), true)
            || ! in_array(strtolower($file->getMimeType()), $list($settings->{$prefix.'_mime'}), true)
            || $file->getSize() > (int) $settings->{$prefix.'_size'}) {
            throw ValidationException::withMessages([$column => 'Upload does not meet school file settings.']);
        }
    }

    private function authorizedDraft(Request $request)
    {
        $reference = $request->session()->get('public-admission-reference');
        abort_unless(is_string($reference) && preg_match('/^APP-[A-F0-9]{32}$/D', $reference), 404, 'Open your application using reference and date of birth.');

        return DB::table('online_admissions')->where('reference_no', $reference);
    }

    public function save(Request $request, LoginChallenge $challenge, StudentCustomFields $custom, AcademicContext $context): JsonResponse
    {
        $this->ensureOpen($this->school());
        $challenge->verify($request, 'admission');
        $stored = [];
        try {
            $result = DB::transaction(function () use ($request, $custom, $context, &$stored) {
                $context->lock();
                $this->ensureOpen($this->school());
                $fields = $this->fields();
                $data = $request->validate($this->rules($fields) + ['custom_fields' => 'nullable|array', 'edit' => 'nullable|boolean']);
                $edit = (bool) ($data['edit'] ?? false);
                $row = $edit ? $this->authorizedDraft($request)->lockForUpdate()->firstOrFail() : null;
                abort_if($row && ($row->form_status || $row->is_enroll || $row->paid_status), 409, 'This application cannot be edited.');
                StudentRegister::validateProfileValues($data, $row);
                $customValues = $data['custom_fields'] ?? [];
                unset($data['custom_fields'], $data['edit']);
                $customDefinitions = $this->customDefinitions($fields)->keyBy('id');
                foreach (array_keys($customValues) as $id) {
                    if (! $customDefinitions->has((int) $id) || (string) (int) $id !== (string) $id) {
                        throw ValidationException::withMessages(['custom_fields' => 'Unknown or disabled custom field.']);
                    }
                }
                $normalized = [];
                foreach ($customDefinitions as $id => $definition) {
                    $normalized[$id] = $custom->normalize($definition, $customValues[$id] ?? null);
                }
                foreach ([...self::PHOTOS, 'document'] as $column) {
                    if (isset($data[$column]) && $request->hasFile($column)) {
                        $file = $request->file($column);
                        $this->checkFile($file, $column);
                        $stored[] = $path = $file->store('student-information/online', 'local');
                        abort_unless($path, 503, 'Unable to store attachment.');
                        $data[$column] = $path;
                    } else {
                        unset($data[$column]);
                    }
                }
                foreach (['middlename', 'cast', 'blood_group', 'guardian_is', 'guardian_occupation', 'guardian_email', 'height', 'weight', 'note'] as $column) {
                    if (array_key_exists($column, $data)) {
                        $data[$column] ??= '';
                    }
                }

                if (array_key_exists('rte', $data)) {
                    $data['rte'] ??= 'No';
                }
                if ($row) {
                    DB::table('online_admissions')->where('id', $row->id)->update($data + ['updated_at' => now()]);
                    $id = $row->id;
                    $reference = $row->reference_no;
                } else {
                    $reference = 'APP-'.strtoupper(bin2hex(random_bytes(16)));
                    $id = DB::table('online_admissions')->insertGetId($data + [
                        'reference_no' => $reference, 'form_status' => 0, 'is_enroll' => 0, 'paid_status' => 0,
                        'middlename' => '', 'cast' => '', 'route_id' => 0, 'blood_group' => '', 'vehroute_id' => 0,
                        'guardian_is' => '', 'guardian_occupation' => '', 'guardian_email' => '',
                        'father_pic' => '', 'mother_pic' => '', 'guardian_pic' => '', 'height' => '', 'weight' => '', 'note' => '',
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                foreach ($normalized as $definitionId => $value) {
                    DB::table('online_admission_custom_field_value')->updateOrInsert(
                        ['belong_table_id' => $id, 'custom_field_id' => $definitionId], ['field_value' => $value]);
                }

                return $reference;
            });
        } catch (Throwable $error) {
            foreach (array_filter($stored) as $path) {
                Storage::disk('local')->delete($path);
            }
            throw $error;
        }
        $request->session()->put('public-admission-reference', $result);

        return response()->json(['message' => 'Application draft saved. Review before submitting.', 'reference' => $result]);
    }

    public function lookup(Request $request): JsonResponse
    {
        $data = $request->validate(['reference' => 'required|regex:/^APP-[A-F0-9]{32}$/D', 'dob' => 'required|date_format:Y-m-d']);
        $row = DB::table('online_admissions')->where('reference_no', $data['reference'])->where('dob', $data['dob'])->first();
        abort_unless($row, 404, 'Invalid reference or date of birth.');
        $request->session()->put('public-admission-reference', $row->reference_no);

        return $this->review($request);
    }

    public function review(Request $request): JsonResponse
    {
        $row = $this->authorizedDraft($request)->firstOrFail();
        $fields = $this->fields();
        $keys = array_keys(self::REQUIRED);
        foreach ($fields as $field) {
            if (! $field['custom'] && ! in_array($field['column'], [...self::PHOTOS, 'documents'], true)) {
                $keys[] = $field['column'];
            }
        }
        $values = array_intersect_key((array) $row, array_flip($keys));
        $customValues = DB::table('online_admission_custom_field_value')->where('belong_table_id', $row->id)
            ->whereIn('custom_field_id', $this->customDefinitions($fields)->pluck('id'))->pluck('field_value', 'custom_field_id');

        return response()->json(['reference' => $row->reference_no, 'submitted' => (bool) $row->form_status,
            'enrolled' => (bool) $row->is_enroll, 'values' => $values, 'custom_values' => $customValues]);
    }

    public function submit(Request $request, AcademicContext $context, StudentCustomFields $custom): JsonResponse
    {
        $request->validate(['accepted' => 'required|accepted']);
        DB::transaction(function () use ($request, $context, $custom) {
            $context->lock();
            $this->ensureOpen($this->school());
            $row = $this->authorizedDraft($request)->lockForUpdate()->firstOrFail();
            abort_if($row->is_enroll || $row->paid_status, 409, 'Application is already finalized.');
            if (! $row->form_status) {
                $fields = $this->fields();
                $rules = array_diff_key($this->rules($fields), array_flip([...self::PHOTOS, 'document']));
                validator(array_intersect_key((array) $row, $rules), $rules)->validate();
                $definitions = $this->customDefinitions($fields);
                $values = DB::table('online_admission_custom_field_value')->where('belong_table_id', $row->id)
                    ->whereIn('custom_field_id', $definitions->pluck('id'))->pluck('field_value', 'custom_field_id');
                foreach ($definitions as $definition) {
                    $custom->normalize($definition, $values[$definition->id] ?? null);
                }
                DB::table('online_admissions')->where('id', $row->id)->update(['form_status' => 1, 'submit_date' => today(), 'updated_at' => now()]);
            }
        });

        return response()->json(['message' => 'Application submitted. Keep your reference number.']);
    }
}
