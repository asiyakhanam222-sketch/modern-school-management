<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OnlineStudentAdmissionService
{
    private const ATTACHMENTS = ['image', 'father_pic', 'mother_pic', 'guardian_pic', 'document'];

    public function __construct(private StudentRegister $register) {}

    private function attachmentPath(string $kind, string $value): ?string
    {
        if (in_array(trim($value), ['', '[]', 'null'], true)) return null;
        $extension = strtolower(pathinfo($value, PATHINFO_EXTENSION));
        $allowed = $kind === 'document' ? ['pdf','jpg','jpeg','png','webp','doc','docx','txt'] : ['jpg','jpeg','png','webp'];
        $this->ensure(in_array($extension, $allowed, true), 'Unsupported application attachment type.');
        if (preg_match('#^student-information/online/[A-Za-z0-9._-]+$#D', $value)) {
            $this->ensure(Storage::disk('local')->exists($value), 'Application attachment is missing.');
            return Storage::disk('local')->path($value);
        }
        $name = basename($value);
        $this->ensure(preg_match('#^[A-Za-z0-9._-]+$#D', $name) && !str_contains($name, '..'), 'Invalid application attachment path.');
        $directory = realpath(base_path('../smart_school_src/uploads/'.($kind === 'document' ? 'student_documents/online_admission_doc' : 'student_images/online_admission_image')));
        $file = $directory ? realpath($directory.DIRECTORY_SEPARATOR.$name) : false;
        $this->ensure($file && dirname($file) === $directory && is_file($file), 'Application attachment is missing.');
        return $file;
    }

    public function attachment(int $id, string $kind)
    {
        $this->authorize();
        abort_unless(in_array($kind, self::ATTACHMENTS, true), 404);
        $row = $this->query()->where('o.id', $id)->firstOrFail(['o.'.$kind]);
        $file = $this->attachmentPath($kind, (string) $row->$kind);
        abort_unless($file, 404);
        return response()->download($file, basename($file), ['X-Content-Type-Options' => 'nosniff']);
    }

    private function authorize(string $action = 'view'): void
    {
        $this->register->authorize('online_admission.view');
        $this->register->authorize('online_admission.'.$action);
    }

    private function ensure(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['record' => $message]);
        }
    }

    private function query()
    {
        return DB::table('online_admissions as o')
            ->leftJoin('class_sections as cs', 'cs.id', '=', 'o.class_section_id')
            ->leftJoin('classes as c', 'c.id', '=', 'cs.class_id')
            ->leftJoin('sections as sec', 'sec.id', '=', 'cs.section_id')
            ->when($this->register->context->restricted(), fn ($query) =>
                $query->whereIn('o.class_section_id', $this->register->context->pairs()->select('cs.id')));
    }

    private function paymentRequired(): bool
    {
        return DB::table('sch_settings')->orderBy('id')->value('online_admission_payment') === 'yes';
    }

    public function index(Request $request): array
    {
        $this->authorize();
        $input = $request->validate([
            'q' => 'nullable|string|max:100',
            'status' => ['nullable', Rule::in(['pending', 'enrolled', 'draft'])],
            'pair' => 'nullable|integer|min:1',
            'class_id'=>'nullable|integer|min:1',
            'sort'=>'nullable|in:name,admission,newest',
        ]);
        $query = $this->query();
        if (! empty($input['q'])) {
            $term = '%'.$input['q'].'%';
            $query->where(fn ($where) => $where->where('o.firstname', 'like', $term)
                ->orWhere('o.lastname', 'like', $term)->orWhere('o.reference_no', 'like', $term));
        }
        if (! empty($input['pair'])) {
            $this->register->context->pair((int) $input['pair']);
            $query->where('o.class_section_id', $input['pair']);
        }
        if (!empty($input['class_id'])) $query->where('cs.class_id',$input['class_id']);
        match($input['sort']??'newest') {'admission'=>$query->orderBy('o.reference_no'),'name'=>$query->orderBy('o.firstname'),default=>$query->orderByDesc('o.id')};
        switch ($input['status'] ?? '') {
            case 'pending':
                $query->where('o.is_enroll', 0)->where('o.form_status', 1);
                break;
            case 'enrolled':
                $query->where('o.is_enroll', 1);
                break;
            case 'draft':
                $query->where('o.is_enroll', 0)->where('o.form_status', 0);
                break;
        }
        $page = $query->orderByDesc('o.id')->paginate(20, [
            'o.id', 'o.reference_no', 'o.admission_no', 'o.firstname', 'o.lastname',
            'o.is_enroll', 'o.form_status', 'o.paid_status', 'o.submit_date',
            'o.class_section_id', 'c.class', 'sec.section', 'o.dob', 'o.gender', 'o.father_name', 'o.mobileno', 'o.category_id',
        ]);
        $ctx = $this->register->context;

        return [
            'rows' => $page->items(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(),
            'session_id' => $ctx->current(),
            'payment_required' => $this->paymentRequired(),
            'pairs' => $this->register->pairs()->orderBy('c.class')->orderBy('sec.section')->get(['cs.id', 'cs.class_id', 'cs.section_id', 'c.class', 'sec.section']),
            'categories' => DB::table('categories')->orderBy('category')->pluck('category', 'id'),
            'houses' => DB::table('school_houses')->orderBy('house_name')->pluck('house_name', 'id'),
            'can_edit' => $ctx->policy->has('online_admission.edit'),
            'can_enroll' => ! $ctx->restricted() && $ctx->policy->has('online_admission.edit') && $ctx->policy->has('student.add'),
            'can_delete' => ! $ctx->restricted() && $ctx->policy->has('online_admission.delete'),
        ];
    }

    public function show(int $id): object
    {
        $this->authorize();

        $row = $this->query()->where('o.id', $id)->firstOrFail([
            'o.id', 'o.reference_no', 'o.admission_no', 'o.roll_no', 'o.firstname', 'o.middlename', 'o.lastname',
            'o.dob', 'o.gender', 'o.mobileno', 'o.email', 'o.current_address', 'o.permanent_address',
            'o.father_name', 'o.father_phone', 'o.mother_name', 'o.mother_phone',
            'o.guardian_name', 'o.guardian_phone', 'o.guardian_email', 'o.guardian_relation', 'o.guardian_address',
            'o.category_id', 'o.school_house_id', 'o.class_section_id', 'o.submit_date',
            'o.form_status', 'o.paid_status', 'o.is_enroll', 'o.note', 'c.class', 'sec.section',
            'o.admission_date', 'o.rte', 'o.blood_group', 'o.religion', 'o.cast', 'o.height', 'o.weight', 'o.measurement_date',
            'o.father_occupation', 'o.mother_occupation', 'o.guardian_is', 'o.guardian_occupation', 'o.state', 'o.city', 'o.pincode', 'o.previous_school',
            'o.adhar_no', 'o.samagra_id', 'o.bank_account_no', 'o.bank_name', 'o.ifsc_code', 'o.route_id', 'o.vehroute_id', 'o.hostel_room_id',
            ...array_map(fn ($kind) => 'o.'.$kind, self::ATTACHMENTS),
        ]);
        $row->attachments = [];
        foreach (self::ATTACHMENTS as $kind) {
            $row->attachments[$kind] = !in_array(trim((string)$row->$kind), ['', '[]', 'null'], true);
            unset($row->$kind);
        }
        return $row;
    }

    private function row(int $id): object
    {
        $this->query()->where('o.id', $id)->firstOrFail(['o.id']);

        return DB::table('online_admissions')->where('id', $id)->lockForUpdate()->firstOrFail();
    }

    public function update(Request $request, int $id): array
    {
        $this->authorize('edit');
        $data = $request->validate([
            'firstname' => 'required|string|max:100|regex:/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u',
            'middlename' => 'nullable|string|max:255|regex:/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u',
            'lastname' => 'nullable|string|max:100|regex:/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u',
            'dob' => 'nullable|date_format:Y-m-d|before_or_equal:today',
            'gender' => 'nullable|string|max:100',
            'mobileno' => 'nullable|string|digits:10',
            'email' => 'nullable|email|max:100',
            'current_address' => 'nullable|string|max:4000',
            'permanent_address' => 'nullable|string|max:4000',
            'father_name' => 'nullable|string|max:100|regex:/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u',
            'father_phone' => 'nullable|string|digits:10',
            'mother_name' => 'nullable|string|max:100|regex:/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u',
            'mother_phone' => 'nullable|string|digits:10',
            'guardian_name' => 'nullable|string|max:100|regex:/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u',
            'guardian_phone' => 'nullable|string|digits:10',
            'guardian_email' => 'nullable|email|max:100',
            'guardian_relation' => 'nullable|string|max:100',
            'guardian_address' => 'nullable|string|max:4000',
            'class_section_id' => 'nullable|integer',
            'category_id' => 'nullable|integer|exists:categories,id',
            'school_house_id' => 'nullable|integer|exists:school_houses,id',
            'note' => 'nullable|string|max:4000',
            'admission_no' => 'nullable|string|max:100', 'roll_no' => 'nullable|string|max:100', 'admission_date' => 'nullable|date_format:Y-m-d',
            'rte' => 'nullable|string|max:20', 'blood_group' => 'nullable|string|max:200', 'religion' => 'nullable|string|max:100', 'cast' => 'nullable|string|max:50',
            'height' => 'nullable|string|max:100', 'weight' => 'nullable|string|max:100', 'measurement_date' => 'nullable|date_format:Y-m-d',
            'father_occupation' => 'nullable|string|max:100', 'mother_occupation' => 'nullable|string|max:100', 'guardian_is' => 'nullable|string|max:100', 'guardian_occupation' => 'nullable|string|max:150',
            'state' => 'nullable|string|max:100', 'city' => 'nullable|string|max:100', 'pincode' => 'nullable|string|max:100', 'previous_school' => 'nullable|string|max:4000',
            'adhar_no' => 'nullable|string|max:100', 'samagra_id' => 'nullable|string|max:100', 'bank_account_no' => 'nullable|string|max:100', 'bank_name' => 'nullable|string|max:100', 'ifsc_code' => 'nullable|string|max:100',
        ]);

        $uploads = $request->validate([
            'image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
            'father_pic' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
            'mother_pic' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
            'guardian_pic' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
            'document' => 'nullable|file|mimes:pdf,jpg,jpeg,png,webp,doc,docx,txt|max:5120',
        ]);
        $stored = [];
        $old = [];
        try {
        $result = DB::transaction(function () use ($request, $id, $data, $uploads, &$stored, &$old) {
            $ctx = $this->register->context;
            $ctx->lock();
            $row = $this->row($id);
            $this->ensure(! $row->is_enroll, 'Already enrolled applications cannot be edited here.');
            StudentRegister::validateProfileValues($data, $row);
            foreach ($uploads as $kind => $file) {
                if (!$file) continue;
                StudentRegister::validateUpload($file, $kind, $kind !== 'document');
                $path = $file->store('student-information/online','local');
                $this->ensure((bool)$path, 'Unable to save attachment.');
                $stored[] = $path;
                $old[] = $row->$kind;
                $data[$kind] = $path;
            }
            if (! empty($data['class_section_id'])) {
                $ctx->pair((int) $data['class_section_id']);
            }
            foreach (['middlename', 'guardian_email', 'note', 'cast', 'blood_group', 'guardian_is', 'guardian_occupation', 'height', 'weight', 'rte'] as $column) {
                if (array_key_exists($column, $data)) {
                    $data[$column] ??= $column === 'rte' ? 'No' : '';
                }
            }
            DB::table('online_admissions')->where('id', $id)->update($data);
            app(\App\Services\StudentCustomFields::class)->saveForApplication($request, $id);
            $ctx->audit('update', 'online_admissions', $id);

            return ['message' => 'Application updated.'];
        });
        } catch (Throwable $error) {
            Storage::disk('local')->delete($stored);
            throw $error;
        }
        foreach ($old as $path) {
            if (is_string($path) && preg_match('#^student-information/online/[A-Za-z0-9._-]+$#D', $path)) Storage::disk('local')->delete($path);
        }
        return $result;
    }

    public function enroll(Request $request, int $id): array
    {
        $this->authorize('edit');
        $this->register->authorize('student.add');
        abort_if($this->register->context->restricted(), 403);
        $data = $request->validate([
            'session_id' => 'required|integer',
            'admission_no' => 'required|string|max:100',
            'class_section_id' => 'required|integer|min:1',
        ]);

        $copies = [];
        try {
        return DB::transaction(function () use ($request, $id, $data, &$copies) {
            $ctx = $this->register->context;
            $ctx->lock();
            abort_if($ctx->required() !== (int) $data['session_id'], 409, 'Academic session changed. Reload before enrolling.');
            $row = $this->row($id);
            $this->ensure(! $row->is_enroll, 'This application is already enrolled.');
            $this->ensure((int) $row->form_status === 1, 'The application must be submitted before enrollment.');
            $this->ensure(! $this->paymentRequired() || ((int) $row->paid_status === 1 && DB::table('online_admission_payment')->where('online_admission_id', $id)->exists()), 'Admission payment is not verified. Do not enroll until the payment is recorded.');
            $this->ensure(! empty($row->firstname) && ! empty($row->dob) && ! empty($row->gender), 'First name, date of birth and gender are required.');
            $this->ensure(empty($row->category_id) || DB::table('categories')->where('id', $row->category_id)->exists(), 'Choose a valid student category.');
            $this->ensure(empty($row->school_house_id) || DB::table('school_houses')->where('id', $row->school_house_id)->exists(), 'Choose a valid student house.');
            // Preserve the application originals and copy validated files into the student record.
            $attachments = [];
            foreach (self::ATTACHMENTS as $kind) {
                $file = $this->attachmentPath($kind, (string) $row->$kind);
                if (!$file) continue;
                $folder = $kind === 'document' ? 'documents' : 'photos';
                $path = 'student-information/'.$folder.'/'.Str::uuid().'.'.strtolower(pathinfo($file, PATHINFO_EXTENSION));
                $stream = fopen($file, 'rb');
                $this->ensure((bool)$stream, 'Unable to read application attachment.');
                try {
                    $this->ensure(Storage::disk('local')->put($path, $stream), 'Unable to copy application attachment.');
                } finally { if (is_resource($stream)) fclose($stream); }
                $copies[] = $path;
                $attachments[$kind] = $path;
            }
            // The original route_id is not a pickup ID. Require explicit review and valid selection rather than silently discard it.
            if (!empty($row->route_id) || !empty($row->vehroute_id) || !empty($row->hostel_room_id)) {
                $this->ensure($request->boolean('campus.enabled') && $request->boolean('campus_reviewed'), 'Review and confirm the application transport/hostel choices before enrollment.');
                $this->ensure((empty($row->route_id) && empty($row->vehroute_id)) || ($request->filled('campus.vehicle_route_id') && $request->filled('campus.pickup_id')), 'Choose a valid route, vehicle and pickup for this applicant.');
                $this->ensure(empty($row->hostel_room_id) || $request->filled('campus.hostel_room_id'), 'Choose a valid hostel room for this applicant.');
            }
            $fields = [];
            foreach ([
                'roll_no', 'firstname', 'middlename', 'lastname', 'rte', 'mobileno', 'email', 'state', 'city', 'pincode',
                'religion', 'cast', 'dob', 'gender', 'current_address', 'permanent_address', 'category_id', 'school_house_id',
                'blood_group', 'adhar_no', 'samagra_id', 'bank_account_no', 'bank_name', 'ifsc_code', 'guardian_is',
                'father_name', 'father_phone', 'father_occupation', 'mother_name', 'mother_phone', 'mother_occupation',
                'guardian_name', 'guardian_relation', 'guardian_phone', 'guardian_occupation', 'guardian_address',
                'guardian_email', 'previous_school', 'height', 'weight', 'measurement_date',
            ] as $column) {
                $fields[$column] = $row->$column;
            }
            foreach (['blood_group', 'guardian_is', 'guardian_occupation', 'height', 'weight'] as $column) {
                $fields[$column] ??= '';
            }
            $fields['note'] = mb_substr((string) $row->note, 0, 200);
            $fields['admission_no'] = $data['admission_no'];
            $fields['class_section_id'] = $data['class_section_id'];
            $fields['admission_date'] = $row->admission_date ?: today()->toDateString();
            foreach ($attachments as $kind => $path) if ($kind !== 'document') $fields[$kind] = $path;
            $student = $this->register->save($fields);
            $primary = $this->register->enrolled()->where('s.id',$student)->orderBy('e.id')->firstOrFail(['e.id']);
            app(\App\Services\StudentCustomFields::class)->transferApplication($id,$student);
            app(\App\Services\StudentFamilyService::class)->assignDuringAdmission($student,$request);
            app(\App\Services\StudentCampusService::class)->applyAdmission($request,$student,$primary->id);
            app(\App\Services\StudentFeeAssignmentService::class)->saveFromAdmission($request,$student,$primary->id);
            if (isset($attachments['document'])) DB::table('student_doc')->insert(['student_id' => $student, 'title' => 'Online admission document', 'doc' => $attachments['document']]);
            DB::table('online_admissions')->where('id', $id)->update([
                'is_enroll' => 1, 'admission_no' => $data['admission_no'], 'class_section_id' => $data['class_section_id'],
            ]);
            $ctx->audit('enroll', 'online_admissions', $id);

            return ['id' => $student, 'message' => 'Student enrolled successfully. Selected linked assignments have been saved.'];
        });
        } catch (Throwable $error) {
            Storage::disk('local')->delete($copies);
            throw $error;
        }
    }

    public function delete(int $id): array
    {
        $this->authorize('delete');
        abort_if($this->register->context->restricted(), 403);

        return DB::transaction(function () use ($id) {
            $ctx = $this->register->context;
            $ctx->lock();
            $row = $this->row($id);
            $this->ensure(! $row->is_enroll && (int) $row->paid_status === 0, 'Enrolled or paid applications cannot be deleted.');
            foreach (['gateway_ins', 'online_admission_payment'] as $table) {
                $this->ensure(! DB::table($table)->where('online_admission_id', $id)->exists(), 'Payment or gateway history must be preserved.');
            }
            $this->ensure(! DB::table('online_admission_custom_field_value')->where('belong_table_id', $id)->exists(), 'Application custom field history must be preserved.');
            foreach (['image', 'document', 'father_pic', 'mother_pic', 'guardian_pic'] as $column) {
                $this->ensure(in_array(trim((string) $row->$column), ['', '[]', 'null'], true), 'Application documents and images must be preserved.');
            }
            DB::table('online_admissions')->where('id', $id)->delete();
            $ctx->audit('delete', 'online_admissions', $id);

            return ['message' => 'Unused application deleted.'];
        });
    }
}
