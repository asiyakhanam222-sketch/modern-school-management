<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StudentCampusService
{
    public function __construct(private StudentRegister $register) {}

    private function requireSession(int $session): void
    {
        abort_if($session !== $this->register->context->required(), 409, 'Academic session changed. Reload and try again.');
    }

    private function ensure(bool $condition, string $field, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }

    private function enrollment(int $student, int $enrollment): object
    {
        return $this->register->enrolled()->where('s.id', $student)->where('e.id', $enrollment)
            ->firstOrFail(['s.id as student_id', 's.hostel_room_id as legacy_hostel_room_id', 'e.id', 'e.session_id', 'e.vehroute_id',
                'e.route_pickup_point_id', 'e.hostel_room_id', 'p.class', 'p.section']);
    }

    private function occupants(int $session, ?int $exceptStudent = null)
    {
        return DB::table('student_session as e')->join('students as s', 's.id', '=', 'e.student_id')
            ->where('e.session_id', $session)->where('e.is_leave', 0)->where('s.is_active', 'yes')
            ->when($exceptStudent !== null, fn ($q) => $q->where('s.id', '!=', $exceptStudent));
    }

    private function rooms(int $session, ?int $exceptStudent = null)
    {
        // Old Smart School kept the room on the student, and reports use that
        // column. Clearing the current enrollment room also clears the legacy mirror.
        // Fall back to the old assignment in the school's current session only.
        $roomExpression = $session === $this->register->context->standard()
            ? 'coalesce(e.hostel_room_id,s.hostel_room_id)' : 'e.hostel_room_id';
        $counts = $this->occupants($session, $exceptStudent)
            ->selectRaw($roomExpression.' as room_id, count(distinct s.id) as occupied')->groupByRaw($roomExpression);
        $hostelCounts = $this->occupants($session, $exceptStudent)
            ->join('hostel_rooms as hr', fn ($j) => $j->whereRaw('hr.id='.$roomExpression))
            ->selectRaw('hr.hostel_id, count(distinct s.id) as occupants')->groupBy('hr.hostel_id');

        return DB::table('hostel_rooms as r')->join('hostel as h', 'h.id', '=', 'r.hostel_id')
            ->leftJoin('room_types as t', 't.id', '=', 'r.room_type_id')
            ->leftJoinSub($counts, 'ro', fn ($j) => $j->on('ro.room_id', '=', 'r.id'))
            ->leftJoinSub($hostelCounts, 'ho', fn ($j) => $j->on('ho.hostel_id', '=', 'h.id'))
            ->select(['r.id', 'r.hostel_id', 'h.hostel_name', 'h.type as hostel_type', 'h.intake', 'r.room_no',
                't.room_type', 'r.no_of_bed', 'r.cost_per_bed'])
            ->selectRaw('coalesce(ro.occupied,0) as occupied, coalesce(ho.occupants,0) as hostel_occupied');
    }

    private function vehicles(int $session, ?int $exceptStudent = null)
    {
        $counts = $this->occupants($session, $exceptStudent)->join('vehicle_routes as vr', 'vr.id', '=', 'e.vehroute_id')
            ->selectRaw('vr.vehicle_id, count(distinct s.id) as occupied')->groupBy('vr.vehicle_id');

        return DB::table('vehicle_routes as vr')->join('transport_route as r', 'r.id', '=', 'vr.route_id')
            ->join('vehicles as v', 'v.id', '=', 'vr.vehicle_id')
            ->leftJoinSub($counts, 'oc', fn ($j) => $j->on('oc.vehicle_id', '=', 'v.id'))
            ->select(['vr.id', 'vr.route_id', 'r.route_title', 'v.vehicle_no', 'v.vehicle_model', 'v.max_seating_capacity'])
            ->selectRaw('coalesce(oc.occupied,0) as occupied');
    }

    private function pickups(int $session)
    {
        return DB::table('route_pickup_point as rp')->join('pickup_point as p', 'p.id', '=', 'rp.pickup_point_id')
            ->join('transport_route as r', 'r.id', '=', 'rp.transport_route_id')->where('rp.session_id', $session)
            ->select(['rp.id', 'rp.transport_route_id', 'p.name', 'rp.fees', 'rp.pickup_time', 'rp.destination_distance']);
    }

    private function months(int $session)
    {
        return DB::table('transport_feemaster')->where('session_id', $session)
            ->orderBy('id')->get(['id', 'month', 'due_date']);
    }

    private function optionsFor(int $session, ?int $student, bool $write): array
    {
        return [
            'session_id' => $session, 'can_write' => $write && ! $this->register->context->restricted(),
            'vehicles' => $this->vehicles($session, $student)->orderBy('r.route_title')->orderBy('v.vehicle_no')->get(),
            'pickups' => $this->pickups($session)->orderBy('rp.order_number')->orderBy('p.name')->get(),
            'months' => $this->months($session),
            'rooms' => $this->rooms($session, $student)->orderBy('h.hostel_name')->orderBy('r.room_no')->get(),
        ];
    }

    public function options(): array
    {
        $this->register->authorize('student.add');
        return $this->optionsFor($this->register->context->required(), null, true);
    }

    private function charges(int $enrollment)
    {
        // Include old pickup records and old session fee masters when present;
        // show them instead of silently hiding history.
        return DB::table('student_transport_fees as a')
            ->leftJoin('transport_feemaster as m', 'm.id', '=', 'a.transport_feemaster_id')
            ->leftJoin('route_pickup_point as rp', 'rp.id', '=', 'a.route_pickup_point_id')
            ->where('a.student_session_id', $enrollment)
            ->orderBy('a.id')
            ->get(['a.id', 'a.route_pickup_point_id', 'a.transport_feemaster_id', 'm.month', 'm.due_date', 'rp.fees']);
    }

    private function linkedChargeIds(array $ids): array
    {
        if (! $ids) {
            return [];
        }
        $linked = [];
        foreach (['student_fees_deposite', 'student_fees_processing', 'offline_fees_payments'] as $table) {
            $linked = array_merge($linked, DB::table($table)->whereIn('student_transport_fee_id', $ids)->pluck('student_transport_fee_id')->all());
        }
        return array_values(array_unique(array_map('intval', $linked)));
    }

    public function show(int $student, int $enrollment): array
    {
        $this->register->authorize('student.view');
        $row = $this->enrollment($student, $enrollment);
        $session = $this->register->context->required();
        $room = $row->hostel_room_id ?? ($session === $this->register->context->standard() ? $row->legacy_hostel_room_id : null);
        $charges = $this->charges($enrollment);
        $protected = $this->linkedChargeIds($charges->pluck('id')->all());
        foreach ($charges as $charge) {
            $charge->protected = in_array((int) $charge->id, $protected, true);
        }

        return [
            'class' => $row->class, 'section' => $row->section,
            'current' => ['vehicle_route_id' => $row->vehroute_id, 'pickup_id' => $row->route_pickup_point_id,
                'hostel_room_id' => $room ?: null,
                'month_ids' => $charges->filter(fn ($charge) => (int) $charge->route_pickup_point_id === (int) $row->route_pickup_point_id)
                    ->pluck('transport_feemaster_id')->map(fn ($id) => (int) $id)->unique()->values(),
            ],
            'charges' => $charges,
        ] + $this->optionsFor($session, $student, $this->register->context->policy->has('student.edit'));
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'campus' => 'required|array',
            'campus.enabled' => 'required|boolean',
            'campus.vehicle_route_id' => 'present|nullable|integer|min:1',
            'campus.pickup_id' => 'present|nullable|integer|min:1',
            'campus.hostel_room_id' => 'present|nullable|integer|min:1',
            'campus.month_ids' => 'sometimes|array|max:24',
            'campus.month_ids.*' => 'integer|min:1|distinct',
        ])['campus'];
        return $data + ['month_ids' => []];
    }

    /**
     * Optional admission fields are validated and saved inside the same create
     * transaction. A failed capacity/charge check rolls back the admission.
     */
    public function applyAdmission(Request $request, int $student, int $enrollment): void
    {
        if (! $request->has('campus')) {
            return;
        }
        $this->register->authorize('student.add');
        $data = $this->validated($request);
        $hidden = app(SystemFieldPolicy::class)->hidden('student');
        if (in_array('campus_transport', $hidden, true)) {
            $data['vehicle_route_id'] = null;
            $data['pickup_id'] = null;
            $data['month_ids'] = [];
        }
        if (in_array('campus_hostel', $hidden, true)) {
            $data['hostel_room_id'] = null;
        }
        if (! $data['enabled']) {
            return;
        }
        abort_if($this->register->context->restricted(), 403, 'Campus assignment requires school-wide staffing permission.');
        DB::transaction(fn () => $this->assign($student, $enrollment, $data));
    }

    public function update(Request $request, int $student, int $enrollment): array
    {
        $this->register->authorize('student.view');
        $this->register->authorize('student.edit');
        abort_if($this->register->context->restricted(), 403, 'Campus assignment requires school-wide staffing permission.');
        $session = $request->validate(['session_id' => 'required|integer'])['session_id'];
        $data = $this->validated($request);
        $this->ensure((bool) $data['enabled'], 'campus', 'Campus form not enabled.');
        return DB::transaction(function () use ($session, $student, $enrollment, $data) {
            $this->register->context->lock();
            $this->requireSession((int) $session);
            $this->assign($student, $enrollment, $data);
            return ['message' => 'Transport and hostel assignments saved.'];
        });
    }

    private function assign(int $student, int $enrollment, array $data): void
    {
        $ctx = $this->register->context;
        $ctx->lock();
        $row = $this->enrollment($student, $enrollment);
        $session = (int) $row->session_id;
        $vehicleId = $data['vehicle_route_id'] !== null ? (int) $data['vehicle_route_id'] : null;
        $pickupId = $data['pickup_id'] !== null ? (int) $data['pickup_id'] : null;
        $roomId = $data['hostel_room_id'] !== null ? (int) $data['hostel_room_id'] : null;
        $monthIds = array_map('intval', $data['month_ids']);
        $this->ensure(($vehicleId === null) === ($pickupId === null), 'campus.pickup_id', 'Select both route/vehicle and its pickup point, or neither.');
        $this->ensure($pickupId !== null || ! $monthIds, 'campus.month_ids', 'Select a pickup point before choosing fee months.');

        if ($vehicleId) {
            $vehicle = $this->vehicles($session, $student)->where('vr.id', $vehicleId)->first();
            $this->ensure($vehicle !== null, 'campus.vehicle_route_id', 'Choose an existing route/vehicle allocation.');
            $capacity = (string) $vehicle->max_seating_capacity;
            $this->ensure($vehicleId === (int) $row->vehroute_id || (ctype_digit($capacity) && (int) $capacity > (int) $vehicle->occupied),
                'campus.vehicle_route_id', 'Vehicle has no confirmed available seating. Check its capacity.');
            $pickup = $this->pickups($session)->where('rp.id', $pickupId)->where('rp.transport_route_id', $vehicle->route_id)->first();
            $this->ensure($pickup !== null, 'campus.pickup_id', 'Pickup point must belong to this vehicle route and academic session.');
            if ($monthIds) {
                $this->ensure(DB::table('transport_feemaster')->where('session_id', $session)->whereIn('id', $monthIds)->count() === count($monthIds),
                    'campus.month_ids', 'Fee months must belong to this academic session.');
                $this->ensure(is_numeric($pickup->fees) && (float) $pickup->fees >= 0, 'campus.pickup_id', 'Pickup point fare is invalid. Check the transport fee setup.');
            }
        }

        // Check both room beds and the hostel intake. Distinct student counts
        // avoid consuming multiple beds for a multi-class student.
        $oldRoom = $row->hostel_room_id ?? ($session === $ctx->standard() ? $row->legacy_hostel_room_id : null);
        if ($roomId) {
            $room = $this->rooms($session, $student)->where('r.id', $roomId)->first();
            $this->ensure($room !== null, 'campus.hostel_room_id', 'Choose an existing hostel room.');
            if ($roomId !== (int) $oldRoom) {
                $this->ensure((int) $room->no_of_bed > (int) $room->occupied, 'campus.hostel_room_id', 'No bed is available in this room.');
                $this->ensure($room->intake === null || $room->intake === '' || (int) $room->intake <= 0 || (int) $room->intake > (int) $room->hostel_occupied,
                    'campus.hostel_room_id', 'Hostel intake limit has been reached.');
            }
        }

        $charges = $this->charges($enrollment);
        $retained = [];
        $remove = [];
        foreach ($charges as $charge) {
            $month = (int) $charge->transport_feemaster_id;
            if ((int) $charge->route_pickup_point_id === $pickupId && in_array($month, $monthIds, true)) {
                $this->ensure(! isset($retained[$month]), 'campus.month_ids', 'Duplicate transport fee assignments exist. Finance must review them before editing.');
                $retained[$month] = true;
            } else {
                $remove[] = (int) $charge->id;
            }
        }
        $this->ensure(! $this->linkedChargeIds($remove), 'campus.month_ids', 'Cannot remove or change a fee month with payment, receipt or processing history. Review it in Finance first.');
        // Guard duplicate monthly charges across multi-class enrollments.
        $otherMonths = DB::table('student_transport_fees as t')->join('student_session as e', 'e.id', '=', 't.student_session_id')
            ->where('e.student_id', $student)->where('e.session_id', $session)->where('e.is_leave', 0)->where('e.id', '!=', $enrollment)
            ->whereIn('t.transport_feemaster_id', $monthIds)->exists();
        $this->ensure(! $otherMonths, 'campus.month_ids', 'This student already has selected transport fee months in another class enrollment.');

        if ($remove) {
            DB::table('student_transport_fees')->where('student_session_id', $enrollment)->whereIn('id', $remove)->delete();
        }
        foreach ($monthIds as $monthId) {
            if (! isset($retained[$monthId])) {
                DB::table('student_transport_fees')->insert([
                    'student_session_id' => $enrollment, 'route_pickup_point_id' => $pickupId,
                    'transport_feemaster_id' => $monthId, 'generated_by' => request()->user()->staff_id,
                ]);
            }
        }
        DB::table('student_session')->where('id', $enrollment)->update(['vehroute_id' => $vehicleId, 'route_pickup_point_id' => $pickupId]);
        // A hostel bed is shared across a student's active class enrollments
        // in the same session, never across former/historical enrollments.
        DB::table('student_session')->where('student_id', $student)->where('session_id', $session)->where('is_leave', 0)
            ->update(['hostel_room_id' => $roomId]);
        if ($session === $ctx->standard()) {
            DB::table('students')->where('id', $student)->update(['hostel_room_id' => $roomId ?? 0]);
        }
        $ctx->audit('assign campus', 'student_session', $enrollment);
    }
}
