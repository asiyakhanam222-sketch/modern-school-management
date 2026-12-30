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

class TransportController extends Controller
{
    private const GRANTS = ['fees' => 'transport_fees_master', 'pickups' => 'pickup_point', 'routes' => 'routes', 'vehicles' => 'vehicle', 'assign' => 'assign_vehicle', 'stops' => 'route_pickup_point', 'students' => 'student_transport_fees'];

    private const TABLES = ['routes' => 'transport_route', 'vehicles' => 'vehicles', 'pickups' => 'pickup_point'];

    public function __construct(private AcademicContext $ctx, private AcademicReference $refs) {}

    private function ref(string $kind, int $id): string
    {
        return $this->refs->make('transport-'.$kind, $id);
    }

    private function id(string $kind, mixed $ref): int
    {
        return $this->refs->resolve('transport-'.$kind, $ref);
    }

    private function can(string $kind, string $action = 'view'): bool
    {
        return isset(self::GRANTS[$kind]) && $this->ctx->policy->user()['portal'] === 'staff' && $this->ctx->policy->has(self::GRANTS[$kind].'.view') && $this->ctx->policy->has(self::GRANTS[$kind].'.'.$action) && ($action === 'view' || ! $this->ctx->restricted());
    }

    private function grant(string $kind, string $action = 'view'): void
    {
        abort_unless($this->can($kind, $action), 403);
    }

    private function check(bool $ok, string $message): void
    {
        if (! $ok) {
            throw ValidationException::withMessages(['record' => $message]);
        }
    }

    private function existing(string $kind, mixed $ref): int
    {
        $id = $this->id($kind, $ref);
        DB::table(self::TABLES[$kind])->where('id', $id)->firstOrFail();

        return $id;
    }

    private function session(): int
    {
        return $this->ctx->required();
    }

    private function months(): array
    {
        $start = max(1, min(12, (int) (DB::table('sch_settings')->value('start_month') ?? 1)));

        return array_map(fn ($i) => date('F', mktime(0, 0, 0, $i, 1, 2024)), range($start, $start + 11));
    }

    private function monthRows(): array
    {
        $session = $this->session();
        $existing = DB::table('transport_feemaster')->where('session_id', $session)->get()->keyBy('month');

        return array_map(function ($month) use ($existing) {
            $x = $existing->get($month);

            return ['ref' => $x ? $this->ref('months', $x->id) : null, 'month' => $month, 'due_date' => $x?->due_date, 'fine_type' => $x?->fine_type ?: '', 'fine_amount' => $x?->fine_amount, 'fine_percentage' => $x?->fine_percentage];
        }, $this->months());
    }

    private function options(string $kind): array
    {
        $o = [];
        if (in_array($kind, ['assign', 'stops', 'students'], true)) {
            $o['routes'] = DB::table('transport_route')->orderBy('route_title')->get()->map(fn ($x) => ['ref' => $this->ref('routes', $x->id), 'name' => $x->route_title])->all();
        }
        if ($kind === 'assign') {
            $o['vehicles'] = DB::table('vehicles')->orderBy('vehicle_no')->get()->map(fn ($x) => ['ref' => $this->ref('vehicles', $x->id), 'name' => $x->vehicle_no.' · '.$x->vehicle_model])->all();
        }
        if ($kind === 'stops') {
            $o['pickups'] = DB::table('pickup_point')->orderBy('name')->get()->map(fn ($x) => ['ref' => $this->ref('pickups', $x->id), 'name' => $x->name])->all();
        }
        if ($kind === 'students') {
            $pairs = $this->ctx->pairs()->join('classes as c', 'c.id', '=', 'cs.class_id')->join('sections as s', 's.id', '=', 'cs.section_id')->orderBy('c.class')->orderBy('s.section')->get(['cs.id', 'cs.class_id', 'c.class', 's.section']);
            $o['classes'] = $pairs->unique('class_id')->map(fn ($x) => ['ref' => $this->ref('class', $x->class_id), 'name' => $x->class])->values()->all();
            $o['sections'] = $pairs->map(fn ($x) => ['ref' => $this->ref('pair', $x->id), 'class_ref' => $this->ref('class', $x->class_id), 'name' => $x->section])->all();
        }

        return $o;
    }

