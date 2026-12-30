<?php

namespace App\Http\Controllers;

use App\Services\PersonnelService;

class PersonnelController extends RecordController
{
    public function __construct(PersonnelService $service)
    {
        parent::__construct($service);
    }
}
