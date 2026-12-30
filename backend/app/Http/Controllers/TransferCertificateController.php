<?php

namespace App\Http\Controllers;

use App\Services\CertificateDocuments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class TransferCertificateController extends Controller
{
    private const IMAGES = ['header_image' => 'Header image', 'class_teacher_signature' => 'Class teacher signature', 'checked_by' => 'Checked by', 'signature_of_principle' => 'Principal signature'];

    // The legacy transfer-certificate field catalogue. Existing stored choices override these initial defaults.
    private const FIELDS = [
        'tc_no' => ['TC number', '', true], 'admission_no' => ['Admission number', 'admission_no', true],
        'firstname' => ['First name', 'firstname', false], 'middlename' => ['Middle name', 'middlename', false], 'lastname' => ['Last name', 'lastname', true],
        'admission_date' => ['Admission date', 'admission_date', true], 'roll_no' => ['Roll number', 'roll_no', false],
        'dob' => ['Date of birth', 'dob', true], 'student_photo' => ['Student photo', 'image', false], 'student_email' => ['Email', 'email', true],
        'gender' => ['Gender', 'gender', true], 'category' => ['Category', 'category', true], 'religion' => ['Religion', 'religion', true],
        'cast' => ['Caste', 'cast', true], 'is_student_house' => ['House', 'house_name', true], 'is_blood_group' => ['Blood group', 'blood_group', false],
        'student_height' => ['Height', 'height', true], 'student_weight' => ['Weight', 'weight', true], 'if_guardian_is' => ['Guardian is', 'guardian_is', false],
        'father_name' => ['Father name', 'father_name', true], 'father_occupation' => ['Father occupation', 'father_occupation', true], 'father_phone' => ['Father phone', 'father_phone', true],
        'mother_name' => ['Mother name', 'mother_name', true], 'mother_occupation' => ['Mother occupation', 'mother_occupation', true], 'mother_phone' => ['Mother phone', 'mother_phone', true],
        'current_address' => ['Current address', 'current_address', true], 'permanent_address' => ['Permanent address', 'permanent_address', true],
        'national_identification_no' => ['National identification number', 'adhar_no', true], 'local_identification_no' => ['Local identification number', 'samagra_id', true],
        'rte' => ['RTE', 'rte', true], 'guardian_name' => ['Guardian name', 'guardian_name', false], 'guardian_relation' => ['Guardian relation', 'guardian_relation', false],
        'guardian_phone' => ['Guardian phone', 'guardian_phone', false], 'guardian_occupation' => ['Guardian occupation', 'guardian_occupation', false], 'guardian_address' => ['Guardian address', 'guardian_address', false], 'guardian_email' => ['Guardian email', 'guardian_email', false],
        'bank_account_no' => ['Bank account number', 'bank_account_no', false], 'bank_name' => ['Bank name', 'bank_name', false], 'ifsc_code' => ['IFSC code', 'ifsc_code', false],
        'father_pic' => ['Father photo', 'father_pic', false], 'mother_pic' => ['Mother photo', 'mother_pic', false], 'guardian_pic' => ['Guardian photo', 'guardian_pic', false],
    ];

    public function __construct(private CertificateDocuments $documents) {}

    private function tabs(): array
    {
        return array_values(array_filter(['download', 'prepare', 'settings', 'verify'], fn ($tab) => $this->documents->can(match ($tab) {
            'download' => 'download_tc.view','prepare' => 'prepare_tc.view','settings' => 'tc_settings.view','verify' => 'verify_tc.view'
        })));
    }

    public function access(): JsonResponse
    {
        $tabs = $this->tabs();
        abort_unless(count($tabs), 403);

        return response()->json(['tabs' => $tabs]);
    }

    private function settingsRow(): object
    {
        return DB::table('transfer_certificate_settings')->orderBy('id')->first() ?? (object) ['tc_no_start' => 1, 'affiliation_no' => '', 'footer_content' => ''];
    }

    private function nextNumber(?object $settings = null): int
    {
        return max(1, (int) ($settings ?? $this->settingsRow())->tc_no_start, 1 + (int) DB::table('transfer_certificate_no')->max('tc_no'));
    }

    private function customFields()
    {
        return DB::table('custom_fields')->where('belong_to', 'transfer_certificate')->orderBy('weight')->orderBy('id')->get();
    }

    private function configuredFields(): array
    {
        $stored = DB::table('transfer_certificate_fields')->orderBy('position')->orderBy('id')->get()->keyBy('name');
        $fields = [];
        $position = 1;
        foreach (self::FIELDS as $key => [$label, $column, $default]) {
            $existing = $stored->get($key);
            $fields[] = ['key' => $key, 'label' => $label, 'enabled' => $key === 'tc_no' || ($existing ? ((bool) $existing->status && (bool) $existing->is_active) : $default), 'position' => $existing?->position ?? $position, 'custom' => false];
            $position++;
        }
        foreach ($this->customFields() as $field) {
            $existing = $stored->get($field->name);
            $fields[] = ['key' => $this->documents->ref('tc-custom', $field->id), 'label' => $field->name, 'enabled' => ((bool) $existing?->status && (bool) $existing?->is_active), 'position' => $existing?->position ?? $position, 'custom' => true];
            $position++;
        }
        usort($fields, fn ($a, $b) => $a['position'] <=> $b['position']);

        return $fields;
    }

    public function settings(): JsonResponse
    {
        $this->documents->authorize('tc_settings.view');
        $settings = $this->settingsRow();

        return response()->json(['next_number' => $this->nextNumber($settings), 'affiliation_no' => $settings->affiliation_no ?? '',
            'footer_content' => $settings->footer_content ?? '', 'images' => collect(self::IMAGES)->map(fn ($label, $field) => ['label' => $label, 'exists' => ! empty($settings->$field)])->all(),
            'fields' => $this->configuredFields()]);
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $this->documents->authorize('tc_settings.view');
        $rules = ['confirmed' => 'accepted', 'next_number' => 'required|integer|min:1|max:2147483647', 'affiliation_no' => 'nullable|string|max:255', 'footer_content' => 'nullable|string|max:16000'];
        foreach (self::IMAGES as $key => $label) {
            $rules[$key] = 'nullable|image|mimes:jpg,jpeg,png,gif|max:2048';
            $rules['remove_'.$key] = 'nullable|boolean';
        }
        $data = $request->validate($rules);
        $newFiles = [];
        $oldFiles = [];
        try {
            DB::transaction(function () use ($request, $data, &$newFiles, &$oldFiles) {
                $this->documents->context->lock();
                $current = $this->settingsRow();
                $this->documents->check($data['next_number'] >= $this->nextNumber($current), 'The next certificate number cannot be lower than the current next number.');
                $update = ['tc_no_start' => (int) $data['next_number'], 'footer_content' => $data['footer_content'] ?? ''];
                if (Schema::hasColumn('transfer_certificate_settings', 'affiliation_no')) {
                    $update['affiliation_no'] = $data['affiliation_no'] ?? '';
                } else {
                    $this->documents->check(empty($data['affiliation_no']), 'Affiliation number requires the updated database schema.');
                }
                foreach (self::IMAGES as $key => $label) {
                    if ($request->hasFile($key)) {
                        $update[$key] = $this->documents->upload($request, $key);
                        $newFiles[] = $update[$key];
                        $oldFiles[] = $current->$key ?? null;
                    } elseif (! empty($data['remove_'.$key])) {
                        $update[$key] = '';
                        $oldFiles[] = $current->$key ?? null;
                    }
                }
                if (isset($current->id)) {
                    DB::table('transfer_certificate_settings')->where('id', $current->id)->update($update);
                } else {
                    DB::table('transfer_certificate_settings')->insert($update + ['create_at' => now()]);
                }
                $this->documents->context->audit('update', 'Transfer certificate settings', $current->id ?? 1);
            });
        } catch (\Throwable $error) {
            foreach ($newFiles as $file) {
                $this->documents->discard($file);
            }
            throw $error;
        }
        foreach ($oldFiles as $file) {
            $this->documents->discard($file);
        }

        return response()->json(['message' => 'Transfer certificate settings saved']);
    }

    public function saveFields(Request $request): JsonResponse
    {
        $this->documents->authorize('tc_settings.view');
        $data = $request->validate(['confirmed' => 'accepted', 'fields' => 'required|array|min:1|max:250', 'fields.*.key' => 'required|string|distinct', 'fields.*.enabled' => 'required|boolean']);
        DB::transaction(function () use ($data) {
            $this->documents->context->lock();
            $available = collect($this->configuredFields())->keyBy('key');
            $this->documents->check(count($data['fields']) === $available->count(), 'Reload the field list before saving.');
            foreach ($data['fields'] as $position => $field) {
                $known = $available->get($field['key']);
                $this->documents->check((bool) $known, 'Unknown transfer certificate field.');
                $name = $field['key'];
                if ($known['custom']) {
                    $id = $this->documents->id('tc-custom', $name);
                    $name = $this->customFields()->firstWhere('id', $id)?->name;
                    $this->documents->check((bool) $name, 'Custom field no longer exists.');
                }
                DB::table('transfer_certificate_fields')->updateOrInsert(['name' => $name], ['lang_key' => $known['custom'] ? $name : $field['key'], 'status' => $field['key'] === 'tc_no' ? 1 : (int) $field['enabled'], 'position' => $position + 1, 'is_default' => $known['custom'] ? 0 : 1, 'is_active' => 1]);
            }
            $this->documents->context->audit('update', 'Transfer certificate field order', 1);
        });

        return response()->json(['message' => 'Certificate fields saved']);
    }

    public function roster(Request $request): JsonResponse
    {
        $mode = $request->query('mode', 'download');
        abort_unless(in_array($mode, ['prepare', 'download'], true), 404);
        $this->documents->authorize(($mode === 'prepare' ? 'prepare_tc' : 'download_tc').'.view');
        $request->validate(['class' => 'nullable|string', 'pair' => 'nullable|string', 'q' => 'nullable|string|max:120', 'page' => 'nullable|integer|min:1|max:10000']);
        $options = $this->documents->classOptions();
        $base = ['options' => $options, 'rows' => [], 'total' => 0, 'page' => 1, 'last_page' => 1, 'next_number' => $this->nextNumber()];
        if (! $request->filled('class')) {
            return response()->json($base);
        }
        $query = $this->documents->studentFilters($request, $this->documents->roster(), $options);
        $total = (clone $query)->count();
        $last = max(1, (int) ceil($total / 25));
        $page = min($last, (int) $request->query('page', 1));
        $students = $query->orderBy('s.firstname')->orderBy('e.id')->forPage($page, 25)->get();
        $issued = DB::table('transfer_certificate_no')->whereIn('student_session_id', $students->pluck('enrollment'))->orderByDesc('tc_no')->get()->groupBy('student_session_id');
        $rows = $students->map(fn ($student) => $this->documents->studentRow($student) + ['issued_number' => $issued->get($student->enrollment)?->first()?->tc_no])->all();

        return response()->json(array_replace($base, ['rows' => $rows, 'total' => $total, 'page' => $page, 'last_page' => $last]));
    }

    private function student(Request $request): object
    {
        return $this->documents->roster()->where('e.id', $this->documents->id('enrollment', $request->query('ref')))->firstOrFail();
    }

    public function prepare(Request $request): JsonResponse
    {
        $this->documents->authorize('prepare_tc.view');
        $student = $this->student($request);
        $values = DB::table('custom_field_values')->where('belong_table_id', $student->id)->whereIn('custom_field_id', $this->customFields()->pluck('id'))->pluck('field_value', 'custom_field_id');

        return response()->json(['student' => $this->documents->studentRow($student), 'fields' => $this->customFields()->map(fn ($field) => ['ref' => $this->documents->ref('tc-custom', $field->id), 'label' => $field->name, 'type' => $field->type, 'required' => (bool) $field->validation, 'options' => array_values(array_filter(array_map('trim', explode(',', (string) $field->field_values)))), 'value' => $values->get($field->id, '')])->all()]);
    }

    public function savePrepare(Request $request): JsonResponse
    {
        $this->documents->authorize('prepare_tc.view');
        $data = $request->validate(['confirmed' => 'accepted', 'values' => 'present|array|max:200']);
        DB::transaction(function () use ($request, $data) {
            $this->documents->context->lock();
            $student = $this->student($request);
            $fields = $this->customFields()->keyBy(fn ($field) => $this->documents->ref('tc-custom', $field->id));
            foreach ($data['values'] as $reference => $value) {
                $this->documents->check($fields->has($reference), 'Unknown custom field.');
            }
            foreach ($fields as $reference => $field) {
                $value = $data['values'][$reference] ?? '';
                $multi = is_array($value);
                $this->documents->check(is_string($value) || ($multi && count($value) <= 100 && count(array_filter($value, 'is_string')) === count($value)), 'Invalid custom field value.');
                $options = array_values(array_filter(array_map('trim', explode(',', (string) $field->field_values))));
                if (in_array($field->type, ['select', 'radio', 'checkbox', 'multiselect'], true) && $value !== '') {
                    foreach ((array) $value as $option) {
                        $this->documents->check(in_array($option, $options, true), 'Choose a valid option for '.$field->name.'.');
                    }
                }
                if ($multi) {
                    $value = implode(',', $value);
                }
                $this->documents->check(mb_strlen($value) <= 500 && (! $field->validation || trim($value) !== ''), $field->name.' is required or exceeds the allowed length.');
                if ($value !== '') {
                    if ($field->type === 'date_picker') {
                        $this->documents->check((bool) \DateTimeImmutable::createFromFormat('!Y-m-d', $value) && \DateTimeImmutable::createFromFormat('!Y-m-d', $value)->format('Y-m-d') === $value, 'Choose a valid date for '.$field->name.'.');
                    }
                    if ($field->type === 'date_picker_time') {
                        $this->documents->check((bool) \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value) && \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value)->format('Y-m-d\TH:i') === $value, 'Choose a valid date and time for '.$field->name.'.');
                    }
                    if ($field->type === 'colorpicker') {
                        $this->documents->check((bool) preg_match('/^#[0-9a-fA-F]{6}$/D', $value), 'Choose a color for '.$field->name.'.');
                    }
                    if ($field->type === 'link') {
                        $this->documents->check(filter_var($value, FILTER_VALIDATE_URL) && in_array(parse_url($value, PHP_URL_SCHEME), ['http', 'https'], true), 'Enter a valid HTTP or HTTPS link for '.$field->name.'.');
                    }
                }
                if ($field->type === 'number' && $value !== '') {
                    $this->documents->check(is_numeric($value), 'Enter a number for '.$field->name.'.');
                }
                DB::table('custom_field_values')->updateOrInsert(['belong_table_id' => $student->id, 'custom_field_id' => $field->id], ['field_value' => $value]);
            }
            $this->documents->context->audit('update', 'Transfer certificate preparation', $student->id);
        });

        return response()->json(['message' => 'Transfer certificate details saved']);
    }

    public function issue(Request $request)
    {
        $this->documents->authorize('download_tc.view');
        $data = $request->validate(['confirmed' => 'accepted', 'refs' => 'required|array|min:1|max:30', 'refs.*' => 'required|string|distinct', 'reissue' => 'nullable|boolean']);

        return DB::transaction(function () use ($data) {
            $this->documents->context->lock();
            $settings = $this->settingsRow();
            $number = $this->nextNumber($settings);
            $rows = [];
            foreach ($data['refs'] as $reference) {
                $student = $this->documents->roster()->where('e.id', $this->documents->id('enrollment', $reference))->firstOrFail();
                $previous = DB::table('transfer_certificate_no')->where('student_session_id', $student->enrollment)->orderByDesc('tc_no')->first();
                if ($previous && empty($data['reissue'])) {
                    $rows[] = $this->documentRow($student, (int) $previous->tc_no, (bool) $previous->is_regenerte);

                    continue;
                }
                DB::table('transfer_certificate_no')->insert(['student_session_id' => $student->enrollment, 'tc_no' => $number, 'is_regenerte' => $previous ? 1 : 0, 'create_at' => now()]);
                $rows[] = $this->documentRow($student, $number, (bool) $previous);
                $this->documents->context->audit('create', 'Transfer certificate issuance', $student->enrollment);
                $number++;
            }

            // PDF generation is inside the transaction; a failure does not consume numbers.
            return $this->render($rows, $settings);
        });
    }

    public function verify(Request $request)
    {
        $this->documents->authorize('verify_tc.view');
        $data = $request->validate(['number' => 'required|integer|min:1|max:2147483647']);
        $record = DB::table('transfer_certificate_no')->where('tc_no', $data['number'])->firstOrFail();
        $student = $this->documents->roster(true, true)->where('e.id', $record->student_session_id)->firstOrFail();

        return $this->render([$this->documentRow($student, (int) $record->tc_no, (bool) $record->is_regenerte)], $this->settingsRow());
    }

    private function documentRow(object $student, int $number, bool $reissue): array
    {
        $details = [];
        $fields = $this->configuredFields();
        $custom = DB::table('custom_fields as f')->leftJoin('custom_field_values as v', fn ($join) => $join->on('v.custom_field_id', '=', 'f.id')->where('v.belong_table_id', $student->id))->where('f.belong_to', 'transfer_certificate')->get(['f.id', 'v.field_value'])->keyBy('id');
        foreach ($fields as $field) {
            if (! $field['enabled'] || $field['key'] === 'tc_no') {
                continue;
            }
            if ($field['custom']) {
                $value = $custom->get($this->documents->id('tc-custom', $field['key']))?->field_value;
                $details[] = ['label' => $field['label'], 'value' => $value, 'image' => null];

                continue;
            }
            [, $column] = self::FIELDS[$field['key']];
            $value = $student->$column ?? '';
            $isPhoto = in_array($column, ['image', 'father_pic', 'mother_pic', 'guardian_pic'], true);
            $details[] = ['label' => $field['label'], 'value' => $isPhoto ? '' : $value, 'image' => $isPhoto ? $this->documents->image($value, 'student_images') : null];
        }

        return ['name' => $this->documents->name($student), 'number' => $number, 'reissue' => $reissue, 'details' => $details, 'class' => $student->class.' '.$student->section];
    }

    private function render(array $rows, object $settings)
    {
        $images = [];
        foreach (self::IMAGES as $field => $label) {
            $images[$field] = $this->documents->imageFor('transfer', $field, $settings->$field ?? null);
        }
        $school = DB::table('sch_settings')->orderBy('id')->first();

        return $this->documents->pdf('exports.transfer-certificate', compact('rows', 'settings', 'images', 'school') + ['footer' => $this->documents->richText($settings->footer_content ?? '')], 'transfer-certificate.pdf');
    }
}
