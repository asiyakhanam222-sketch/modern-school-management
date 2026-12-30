<?php

namespace App\Http\Controllers;

use App\Services\ReportExport;
use App\Services\StudentRegister;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ResourceReportController extends Controller
{
    private const GRANTS = [
        'book-issue' => 'book_issue_report',
        'book-due' => 'book_due_report',
        'book-inventory' => 'book_inventory_report',
        'book-return' => 'book_issue_return_report',
        'stock' => 'stock_report',
        'add-item' => 'add_item_report',
        'issue-item' => 'issue_item_report',
    ];

    public function __construct(private StudentRegister $register) {}

    private function period(Builder $query, string $column, array $filters): void
    {
        if (! empty($filters['from'])) {
            $query->whereDate($column, '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate($column, '<=', $filters['to']);
        }
    }

    private function loanQuery(string $kind, array $filters): Builder
    {
        $query = DB::table('book_issues as i')
            ->join('books as b', 'b.id', '=', 'i.book_id')
            ->join('libarary_members as m', 'm.id', '=', 'i.member_id')
            ->leftJoin('students as s', fn ($join) => $join->on('s.id', '=', 'm.member_id')->where('m.member_type', 'student'))
            ->leftJoin('staff as t', fn ($join) => $join->on('t.id', '=', 'm.member_id')->where('m.member_type', 'teacher'))
            ->select('b.book_title', 'b.book_no', 'i.issue_date', 'i.duereturn_date', 'i.return_date', 'm.id as membership', 'm.library_card_no', 'm.member_type', 's.admission_no', 's.firstname', 's.middlename', 's.lastname', 't.name', 't.surname', 't.employee_id')
            ->where('i.is_returned', $kind === 'book-return' ? 1 : 0);
        if ($this->register->context->restricted()) {
            $query->where('m.member_type', 'student')
                ->whereIn('m.member_id', $this->register->sessionRecords()->select('s.id')->distinct());
        }
        if (DB::table('sch_settings')->value('superadmin_restriction') === 'disabled' && ! $this->register->context->policy->has('*')) {
            $query->whereNotExists(fn ($q) => $q->selectRaw('1')->from('staff_roles as role')->whereColumn('role.staff_id', 't.id')->where('role.role_id', 7));
        }
        $this->period($query, match ($kind) {
            'book-due' => 'i.duereturn_date',
            'book-return' => 'i.return_date',
            default => 'i.issue_date',
        }, $filters);
        if (! empty($filters['member_type'])) {
            $query->where('m.member_type', $filters['member_type']);
        }

        return $query->orderByDesc('i.issue_date')->orderByDesc('i.id');
    }

    private function stockQuery(string $kind, array $filters): Builder
    {
        $query = DB::table('item_stock as st')->join('item as i', 'i.id', '=', 'st.item_id')
            ->leftJoin('item_category as c', 'c.id', '=', 'i.item_category_id')
            ->leftJoin('item_supplier as su', 'su.id', '=', 'st.supplier_id')
            ->leftJoin('item_store as sr', 'sr.id', '=', 'st.store_id');
        $this->period($query, 'st.date', $filters);
        if ($kind === 'add-item') {
            return $query->select('i.name', 'c.item_category', 'su.item_supplier', 'sr.item_store', 'st.quantity', 'st.purchase_price', 'st.date')->orderByDesc('st.date')->orderByDesc('st.id');
        }

        return $query->select('i.id', 'i.name', 'c.item_category')
            ->selectRaw('group_concat(distinct su.item_supplier) as item_supplier')
            ->selectRaw('group_concat(distinct sr.item_store) as item_store')
            ->selectRaw('coalesce(sum(st.quantity),0) as stock')
            ->selectSub(DB::table('item_issue as ii')->selectRaw('coalesce(sum(ii.quantity),0)')->whereColumn('ii.item_id', 'i.id'), 'total_issued')
            ->selectSub(DB::table('item_issue as ii')->selectRaw('coalesce(sum(ii.quantity),0)')->whereColumn('ii.item_id', 'i.id')->where('ii.is_returned', 1), 'outstanding')
            ->groupBy('i.id', 'i.name', 'c.item_category')->orderBy('i.name');
    }

    private function query(string $kind, array $filters): Builder
    {
        if ($kind === 'book-inventory') {
            $query = DB::table('books as b')->select('b.*')
                ->selectSub(DB::table('book_issues as i')->selectRaw('count(*)')->whereColumn('i.book_id', 'b.id')->where('i.is_returned', 0), 'issued');
            $this->period($query, 'b.postdate', $filters);

            return $query->orderBy('b.book_title')->orderBy('b.id');
        }
        if (str_starts_with($kind, 'book-')) {
            return $this->loanQuery($kind, $filters);
        }
        if ($kind === 'issue-item') {
            $query = DB::table('item_issue as ii')->join('item as i', 'i.id', '=', 'ii.item_id')
                ->leftJoin('item_category as c', 'c.id', '=', 'ii.item_category_id')
                ->leftJoin('staff as recipient', 'recipient.id', '=', 'ii.issue_to')
                ->leftJoin('staff as issuer', 'issuer.id', '=', 'ii.issue_by')
                ->select('i.name', 'ii.note', 'c.item_category', 'ii.issue_date', 'ii.return_date', 'ii.is_returned', 'recipient.name as recipient', 'recipient.surname as recipient_last', 'issuer.name as issuer', 'issuer.surname as issuer_last', 'ii.quantity');
            $this->period($query, 'ii.issue_date', $filters);

            return $query->orderByDesc('ii.issue_date')->orderByDesc('ii.id');
        }

        return $this->stockQuery($kind, $filters);
    }

    private function row(string $kind, object $row): array
    {
        if ($kind === 'book-inventory') {
            return ['Book title' => $row->book_title, 'Book number' => $row->book_no, 'ISBN number' => $row->isbn_no, 'Publisher' => $row->publish, 'Author' => $row->author, 'Subject' => $row->subject, 'Rack number' => $row->rack_no, 'Quantity' => (int) $row->qty, 'Available' => max(0, (int) $row->qty - (int) $row->issued), 'Issued' => (int) $row->issued, 'Book price' => $row->perunitcost, 'Post date' => $row->postdate];
        }
        if (str_starts_with($kind, 'book-')) {
            $name = $row->member_type === 'student'
                ? trim(implode(' ', array_filter([$row->firstname, $row->middlename, $row->lastname])))
                : trim(($row->name ?? '').' '.($row->surname ?? ''));

            return ['Book title' => $row->book_title, 'Book number' => $row->book_no, 'Issue date' => $row->issue_date]
                + ($kind === 'book-return' ? ['Return date' => $row->return_date] : ['Due return date' => $row->duereturn_date])
                + ['Member number' => (string) $row->membership, 'Library card no' => $row->library_card_no]
                + ($kind === 'book-return' ? [] : ['Admission no' => $row->admission_no])
                + ['Issue by (member)' => $name, 'Member type' => ucfirst($row->member_type)];
        }
        if ($kind === 'issue-item') {
            return ['Item' => $row->name, 'Note' => $row->note, 'Item category' => $row->item_category, 'Issue / return' => ((int) $row->is_returned === 1 ? 'Issued ' : 'Returned ').($row->issue_date ?? '').($row->return_date && $row->return_date !== '0000-00-00' ? ' / '.$row->return_date : ''), 'Issue to' => trim(($row->recipient ?? '').' '.($row->recipient_last ?? '')), 'Issued by' => trim(($row->issuer ?? '').' '.($row->issuer_last ?? '')), 'Quantity' => (int) $row->quantity];
        }
        $base = ['Name' => $row->name, 'Category' => $row->item_category, 'Supplier' => $row->item_supplier, 'Store' => $row->item_store];

        return $base + ($kind === 'stock'
            ? ['Available quantity' => (int) $row->stock - (int) $row->outstanding, 'Total quantity' => (int) $row->stock, 'Total issued' => (int) $row->total_issued]
            : ['Quantity' => (int) $row->quantity, 'Purchase price' => $row->purchase_price, 'Date' => $row->date]);
    }

    private function read(Request $request, string $kind, bool $export = false): array
    {
        abort_unless(isset(self::GRANTS[$kind]), 404);
        $this->register->authorize(self::GRANTS[$kind].'.view');
        if (! str_starts_with($kind, 'book-')) {
            abort_if($this->register->context->restricted(), 403);
        }
        $filters = $request->validate(['q' => 'nullable|string|max:150', 'member_type' => 'nullable|in:student,teacher', 'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d'.($request->filled('from') ? '|after_or_equal:from' : ''), 'page' => 'nullable|integer|min:1|max:10000']);
        $query = $this->query($kind, $filters);
        if (! empty($filters['q']) && $kind === 'stock') {
            $pattern = '%'.$filters['q'].'%';
            $query->havingRaw('(i.name like ? or c.item_category like ? or group_concat(distinct su.item_supplier) like ? or group_concat(distinct sr.item_store) like ?)', array_fill(0, 4, $pattern));
        } elseif (! empty($filters['q'])) {
            $columns = match ($kind) {
                'book-inventory' => ['b.book_title', 'b.book_no', 'b.isbn_no', 'b.author', 'b.publish', 'b.subject'],
                'book-issue', 'book-due', 'book-return' => ['b.book_title', 'b.book_no', 'm.library_card_no', 's.admission_no', 's.firstname', 's.lastname', 't.name', 't.surname'],
                'stock', 'add-item' => ['i.name', 'c.item_category', 'su.item_supplier', 'sr.item_store'],
                'issue-item' => ['i.name', 'ii.note', 'c.item_category', 'recipient.name', 'issuer.name'],
            };
            $query->where(function ($q) use ($columns, $filters) {
                foreach ($columns as $column) {
                    $q->orWhere($column, 'like', '%'.$filters['q'].'%');
                }
            });
        }
        $total = DB::query()->fromSub((clone $query)->reorder(), 'records')->count();
        $last = max(1, (int) ceil($total / 25));
        $page = min($last, $filters['page'] ?? 1);
        abort_if($export && $total > 5000, 422, 'Narrow your filters before exporting more than 5,000 records.');
        $rows = ($export ? $query : $query->forPage($page, 25))->get()->map(fn ($row) => $this->row($kind, $row))->all();
        $options = ['member_type' => [['ref' => 'student', 'name' => 'Student'], ['ref' => 'teacher', 'name' => 'Teacher']]];

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'last_page' => $last, 'options' => $options, 'totals' => ['Records' => $total], 'school' => DB::table('sch_settings')->first(['name', 'currency'])];
    }

    public function index(Request $request, string $kind): JsonResponse
    {
        return response()->json($this->read($request, $kind));
    }

    public function export(Request $request, string $kind, string $format, ReportExport $export)
    {
        return $export->download($kind.'-report', $format, $this->read($request, $kind, true), $request->only(['from', 'to']));
    }
}
