<?php

namespace App\Http\Controllers;

use App\Services\ExaminationService;

class ExaminationController extends RecordController
{
    public function __construct(ExaminationService $service)
    {
        parent::__construct($service);
    }
}