    private function stops(int $route): array
    {
        return DB::table('route_pickup_point as rp')->join('pickup_point as p', 'p.id', '=', 'rp.pickup_point_id')->where('rp.transport_route_id', $route)->where('rp.session_id', $this->session())->orderBy('rp.order_number')->get(['rp.*', 'p.name'])->map(fn ($x) => ['ref' => $this->ref('stop', $x->id), 'pickup_ref' => $this->ref('pickups', $x->pickup_point_id), 'name' => $x->name, 'fees' => $x->fees, 'distance' => $x->destination_distance, 'time' => substr((string) $x->pickup_time, 0, 5), 'order' => $x->order_number])->all();
    }

    private function studentQuery()
    {
        return DB::table('student_session as e')->join('students as s', 's.id', '=', 'e.student_id')->join('classes as c', 'c.id', '=', 'e.class_id')->join('sections as sec', 'sec.id', '=', 'e.section_id')->leftJoin('vehicle_routes as v', 'v.id', '=', 'e.vehroute_id')->leftJoin('transport_route as r', 'r.id', '=', 'v.route_id')->leftJoin('vehicles as b', 'b.id', '=', 'v.vehicle_id')->leftJoin('route_pickup_point as rp', 'rp.id', '=', 'e.route_pickup_point_id')->leftJoin('pickup_point as p', 'p.id', '=', 'rp.pickup_point_id')->where('e.session_id', $this->session())->where('e.is_leave', 0)->where('s.is_active', 'yes')
            ->whereExists(fn ($q) => $q->selectRaw('1')->fromSub($this->ctx->pairs()->select('cs.class_id', 'cs.section_id'), 'allowed')->whereColumn('allowed.class_id', 'e.class_id')->whereColumn('allowed.section_id', 'e.section_id'))
            ->select('e.id', 'e.student_id', 'e.route_pickup_point_id', 'e.vehroute_id', 's.firstname', 's.lastname', 's.admission_no', 's.father_name', 's.dob', 'c.class', 'sec.section', 'r.route_title', 'b.vehicle_no', 'p.name as pickup', 'rp.fees', 'rp.pickup_time', 'rp.destination_distance', 'rp.session_id as pickup_session', 'rp.transport_route_id', 'v.route_id');
    }

    private function studentRow(object $x): array
    {
        return ['ref' => $this->ref('enrollment', $x->id), 'name' => trim($x->firstname.' '.$x->lastname), 'admission_no' => $x->admission_no, 'class' => $x->class, 'section' => $x->section, 'father_name' => $x->father_name, 'dob' => $x->dob, 'route' => $x->route_title, 'vehicle' => $x->vehicle_no, 'pickup' => $x->pickup, 'fees' => $x->fees, 'time' => substr((string) $x->pickup_time, 0, 5), 'distance' => $x->destination_distance, 'assigned' => (bool) $x->route_pickup_point_id];
    }

    public function index(Request $r, string $kind): JsonResponse
    {
        return response()->json($this->indexData($r, $kind));
    }

