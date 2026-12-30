<?php

namespace App\Http\Controllers;

use App\Http\Requests\CollectPayment;
use App\Services\CashReport;
use App\Services\FeeLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentController
{
    public function index(Request $request, string $page, FeeLedger $ledger, CashReport $cash): JsonResponse
    {
        $range = $request->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d']);
        abort_if(($range['from'] ?? '') > ($range['to'] ?? '9999-12-31'), 422, 'Invalid date range.');

        return response()->json(in_array($page, ['balance', 'income-report', 'expense-report']) ? $cash->read($page, $range) : $ledger->read($page, $range));
    }

    public function cancel(Request $request, int $deposit, int $invoice, FeeLedger $ledger): JsonResponse
    {
        return response()->json($ledger->cancel($deposit, $invoice, $request->validate(['session' => 'required|integer', 'reason' => 'required|string|min:3|max:250'])));
    }

    public function store(CollectPayment $request, FeeLedger $ledger): JsonResponse
    {
        return response()->json($ledger->post($request->validated()), 201);
    }
}
