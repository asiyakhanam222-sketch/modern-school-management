<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicContext;
use App\Services\Academics\AcademicReference;
use App\Services\ReportExport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class InventoryController extends Controller
{
    private const MODULES = ['issues' => ['item_issue', 'issue_item'], 'stock' => ['item_stock', 'item_stock'], 'items' => ['item', 'item'], 'categories' => ['item_category', 'item_category'], 'stores' => ['item_store', 'store'], 'suppliers' => ['item_supplier', 'supplier']];

    public function __construct(private AcademicContext $ctx, private AcademicReference $refs) {}

    private function ref(string $kind, int $id): string
    {
        return $this->refs->make('inventory-'.$kind, $id);
    }

    private function id(string $kind, mixed $ref): int
    {
        return $this->refs->resolve('inventory-'.$kind, $ref);
    }

    private function can(string $mode, string $action = 'view'): bool
    {
        return isset(self::MODULES[$mode]) && $this->ctx->policy->user()['portal'] === 'staff' && $this->ctx->policy->has(self::MODULES[$mode][1].'.view') && $this->ctx->policy->has(self::MODULES[$mode][1].'.'.$action);
    }

    private function grant(string $mode, string $action = 'view'): void
    {
        abort_unless($this->can($mode, $action), 403);
    }

    private function check(bool $ok, string $message): void
    {
        if (! $ok) {
            throw ValidationException::withMessages(['record' => $message]);
        }
    }

    private function stock(int $id): int
    {
        return (int) DB::table('item_stock')->where('item_id', $id)->sum('quantity');
    }

    private function issued(int $id): int
    {
        return (int) DB::table('item_issue')->where('item_id', $id)->where('is_returned', 1)->sum('quantity');
    }

    private function itemQuery()
    {
        return DB::table('item as x')->leftJoin('item_category as c', 'c.id', '=', 'x.item_category_id')->select('x.*', 'c.item_category as category')
            ->selectSub(DB::table('item_stock as s')->selectRaw('coalesce(sum(s.quantity),0)')->whereColumn('s.item_id', 'x.id'), 'added')
            ->selectSub(DB::table('item_issue as i')->selectRaw('coalesce(sum(i.quantity),0)')->whereColumn('i.item_id', 'x.id')->where('i.is_returned', 1), 'issued');
    }

    private function staff()
    {
        return DB::table('staff as s')->where('s.is_active', 1)->when(DB::table('sch_settings')->value('superadmin_restriction') === 'disabled' && ! $this->ctx->policy->has('*'), fn ($q) => $q->whereNotExists(fn ($j) => $j->selectRaw('1')->from('staff_roles as sr')->whereColumn('sr.staff_id', 's.id')->where('sr.role_id', 7)));
    }

    private function rowsQuery(string $mode)
    {
        if ($mode === 'items') {
            return $this->itemQuery();
        }
        if ($mode === 'stock') {
            return DB::table('item_stock as x')->leftJoin('item as i', 'i.id', '=', 'x.item_id')->leftJoin('item_category as c', 'c.id', '=', 'i.item_category_id')->leftJoin('item_supplier as p', 'p.id', '=', 'x.supplier_id')->leftJoin('item_store as t', 't.id', '=', 'x.store_id')->select('x.*', 'i.name as item', 'i.unit', 'i.item_category_id', 'c.item_category as category', 'p.item_supplier as supplier', 't.item_store as store');
        }
        if ($mode === 'issues') {
            $q = DB::table('item_issue as x')->leftJoin('item as i', 'i.id', '=', 'x.item_id')->leftJoin('item_category as c', 'c.id', '=', 'x.item_category_id')->leftJoin('staff as t', 't.id', '=', 'x.issue_to')->leftJoin('staff as b', 'b.id', '=', 'x.issue_by')->select('x.*', 'i.name as item', 'i.unit', 'c.item_category as category', 't.name as to_first', 't.surname as to_last', 't.employee_id as to_number', 'b.name as by_first', 'b.surname as by_last', 'b.employee_id as by_number');
            if (DB::table('sch_settings')->value('superadmin_restriction') === 'disabled' && ! $this->ctx->policy->has('*')) {
                $q->whereNotExists(fn ($r) => $r->selectRaw('1')->from('staff_roles as sr')->where('sr.role_id', 7)->where(fn ($w) => $w->whereColumn('sr.staff_id', 'x.issue_to')->orWhereColumn('sr.staff_id', 'x.issue_by')));
            }

            return $q;
        }

        return DB::table(self::MODULES[$mode][0].' as x')->select('x.*');
    }

    private function row(string $mode, object $x): array
    {
        $ref = ['ref' => $this->ref($mode, $x->id)];
        $get = fn ($kind, $id) => $id ? $this->ref($kind, (int) $id) : null;

        return $ref + match ($mode) {
            'categories' => ['name' => $x->item_category, 'description' => $x->description],
            'stores' => ['name' => $x->item_store, 'code' => $x->code, 'description' => $x->description],
            'suppliers' => ['name' => $x->item_supplier, 'phone' => $x->phone, 'email' => $x->email, 'address' => $x->address, 'contact_person_name' => $x->contact_person_name, 'contact_person_phone' => $x->contact_person_phone, 'contact_person_email' => $x->contact_person_email, 'description' => $x->description],
            'items' => ['name' => $x->name, 'category' => $x->category, 'category_ref' => $get('categories', $x->item_category_id), 'unit' => $x->unit, 'description' => $x->description, 'stock' => (int) $x->added, 'issued' => (int) $x->issued, 'available' => (int) $x->added - (int) $x->issued, 'attachment' => (bool) $x->item_photo],
            'stock' => ['item' => $x->item, 'item_ref' => $get('items', $x->item_id), 'category' => $x->category, 'category_ref' => $get('categories', $x->item_category_id), 'supplier' => $x->supplier, 'supplier_ref' => $get('suppliers', $x->supplier_id), 'store' => $x->store, 'store_ref' => $get('stores', $x->store_id), 'unit' => $x->unit, 'symbol' => (int) $x->quantity < 0 ? '-' : '+', 'quantity' => abs((int) $x->quantity), 'signed_quantity' => (int) $x->quantity, 'purchase_price' => (string) $x->purchase_price, 'date' => $x->date, 'description' => $x->description, 'attachment' => (bool) $x->attachment],
            'issues' => ['item' => $x->item, 'item_ref' => $get('items', $x->item_id), 'category' => $x->category, 'category_ref' => $get('categories', $x->item_category_id), 'role_ref' => ctype_digit((string) $x->issue_type) ? $get('role', $x->issue_type) : null, 'issue_to_ref' => $get('staff', $x->issue_to), 'issue_by_ref' => $get('staff', $x->issue_by), 'issue_to' => trim($x->to_first.' '.$x->to_last).' ('.$x->to_number.')', 'issue_by' => trim($x->by_first.' '.$x->by_last).' ('.$x->by_number.')', 'issue_date' => $x->issue_date, 'return_date' => $x->return_date === '0000-00-00' ? null : $x->return_date, 'quantity' => (int) $x->quantity, 'unit' => $x->unit, 'note' => $x->note, 'status' => (int) $x->is_returned === 1 ? 'Issued' : 'Returned'],
        };
    }

    private function options(string $mode): array
    {
        $out = [];
        if (in_array($mode, ['items', 'stock', 'issues'], true)) {
            $out['categories'] = DB::table('item_category')->orderBy('item_category')->get(['id', 'item_category'])->map(fn ($x) => ['ref' => $this->ref('categories', $x->id), 'name' => $x->item_category])->all();
            if ($mode !== 'items') {
                $out['items'] = $this->itemQuery()->orderBy('x.name')->get()->map(fn ($x) => ['ref' => $this->ref('items', $x->id), 'name' => $x->name, 'category_ref' => $x->item_category_id ? $this->ref('categories', $x->item_category_id) : null, 'unit' => $x->unit, 'available' => (int) $x->added - (int) $x->issued])->all();
            }
        }
        if ($mode === 'stock') {
            foreach (['suppliers' => ['item_supplier', 'item_supplier'], 'stores' => ['item_store', 'item_store']] as $kind => [$table,$label]) {
                $out[$kind] = DB::table($table)->orderBy($label)->get(['id', $label])->map(fn ($x) => ['ref' => $this->ref($kind, $x->id), 'name' => $x->$label])->all();
            }
        }
        if ($mode === 'issues') {
            $staff = $this->staff()->get(['s.id', 's.name', 's.surname', 's.employee_id']);
            $roles = DB::table('staff_roles')->whereIn('staff_id', $staff->pluck('id'))->where('is_active', 1)->get()->groupBy('staff_id');
            $out['staff'] = $staff->map(fn ($x) => ['ref' => $this->ref('staff', $x->id), 'name' => trim($x->name.' '.$x->surname).' ('.$x->employee_id.')', 'roles' => ($roles->get($x->id) ?? collect())->map(fn ($r) => $this->ref('role', $r->role_id))->values()->all()])->all();
            $out['roles'] = DB::table('roles')->whereIn('id', $roles->flatten(1)->pluck('role_id'))->orderBy('name')->get(['id', 'name'])->map(fn ($x) => ['ref' => $this->ref('role', $x->id), 'name' => $x->name])->all();
        }

        return $out;
    }

    public function index(Request $r, string $mode): JsonResponse
    {
        return response()->json($this->indexData($r, $mode));
    }

    private function indexData(Request $r, string $mode): array
    {
        $this->grant($mode);
        $v = $r->validate(['q' => 'nullable|string|max:150', 'category' => 'nullable|string', 'state' => 'nullable|in:issued,returned', 'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from', 'page' => 'nullable|integer|min:1|max:10000']);
        $q = $this->rowsQuery($mode);
        $columns = match ($mode) {
            'items' => ['x.name', 'x.description', 'c.item_category'],'stock' => ['i.name', 'c.item_category', 'p.item_supplier', 't.item_store', 'x.description'],'issues' => ['i.name', 'c.item_category', 't.name', 'b.name', 'x.note', 't.employee_id'],'categories' => ['x.item_category', 'x.description'],'stores' => ['x.item_store', 'x.code', 'x.description'],'suppliers' => ['x.item_supplier', 'x.contact_person_name', 'x.phone', 'x.email', 'x.address']
        };
        if (! empty($v['q'])) {
            $q->where(function ($w) use ($columns, $v) {
                foreach ($columns as $column) {
                    $w->orWhere($column, 'like', '%'.$v['q'].'%');
                }
            });
        }
        if (! empty($v['category']) && in_array($mode, ['items', 'stock', 'issues'], true)) {
            $q->where($mode === 'stock' ? 'i.item_category_id' : 'x.item_category_id', $this->id('categories', $v['category']));
        }
        if ($mode === 'issues' && ! empty($v['state'])) {
            $q->where('x.is_returned', $v['state'] === 'issued' ? 1 : 0);
        }
        if (in_array($mode, ['stock', 'issues'], true)) {
            if (! empty($v['from'])) {
                $q->where($mode === 'stock' ? 'x.date' : 'x.issue_date', '>=', $v['from']);
            }if (! empty($v['to'])) {
                $q->where($mode === 'stock' ? 'x.date' : 'x.issue_date', '<=', $v['to']);
            }
        }
        $total = (clone $q)->count();
        $last = max(1, (int) ceil($total / 25));
        $page = min($last, $v['page'] ?? 1);
        $rows = $q->orderByDesc('x.id')->forPage($page, 25)->get()->map(fn ($x) => $this->row($mode, $x))->all();

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'last_page' => $last, 'today' => today()->toDateString(), 'actions' => array_values(array_filter(['add', 'edit', 'delete'], fn ($a) => $this->can($mode, $a))), 'workflow' => array_combine(array_keys(self::MODULES), array_map(fn ($m) => $this->can($m, 'add'), array_keys(self::MODULES))), 'issuer_ref' => $this->ref('staff', (int) request()->user()->staff_id), 'options' => $this->options($mode)];
    }

    private function foreign(string $kind, mixed $ref, bool $required = true): ?int
    {
        if (! $ref && ! $required) {
            return null;
        }
        $id = $this->id($kind, $ref);
        DB::table(self::MODULES[$kind][0])->where('id', $id)->firstOrFail();

        return $id;
    }

    private function ensureStock(int $item, int $delta): void
    {
        $this->check($this->stock($item) + $delta >= $this->issued($item), 'Available inventory would become negative.');
    }

    private function values(Request $r, string $mode, ?object $old): array
    {
        $text = 'nullable|string|max:255';
        $desc = 'nullable|string|max:16000';
        $name = 'required|string|max:255';
        if ($mode === 'categories') {
            $v = $r->validate(['name' => $name, 'description' => $text]);

            return ['item_category' => $v['name'], 'description' => $v['description'] ?? ''];
        }
        if ($mode === 'stores') {
            $v = $r->validate(['name' => $name, 'code' => $text, 'description' => $desc]);

            return ['item_store' => $v['name'], 'code' => $v['code'] ?? '', 'description' => $v['description'] ?? ''];
        }
        if ($mode === 'suppliers') {
            $v = $r->validate(['name' => $name, 'phone' => 'nullable|string|digits:10', 'email' => 'nullable|email|max:255', 'address' => $text, 'contact_person_name' => 'nullable|string|max:255|regex:/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u', 'contact_person_phone' => 'nullable|string|digits:10', 'contact_person_email' => 'nullable|email|max:255', 'description' => $desc]);
            $data = ['item_supplier' => $v['name']];
            foreach (['phone', 'email', 'address', 'contact_person_name', 'contact_person_phone', 'contact_person_email', 'description'] as $k) {
                $data[$k] = $v[$k] ?? '';
            }

return $data;
        }
        if ($mode === 'items') {
            $v = $r->validate(['name' => $name, 'category_ref' => 'required|string', 'unit' => 'required|string|max:100', 'description' => $desc, 'file' => 'nullable|image|mimes:jpg,jpeg,png,webp,gif|max:5120']);
            $category = $this->foreign('categories', $v['category_ref']);
            if ($old && $old->item_category_id != $category) {
                $this->check(! DB::table('item_issue')->where('item_id', $old->id)->exists() && ! DB::table('item_stock')->where('item_id', $old->id)->exists(), 'Items with stock or issue history cannot change category.');
            }
            $data = ['name' => $v['name'], 'item_category_id' => $category, 'unit' => $v['unit'], 'description' => $v['description'] ?? ''];
            if (! $old) {
                $data['quantity'] = 0;
            }

return $data;
        }
        if ($mode === 'stock') {
            $v = $r->validate(['category_ref' => 'required|string', 'item_ref' => 'required|string', 'supplier_ref' => 'nullable|string', 'store_ref' => 'nullable|string', 'symbol' => 'required|in:+,-', 'quantity' => 'required|integer|min:1|max:100000000', 'purchase_price' => 'required|numeric|min:0|max:99999999.99', 'date' => 'required|date_format:Y-m-d', 'description' => $desc, 'file' => 'nullable|file|mimes:pdf,jpg,jpeg,png,webp,gif,doc,docx,xls,xlsx,txt,csv|max:10240']);
            $category = $this->foreign('categories', $v['category_ref']);
            $item = $this->foreign('items', $v['item_ref']);
            $this->check((int) DB::table('item')->where('id', $item)->value('item_category_id') === $category, 'Item does not belong to the selected category.');
            $quantity = (int) $v['quantity'] * ($v['symbol'] === '-' ? -1 : 1);
            if ($old && $old->item_id != $item) {
                $this->ensureStock($old->item_id, -(int) $old->quantity);
                $this->ensureStock($item, $quantity);
            } else {
                $this->ensureStock($item, $quantity - ($old ? (int) $old->quantity : 0));
            }

            return ['item_id' => $item, 'supplier_id' => $this->foreign('suppliers', $v['supplier_ref'] ?? null, false), 'store_id' => $this->foreign('stores', $v['store_ref'] ?? null, false), 'symbol' => $v['symbol'], 'quantity' => $quantity, 'purchase_price' => $v['purchase_price'], 'date' => $v['date'], 'description' => $v['description'] ?? ''];
        }
        $v = $r->validate(['category_ref' => 'required|string', 'item_ref' => 'required|string', 'role_ref' => 'required|string', 'issue_to_ref' => 'required|string', 'issue_by_ref' => 'required|string', 'issue_date' => 'required|date_format:Y-m-d', 'return_date' => 'nullable|date_format:Y-m-d|after_or_equal:issue_date', 'quantity' => 'required|integer|min:1|max:100000000', 'note' => $desc]);
        $category = $this->foreign('categories', $v['category_ref']);
        $item = $this->foreign('items', $v['item_ref']);
        $this->check((int) DB::table('item')->where('id', $item)->value('item_category_id') === $category, 'Item does not belong to the selected category.');
        $role = $this->id('role', $v['role_ref']);
        $to = $this->id('staff', $v['issue_to_ref']);
        $by = $this->id('staff', $v['issue_by_ref']);
        $this->staff()->where('s.id', $to)->firstOrFail();
        $this->staff()->where('s.id', $by)->firstOrFail();
        $this->check(DB::table('staff_roles')->where('staff_id', $to)->where('role_id', $role)->where('is_active', 1)->exists(), 'Recipient does not belong to the selected role.');
        $available = $this->stock($item) - $this->issued($item) + ($old && $old->item_id == $item ? (int) $old->quantity : 0);
        $this->check((int) $v['quantity'] <= $available, 'Requested quantity is not available. Add stock before issuing or reduce the quantity.');

        return ['issue_type' => (string) $role, 'issue_to' => $to, 'issue_by' => $by, 'issue_date' => $v['issue_date'], 'return_date' => $v['return_date'] ?? null, 'item_id' => $item, 'item_category_id' => $category, 'quantity' => $v['quantity'], 'note' => $v['note'] ?? '', 'is_returned' => 1];
    }

    private function deleteGuard(string $mode, object $old): void
    {
        $id = $old->id;
        if ($mode === 'stock') {
            $this->ensureStock($old->item_id, -(int) $old->quantity);
        }
        if ($mode === 'issues') {
            $this->check((int) $old->is_returned === 1, 'Returned issue history is retained.');
        }
        $dependencies = match ($mode) {
            'categories' => [['item', 'item_category_id'], ['item_issue', 'item_category_id']],'items' => [['item_stock', 'item_id'], ['item_issue', 'item_id']],'stores' => [['item', 'item_store_id'], ['item_stock', 'store_id']],'suppliers' => [['item', 'item_supplier_id'], ['item_stock', 'supplier_id']],default => []
        };
        foreach ($dependencies as [$table,$column]) {
            $this->check(! DB::table($table)->where($column, $id)->exists(), 'This record is in use and cannot be deleted.');
        }
    }

    public function change(Request $r, string $mode): JsonResponse
    {
        $ref = $r->query('ref');
        $delete = $r->isMethod('DELETE');
        $this->grant($mode, $delete ? 'delete' : ($ref ? 'edit' : 'add'));
        $r->validate(['confirmed' => 'accepted']);
        abort_if($delete && ! $ref, 404);
        $newFile = null;
        try {
            return response()->json(DB::transaction(function () use ($mode, $r, $ref, $delete, &$newFile) {
                $this->ctx->lock();
                $table = self::MODULES[$mode][0];
                $old = $ref ? $this->rowsQuery($mode)->where('x.id', $this->id($mode, $ref))->firstOrFail() : null;
                if ($delete) {
                    $this->deleteGuard($mode, $old);
                    DB::table($table)->where('id', $old->id)->delete();
                    $this->ctx->audit('delete', 'Inventory '.$mode, $old->id);

                    return ['message' => 'Record deleted'];
                }
                if ($old && $mode === 'issues') {
                    $this->check((int) $old->is_returned === 1, 'Returned issue history is retained.');
                }
                $data = $this->values($r, $mode, $old);
                if (in_array($mode, ['categories', 'stores', 'suppliers', 'items'], true)) {
                    $key = match ($mode) {
                        'categories' => 'item_category','stores' => 'item_store','suppliers' => 'item_supplier',default => 'name'
                    };
                    $this->check(! DB::table($table)->where($key, $data[$key])->when($mode === 'items', fn ($q) => $q->where('item_category_id', $data['item_category_id']))->when($old, fn ($q) => $q->where('id', '!=', $old->id))->exists(), 'Name already exists.');
                }
                if (in_array($mode, ['stock', 'items'], true) && $r->hasFile('file')) {
                    $newFile = $r->file('file')->store('inventory', 'local');
                    $this->check(is_string($newFile), 'Attachment could not be stored.');
                    $data[$mode === 'items' ? 'item_photo' : 'attachment'] = $newFile;
                }
                if ($old) {
                    DB::table($table)->where('id', $old->id)->update($data);
                    $id = $old->id;
                } else {
                    $id = DB::table($table)->insertGetId($data);
                }
                $this->ctx->audit($old ? 'update' : 'create', 'Inventory '.$mode, $id);

                return ['message' => $mode === 'issues' ? 'Item issued / updated' : 'Record saved', 'ref' => $this->ref($mode, $id)];
            }));
        } catch (\Throwable $e) {
            if ($newFile) {
                Storage::disk('local')->delete($newFile);
            }throw $e;
        }
    }

    public function returnItem(Request $r): JsonResponse
    {
        $this->grant('issues', 'edit');
        $r->validate(['confirmed' => 'accepted']);

        return response()->json(DB::transaction(function () use ($r) {
            $this->ctx->lock();
            $x = $this->rowsQuery('issues')->where('x.id', $this->id('issues', $r->query('ref')))->firstOrFail();
            $this->check((int) $x->is_returned === 1, 'Item already returned.');
            $this->check(! $x->issue_date || $x->issue_date <= today()->toDateString(), 'Return cannot precede issue date.');
            DB::table('item_issue')->where('id', $x->id)->update(['is_returned' => 0, 'return_date' => today()->toDateString()]);
            $this->ctx->audit('update', 'Inventory return', $x->id);

            return ['message' => 'Item returned'];
        }));
    }

    public function file(Request $r, string $mode)
    {
        abort_unless(in_array($mode, ['stock', 'items'], true), 404);
        $this->grant($mode);
        $x = $this->rowsQuery($mode)->where('x.id',$this->id($mode,$r->query('ref')))->firstOrFail();
        $file = $mode === 'stock' ? $x->attachment : $x->item_photo;
        abort_unless(is_string($file) && preg_match('~^inventory/[A-Za-z0-9_.-]+$~D',$file) && Storage::disk('local')->exists($file),404,'Attachment unavailable. Legacy files must be imported separately.');

        return Storage::disk('local')->download($file);
    }

    public function export(Request $r,string $mode,string $format,ReportExport $export)
    {
        $d = $this->indexData($r,$mode);
        $rows = array_map(fn ($x) => array_filter($x,fn ($key) => $key !== 'ref' && ! str_ends_with($key,'_ref') && $key !== 'attachment',ARRAY_FILTER_USE_KEY),$d['rows']);

        return $export->download('inventory-'.$mode,$format,['rows' => $rows],[]);
    }
}
