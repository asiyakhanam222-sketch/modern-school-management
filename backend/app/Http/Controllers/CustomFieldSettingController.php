<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicContext;
use App\Services\Academics\AcademicReference;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CustomFieldSettingController extends Controller
{
    private const GROUPS = ['students', 'staff', 'transfer_certificate'];

    private const TYPES = ['input', 'number', 'textarea', 'select', 'multiselect', 'checkbox', 'date_picker', 'date_picker_time', 'colorpicker', 'link'];

    public function __construct(private AcademicContext $context, private AcademicReference $references) {}

    private function authorizeAction(string $action = 'view'): void
    {
        abort_unless($this->context->policy->user()['portal'] === 'staff'
            && $this->context->policy->has('custom_fields.view')
            && $this->context->policy->has('custom_fields.'.$action), 403);
    }

    private function fields()
    {
        return DB::table('custom_fields')->whereIn('belong_to', self::GROUPS);
    }

    private function used(int $id): bool
    {
        return DB::table('custom_field_values')->where('custom_field_id', $id)->exists()
            || DB::table('online_admission_custom_field_value')->where('custom_field_id', $id)->exists();
    }

    public function index(): JsonResponse
    {
        $this->authorizeAction();
        $fields = $this->fields()->orderBy('belong_to')->orderBy('weight')->orderBy('id')->get();
        $ids = $fields->pluck('id');
        $usedIds = DB::table('custom_field_values')->whereIn('custom_field_id', $ids)->distinct()->pluck('custom_field_id')
            ->merge(DB::table('online_admission_custom_field_value')->whereIn('custom_field_id', $ids)->distinct()->pluck('custom_field_id'))->unique();

        return response()->json([
            'actions' => array_values(array_filter(['add', 'edit', 'delete'], fn ($action) => $this->context->policy->has('custom_fields.'.$action))),
            'fields' => $fields->map(fn ($field) => [
                'ref' => $this->references->make('settings-custom-field', $field->id),
                'name' => $field->name,
                'group' => $field->belong_to,
                'type' => $field->type,
                'column' => (int) ($field->bs_column ?: 12),
                'values' => (string) $field->field_values,
                'required' => (bool) $field->validation,
                'visible' => (bool) $field->visible_on_table,
                'has_values' => $usedIds->contains($field->id),
            ])->values(),
        ]);
    }

    private function row(string $reference): object
    {
        return $this->fields()->where('id', $this->references->resolve('settings-custom-field', $reference))->lockForUpdate()->firstOrFail();
    }

    private function options(string $values): array
    {
        return array_values(array_unique(array_filter(array_map('trim', explode(',', $values)), fn ($value) => $value !== '')));
    }

    private function audit(string $action, int $id, string $name): void
    {
        DB::table('logs')->insert([
            'action' => $action,
            'message' => 'System Settings / Custom Fields / '.$name,
            'record_id' => (string) $id,
            'user_id' => request()->user()->staff_id,
            'ip_address' => request()->ip(),
            'created_at' => today(),
        ]);
    }

    public function save(Request $request): JsonResponse
    {
        $edit = $request->isMethod('patch');
        $this->authorizeAction($edit ? 'edit' : 'add');
        $data = $request->validate([
            'ref' => $edit ? 'required|string|max:255' : 'prohibited',
            'group' => 'required|in:'.implode(',', self::GROUPS),
            'type' => 'required|in:'.implode(',', self::TYPES),
            'column' => 'required|integer|between:1,12',
            'name' => 'required|string|max:255',
            'values' => 'nullable|string|max:20000|required_if:type,select,multiselect,checkbox,link',
            'required' => 'required|boolean',
            'visible' => 'required|boolean',
            'confirmed' => 'required|accepted',
        ]);
        $values = trim($data['values'] ?? '');
        $choices = in_array($data['type'], ['select', 'multiselect', 'checkbox'], true);
        if ($choices && (! $this->options($values) || collect($this->options($values))->contains(fn ($option) => mb_strlen($option) > 500))) {
            throw ValidationException::withMessages(['values' => 'Enter valid comma-separated choices.']);
        }

        DB::transaction(function () use ($data, $edit, $values, $choices) {
            $this->context->lock();
            $row = $edit ? $this->row($data['ref']) : null;
            $used = $row && $this->used($row->id);
            if ($used && ($row->belong_to !== $data['group'] || $row->type !== $data['type']
                    || ($choices && array_diff($this->options((string) $row->field_values), $this->options($values))))) {
                throw ValidationException::withMessages(['type' => 'Fields with saved values cannot change group, type or remove existing options.']);
            }
            $sameName = $this->fields()->where('belong_to', $data['group'])->where('name', trim($data['name']))
                ->when($row, fn ($query) => $query->where('id', '!=', $row->id))->exists();
            if ($sameName) {
                throw ValidationException::withMessages(['name' => 'A field with this name already exists in the selected group.']);
            }
            $payload = [
                'name' => trim($data['name']),
                'belong_to' => $data['group'],
                'type' => $data['type'],
                'bs_column' => $data['column'],
                'field_values' => $values,
                'validation' => (int) $data['required'],
                'visible_on_table' => (int) $data['visible'],
                'is_active' => 1,
            ];
            if (! $row || $row->belong_to !== $data['group']) {
                $payload['weight'] = ((int) $this->fields()->where('belong_to', $data['group'])->max('weight')) + 1;
            }
            if ($row) {
                DB::table('custom_fields')->where('id', $row->id)->update($payload);
                $this->audit('Update', $row->id, $payload['name']);
            } else {
                $id = DB::table('custom_fields')->insertGetId($payload);
                $this->audit('Insert', $id, $payload['name']);
            }
        });

        return response()->json(['message' => 'Custom field saved successfully.']);
    }

    public function reorder(Request $request): JsonResponse
    {
        $this->authorizeAction('edit');
        $data = $request->validate([
            'group' => 'required|in:'.implode(',', self::GROUPS),
            'order' => 'required|array|max:500',
            'order.*' => 'required|string|distinct|max:255',
            'confirmed' => 'required|accepted',
        ]);
        DB::transaction(function () use ($data) {
            $this->context->lock();
            $ids = array_map(fn ($ref) => $this->references->resolve('settings-custom-field', $ref), $data['order']);
            $expected = $this->fields()->where('belong_to', $data['group'])->pluck('id')->map(fn ($id) => (int) $id)->all();
            if (count($ids) !== count($expected) || array_diff($ids, $expected) || array_diff($expected, $ids)) {
                throw ValidationException::withMessages(['order' => 'The field list has changed. Refresh and try again.']);
            }
            foreach ($ids as $index => $id) {
                DB::table('custom_fields')->where('id', $id)->update(['weight' => $index + 1]);
            }
            $this->audit('Update', $ids[0], $data['group'].' field order');
        });

        return response()->json(['message' => 'Field order updated successfully.']);
    }

    public function destroy(Request $request): JsonResponse
    {
        $this->authorizeAction('delete');
        $data = $request->validate(['ref' => 'required|string|max:255', 'confirmed' => 'required|accepted']);
        DB::transaction(function () use ($data) {
            $this->context->lock();
            $row = $this->row($data['ref']);
            if ($this->used($row->id)) {
                throw ValidationException::withMessages(['ref' => 'This field contains saved values and cannot be deleted.']);
            }
            DB::table('custom_fields')->where('id', $row->id)->delete();
            $this->audit('Delete', $row->id, $row->name);
        });

        return response()->json(['message' => 'Custom field deleted successfully.']);
    }
}
