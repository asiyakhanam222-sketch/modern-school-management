<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CollectPayment extends FormRequest
{
    public function rules(): array
    {
        return [
            'session' => 'required|integer', 'master' => 'required|integer|min:1', 'line' => 'required|integer|min:1',
            'revision' => 'required|integer|min:0', 'amount' => 'required|numeric|min:0|'.RecordRules::MONEY,
            'fine' => 'nullable|numeric|min:0|'.RecordRules::MONEY, 'discount' => 'nullable|integer|min:1',
            'date' => 'nullable|date_format:Y-m-d|before_or_equal:today', 'mode' => 'required|in:Cash,Cheque,DD,Bank Transfer,UPI,Card', 'description' => 'nullable|string|max:500',
        ];
    }
}
