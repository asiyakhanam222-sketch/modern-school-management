<?php

namespace App\Http\Controllers;

use App\Models\StudentMasterRecord;
use App\Policies\AcademicPolicy;
use App\Services\Academics\AcademicReference;
use App\Services\StudentRegister;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Browser-facing Student Information routes use purpose-bound query references.
 * Existing controllers remain the single source of validation, authorization and writes.
 * Compatibility routes are retained for other modules and integrations.
 */
class StudentWorkspaceController extends Controller
{
    public function __construct(private StudentRegister $register, private AcademicReference $refs) {}

    private const QUERY = ['session_id' => 'session', 'class_id' => 'class', 'section_id' => 'section', 'pair' => 'pair', 'student_id' => 'student', 'enrollment_id' => 'enrollment', 'exclude' => 'student'];

    private function policy(): AcademicPolicy
    {
        return $this->register->context->policy;
    }

    private function staff(): void
    {
        abort_unless($this->policy()->user()['portal'] === 'staff', 403);
    }

    private function any(array $grants): void
    {
        abort_unless(collect($grants)->contains(fn ($g) => $this->policy()->has($g)), 403);
    }

    private function make(string $kind, int $id): string
    {
        return $this->refs->make('student-workspace-'.$kind, $id);
    }

    private function read(string $kind, mixed $value): int
    {
        return $this->refs->resolve('student-workspace-'.$kind, $value);
    }

    private function scopedStudents()
    {
        return $this->register->sessionRecords()->where('e.is_leave', 0)
            ->where(fn ($q) => $q->where('s.is_active', 'yes')->when($this->policy()->has('disable_student.view'), fn ($x) => $x->orWhere('s.is_active', 'no')));
    }

    private function permitRef(string $kind, int $id): void
    {
        $studentGrants = ['student.view', 'student.add', 'student.edit', 'student.delete', 'disable_student.view', 'multi_class_student.view'];
        $scopeGrants = [...$studentGrants, 'online_admission.view'];
        if (in_array($kind, ['student', 'enrollment', 'document', 'timeline'], true)) {
            $this->any($studentGrants);
            if ($kind === 'student') {
                abort_unless($this->scopedStudents()->where('s.id', $id)->exists(), 404);
            } elseif ($kind === 'enrollment') {
                abort_unless($this->scopedStudents()->where('e.id', $id)->exists(), 404);
            } else {
                $this->register->authorize('student.view');
                if ($kind === 'timeline') {
                    $this->register->authorize('student_timeline.view');
                }
                $sid = DB::table($kind === 'document' ? 'student_doc' : 'student_timeline')->where('id', $id)->value('student_id');
                abort_unless($sid && $this->scopedStudents()->where('s.id', $sid)->exists(), 404);
            }
        } elseif ($kind === 'application') {
            $this->register->authorize('online_admission.view');
            abort_unless(DB::table('online_admissions')->where('id', $id)->when($this->register->context->restricted(), fn ($q) => $q->whereIn('class_section_id', $this->register->context->pairs()->select('cs.id')))->exists(), 404);
        } elseif (in_array($kind, ['pair', 'class', 'section', 'session'], true)) {
            $this->any($scopeGrants);
            if ($kind === 'session') {
                abort_unless($this->register->context->required() === $id, 409, 'Academic session changed. Reload.');
            } else {
                $column = match ($kind) {
                    'pair' => 'cs.id','class' => 'cs.class_id','section' => 'cs.section_id'
                };
                abort_unless($this->register->context->pairs()->where($column, $id)->exists(), 404);
            }
        } elseif (in_array($kind, ['categories', 'houses', 'disable-reasons'], true)) {
            [$table,$grant] = StudentMasterRecord::definitions()[$kind];
            $this->register->authorize($grant.'.view');
            abort_unless(DB::table($table)->where('id', $id)->exists(), 404);
        } else {
            abort(404);
        }
    }

