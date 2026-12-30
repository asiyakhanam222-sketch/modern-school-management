<?php

namespace App\Http\Controllers;

use App\Services\StudentMasterService;

class StudentMasterController extends RecordController
{
    public function __construct(StudentMasterService $service)
    {
        parent::__construct($service);
    }
}
