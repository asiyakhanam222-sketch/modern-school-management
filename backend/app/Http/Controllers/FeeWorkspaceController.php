<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicReference;
use App\Services\DueFeeSearch;
use App\Services\FinanceCollectionDetail;
use App\Services\FinanceService;
use App\Services\StudentRegister;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

/** Browser-facing fee collection uses scoped, authenticated query references.
 * All reads, validation, ledger locks, permissions and writes remain in existing controllers.
 */
class FeeWorkspaceController extends Controller
{
    private const FILTERS = ['class_id' => 'class', 'section_id' => 'section', 'pair' => 'pair', 'category_id' => 'category', 'session' => 'session', 'session_id' => 'session'];

    private const CATALOG = ['groups', 'types', 'structures', 'discounts'];

    private const FEE_GRANTS = ['collect_fees.view', 'search_fees_payment.view', 'search_due_fees.view', 'offline_bank_payments.view', 'fees_carry_forward.view', 'fees_reminder.view', 'fees_group_assign.view', 'fees_discount_assign.view', 'fees_master.view', 'fees_group.view', 'fees_type.view', 'fees_discount.view'];

    public function __construct(private StudentRegister $register, private FinanceService $finance, private AcademicReference $refs) {}

    private function staff(): void
    {
        abort_unless($this->register->context->policy->user()['portal'] === 'staff', 403);
    }

    private function any(array $grants): void
    {
        abort_unless(collect($grants)->contains(fn ($g) => $this->finance->allow($g)), 403);
    }

    private function purpose(string $kind): string
    {
        return 'fee-workspace-'.$kind.'-'.($this->register->context->current() ?? 0);
    }

    private function make(string $kind, int $id): string
    {
        return $this->refs->make($this->purpose($kind), $id);
    }

    private function permit(string $kind, int $id): void
    {
        if (in_array($kind, self::CATALOG, true)) {
            $this->finance->actions($kind);
            abort_unless($this->finance->query($kind)->where('id', $id)->exists(), 404);
        } elseif (in_array($kind, ['class', 'section', 'pair', 'category', 'session'], true)) {
            $this->any(self::FEE_GRANTS);
            if ($kind === 'session') {
                abort_unless($id === $this->register->context->required(), 409, 'Academic session changed. Reload.');
            } elseif ($kind === 'category') {
                abort_unless(DB::table('categories')->where('id', $id)->exists(), 404);
            } else {
                $col = match ($kind) {
                    'class' => 'cs.class_id','section' => 'cs.section_id','pair' => 'cs.id'
                };
                abort_unless($this->register->context->pairs()->where($col, $id)->exists(), 404);
            }
        } elseif ($kind === 'enrollment') {
            $this->register->authorize('collect_fees.view');
            abort_unless($this->register->enrolled()->where('e.id', $id)->exists(), 404);
        } elseif ($kind === 'assignment-group') {
            $this->register->authorize('fees_group_assign.view');
            abort_unless($this->finance->query('structures')->where('fee_session_group_id', $id)->exists(), 404);
        } elseif ($kind === 'assignment-discount') {
            $this->register->authorize('fees_discount_assign.view');
            abort_unless(DB::table('fees_discounts')->where('id', $id)->where('session_id', $this->finance->session())->exists(), 404);
        } elseif ($kind === 'offline') {
            $this->register->authorize('offline_bank_payments.view');
            abort_unless(DB::table('offline_fees_payments')->where('id', $id)->whereIn('student_session_id', $this->register->sessionRecords()->select('e.id'))->exists(), 404);
        } elseif ($kind === 'carry') {
            $this->register->authorize('fees_carry_forward.view');
            abort_unless(Schema::hasTable('fee_carry_forwards') && DB::table('fee_carry_forwards')->where('id', $id)->whereIn('target_enrollment_id', $this->register->sessionRecords()->select('e.id'))->exists(), 404);
        } elseif ($kind === 'deposit') {
            $this->register->authorize('collect_fees.view');
            $scope = $this->register->sessionRecords()->select('e.id');
            abort_unless(DB::table('student_fees_deposite')->where('id', $id)->where(function ($q) use ($scope) {
                $q->whereIn('student_fees_master_id', DB::table('student_fees_master')->whereIn('student_session_id', clone $scope)->select('id'))
                    ->orWhereIn('student_transport_fee_id', DB::table('student_transport_fees')->whereIn('student_session_id', clone $scope)->select('id'));
            })->exists(), 404);
        } elseif ($kind === 'invoice') {
            // A receipt invoice is an entry ordinal inside a deposit, not an independent record.
            // Original ledger validates the exact scoped deposit/invoice pair on all actions.
            $this->register->authorize('collect_fees.view');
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
            $this->permit($kind, $id);
            $out[] = ['kind' => $kind, 'id' => $id, 'ref' => $this->make($kind, $id)];
        }

        return response()->json(['references' => $out]);
    }

    private function read(Request $r, string $name, string $kind): int
    {
        $id = $this->refs->resolve($this->purpose($kind), $r->query($name));
        $this->permit($kind, $id);

        return $id;
    }

    private function choice(Request $r, string $name, array $allowed): string
    {
        $value = $r->query($name);
        abort_unless(is_string($value) && in_array($value, $allowed, true), 404);

        return $value;
    }

    private function invoke(string $controller, string $method, array $args = [])
    {
        return app()->call([app($controller), $method], $args);
    }

