<?php

namespace App\Services;

use DateTimeImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Student custom fields are defined by the original school configuration.
 * Legacy definitions are all rendered regardless of is_active (the original
 * has a default value of 0 and does not filter this column).
 */
class StudentCustomFields
{
    public function __construct(private StudentRegister $register) {}

    private const MULTIPLE = ['multiselect', 'checkbox'];
    private const TYPES = ['input', 'number', 'textarea', 'select', 'multiselect', 'checkbox', 'date_picker', 'date_picker_time', 'colorpicker', 'link'];

    private function definitions(bool $visibleOnly = false): Collection
    {
        return DB::table('custom_fields')->where('belong_to', 'students')
            ->when($visibleOnly, fn ($query) => $query->where('visible_on_table', 1))
            ->orderBy('weight')->orderBy('id')->get();
    }

    private function options(object $definition): array
    {
        return array_values(array_unique(array_filter(array_map('trim', explode(',', (string) $definition->field_values)), fn ($option) => $option !== '')));
    }

    private function fieldRows(Collection $definitions, ?int $id, string $table): Collection
    {
        if (!$id || $definitions->isEmpty()) return collect();

        return DB::table($table)->where('belong_table_id', $id)
            ->whereIn('custom_field_id', $definitions->pluck('id'))->orderBy('id')->get()
            ->keyBy('custom_field_id');
    }

    private function fieldError(object $definition, string $message): never
    {
        throw ValidationException::withMessages(['custom_fields.'.($definition->belong_to ?? 'students').'.'.$definition->id => $definition->name.': '.$message]);
    }

    private function dateFormat(string $value, string $type): ?string
    {
        $day = DB::table('sch_settings')->orderBy('id')->value('date_format');
        $formats = $type === 'date_picker' ? ['Y-m-d', $day, 'd-m-Y', 'd/m/Y', 'm/d/Y', 'Y/m/d', 'd-M-Y'] :
            ['Y-m-d\TH:i', 'Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d\TH:i:s', $day.' H:i', $day.' h:i A', $day.' H:i:s'];
        foreach (array_unique(array_filter($formats)) as $format) {
            if (str_contains($value, chr(0))) return null;
            $date = DateTimeImmutable::createFromFormat('!'.$format, $value);
            if ($date && $date->format($format) === $value) {
                return $date->format($type === 'date_picker' ? 'Y-m-d' : 'Y-m-d\TH:i');
            }
        }

        return null;
    }

    public function normalize(object $definition, mixed $input): string
    {
        if ($input === null) $input = '';
        if (in_array($definition->type, self::MULTIPLE, true)) {
            if (is_string($input)) $input = $input === '' ? [] : explode(',', $input);
            if (!is_array($input) || !array_is_list($input) || count($input) > 500) $this->fieldError($definition, 'Choose valid options.');
            $values = [];
            foreach ($input as $value) {
                if ($value === null) continue;
                if (!is_string($value) && !is_numeric($value)) $this->fieldError($definition, 'Choose valid options.');
                $value = trim((string) $value);
                if ($value === '') continue;
                if (!in_array($value, $this->options($definition), true)) $this->fieldError($definition, 'Choose valid options.');
                $values[] = $value;
            }
            $value = implode(',', array_unique($values));
        } else {
            if (!is_string($input) && !is_numeric($input)) $this->fieldError($definition, 'Enter a single value.');
            $value = trim((string) $input);
            if ($value !== '') {
                switch ($definition->type) {
                    case 'number':
                        if (!is_numeric($value) || !is_finite((float) $value)) $this->fieldError($definition, 'Enter a valid number.');
                        break;
                    case 'select':
                        if (!in_array($value, $this->options($definition), true)) $this->fieldError($definition, 'Choose a listed option.');
                        break;
                    case 'date_picker':
                    case 'date_picker_time':
                        $value = $this->dateFormat($value, $definition->type) ?? $this->fieldError($definition, 'Enter a valid date or time.');
                        break;
                    case 'colorpicker':
                        if (!preg_match('/^#[0-9a-f]{6}$/iD', $value)) $this->fieldError($definition, 'Enter a six-digit hexadecimal color.');
                        break;
                    case 'link':
                        if (!filter_var($value, FILTER_VALIDATE_URL) || !in_array(strtolower((string) parse_url($value, PHP_URL_SCHEME)), ['http', 'https'], true)) {
                            $this->fieldError($definition, 'Enter a valid HTTP or HTTPS link.');
                        }
                        break;
                    case 'input':
                    case 'textarea':
                        break;
                    default:
                        $this->fieldError($definition, 'This legacy field type requires a valid definition.');
                }
            }
        }
        if ((bool) $definition->validation && $value === '') $this->fieldError($definition, 'This field is required.');
        if (mb_strlen($value) > 500) $this->fieldError($definition, 'Use at most 500 characters.');
        return $value;
    }

    private function requestValues(Request $request): ?array
    {
        if (!$request->exists('custom_fields')) return null;
        $input = $request->input('custom_fields');
        if (!is_array($input) || array_diff(array_keys($input), ['students']) || !is_array($input['students'] ?? [])) {
            throw ValidationException::withMessages(['custom_fields' => 'Only student custom fields can be saved.']);
        }

        return $input['students'] ?? [];
    }

