<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicContext;
use App\Services\Academics\AcademicReference;
use App\Services\ReportExport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class HostelController extends Controller
{
    private const MODES = [
        'rooms' => ['hostel_rooms', 'hostel_rooms', 'room_no'],
        'types' => ['room_types', 'room_type', 'room_type'],
        'hostels' => ['hostel', 'hostel', 'hostel_name'],
    ];

    public function __construct(private AcademicContext $ctx, private AcademicReference $refs) {}

    private function ref(string $kind, int $id): string
    {
        return $this->refs->make('hostel-'.$kind, $id);
    }

    private function id(string $kind, mixed $ref): int
    {
        return $this->refs->resolve('hostel-'.$kind, $ref);
    }

    private function can(string $kind, string $action = 'view'): bool
    {
        return isset(self::MODES[$kind]) && $this->ctx->policy->user()['portal'] === 'staff'
            && $this->ctx->policy->has(self::MODES[$kind][1].'.view') && $this->ctx->policy->has(self::MODES[$kind][1].'.'.$action);
    }

    private function check(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['record' => $message]);
        }
    }

    private function query(string $kind)
    {
        $q = DB::table(self::MODES[$kind][0].' as x')->select('x.*');
        if ($kind === 'rooms') {
            $q->leftJoin('hostel as h', 'h.id', '=', 'x.hostel_id')->leftJoin('room_types as t', 't.id', '=', 'x.room_type_id')->addSelect('h.hostel_name', 't.room_type');
        }

        return $q;
    }

    private function occupants()
    {
        $room = 'case when e.session_id = '.(int) $this->ctx->standard().' then coalesce(e.hostel_room_id,s.hostel_room_id) else e.hostel_room_id end';

        return DB::table('student_session as e')->join('students as s', 's.id', '=', 'e.student_id')
            ->join('hostel_rooms as hr', fn ($j) => $j->whereRaw('hr.id = '.$room))
            ->where('e.is_leave', 0)->where('s.is_active', 'yes');
    }

    private function peak(string $column, int $id): int
    {
        return (int) ($this->occupants()->where($column, $id)->selectRaw('count(distinct s.id) as occupied')->groupBy('e.session_id')->get()->max('occupied') ?? 0);
    }

    private function linked(int $id): bool
    {
        return DB::table('students')->where('hostel_room_id', $id)->exists() || DB::table('student_session')->where('hostel_room_id', $id)->exists();
    }

    private function row(string $kind, object $x): array
    {
        return ['ref' => $this->ref($kind, $x->id), 'description' => $x->description] + match ($kind) {
            'rooms' => ['name' => $x->room_no, 'hostel' => $x->hostel_name, 'room_type' => $x->room_type, 'hostel_ref' => $x->hostel_id ? $this->ref('hostels', $x->hostel_id) : null, 'type_ref' => $x->room_type_id ? $this->ref('types', $x->room_type_id) : null, 'beds' => (int) $x->no_of_bed, 'cost' => (string) $x->cost_per_bed],
            'types' => ['name' => $x->room_type],
            'hostels' => ['name' => $x->hostel_name, 'type' => $x->type, 'address' => $x->address, 'intake' => $x->intake],
        };
    }

    public function index(Request $r, string $kind): JsonResponse
    {
        return response()->json($this->indexData($r, $kind));
    }

    private function indexData(Request $r, string $kind): array
    {
        abort_unless($this->can($kind), 403);
        $v = $r->validate(['q' => 'nullable|string|max:150', 'hostel' => 'nullable|string', 'type' => 'nullable|string', 'page' => 'nullable|integer|min:1|max:10000']);
        $q = $this->query($kind);
        $cols = match ($kind) {
            'rooms' => ['x.room_no', 'h.hostel_name', 't.room_type', 'x.description'],'hostels' => ['x.hostel_name', 'x.type', 'x.address', 'x.description'],'types' => ['x.room_type', 'x.description']
        };
        if (! empty($v['q'])) {
            $q->where(function ($w) use ($cols, $v) {
                foreach ($cols as $c) {
                    $w->orWhere($c, 'like', '%'.$v['q'].'%');
                }
            });
        }
        if ($kind === 'rooms') {
            if (! empty($v['hostel'])) {
                $q->where('x.hostel_id', $this->id('hostels', $v['hostel']));
            }
            if (! empty($v['type'])) {
                $q->where('x.room_type_id', $this->id('types', $v['type']));
            }
        }
        $total = (clone $q)->count();
        $last = max(1, (int) ceil($total / 25));
        $page = min($last, $v['page'] ?? 1);
        $rows = $q->orderByDesc('x.id')->forPage($page, 25)->get()->map(fn ($x) => $this->row($kind, $x))->all();
        $options = [];
        if ($kind === 'rooms') {
            foreach (['hostels', 'types'] as $k) {
                [$table,,$label] = self::MODES[$k];
                $options[$k] = DB::table($table)->orderBy($label)->get(['id', $label])->map(fn ($x) => ['ref' => $this->ref($k, $x->id), 'name' => $x->$label])->all();
            }
        }

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'last_page' => $last, 'actions' => array_values(array_filter(['add', 'edit', 'delete'], fn ($a) => $this->can($kind, $a))), 'workflow' => array_combine(array_keys(self::MODES), array_map(fn ($k) => $this->can($k, 'add'), array_keys(self::MODES))), 'options' => $options];
    }

    public function change(Request $r, string $kind): JsonResponse
    {
        $ref = $r->query('ref');
        $delete = $r->isMethod('DELETE');
        abort_unless($this->can($kind, $delete ? 'delete' : ($ref ? 'edit' : 'add')), 403);
        $r->validate(['confirmed' => 'accepted']);
        abort_if($delete && ! $ref, 404);

        return response()->json(DB::transaction(function () use ($r, $kind, $ref, $delete) {
            $this->ctx->lock();
            [$table,,$label] = self::MODES[$kind];
            $old = $ref ? DB::table($table)->where('id', $this->id($kind, $ref))->firstOrFail() : null;
            if ($delete) {
                if ($kind === 'rooms') {
                    $this->check(! $this->linked($old->id), 'This room has student assignment history and cannot be deleted.');
                } else {
                    $this->check(! DB::table('hostel_rooms')->where($kind === 'hostels' ? 'hostel_id' : 'room_type_id', $old->id)->exists(), 'This record is used by a hostel room.');
                }
                DB::table($table)->where('id', $old->id)->delete();
                $this->ctx->audit('delete', 'Hostel '.$kind, $old->id);

                return ['message' => 'Record deleted'];
            }
            $v = $r->validate(['name' => 'required|string|max:'.($kind === 'hostels' ? 100 : 200), 'description' => 'nullable|string|max:16000'] + match ($kind) {
                'rooms' => ['hostel_ref' => 'required|string', 'type_ref' => 'required|string', 'beds' => 'required|integer|min:1|max:1000000', 'cost' => 'required|numeric|min:0|max:99999999.99'],
                'hostels' => ['type' => 'required|in:Girls,Boys,Combine', 'address' => 'nullable|string|max:16000', 'intake' => 'nullable|integer|min:0|max:1000000'],
                'types' => [],
            });
            $data = [$label => $v['name'], 'description' => $v['description'] ?? '', 'updated_at' => now()];
            if ($kind === 'rooms') {
                $hostel = $this->id('hostels', $v['hostel_ref']);
                $type = $this->id('types', $v['type_ref']);
                DB::table('hostel')->where('id', $hostel)->firstOrFail();
                DB::table('room_types')->where('id', $type)->firstOrFail();
                if ($old) {
                    $this->check((int) $old->hostel_id === $hostel || ! $this->linked($old->id), 'Assigned rooms cannot be moved to a different hostel.');
                    $this->check((int) $v['beds'] >= $this->peak('hr.id', $old->id), 'Bed capacity cannot be lower than recorded occupancy.');
                }
                $data += ['hostel_id' => $hostel, 'room_type_id' => $type, 'no_of_bed' => $v['beds'], 'cost_per_bed' => $v['cost']];
            } elseif ($kind === 'hostels') {
                $intake = $v['intake'] ?? null;
                if ($old && $intake > 0) {
                    $this->check($intake >= $this->peak('hr.hostel_id', $old->id), 'Intake cannot be lower than recorded occupancy.');
                }
                $data += ['type' => $v['type'], 'address' => $v['address'] ?? '', 'intake' => $intake];
            }
            $this->check(! DB::table($table)->where($label, $v['name'])->when($kind === 'rooms', fn ($q) => $q->where('hostel_id', $data['hostel_id']))->when($old, fn ($q) => $q->where('id', '!=', $old->id))->exists(), 'This name already exists.');
            if ($old) {
                DB::table($table)->where('id', $old->id)->update($data);
                $id = $old->id;
            } else {
                $id = DB::table($table)->insertGetId($data + ['created_at' => now()]);
            }
            $this->ctx->audit($old ? 'update' : 'create', 'Hostel '.$kind, $id);

            return ['message' => 'Record saved', 'ref' => $this->ref($kind, $id)];
        }));
    }

    public function export(Request $r, string $kind, string $format, ReportExport $export)
    {
        $d = $this->indexData($r, $kind);
        $rows = array_map(fn ($x) => array_filter($x,fn ($key) => $key !== 'ref' && ! str_ends_with($key,'_ref'),ARRAY_FILTER_USE_KEY), $d['rows']);

        return $export->download('hostel-'.$kind,$format,['rows' => $rows],[]);
    }
}
