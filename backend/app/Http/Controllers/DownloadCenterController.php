<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicReference;
use App\Services\ReportExport;
use App\Services\StudentRegister;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class DownloadCenterController extends Controller
{
    private const GRANTS = ['uploads' => 'upload_content', 'shares' => 'content_share_list', 'types' => 'content_type', 'videos' => 'video_tutorial'];

    private const TABLES = ['uploads' => 'upload_contents', 'shares' => 'share_contents', 'types' => 'content_types', 'videos' => 'video_tutorial'];

    public function __construct(private StudentRegister $register, private AcademicReference $refs) {}

    private function ref($kind, $id)
    {
        return $this->refs->make('download-'.$kind, $id);
    }

    private function id($kind, $ref)
    {
        return $this->refs->resolve('download-'.$kind, $ref);
    }

    private function user()
    {
        return $this->register->context->policy->user();
    }

    private function staff()
    {
        return $this->user()['portal'] === 'staff';
    }

    private function grant($mode, $op = 'view')
    {
        abort_unless(isset(self::GRANTS[$mode]), 404);
        $this->register->authorize(self::GRANTS[$mode].'.view');
        if ($op !== 'view') {
            $this->register->authorize($mode === 'shares' && $op === 'add' ? 'upload_content.add' : ($mode === 'uploads' && $op === 'edit' ? 'upload_content.add' : self::GRANTS[$mode].'.'.$op));
        }
    }

    private function check($ok, $error)
    {
        if (! $ok) {
            throw ValidationException::withMessages(['record' => $error]);
        }
    }

    private function pairs()
    {
        return $this->register->pairs()->get(['cs.id', 'c.class', 'sec.section']);
    }

    private function roleIds()
    {
        return DB::table('staff_roles')->where('staff_id', request()->user()->staff_id)->where('is_active', 1)->pluck('role_id')->map(fn ($v) => (string) $v);
    }

    private function visibleShares()
    {
        $q = DB::table('share_contents as sc');
        $u = $this->user();
        $staff = $this->staff();
        if ($staff && $this->register->context->policy->has('*') && ! $this->register->context->restricted()) {
            return $q;
        }
        $pairs = $staff ? [] : $this->pairs()->pluck('id');

        return $q->where(function ($w) use ($staff, $u, $pairs) {
            if ($staff) {
                $w->orWhere('sc.created_by', request()->user()->staff_id);
            }
            $w->orWhere(function ($v) use ($staff, $u, $pairs) {
                $v->where('sc.share_date', '<=', today()->toDateString())->where(fn ($x) => $x->whereNull('sc.valid_upto')->orWhere('sc.valid_upto', '>=', today()->toDateString()))->whereExists(function ($f) use ($staff, $u, $pairs) {
                    $f->selectRaw('1')->from('share_content_for as f')->whereColumn('f.share_content_id', 'sc.id')->where(function ($a) use ($staff, $u, $pairs) {
                        if ($staff) {
                            $a->where('f.staff_id', request()->user()->staff_id)->orWhereIn('f.group_id', $this->roleIds());
                        } else {
                            $a->where('f.group_id', $u['portal'])->orWhereIn('f.class_section_id', $pairs);
                            if ($u['portal'] === 'student') {
                                $a->orWhere('f.student_id', $u['selected_student_id']);
                            } else {
                                $a->orWhere('f.user_parent_id', request()->user()->portal_user_id);
                            }
                        }
                    });
                });
            });
        });
    }

    private function videos()
    {
        return DB::table('video_tutorial as v')->whereExists(fn ($q) => $q->selectRaw('1')->from('video_tutorial_class_sections as vs')->whereColumn('vs.video_tutorial_id', 'v.id')->whereIn('vs.class_section_id', $this->pairs()->pluck('id')));
    }

    private function rows($mode)
    {
        return match ($mode) {
            'uploads' => DB::table('upload_contents')->where('upload_by', request()->user()->staff_id),'shares' => $this->visibleShares(),'types' => DB::table('content_types'),'videos' => $this->videos()
        };
    }

    private function youtube($url)
    {
        $p = parse_url($url);
        $host = strtolower($p['host'] ?? '');
        $id = null;
        if (($p['scheme'] ?? '') === 'https' && ! isset($p['user']) && ! isset($p['pass']) && ! isset($p['port'])) {
            if ($host === 'youtu.be') {
                $id = trim($p['path'] ?? '', '/');
            } elseif (in_array($host, ['www.youtube.com', 'youtube.com', 'm.youtube.com'], true)) {
                parse_str($p['query'] ?? '', $query);
                $path = trim($p['path'] ?? '', '/');
                $id = $query['v'] ?? (preg_match('~^(?:shorts|embed|live)/([A-Za-z0-9_-]{11})$~D', $path, $m) ? $m[1] : null);
            }
        }$this->check(is_string($id) && preg_match('/^[A-Za-z0-9_-]{11}$/D', $id), 'Enter a valid HTTPS YouTube video URL.');

        return 'https://www.youtube.com/watch?v='.$id;
    }

    private function safeUrl($url)
    {
        try {
            return $url ? $this->youtube($url) : null;
        } catch (ValidationException) {
            return null;
        }
    }

    private function localFile($x): ?array
    {
        $name = (string) $x->img_name;
        if ($name === '' || basename(str_replace('\\', '/', $name)) !== $name || str_contains($name, "\0") || ! preg_match('/^[A-Za-z0-9][A-Za-z0-9_. -]{0,249}$/D', $name)) {
            return null;
        }
        if ($x->dir_path === 'download-center' && preg_match('/^[A-Za-z0-9_-]+\.[A-Za-z0-9]+$/D', $name)) {
            $path = 'download-center/'.$name;

            return Storage::disk('local')->exists($path) ? ['disk' => $path] : null;
        }
        $legacy = trim(str_replace('\\', '/', (string) $x->dir_path), './');
        if ($legacy !== 'uploads/school_content/material/media') {
            return null;
        }
        $root = realpath(base_path('../smart_school_src/uploads/school_content/material/media'));
        $path = $root ? realpath($root.DIRECTORY_SEPARATOR.$name) : false;
        if (! $path || ! is_file($path) || ! str_starts_with(strtolower($path), strtolower($root.DIRECTORY_SEPARATOR))) {
            return null;
        }

        return ['legacy' => $path];
    }

    private function fileRow($x)
    {
        return ['ref' => $this->ref('uploads', $x->id), 'name' => $x->real_name, 'type_ref' => $this->ref('types', $x->content_type_id), 'type' => DB::table('content_types')->where('id', $x->content_type_id)->value('name'), 'size' => $x->file_size, 'url' => $this->safeUrl($x->vid_url), 'downloadable' => (bool) $this->localFile($x), 'date' => substr((string) $x->created_at, 0, 10), 'mime' => $x->mime_type];
    }

    private function shareFiles($id)
    {
        return DB::table('upload_contents as u')->join('share_upload_contents as su', 'su.upload_content_id', '=', 'u.id')->where('su.share_content_id', $id)->get('u.*')->map(fn ($f) => $this->fileRow($f))->all();
    }

    private function creator($id): string
    {
        $s = DB::table('staff')->where('id', $id)->first(['name', 'surname', 'employee_id']);
        if (! $s) {
            return 'Unknown';
        }
        if (! $this->register->context->policy->has('*') && DB::table('sch_settings')->value('superadmin_restriction') === 'disabled' && DB::table('staff_roles')->where('staff_id', $id)->where('role_id', 7)->exists()) {
            return 'School administration';
        }

        return trim($s->name.' '.$s->surname).' · '.$s->employee_id;
    }

    private function targetLabels($id): array
    {
        return DB::table('share_content_for')->where('share_content_id', $id)->where(fn ($q) => $q->whereNull('group_id')->orWhere('group_id', 'not like', 'pub_%'))->get()->map(function ($f) {
            if ($f->group_id) {
                return match ($f->group_id) {
                    'student' => 'All students','parent' => 'All parents',default => DB::table('roles')->where('id', $f->group_id)->value('name') ?? 'Role'
                };
            }
            if ($f->class_section_id) {
                $p = DB::table('class_sections as cs')->join('classes as c', 'c.id', '=', 'cs.class_id')->join('sections as s', 's.id', '=', 'cs.section_id')->where('cs.id', $f->class_section_id)->first(['c.class', 's.section']);

                return $p ? $p->class.' / '.$p->section : 'Class / section';
            }
            if ($f->student_id) {
                $s = DB::table('students')->where('id', $f->student_id)->first(['firstname', 'lastname', 'admission_no']);

                return $s ? 'Student · '.trim($s->firstname.' '.$s->lastname).' · '.$s->admission_no : 'Student';
            }
            if ($f->user_parent_id) {
                return 'Parent · '.(DB::table('students')->where('parent_id', $f->user_parent_id)->value('guardian_name') ?? 'Guardian');
            }
            if ($f->staff_id) {
                return 'Staff · '.$this->creator($f->staff_id);
            }

            return 'Recipient';
        })->all();
    }

    private function sendFile($x)
    {
        $file = $this->localFile($x);
        abort_unless($file, 404);
        $name = preg_replace('/[\x00-\x1F\x7F"\\\\\/]+/', '_', basename((string) $x->real_name)) ?: 'download';
        $headers = ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store', 'Content-Type' => 'application/octet-stream'];

        return isset($file['disk']) ? Storage::disk('local')->download($file['disk'], $name, $headers) : response()->download($file['legacy'], $name, $headers);
    }

    private function publicToken($id): ?string
    {
        $nonce = DB::table('share_content_for')->where('share_content_id', $id)->where('group_id', 'like', 'pub_%')->value('group_id');

        return is_string($nonce) && preg_match('/^pub_[A-Za-z0-9_-]{16}$/D', $nonce) ? substr($nonce, 4).'.'.$this->ref('public-share-'.$nonce, $id) : null;
    }

    private function publicShare($ref)
    {
        abort_unless(is_string($ref) && preg_match('/^([A-Za-z0-9_-]{16})\.([A-Za-z0-9_-]{1,200})$/D', $ref, $m), 404);
        $nonce = 'pub_'.$m[1];
        $id = $this->id('public-share-'.$nonce, $m[2]);
        abort_unless(DB::table('share_content_for')->where('share_content_id', $id)->where('group_id', $nonce)->exists(), 404);

        return DB::table('share_contents')->where('id', $id)->where('send_to', 'public')->where('share_date', '<=', today()->toDateString())->whereNotNull('valid_upto')->where('valid_upto', '>=', today()->toDateString())->firstOrFail();
    }

    public function publicIndex(Request $r): JsonResponse
    {
        $s = $this->publicShare($r->query('ref'));
        $files = array_map(fn ($f) => array_intersect_key($f, array_flip(['ref', 'name', 'size', 'url', 'downloadable', 'mime'])), $this->shareFiles($s->id));

        return response()->json(['name' => $s->title, 'description' => $s->description, 'date' => $s->share_date, 'until' => $s->valid_upto, 'files' => $files])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function publicDownload(Request $r)
    {
        $s = $this->publicShare($r->query('ref'));
        $file = $this->id('uploads', $r->query('file'));
        abort_unless(DB::table('share_upload_contents')->where('share_content_id', $s->id)->where('upload_content_id', $file)->exists(), 404);

        return $this->sendFile(DB::table('upload_contents')->where('id', $file)->firstOrFail());
    }

    private function row($mode, $x)
    {
        $r = ['ref' => $this->ref($mode, $x->id), 'name' => $x->name ?? $x->title ?? $x->real_name ?? '', 'description' => $x->description ?? ''];

        return $r + match ($mode) {
            'types' => ['active' => (bool) $x->is_active],
            'uploads' => $this->fileRow($x) + ['editable' => true],
            'shares' => ['date' => $x->share_date, 'until' => $x->valid_upto, 'audience' => $x->send_to, 'editable' => $this->staff() && (int) $x->created_by === (int) request()->user()->staff_id, 'files' => $this->shareFiles($x->id), 'creator' => $this->creator($x->created_by), 'targets' => $this->staff() && ((int) $x->created_by === (int) request()->user()->staff_id || $this->register->context->policy->has('*')) ? $this->targetLabels($x->id) : [], 'public_ref' => $this->staff() && $x->send_to === 'public' && $x->valid_upto && (int) $x->created_by === (int) request()->user()->staff_id ? $this->publicToken($x->id) : null],
            'videos' => ['url' => $this->safeUrl($x->video_link), 'pairs' => DB::table('video_tutorial_class_sections')->where('video_tutorial_id', $x->id)->pluck('class_section_id')->map(fn ($id) => $this->ref('pair', $id))->all(), 'editable' => $this->staff() && (int) $x->created_by === (int) request()->user()->staff_id, 'creator' => $this->creator($x->created_by)]
        };
    }

    private function uploadRules(): array
    {
        $safe = ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp', 'jfif', 'jpe', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv', 'mp4', 'mp3', 'zip', '7z', 'rar', 'odt', 'ods', 'wmv', 'accdb', 'mdb'];
        $settings = DB::table('filetypes')->orderBy('id')->first();
        $extensions = $settings
            ? array_values(array_intersect($safe, array_map(fn ($value) => strtolower(trim($value)), explode(',', $settings->file_extension))))
            : $safe;
        $max = max(1, min(102400, (int) ceil(($settings->file_size ?? 20971520) / 1024)));

        return ['extensions' => $extensions, 'max_kb' => $max];
    }

    private function options(string $mode)
    {
        $pairs = $this->pairs()->map(fn ($p) => ['ref' => $this->ref('pair', $p->id), 'name' => $p->class.' / '.$p->section, 'class' => $p->class, 'section' => $p->section]);
        $students = $mode === 'uploads' && $this->register->context->policy->has('upload_content.add') ? $this->register->enrolled()->get(['s.id', 's.firstname', 's.lastname', 's.admission_no', 's.parent_id', 's.guardian_name'])->unique('id') : collect();
        $individual = $students->flatMap(fn ($s) => array_values(array_filter([['ref' => $this->ref('student', $s->id), 'name' => trim($s->firstname.' '.$s->lastname).' · '.$s->admission_no], $s->parent_id ? ['ref' => $this->ref('parent', $s->id), 'name' => 'Parent · '.$s->guardian_name.' / '.$s->admission_no] : null, $s->parent_id ? ['ref' => $this->ref('both', $s->id), 'name' => 'Student + parent · '.$s->admission_no] : null])))->values();
        $groups = [];
        if ($mode === 'uploads' && $this->register->context->policy->has('upload_content.add') && ! $this->register->context->restricted()) {
            $groups = [['ref' => 'student', 'name' => 'All students'], ['ref' => 'parent', 'name' => 'All parents']];
            foreach (DB::table('roles')->get(['id', 'name']) as $role) {
                $groups[] = ['ref' => $this->ref('role', $role->id), 'name' => $role->name];
            }
            foreach (DB::table('staff')->where('is_active', 1)->get(['id', 'name', 'surname', 'employee_id']) as $s) {
                $individual->push(['ref' => $this->ref('staff', $s->id), 'name' => 'Staff · '.$s->name.' '.$s->surname.' · '.$s->employee_id]);
            }
        }

        return ['pairs' => $pairs, 'groups' => $groups, 'individuals' => $individual, 'types' => DB::table('content_types')->where('is_active', 1)->get()->map(fn ($x) => ['ref' => $this->ref('types', $x->id), 'name' => $x->name])];
    }

    public function index(Request $r, string $mode): JsonResponse
    {
        return response()->json($this->indexData($r, $mode));
    }

    private function indexData(Request $r, string $mode)
    {
        if ($this->staff()) {
            $this->grant($mode);
        } else {
            abort_unless(in_array($mode, ['shares', 'videos']) && $this->register->context->policy->has('download_center.view'), 403);
        }
        $v = $r->validate(['q' => 'nullable|string|max:150', 'page' => 'nullable|integer|min:1', 'type' => 'nullable|string', 'pair' => 'nullable|string']);
        $q = $this->rows($mode);
        $col = match ($mode) {
            'types' => 'name','uploads' => 'real_name','shares' => 'sc.title','videos' => 'v.title'
        };
        if (! empty($v['q'])) {
            $q->where($col, 'like', '%'.$v['q'].'%');
        }if ($mode === 'uploads' && ! empty($v['type'])) {
            $q->where('content_type_id', $this->id('types', $v['type']));
        }
        if ($mode === 'videos' && ! empty($v['pair'])) {
            $pair = $this->register->context->pair($this->id('pair', $v['pair']));
            $q->whereExists(fn ($x) => $x->selectRaw('1')->from('video_tutorial_class_sections as p')->whereColumn('p.video_tutorial_id', 'v.id')->where('p.class_section_id', $pair->id));
        }
        $total = $q->count();
        $last = max(1, (int) ceil($total / 24));
        $page = min($v['page'] ?? 1, $last);
        $actions = $this->staff() ? array_values(array_filter(['add', 'edit', 'delete'], fn ($a) => $this->register->context->policy->has($mode === 'uploads' && $a === 'edit' ? 'upload_content.add' : self::GRANTS[$mode].'.'.$a))) : [];

        return ['rows' => $q->orderByDesc(match ($mode) {
            'shares' => 'sc.id','videos' => 'v.id',default => 'id'
        })->forPage($page, 24)->get()->map(fn ($x) => $this->row($mode, $x)), 'actions' => $actions, 'total' => $total, 'page' => $page, 'last_page' => $last, 'today' => today()->toDateString()] + ($mode === 'uploads' ? ['upload_rules' => $this->uploadRules(), 'total_documents' => $this->rows('uploads')->count(), 'total_size' => $this->rows('uploads')->get(['file_size'])->sum(fn ($x) => is_numeric($x->file_size) ? (int) $x->file_size : 0)] : []) + ($this->staff() ? $this->options($mode) : ['pairs' => [], 'groups' => [], 'individuals' => [], 'types' => []]);
    }

    private function authorizedFile(Request $r)
    {
        $id = $this->id('uploads', $r->query('ref'));
        if (! $this->staff()) {
            abort_unless($this->register->context->policy->has('download_center.view'), 403);
        }$allowed = false;
        if ($this->staff() && $this->register->context->policy->has('upload_content.view')) {
            $allowed = $this->rows('uploads')->where('id', $id)->exists();
        }
        if (! $allowed && (! $this->staff() || $this->register->context->policy->has('content_share_list.view'))) {
            $allowed = $this->visibleShares()->whereExists(fn ($q) => $q->selectRaw('1')->from('share_upload_contents as su')->whereColumn('su.share_content_id', 'sc.id')->where('su.upload_content_id', $id))->exists();
        }
        abort_unless($allowed, 404);

        return DB::table('upload_contents')->where('id', $id)->firstOrFail();
    }

    public function download(Request $r)
    {
        return $this->sendFile($this->authorizedFile($r));
    }

    public function preview(Request $r)
    {
        $x = $this->authorizedFile($r);
        $file = $this->localFile($x);
        abort_unless($file, 404);
        $path = isset($file['disk']) ? Storage::disk('local')->path($file['disk']) : $file['legacy'];
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        abort_unless(in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/bmp'], true), 404);

        return response()->file($path, ['Content-Type' => $mime, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    public function bulkDelete(Request $r): JsonResponse
    {
        $this->grant('uploads', 'delete');
        $v = $r->validate(['confirmed' => 'accepted', 'refs' => 'required|array|min:1|max:100', 'refs.*' => 'string|distinct']);
        $ids = array_map(fn ($ref) => $this->id('uploads', $ref), $v['refs']);
        $ctx = $this->register->context;

        return response()->json(DB::transaction(function () use ($ids, $ctx) {
            $ctx->lock();
            $rows = $this->rows('uploads')->whereIn('id', $ids)->get();
            abort_unless($rows->count() === count($ids), 404);
            $this->check(! DB::table('share_upload_contents')->whereIn('upload_content_id', $ids)->exists(), 'Revoke linked shares first. No files were deleted.');
            foreach ($rows as $x) {
                DB::table('upload_contents')->where('id', $x->id)->delete();
                if ($x->dir_path === 'download-center' && $this->localFile($x)) {
                    DB::afterCommit(fn () => Storage::disk('local')->delete('download-center/'.$x->img_name));
                }$ctx->audit('delete', 'download upload', $x->id);
            }

            return ['message' => 'Selected content deleted'];
        }));
    }

    public function export(Request $r, string $mode, string $format, ReportExport $export)
    {
        $data = $this->indexData($r, $mode);
        $rows = collect($data['rows'])->map(fn ($x) => match ($mode) {
            'shares' => ['Title' => $x['name'], 'Send to' => $x['audience'], 'Share date' => $x['date'], 'Valid until' => $x['until'], 'Shared by' => $x['creator'], 'Description' => $x['description']],'types' => ['Name' => $x['name'], 'Description' => $x['description']],'videos' => ['Title' => $x['name'], 'Description' => $x['description'], 'Shared by' => $x['creator']],'uploads' => ['Name' => $x['name'], 'Content type' => $x['type'], 'Size' => $x['size'], 'Date' => $x['date']]
        })->all();

        return $export->download('download-center-'.$mode, $format, ['rows' => $rows], []);
    }

    public function change(Request $r, string $mode): JsonResponse
    {
        $r->validate(['confirmed' => 'accepted']);
        $ref = $r->query('ref');
        $id = $ref ? $this->id($mode, $ref) : null;
        $delete = $r->isMethod('DELETE');
        if ($mode === 'shares' && ! $id && ! $delete) {
            $this->grant('uploads', 'add');
        } else {
            $this->grant($mode, $delete ? 'delete' : ($id ? 'edit' : 'add'));
        }
        abort_if(($delete || $r->isMethod('PATCH')) && ! $id, 404);
        $ctx = $this->register->context;

        return response()->json(DB::transaction(function () use ($r, $mode, $id, $delete, $ctx) {
            $ctx->lock();
            $table = self::TABLES[$mode];
            $staff = request()->user()->staff_id;
            $old = $id ? $this->rows($mode)->where(match ($mode) {
                'shares' => 'sc.id','videos' => 'v.id',default => 'id'
            }, $id)->firstOrFail() : null;
            if ($old && in_array($mode, ['shares', 'videos'])) {
                abort_unless((int) $old->created_by === (int) $staff, 403);
            }
            if ($delete) {
                if ($mode === 'types') {
                    $this->check(! DB::table('upload_contents')->where('content_type_id', $id)->exists(), 'Type is linked to uploads.');
                }
                if ($mode === 'uploads') {
                    $this->check(! DB::table('share_upload_contents')->where('upload_content_id', $id)->exists(), 'Remove linked shares first.');
                }
                if ($mode === 'shares') {
                    DB::table('share_content_for')->where('share_content_id', $id)->delete();
                    DB::table('share_upload_contents')->where('share_content_id', $id)->delete();
                }
                if ($mode === 'videos') {
                    DB::table('video_tutorial_class_sections')->where('video_tutorial_id', $id)->delete();
                }
                DB::table($table)->where('id', $id)->delete();
                if ($mode === 'uploads' && $old->dir_path === 'download-center' && $this->fileRow($old)['downloadable']) {
                    DB::afterCommit(fn () => Storage::disk('local')->delete('download-center/'.$old->img_name));
                }$ctx->audit('delete', 'download '.$mode, $id);

                return ['message' => 'Deleted'];
            }
            if ($mode === 'types') {
                $v = $r->validate(['name' => 'required|string|max:200', 'description' => 'nullable|string|max:5000']);
                $this->check(! DB::table($table)->whereRaw('LOWER(name) = ?', [strtolower(trim($v['name']))])->when($id, fn ($q) => $q->where('id', '!=', $id))->exists(), 'Type already exists.');
                $data = ['name' => trim($v['name']), 'description' => $v['description'] ?? '', 'is_active' => 1];
            } elseif ($mode === 'uploads') {
                $rules = $this->uploadRules();
                $v = $r->validate(['name' => 'nullable|string|max:250', 'type_ref' => 'required|string', 'url' => 'nullable|string|max:500', 'files' => 'nullable|array|max:10', 'files.*' => 'file|max:'.$rules['max_kb'].'|mimes:'.implode(',', $rules['extensions'])]);
                foreach ($r->file('files', []) as $index => $file) {
                    $this->check($file->getSize() > 0 && in_array(strtolower($file->getClientOriginalExtension()), $rules['extensions'], true), 'File type or size is not allowed by school policy.');
                    StudentRegister::validateUpload($file, "files.$index", false);
                }
                $type = $this->id('types', $v['type_ref']);
                $this->check(DB::table('content_types')->where('id', $type)->where('is_active', 1)->exists(), 'Choose a content type.');
                if ($id) {
                    $data = ['real_name' => $r->validate(['name' => 'required|string|max:250'])['name'], 'content_type_id' => $type];
                } else {
                    $files = $r->file('files', []);
                    $url = $v['url'] ?? null;
                    $this->check((bool) $files !== (bool) $url, 'Choose files or one YouTube link.');
                    $saved = [];
                    try {
                        if ($url) {
                            $url = $this->youtube($url);
                            $new = DB::table($table)->insertGetId(['content_type_id' => $type, 'real_name' => ($v['name'] ?? '') ?: 'YouTube video', 'img_name' => '', 'file_type' => 'video', 'mime_type' => '', 'file_size' => '0', 'vid_url' => $url, 'vid_title' => $v['name'] ?? 'YouTube video', 'upload_by' => $staff]);
                            $ctx->audit('add', 'download upload', $new);
                        }
                        foreach ($files as $f) {
                            $path = $f->store('download-center', 'local');
                            $this->check((bool) $path, 'Unable to store file.');
                            $saved[] = $path;
                            $new = DB::table($table)->insertGetId(['content_type_id' => $type, 'real_name' => mb_substr(basename($f->getClientOriginalName()), 0, 250), 'img_name' => basename($path), 'dir_path' => 'download-center', 'file_type' => 'file', 'mime_type' => $f->getMimeType(), 'file_size' => (string) $f->getSize(), 'vid_url' => '', 'vid_title' => '', 'upload_by' => $staff]);
                            $ctx->audit('add', 'download upload', $new);
                        }
                    } catch (\Throwable $e) {
                        Storage::disk('local')->delete($saved);
                        throw $e;
                    }

return ['message' => 'Content uploaded'];
                }
            } elseif ($mode === 'videos') {
                $v = $r->validate(['name' => 'required|string|max:100', 'description' => 'nullable|string|max:10000', 'url' => 'required|string|max:500', 'pairs' => 'required|array|min:1|max:100', 'pairs.*' => 'string|distinct']);
                $pairs = array_map(fn ($p) => $ctx->pair($this->id('pair', $p))->id, $v['pairs']);
                $data = ['title' => $v['name'], 'description' => $v['description'] ?? '', 'video_link' => $this->youtube($v['url']), 'vid_title' => $v['name'], 'img_name' => '', 'thumb_name' => '', 'created_by' => $staff];
            } else {
                $v = $r->validate(['name' => 'required|string|max:250', 'description' => 'nullable|string|max:10000', 'date' => 'required|date_format:Y-m-d', 'until' => 'nullable|date_format:Y-m-d|after_or_equal:date', 'audience' => 'required|in:class,group,individual,public', 'recipients' => 'required_unless:audience,public|array|max:500', 'recipients.*' => 'string|distinct', 'files' => 'required|array|min:1|max:100', 'files.*' => 'string|distinct']);
                $this->check(! $id, 'Revoke and re-create shared content to change recipients.');
                if ($v['audience'] === 'public') {
                    abort_if($ctx->restricted(), 403);
                    $r->validate(['public_confirmed' => 'accepted', 'until' => 'required|date_format:Y-m-d|after_or_equal:date|after_or_equal:today']);
                } else {
                    $this->check(count($v['recipients'] ?? []) > 0, 'Select at least one recipient.');
                }$files = array_map(fn ($ref) => $this->id('uploads', $ref), $v['files']);
                $this->check($this->rows('uploads')->whereIn('id', $files)->count() === count($files), 'Choose your own uploaded content.');
                $data = ['title' => $v['name'], 'description' => $v['description'] ?? '', 'share_date' => $v['date'], 'valid_upto' => $v['until'] ?? null, 'send_to' => $v['audience'], 'created_by' => $staff];
                $targets = $v['audience'] === 'public' ? [['group_id' => 'pub_'.rtrim(strtr(base64_encode(random_bytes(12)), '+/', '-_'), '=')]] : [];
                foreach (($v['audience'] === 'public' ? [] : ($v['recipients'] ?? [])) as $recipient) {
                    if ($v['audience'] === 'class') {
                        $targets[] = ['class_section_id' => $ctx->pair($this->id('pair', $recipient))->id];
                    } elseif ($v['audience'] === 'group') {
                        abort_if($ctx->restricted(), 403);
                        $group = in_array($recipient, ['student', 'parent']) ? $recipient : (string) $this->id('role', $recipient);
                        $this->check(in_array($group, ['student', 'parent']) || DB::table('roles')->where('id', $group)->exists(), 'Invalid group.');
                        $targets[] = ['group_id' => $group];
                    } else {
                        $found = false;
                        foreach (['student', 'parent', 'both', 'staff'] as $kind) {
                            try {
                                $rid = $this->id($kind, $recipient);
                            } catch (\Throwable) {
                                continue;
                            }$found = true;
                            if ($kind === 'staff') {
                                abort_if($ctx->restricted(), 403);
                                $this->check(DB::table('staff')->where('id', $rid)->where('is_active', 1)->exists(), 'Staff unavailable.');
                                $targets[] = ['staff_id' => $rid];
                            } else {
                                $s = $this->register->enrolled()->where('s.id', $rid)->first(['s.id', 's.parent_id']);
                                $this->check((bool) $s, 'Student unavailable.');
                                if ($kind !== 'parent') {
                                    $targets[] = ['student_id' => $rid];
                                }if ($kind !== 'student') {
                                    $this->check((bool) $s->parent_id, 'Parent unavailable.');
                                    $targets[] = ['user_parent_id' => $s->parent_id];
                                }
                            }break;
                        }$this->check($found, 'Invalid recipient.');
                    }
                }
            }
            if ($id) {
                DB::table($table)->where('id',$id)->update($data);
            } else {
                $id = DB::table($table)->insertGetId($data);
            }
            if ($mode === 'videos') {
                DB::table('video_tutorial_class_sections')->where('video_tutorial_id',$id)->delete();
                foreach ($pairs as $pair) {
                    DB::table('video_tutorial_class_sections')->insert(['video_tutorial_id' => $id, 'class_section_id' => $pair, 'created_date' => today()->toDateString()]);
                }
            }
            if ($mode === 'shares') {
                foreach ($targets as $target) {
                    DB::table('share_content_for')->insert($target + ['share_content_id' => $id]);
                }foreach ($files as $file) {
                    DB::table('share_upload_contents')->insert(['upload_content_id' => $file, 'share_content_id' => $id]);
                }
            }
            $ctx->audit($old ? 'edit' : 'add','download '.$mode,$id);

            return ['message' => 'Saved successfully', 'ref' => $this->ref($mode,$id)] + ($mode === 'shares' && $v['audience'] === 'public' ? ['public_ref' => $this->publicToken($id)] : []);
        }));
    }
}