    private function scopedStudent(int $id): void
    {
        $this->register->enrolled()->where('s.id', $id)->firstOrFail();
    }

    private function scopedApplication(int $id): object
    {
        return DB::table('online_admissions')->where('id', $id)
            ->when($this->register->context->restricted(), fn ($query) =>
                $query->whereIn('class_section_id', $this->register->context->pairs()->select('cs.id')))
            ->firstOrFail();
    }

    private function responseFields(?int $id = null, string $table = 'custom_field_values'): array
    {
        $definitions = $this->definitions();
        $stored = $this->fieldRows($definitions, $id, $table);
        return $definitions->map(function ($field) use ($stored) {
            $value = (string) ($stored->get($field->id)->field_value ?? '');
            $editableValue = $value;
            if ($value !== '' && in_array($field->type, ['date_picker', 'date_picker_time'], true)) {
                $editableValue = $this->dateFormat($value, $field->type) ?? $value;
            }
            return [
                'id' => (int) $field->id, 'name' => $field->name, 'type' => $field->type,
                'required' => (bool) $field->validation, 'visible_on_table' => (bool) $field->visible_on_table,
                'column' => (int) ($field->bs_column ?: 12), 'options' => $this->options($field),
                'value' => $editableValue, 'original_value' => $value, 'supported' => in_array($field->type, self::TYPES, true),
            ];
        })->values()->all();
    }

    // Only the active portal student may access these fields. The controller
    // passes the school-approved definition IDs, never IDs from a client.
    private function authorizePortalStudent(int $id): void
    {
        $identity = $this->register->context->policy->user();
        abort_unless(in_array($identity['portal'], ['student', 'parent'], true)
            && (int) ($identity['selected_student_id'] ?? 0) === $id, 403);
        $this->scopedStudent($id);
    }

    public function portalFields(int $id, array $allowedIds): array
    {
        $this->authorizePortalStudent($id);
        return array_values(array_filter($this->responseFields($id), fn ($field) => in_array($field['id'], $allowedIds, true)));
    }

    public function savePortalFields(Request $request, int $id, array $allowedIds): void
    {
        $this->authorizePortalStudent($id);
        $input = $this->requestValues($request);
        if ($input !== null && array_diff(array_keys($input), $allowedIds)) {
            throw ValidationException::withMessages(['custom_fields' => 'Only school-approved custom fields may be edited.']);
        }
        $this->persist($input, $id, 'custom_field_values', false);
    }
    public function optionsForAdmission(): array
    {
        $this->register->authorize('student.add');
        return ['fields' => $this->responseFields(), 'can_edit' => true];
    }

    public function student(int $id): array
    {
        $this->register->authorize('student.view');
        $this->scopedStudent($id);
        return ['fields' => $this->responseFields($id), 'can_edit' => $this->register->context->policy->has('student.edit')];
    }

    public function application(int $id): array
    {
        $this->register->authorize('online_admission.view');
        $row = $this->scopedApplication($id);
        return ['fields' => $this->responseFields($id, 'online_admission_custom_field_value'),
            'can_edit' => !$row->is_enroll && $this->register->context->policy->has('online_admission.edit')];
    }

    private function persist(?array $input, int $id, string $table, bool $requireAll): void
    {
        if ($input === null && !$requireAll) return;
        $input ??= [];
        $definitions = $this->definitions()->keyBy('id');
        $stored = $this->fieldRows($definitions, $id, $table);
        foreach (array_keys($input) as $key) {
            if (!ctype_digit((string) $key) || (string) (int) $key !== (string) $key || !$definitions->has((int) $key)) {
                throw ValidationException::withMessages(['custom_fields' => 'An unknown or unrelated custom field was submitted. Refresh the form.']);
            }
        }
        $changed = false;
        foreach ($definitions as $key => $definition) {
            if (!array_key_exists($key, $input) && !$requireAll) continue;
            $old = $stored->get($key);
            $raw = $input[$key] ?? '';
            // Preserve previously valid historical values if administrators have changed definitions.
            $candidate = $raw;
            if (in_array($definition->type, self::MULTIPLE, true) && is_array($raw) && array_is_list($raw) && !array_filter($raw, fn ($item) => $item !== null && !is_string($item))) {
                $candidate = implode(',', array_values(array_filter(array_map(fn ($item) => trim((string) $item), $raw), fn ($item) => $item !== '')));
            }
            if ($old && is_string($candidate) && in_array($definition->type, ['date_picker', 'date_picker_time'], true) &&
                $candidate === $this->dateFormat((string) $old->field_value, $definition->type)) $candidate = (string) $old->field_value;
            $same = $old && is_string($candidate) && $candidate === (string) $old->field_value;
            $value = $same && (!$definition->validation || $candidate !== '') && mb_strlen($candidate) <= 500 ? $candidate : $this->normalize($definition, $raw);
            if ($old) {
                // An explicit edit reconciles duplicate historical rows rather
                // than leaving conflicting values which cannot be transferred.
                $query = DB::table($table)->where('belong_table_id', $id)->where('custom_field_id', $key);
                if ((string) $old->field_value !== $value || $query->count() > 1) {
                    $query->update(['field_value' => $value]);
                    $changed = true;
                }
            } elseif (!$old && $value !== '') {
                DB::table($table)->insert(['belong_table_id' => $id, 'custom_field_id' => $key, 'field_value' => $value]);
                $changed = true;
            }
        }
        if ($changed) $this->register->context->audit('update', $table, $id);
    }

