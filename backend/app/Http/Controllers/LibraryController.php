<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicContext;
use App\Services\Academics\AcademicReference;
use App\Services\ReportExport;
use App\Services\StudentRegister;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class LibraryController extends Controller
{
    private const GRANTS = ['books' => 'books', 'issues' => 'issue_return', 'students' => 'add_student', 'staff' => 'add_staff_member'];

    private const BOOK_FIELDS = ['book_title', 'book_no', 'isbn_no', 'subject', 'rack_no', 'publish', 'author', 'qty', 'perunitcost', 'postdate', 'description', 'available'];

    public function __construct(private AcademicContext $ctx, private AcademicReference $refs, private StudentRegister $register) {}

    private function ref(string $kind, int $id): string
    {
        return $this->refs->make('library-'.$kind, $id);
    }

    private function id(string $kind, mixed $ref): int
    {
        return $this->refs->resolve('library-'.$kind, $ref);
    }

    private function staff(): bool
    {
        return $this->ctx->policy->user()['portal'] === 'staff';
    }

    private function can(string $mode, string $action = 'view'): bool
    {
        return $this->staff() && isset(self::GRANTS[$mode]) && $this->ctx->policy->has(self::GRANTS[$mode].'.view') && $this->ctx->policy->has(self::GRANTS[$mode].'.'.$action);
    }

    private function requireGrant(string $mode, string $action = 'view'): void
    {
        abort_unless($this->can($mode, $action) || (! $this->staff() && $action === 'view' && in_array($mode, ['books', 'my-loans'], true) && $this->ctx->policy->has('library.view')), 403);
    }

    private function check(bool $ok, string $message): void
    {
        if (! $ok) {
            throw ValidationException::withMessages(['record' => $message]);
        }
    }

    private function books()
    {
        return DB::table('books as b')->select('b.*')->selectSub(DB::table('book_issues as i')->selectRaw('count(*)')->whereColumn('i.book_id', 'b.id')->where('i.is_returned', 0), 'issued');
    }

    private function bookRow(object $b): array
    {
        return array_intersect_key((array) $b, array_flip(self::BOOK_FIELDS)) + ['ref' => $this->ref('book', $b->id), 'issued' => (int) $b->issued, 'stock' => max(0, (int) $b->qty - (int) $b->issued)];
    }

    private function visibleStaff()
    {
        return DB::table('staff as s')->where('s.is_active', 1)->when(DB::table('sch_settings')->value('superadmin_restriction') === 'disabled' && ! $this->ctx->policy->has('*'), fn ($q) => $q->whereNotExists(fn ($r) => $r->selectRaw('1')->from('staff_roles as sr')->whereColumn('sr.staff_id', 's.id')->where('sr.role_id', 7)));
    }

    private function people(string $mode)
    {
        if ($mode === 'students') {
            return $this->register->enrolled()->leftJoin('libarary_members as m', fn ($j) => $j->on('m.member_id', '=', 's.id')->where('m.member_type', 'student'))
                ->select('s.id as person_id', 's.firstname as first', 's.middlename as middle', 's.lastname as last', 's.admission_no as number', 's.mobileno as phone', 's.guardian_phone', 's.father_name', 's.dob', 's.gender', 'p.class', 'p.section', 'e.class_id', 'e.section_id', 'm.id as membership', 'm.library_card_no');
        }

        return $this->visibleStaff()->leftJoin('libarary_members as m', fn ($j) => $j->on('m.member_id', '=', 's.id')->where('m.member_type', 'teacher'))
            ->select('s.id as person_id', 's.name as first', 's.surname as last', 's.employee_id as number', 's.contact_no as phone', 's.email', 's.dob', 's.gender', 'm.id as membership', 'm.library_card_no');
    }

    private function personRow(object $p, string $mode): array
    {
        return ['ref' => $this->ref($mode, $p->person_id), 'membership_ref' => $p->membership ? $this->ref('member', $p->membership) : null, 'name' => trim(implode(' ', array_filter([$p->first, $p->middle ?? null, $p->last]))), 'number' => $p->number, 'phone' => $p->phone, 'email' => $p->email ?? null, 'father' => $p->father_name ?? null, 'dob' => $p->dob ?? null, 'gender' => $p->gender, 'class' => $p->class ?? null, 'section' => $p->section ?? null, 'card' => $p->library_card_no, 'type' => $mode === 'students' ? 'Student' : 'Staff'];
    }

    private function member(mixed $ref): array
    {
        $id = $this->id('member', $ref);
        $m = DB::table('libarary_members')->where('id', $id)->firstOrFail();
        $mode = $m->member_type === 'student' ? 'students' : 'staff';
        abort_unless(in_array($m->member_type, ['student', 'teacher'], true), 404);
        $p = $this->people($mode)->where('m.id', $id)->firstOrFail();

        return $this->personRow($p, $mode) + ['internal' => $id];
    }

    private function loans(int $member)
    {
        return DB::table('book_issues as i')->join('books as b', 'b.id', '=', 'i.book_id')->where('i.member_id', $member)->select('i.id', 'i.issue_date', 'i.duereturn_date', 'i.return_date', 'i.is_returned', 'b.book_title', 'b.book_no', 'b.isbn_no')->orderByDesc('i.id');
    }

    private function loanRow(object $l): array
    {
        return ['ref' => $this->ref('loan', $l->id), 'book_title' => $l->book_title, 'book_no' => $l->book_no, 'isbn_no' => $l->isbn_no, 'issue_date' => $l->issue_date, 'due' => $l->duereturn_date, 'return_date' => $l->return_date, 'status' => $l->is_returned ? 'Returned' : ($l->duereturn_date && $l->duereturn_date < today()->toDateString() ? 'Overdue' : 'Issued')];
    }

    private function filterPeople($q, string $mode, array $v)
    {
        if (! empty($v['q'])) {
            $search = '%'.$v['q'].'%';
            $q->where(fn ($w) => $w->where($mode === 'students' ? 's.firstname' : 's.name', 'like', $search)->orWhere($mode === 'students' ? 's.lastname' : 's.surname', 'like', $search)->orWhere($mode === 'students' ? 's.admission_no' : 's.employee_id', 'like', $search)->orWhere('m.library_card_no', 'like', $search)->orWhere($mode === 'students' ? 's.mobileno' : 's.email', 'like', $search));
        }
        if ($mode === 'students') {
            if (! empty($v['class'])) {
                $q->where('e.class_id', $this->id('class', $v['class']));
            }
            if (! empty($v['section'])) {
                $q->where('e.section_id', $this->id('section', $v['section']));
            }
        }
        if (($v['state'] ?? '') === 'member') {
            $q->whereNotNull('m.id');
        }
        if (($v['state'] ?? '') === 'non-member') {
            $q->whereNull('m.id');
        }

        return $q;
    }

    public function index(Request $r, string $mode): JsonResponse
    {
        return response()->json($this->indexData($r, $mode));
    }

    private function indexData(Request $r, string $mode): array
    {
        $this->requireGrant($mode);
        $v = $r->validate(['q' => 'nullable|string|max:150', 'page' => 'nullable|integer|min:1|max:10000', 'class' => 'nullable|string', 'section' => 'nullable|string', 'state' => 'nullable|in:member,non-member', 'type' => 'nullable|in:students,staff']);
        $page = (int) ($v['page'] ?? 1);
        $size = 25;
        $options = [];
        $actions = [];
        $rows = [];
        $total = 0;
        if ($mode === 'books') {
            $q = $this->books();
            if (! empty($v['q'])) {
                $q->where(function ($w) use ($v) {
                    foreach (['book_title', 'book_no', 'isbn_no', 'subject', 'rack_no', 'author', 'publish', 'description'] as $field) {
                        $w->orWhere('b.'.$field, 'like', '%'.$v['q'].'%');
                    }
                });
            }
            $total = (clone $q)->count();
            $page = min($page, max(1, (int) ceil($total / $size)));
            $rows = $q->orderByDesc('b.id')->forPage($page, $size)->get()->map(fn ($b) => $this->bookRow($b))->all();
            $actions = array_values(array_filter(['add', 'edit', 'delete'], fn ($a) => $this->can('books', $a)));
        } elseif ($mode === 'my-loans') {
            $ids = DB::table('libarary_members')->where('member_type', 'student')->where('member_id', $this->ctx->policy->user()['selected_student_id'])->pluck('id');
            $all = collect();
            foreach ($ids as $id) {
                $all = $all->concat($this->loans($id)->get());
            }
            $all = $all->sortByDesc('id')->filter(fn ($x) => empty($v['q']) || stripos($x->book_title, $v['q']) !== false)->values();
            $total = $all->count();
            $page = min($page, max(1, (int) ceil($total / $size)));
            $rows = $all->forPage($page, $size)->map(fn ($l) => $this->loanRow($l))->values()->all();
        } else {
            $modes = $mode === 'issues' ? (empty($v['type']) ? ['students', 'staff'] : [$v['type']]) : [$mode];
            $queries = [];
            foreach ($modes as $type) {
                $q = $this->filterPeople($this->people($type), $type, $v);
                if ($mode === 'issues') {
                    $q->whereNotNull('m.id');
                }
                // Pick one matching enrollment per person before paging, including multi-class students.
                $q->selectRaw('ROW_NUMBER() OVER (PARTITION BY s.id ORDER BY '.($type === 'students' ? 'e.id' : 's.id').') as position');
                $scoped = DB::query()->fromSub($q, 'people')->where('position', 1);
                $count = (clone $scoped)->count();
                $queries[] = [$type, $scoped, $count];
                $total += $count;
            }
            $page = min($page, max(1, (int) ceil($total / $size)));
            $offset = ($page - 1) * $size;
            foreach ($queries as [$type,$q,$count]) {
                if ($offset >= $count) {
                    $offset -= $count;

                    continue;
                }
                $remaining = $size - count($rows);
                if ($remaining <= 0) {
                    break;
                }
                foreach ($q->orderBy('person_id')->offset($offset)->limit($remaining)->get() as $p) {
                    $rows[] = $this->personRow($p, $type);
                }
                $offset = 0;
            }
            if ($mode === 'students') {
                $options = $this->register->pairs()->select('cs.class_id', 'cs.section_id', 'c.class', 'sec.section')->get()->map(fn ($x) => ['class_ref' => $this->ref('class', $x->class_id), 'section_ref' => $this->ref('section', $x->section_id), 'class' => $x->class, 'section' => $x->section])->all();
            }
            $actions = $mode === 'issues' ? ['issue', 'return'] : ['enroll', 'surrender'];
        }

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'last_page' => max(1, (int) ceil($total / $size)), 'options' => $options, 'actions' => $actions, 'today' => today()->toDateString()];
    }

    private function bookValues(array $input): array
    {
        $v = Validator::make($input, ['book_title' => 'required|string|max:100', 'book_no' => 'nullable|string|max:50', 'isbn_no' => 'nullable|string|max:100', 'subject' => 'nullable|string|max:100', 'rack_no' => 'nullable|string|max:100', 'publish' => 'nullable|string|max:100', 'author' => 'nullable|string|max:100', 'qty' => 'nullable|integer|min:0|max:100000000', 'perunitcost' => 'nullable|numeric|min:0|max:99999999.99', 'postdate' => 'nullable|date_format:Y-m-d', 'description' => 'nullable|string|max:16000', 'available' => 'nullable|in:yes,no'])->validate();
        foreach (['book_no', 'isbn_no', 'rack_no'] as $field) {
            $v[$field] = $v[$field] ?? '';
        }

        return $v + ['qty' => 0, 'available' => 'yes'];
    }

    public function bookChange(Request $r): JsonResponse
    {
        $ref = $r->query('ref');
        $delete = $r->isMethod('DELETE');
        $this->requireGrant('books', $delete ? 'delete' : ($ref ? 'edit' : 'add'));
        $r->validate(['confirmed' => 'accepted']);
        abort_if($delete && ! $ref, 404);

        return response()->json(DB::transaction(function () use ($r, $ref, $delete) {
            $this->ctx->lock();
            $old = $ref ? $this->books()->where('b.id', $this->id('book', $ref))->firstOrFail() : null;
            if ($delete) {
                $this->check(! DB::table('book_issues')->where('book_id', $old->id)->exists(), 'Books with borrowing history cannot be deleted.');
                DB::table('books')->where('id', $old->id)->delete();
                $this->ctx->audit('delete', 'Library book', $old->id);

                return ['message' => 'Book deleted'];
            }
            $v = $this->bookValues($r->all());
            $this->check(! $old || (int) $v['qty'] >= (int) $old->issued, 'Quantity cannot be less than currently issued copies.');
            if ($old) {
                DB::table('books')->where('id', $old->id)->update($v);
                $id = $old->id;
            } else {
                $id = DB::table('books')->insertGetId($v);
            }
            $this->ctx->audit($old ? 'update' : 'create', 'Library book', $id);

            return ['message' => 'Book saved', 'ref' => $this->ref('book', $id)];
        }));
    }

    public function import(Request $r): JsonResponse
    {
        $this->requireGrant('books', 'add');
        $r->validate(['confirmed' => 'accepted', 'file' => 'required|file|max:2048|mimes:csv,txt']);
        $handle = fopen($r->file('file')->getRealPath(), 'r');
        $rows = [];
        try {
            $header = fgetcsv($handle, 0, ',', '"', '');
            $this->check(is_array($header), 'CSV must have a heading row.');
            $header = array_map(fn ($x) => trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $x)), $header);
            $this->check(in_array('book_title', $header, true) && count($header) === count(array_unique($header)) && ! array_diff($header, self::BOOK_FIELDS), 'CSV headings do not match the book template.');
            while (($line = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                if ($line === [null]) {
                    continue;
                }$this->check(count($line) === count($header) && count($rows) < 1000, 'CSV row length invalid or over 1000 rows.');
                $rows[] = $this->bookValues(array_map(fn ($x) => $x === '' ? null : $x, array_combine($header, $line)));
            }
        } finally {
            fclose($handle);
        }
        $this->check(count($rows) > 0, 'CSV has no book records.');

        return response()->json(DB::transaction(function () use ($rows) {
            $this->ctx->lock();
            foreach ($rows as $row) {
                $id = DB::table('books')->insertGetId($row);
                $this->ctx->audit('create', 'Library book import', $id);
            }

return ['message' => count($rows).' books imported'];
        }));
    }

    public function membership(Request $r, string $mode): JsonResponse
    {
        abort_unless(in_array($mode, ['students', 'staff'], true), 404);
        $this->requireGrant($mode);
        $r->validate(['confirmed' => 'accepted', 'card' => 'nullable|string|max:50']);
        $id = $this->id($mode, $r->query('ref'));
        $type = $mode === 'students' ? 'student' : 'teacher';

        return response()->json(DB::transaction(function () use ($r, $mode, $id, $type) {
            $this->ctx->lock();
            $this->people($mode)->where('s.id', $id)->firstOrFail();
            $old = DB::table('libarary_members')->where('member_type', $type)->where('member_id', $id)->first();
            if ($r->isMethod('DELETE')) {
                $this->check((bool) $old, 'Not a library member.');
                $this->check(! DB::table('book_issues')->where('member_id', $old->id)->exists(), 'Membership has borrowing history and cannot be surrendered.');
                DB::table('libarary_members')->where('id', $old->id)->delete();
                $this->ctx->audit('delete', 'Library member', $old->id);

                return ['message' => 'Library membership surrendered'];
            }
            $card = trim((string) $r->input('card'));
            $this->check(! $old, 'Already a library member.');
            $this->check($card === '' || ! DB::table('libarary_members')->where('library_card_no', $card)->exists(), 'Card number already exists.');
            $m = DB::table('libarary_members')->insertGetId(['member_type' => $type, 'member_id' => $id, 'library_card_no' => $card ?: null]);
            $this->ctx->audit('create', 'Library member', $m);

            return ['message' => 'Membership added', 'ref' => $this->ref('member', $m)];
        }));
    }

    public function detail(Request $r): JsonResponse
    {
        $this->requireGrant('issues');
        $m = $this->member($r->query('ref'));
        $id = $m['internal'];
        unset($m['internal']);
        $q = $this->books();
        if ($r->filled('q')) {
            $v = $r->validate(['q' => 'string|max:150']);
            $q->where(fn ($x) => $x->where('b.book_title', 'like', '%'.$v['q'].'%')->orWhere('b.book_no', 'like', '%'.$v['q'].'%')->orWhere('b.isbn_no', 'like', '%'.$v['q'].'%'));
        }

        return response()->json(['member' => $m, 'loans' => $this->loans($id)->limit(500)->get()->map(fn ($l) => $this->loanRow($l))->all(), 'books' => $q->orderBy('b.book_title')->limit(100)->get()->map(fn ($b) => $this->bookRow($b))->all()]);
    }

    public function issue(Request $r): JsonResponse
    {
        $this->requireGrant('issues');
        $v = $r->validate(['confirmed' => 'accepted', 'book_ref' => 'required|string', 'due' => 'required|date_format:Y-m-d|after_or_equal:today']);

        return response()->json(DB::transaction(function () use ($r, $v) {
            $this->ctx->lock();
            $m = $this->member($r->query('ref'));
            $b = $this->books()->where('b.id', $this->id('book', $v['book_ref']))->firstOrFail();
            $this->check((int) $b->qty > (int) $b->issued, 'No copies available.');
            $this->check(! DB::table('book_issues')->where('book_id', $b->id)->where('member_id', $m['internal'])->where('is_returned', 0)->exists(), 'Member already has this book.');
            $id = DB::table('book_issues')->insertGetId(['book_id' => $b->id, 'member_id' => $m['internal'], 'duereturn_date' => $v['due'], 'issue_date' => today()->toDateString(), 'is_returned' => 0]);
            $this->ctx->audit('create', 'Library loan', $id);

            return ['message' => 'Book issued', 'ref' => $this->ref('loan', $id)];
        }));
    }

    public function returnBook(Request $r): JsonResponse
    {
        $this->requireGrant('issues');
        $v = $r->validate(['confirmed' => 'accepted', 'member_ref' => 'required|string', 'date' => 'required|date_format:Y-m-d|before_or_equal:today']);

        return response()->json(DB::transaction(function () use ($r, $v) {
            $this->ctx->lock();
            $m = $this->member($v['member_ref']);
            $id = $this->id('loan', $r->query('ref'));
            $loan = DB::table('book_issues')->where('id', $id)->where('member_id', $m['internal'])->firstOrFail();
            $this->check(! $loan->is_returned,'Book already returned.');
            $this->check(! $loan->issue_date || $v['date'] >= $loan->issue_date,'Return cannot precede issue date.');
            DB::table('book_issues')->where('id',$id)->update(['is_returned' => 1, 'return_date' => $v['date']]);
            $this->ctx->audit('update','Library loan returned',$id);

            return ['message' => 'Book returned'];
        }));
    }

    public function export(Request $r,string $mode,string $format,ReportExport $export)
    {
        $d = $this->indexData($r,$mode);
        $rows = array_map(fn ($x) => array_filter($x,fn ($key) => $key !== 'ref' && ! str_ends_with($key,'_ref'),ARRAY_FILTER_USE_KEY),$d['rows']);

        return $export->download('library-'.$mode,$format,['rows' => $rows],[]);
    }
}