    public function references(Request $r): JsonResponse
    {
        $this->staff();
        $v = $r->validate(['references' => 'required|array|min:1|max:30', 'references.*.kind' => 'required|string|max:40', 'references.*.id' => 'required|integer|min:1']);
        $out = [];
        foreach ($v['references'] as $item) {
            $kind = $item['kind'];
            $id = (int) $item['id'];
            $this->permitRef($kind, $id);
            $out[] = ['kind' => $kind, 'id' => $id, 'ref' => $this->make($kind, $id)];
        }

        return response()->json(['references' => $out]);
    }

    private function parameter(Request $r, string $name, string $kind): int
    {
        return $this->read($kind, $r->query($name));
    }

    private function invoke(string $controller, string $method, array $args = [])
    {
        return app()->call([app($controller), $method], $args);
    }

    public function dispatch(Request $r, string $action): Response
    {
        $this->staff();
        // Decode only the listed URL query references. Raw identifier query fields are rejected;
        // traditional numeric form payloads remain intact for existing service validation.
        foreach (self::QUERY as $name => $kind) {
            abort_if($r->query->has($name), 404, 'Use the secure search reference.');
            $field = $name.'_ref';
            if ($r->query->has($field)) {
                $value = $r->query($field);
                $r->query->remove($field);
                if ($value !== null && $value !== '') {
                    $id = $this->read($kind, $value);
                    $this->permitRef($kind, $id);
                    $r->query->set($name, $id);
                }
            }
        }
        $method = $r->method();
        $isGet = $method === 'GET';
        $isPost = $method === 'POST';
        $isPatch = $method === 'PATCH';
        $isDelete = $method === 'DELETE';
        $s = StudentController::class;
        $l = StudentLifecycleController::class;
        $m = StudentMasterController::class;
        $a = OnlineStudentAdmissionController::class;
        $p = StudentProfileController::class;
        $f = StudentFamilyController::class;
        $c = StudentCampusController::class;
        $custom = StudentCustomFieldsController::class;
        $fee = StudentFeeAssignmentController::class;
        $student = fn () => $this->parameter($r, 'ref', 'student');
        $application = fn () => $this->parameter($r, 'ref', 'application');
        $enrollment = fn () => $this->parameter($r, 'enrollment', 'enrollment');
        $profileArgs = fn () => ['student' => $student(), 'enrollment' => $enrollment()];
        $result = match ($action) {
            'students' => $this->invoke($s, $isGet ? 'index' : ($isPost ? 'store' : abort(405))),
            'options' => $isGet ? $this->invoke($s, 'options') : abort(405),
            'record' => $this->invoke($s, $isGet ? 'show' : ($isPatch ? 'update' : ($isDelete ? 'withdraw' : abort(405))), ['id' => $student()]),
            'attachment' => $isGet ? $this->invoke($s, 'attachment', ['id' => $student(), 'kind' => $this->choice($r, 'kind', ['image', 'father_pic', 'mother_pic', 'guardian_pic', 'documents']), 'document' => $r->filled('file') ? $this->parameter($r, 'file', 'document') : null]) : abort(405),
            'import' => $isPost ? $this->invoke($s, 'import') : abort(405),
            'import-template' => $isGet ? $this->invoke($s, 'sampleImport') : abort(405),
            'sibling-options' => $isGet ? $this->invoke($f, 'candidateOptions') : abort(405),
            'sibling-candidates' => $isGet ? $this->invoke($f, 'candidates') : abort(405),
            'family' => $isGet ? $this->invoke($f, 'show', ['id' => $student()]) : abort(405),
            'family-link' => $isPost ? $this->invoke($f, 'link', ['id' => $student()]) : abort(405),
            'family-unlink' => $isPost ? $this->invoke($f, 'unlink', ['id' => $student()]) : abort(405),
            'family-portal' => $isPost ? $this->invoke($f, 'provision', ['id' => $student(), 'portal' => $this->choice($r, 'portal', ['student', 'parent'])]) : abort(405),
            'campus-options' => $isGet ? $this->invoke($c, 'options') : abort(405),
            'campus' => $this->invoke($c, $isGet ? 'show' : ($isPatch ? 'update' : abort(405)), $profileArgs()),
            'custom-field-options' => $isGet ? $this->invoke($custom, 'options') : abort(405),
            'custom-fields' => $this->invoke($custom, $isGet ? 'show' : ($isPatch ? 'update' : abort(405)), ['id' => $student()]),
            'application-custom-fields' => $this->invoke($custom, $isGet ? 'application' : ($isPatch ? 'updateApplication' : abort(405)), ['id' => $application()]),
            'fee-options' => $isGet ? $this->invoke($fee, 'options') : abort(405),
            'fee-assignment' => $this->invoke($fee, $isGet ? 'show' : ($isPatch ? 'update' : abort(405)), $profileArgs()),
            'profile' => $isGet ? $this->invoke($p, 'show', $profileArgs()) : abort(405),
            'profile-collect' => $isPost ? $this->invoke($p, 'collect', $profileArgs()) : abort(405),
            'profile-record' => $this->profileRecord($r, $p, $profileArgs(), $method),
            'lifecycle' => $this->lifecycle($r, $l, $method),
            'master' => $this->master($r, $m, $method),
            'applications' => $isGet ? $this->invoke($a, 'index') : abort(405),
            'application' => $this->invoke($a, $isGet ? 'show' : ($isPatch ? 'update' : ($isDelete ? 'destroy' : abort(405))), ['id' => $application()]),
            'application-enroll' => $isPost ? $this->invoke($a, 'enroll', ['id' => $application()]) : abort(405),
            'application-file' => $isGet ? $this->invoke($a, 'attachment', ['id' => $application(), 'kind' => $this->choice($r, 'kind', ['image', 'father_pic', 'mother_pic', 'guardian_pic', 'document'])]) : abort(405),
            default => abort(404),
        };
        if ($result instanceof Response) {
            return $result;
        }

        return response()->json($result);
    }