    public function dispatch(Request $r, string $action): Response
    {
        $this->staff();
        foreach (self::FILTERS as $field => $kind) {
            abort_if($r->query->has($field), 404, 'Use the secure search reference.');
            $key = $field.'_ref';
            if ($r->query->has($key)) {
                $id = $this->read($r, $key, $kind);
                $r->query->remove($key);
                $r->query->set($field, $id);
            }
        }
        foreach (['id', 'enrollment', 'deposit', 'invoice'] as $raw) {
            abort_if($r->query->has($raw), 404, 'Use the secure search reference.');
        }
        $method = $r->method();
        $get = $method === 'GET';
        $post = $method === 'POST';
        $patch = $method === 'PATCH';
        $delete = $method === 'DELETE';
        $enrollment = fn () => ['enrollment' => $this->read($r, 'ref', 'enrollment')];
        $receipt = fn () => ['deposit' => $this->read($r, 'deposit_ref', 'deposit'), 'invoice' => $this->read($r, 'invoice_ref', 'invoice')];
        $c = FinanceCollectionDetailController::class;
        $f = FinanceController::class;
        $d = FeeDiscountAdjustmentController::class;
        $o = OfflineBankPaymentController::class;
        $carry = FeeCarryForwardController::class;
        $rem = FeeReminderController::class;
        $result = match ($action) {
            'students' => $get ? $this->students($r) : abort(405),
            'student' => $this->invoke($c, $get ? 'student' : ($post ? 'collect' : abort(405)), $enrollment()),
            'receipts' => $get ? $this->invoke($c, 'receipts') : abort(405),
            'receipt-void' => $post ? $this->invoke(PaymentController::class, 'cancel', $receipt()) : abort(405),
            'processing' => $get ? $this->invoke(FeeProcessingController::class, 'index', $enrollment()) : abort(405),
            'adjustments' => $get ? $this->invoke($d, 'index', $enrollment()) : abort(405),
            'adjustment-apply','adjustment-reverse' => $post ? $this->invoke($d, $action === 'adjustment-apply' ? 'apply' : 'reverse', $enrollment() + $receipt()) : abort(405),
            'catalog' => $this->catalog($r, $f, $method),
            'assignment' => $this->assignment($r, $get, $patch),
            'offline' => $get ? $this->invoke($o, 'index') : abort(405),
            'offline-record' => $this->invoke($o, $get ? 'show' : ($patch ? 'review' : abort(405)), ['id' => $this->read($r, 'ref', 'offline')]),
            'offline-proof' => $get ? $this->invoke($o, 'download', ['id' => $this->read($r, 'ref', 'offline')]) : abort(405),
            'carry' => $this->invoke($carry, $get ? 'index' : ($post ? 'store' : abort(405))),
            'carry-reverse' => $post ? $this->invoke($carry, 'reverse', ['id' => $this->read($r, 'ref', 'carry')]) : abort(405),
            'due-options' => $get ? $this->invoke(DueFeeSearchController::class, 'options') : abort(405),
            'due-search' => $post ? $this->due($r) : abort(405),
            'reminders' => $this->invoke($rem, $get ? 'index' : ($patch ? 'update' : abort(405))),
            'reminder-initialize' => $post ? $this->invoke($rem, 'initialize') : abort(405),
            'reminder-preview' => $get ? $this->invoke($rem, 'preview') : abort(405),
            'reminder-automation' => $this->invoke($rem, $get ? 'automation' : ($patch ? 'configureAutomation' : abort(405))),
            default => abort(404),
        };
        if ($result instanceof Response) {
            return $result;
        }

        return response()->json($result);
    }

    public function export(Request $r)
    {
        $this->staff();

        return $this->invoke(DueFeeSearchController::class, 'export', ['format' => $this->choice($r, 'format', ['pdf', 'xlsx'])]);
    }

    private function students(Request $r): array
    {
        $data = app(FinanceCollectionDetail::class)->students($r);
        foreach ($data['rows'] as $row) {
            $row->enrollment_ref = $this->make('enrollment', (int) $row->enrollment);
        }

        return $data;
    }

    private function due(Request $r): array
    {
        $data = app(DueFeeSearch::class)->search($r);
        if ($data['can_view_collection']) {
            foreach ($data['rows'] as &$row) {
                $row['enrollment_ref'] = $this->make('enrollment', (int) $row['enrollment_id']);
            }
        }

        return $data;
    }

    private function catalog(Request $r, string $controller, string $method)
    {
        $key = $this->choice($r, 'kind', self::CATALOG);
        if ($method === 'GET') {
            return $this->invoke($controller, 'index', ['key' => $key]);
        }
        if ($method === 'POST') {
            return $this->invoke($controller, 'store', ['key' => $key]);
        }

        return $this->invoke($controller, match ($method) {
            'PATCH' => 'update','DELETE' => 'destroy',default => abort(405)
        }, ['key' => $key, 'id' => $this->read($r,'ref',$key)]);
    }

    private function assignment(Request $r,bool $get,bool $patch)
    {
        $key = $this->choice($r,'kind',['groups', 'discounts']);

        return $this->invoke(FeeBulkAssignmentController::class,$get ? 'index' : ($patch ? 'update' : abort(405)),['kind' => $key, 'id' => $this->read($r,'ref',$key === 'groups' ? 'assignment-group' : 'assignment-discount')]);
    }
}
