<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\SchoolAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Timebox;
use Illuminate\Validation\ValidationException;

class PasswordController extends Controller
{
    public const RULE = ['required', 'string', 'min:12', 'max:72', 'confirmed', 'max_bytes:72'];

    public function forgot(Request $r, SchoolAccess $access): JsonResponse
    {
        $email = strtolower($r->validate(['email' => 'required|email|max:255'])['email']);
        if (! app()->environment('testing') && in_array(config('mail.default'), ['log', 'array', 'null'], true)) {
            return response()->json(['message' => 'Password recovery requires a configured mail service.'], 503);
        }
        (new Timebox)->call(function () use ($email, $access) {
            $user = User::where('email', $email)->first();
            if ($user && $access->context($user)) {
                Password::sendResetLink(['email' => $email]);
            }
        }, 500000);

        return response()->json(['message' => 'If the account is eligible, a reset link will be emailed.']);
    }

    public function reset(Request $r, SchoolAccess $access): JsonResponse
    {
        $data = $r->validate(['email' => 'required|email|max:255', 'token' => 'required|string|max:255', 'password' => self::RULE]);
        $data['email'] = strtolower($data['email']);
        DB::transaction(function () use ($data, $access) {
            $user = User::where('email', $data['email'])->lockForUpdate()->first();
            if (! $user || ! $access->context($user) || Password::reset($data, function (User $u, string $password) {
                $u->password = Hash::make($password);
                $u->save();
            }) !== Password::PASSWORD_RESET) {
                throw ValidationException::withMessages(['token' => 'Invalid or expired reset link.']);
            }
        });

        return response()->json(['message' => 'Password reset. Sign in with your new password.']);
    }

    public function change(Request $r, SchoolAccess $access): JsonResponse
    {
        $data = $r->validate(['current_password' => 'required|string|max:255', 'password' => [...self::RULE, 'different:current_password']]);
        $user = DB::transaction(function () use ($data, $r) {
            $u = User::whereKey($r->user()->id)->lockForUpdate()->firstOrFail();
            if (! Hash::check($data['current_password'], $u->password)) {
                throw ValidationException::withMessages(['current_password' => 'Incorrect current password.']);
            }
            $u->password = Hash::make($data['password']);
            $u->save();
            Password::deleteToken($u);

            return $u;
        });
        $r->user()->refresh();
        $r->session()->regenerate();
        $r->session()->put('school_stamp', $access->stamp($user));

        return response()->json(['message' => 'Password changed. Other sessions will require sign-in.']);
    }
}
