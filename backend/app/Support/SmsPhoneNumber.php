<?php

namespace App\Support;

final class SmsPhoneNumber
{
    public static function normalize(?string $value): ?string
    {
        $number = preg_replace('/[\s()-]/', '', trim((string) $value));
        $dialCode = (string) config('services.school_sms.default_dial_code', '+91');

        if (preg_match('/^[0-9]{10}$/D', $number)) {
            if (! preg_match('/^\+[1-9][0-9]{0,2}$/D', $dialCode)) {
                return null;
            }

            if ($dialCode === '+91' && ! preg_match('/^[6-9][0-9]{9}$/D', $number)) {
                return null;
            }

            $number = $dialCode.$number;
        }

        return preg_match('/^\+[1-9][0-9]{7,14}$/D', $number) ? $number : null;
    }
}
