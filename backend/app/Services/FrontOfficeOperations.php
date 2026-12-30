<?php

namespace App\Services;

use App\Models\FrontOfficeEntry;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FrontOfficeOperations
{
    public function __construct(private StudentRegister $register) {}

    private function policy()
    {
        return $this->register->context->policy;
    }

    private function authorize(string $resource, string $action = 'view'): array
    {
        $spec = FrontOfficeEntry::spec($resource);
        $this->register->authorize($spec['grant'].'.view');
        $this->register->authorize($spec['grant'].'.'.$action);

        return $spec;
    }

    private function query(string $resource): Builder
    {
        $spec = FrontOfficeEntry::spec($resource);

        return DB::table($spec['table'])
            ->when(isset($spec['type']), fn ($query) => $query->where('type', $spec['type']));
    }

    private function staff(): array
    {
        return DB::table('staff')->where('is_active', 1)->orderBy('name')
            ->get(['id', 'employee_id', 'name', 'surname'])
            ->mapWithKeys(fn ($row) => [$row->id => trim("$row->name $row->surname").' · '.$row->employee_id])
            ->all();
    }

    private function options(string $resource): array
    {
        $spec = FrontOfficeEntry::spec($resource);
        $choices = [];

        foreach ($spec['fields'] as $field) {
            if (! isset($field[2]) || isset($choices[$field[2]])) {
                continue;
            }

            $choices[$field[2]] = match ($field[2]) {
                'staff' => $this->staff(),
                'students' => $this->register->context->current() === null ? [] :
                    $this->register->enrolled()
                        ->orderBy('s.firstname')
                        ->get(['e.id', 's.firstname', 's.lastname', 's.admission_no', 'p.class', 'p.section'])
                        ->mapWithKeys(fn ($row) => [
                            $row->id => trim("$row->admission_no · $row->firstname $row->lastname · $row->class / $row->section"),
                        ])->all(),
                'classes' => DB::table('classes')->orderBy('class')->pluck('class', 'id')->all(),
                'references' => DB::table('reference')->orderBy('reference')->pluck('reference', 'reference')->all(),
                'sources' => DB::table('source')->orderBy('source')->pluck('source', 'source')->all(),
                'purposes' => DB::table('visitors_purpose')->orderBy('visitors_purpose')->pluck('visitors_purpose', 'visitors_purpose')->all(),
                'complaint_types' => DB::table('complaint_type')->orderBy('complaint_type')->pluck('complaint_type', 'complaint_type')->all(),
                'statuses' => FrontOfficeEntry::STATUSES,
                'meeting' => ['staff' => 'Staff', 'student' => 'Student'],
                'call_types' => ['Incoming' => 'Incoming', 'Outgoing' => 'Outgoing'],
            };
        }

        return $choices;
    }

    private const ATTACHMENT_EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'doc', 'docx', 'xls', 'xlsx', 'txt', 'csv'];

    private function attachmentLimits(): array
    {
        $settings = DB::table('filetypes')->orderBy('id')->first();
        $extensions = self::ATTACHMENT_EXTENSIONS;
        if ($settings) {
            $configured = array_map(fn ($value) => strtolower(trim($value)), explode(',', (string) $settings->file_extension));
            $extensions = array_values(array_intersect($extensions, $configured));
        }

        return [
            'extensions' => $extensions,
            'max_bytes' => $settings ? (int) $settings->file_size : 5242880,
        ];
    }

    private function filteredQuery(Request $request, string $resource, array $spec): array
    {
        $filters = $request->validate([
            'q' => 'nullable|string|max:100',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
            'status' => ['nullable', Rule::in(array_keys(FrontOfficeEntry::STATUSES))],
            'class_id' => 'nullable|integer',
            'source' => 'nullable|string|max:255',
        ]);
        if (isset($filters['from'], $filters['to']) && $filters['from'] > $filters['to']) {
            throw ValidationException::withMessages(['to' => 'End date must not be before start date.']);
        }
        $query = $this->query($resource);
        if (! empty($filters['q'])) {
            $search = '%'.$filters['q'].'%';
            $columns = array_intersect(array_keys($spec['fields']), [
                'name', 'contact', 'reference_no', 'from_title', 'to_title', 'purpose',
                'description', 'note', 'source', 'complaint_type', 'call_type',
            ]);
            $query->where(function ($where) use ($columns, $search) {
                foreach ($columns as $column) {
                    $where->orWhere($column, 'like', $search);
                }
            });
        }
        if (! empty($filters['from'])) {
            $query->where('date', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->where('date', '<=', $filters['to']);
        }
        if ($resource === 'enquiries') {
            foreach (['status', 'class_id', 'source'] as $filter) {
                if (! empty($filters[$filter])) {
                    $query->where($filter, $filters[$filter]);
                }
            }
            $query->select('enquiry.*')->selectSub(
                DB::table('follow_up')->select('next_date')->whereColumn('enquiry_id', 'enquiry.id')
                    ->orderByDesc('id')->limit(1),
                'latest_follow_up_date'
            );
        }

        return [$query->orderByDesc('id'), $filters];
    }

    public function index(Request $request, string $resource): array
    {
        $spec = $this->authorize($resource);
        [$query] = $this->filteredQuery($request, $resource, $spec);
        $page = $query->paginate(25);
        $choices = $this->options($resource);
        $actions = array_values(array_filter(['add', 'edit', 'delete'], fn ($action) => $this->policy()->has($spec['grant'].'.'.$action)));

        return [
            'fields' => $spec['fields'],
            'columns' => $spec['columns'],
            'choices' => $choices,
            'actions' => $actions,
            'rows' => $page->getCollection()->map(fn ($row) => $this->present($resource, $row))->values(),
            'page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
            'attachments' => isset($spec['attachment']),
            'attachment_limits' => isset($spec['attachment']) ? $this->attachmentLimits() : null,
            'follow_up' => $resource === 'enquiries' && $this->policy()->has('follow_up_admission_enquiry.view'),
            'follow_up_add' => $resource === 'enquiries' && $this->policy()->has('follow_up_admission_enquiry.add'),
            'follow_up_delete' => $resource === 'enquiries' && $this->policy()->has('follow_up_admission_enquiry.delete'),
            'session' => $this->register->context->current(),
            'student_options' => $resource === 'visitors' && $this->register->context->current() !== null
                ? $this->register->enrolled()->orderBy('s.firstname')
                    ->get(['e.id', 'e.class_id', 'e.section_id', 'p.class', 'p.section', 's.firstname', 's.lastname', 's.admission_no'])
                : [],
        ];
    }

    public function exportRows(Request $request, string $resource, int $limit): array
    {
        $spec = $this->authorize($resource);
        [$query, $filters] = $this->filteredQuery($request, $resource, $spec);
        $records = $query->limit($limit + 1)->get();
        abort_if($records->count() > $limit, 422, 'Too many records to export. Narrow the filters and try again.');
        $choices = $this->options($resource);
        $rows = $records->map(function ($record) use ($resource, $spec, $choices) {
            $row = $this->present($resource, $record);
            $result = [];
            foreach ($spec['columns'] as $key) {
                $field = $spec['fields'][$key];
                $value = $key === 'follow_up_date' ? ($row['effective_follow_up_date'] ?? $row[$key]) : $row[$key];
                $result[$field[0]] = isset($field[2]) ? ($choices[$field[2]][$value] ?? $value ?? '') : ($value ?? '');
            }

            return $result;
        })->all();

        return [$rows, $filters];
    }

    private function present(string $resource, object $row, bool $detail = false): array
    {
        $spec = FrontOfficeEntry::spec($resource);
        $data = ['id' => $row->id];
        foreach (array_keys($spec['fields']) as $column) {
            $data[$column] = $row->$column ?? null;
        }
        if ($resource === 'calls' && ($data['follow_up_date'] ?? '') === '0000-00-00') {
            $data['follow_up_date'] = null;
        }
        if ($resource === 'enquiries') {
            $data['effective_follow_up_date'] = $row->latest_follow_up_date ?? $row->follow_up_date;
        }
        if ($resource === 'visitors') {
            foreach (['in_time', 'out_time'] as $key) {
                $value = $data[$key] ?? '';
                if ($value !== '' && ! preg_match('/^\d{2}:\d{2}$/', $value)) {
                    $time = date_parse($value);
                    if ($time['error_count'] === 0 && $time['hour'] !== false) {
                        $data[$key] = sprintf('%02d:%02d', $time['hour'], $time['minute']);
                    }
                }
            }
            if ($detail && $row->staff_id) {
                $staff = DB::table('staff')->where('id', $row->staff_id)->first(['name', 'surname', 'employee_id']);
                $data['staff_label'] = $staff ? trim("$staff->name $staff->surname · $staff->employee_id") : null;
            }
            if ($detail && $row->student_session_id) {
                $student = DB::table('student_session as e')->join('students as s', 's.id', '=', 'e.student_id')
                    ->leftJoin('classes as c', 'c.id', '=', 'e.class_id')
                    ->leftJoin('sections as sec', 'sec.id', '=', 'e.section_id')
                    ->where('e.id', $row->student_session_id)->first(['s.firstname', 's.lastname', 's.admission_no', 'c.class', 'sec.section']);
                $data['student_label'] = $student ? trim("$student->admission_no · $student->firstname $student->lastname · $student->class / $student->section") : null;
            }
        }
        $data['has_attachment'] = ! empty($row->image);

        return $data;
    }

    public function show(string $resource, int $id): array
    {
        $this->authorize($resource);
        $row = $this->query($resource)->where('id', $id)->firstOrFail();

        if ($resource === 'enquiries') {
            $row->latest_follow_up_date = DB::table('follow_up')->where('enquiry_id', $id)->orderByDesc('id')->value('next_date');
        }

        return $this->present($resource, $row, true);
    }

    public function save(Request $request, string $resource, ?int $id = null): array
    {
        $spec = $this->authorize($resource, $id === null ? 'add' : 'edit');
        $oldFile = null;
        $newFile = null;

        try {
            $record = DB::transaction(function () use ($request, $resource, $id, $spec, &$oldFile, &$newFile) {
                $this->register->context->lock();
                $old = $id === null ? null : $this->query($resource)->where('id', $id)->lockForUpdate()->firstOrFail();
                $choices = $this->options($resource);
                $rules = [];
                foreach ($spec['fields'] as $column => $field) {
                    $rules[$column] = explode('|', $field[1]);
                    if (isset($field[2])) {
                        $allowed = array_keys($choices[$field[2]]);
                        if ($old && isset($old->$column)) {
                            $allowed[] = $old->$column;
                        }
                        $rules[$column][] = Rule::in($allowed);
                    }
                }
                if (isset($spec['attachment'])) {
                    $rules['attachment'] = ['nullable', 'file', 'mimes:'.implode(',', self::ATTACHMENT_EXTENSIONS)];
                }
                $data = $request->validate($rules);
                $values = array_intersect_key($data, $spec['fields']);
                $values = $this->normalize($resource, $values, $old);

                if (isset($spec['attachment']) && $request->hasFile('attachment')) {
                    $file = $request->file('attachment');
                    $limits = $this->attachmentLimits();
                    if (! in_array(strtolower($file->getClientOriginalExtension()), $limits['extensions'], true)
                        || $file->getSize() > $limits['max_bytes']) {
                        throw ValidationException::withMessages(['attachment' => 'Upload does not meet school file type and size settings.']);
                    }
                    StudentRegister::validateUpload($file, 'attachment', false);
                    $oldFile = $old->image ?? null;
                    $newFile = $file->store('front-office/'.$resource, 'local');
                    if (! $newFile) {
                        throw ValidationException::withMessages(['attachment' => 'Unable to store attachment.']);
                    }
                    $values['image'] = $newFile;
                }
                if ($id === null) {
                    $recordId = $this->query($resource)->insertGetId($values);
                } else {
                    $recordId = $id;
                    $this->query($resource)->where('id', $id)->update($values);
                }
                $this->audit($id === null ? 'create' : 'update', $spec['table'], $recordId);

                return $recordId;
            });
        } catch (\Throwable $error) {
            $this->removeLocal($resource, $newFile);
            throw $error;
        }
        $this->removeLocal($resource, $oldFile);

        return ['id' => $record];
    }

    private function normalize(string $resource, array $data, ?object $old): array
    {
        $spec = FrontOfficeEntry::spec($resource);
        $nullable = match ($resource) {
            'enquiries' => ['email', 'assigned', 'class_id', 'no_of_child'],
            'visitors' => ['staff_id', 'student_session_id'],
            'calls' => ['follow_up_date'],
            'dispatch', 'receive' => ['date'],
            default => [],
        };

        foreach (array_keys($spec['fields']) as $column) {
            if (! isset($data[$column])) {
                $data[$column] = in_array($column, $nullable, true) ? null : '';
            }
        }
        if ($resource === 'enquiries') {
            $data['status'] = $old ? ($data['status'] ?: $old->status) : 'active';
            if (! $old) {
                $data['created_by'] = request()->user()->staff_id;
            }
        }
        if ($resource === 'visitors') {
            $data['no_of_people'] = $data['no_of_people'] ?: 1;
            if ($data['meeting_with'] === 'staff') {
                if (! $data['staff_id']) {
                    throw ValidationException::withMessages(['staff_id' => 'Select a staff member.']);
                }
                $data['student_session_id'] = null;
            } else {
                if (! $data['student_session_id']) {
                    throw ValidationException::withMessages(['student_session_id' => 'Choose a student in the selected academic session.']);
                }
                $data['staff_id'] = null;
            }
        }
        if (isset($spec['type'])) {
            $data['type'] = $spec['type'];
        }
        if ($resource === 'complaints' && ! $old) {
            $data['email'] = '';
        }

        return $data;
    }

    public function delete(string $resource, int $id): array
    {
        $spec = $this->authorize($resource, 'delete');

        $file = DB::transaction(function () use ($resource, $id, $spec) {
            $this->register->context->lock();
            $old = $this->query($resource)->where('id', $id)->lockForUpdate()->firstOrFail();
            if ($resource === 'enquiries' && DB::table('follow_up')->where('enquiry_id', $id)->exists()) {
                throw ValidationException::withMessages(['record' => 'This enquiry has follow-up history. Preserve the history or remove its follow-ups first.']);
            }
            $this->query($resource)->where('id', $id)->delete();
            $this->audit('delete', $spec['table'], $id);

            return $old->image ?? null;
        });
        $this->removeLocal($resource, $file);

        return ['id' => $id];
    }

    private function localAttachment(string $resource, ?string $path): bool
    {
        return is_string($path) && preg_match(
            '#^front-office/'.preg_quote($resource, '#').'/[A-Za-z0-9._-]+$#D',
            $path
        ) === 1 && ! str_contains($path, '..');
    }

    private function removeLocal(string $resource, ?string $path): void
    {
        if ($this->localAttachment($resource, $path)) {
            Storage::disk('local')->delete($path);
        }
    }

    public function download(string $resource, int $id)
    {
        $spec = $this->authorize($resource);
        abort_unless(isset($spec['attachment']), 404);
        $row = $this->query($resource)->where('id', $id)->firstOrFail();
        $path = $row->image ?? '';
        abort_if($path === '', 404);

        if ($this->localAttachment($resource, $path)) {
            abort_unless(Storage::disk('local')->exists($path), 404);
            return Storage::disk('local')->download($path, basename($path), ['X-Content-Type-Options' => 'nosniff']);
        }

        // Never trust a legacy file path; only serve an existing safe basename
        // from the matching original attachment directory.
        abort_unless(preg_match('/^[A-Za-z0-9._-]+$/D', $path) && ! str_contains($path, '..'), 404);
        abort_unless(in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::ATTACHMENT_EXTENSIONS, true), 404);
        $directory = realpath(base_path('../smart_school_src/uploads/front_office/'.$spec['attachment']));
        $file = $directory ? realpath($directory.DIRECTORY_SEPARATOR.$path) : false;
        abort_unless($file && dirname($file) === $directory && is_file($file), 404);

        return response()->download($file, basename($file), ['X-Content-Type-Options' => 'nosniff']);
    }

    public function contactMatch(Request $request): array
    {
        $this->authorize('enquiries');
        $data = $request->validate(['contact' => 'required|string|digits:10', 'except' => 'nullable|integer']);
        $match = $this->query('enquiries')->where('contact', $data['contact'])
            ->when(isset($data['except']), fn ($query) => $query->where('id', '!=', $data['except']))
            ->first(['name']);

        return ['exists' => $match !== null, 'name' => $match->name ?? null];
    }

    public function followUps(int $id): array
    {
        $this->authorize('enquiries');
        $this->register->authorize('follow_up_admission_enquiry.view');
        $this->query('enquiries')->where('id', $id)->firstOrFail();

        return DB::table('follow_up as f')->leftJoin('staff as s', 's.id', '=', 'f.followup_by')
            ->where('f.enquiry_id', $id)->orderByDesc('f.id')
            ->get(['f.id', 'f.date', 'f.next_date', 'f.response', 'f.note', 's.name as staff_name', 's.surname as staff_surname'])->all();
    }

    public function addFollowUp(Request $request, int $id): array
    {
        $this->authorize('enquiries');
        $this->register->authorize('follow_up_admission_enquiry.view');
        $this->register->authorize('follow_up_admission_enquiry.add');
        $data = $request->validate([
            'date' => 'required|date_format:Y-m-d',
            'next_date' => 'required|date_format:Y-m-d',
            'response' => 'required|string|max:4000',
            'note' => 'nullable|string|max:4000',
        ]);

        $followUp = DB::transaction(function () use ($data, $id) {
            $this->register->context->lock();
            $this->query('enquiries')->where('id', $id)->lockForUpdate()->firstOrFail();
            $followUp = DB::table('follow_up')->insertGetId([
                ...$data,
                'note' => $data['note'] ?? '',
                'enquiry_id' => $id,
                'followup_by' => request()->user()->staff_id,
            ]);
            $this->audit('create', 'follow_up', $followUp);
            return $followUp;
        });

        return ['id' => $followUp];
    }

    public function deleteFollowUp(int $id, int $followUp): array
    {
        $this->authorize('enquiries');
        $this->register->authorize('follow_up_admission_enquiry.view');
        $this->register->authorize('follow_up_admission_enquiry.delete');

        DB::transaction(function () use ($id, $followUp) {
            $this->register->context->lock();
            $this->query('enquiries')->where('id', $id)->lockForUpdate()->firstOrFail();
            $query = DB::table('follow_up')->where('enquiry_id', $id)->where('id', $followUp);
            $query->lockForUpdate()->firstOrFail();
            $query->delete();
            $this->audit('delete', 'follow_up', $followUp);
        });

        return ['id' => $followUp];
    }

    private function audit(string $action, string $table, int $id): void
    {
        DB::table('logs')->insert([
            'action' => $action,
            'message' => 'Front Office / '.$table,
            'record_id' => (string) $id,
            'user_id' => request()->user()->staff_id,
            'ip_address' => request()->ip(),
            'created_at' => today(),
        ]);
    }
}
