<?php

namespace App\Http\Controllers;

use App\Services\FrontOfficeService;

class FrontOfficeController extends RecordController
{
    public function __construct(FrontOfficeService $service)
    {
        parent::__construct($service);
    }
}