    private function indexData(Request $r, string $kind): array
    {
        $this->grant($kind);
        $v = $r->validate(['q' => 'nullable|string|max:150', 'class' => 'nullable|string', 'pair' => 'nullable|string', 'page' => 'nullable|integer|min:1|max:10000']);
        $base = ['session_ref' => $this->ref('session', $this->session()), 'actions' => array_values(array_filter(['add', 'edit', 'delete'], fn ($a) => $this->can($kind, $a))), 'options' => $this->options($kind), 'today' => today()->toDateString()];
        if ($kind === 'fees') {
            return $base + ['rows' => $this->monthRows(), 'total' => 12, 'page' => 1, 'last_page' => 1];
        }
        if ($kind === 'students') {
            $query = $this->studentQuery();
            if (empty($v['class'])) {
                $query->whereRaw('1=0');
            } else {
                $query->where('e.class_id', $this->id('class', $v['class']));
            }
            if (! empty($v['pair'])) {
                $p = $this->ctx->pair($this->id('pair', $v['pair']));
                $query->where('e.class_id', $p->class_id)->where('e.section_id', $p->section_id);
            }
            if (! empty($v['q'])) {
                $query->where(fn ($q) => $q->where('s.firstname', 'like', '%'.$v['q'].'%')->orWhere('s.lastname', 'like', '%'.$v['q'].'%')->orWhere('s.admission_no', 'like', '%'.$v['q'].'%'));
            }
        } elseif (in_array($kind, ['assign', 'stops'], true)) {
            $query = DB::table('transport_route as x')->whereExists(function ($q) use ($kind) {
                $q->selectRaw('1')->from($kind === 'assign' ? 'vehicle_routes' : 'route_pickup_point')->whereColumn($kind === 'assign' ? 'route_id' : 'transport_route_id', 'x.id');
                if ($kind === 'stops') {
                    $q->where('session_id', $this->session());
                }
            });
            if (! empty($v['q'])) {
                $query->where('x.route_title', 'like', '%'.$v['q'].'%');
            }
        } else {
            $query = DB::table(self::TABLES[$kind].' as x');
            $columns = match ($kind) {
                'routes' => ['route_title'],'pickups' => ['name'],'vehicles' => ['vehicle_no', 'vehicle_model', 'driver_name', 'registration_number']
            };
            if (! empty($v['q'])) {
                $query->where(function ($q) use ($columns, $v) {
                    foreach ($columns as $c) {
                        $q->orWhere($c, 'like', '%'.$v['q'].'%');
                    }
                });
            }
        }
        $total = (clone $query)->count();
        $last = max(1, (int) ceil($total / 25));
        $page = min($last, $v['page'] ?? 1);
        $rows = $query->orderBy($kind === 'students' ? 's.firstname' : 'x.id')->forPage($page, 25)->get()->map(function ($x) use ($kind) {
            if ($kind === 'students') {
                return $this->studentRow($x);
            }
            if ($kind === 'assign') {
                $vehicles = DB::table('vehicle_routes as a')->join('vehicles as v', 'v.id', '=', 'a.vehicle_id')->where('a.route_id', $x->id)->orderBy('v.vehicle_no')->get(['v.id', 'v.vehicle_no', 'v.vehicle_model', 'v.driver_name'])->map(fn ($v) => ['ref' => $this->ref('vehicles', $v->id), 'name' => $v->vehicle_no, 'model' => $v->vehicle_model, 'driver' => $v->driver_name])->all();

                return ['ref' => $this->ref('routes', $x->id), 'name' => $x->route_title, 'vehicles' => $vehicles];
            }
            if ($kind === 'stops') {
                return ['ref' => $this->ref('routes', $x->id), 'name' => $x->route_title, 'stops' => $this->stops($x->id)];
            }
            $row = ['ref' => $this->ref($kind, $x->id)];
            if ($kind === 'routes') {
                return $row + ['name' => $x->route_title];
            }
            if ($kind === 'pickups') {
                return $row + ['name' => $x->name, 'latitude' => $x->latitude, 'longitude' => $x->longitude];
            }
            foreach (['vehicle_no', 'vehicle_model', 'manufacture_year', 'registration_number', 'chasis_number', 'max_seating_capacity', 'driver_name', 'driver_licence', 'driver_contact', 'note'] as $f) {
                $row[$f] = $x->$f;
            }

            return $row + ['attachment' => (bool) $x->vehicle_photo];
        })->all();

        return $base + ['rows' => $rows, 'total' => $total, 'page' => $page, 'last_page' => $last];
    }

