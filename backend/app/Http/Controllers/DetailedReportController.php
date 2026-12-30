<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicReference;
use App\Services\ReportExport;
use App\Services\StudentRegister;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DetailedReportController extends Controller
{
    private const GRANTS = [
        'transport' => 'transport_report',
        'hostel' => 'hostel_report',
        'alumni' => 'alumni_report',
        'user-log' => 'user_log',
        'audit-trail' => 'audit_trail_report',
    ];

    public function __construct(private StudentRegister $register, private AcademicReference $references) {}

    private function ref(string $kind, int $id): string
    {
        return $this->references->make('report-'.$kind, $id);
    }

    private function choice($rows, string $kind, string $label): array
    {
        return $rows->map(fn ($row) => ['ref' => $this->ref($kind, $row->id), 'name' => $row->$label])->values()->all();
    }

    private function options(string $kind): array
    {
        if ($kind === 'user-log') {
            return ['role' => DB::table('userlog')->whereNotNull('role')->distinct()->orderBy('role')->pluck('role')
                ->map(fn ($role) => ['ref' => $role, 'name' => $role])->all()];
        }

        if ($kind === 'audit-trail') {
            return ['action' => DB::table('logs')->whereNotNull('action')->distinct()->orderBy('action')->pluck('action')
                ->map(fn ($action) => ['ref' => $action, 'name' => $action])->all()];
        }

        $pairs = $this->register->pairs()->orderBy('c.class')->orderBy('sec.section')
            ->get(['cs.class_id', 'cs.section_id', 'c.class', 'sec.section']);
        $options = [
            'class' => $pairs->unique('class_id')->map(fn ($row) => ['ref' => $this->ref('class', $row->class_id), 'name' => $row->class])->values()->all(),
            'section' => $pairs->map(fn ($row) => ['ref' => $this->ref('section', $row->section_id), 'class_ref' => $this->ref('class', $row->class_id), 'name' => $row->section])->values()->all(),
        ];

        if ($kind === 'alumni') {
            $options['session'] = $this->choice(DB::table('academic_sessions')->orderByDesc('session')->get(['id', 'session']), 'session', 'session');
        } elseif ($kind === 'hostel') {
            $options['hostel'] = $this->choice(DB::table('hostel')->orderBy('hostel_name')->get(['id', 'hostel_name']), 'hostel', 'hostel_name');
        } elseif ($kind === 'transport') {
            $options['route'] = $this->choice(DB::table('transport_route')->orderBy('route_title')->get(['id', 'route_title']), 'route', 'route_title');
            $options['pickup'] = DB::table('route_pickup_point as rp')->join('pickup_point as pp', 'pp.id', '=', 'rp.pickup_point_id')
                ->where('rp.session_id', $this->register->context->required())->orderBy('pp.name')
                ->get(['pp.id', 'pp.name', 'rp.transport_route_id'])->map(fn ($row) => [
                    'ref' => $this->ref('pickup', $row->id), 'name' => $row->name, 'route_ref' => $this->ref('route', $row->transport_route_id),
                ])->unique(fn ($row) => $row['ref'].$row['route_ref'])->values()->all();
            $options['vehicle'] = DB::table('vehicle_routes as vr')->join('vehicles as v', 'v.id', '=', 'vr.vehicle_id')->orderBy('v.vehicle_no')
                ->get(['v.id', 'v.vehicle_no', 'vr.route_id'])->map(fn ($row) => [
                    'ref' => $this->ref('vehicle', $row->id), 'name' => $row->vehicle_no, 'route_ref' => $this->ref('route', $row->route_id),
                ])->unique(fn ($row) => $row['ref'].$row['route_ref'])->values()->all();
        }

        return $options;
    }

    private function studentQuery(string $kind): Builder
    {
        if ($kind === 'alumni') {
            $query = DB::table('student_session as e')->join('students as s', 's.id', '=', 'e.student_id')
                ->join('classes as c', 'c.id', '=', 'e.class_id')->join('sections as sec', 'sec.id', '=', 'e.section_id')
                ->where('e.is_alumni', 1)->where('s.is_active', 'yes')
                ->leftJoin('alumni_students as al', 'al.id', '=', DB::raw('(select max(a2.id) from alumni_students as a2 where a2.student_id = s.id)'));
            if ($this->register->context->restricted()) {
                $query->joinSub($this->register->pairs()->select('cs.class_id', 'cs.section_id')->distinct(), 'scope',
                    fn ($join) => $join->on('scope.class_id', '=', 'e.class_id')->on('scope.section_id', '=', 'e.section_id'));
            }

            return $query->select('s.id as student_key', 's.admission_no', 's.firstname', 's.middlename', 's.lastname', 'c.class', 'sec.section', 's.gender', 's.dob', 'al.current_email', 'al.current_phone', 'al.address', 'al.occupation');
        }

        $query = $this->register->enrolled()->where('e.is_alumni', 0)
            ->select('s.id as student_key', 's.admission_no', 's.firstname', 's.middlename', 's.lastname', 'p.class', 'p.section', 's.mobileno');

        if ($kind === 'transport') {
            return $query->join('route_pickup_point as rp', 'rp.id', '=', 'e.route_pickup_point_id')
                ->join('transport_route as tr', 'tr.id', '=', 'rp.transport_route_id')
                ->join('pickup_point as pp', 'pp.id', '=', 'rp.pickup_point_id')
                ->join('vehicle_routes as vr', fn ($join) => $join->on('vr.id', '=', 'e.vehroute_id')->on('vr.route_id', '=', 'tr.id'))
                ->join('vehicles as v', 'v.id', '=', 'vr.vehicle_id')->whereColumn('rp.session_id', 'e.session_id')
                ->addSelect('s.father_name', 'tr.route_title', 'v.vehicle_no', 'pp.name as pickup', 'v.driver_name', 'v.driver_contact', 'rp.fees');
        }

        $room = 'case when e.session_id = '.(int) $this->register->context->standard().' then coalesce(e.hostel_room_id, s.hostel_room_id) else e.hostel_room_id end';

        return $query->join('hostel_rooms as hr', fn ($join) => $join->whereRaw('hr.id = '.$room))
            ->join('hostel as h', 'h.id', '=', 'hr.hostel_id')->join('room_types as rt', 'rt.id', '=', 'hr.room_type_id')
            ->addSelect('s.guardian_phone', 'h.hostel_name', 'hr.room_no', 'rt.room_type', 'hr.cost_per_bed');
    }

    private function report(Request $request, string $kind, bool $export = false): array
    {
        abort_unless(isset(self::GRANTS[$kind]), 404);
        $this->register->authorize(self::GRANTS[$kind].'.view');
        $log = in_array($kind, ['user-log', 'audit-trail'], true);
        if ($log) {
            abort_if($this->register->context->restricted(), 403);
        }

        $filters = $request->validate([
            'class' => 'nullable|string|max:250', 'section' => 'nullable|string|max:250',
            'session' => 'nullable|string|max:250', 'route' => 'nullable|string|max:250',
            'pickup' => 'nullable|string|max:250', 'vehicle' => 'nullable|string|max:250', 'hostel' => 'nullable|string|max:250',
            'q' => 'nullable|string|max:150', 'role' => 'nullable|string|max:100', 'action' => 'nullable|string|max:50',
            'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d'.($request->filled('from') ? '|after_or_equal:from' : ''),
            'page' => 'nullable|integer|min:1|max:10000',
        ]);

        $options = $this->options($kind);
        if ($log) {
            $query = $kind === 'user-log'
                ? DB::table('userlog as l')->leftJoin('class_sections as cs', 'cs.id', '=', 'l.class_section_id')
                    ->leftJoin('classes as c', 'c.id', '=', 'cs.class_id')->leftJoin('sections as sec', 'sec.id', '=', 'cs.section_id')
                    ->select('l.user', 'l.role', 'c.class', 'sec.section', 'l.ipaddress', 'l.login_datetime', 'l.user_agent')
                : DB::table('logs as l')->leftJoin('staff as s', 's.id', '=', 'l.user_id')
                    ->select('l.message', 's.name', 's.surname', 'l.ip_address', 'l.action', 'l.platform', 'l.agent', 'l.time');
            $date = $kind === 'user-log' ? 'l.login_datetime' : 'l.time';
            $query->when(! empty($filters['from']), fn ($q) => $q->whereDate($date, '>=', $filters['from']))
                ->when(! empty($filters['to']), fn ($q) => $q->whereDate($date, '<=', $filters['to']));
            $key = $kind === 'user-log' ? 'role' : 'action';
            $query->when(! empty($filters[$key]), fn ($q) => $q->where('l.'.$key, $filters[$key]));
            $searchColumns = $kind === 'user-log' ? ['l.user', 'l.role', 'l.ipaddress', 'l.user_agent'] : ['l.message', 's.name', 's.surname', 'l.action', 'l.ip_address'];
            if (! empty($filters['q'])) {
                $query->where(function ($q) use ($filters, $searchColumns, $kind) {
                    foreach ($searchColumns as $column) {
                        $q->orWhere($column, 'like', '%'.$filters['q'].'%');
                    }
                    if ($kind === 'user-log') {
                        $identities = DB::table('users')->where('name', 'like', '%'.$filters['q'].'%')->limit(1000)->pluck('id')->map(fn ($id) => 'identity:'.$id);
                        $q->orWhereIn('l.user', $identities);
                    }
                });
            }
            $query->orderByDesc($date)->orderByDesc('l.id');
        } else {
            $query = $this->studentQuery($kind);
            $columns = ['class' => 'e.class_id', 'section' => 'e.section_id'] + match ($kind) {
                'alumni' => ['session' => 'e.session_id'],
                'hostel' => ['hostel' => 'h.id'],
                'transport' => ['route' => 'tr.id', 'pickup' => 'pp.id', 'vehicle' => 'v.id'],
            };
            foreach ($columns as $key => $column) {
                if (! empty($filters[$key])) {
                    $query->where($column, $this->references->resolve('report-'.$key, $filters[$key]));
                }
            }
            if (! empty($filters['q'])) {
                $query->where(fn ($q) => $q->where('s.admission_no', 'like', '%'.$filters['q'].'%')
                    ->orWhere('s.firstname', 'like', '%'.$filters['q'].'%')->orWhere('s.lastname', 'like', '%'.$filters['q'].'%'));
            }
            $query->orderBy('s.admission_no')->orderBy('e.id');
        }

        $total = (clone $query)->count();
        $lastPage = max(1, (int) ceil($total / 25));
        $page = min($lastPage, $filters['page'] ?? 1);
        abort_if($export && $total > 5000, 422, 'Narrow your filters before exporting more than 5,000 records.');
        $records = ($export ? $query : $query->forPage($page, 25))->get();
        $names = $kind === 'user-log' ? DB::table('users')->whereIn('id', $records->pluck('user')->filter(fn ($user) => str_starts_with((string) $user, 'identity:'))->map(fn ($user) => (int) substr($user, 9))->unique())->pluck('name', 'id') : collect();
        $rows = $records->map(function ($record) use ($kind, $names) {
            if ($kind === 'user-log') {
                $user = str_starts_with((string) $record->user, 'identity:') ? ($names->get((int) substr($record->user, 9)) ?? 'Former account') : $record->user;

                return ['User' => $user, 'Role' => $record->role, 'Class' => trim(($record->class ?? '').' '.($record->section ?? '')), 'IP address' => $record->ipaddress, 'Login date/time' => $record->login_datetime, 'User agent' => $record->user_agent];
            }
            if ($kind === 'audit-trail') {
                return ['Message' => $record->message, 'User' => trim(($record->name ?? '').' '.($record->surname ?? '')), 'IP address' => $record->ip_address, 'Action' => $record->action, 'Platform' => $record->platform, 'Agent' => $record->agent, 'Date/time' => $record->time];
            }

            $student = ['Admission no' => $record->admission_no, 'Student name' => trim(implode(' ', array_filter([$record->firstname, $record->middlename, $record->lastname]))), 'Class / section' => $record->class.' / '.$record->section];

            return $student + match ($kind) {
                'transport' => ['Mobile number' => $record->mobileno, 'Father name' => $record->father_name, 'Route title' => $record->route_title, 'Vehicle number' => $record->vehicle_no, 'Pickup point' => $record->pickup, 'Driver name' => $record->driver_name, 'Driver contact' => $record->driver_contact, 'Fare' => $record->fees],
                'hostel' => ['Mobile number' => $record->mobileno, 'Guardian phone' => $record->guardian_phone, 'Hostel name' => $record->hostel_name, 'Room number/name' => $record->room_no, 'Room type' => $record->room_type, 'Cost per bed' => $record->cost_per_bed],
                'alumni' => ['Gender' => $record->gender, 'Current email' => $record->current_email, 'Date of birth' => $record->dob, 'Current address' => $record->address, 'Occupation' => $record->occupation, 'Current phone' => $record->current_phone],
            };
        })->all();

        return [
            'rows' => $rows, 'total' => $total, 'page' => $page, 'last_page' => $lastPage, 'options' => $options,
            'totals' => ['Records' => $total], 'school' => DB::table('sch_settings')->first(['name', 'currency']),
        ];
    }

    public function index(Request $request, string $kind): JsonResponse
    {
        return response()->json($this->report($request, $kind));
    }

    public function export(Request $request, string $kind, string $format, ReportExport $export)
    {
        return $export->download($kind.'-report', $format, $this->report($request, $kind, true), $request->only(['from', 'to']));
    }
}