    // Hooks must be called inside the parent transaction, after the student's
    // primary enrollment exists. Nested transaction and lock also protect direct use.
    public function saveForStudent(Request $request, int $id, bool $isNew = false): void
    {
        $this->register->authorize($isNew ? 'student.add' : 'student.edit');
        DB::transaction(function () use ($request, $id, $isNew) {
            $this->register->context->lock();
            $this->scopedStudent($id);
            $this->persist($this->requestValues($request), $id, 'custom_field_values', $isNew);
        });
    }

    public function updateStudent(Request $request, int $id): array
    {
        $this->register->authorize('student.view');
        $data = $request->validate(['session_id' => 'required|integer']);
        abort_if((int) $data['session_id'] !== $this->register->context->required(), 409, 'Academic session changed. Reload before saving.');
        $this->saveForStudent($request, $id);
        return $this->student($id);
    }

    public function saveForApplication(Request $request, int $id): void
    {
        $this->register->authorize('online_admission.view');
        $this->register->authorize('online_admission.edit');
        DB::transaction(function () use ($request, $id) {
            $this->register->context->lock();
            $row = $this->scopedApplication($id);
            abort_if((bool) $row->is_enroll, 409, 'This application is already enrolled.');
            $this->persist($this->requestValues($request), $id, 'online_admission_custom_field_value', false);
        });
    }

    public function updateApplication(Request $request, int $id): array
    {
        $this->saveForApplication($request, $id);
        return $this->application($id);
    }

    /**
     * Copy applicant values to a newly created student without modifying the
     * historical application. A missing required value or orphan definition
     * blocks enrollment and can be corrected in the review form.
     */
    public function transferApplication(int $applicationId, int $studentId): void
    {
        $this->register->authorize('online_admission.view');
        $this->register->authorize('online_admission.edit');
        $this->register->authorize('student.add');
        DB::transaction(function () use ($applicationId, $studentId) {
            $this->register->context->lock();
            $application = $this->scopedApplication($applicationId);
            abort_if((bool) $application->is_enroll, 409, 'This application is already enrolled.');
            $this->scopedStudent($studentId);
            $definitions = $this->definitions()->keyBy('id');
            $rows = DB::table('online_admission_custom_field_value')->where('belong_table_id', $applicationId)->orderBy('id')->get();
            foreach ($rows as $row) {
                if (!$definitions->has((int) $row->custom_field_id)) {
                    throw ValidationException::withMessages(['custom_fields' => 'An applicant field has no matching student definition. Restore the original definition before enrolling.']);
                }
            }
            foreach ($rows->groupBy('custom_field_id') as $fieldId => $duplicates) {
                if ($duplicates->pluck('field_value')->uniqueStrict()->count() > 1) {
                    $this->fieldError($definitions[$fieldId], 'Conflicting historic values exist. Edit and save this field in the application first.');
                }
            }
            $values = $rows->keyBy('custom_field_id')->map(fn ($row) => $row->field_value)->all();
            foreach ($definitions as $fieldId => $definition) {
                // Transfer historical data verbatim (even if school options changed).
                // New changes are validated on edit; the original application is retained.
                $value = (string) ($values[$fieldId] ?? '');
                if ((bool) $definition->validation && trim($value) === '') $this->fieldError($definition, 'Review and fill this required field before enrollment.');
                if (mb_strlen($value) > 500) $this->fieldError($definition, 'Review and shorten this field to 500 characters before enrollment.');
                if ($value !== '') DB::table('custom_field_values')->insert([
                    'belong_table_id' => $studentId, 'custom_field_id' => $fieldId, 'field_value' => $value,
                ]);
            }
            if ($rows->isNotEmpty()) $this->register->context->audit('transfer application fields', 'custom_field_values', $studentId);
        });
    }

    public function visibleDirectoryFields(array $studentIds): array
    {
        $this->register->authorize('student.view');
        $definitions = $this->definitions(true);
        $ids = $this->register->enrolled()->whereIn('s.id', $studentIds)->distinct()->pluck('s.id');
        $values = DB::table('custom_field_values')->whereIn('belong_table_id', $ids)
            ->whereIn('custom_field_id', $definitions->pluck('id'))->orderBy('id')->get();
        $perStudent = [];
        foreach ($values as $row) $perStudent[$row->belong_table_id][$row->custom_field_id] = $row->field_value;
        return ['columns' => $definitions->map(fn ($field) => ['id' => (int) $field->id, 'name' => $field->name])->all(), 'values' => $perStudent];
    }
}
