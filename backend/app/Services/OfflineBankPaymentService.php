<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class OfflineBankPaymentService
{
    private const STATUSES = ['pending' => '0', 'approved' => '1', 'rejected' => '2'];

    public function __construct(private FinanceService $finance, private FeeLedger $ledger) {}

    private function authorize(): void
    {
        $this->finance->register->authorize('offline_bank_payments.view');
    }

    private function canReview(): bool
    {
        // The original module has a single view switch; posting a receipt also
        // requires the modern finance ledger's independent collection grant.
        return $this->finance->allow('collect_fees.add');
    }

    private function query()
    {
        $ctx = $this->finance->register->context;
        $pairs = $ctx->pairs()->select('cs.class_id', 'cs.section_id')->distinct();

        return DB::table('offline_fees_payments as op')
            ->join('student_session as e', 'e.id', '=', 'op.student_session_id')
            ->joinSub($pairs, 'scope', fn ($join) => $join->on('scope.class_id', '=', 'e.class_id')->on('scope.section_id', '=', 'e.section_id'))
            ->join('students as s', 's.id', '=', 'e.student_id')
            ->join('classes as c', 'c.id', '=', 'e.class_id')
            ->join('sections as sec', 'sec.id', '=', 'e.section_id')
            ->where('e.session_id', $ctx->required());
    }

    private function row(int $id): object
    {
        return $this->query()->where('op.id', $id)->firstOrFail([
            'op.*', 's.admission_no', 's.firstname', 's.middlename', 's.lastname', 's.mobileno', 's.email',
            'c.class', 'sec.section', 's.id as student_id', 'e.class_id', 'e.section_id',
        ]);
    }

    private function status($value): string
    {
        return array_search((string) $value, self::STATUSES, true) ?: 'unknown';
    }

    private function summary(object $row): array
    {
        return [
            'id' => (int) $row->id, 'admission_no' => $row->admission_no,
            'name' => trim(implode(' ', array_filter([$row->firstname, $row->middlename, $row->lastname]))),
            'class' => $row->class, 'section' => $row->section,
            'payment_date' => $row->payment_date, 'submit_date' => $row->submit_date,
            'approve_date' => $row->approve_date, 'amount' => (string) $row->amount,
            'status' => $this->status($row->is_active), 'receipt' => $row->invoice_id,
        ];
    }

    public function index(Request $request): array
    {
        $this->authorize();
        $input = $request->validate([
            'q' => 'nullable|string|max:100', 'status' => 'nullable|in:pending,approved,rejected',
            'page' => 'nullable|integer|min:1|max:100000', 'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d', 'pair' => 'nullable|integer|min:1',
        ]);
        $this->finance->ensure(($input['from'] ?? '') <= ($input['to'] ?? '9999-12-31'), 'Choose a valid payment date range.');
        $session = $this->finance->session();
        $q = $this->query();
        $counts = [];
        foreach (self::STATUSES as $name => $status) {
            $counts[$name] = (clone $q)->where('op.is_active', $status)->count();
        }
        if (! empty($input['status'])) $q->where('op.is_active', self::STATUSES[$input['status']]);
        if (! empty($input['pair'])) {
            $pair = $this->finance->register->context->pair((int) $input['pair']);
            $q->where('e.class_id', $pair->class_id)->where('e.section_id', $pair->section_id);
        }
        if (! empty($input['from'])) $q->whereDate('op.payment_date', '>=', $input['from']);
        if (! empty($input['to'])) $q->whereDate('op.payment_date', '<=', $input['to']);
        foreach (preg_split('/\s+/', trim((string) ($input['q'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) as $term) {
            $q->where(function ($query) use ($term) {
                $like = '%'.$term.'%';
                foreach (['s.firstname','s.middlename','s.lastname','s.admission_no','c.class','sec.section',
                    'op.reference','op.invoice_id','op.payment_date','op.submit_date','op.amount'] as $index => $column) {
                    $query->{$index === 0 ? 'where' : 'orWhere'}($column, 'like', $like);
                }
                if (ctype_digit($term)) $query->orWhere('op.id', (int) $term);
            });
        }
        $page = $q->orderByDesc('op.submit_date')->orderByDesc('op.id')->paginate(20, [
            'op.id', 'op.payment_date', 'op.submit_date', 'op.approve_date', 'op.amount', 'op.is_active', 'op.invoice_id',
            's.admission_no', 's.firstname', 's.middlename', 's.lastname', 'c.class', 'sec.section',
        ]);
        return [
            'session_id' => $session, 'can_review' => $this->canReview(), 'counts' => $counts,
            'currency' => DB::table('sch_settings')->value('currency'),
            'pairs' => $this->finance->register->pairs()->orderBy('c.class')->orderBy('sec.section')->get(['cs.id','c.class','sec.section']),
            'records' => ['data' => $page->getCollection()->map(fn ($row) => $this->summary($row))->values(),
                'total' => $page->total(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage()],
        ];
    }

    private function feeLabel(object $row): array
    {
        if ((int) $row->student_transport_fee_id > 0) {
            $charge = DB::table('student_transport_fees as a')
                ->join('transport_feemaster as t', 't.id', '=', 'a.transport_feemaster_id')
                ->join('route_pickup_point as rp', 'rp.id', '=', 'a.route_pickup_point_id')
                ->leftJoin('transport_route as r', 'r.id', '=', 'rp.transport_route_id')
                ->leftJoin('pickup_point as p', 'p.id', '=', 'rp.pickup_point_id')
                ->where('a.id', $row->student_transport_fee_id)->where('a.student_session_id', $row->student_session_id)
                ->where('t.session_id', $this->finance->session())
                ->first(['t.month', 'r.route_title', 'p.name as pickup_point', 't.due_date']);
            return ['category' => 'Transport', 'group' => $charge?->route_title, 'type' => $charge?->month,
                'code' => $charge?->pickup_point, 'due_date' => $charge?->due_date];
        }
        $charge = DB::table('student_fees_master as m')->join('fee_groups_feetype as f', 'f.fee_session_group_id', '=', 'm.fee_session_group_id')
            ->join('fee_groups as g', 'g.id', '=', 'f.fee_groups_id')->join('feetype as t', 't.id', '=', 'f.feetype_id')
            ->where('m.id', $row->student_fees_master_id)->where('m.student_session_id', $row->student_session_id)
            ->where('f.id', $row->fee_groups_feetype_id)->where('f.session_id', $this->finance->session())
            ->first(['g.name', 't.type', 't.code', 'f.due_date']);
        return ['category' => 'Regular fees', 'group' => $charge?->name, 'type' => $charge?->type,
            'code' => $charge?->code, 'due_date' => $charge?->due_date];
    }

    private function proof(string $value): ?string
    {
        if ($value === '' || str_contains($value, '..')) return null;
        $base = basename($value);
        $ext = strtolower(pathinfo($base, PATHINFO_EXTENSION));
        $allowed = ['pdf' => ['application/pdf'], 'jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'],
            'png' => ['image/png'], 'webp' => ['image/webp'], 'gif' => ['image/gif'],
            'txt' => ['text/plain'], 'doc' => ['application/msword', 'application/x-ole-storage', 'application/CDFV2'],
            'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
            'xls' => ['application/vnd.ms-excel', 'application/x-ole-storage', 'application/CDFV2'],
            'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip']];
        if (! isset($allowed[$ext])) return null;

        if (preg_match('#^offline-payments/[A-Za-z0-9._-]+$#D', $value)) {
            $directory = realpath(Storage::disk('local')->path('offline-payments'));
        } elseif (preg_match('/^[A-Za-z0-9._-]+$/D', $value)) {
            $directory = realpath(base_path('../smart_school_src/uploads/offline_payments'));
        } else {
            return null;
        }
        $file = $directory ? realpath($directory.DIRECTORY_SEPARATOR.$base) : false;
        if (! $file || dirname($file) !== $directory || ! is_file($file) || ! is_readable($file)) return null;
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file);

        return in_array($mime, $allowed[$ext], true) ? $file : null;
    }

    public function show(int $id): array
    {
        $this->authorize();
        $row = $this->row($id);
        $quote = null;
        $blocked = null;
        if ($this->status($row->is_active) === 'pending') {
            if (! empty($row->invoice_id)) {
                $blocked = 'This pending request is already linked to a receipt. Reconcile it before reviewing.';
            } else {
                try {
                    $quote = $this->ledger->offlineQuote($row);
                    if (! $quote['can_approve']) $blocked = 'No outstanding principal remains on the referenced fee.';
                } catch (ValidationException $error) {
                    $blocked = collect($error->errors())->flatten()->first() ?? $error->getMessage();
                }
            }
        }
        return $this->summary($row) + [
            'fee' => $this->feeLabel($row), 'session_id' => $this->finance->session(), 'bank_from' => $row->bank_from,
            'mobile' => $row->mobileno, 'email' => $row->email,
            'bank_account_transferred' => $row->bank_account_transferred, 'reference' => $row->reference,
            'reply' => $row->reply, 'proof_available' => $this->proof((string) $row->attachment) !== null,
            'proof_submitted' => ! empty($row->attachment), 'can_review' => $this->canReview(),
            'quote' => $quote, 'blocked' => $blocked,
        ];
    }

    public function download(int $id)
    {
        $this->authorize();
        $row = $this->row($id);
        $file = $this->proof((string) $row->attachment);
        abort_unless($file, 404);

        return response()->download($file, basename($file), ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    public function review(int $id, Request $request): array
    {
        $this->authorize();
        abort_unless($this->canReview(), 403);
        $data = $request->validate([
            'session' => 'required|integer|min:1', 'decision' => 'required|in:approved,rejected',
            'confirmed' => 'required|accepted',
            'reply' => 'nullable|string|max:500',
            'amount' => 'required_if:decision,approved|nullable|numeric|min:0.01|'.\App\Http\Requests\RecordRules::MONEY,
            'fine' => 'required_if:decision,approved|nullable|numeric|min:0|'.\App\Http\Requests\RecordRules::MONEY,
            'revision' => 'required_if:decision,approved|nullable|integer|min:0',
        ]);
        $reply = trim((string) ($data['reply'] ?? ''));
        if ($data['decision'] === 'rejected') $this->finance->ensure(strlen($reply) >= 3, 'Enter the reason for rejecting this payment request.');

        return DB::transaction(function () use ($id, $data, $reply) {
            $ctx = $this->finance->register->context;
            $ctx->lock();
            $this->finance->ensure((int) $data['session'] === $ctx->required(), 'Academic session changed. Reload before reviewing.');
            // Verify class/session scope, then lock the exact source row.
            $this->row($id);
            $row = DB::table('offline_fees_payments')->where('id', $id)->lockForUpdate()->firstOrFail();
            $this->finance->ensure($this->status($row->is_active) === 'pending' && empty($row->invoice_id),
                'This request has already been reviewed or linked to a receipt.');
            $values = ['reply' => $reply, 'is_active' => self::STATUSES[$data['decision']],
                'approve_date' => now()->toDateTimeString(), 'approved_by' => request()->user()->staff_id];
            if ($data['decision'] === 'approved') {
                // Same non-empty bank reference, date, amount and fee assignment
                // on an already-approved request indicates a likely duplicate.
                if (trim((string) $row->reference) !== '') {
                    $duplicate = DB::table('offline_fees_payments')->where('id', '!=', $id)
                        ->where('student_session_id', $row->student_session_id)->where('reference', $row->reference)
                        ->where('payment_date', $row->payment_date)->where('amount', $row->amount)
                        ->where(fn ($query) => (int) $row->student_transport_fee_id > 0
                            ? $query->where('student_transport_fee_id', $row->student_transport_fee_id)
                            : $query->where('student_fees_master_id', $row->student_fees_master_id)
                                ->where('fee_groups_feetype_id', $row->fee_groups_feetype_id)
                                ->where(fn ($regular) => $regular->whereNull('student_transport_fee_id')->orWhere('student_transport_fee_id', 0)))
                        ->where('is_active', '1')->exists();
                    $this->finance->ensure(! $duplicate, 'Another approved payment request has identical transfer details for this fee. Reconcile it before approving again.');
                }
                $receipt = $this->ledger->postOffline($row, $data + ['reply' => $reply]);
                $values['invoice_id'] = $receipt['receipt'];
            }
            DB::table('offline_fees_payments')->where('id', $id)->update($values);
            $ctx->audit($data['decision'], 'offline_fees_payments', $id);

            return ['message' => $data['decision'] === 'approved' ? 'Bank payment recorded' : 'Payment request rejected',
                'receipt' => $values['invoice_id'] ?? null];
        });
    }
}
