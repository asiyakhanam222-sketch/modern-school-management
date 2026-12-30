<?php

namespace App\Http\Controllers;

use App\Services\StudentCampusService;
use App\Services\StudentCustomFields;
use App\Services\StudentFamilyService;
use App\Services\StudentFeeAssignmentService;
use App\Services\StudentRegister;
use App\Services\SystemFieldPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

class StudentController
{
    public function __construct(private StudentRegister $register) {}

    private const PROFILE_FIELDS = [
        'admission_no', 'roll_no', 'admission_date', 'firstname', 'middlename', 'lastname',
        'dob', 'gender', 'mobileno', 'email', 'rte', 'category_id', 'school_house_id', 'blood_group',
        'religion', 'cast', 'state', 'city', 'pincode', 'current_address', 'permanent_address',
        'father_name', 'father_phone', 'father_occupation', 'mother_name', 'mother_phone', 'mother_occupation',
        'guardian_is', 'guardian_name', 'guardian_email', 'guardian_phone', 'guardian_relation',
        'guardian_occupation', 'guardian_address', 'previous_school', 'height', 'weight', 'measurement_date', 'note',
    ];

    private const PRIVATE_FIELDS = ['adhar_no', 'samagra_id', 'bank_account_no', 'bank_name', 'ifsc_code'];

    private const PHOTOS = ['image', 'father_pic', 'mother_pic', 'guardian_pic'];

    private function masters(): array
    {
        return [
            'hidden_fields' => app(SystemFieldPolicy::class)->hidden('student'),
            'categories' => DB::table('categories')->orderBy('category')->pluck('category', 'id'),
            'houses' => DB::table('school_houses')->orderBy('house_name')->pluck('house_name', 'id'),
        ];
    }

    public function options(): JsonResponse
    {
        $this->register->authorize('student.add');

        return response()->json(['session_id' => $this->register->context->required(),
            'pairs' => $this->register->pairs()->orderBy('c.class')->orderBy('sec.section')->get(['cs.id', 'cs.class_id', 'cs.section_id', 'c.class', 'sec.section'])] + $this->masters() + $this->register->admissionSettings());
    }

    public function index(Request $request): JsonResponse
    {
        $this->register->authorize('student.view');
        $request->validate(['search' => 'nullable|string|max:100', 'page' => 'integer|min:1|max:100000', 'pair' => 'nullable|integer|min:1', 'class_id' => 'nullable|integer|min:1', 'sort' => 'nullable|in:name,admission,newest']);
        $q = $this->register->enrolled();
        if ($request->filled('search')) {
            $term = '%'.$request->input('search').'%';
            $q->where(fn ($w) => $w->where('s.firstname', 'like', $term)->orWhere('s.lastname', 'like', $term)->orWhere('s.admission_no', 'like', $term)->orWhere('s.middlename', 'like', $term)->orWhere('s.roll_no', 'like', $term)->orWhere('s.mobileno', 'like', $term)->orWhere('s.guardian_name', 'like', $term));
        }

        if ($request->filled('pair')) {
            $pair = $this->register->context->pair((int) $request->input('pair'));
            $q->where('e.class_id', $pair->class_id)->where('e.section_id', $pair->section_id);
        }

        if ($request->filled('class_id')) {
            $q->where('e.class_id', (int) $request->input('class_id'));
        }

        $columns = array_map(fn ($field) => 's.'.$field, self::PROFILE_FIELDS);
        match ($request->input('sort', 'name')) {
            'admission' => $q->orderBy('s.admission_no'),'newest' => $q->orderByDesc('s.id'),default => $q->orderBy('s.firstname')
        };
        $page = $q->orderBy('e.id')->paginate(20, ['s.id', 'e.id as enrollment_id', 'p.class', 'p.section', ...$columns]);

        return response()->json([
            'custom_fields' => app(StudentCustomFields::class)->visibleDirectoryFields($page->getCollection()->pluck('id')->all()),
            'session_id' => $this->register->context->required(),
            'pairs' => $this->register->pairs()->orderBy('c.class')->orderBy('sec.section')->get(['cs.id', 'cs.class_id', 'cs.section_id', 'c.class', 'sec.section']),
            'records' => $page,
        ] + $this->masters());
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $this->register->authorize('student.view');
        $input = $request->validate(['enrollment_id' => 'nullable|integer|min:1', 'state' => 'nullable|in:active,disabled']);
        $disabled = ($input['state'] ?? 'active') === 'disabled';
        if ($disabled) {
            $this->register->authorize('disable_student.view');
        }
        $query = $disabled ? $this->register->sessionRecords()->where('s.is_active', 'no')->where('e.is_leave', 0) : $this->register->enrolled();
        $row = $query->where('s.id', $id)
            ->when(! empty($input['enrollment_id']), fn ($q) => $q->where('e.id', $input['enrollment_id']))
            ->orderBy('e.id')->firstOrFail(array_merge(
                ['s.id', 's.is_active', 'e.id as enrollment_id', 'p.class', 'p.section'],
                array_map(fn ($field) => 's.'.$field, [...self::PROFILE_FIELDS, ...self::PRIVATE_FIELDS, ...self::PHOTOS])
            ));
        $photos = [];
        foreach (self::PHOTOS as $field) {
            $photos[$field] = ! empty($row->$field);
            unset($row->$field);
        }
        $row->photos = $photos;
        $row->documents = DB::table('student_doc')->where('student_id', $id)->orderBy('id')->get(['id', 'title']);

        return response()->json($row);
    }

