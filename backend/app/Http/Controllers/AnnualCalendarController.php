<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicReference;
use App\Services\ReportExport;
use App\Services\StudentRegister;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AnnualCalendarController extends Controller
{
    public function __construct(private StudentRegister $register, private AcademicReference $refs) {}

    private function ref(string $kind, int $id): string
    {
        return $this->refs->make('annual-calendar-'.$kind, $id);
    }

    private function resolve(string $kind, mixed $ref): int
    {
        return $this->refs->resolve('annual-calendar-'.$kind, $ref);
    }

    private function grant(string $kind): string
    {
        abort_unless(in_array($kind, ['events', 'types']), 404);

        return $kind === 'events' ? 'annual_calendar' : 'holiday_type';
    }

    private function check(bool $ok, string $msg): void
    {
        if (! $ok) {
            throw ValidationException::withMessages(['record' => $msg]);
        }
    }

    private function actions(string $grant): array
    {
        $this->register->authorize($grant.'.view');

        return array_values(array_filter(['add', 'edit', 'delete'], fn ($a) => $this->register->context->policy->has($grant.'.'.$a)));
    }

    private function types()
    {
        return DB::table('holiday_type')->orderByDesc('is_default')->orderBy('type');
    }

    private function query()
    {
        return DB::table('annual_calendar as a')->leftJoin('holiday_type as h', 'h.id', '=', 'a.holiday_type')->leftJoin('staff as s', 's.id', '=', 'a.created_by')->where('a.session_id', $this->register->context->required());
    }

    private function event(object $r, bool $hideOtherCreators, int $staffId): array
    {
        $hide = $hideOtherCreators && (int) $r->created_by !== $staffId;

        return ['ref' => $this->ref('event', $r->id), 'type_ref' => $r->holiday_type ? $this->ref('type', $r->holiday_type) : null, 'type' => $r->type ?? 'Unknown type', 'from_date' => substr((string) $r->from_date, 0, 10), 'to_date' => substr((string) $r->to_date, 0, 10), 'description' => trim(html_entity_decode(strip_tags($r->description ?? ''))), 'created_by' => $hide ? '—' : trim(($r->name ?? '').' '.($r->surname ?? '')).($r->employee_id ? ' ('.$r->employee_id.')' : ''), 'front_site' => (bool) $r->front_site, 'active' => (bool) $r->is_active, 'color' => preg_match('/^#[0-9a-fA-F]{6}$/', $r->holiday_color ?? '') ? $r->holiday_color : '#008000'];
    }

    public function index(Request $r, string $kind): JsonResponse
    {
        return response()->json($this->indexData($r, $kind));
    }

    private function indexData(Request $r, string $kind): array
    {
        $grant = $this->grant($kind);
        $actions = $this->actions($grant);
        $v = $r->validate(['q' => 'nullable|string|max:150', 'type' => 'nullable|string|max:250', 'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from', 'page' => 'nullable|integer|min:1|max:100000', 'front' => 'nullable|in:yes,no']);
        $types = $this->types()->get()->map(fn ($h) => ['ref' => $this->ref('type', $h->id), 'name' => $h->type, 'default' => (bool) $h->is_default])->all();
        if ($kind === 'types') {
            $q = $this->types()->when(! empty($v['q']), fn ($q) => $q->where('type', 'like', '%'.$v['q'].'%'));
        } else {
            $q = $this->query()->when(! empty($v['q']), fn ($q) => $q->where(fn ($x) => $x->where('a.description', 'like', '%'.$v['q'].'%')->orWhere('h.type', 'like', '%'.$v['q'].'%')));
            if (! empty($v['type'])) {
                $q->where('a.holiday_type', $this->resolve('type', $v['type']));
            }
            if (! empty($v['from'])) {
                $q->whereDate('a.to_date', '>=', $v['from']);
            }
            if (! empty($v['to'])) {
                $q->whereDate('a.from_date', '<=', $v['to']);
            }
            if (isset($v['front'])) {
                $q->where('a.front_site', $v['front'] === 'yes' ? 1 : 0);
            }
            $q->orderByDesc('a.from_date')->orderByDesc('a.id');
        }
        $total = $q->count();
        $last = max(1, (int) ceil($total / 25));
        $page = min($v['page'] ?? 1, $last);
        if ($kind === 'types') {
            $pageTypes = $q->forPage($page, 25)->get();
            $counts = DB::table('annual_calendar')->whereIn('holiday_type', $pageTypes->pluck('id'))->selectRaw('holiday_type, COUNT(*) AS used')->groupBy('holiday_type')->pluck('used', 'holiday_type');
            $rows = $pageTypes->map(fn ($h) => ['ref' => $this->ref('type', $h->id), 'name' => $h->type, 'default' => (bool) $h->is_default, 'used' => (int) ($counts[$h->id] ?? 0)])->all();
        } else {
            $hideOtherCreators = ! $this->register->context->policy->has('*') && DB::table('sch_settings')->value('superadmin_restriction') === 'disabled';
            $staffId = (int) $r->user()->staff_id;
            $rows = $q->forPage($page, 25)->get(['a.*', 'h.type', 's.name', 's.surname', 's.employee_id'])->map(fn ($row) => $this->event($row, $hideOtherCreators, $staffId))->all();
        }
        $session = $this->register->context->current();

        return ['rows' => $rows, 'types' => $types, 'actions' => $actions, 'total' => $total, 'page' => $page, 'last_page' => $last, 'session_ref' => $session ? $this->ref('session', $session) : null, 'session_label' => $session ? DB::table('academic_sessions')->where('id', $session)->value('session') : null, 'today' => today()->toDateString()];
    }

    public function change(Request $r, string $kind): JsonResponse
    {
        $grant = $this->grant($kind);
        $this->register->authorize($grant.'.view');
        $ref = $r->query('ref');
        $id = $ref ? $this->resolve($kind === 'types' ? 'type' : 'event', $ref) : null;
        $delete = $r->isMethod('DELETE');
        abort_if(($delete || $r->isMethod('PATCH')) && ! $id, 404);
        $this->register->authorize($grant.'.'.($delete ? 'delete' : ($id ? 'edit' : 'add')));
        $rules = ['confirmed' => 'accepted'];
        if ($kind === 'events') {
            $rules += ['session_ref' => 'required|string'];
        }
        if (! $delete) {
            $rules += $kind === 'types' ? ['name' => 'required|string|max:255'] : ['type_ref' => 'required|string', 'from_date' => 'required|date_format:Y-m-d', 'to_date' => 'required|date_format:Y-m-d|after_or_equal:from_date', 'description' => 'required|string|max:10000', 'front_site' => 'required|boolean'];
        }
        $v = $r->validate($rules);

        return response()->json(DB::transaction(function () use ($kind, $v, $id, $delete) {
            $ctx = $this->register->context;
            $ctx->lock();
            if ($kind === 'types') {
                $old = $id ? DB::table('holiday_type')->where('id', $id)->lockForUpdate()->firstOrFail() : null;
                $this->check(! $old || ! $old->is_default, 'Default holiday types cannot be changed.');
                if ($delete) {
                    $this->check(! DB::table('annual_calendar')->where('holiday_type', $id)->exists(), 'Holiday type is linked to calendar records.');
                    DB::table('holiday_type')->where('id', $id)->delete();
                } else {
                    $name = trim($v['name']);
                    $this->check($name !== '' && ! DB::table('holiday_type')->whereRaw('LOWER(TRIM(type)) = LOWER(?)', [$name])->when($id, fn ($q) => $q->where('id', '!=', $id))->exists(), 'Holiday type already exists.');
                    if ($id) {
                        DB::table('holiday_type')->where('id', $id)->update(['type' => $name]);
                    } else {
                        $id = DB::table('holiday_type')->insertGetId(['type' => $name, 'is_default' => 0]);
                    }
                }
            } else {
                $session = $ctx->required();
                abort_unless($this->resolve('session', $v['session_ref']) === $session, 409, 'Academic session changed. Reload.');
                $old = $id ? DB::table('annual_calendar')->where('id', $id)->where('session_id', $session)->lockForUpdate()->firstOrFail() : null;
                if ($delete) {
                    DB::table('annual_calendar')->where('id', $id)->delete();
                } else {
                    $type = $this->resolve('type', $v['type_ref']);
                    DB::table('holiday_type')->where('id', $type)->firstOrFail();
                    $d = ['holiday_type' => $type, 'from_date' => $v['from_date'].' 00:00:00', 'to_date' => $v['to_date'].' 23:59:00', 'description' => trim($v['description']), 'front_site' => $v['front_site'] ? 1 : 0, 'updated_at' => now()];
                    $this->check($d['description'] !== '', 'Description is required.');
                    if ($old) {
                        DB::table('annual_calendar')->where('id', $id)->update($d);
                    } else {
                        $id = DB::table('annual_calendar')->insertGetId($d + ['session_id' => $session, 'created_by' => request()->user()->staff_id, 'holiday_color' => '#008000', 'is_active' => 1, 'created_at' => now()]);
                    }
                }
            }
            $ctx->audit($delete ? 'delete' : ($old ? 'update' : 'create'), 'annual calendar '.$kind, $id);

            return ['message' => $delete ? 'Record deleted' : 'Record saved', 'ref' => $this->ref($kind === 'types' ? 'type' : 'event', $id)];
        }));
    }

    public function export(Request $r, string $kind, string $format, ReportExport $export)
    {
        $d = $this->indexData($r, $kind);
        $rows = array_map(fn ($row) => $kind === 'types' ? ['Holiday type' => $row['name'], 'Default' => $row['default'] ? 'Yes' : 'No', 'Calendar records' => $row['used']] : ['From' => $row['from_date'], 'To' => $row['to_date'], 'Type' => $row['type'], 'Description' => $row['description'], 'Created by' => $row['created_by'], 'Front site' => $row['front_site'] ? 'Yes' : 'No'], $d['rows']);

        return $export->download('annual-calendar-'.$kind,$format,['rows' => $rows],[]);
    }
}
