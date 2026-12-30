<?php

namespace App\Http\Controllers;

use App\Http\Requests\RecordRules;
use App\Services\FeeLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TransportFeePaymentController
{
    public function store(Request $request, FeeLedger $ledger): JsonResponse
    {
        $input = $request->validate([
            'session' => 'required|integer', 'transport' => 'required|integer|min:1',
            'revision' => 'required|integer|min:0', 'amount' => 'required|numeric|min:0.01|'.RecordRules::MONEY,
            'fine' => 'nullable|numeric|min:0|'.RecordRules::MONEY,
            'date' => 'nullable|date_format:Y-m-d|before_or_equal:today', 'mode' => 'required|in:Cash,Cheque,DD,Bank Transfer,UPI,Card',
            'description' => 'nullable|string|max:500', 'discount' => 'prohibited',
        ]);

        return response()->json($ledger->postTransport($input), 201);
    }
}