    private function choice(Request $r, string $name, array $allowed): string
    {
        $value = $r->query($name);
        abort_unless(is_string($value) && in_array($value, $allowed, true), 404);

        return $value;
    }

    private function profileRecord(Request $r, string $controller, array $args, string $method)
    {
        $kind = $this->choice($r, 'kind', ['documents', 'timeline']);
        $args['kind'] = $kind;
        if ($method === 'POST' && ! $r->filled('item')) {
            return $this->invoke($controller, 'store', $args);
        }
        $args['id'] = $this->parameter($r, 'item', $kind === 'documents' ? 'document' : 'timeline');

        return $this->invoke($controller, match ($method) {
            'GET' => 'download','PATCH' => 'update','DELETE' => 'destroy',default => abort(405)
        }, $args);
    }

    private function lifecycle(Request $r, string $controller, string $method)
    {
        $mode = $this->choice($r, 'mode', ['disabled', 'multi-class', 'bulk-delete']);
        if ($method === 'GET') {
            return $this->invoke($controller, 'index', ['mode' => $mode]);
        }
        if ($method === 'POST' && $mode === 'bulk-delete') {
            return $this->invoke($controller, 'bulkDelete');
        }
        abort_unless($method === 'PATCH' && $mode !== 'bulk-delete', 405);

        return $this->invoke($controller, $mode === 'disabled' ? 'status' : 'classes', ['id' => $this->parameter($r, 'ref', 'student')]);
    }

    private function master(Request $r, string $controller, string $method)
    {
        $kind = $this->choice($r,'kind',['categories', 'houses', 'disable-reasons']);
        $args = ['key' => $kind];
        if ($method === 'GET') {
            return $this->invoke($controller,'index',$args);
        }
        if ($method === 'POST') {
            return $this->invoke($controller,'store',$args);
        }
        $args['id'] = $this->parameter($r,'ref',$kind);

        return $this->invoke($controller,match ($method) {
            'PATCH' => 'update','DELETE' => 'destroy',default => abort(405)
        },$args);
    }
}