    private function dependencies(string $kind, int $id): void
    {
        $deps = match ($kind) {
            'routes' => [['vehicle_routes', 'route_id'], ['route_pickup_point', 'transport_route_id']],'vehicles' => [['vehicle_routes', 'vehicle_id']],'pickups' => [['route_pickup_point', 'pickup_point_id']],'assign' => [['student_session', 'vehroute_id']],'stops' => [['student_session', 'route_pickup_point_id'], ['student_transport_fees', 'route_pickup_point_id']]
        };
        foreach ($deps as [$t,$c]) {
            $this->check(! DB::table($t)->where($c, $id)->exists(), 'Record is in use; existing student or fee history must be retained.');
        }
    }

    private function master(Request $r): array
    {
        $v = $r->validate(['rows' => 'required|array|size:12', 'rows.*.month' => 'required|string|distinct', 'rows.*.due_date' => 'required|date_format:Y-m-d', 'rows.*.fine_type' => 'nullable|in:fix,percentage', 'rows.*.fine_amount' => 'nullable|numeric|min:0|max:99999999.99', 'rows.*.fine_percentage' => 'nullable|numeric|min:0|max:100']);
        $this->check(count(array_diff($this->months(), array_column($v['rows'], 'month'))) === 0, 'All twelve months are required.');
        foreach ($v['rows'] as $m) {
            $old = DB::table('transport_feemaster')->where('session_id', $this->session())->where('month', $m['month']);
            $this->check((clone $old)->count() <= 1, 'Duplicate fee master month; review existing records.');
            $this->grant('fees', $old->exists() ? 'edit' : 'add');
            $type = $m['fine_type'] ?? '';
            $this->check($type !== 'fix' || isset($m['fine_amount']), 'Fixed fine amount is required.');
            $this->check($type !== 'percentage' || isset($m['fine_percentage']), 'Fine percentage is required.');
            $data = ['due_date' => $m['due_date'], 'fine_type' => $type, 'fine_amount' => $type === 'fix' ? $m['fine_amount'] : null, 'fine_percentage' => $type === 'percentage' ? $m['fine_percentage'] : null];
            if ($existing = $old->first()) {
                $old->update($data);
            } else {
                $existing = (object) ['id' => DB::table('transport_feemaster')->insertGetId($data + ['session_id' => $this->session(), 'month' => $m['month']])];
            }
            $this->ctx->audit('save', 'Transport fees master', $existing->id);
        }

        return ['message' => 'Transport fees master saved'];
    }

