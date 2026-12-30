<?php

namespace App\Http\Controllers;

use App\Services\CertificateDocuments;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CertificateController extends Controller
{
    public function __construct(private CertificateDocuments $documents) {}

    private function templateData(string $kind, object $row): array
    {
        $spec = $this->documents->spec($kind);
        $data = array_intersect_key((array) $row, $spec['fields'] + $spec['numbers'] + $spec['flags']);
        foreach ($spec['flags'] as $field => $label) {
            $data[$field] = (int) ($data[$field] ?? 0);
        }
        foreach ($spec['numbers'] as $field => $label) {
            $data[$field] = (int) ($data[$field] ?? 0);
        }
        $data['ref'] = $this->documents->ref($kind, $row->id);
        $data['images'] = collect($spec['images'])->map(fn ($label, $field) => (bool) $row->$field)->all();

        return $data;
    }

    public function templates(Request $request, string $kind): JsonResponse
    {
        $spec = $this->documents->spec($kind);
        $this->documents->authorize($spec['permission'].'.view');
        $request->validate(['q' => 'nullable|string|max:120', 'page' => 'nullable|integer|min:1|max:10000']);
        $query = $this->documents->templateQuery($kind);
        $nameField = $kind === 'student-certificate' ? 'certificate_name' : 'title';
        if ($request->filled('q')) {
            $query->where($nameField, 'like', '%'.$request->query('q').'%');
        }
        $total = (clone $query)->count();
        $lastPage = max(1, (int) ceil($total / 25));
        $page = min($lastPage, (int) $request->query('page', 1));
        $rows = $query->orderByDesc('id')->forPage($page, 25)->get()->map(fn ($row) => $this->templateData($kind, $row))->all();

        return response()->json(['rows' => $rows, 'fields' => $spec['fields'], 'numbers' => $spec['numbers'], 'flags' => $spec['flags'],
            'images' => $spec['images'], 'total' => $total, 'page' => $page, 'last_page' => $lastPage,
            'actions' => array_values(array_filter(['add', 'edit', 'delete'], fn ($action) => $this->documents->can($spec['permission'].'.'.$action)))]);
    }

    public function save(Request $request, string $kind): JsonResponse
    {
        $spec = $this->documents->spec($kind);
        $this->documents->authorize($spec['permission'].'.view');
        $editing = $request->filled('ref');
        $this->documents->authorize($spec['permission'].'.'.($editing ? 'edit' : 'add'));
        $rules = ['confirmed' => 'accepted'];
        foreach ($spec['fields'] as $field => $label) {
            $limit = match ($field) {
                'certificate_text' => 16000, 'school_address' => $kind === 'student-id-card' ? 500 : 255, 'school_name','title' => $kind === 'staff-id-card' ? 255 : 100, default => 100
            };
            $required = in_array($field, ['certificate_name', 'certificate_text', 'school_name', 'school_address', 'title'], true);
            $rules[$field] = ($required ? 'required' : 'nullable').'|string|max:'.$limit;
        }
        if (isset($spec['fields']['header_color'])) {
            $rules['header_color'] = ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/D'];
        }
        foreach ($spec['numbers'] as $field => $label) {
            $rules[$field] = 'nullable|integer|min:0|max:1500';
        }
        foreach ($spec['flags'] as $field => $label) {
            $rules[$field] = 'nullable|boolean';
        }
        foreach ($spec['images'] as $field => $label) {
            $rules[$field] = 'nullable|image|mimes:jpg,jpeg,png,gif|max:2048';
            $rules['remove_'.$field] = 'nullable|boolean';
        }
        $validated = $request->validate($rules);
        $data = [];
        foreach ($spec['fields'] as $field => $label) {
            $data[$field] = $validated[$field] ?? '';
        }
        if (isset($spec['fields']['header_color']) && ! $data['header_color']) {
            $data['header_color'] = '#263B53';
        }
        foreach ($spec['numbers'] as $field => $label) {
            $data[$field] = (int) ($validated[$field] ?? 0);
        }
        foreach ($spec['flags'] as $field => $label) {
            $data[$field] = (int) ($validated[$field] ?? 0);
        }
        if (! $editing) {
            $data['status'] = 1;
            if ($kind === 'student-certificate') {
                $data['created_for'] = 2;
            }
        }
        $newFiles = [];
        $oldFiles = [];
        try {
            $result = DB::transaction(function () use ($request, $spec, $kind, $editing, $validated, $data, &$newFiles, &$oldFiles) {
                $this->documents->context->lock();
                $old = $editing ? $this->documents->template($kind, $request->query('ref')) : null;
                foreach ($spec['images'] as $field => $label) {
                    if ($request->hasFile($field)) {
                        $data[$field] = $this->documents->upload($request, $field);
                        $newFiles[] = $data[$field];
                        if ($old) {
                            $oldFiles[] = $old->$field;
                        }
                    } elseif (! empty($validated['remove_'.$field]) || ! $old) {
                        $data[$field] = '';
                        if ($old) {
                            $oldFiles[] = $old->$field;
                        }
                    }
                }
                $id = $old?->id;
                if ($id) {
                    DB::table($spec['table'])->where('id', $id)->update($data);
                } else {
                    $id = DB::table($spec['table'])->insertGetId($data);
                }
                $this->documents->context->audit($editing ? 'update' : 'create', 'Certificate / '.$kind, $id);

                return ['message' => 'Template saved', 'ref' => $this->documents->ref($kind, $id)];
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

        return response()->json($result);
    }

    public function destroy(Request $request, string $kind): JsonResponse
    {
        $spec = $this->documents->spec($kind);
        $this->documents->authorize($spec['permission'].'.view');
        $this->documents->authorize($spec['permission'].'.delete');
        $request->validate(['confirmed' => 'accepted']);
        $old = DB::transaction(function () use ($request, $spec, $kind) {
            $this->documents->context->lock();
            $row = $this->documents->template($kind, $request->query('ref'));
            DB::table($spec['table'])->where('id', $row->id)->delete();
            $this->documents->context->audit('delete', 'Certificate / '.$kind, $row->id);

            return $row;
        });
        foreach ($spec['images'] as $field => $label) {
            $this->documents->discard($old->$field);
        }

        return response()->json(['message' => 'Template removed']);
    }

    public function candidates(Request $request, string $kind): JsonResponse
    {
        $spec = $this->documents->spec($kind);
        $this->documents->authorize($spec['generate'].'.view');
        $request->validate(['class' => 'nullable|string', 'pair' => 'nullable|string', 'role' => 'nullable|string', 'q' => 'nullable|string|max:120', 'template' => 'nullable|string', 'page' => 'nullable|integer|min:1|max:10000']);
        $staff = $kind === 'staff-id-card';
        $nameField = $kind === 'student-certificate' ? 'certificate_name' : 'title';
        $options = $staff ? ['roles' => DB::table('roles')->orderBy('name')->get(['id', 'name'])->map(fn ($role) => ['ref' => $this->documents->ref('role', $role->id), 'name' => $role->name])->all()] : $this->documents->classOptions();
        $options['templates'] = $this->documents->templateQuery($kind)->where('status', 1)->orderBy($nameField)->get(['id', $nameField])->map(fn ($row) => ['ref' => $this->documents->ref($kind, $row->id), 'name' => $row->$nameField])->all();
        $base = ['options' => $options, 'rows' => [], 'total' => 0, 'page' => 1, 'last_page' => 1];
        if (! $request->filled('template') || (! $staff && ! $request->filled('class'))) {
            return response()->json($base);
        }
        $template = $this->documents->template($kind, $request->query('template'));
        abort_unless((int) $template->status === 1, 404);
        if ($staff) {
            $query = $this->documents->staffQuery();
            if ($request->filled('role')) {
                $role = $this->documents->id('role', $request->query('role'));
                abort_unless(DB::table('roles')->where('id', $role)->exists(), 404);
                $query->whereExists(fn ($sub) => $sub->selectRaw('1')->from('staff_roles as sr')->whereColumn('sr.staff_id', 's.id')->where('sr.role_id', $role)->where('sr.is_active', 1));
            }
            if ($request->filled('q')) {
                $search = '%'.$request->query('q').'%';
                $query->where(fn ($q) => $q->where('s.name', 'like', $search)->orWhere('s.surname', 'like', $search)->orWhere('s.employee_id', 'like', $search));
            }
        } else {
            $query = $this->documents->studentFilters($request, $this->documents->roster(), $options);
        }
        $total = (clone $query)->count();
        $lastPage = max(1, (int) ceil($total / 25));
        $page = min($lastPage, (int) $request->query('page', 1));
        $rows = $query->orderBy($staff ? 's.name' : 's.firstname')->orderBy('s.id')->forPage($page, 25)->get()
            ->map(fn ($row) => $staff ? ['ref' => $this->documents->ref('staff', $row->id), 'name' => $this->documents->name($row), 'number' => $row->employee_id, 'role' => $row->role, 'department' => $row->department_name, 'designation' => $row->designation_name, 'phone' => $row->contact_no, 'dob' => $row->dob] : $this->documents->studentRow($row))->all();

        return response()->json(['options' => $options, 'rows' => $rows, 'total' => $total, 'page' => $page, 'last_page' => $lastPage]);
    }

    private function sample(bool $staff): object
    {
        return (object) ($staff ? ['name' => 'Sample', 'surname' => 'Staff', 'employee_id' => 'STAFF001', 'role' => 'Teacher', 'department_name' => 'Academics', 'designation_name' => 'Teacher', 'contact_no' => '0000000000', 'dob' => '1990-01-01', 'date_of_joining' => '2020-01-01', 'permanent_address' => 'Sample address'] : ['firstname' => 'Sample', 'lastname' => 'Student', 'admission_no' => 'ADM001', 'roll_no' => '01', 'class' => 'Class 5', 'section' => 'A', 'father_name' => 'Sample parent', 'mother_name' => 'Sample parent', 'dob' => '2015-01-01', 'current_address' => 'Sample address', 'guardian_name' => 'Sample guardian', 'gender' => 'Female', 'mobileno' => '0000000000', 'blood_group' => 'O+', 'house_name' => 'Blue']);
    }

    public function preview(Request $request, string $kind)
    {
        $spec = $this->documents->spec($kind);
        $this->documents->authorize($spec['permission'].'.view');
        $template = $this->documents->template($kind, $request->query('ref'));

        return $this->render($kind, $template, [$this->sample($kind === 'staff-id-card')]);
    }

    public function generate(Request $request, string $kind)
    {
        $spec = $this->documents->spec($kind);
        $this->documents->authorize($spec['generate'].'.view');
        $data = $request->validate(['template' => 'required|string', 'refs' => 'required|array|min:1|max:50', 'refs.*' => 'required|string|distinct']);
        $template = $this->documents->template($kind, $data['template']);
        abort_unless((int) $template->status === 1, 404);
        $staff = $kind === 'staff-id-card';
        $rows = [];
        foreach ($data['refs'] as $ref) {
            $id = $this->documents->id($staff ? 'staff' : 'enrollment', $ref);
            $rows[] = $staff ? $this->documents->staffQuery()->where('s.id', $id)->firstOrFail() : $this->documents->roster()->where('e.id', $id)->firstOrFail();
        }

        return $this->render($kind, $template, $rows);
    }

    private function render(string $kind, object $template, array $people)
    {
        $spec = $this->documents->spec($kind);
        $images = [];
        foreach ($spec['images'] as $field => $label) {
            $images[$field] = $this->documents->imageFor($kind, $field, $template->$field);
        }
        $staff = $kind === 'staff-id-card';
        $rows = [];
        foreach ($people as $person) {
            $row = ['name' => $this->documents->name($person), 'photo' => $this->documents->image($person->image ?? null, $staff ? 'staff_images' : 'student_images')];
            if ($kind === 'student-certificate') {
                $row['body'] = strtr($this->documents->richText($template->certificate_text), array_map('e', $this->documents->tokens($person)));
            } else {
                $fields = $staff ? ['enable_staff_role' => 'role', 'enable_staff_id' => 'employee_id', 'enable_staff_department' => 'department_name', 'enable_designation' => 'designation_name', 'enable_name' => 'name', 'enable_fathers_name' => 'father_name', 'enable_mothers_name' => 'mother_name', 'enable_date_of_joining' => 'date_of_joining', 'enable_permanent_address' => 'permanent_address', 'enable_staff_dob' => 'dob', 'enable_staff_phone' => 'contact_no'] : ['enable_admission_no' => 'admission_no', 'enable_student_name' => 'name', 'enable_class' => 'class', 'enable_fathers_name' => 'father_name', 'enable_mothers_name' => 'mother_name', 'enable_address' => 'current_address', 'enable_phone' => 'mobileno', 'enable_dob' => 'dob', 'enable_blood_group' => 'blood_group', 'enable_student_rollno' => 'roll_no', 'enable_student_house_name' => 'house_name'];
                $row['details'] = [];
                foreach ($fields as $flag => $field) {
                    if (empty($template->$flag)) {
                        continue;
                    }
                    $row['details'][] = [$spec['flags'][$flag], match ($field) {
                        'name' => $row['name'], 'class' => trim(($person->class ?? '').' '.($person->section ?? '')), default => $person->$field ?? ''
                    }];
                }
                $row['code'] = ! empty($template->{$staff ? 'enable_staff_barcode' : 'enable_student_barcode'}) ? $this->codeImage((string) ($staff ? $person->employee_id : $person->admission_no)) : null;
            }
            $rows[] = $row;
        }

        return $this->documents->pdf('exports.certificate-document', compact('kind', 'template', 'images', 'rows'), $kind.'.pdf', 'A4', $kind === 'student-certificate' ? 'landscape' : 'portrait');
    }

    private function codeImage(string $value): ?string
    {
        if ($value === '') {
            return null;
        }
        $legacy = base_path('../smart_school_src/application/third_party/omnipay/vendor/chillerlan');
        // Register the two original vendor namespaces only; do not load legacy application code.
        $loader = static function (string $class) use ($legacy): void {
            foreach (['chillerlan\\QRCode\\' => 'php-qrcode/src/', 'chillerlan\\Settings\\' => 'php-settings-container/src/'] as $prefix => $directory) {
                if (! str_starts_with($class, $prefix)) {
                    continue;
                }
                $file = $legacy.'/'.$directory.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
                if (is_file($file)) {
                    require_once $file;
                }
            }
        };
        if (DB::table('sch_settings')->value('scan_code_type') === 'qrcode') {
            spl_autoload_register($loader);
            try {
                $options = new QROptions(['outputType' => QRCode::OUTPUT_IMAGE_PNG, 'imageBase64' => true, 'scale' => 3]);

                return (new QRCode($options))->render($value);
            } finally {
                spl_autoload_unregister($loader);
            }
        }
        // Code 128 B, with a valid modulo-103 checksum and quiet zones.
        if (! preg_match('/^[\x20-\x7e]{1,80}$/D', $value)) {
            return null;
        }
        $patterns = explode(' ', '212222 222122 222221 121223 121322 131222 122213 122312 132212 221213 221312 231212 112232 122132 122231 113222 123122 123221 223211 221132 221231 213212 223112 312131 311222 321122 321221 312212 322112 322211 212123 212321 232121 111323 131123 131321 112313 132113 132311 211313 231113 231311 112133 112331 132131 113123 113321 133121 313121 211331 231131 213113 213311 213131 311123 311321 331121 312113 312311 332111 314111 221411 431111 111224 111422 121124 121421 141122 141221 112214 112412 122114 122411 142112 142211 241211 221114 413111 241112 134111 111242 121142 121241 114212 124112 124211 411212 421112 421211 212141 214121 412121 111143 111341 131141 114113 114311 411113 411311 113141 114131 311141 411131 211412 211214 211232 2331112');
        $symbols = [104];
        $checksum = 104;
        foreach (str_split($value) as $index => $character) {
            $code = ord($character) - 32;
            $symbols[] = $code;
            $checksum += ($index + 1) * $code;
        }
        $symbols[] = $checksum % 103;
        $symbols[] = 106;
        $sequence = implode('', array_map(fn ($symbol) => $patterns[$symbol], $symbols));
        $width = array_sum(array_map('intval', str_split($sequence))) + 20;
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="'.($width * 2).'" height="40" viewBox="0 0 '.$width.' 20"><rect width="'.$width.'" height="20" fill="white"/>';
        $x = 10;
        foreach (str_split($sequence) as $index => $run) {
            if ($index % 2 === 0) {
                $svg .= '<rect x="'.$x.'" width="'.$run.'" height="20"/>';
            } $x += (int) $run;
        }

        return 'data:image/svg+xml;base64,'.base64_encode($svg.'</svg>');
    }
}
