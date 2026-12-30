<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicContext;
use App\Services\Academics\AcademicReference;
use Dompdf\Dompdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class StudentCvController extends Controller
{
    private const GROUPS = [
        'work' => ['student_work_experience', 'Work experience', ['institute' => 'Institute', 'designation' => 'Designation', 'year' => 'Year', 'location' => 'Location', 'detail' => 'Details'], 'work_experience'],
        'education' => ['student_educational_details', 'Education qualification', ['course' => 'Course', 'university' => 'University', 'education_year' => 'Year', 'education_detail' => 'Details'], 'education_qalification'],
        'skills' => ['student_skills_detail', 'Technical skills', ['skill_category' => 'Skill category', 'skill_detail' => 'Details'], 'technical_skills'],
        'references' => ['student_refrence', 'References', ['name' => 'Name', 'relation' => 'Relation', 'age' => 'Age', 'profession' => 'Profession', 'contact' => 'Contact'], 'reference'],
    ];

    private const FIELDS = [
        'middlename' => ['Middle name', 'middlename'], 'lastname' => ['Last name', 'lastname'], 'gender' => ['Gender', 'gender'], 'dob' => ['Date of birth', 'dob'], 'category' => ['Category', 'category'],
        'religion' => ['Religion', 'religion'], 'cast' => ['Caste', 'cast'], 'mobile_no' => ['Mobile number', 'mobileno'], 'student_email' => ['Email', 'email'], 'student_photo' => ['Student photo', 'image'],
        'is_blood_group' => ['Blood group', 'blood_group'], 'height' => ['Height', 'height'], 'weight' => ['Weight', 'weight'], 'rte' => ['RTE', 'rte'], 'previous_school_details' => ['Previous school', 'previous_school'],
        'current_address' => ['Current address', 'current_address'], 'permanent_address' => ['Permanent address', 'permanent_address'],
        'father_name' => ['Father name', 'father_name'], 'father_phone' => ['Father phone', 'father_phone'], 'father_occupation' => ['Father occupation', 'father_occupation'],
        'mother_name' => ['Mother name', 'mother_name'], 'mother_phone' => ['Mother phone', 'mother_phone'], 'mother_occupation' => ['Mother occupation', 'mother_occupation'],
        'guardian_name' => ['Guardian name', 'guardian_name'], 'guardian_relation' => ['Guardian relation', 'guardian_relation'], 'guardian_email' => ['Guardian email', 'guardian_email'],
        'guardian_phone' => ['Guardian phone', 'guardian_phone'], 'guardian_occupation' => ['Guardian occupation', 'guardian_occupation'], 'guardian_address' => ['Guardian address', 'guardian_address'],
        'national_identification_no' => ['National identification number', 'adhar_no'], 'local_identification_no' => ['Local identification number', 'samagra_id'],
        'personal_details' => ['Personal details', ''], 'parent_guardian_detail' => ['Parent / guardian details', ''],
    ];

    public function __construct(private AcademicContext $ctx, private AcademicReference $refs) {}

    private function can(string $permission): bool
    {
        return $this->ctx->policy->user()['portal'] === 'staff' && $this->ctx->policy->has($permission);
    }

    private function grant(string $permission): void
    {
        abort_unless($this->can($permission), 403);
    }

    private function ref(string $kind, int $id): string
    {
        return $this->refs->make('cv-'.$kind, $id);
    }

    private function id(string $kind, mixed $ref): int
    {
        return $this->refs->resolve('cv-'.$kind, $ref);
    }

    private function school(): ?object
    {
        return DB::table('sch_settings')->orderBy('id')->first();
    }

    private function roster()
    {
        $pairs = $this->ctx->pairs()->select('cs.class_id', 'cs.section_id');

        return DB::table('student_session as e')->join('students as s', 's.id', '=', 'e.student_id')->join('classes as c', 'c.id', '=', 'e.class_id')->join('sections as se', 'se.id', '=', 'e.section_id')
            ->where('e.session_id', $this->ctx->required())->where('e.is_leave', 0)->where('s.is_active', 'yes')
            ->whereExists(fn ($q) => $q->selectRaw('1')->fromSub($pairs, 'p')->whereColumn('p.class_id', 'e.class_id')->whereColumn('p.section_id', 'e.section_id'));
    }

    private function student(Request $r): object
    {
        return $this->roster()->where('e.id', $this->id('enrollment', $r->query('ref')))->select('s.*', 'e.id as enrollment', 'c.class', 'se.section')->firstOrFail();
    }

    private function customFields()
    {
        return DB::table('custom_fields')->where('belong_to', 'students')->where('is_active', 1)->orderBy('weight')->get(['id', 'name', 'type']);
    }

    public function index(Request $r): JsonResponse
    {
        $mode = $r->query('mode', 'build');
        abort_unless(in_array($mode, ['build', 'download'], true), 404);
        $this->grant($mode.'_cv.view');
        $v = $r->validate(['class' => 'nullable|string', 'pair' => 'nullable|string', 'q' => 'nullable|string|max:150', 'page' => 'nullable|integer|min:1|max:10000']);
        $pairs = $this->ctx->pairs()->join('classes as c', 'c.id', '=', 'cs.class_id')->join('sections as s', 's.id', '=', 'cs.section_id')->orderBy('c.class')->orderBy('s.section')->get(['cs.id', 'cs.class_id', 'c.class', 's.section']);
        $options = ['classes' => $pairs->unique('class_id')->map(fn ($p) => ['ref' => $this->ref('class', $p->class_id), 'name' => $p->class])->values()->all(), 'sections' => $pairs->map(fn ($p) => ['ref' => $this->ref('pair', $p->id), 'class_ref' => $this->ref('class', $p->class_id), 'name' => $p->section])->all()];
        $base = ['options' => $options, 'can_build' => $this->can('build_cv.view'), 'can_download' => $this->can('download_cv.view'), 'can_settings' => $this->can('download_cv_setting.view'), 'session' => DB::table('academic_sessions')->where('id', $this->ctx->required())->value('session')];
        if (empty($v['class'])) {
            return response()->json($base + [
                'rows' => [],
                'total' => 0,
                'page' => 1,
                'last_page' => 1,
            ]);
        }
        $class = $this->id('class', $v['class']);
        abort_unless($pairs->contains('class_id', $class), 404);
        $q = $this->roster()->where('e.class_id', $class);
        if (! empty($v['pair'])) {
            $pair = $this->ctx->pair($this->id('pair', $v['pair']));
            abort_unless((int) $pair->class_id === $class, 404);
            $q->where('e.section_id', $pair->section_id);
        }
        if (! empty($v['q'])) {
            $q->where(fn ($w) => $w->where('s.firstname', 'like', '%'.$v['q'].'%')->orWhere('s.lastname', 'like', '%'.$v['q'].'%')->orWhere('s.admission_no', 'like', '%'.$v['q'].'%')->orWhere('s.roll_no', 'like', '%'.$v['q'].'%'));
        }
        $total = (clone $q)->count();
        $last = max(1, (int) ceil($total / 25));
        $page = min($last, $v['page'] ?? 1);
        $rows = $q->orderBy('s.firstname')->orderBy('e.id')->forPage($page, 25)->get(['e.id', 's.firstname', 's.middlename', 's.lastname', 's.admission_no', 's.roll_no', 's.father_name', 's.dob', 's.gender', 's.mobileno', 'c.class', 'se.section'])->map(fn ($s) => ['ref' => $this->ref('enrollment', $s->id), 'name' => $this->fullName($s), 'admission' => $s->admission_no, 'roll' => $s->roll_no, 'father' => $s->father_name, 'dob' => $s->dob, 'gender' => $s->gender, 'phone' => $s->mobileno, 'class' => $s->class, 'section' => $s->section])->all();

        return response()->json($base + [
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'last_page' => $last,
        ]);
    }

    private function fullName(object $s): string
    {
        return trim(implode(' ', array_filter([$s->firstname, $s->middlename, $s->lastname])));
    }

    private function fields(object $s): array
    {
        $s->category = DB::table('categories')->where('id', $s->category_id)->value('category');
        $out = [];
        foreach (self::FIELDS as $key => [$label,$column]) {
            if ($column !== '' && $key !== 'student_photo' && ! in_array($key, ['middlename', 'lastname'])) {
                $out[$key] = ['label' => $label, 'value' => $s->$column === '0000-00-00' ? null : $s->$column];
            }
        }
        foreach (DB::table('custom_field_values as v')->join('custom_fields as f', 'f.id', '=', 'v.custom_field_id')->where('f.belong_to', 'students')->where('f.is_active', 1)->where('v.belong_table_id', $s->id)->orderBy('f.weight')->get(['f.name', 'f.type', 'v.field_value']) as $f) {
            if ($f->type !== 'file') {
                $out['custom:'.$f->name] = ['label' => $f->name, 'value' => $f->field_value];
            }
        }

        return $out;
    }

    private function groupRows(object $s, string $group): array
    {
        [$table,,$fields] = self::GROUPS[$group];

        return DB::table($table)->where('student_id', $s->id)->orderBy('id')->get(['id', ...array_keys($fields)])->map(fn ($r) => ['ref' => $this->ref($group, $r->id)] + array_intersect_key((array) $r, $fields))->all();
    }

    public function detail(Request $r): JsonResponse
    {
        $this->grant('build_cv.view');
        $s = $this->student($r);
        $groups = [];
        foreach (self::GROUPS as $key => [,$name,$fields]) {
            $groups[$key] = ['name' => $name, 'fields' => $fields, 'rows' => $this->groupRows($s, $key)];
        }

        return response()->json([
            'student' => [
                'name' => $this->fullName($s),
                'admission' => $s->admission_no,
                'roll' => $s->roll_no,
                'class' => $s->class,
                'section' => $s->section,
                'details' => array_values($this->fields($s)),
                'photo' => (bool) $this->photo($s),
            ],
            'groups' => $groups,
            'other' => [
                'designation' => $s->designation,
                'about' => $s->about,
            ],
            'actions' => array_values(array_filter(['add', 'edit', 'delete'], fn ($a) => $this->can('build_cv.'.($a === 'edit' ? 'add' : $a)))),
            'download' => $this->can('download_cv.view'),
        ]);
    }

    public function change(Request $r, string $group): JsonResponse
    {
        $this->grant('build_cv.view');
        abort_unless(isset(self::GROUPS[$group]), 404);
        $this->grant('build_cv.'.($r->isMethod('DELETE') ? 'delete' : 'add'));
        $r->validate(['confirmed' => 'accepted']);
        $result = DB::transaction(function () use ($r, $group) {
            $this->ctx->lock();
            $s = $this->student($r);
            [$table,,$fields] = self::GROUPS[$group];
            $row = $r->query('row') ? $this->id($group, $r->query('row')) : null;
            if ($row) {
                DB::table($table)->where('student_id', $s->id)->where('id', $row)->firstOrFail();
            }
            if ($r->isMethod('DELETE')) {
                abort_unless($row, 404);
                DB::table($table)->where('id', $row)->delete();
                $this->ctx->audit('delete', 'Student CV '.$group, $row);

                return ['message' => 'CV entry removed'];
            }
            $rules = [];
            foreach ($fields as $field => $label) {
                $rules[$field] = 'required|string|max:'.($group === 'work' && $field !== 'year' ? 16000 : 255);
            }
            $data = $r->validate($rules, [], $fields);
            if ($row) {
                DB::table($table)->where('id', $row)->update($data);
            } else {
                $row = DB::table($table)->insertGetId($data + ['student_id' => $s->id]);
            }
            $this->ctx->audit($r->query('row') ? 'update' : 'create', 'Student CV '.$group, $row);

            return ['message' => 'CV entry saved', 'ref' => $this->ref($group, $row)];
        });

        return response()->json($result);
    }

    public function other(Request $r): JsonResponse
    {
        $this->grant('build_cv.view');
        $this->grant('build_cv.add');
        $v = $r->validate(['confirmed' => 'accepted', 'designation' => 'nullable|string|max:255', 'about' => 'required|string|max:16000']);
        $result = DB::transaction(function () use ($r, $v) {
            $this->ctx->lock();
            $s = $this->student($r);
            DB::table('students')->where('id', $s->id)->update(['designation' => $v['designation'] ?? '', 'about' => $v['about']]);
            $this->ctx->audit('update', 'Student CV other', $s->id);

            return ['message' => 'Other details saved'];
        });

        return response()->json($result);
    }

    private function settingsData(): array
    {
        $fields = DB::table('resume_settings_fields')->pluck('status', 'name');
        $extra = DB::table('resume_additional_fields_settings')->pluck('status', 'name');
        $out = [];
        foreach (self::FIELDS as $key => [$label]) {
            $out[] = ['key' => $key, 'label' => $label, 'enabled' => (bool) $fields->get($key, in_array($key, ['middlename', 'lastname', 'personal_details']))];
        }
        foreach ($this->customFields() as $f) {
            if ($f->type !== 'file') {
                $out[] = ['key' => 'custom:'.$f->name, 'label' => $f->name, 'enabled' => (bool) $fields->get($f->name, 0)];
            }
        }
        $groups = [];
        foreach (self::GROUPS as [,$label,,$key]) {
            $groups[] = ['key' => $key, 'label' => $label, 'enabled' => (bool) $extra->get($key, 1)];
        }
        $groups[] = ['key' => 'other_details', 'label' => 'Other details', 'enabled' => (bool) $extra->get('other_details', 1)];

        return ['fields' => $out, 'groups' => $groups, 'portal_download' => (bool) $this->school()?->student_resume_download];
    }

    public function settings(): JsonResponse
    {
        $this->grant('download_cv_setting.view');

        return response()->json($this->settingsData());
    }

    public function saveSettings(Request $r): JsonResponse
    {
        $this->grant('download_cv_setting.view');
        $d = $this->settingsData();
        $v = $r->validate(['confirmed' => 'accepted', 'kind' => 'required|in:fields,groups,portal', 'key' => 'nullable|string|max:250', 'enabled' => 'required|boolean']);
        $result = DB::transaction(function () use ($v, $d) {
            $this->ctx->lock();
            if ($v['kind'] === 'portal') {
                $school = $this->school();
                abort_unless($school, 422);
                DB::table('sch_settings')->where('id', $school->id)->update(['student_resume_download' => (int) $v['enabled']]);
            } else {
                $key = $v['key'] ?? '';
                abort_unless(in_array($key, array_column($d[$v['kind']], 'key'), true), 422);
                $table = $v['kind'] === 'fields' ? 'resume_settings_fields' : 'resume_additional_fields_settings';
                DB::table($table)->updateOrInsert(['name' => str_starts_with($key, 'custom:') ? substr($key, 7) : $key], ['status' => (int) $v['enabled']]);
            }
            $this->ctx->audit('update', 'Student CV settings', 1);

            return ['message' => 'CV settings saved'];
        });

        return response()->json($result);
    }

    private function photo(object $s): ?string
    {
        $path = (string) $s->image;
        if (! $path) {
            return null;
        }$file = null;
        if (preg_match('#^student-information/photos/[A-Za-z0-9._-]+$#D', $path) && Storage::disk('local')->exists($path)) {
            $file = Storage::disk('local')->path($path);
        } else {
            $dir = realpath(base_path('../smart_school_src/uploads/student_images'));
            $name = basename($path);
            $candidate = $dir ? realpath($dir.DIRECTORY_SEPARATOR.$name) : false;
            if ($candidate && dirname($candidate) === $dir) {
                $file = $candidate;
            }
        }
        if (! $file || ! is_file($file) || filesize($file) > 2097152) {
            return null;
        }$type = mime_content_type($file);
        if (! in_array($type, ['image/jpeg', 'image/png', 'image/gif'], true)) {
            return null;
        }

        return 'data:'.$type.';base64,'.base64_encode(file_get_contents($file));
    }

    public function photoFile(Request $r)
    {
        $this->grant('build_cv.view');
        $photo = $this->photo($this->student($r));
        abort_unless($photo, 404);
        [$head,$body] = explode(',', $photo, 2);

        return response(base64_decode($body), 200, ['Content-Type' => substr($head, 5, -7), 'Cache-Control' => 'private, no-store']);
    }

    private function pdf(object $s)
    {
        $d = $this->settingsData();
        $enabled = array_column($d['fields'], 'enabled', 'key');
        $extra = array_column($d['groups'], 'enabled', 'key');
        $name = trim(implode(' ', array_filter([$s->firstname, ($enabled['middlename'] ?? false) ? $s->middlename : null, ($enabled['lastname'] ?? false) ? $s->lastname : null])));
        $details = [];
        foreach ($this->fields($s) as $key => $field) {
            $parent = preg_match('/^(father|mother|guardian)_/', $key);
            if (($enabled[$key] ?? false) && (($parent && ($enabled['parent_guardian_detail'] ?? false)) || (! $parent && ($enabled['personal_details'] ?? false)) || in_array($key, ['mobile_no', 'student_email', 'guardian_address'])) && trim((string) $field['value']) !== '') {
                $details[] = $field;
            }
        }
        $groups = [];
        foreach (self::GROUPS as $key => [,$label,$fields,$flag]) {
            if ($extra[$flag] ?? false) {
                $groups[] = ['name' => $label, 'fields' => $fields, 'rows' => $this->groupRows($s, $key)];
            }
        }
        $other = ($extra['other_details'] ?? false) ? ['designation' => $s->designation, 'about' => $s->about] : [];
        $photo = ($enabled['student_photo'] ?? false) ? $this->photo($s) : null;
        $school = $this->school()?->name ?? 'Smart School';
        $pdf = new Dompdf(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false]);
        $pdf->setPaper('A4');
        $pdf->loadHtml(view('exports.student-cv', compact('name', 'details', 'groups', 'other', 'photo', 'school'))->render(), 'UTF-8');
        $pdf->render();

        return response($pdf->output(), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="student-cv.pdf"', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function download(Request $r)
    {
        $this->grant('download_cv.view');

        return $this->pdf($this->student($r));
    }

    public function portalStatus(): JsonResponse
    {
        return response()->json([
            'enabled' => $this->portalDownloadEnabled(),
        ]);
    }

    private function portalDownloadEnabled(): bool
    {
        return $this->ctx->policy->user()['portal'] === 'student' && (bool) $this->school()?->student_resume_download;
    }

    public function portalDownload()
    {
        abort_unless($this->portalDownloadEnabled(), 403);
        $id = $this->ctx->policy->user()['selected_student_id'];
        $s = $this->roster()->where('s.id', $id)->select('s.*', 'e.id as enrollment', 'c.class', 'se.section')->firstOrFail();

        return $this->pdf($s);
    }
}
