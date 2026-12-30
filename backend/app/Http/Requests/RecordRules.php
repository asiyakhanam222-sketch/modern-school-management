<?php

namespace App\Http\Requests;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class RecordRules
{
    public const MONEY = 'regex:/^\d{1,8}(\.\d{1,2})?$/';

    public static function validate(array $fields, array $choices, array $input): array
    {
        $rules = [];
        foreach ($fields as $key => $spec) {
            [$title,$rule] = $spec;
            $rules[$key] = explode('|', $rule);
            if (isset($spec[2])) {
                $rules[$key][] = Rule::in(array_keys($choices[$spec[2]]));
            }
        }

        return Validator::make($input, $rules, [], array_map(fn ($s) => $s[0], $fields))->validate();
    }
}
