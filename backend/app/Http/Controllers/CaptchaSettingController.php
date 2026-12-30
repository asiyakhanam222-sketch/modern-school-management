<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CaptchaSettingController extends Controller
{
    private const NAMES = [
        'login' => 'Staff login',
        'userlogin' => 'Student and parent login',
        'admission' => 'Public online admission',
        'complain' => 'Public complaint',
        'contact_us' => 'Public contact us',
    ];

    private const CONNECTED = ['login', 'userlogin', 'admission', 'contact_us', 'complain'];

    public function __construct(private AcademicContext $context) {}

    private function authorizeSettings(): void
    {
        $user = $this->context->policy->user();
        abort_unless($user['portal'] === 'staff' && in_array('*', $user['permissions'], true), 403);
    }

    public function index(): JsonResponse
    {
        $this->authorizeSettings();

        return response()->json(['gd_available' => extension_loaded('gd'), 'rows' => DB::table('captcha')
            ->whereIn('name', array_keys(self::NAMES))->orderBy('id')->get(['name', 'status'])
            ->map(fn ($row) => [
                'code' => $row->name,
                'label' => self::NAMES[$row->name],
                'enabled' => (bool) $row->status,
                'connected' => in_array($row->name, self::CONNECTED, true),
            ])]);
    }

    public function update(Request $request): JsonResponse
    {
        $this->authorizeSettings();
        $data = $request->validate([
            'code' => 'required|in:'.implode(',', array_keys(self::NAMES)),
            'enabled' => 'required|boolean',
            'confirmed' => 'required|accepted',
        ]);
        if (! in_array($data['code'], self::CONNECTED, true)) {
            throw ValidationException::withMessages(['code' => 'This public form must be integrated before changing its CAPTCHA setting.']);
        }
        if ($data['enabled'] && ! extension_loaded('gd')) {
            throw ValidationException::withMessages(['enabled' => 'PHP GD is unavailable. Enable it before requiring login CAPTCHA.']);
        }
        DB::transaction(function () use ($data) {
            $row = DB::table('captcha')->where('name', $data['code'])->lockForUpdate()->firstOrFail();
            DB::table('captcha')->where('id', $row->id)->update(['status' => (int) $data['enabled']]);
            DB::table('logs')->insert([
                'action' => 'Update',
                'message' => 'System Settings / CAPTCHA / '.self::NAMES[$row->name].': '.($data['enabled'] ? 'enabled' : 'disabled'),
                'record_id' => (string) $row->id,
                'user_id' => request()->user()->staff_id,
                'ip_address' => request()->ip(),
                'created_at' => today(),
            ]);
        });

        return response()->json(['message' => 'CAPTCHA setting updated successfully.']);
    }
}
