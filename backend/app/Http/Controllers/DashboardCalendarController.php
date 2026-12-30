<?php

namespace App\Http\Controllers;

use App\Services\StudentRegister;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class DashboardCalendarController
{
    private function identity(StudentRegister $register, string $action = 'view'): array
    {
        $register->authorize('calendar_to_do_list.view');
        $register->authorize('calendar_to_do_list.'.$action);
        $staff = (int) request()->user()->staff_id;
        $role = (int) DB::table('staff_roles')->where('staff_id', $staff)->orderBy('id')->value('role_id');
        abort_unless($role, 403);

        return [$staff, $role];
    }

    private function visible(int $staff, int $role)
    {
        return DB::table('events')->where(fn ($q) => $q
            ->whereIn('event_type', ['public', 'protected'])
            ->orWhere(fn ($n) => $n->where('event_type', 'sameforall')->where('event_for', $role))
            ->orWhere(fn ($n) => $n->where('event_type', 'private')->where('event_for', $staff))
            ->orWhere(fn ($n) => $n->where('event_type', 'task')->where('event_for', $staff)->where('role_id', $role)));
    }

    private function canManage(object $event, int $staff, int $role, StudentRegister $register): bool
    {
        if (in_array($event->event_type, ['private', 'task'], true)) {
            return (int) $event->event_for === $staff;
        }

        return $register->context->policy->has('*') || (int) $event->role_id === $role || ($event->event_type === 'sameforall' && (int) $event->event_for === $role);
    }

    private function resolve(Request $request): int
    {
        $ref = $request->query('ref');
        abort_unless(is_string($ref) && strlen($ref) <= 1024, 404);
        try {
            $value = Crypt::decryptString($ref);
        } catch (DecryptException) {
            abort(404);
        }
        abort_unless(preg_match('/^dashboard-event:([1-9][0-9]{0,9})$/D', $value, $m), 404);

        return (int) $m[1];
    }

    private function color(mixed $value): string
    {
        return is_string($value) && preg_match('/^#[0-9a-fA-F]{6}$/D', $value) ? $value : '#486C8B';
    }

    public function index(Request $request, StudentRegister $register): JsonResponse
    {
        [$staff,$role] = $this->identity($register);
        $d = $request->validate(['month' => ['required', 'regex:/^(19[0-9]{2}|20[0-9]{2}|21[0-9]{2}|2200)-(0[1-9]|1[0-2])$/D']]);
        $start = CarbonImmutable::createFromFormat('!Y-m', $d['month']);
        $a = $start->toDateTimeString();
        $b = $start->endOfMonth()->endOfDay()->toDateTimeString();
        $policy = $register->context->policy;
        $rows = $this->visible($staff, $role)->where('start_date', '<=', $b)->where('end_date', '>=', $a)
            ->orderBy('start_date')->get()->map(fn ($r) => [
                'ref' => Crypt::encryptString('dashboard-event:'.$r->id), 'title' => $r->event_title,
                'description' => html_entity_decode(strip_tags((string) $r->event_description)),
                'start' => $r->start_date, 'end' => $r->end_date, 'type' => $r->event_type, 'color' => $this->color($r->event_color),
                'completed' => $r->event_type === 'task' && $r->is_active === 'yes',
                'can_edit' => $policy->has('calendar_to_do_list.edit') && $this->canManage($r, $staff, $role, $register),
                'can_delete' => $policy->has('calendar_to_do_list.delete') && $this->canManage($r, $staff, $role, $register),
            ])->all();
        $session = $register->context->current();
        if ($session) {
            $holidays = DB::table('annual_calendar as a')->leftJoin('holiday_type as h', 'h.id', '=', 'a.holiday_type')
                ->where('a.session_id', $session)->where('a.holiday_type', '!=', 0)->whereDate('a.from_date', '<=', $start->endOfMonth())->whereDate('a.to_date', '>=', $start)
                ->get(['h.type', 'a.from_date', 'a.to_date', 'a.description', 'a.holiday_color']);
            foreach ($holidays as $h) {
                $rows[] = ['ref' => null, 'title' => $h->type ?? 'School holiday', 'description' => html_entity_decode(strip_tags((string) $h->description)),
                    'start' => $h->from_date, 'end' => $h->to_date, 'type' => 'holiday', 'color' => $this->color($h->holiday_color), 'completed' => false, 'can_edit' => false, 'can_delete' => false];
            }
        }

        return response()->json(['month' => $d['month'], 'events' => $rows, 'can_add' => $policy->has('calendar_to_do_list.add')]);
    }

    private function fields(Request $request, int $staff, int $role): array
    {
        $d = $request->validate(['title' => 'required|string|max:200', 'description' => 'nullable|string|max:4000',
            'start' => 'required|date_format:Y-m-d\TH:i', 'end' => 'required|date_format:Y-m-d\TH:i|after_or_equal:start',
            'type' => 'required|in:private,public,sameforall,protected,task', 'color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/D'], 'completed' => 'nullable|boolean']);
        $kind = $d['type'];

        return ['event_title' => $d['title'], 'event_description' => $d['description'] ?? '',
            'start_date' => str_replace('T', ' ', $d['start']).':00', 'end_date' => str_replace('T', ' ', $d['end']).':00',
            'event_type' => $kind, 'event_color' => $d['color'], 'event_for' => match ($kind) {
                'private','task' => $staff,'public' => 0,default => $role
            },
            'role_id' => $role, 'is_active' => $kind === 'task' ? (! empty($d['completed']) ? 'yes' : 'no') : 'yes'];
    }

    public function store(Request $request, StudentRegister $register): JsonResponse
    {
        [$staff,$role] = $this->identity($register, 'add');
        $fields = $this->fields($request, $staff, $role);
        DB::transaction(function () use ($fields, $register) {
            $id = DB::table('events')->insertGetId($fields);
            $register->context->audit('create', 'dashboard calendar', $id);
        });

        return response()->json(['message' => 'Event added.'], 201);
    }

    public function update(Request $request, StudentRegister $register): JsonResponse
    {
        [$staff,$role] = $this->identity($register, 'edit');
        $id = $this->resolve($request);
        $fields = $this->fields($request, $staff, $role);
        DB::transaction(function () use ($staff, $role, $id, $fields, $register) {
            $event = $this->visible($staff, $role)->where('id', $id)->lockForUpdate()->firstOrFail();
            abort_unless($this->canManage($event, $staff, $role, $register), 403);
            DB::table('events')->where('id', $id)->update($fields);
            $register->context->audit('update', 'dashboard calendar', $id);
        });

        return response()->json(['message' => 'Event updated.']);
    }

    public function destroy(Request $request, StudentRegister $register): JsonResponse
    {
        [$staff,$role] = $this->identity($register, 'delete');
        $id = $this->resolve($request);
        $request->validate(['confirmed' => 'required|accepted']);
        DB::transaction(function () use ($staff, $role, $id, $register) {
            $event = $this->visible($staff, $role)->where('id', $id)->lockForUpdate()->firstOrFail();
            abort_unless($this->canManage($event,$staff,$role,$register),403);
            DB::table('events')->where('id',$id)->delete();
            $register->context->audit('delete','dashboard calendar',$id);
        });

        return response()->json(['message' => 'Event deleted.']);
    }
}