    private function allocation(Request $r, string $kind, ?string $ref, bool $delete): array
    {
        $source = $this->existing('routes', $ref ?: $r->input('route_ref'));
        $route = $delete ? $source : $this->existing('routes', $r->input('route_ref') ?: $ref);
        $moving = $source !== $route;
        if ($moving) {
            $target = DB::table($kind === 'assign' ? 'vehicle_routes' : 'route_pickup_point')->where($kind === 'assign' ? 'route_id' : 'transport_route_id', $route);
            if ($kind === 'stops') {
                $target->where('session_id', $this->session());
            }
            $this->check(! $target->exists(), 'Target route already has an assignment.');
        }
        if ($kind === 'assign') {
            $old = DB::table('vehicle_routes')->where('route_id', $source)->get();
            $this->check($ref || $old->isEmpty(), 'Route already has an assignment; edit it instead.');
            $ids = [];
            if (! $delete) {
                $v = $r->validate(['vehicle_refs' => 'required|array|min:1|max:100', 'vehicle_refs.*' => 'required|string|distinct']);
                $ids = array_map(fn ($x) => $this->existing('vehicles', $x), $v['vehicle_refs']);
            }
            foreach ($old as $x) {
                if ($moving || ! in_array((int) $x->vehicle_id, $ids, true)) {
                    $this->dependencies('assign', $x->id);
                    DB::table('vehicle_routes')->where('id', $x->id)->delete();
                }
            }
            foreach ($ids as $id) {
                if ($moving || ! $old->contains(fn ($x) => (int) $x->vehicle_id === $id)) {
                    DB::table('vehicle_routes')->insert(['route_id' => $route, 'vehicle_id' => $id]);
                }
            }
        } else {
            $old = DB::table('route_pickup_point')->where('transport_route_id', $source)->where('session_id', $this->session())->get()->keyBy('id');
            $this->check($ref || $old->isEmpty(), 'Route already has pickup points; edit it instead.');
            $keep = [];
            if (! $delete) {
                $v = $r->validate(['stops' => 'required|array|min:1|max:100', 'stops.*.ref' => 'nullable|string', 'stops.*.pickup_ref' => 'required|string|distinct', 'stops.*.fees' => 'required|numeric|min:0|max:99999999.99', 'stops.*.distance' => 'nullable|numeric|min:0|max:99999999.9', 'stops.*.time' => 'required|date_format:H:i']);
                foreach ($v['stops'] as $i => $s) {
                    $pickup = $this->existing('pickups', $s['pickup_ref']);
                    $id = isset($s['ref']) ? $this->id('stop', $s['ref']) : null;
                    if ($id) {
                        $record = $old->get($id);
                        abort_unless($record, 404);
                        $this->check(! in_array($id, $keep, true), 'Duplicate stop reference.');
                        if ($moving || (int) $record->pickup_point_id !== $pickup) {
                            $this->dependencies('stops', $id);
                        }
                        if ((float) $record->fees !== (float) $s['fees']) {
                            foreach (DB::table('student_transport_fees')->where('route_pickup_point_id', $id)->pluck('id') as $charge) {
                                $this->check(! $this->protectedCharge($charge), 'Fare cannot change after payment history exists.');
                            }
                        }
                    }
                    $data = ['pickup_point_id' => $pickup, 'fees' => $s['fees'], 'destination_distance' => $s['distance'] ?? 0, 'pickup_time' => $s['time'].':00', 'order_number' => $i + 1, 'transport_route_id' => $route];
                    if ($id) {
                        DB::table('route_pickup_point')->where('id', $id)->update($data);
                        $keep[] = $id;
                    } else {
                        $keep[] = DB::table('route_pickup_point')->insertGetId($data + ['transport_route_id' => $route, 'session_id' => $this->session()]);
                    }
                }
            }
            foreach ($old as $x) {
                if (! in_array((int) $x->id, $keep, true)) {
                    $this->dependencies('stops', $x->id);
                    DB::table('route_pickup_point')->where('id', $x->id)->delete();
                }
            }
        }
        $this->ctx->audit($delete ? 'delete' : 'save', 'Transport '.$kind, $route);

        return ['message' => $delete ? 'Assignment removed' : 'Assignment saved', 'ref' => $this->ref('routes', $route)];
    }

    private function enrollment(Request $r): object
    {
        $x = $this->studentQuery()->where('e.id', $this->id('enrollment', $r->query('ref')))->firstOrFail();
        $this->check((bool) $x->route_pickup_point_id && (int) $x->pickup_session === $this->session() && (int) $x->route_id === (int) $x->transport_route_id, 'Assign a valid vehicle route and pickup point in Student Information first.');

        return $x;
    }

    private function protectedCharge(int $id): bool
    {
        foreach (['student_fees_deposite', 'student_fees_processing', 'offline_fees_payments'] as $t) {
            if (DB::table($t)->where('student_transport_fee_id', $id)->exists()) {
                return true;
            }
        }

return false;
    }

    public function studentDetail(Request $r): JsonResponse
    {
        $this->grant('students');
        $x = $this->enrollment($r);
        $charges = DB::table('student_transport_fees')->where('student_session_id', $x->id)->where('route_pickup_point_id', $x->route_pickup_point_id)->get()->keyBy('transport_feemaster_id');

        return response()->json(['student' => $this->studentRow($x), 'months' => array_values(array_map(function ($m) use ($charges) {
            $id = $this->id('months', $m['ref']);
            $c = $charges->get($id);

            return $m + ['selected' => (bool) $c, 'protected' => $c ? $this->protectedCharge($c->id) : false];
        }, array_filter($this->monthRows(), fn ($m) => $m['ref'])))]);
    }