    public function attachment(Request $request, int $id, string $kind, ?int $document = null)
    {
        $this->register->authorize('student.view');
        $input = $request->validate(['state' => 'nullable|in:active,disabled']);
        $disabled = ($input['state'] ?? 'active') === 'disabled';
        if ($disabled) {
            $this->register->authorize('disable_student.view');
        }
        $query = $disabled ? $this->register->sessionRecords()->where('s.is_active', 'no')->where('e.is_leave', 0) : $this->register->enrolled();
        $row = $query->where('s.id', $id)->firstOrFail(['s.id', ...array_map(fn ($field) => 's.'.$field, self::PHOTOS)]);
        if ($kind === 'documents' && $document !== null) {
            $entry = DB::table('student_doc')->where('student_id', $id)->where('id', $document)->firstOrFail();
            $path = $entry->doc;
            $legacyFolder = 'student_documents/'.$id;
        } else {
            abort_unless(in_array($kind, self::PHOTOS, true) && $document === null, 404);
            $path = $row->$kind;
            $legacyFolder = 'student_images';
        }
        abort_if(empty($path), 404);
        if (preg_match('#^student-information/(photos|documents)/[A-Za-z0-9._-]+$#D', $path)) {
            abort_unless(Storage::disk('local')->exists($path), 404);

            return Storage::disk('local')->download($path, basename($path), ['X-Content-Type-Options' => 'nosniff']);
        }
        $name = basename($path);
        abort_unless(preg_match('#^[A-Za-z0-9._-]+$#D', $name) && ! str_contains($name, '..'), 404);
        abort_unless(in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'doc', 'docx', 'txt'], true), 404);
        $directory = realpath(base_path('../smart_school_src/uploads/'.$legacyFolder));
        $file = $directory ? realpath($directory.DIRECTORY_SEPARATOR.$name) : false;
        abort_unless($file && dirname($file) === $directory && is_file($file), 404);

        return response()->download($file, $name, ['X-Content-Type-Options' => 'nosniff']);
    }

    private function saveWithAttachments(Request $request, bool $new, ?int $id = null): int
    {
        $fields = $this->fields($request, $new);
        $rules = ['documents' => 'nullable|array|max:4', 'documents.*.title' => 'required_with:documents.*.file|nullable|string|max:200',
            'documents.*.file' => 'required_with:documents.*.title|nullable|file|mimes:pdf,jpg,jpeg,png,webp,doc,docx,txt|max:5120'];
        foreach (self::PHOTOS as $field) {
            $rules[$field] = 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048';
        }
        $uploads = $request->validate($rules);
        $stored = [];
        $previous = [];
        try {
            $result = DB::transaction(function () use ($request, $fields, $uploads, $id, &$stored, &$previous) {
                $this->register->context->lock();
                $hidden = app(SystemFieldPolicy::class)->hidden('student');
                $values = array_diff_key($fields, array_flip($hidden));
                $uploads = array_diff_key($uploads, array_flip($hidden));
                $old = $id ? $this->register->enrolled()->where('s.id', $id)->firstOrFail(['s.id', ...array_map(fn ($field) => 's.'.$field, self::PHOTOS)]) : null;
                foreach (self::PHOTOS as $field) {
                    if (! empty($uploads[$field])) {
                        StudentRegister::validateUpload($uploads[$field], $field, true);
                        $path = $uploads[$field]->store('student-information/photos', 'local');
                        abort_unless($path, 422, 'Unable to save photo.');
                        $stored[] = $path;
                        $values[$field] = $path;
                        $previous[] = $old?->$field;
                    }
                }
                if ($id !== null) {
                    app(StudentFamilyService::class)->guardContactChanges($id, $values);
                }
                $student = $this->register->save($values, $id);
                app(StudentCustomFields::class)->saveForStudent($request, $student, ! $id);
                if (! $id) {
                    $primary = $this->register->enrolled()->where('s.id', $student)->orderBy('e.id')->firstOrFail(['e.id']);
                    app(StudentFamilyService::class)->assignDuringAdmission($student, $request);
                    app(StudentCampusService::class)->applyAdmission($request, $student, $primary->id);
                    app(StudentFeeAssignmentService::class)->saveFromAdmission($request, $student, $primary->id);
                }
                foreach ($uploads['documents'] ?? [] as $index => $document) {
                    if (empty($document['file'])) {
                        continue;
                    }
                    StudentRegister::validateUpload($document['file'], "documents.$index.file", false);
                    $path = $document['file']->store('student-information/documents', 'local');
                    abort_unless($path, 422, 'Unable to save document.');
                    $stored[] = $path;
                    DB::table('student_doc')->insert(['student_id' => $student, 'title' => $document['title'], 'doc' => $path]);
                }

                return $student;
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($stored);
            throw $exception;
        }
        foreach ($previous as $path) {
            if (is_string($path) && preg_match('#^student-information/photos/[A-Za-z0-9._-]+$#D', $path)) {
                Storage::disk('local')->delete($path);
            }
        }

        return $result;
    }

    private function fields(Request $request, bool $new): array
    {
        $data = $request->validate([
            'session_id' => 'required|integer',
            'admission_no' => ($new && $this->register->admissionSettings()['auto_admission'] ? 'nullable' : 'required').'|string|max:100', 'firstname' => 'required|string|max:100|regex:/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u',
            'lastname' => 'nullable|string|max:100|regex:/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u', 'dob' => 'nullable|date_format:Y-m-d|before_or_equal:today',
            'gender' => 'nullable|string|max:100',
            'guardian_name' => 'nullable|string|max:100|regex:/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u', 'guardian_email' => 'nullable|email|max:100',
            'guardian_phone' => 'nullable|string|digits:10',
            'roll_no' => 'nullable|string|max:100', 'middlename' => 'nullable|string|max:255|regex:/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u',
            'admission_date' => 'nullable|date_format:Y-m-d', 'mobileno' => 'nullable|string|digits:10', 'email' => 'nullable|email|max:100',
            'category_id' => 'nullable|integer|exists:categories,id', 'school_house_id' => 'nullable|integer|exists:school_houses,id',
            'rte' => 'nullable|string|max:20', 'blood_group' => 'nullable|string|max:200',
            'religion' => 'nullable|string|max:100', 'cast' => 'nullable|string|max:50', 'state' => 'nullable|string|max:100',
            'city' => 'nullable|string|max:100', 'pincode' => 'nullable|string|max:100',
            'current_address' => 'nullable|string|max:4000', 'permanent_address' => 'nullable|string|max:4000',
            'father_name' => 'nullable|string|max:100|regex:/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u', 'father_phone' => 'nullable|string|digits:10', 'father_occupation' => 'nullable|string|max:100',
            'mother_name' => 'nullable|string|max:100|regex:/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u', 'mother_phone' => 'nullable|string|digits:10', 'mother_occupation' => 'nullable|string|max:100',
            'guardian_is' => 'nullable|string|max:100', 'guardian_relation' => 'nullable|string|max:100',
            'guardian_occupation' => 'nullable|string|max:150', 'guardian_address' => 'nullable|string|max:4000',
            'previous_school' => 'nullable|string|max:4000', 'height' => 'nullable|string|max:100', 'weight' => 'nullable|string|max:100',
            'measurement_date' => 'nullable|date_format:Y-m-d', 'note' => 'nullable|string|max:200',
            'adhar_no' => 'nullable|string|max:100', 'samagra_id' => 'nullable|string|max:100',
            'bank_account_no' => 'nullable|string|max:100', 'bank_name' => 'nullable|string|max:100', 'ifsc_code' => 'nullable|string|max:100',
        ] + ($new ? ['class_section_id' => 'required|integer|min:1', 'additional_pair_ids' => 'nullable|array|max:19', 'additional_pair_ids.*' => 'integer|distinct|min:1'] : []));
        if ((int) $data['session_id'] !== $this->register->context->required()) {
            throw ValidationException::withMessages(['session_id' => 'Session changed. Reload before saving.']);
        }
        unset($data['session_id']);

        return $data;
    }

    public function sampleImport()
    {
        $this->register->authorize('import_student.view');
        $this->register->authorize('student.add');
        $custom = app(StudentCustomFields::class)->optionsForAdmission()['fields'];
        $header = [...self::PROFILE_FIELDS, ...self::PRIVATE_FIELDS, ...array_map(fn ($f) => 'custom_field_'.$f['id'], $custom)];

        return response()->streamDownload(function () use ($header) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $header, ',', '"', '');
            fclose($out);
        }, 'student-admission-template.csv', ['Content-Type' => 'text/csv', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function import(Request $request): JsonResponse
    {
        $this->register->authorize('import_student.view');
        $this->register->authorize('student.add');
        $body = $request->validate([
            'session_id' => 'required|integer', 'class_section_id' => 'required|integer|min:1',
            'file' => 'required|file|mimes:csv,txt|max:1024|extensions:csv',
            'confirmation' => 'required|in:IMPORT',
        ]);
        $file = fopen($body['file']->getRealPath(), 'r');
        abort_unless($file, 422, 'Unable to read CSV file.');
        $rows = [];
        try {
            $headers = fgetcsv($file, 0, ',', '"', '');
            if (! $headers) {
                throw ValidationException::withMessages(['file' => 'CSV has no header.']);
            }
            $headers = array_map(fn ($s) => strtolower(trim((string) $s)), $headers);
            $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', $headers[0]);
            $aliases = ['date_of_birth' => 'dob', 'house' => 'school_house_id', 'measure_date' => 'measurement_date', 'caste' => 'cast', 'mobile_number' => 'mobileno', 'student_category' => 'category_id'];
            $headers = array_map(fn ($key) => $aliases[$key] ?? $key, $headers);
            $custom = app(StudentCustomFields::class)->optionsForAdmission()['fields'];
            $allowed = [...self::PROFILE_FIELDS, ...self::PRIVATE_FIELDS, ...array_map(fn ($f) => 'custom_field_'.$f['id'], $custom)];
            if (count($headers) !== count(array_unique($headers)) || array_diff($headers, $allowed) || ! in_array('firstname', $headers, true)) {
                throw ValidationException::withMessages(['file' => 'Use the supplied CSV header with unique, recognized columns including firstname.']);
            }
            $line = 1;
            while (($values = fgetcsv($file, 0, ',', '"', '')) !== false) {
                $line++;
                if (count($values) === 1 && $values[0] === null) {
                    continue;
                }
                if (count($rows) >= 100) {
                    throw ValidationException::withMessages(['file' => 'Import no more than 100 students per batch.']);
                }
                if (count($values) !== count($headers)) {
                    throw ValidationException::withMessages(['file' => "CSV row $line has a different number of columns."]);
                }
                $row = array_combine($headers, array_map(fn ($v) => trim((string) $v) === '' ? null : trim((string) $v), $values));
                foreach ($row as $v) {
                    if ($v !== null && ! mb_check_encoding($v, 'UTF-8')) {
                        throw ValidationException::withMessages(['file' => "CSV row $line is not valid UTF-8."]);
                    }
                }
                $rows[$line] = $row;
            }
            if (! $rows) {
                throw ValidationException::withMessages(['file' => 'CSV contains no student rows.']);
            }
        } finally {
            fclose($file);
        }

        $ids = DB::transaction(function () use ($rows, $body) {
            $this->register->context->lock();
            $ids = [];
            foreach ($rows as $line => $row) {
                try {
                    $customValues = [];
                    foreach ($row as $key => $value) {
                        if (str_starts_with($key, 'custom_field_')) {
                            $customValues[(int) substr($key, 13)] = $value;
                        }
                    }
                    $row = array_diff_key($row, array_flip(array_filter(array_keys($row), fn ($key) => str_starts_with($key, 'custom_field_'))));
                    $fields = $this->fields(Request::create('/', 'POST', $row + ['session_id' => $body['session_id'], 'class_section_id' => $body['class_section_id']]), true);
                    $imported = $this->register->save($fields);
                    app(StudentCustomFields::class)->saveForStudent(Request::create('/', 'POST', ['custom_fields' => ['students' => $customValues]]), $imported, true);
                    $ids[] = $imported;
                } catch (ValidationException $err) {
                    $errors = [];
                    foreach ($err->errors() as $messages) {
                        foreach ($messages as $message) {
                            $errors[] = "CSV row $line: ".$message;
                        }
                    }
                    throw ValidationException::withMessages(['file' => $errors]);
                }
            }

            return $ids;
        });

        return response()->json(['count' => count($ids), 'message' => count($ids).' students imported.'], 201);
    }

    public function store(Request $request): JsonResponse
    {
        $this->register->authorize('student.add');

        return response()->json(['id' => $this->saveWithAttachments($request, true)], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $this->register->authorize('student.edit');

        return response()->json(['id' => $this->saveWithAttachments($request, false, $id)]);
    }

    public function withdraw(Request $request, int $id): JsonResponse
    {
        $this->register->authorize('student.delete');
        $data = $request->validate(['session_id' => 'required|integer', 'enrollment_id' => 'nullable|integer|min:1']);

        return response()->json(DB::transaction(function () use ($id, $data) {
            $ctx = $this->register->context;
            $ctx->lock();
            abort_if($ctx->required() !== (int) $data['session_id'], 409, 'Session changed. Reload before withdrawing.');
            $query = $this->register->enrolled()->where('s.id', $id);
            if (! empty($data['enrollment_id'])) {
                $query->where('e.id', $data['enrollment_id']);
            } else {
                abort_if($query->count() > 1, 422, 'Select the specific class enrollment to withdraw.');
            }
            $row = $query->firstOrFail(['e.id']);
            DB::table('student_session')->where('id', $row->id)->update(['is_leave' => 1]);
            $ctx->audit('withdraw', 'student_session', $row->id);

            return ['message' => 'Withdrawn from this session.'];
        }));
    }
}
