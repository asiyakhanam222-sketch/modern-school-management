<?php

namespace App\Http\Controllers;

use App\Services\LoginChallenge;
use App\Services\SchoolAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Timebox;

class AuthController extends Controller
{
    public function challenge(Request $r, LoginChallenge $challenge): JsonResponse
    {
        $portal = $r->validate(['portal' => 'required|string|in:staff,student,parent'])['portal'];

        return response()->json($challenge->issue($r, $portal))->header('Cache-Control', 'no-store');
    }

    public function login(Request $r, SchoolAccess $access): JsonResponse
    {
        abort_if(Auth::guard('web')->check(), 409, 'Sign out first.');
        $data = $r->validate(['login' => 'required|string|max:255', 'portal' => 'required|string|in:staff,student,parent', 'password' => 'required|string|max:255']);
        app(LoginChallenge::class)->verify($r, $data['portal']);
        $user = $access->resolve($data['login'], $data['portal']);
        $valid = (new Timebox)->call(fn () => $user && Hash::check($data['password'], $user->password), 300000);
        $context = $valid ? $access->context($user) : null;
        if (! $context || $context['portal'] !== $data['portal']) {
            $this->record($r, $user?->id, 'failed:'.$data['portal']);

            return response()->json(['message' => 'Invalid credentials or inactive account.'], 401);
        }
        $this->record($r, $user->id, $context['role']);
        Auth::guard('web')->login($user);
        $r->session()->regenerate();
        $r->session()->put(['school_stamp' => $access->stamp($user), 'school_portal' => $context['portal']]);

        return response()->json($context)->header('Cache-Control', 'no-store');
    }

    private function record(Request $r, ?int $id, string $role): void
    {
        DB::table('userlog')->insert(['user' => $id ? 'identity:'.$id : 'unknown', 'role' => mb_substr($role, 0, 100), 'ipaddress' => $r->ip(), 'user_agent' => substr(preg_replace('/[^ -~]/', '?', (string) $r->userAgent()), 0, 500), 'login_datetime' => now()]);
    }

    public function logout(Request $r): JsonResponse
    {
        Auth::guard('web')->logoutCurrentDevice();
        $r->session()->invalidate();
        $r->session()->regenerateToken();

        return response()->json(['message' => 'Signed out.']);
    }

    public function sessions(Request $r): JsonResponse
    {
        if (config('session.driver') !== 'database') {
            return response()->json([]);
        }

        return response()->json(DB::table(config('session.table'))->where('user_id', $r->user()->id)->where('last_activity', '>=', now()->subMinutes(config('session.lifetime'))->timestamp)->get(['id', 'ip_address', 'last_activity'])->map(fn ($row) => ['current' => hash_equals($r->session()->getId(), $row->id), 'ip' => $row->ip_address, 'last_activity' => $row->last_activity]));
    }

    public function revoke(Request $r): JsonResponse
    {
        abort_unless(config('session.driver') === 'database', 409);
        DB::table(config('session.table'))->where('user_id', $r->user()->id)->where('id', '!=', $r->session()->getId())->update(['payload' => '', 'last_activity' => 0]);

        return response()->json(['message' => 'Other sessions revoked.']);
    }
}