    private function studentFees(Request $r): array
    {
        $x = $this->enrollment($r);
        $v = $r->validate(['month_refs' => 'present|array|max:12', 'month_refs.*' => 'required|string|distinct']);
        $ids = array_map(fn ($ref) => $this->id('months', $ref), $v['month_refs']);
        $this->check(DB::table('transport_feemaster')->where('session_id', $this->session())->whereIn('id', $ids)->count() === count($ids), 'Fee months must belong to this session.');
        $this->check(! DB::table('student_transport_fees as t')->join('student_session as e', 'e.id', '=', 't.student_session_id')->where('e.student_id', $x->student_id)->where('e.session_id', $this->session())->where('e.id', '!=', $x->id)->whereIn('t.transport_feemaster_id', $ids)->exists(), 'Student already has selected months in another enrollment.');
        $charges = DB::table('student_transport_fees')->where('student_session_id', $x->id)->where('route_pickup_point_id', $x->route_pickup_point_id)->get();
        $kept = [];
        foreach ($charges as $c) {
            if (in_array((int) $c->transport_feemaster_id, $ids, true)) {
                $this->check(! in_array((int) $c->transport_feemaster_id, $kept, true), 'Duplicate monthly fees require review.');
                $kept[] = (int) $c->transport_feemaster_id;
            } else {
                $this->grant('students', 'edit');
                $this->check(! $this->protectedCharge($c->id), 'Cannot remove a fee with payment or processing history.');
                DB::table('student_transport_fees')->where('id', $c->id)->delete();
            }
        }
        foreach (array_diff($ids, $kept) as $id) {
            abort_unless($this->can('students', 'add') || $this->can('students', 'edit'), 403);
            $this->check(! DB::table('student_transport_fees')->where('student_session_id', $x->id)->where('transport_feemaster_id', $id)->exists(), 'This month exists at a different pickup point. Review previous charges.');
            DB::table('student_transport_fees')->insert(['student_session_id' => $x->id, 'transport_feemaster_id' => $id, 'route_pickup_point_id' => $x->route_pickup_point_id, 'generated_by' => $r->user()->staff_id]);
        }
        $this->ctx->audit('save', 'Student transport fees', $x->id);

        return ['message' => 'Student transport fees saved'];
    }

