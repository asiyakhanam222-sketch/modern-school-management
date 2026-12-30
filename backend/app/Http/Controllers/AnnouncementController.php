<?php

namespace App\Http\Controllers;

use App\Services\AnnouncementService;

class AnnouncementController extends RecordController
{
    public function __construct(AnnouncementService $service)
    {
        parent::__construct($service);
    }
}
