<?php

namespace App\Http\Controllers;

use App\Services\FinanceService;

class FinanceController extends RecordController
{
    public function __construct(FinanceService $service)
    {
        parent::__construct($service);
    }
}