    public function change(Request $r, string $kind): JsonResponse
    {
        $this->grant($kind);
        $r->validate(['confirmed' => 'accepted', 'session_ref' => 'required|string']);
        $ref = $r->query('ref');
        $delete = $r->isMethod('DELETE');
        $newFile = null;
        try {
            return response()->json(DB::transaction(function () use ($r, $kind, $ref, $delete, &$newFile) {
                $this->ctx->lock();
                abort_if($this->id('session', $r->input('session_ref')) !== $this->session(), 409, 'Session changed. Reload and try again.');
                if ($kind === 'fees') {
                    abort_if($delete, 404);

                    return $this->master($r);
                }
                if ($kind === 'students') {
                    abort_if($delete, 404);
                    abort_unless($this->can('students', 'add') || $this->can('students', 'edit'), 403);

                    return $this->studentFees($r);
                }
                $this->grant($kind, $delete ? 'delete' : ($ref ? 'edit' : 'add'));
                abort_if($delete && ! $ref, 404);
                if (in_array($kind, ['assign', 'stops'], true)) {
                    return $this->allocation($r, $kind, $ref, $delete);
                }
                $table = self::TABLES[$kind];
                $id = $ref ? $this->existing($kind, $ref) : null;
                if ($delete) {
                    $this->dependencies($kind, $id);
                    DB::table($table)->where('id', $id)->delete();
                    $this->ctx->audit('delete', 'Transport '.$kind, $id);

                    return ['message' => 'Record deleted'];
                }
                if ($kind === 'routes') {
                    $v = $r->validate(['name' => 'required|string|max:100']);
                    $data = ['route_title' => $v['name']];
                    $key = 'route_title';
                } elseif ($kind === 'pickups') {
                    $v = $r->validate(['name' => 'required|string|max:255', 'latitude' => 'required|numeric|between:-90,90', 'longitude' => 'required|numeric|between:-180,180']);
                    $data = $v;
                    $key = 'name';
                } else {
                    $v = $r->validate(['vehicle_no' => 'required|string|max:20', 'vehicle_model' => 'nullable|string|max:100', 'manufacture_year' => 'nullable|digits:4', 'registration_number' => 'nullable|string|max:50', 'chasis_number' => 'nullable|string|max:100', 'max_seating_capacity' => 'nullable|integer|min:1|max:10000', 'driver_name' => 'nullable|string|max:50|regex:/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u', 'driver_licence' => 'nullable|string|max:50', 'driver_contact' => 'nullable|string|digits:10', 'note' => 'nullable|string|max:16000', 'file' => 'nullable|image|mimes:jpg,jpeg,png,webp,gif|max:5120']);
                    $data = ['vehicle_no' => $v['vehicle_no']];
                    foreach (['vehicle_model', 'manufacture_year', 'registration_number', 'chasis_number', 'max_seating_capacity', 'driver_name', 'driver_licence', 'driver_contact', 'note'] as $f) {
                        $data[$f] = $v[$f] ?? '';
                    }$key = 'vehicle_no';
                    if ($id && isset($v['max_seating_capacity'])) {
                        $counts = DB::table('student_session as e')->join('vehicle_routes as vr', 'vr.id', '=', 'e.vehroute_id')->join('students as s', 's.id', '=', 'e.student_id')->where('vr.vehicle_id', $id)->where('e.is_leave', 0)->where('s.is_active', 'yes')->selectRaw('e.session_id,count(distinct e.student_id) as occupied')->groupBy('e.session_id')->get();
                        $this->check(! $counts->contains(fn ($x) => (int) $x->occupied > (int) $v['max_seating_capacity']), 'Capacity is below existing student assignments.');
                    }
                    if ($r->hasFile('file')) {
                        $newFile = $r->file('file')->store('transport', 'local');
                        $this->check(is_string($newFile), 'Photo could not be stored.');
                        $data['vehicle_photo'] = $newFile;
                    }
                }
                $this->check(! DB::table($table)->where($key, $data[$key])->when($id, fn ($q) => $q->where('id', '!=', $id))->exists(), 'Record already exists.');
                if ($id) {
                    DB::table($table)->where('id', $id)->update($data);
                } else {
                    $id = DB::table($table)->insertGetId($data);
                }
                $this->ctx->audit('save', 'Transport '.$kind, $id);

                return ['message' => 'Record saved', 'ref' => $this->ref($kind, $id)];
            }));
        } catch (\Throwable $e) {
            if ($newFile) {
                Storage::disk('local')->delete($newFile);
            }throw $e;
        }
    }

    public function photo(Request $r)
    {
        $this->grant('vehicles');
        $id = $this->existing('vehicles',$r->query('ref'));
        $file = DB::table('vehicles')->where('id',$id)->value('vehicle_photo');
        abort_unless(is_string($file) && preg_match('~^transport/[A-Za-z0-9_.-]+$~D',$file) && Storage::disk('local')->exists($file),404,'Photo unavailable. Import legacy attachments separately.');

        return Storage::disk('local')->download($file);
    }

    public function export(Request $r,string $kind,string $format,ReportExport $report)
    {
        $d = $this->indexData($r,$kind);
        $rows = array_map(function ($x) {
            $out = [];
            foreach ($x as $k => $v) {
                if ($k === 'ref' || str_ends_with($k,'_ref') || $k === 'attachment') {
                    continue;
                }$out[$k] = is_array($v) ? implode('; ',array_map(fn ($z) => ($z['name'] ?? '').(isset($z['time']) ? ' '.$z['time'].' / '.$z['fees'] : ''),$v)) : $v;
            }

return $out;
        },$d['rows']);

        return $report->download('transport-'.$kind,$format,['rows' => $rows],[]);
    }
}
