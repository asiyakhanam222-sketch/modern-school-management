<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LoginChallenge
{
    private function required(string $portal): bool
    {
        return (bool) DB::table('captcha')->where('name', match ($portal) {
            'staff' => 'login', 'admission' => 'admission', 'contact_us' => 'contact_us', 'complain' => 'complain', default => 'userlogin'
        })->value('status');
    }

    public function issue(Request $request, string $portal): array
    {
        if (! $this->required($portal)) {
            return ['image' => null];
        }
        abort_unless(extension_loaded('gd'), 503, 'Login challenge unavailable.');
        $code = (string) random_int(100000, 999999);
        $request->session()->put('captcha.'.$portal, ['hash' => hash_hmac('sha256', $code, config('app.key')), 'expires' => now()->addMinutes(3)->timestamp]);
        $img = imagecreatetruecolor(150, 42);
        imagefill($img, 0, 0, imagecolorallocate($img, 248, 248, 240));
        $ink = imagecolorallocate($img, 25, 41, 76);
        $noise = imagecolorallocate($img, 159, 170, 187);
        for ($i = 0; $i < 12; $i++) {
            imageline($img, 0, random_int(0, 41), 149, random_int(0, 41), $noise);
        }
        foreach (str_split($code) as $i => $digit) {
            imagestring($img, 5, 12 + $i * 23, random_int(5, 20), $digit, $ink);
        }
        ob_start();
        imagepng($img);

        return ['image' => 'data:image/png;base64,'.base64_encode(ob_get_clean())];
    }

    public function verify(Request $request, string $portal): void
    {
        abort_if(in_array($portal, ['staff', 'student', 'parent'], true) && DB::table('permission_group')->where('short_code', 'google_authenticator')->where('is_active', 1)->exists(), 503, 'The configured second factor requires integration.');
        if (! $this->required($portal)) {
            return;
        }
        $challenge = $request->session()->pull('captcha.'.$portal);
        $input = $request->input('captcha');
        if (! $challenge || $challenge['expires'] <= now()->timestamp || ! is_string($input) || ! hash_equals($challenge['hash'], hash_hmac('sha256', $input, config('app.key')))) {
            throw ValidationException::withMessages(['captcha' => 'Incorrect or expired verification code.']);
        }
    }
}
