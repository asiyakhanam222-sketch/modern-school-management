<?php

namespace App\Http\Controllers;

use App\Services\DashboardOverview;
use App\Services\StudentRegister;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class DashboardController
{
    public function show(StudentRegister $register): JsonResponse
    {
        $ctx = $register->context;
        $session = $ctx->current();
        $result = ['session_id' => $session, 'date' => today()->toDateString()];
        if (! $session || $ctx->policy->user()['portal'] !== 'staff') {
            return response()->json($result);
        }
        if ($ctx->policy->has('student.view')) {
            $result['enrollment'] = $register->enrolled()->distinct()->count('s.id');
        }
        if ($ctx->policy->has('student_attendance.view')) {
            $result['attendance'] = $register->enrolled()
                ->join('student_attendences as a', 'a.student_session_id', '=', 'e.id')
                ->join('attendence_type as t', 't.id', '=', 'a.attendence_type_id')
                ->whereDate('a.date', today())->groupBy('t.type')->orderBy('t.type')
                ->select('t.type')->selectRaw('count(distinct student_session_id) as total')->get();
        }
        if ($ctx->policy->has('collect_fees.view')) {
            $result['deposits'] = $register->enrolled()
                ->join('student_fees_master as m', 'm.student_session_id', '=', 'e.id')
                ->join('student_fees_deposite as d', 'd.student_fees_master_id', '=', 'm.id')
                ->whereNotNull('d.amount_detail')->whereNotIn('d.amount_detail', ['', '{}', '[]', 'null'])
                ->distinct()->count('e.id');
        }

        return response()->json($result);
    }

    public function overview(Request $request, DashboardOverview $overview): JsonResponse
    {
        return response()->json($overview->read($request));
    }

    private function staffNotices()
    {
        $school = request()->attributes->get('school');
        abort_unless($school['portal'] === 'staff', 403);
        $staff = (int) request()->user()->staff_id;
        $role = DB::table('staff_roles')->where('staff_id', $staff)->orderBy('id')->value('role_id');
        abort_unless($role, 403);

        return DB::table('send_notification as n')->whereDate('n.publish_date', '<=', today())
            ->whereIn('n.visible_staff', ['yes', 'Yes'])
            ->whereIn('n.id', DB::table('notification_roles')->where('role_id', $role)->select('send_notification_id'));
    }

    public function unread(): JsonResponse
    {
        $staff = (int) request()->user()->staff_id;
        $rows = $this->staffNotices()->where(fn ($q) => $q->whereNull('n.created_id')->orWhere('n.created_id', '!=', $staff))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('read_notification as r')->where('r.staff_id', $staff)->whereColumn('r.notification_id', 'n.id'))
            ->orderByDesc('n.publish_date')->orderByDesc('n.id')->limit(10)->get(['n.id', 'n.title', 'n.publish_date']);

        return response()->json(['notices' => $rows->map(fn ($n) => ['ref' => Crypt::encryptString('dashboard-notice:'.$n->id), 'title' => $n->title, 'date' => $n->publish_date])]);
    }

    public function readNotice(Request $request): JsonResponse
    {
        $ref = $request->query('ref');
        abort_unless(is_string($ref) && strlen($ref) <= 1024, 404);
        try {
            $decoded = Crypt::decryptString($ref);
        } catch (DecryptException) {
            abort(404);
        }
        abort_unless(preg_match('/^dashboard-notice:([1-9][0-9]{0,9})$/D', $decoded, $match), 404);
        $notice = $this->staffNotices()->where('n.id', (int) $match[1])->firstOrFail(['n.id']);
        $staff = (int) request()->user()->staff_id;
        DB::transaction(function () use ($staff, $notice) {
            DB::table('staff')->where('id', $staff)->lockForUpdate()->firstOrFail();
            DB::table('read_notification')->updateOrInsert(['staff_id' => $staff, 'notification_id' => $notice->id], ['is_active' => 'yes']);
        });

        return response()->json(['message' => 'Notice marked as read.']);
    }

    public function notices(): JsonResponse
    {
        $school = request()->attributes->get('school');
        $portal = $school['portal'];
        $q = DB::table('send_notification as n')->whereDate('n.publish_date', '<=', today())
            ->whereIn('n.visible_'.$portal, ['yes', 'Yes']);
        if ($portal === 'staff') {
            $role = DB::table('staff_roles')->where('staff_id', request()->user()->staff_id)->orderBy('id')->value('role_id');
            abort_unless($role, 403);
            $q->whereIn('n.id', DB::table('notification_roles')->where('role_id', $role)->select('send_notification_id'));
        }

        return response()->json($q->orderByDesc('n.publish_date')->orderByDesc('n.id')->paginate(10, ['n.id', 'n.title', 'n.publish_date', 'n.message'])
            ->through(function ($row) {
                $row->message = html_entity_decode(strip_tags((string) $row->message));

                return $row;
            }));
    }
}
