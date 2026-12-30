<?php

namespace App\Services;

use App\Services\Academics\AcademicContext;
use App\Services\Academics\AcademicReference;
use Dompdf\Dompdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class CertificateDocuments
{
    public function __construct(public AcademicContext $context, private AcademicReference $references) {}

    public function can(string $permission): bool
    {
        return $this->context->policy->user()['portal'] === 'staff'
            && $this->context->policy->has($permission);
    }

    public function authorize(string $permission): void
    {
        abort_unless($this->can($permission), 403);
    }

    public function ref(string $kind, int $id): string
    {
        return $this->references->make('certificate-'.$kind, $id);
    }

    public function id(string $kind, mixed $ref): int
    {
        return $this->references->resolve('certificate-'.$kind, $ref);
    }

    public function check(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['certificate' => $message]);
        }
    }

    public function spec(string $kind): array
    {
        $cardFields = ['title' => 'ID card title', 'school_name' => 'School name', 'school_address' => 'Address, phone and email', 'header_color' => 'Header color'];
        $images = ['background' => 'Background image', 'logo' => 'Logo', 'sign_image' => 'Signature'];

        return match ($kind) {
            'student-certificate' => [
                'table' => 'certificates', 'permission' => 'student_certificate', 'generate' => 'generate_certificate',
                'fields' => ['certificate_name' => 'Certificate name', 'left_header' => 'Left header', 'center_header' => 'Center header', 'right_header' => 'Right header', 'certificate_text' => 'Certificate text', 'left_footer' => 'Left footer', 'center_footer' => 'Center footer', 'right_footer' => 'Right footer'],
                'numbers' => ['header_height' => 'Header height', 'content_height' => 'Body height', 'footer_height' => 'Footer height', 'content_width' => 'Body width', 'enable_image_height' => 'Photo height'],
                'flags' => ['enable_student_image' => 'Student photo'], 'images' => ['background_image' => 'Background image'],
            ],
            'student-id-card' => [
                'table' => 'id_card', 'permission' => 'student_id_card', 'generate' => 'generate_id_card',
                'fields' => $cardFields, 'numbers' => [], 'images' => $images,
                'flags' => ['enable_vertical_card' => 'Vertical card', 'enable_admission_no' => 'Admission number', 'enable_student_name' => 'Student name', 'enable_class' => 'Class and section', 'enable_fathers_name' => 'Father name', 'enable_mothers_name' => 'Mother name', 'enable_address' => 'Address', 'enable_phone' => 'Phone', 'enable_dob' => 'Date of birth', 'enable_blood_group' => 'Blood group', 'enable_student_barcode' => 'Barcode / QR code', 'enable_student_rollno' => 'Roll number', 'enable_student_house_name' => 'House'],
            ],
            'staff-id-card' => [
                'table' => 'staff_id_card', 'permission' => 'staff_id_card', 'generate' => 'generate_staff_id_card',
                'fields' => $cardFields, 'numbers' => [], 'images' => $images,
                'flags' => ['enable_vertical_card' => 'Vertical card', 'enable_staff_role' => 'Role', 'enable_staff_id' => 'Staff number', 'enable_staff_department' => 'Department', 'enable_designation' => 'Designation', 'enable_name' => 'Staff name', 'enable_fathers_name' => 'Father name', 'enable_mothers_name' => 'Mother name', 'enable_date_of_joining' => 'Date of joining', 'enable_permanent_address' => 'Permanent address', 'enable_staff_dob' => 'Date of birth', 'enable_staff_phone' => 'Phone', 'enable_staff_barcode' => 'Barcode / QR code'],
            ],
            default => abort(404),
        };
    }

    public function templateQuery(string $kind)
    {
        $query = DB::table($this->spec($kind)['table']);

        return $kind === 'student-certificate' ? $query->where('created_for', 2) : $query;
    }

    public function template(string $kind, mixed $reference): object
    {
        return $this->templateQuery($kind)->where('id', $this->id($kind, $reference))->firstOrFail();
    }

    public function name(object $row): string
    {
        return trim(implode(' ', array_filter([$row->firstname ?? $row->name ?? '', $row->middlename ?? '', $row->lastname ?? $row->surname ?? ''])));
    }

    public function roster(bool $transfer = false, bool $allSessions = false)
    {
        $pairs = $this->context->pairs()->select('cs.class_id', 'cs.section_id');

        return DB::table('student_session as e')
            ->join('students as s', 's.id', '=', 'e.student_id')
            ->join('classes as c', 'c.id', '=', 'e.class_id')
            ->join('sections as se', 'se.id', '=', 'e.section_id')
            ->leftJoin('categories as ct', 'ct.id', '=', 's.category_id')
            ->leftJoin('school_houses as h', 'h.id', '=', 's.school_house_id')
            ->when(! $allSessions, fn ($q) => $q->where('e.session_id', $this->context->required()))
            ->when(! $transfer, fn ($q) => $q->where('e.is_leave', 0)->where('s.is_active', 'yes'))
            ->whereExists(fn ($q) => $q->selectRaw('1')->fromSub($pairs, 'p')->whereColumn('p.class_id', 'e.class_id')->whereColumn('p.section_id', 'e.section_id'))
            ->select('s.*', 'e.id as enrollment', 'c.class', 'se.section', 'ct.category', 'h.house_name');
    }

    public function staffQuery()
    {
        return DB::table('staff as s')
            ->leftJoin('department as d', 'd.id', '=', 's.department')
            ->leftJoin('staff_designation as sd', 'sd.id', '=', 's.designation')
            ->where('s.is_active', 1)
            ->when(DB::table('sch_settings')->value('superadmin_restriction') === 'disabled' && ! $this->context->policy->has('*'),
                fn ($q) => $q->whereNotExists(fn ($sub) => $sub->selectRaw('1')->from('staff_roles as sr')->whereColumn('sr.staff_id', 's.id')->where('sr.role_id', 7)))
            ->select('s.*', 'd.department_name', 'sd.designation as designation_name')
            ->selectSub(DB::table('staff_roles as sr')->join('roles as r', 'r.id', '=', 'sr.role_id')->whereColumn('sr.staff_id', 's.id')->where('sr.is_active', 1)->orderBy('sr.id')->limit(1)->select('r.name'), 'role');
    }

    public function classOptions(): array
    {
        $pairs = $this->context->pairs()->join('classes as c', 'c.id', '=', 'cs.class_id')->join('sections as s', 's.id', '=', 'cs.section_id')
            ->orderBy('c.class')->orderBy('s.section')->get(['cs.id', 'cs.class_id', 'c.class', 's.section']);

        return [
            'classes' => $pairs->unique('class_id')->map(fn ($p) => ['ref' => $this->ref('class', $p->class_id), 'name' => $p->class])->values()->all(),
            'sections' => $pairs->map(fn ($p) => ['ref' => $this->ref('pair', $p->id), 'class_ref' => $this->ref('class', $p->class_id), 'name' => $p->section])->all(),
        ];
    }

    public function studentFilters(Request $request, $query, array $options)
    {
        $class = $this->id('class', $request->query('class'));
        abort_unless(collect($options['classes'])->contains('ref', $request->query('class')), 404);
        $query->where('e.class_id', $class);
        if ($request->filled('pair')) {
            $pair = $this->context->pair($this->id('pair', $request->query('pair')));
            abort_unless((int) $pair->class_id === $class, 404);
            $query->where('e.section_id', $pair->section_id);
        }
        if ($request->filled('q')) {
            $search = '%'.$request->query('q').'%';
            $query->where(fn ($q) => $q->where('s.firstname', 'like', $search)->orWhere('s.lastname', 'like', $search)->orWhere('s.admission_no', 'like', $search));
        }

        return $query;
    }

    public function studentRow(object $row): array
    {
        return ['ref' => $this->ref('enrollment', $row->enrollment), 'name' => $this->name($row), 'number' => $row->admission_no,
            'roll' => $row->roll_no, 'class' => $row->class, 'section' => $row->section, 'father' => $row->father_name,
            'dob' => $row->dob, 'gender' => $row->gender, 'phone' => $row->mobileno, 'category' => $row->category];
    }

    public function image(?string $value, string $legacyFolder): ?string
    {
        if (! $value) {
            return null;
        }
        $validName = '[A-Za-z0-9._-]+';
        if (preg_match('#^certificate-documents/'.$validName.'$#D', $value)) {
            $folder = realpath(Storage::disk('local')->path('certificate-documents'));
        } elseif (preg_match('#^student-information/photos/'.$validName.'$#D', $value)) {
            $folder = realpath(Storage::disk('local')->path('student-information/photos'));
        } elseif (preg_match('#^hr-private/staff/'.$validName.'$#D', $value)) {
            $folder = realpath(Storage::disk('local')->path('hr-private/staff'));
        } elseif (preg_match('#^(?:uploads/'.preg_quote($legacyFolder, '#').'/)?'.$validName.'$#D', $value)) {
            $folder = realpath(base_path('../smart_school_src/uploads/'.$legacyFolder));
        } else {
            return null;
        }
        $file = $folder ? realpath($folder.DIRECTORY_SEPARATOR.basename($value)) : false;
        if (! $file || dirname($file) !== $folder || ! is_file($file) || filesize($file) > 2097152) {
            return null;
        }
        $size = @getimagesize($file);
        if (! $size || $size[0] * $size[1] > 12000000 || ! in_array($size['mime'], ['image/jpeg', 'image/png', 'image/gif'], true)) {
            return null;
        }

        return 'data:'.$size['mime'].';base64,'.base64_encode(file_get_contents($file));
    }

    public function imageFor(string $kind, string $field, ?string $value): ?string
    {
        $folder = match ($kind) {
            'student-certificate' => 'certificate',
            'transfer' => 'transfer_certificate',
            'student-id-card', 'staff-id-card' => ($kind === 'student-id-card' ? 'student_id_card' : 'staff_id_card').'/'.match ($field) {
                'background' => 'background', 'logo' => 'logo', 'sign_image' => 'signature', default => abort(404),
            },
            default => abort(404),
        };

        return $this->image($value, $folder);
    }

    public function upload(Request $request, string $field): string
    {
        $file = $request->file($field);
        $size = @getimagesize($file->getRealPath());
        $this->check($size && $size[0] * $size[1] <= 12000000, 'Image dimensions are too large.');
        $path = $file->store('certificate-documents', 'local');
        $this->check(is_string($path), 'Unable to save image.');

        return $path;
    }

    public function discard(?string $path): void
    {
        if ($path && preg_match('#^certificate-documents/[A-Za-z0-9._-]+$#D', $path)) {
            Storage::disk('local')->delete($path);
        }
    }

    public function pdf(string $view, array $data, string $filename, string|array $paper = 'A4', string $orientation = 'portrait')
    {
        $pdf = new Dompdf(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false]);
        $pdf->setPaper($paper, $orientation);
        $pdf->loadHtml(view($view, $data)->render(), 'UTF-8');
        $pdf->render();

        return response($pdf->output(), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function richText(string $text): string
    {
        $clean = strip_tags($text, '<p><br><strong><b><i><em><u><ul><ol><li><h1><h2><h3><h4>');

        return nl2br(preg_replace('/<(\/?)([a-z][a-z0-9]*)\b[^>]*>/i', '<$1$2>', $clean));
    }

    public function tokens(object $student): array
    {
        $keys = ['dob', 'created_at', 'admission_no', 'roll_no', 'class', 'section', 'gender', 'admission_date', 'category', 'cast', 'father_name', 'mother_name', 'religion', 'email'];
        $values = ['name' => $this->name($student), 'present_address' => $student->current_address ?? '', 'guardian' => $student->guardian_name ?? '',
            'phone' => $student->mobileno ?? '', 'present_date' => (today()->format(DB::table('sch_settings')->value('date_format') ?: 'd-m-Y'))];
        foreach ($keys as $key) {
            $values[$key] = $student->$key ?? '';
        }

        return collect($values)->mapWithKeys(fn ($value, $key) => ['['.$key.']' => (string) $value])->all();
    }
}
