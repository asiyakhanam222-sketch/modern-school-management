<?php

namespace App\Http\Controllers;

use App\Services\ParentMessenger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ParentMessageController
{
    public function index(string $channel, ParentMessenger $service): JsonResponse
    {
        return response()->json($channel === 'history' ? $service->history() : $service->form($channel));
    }

    public function store(string $channel, Request $request, ParentMessenger $service): JsonResponse
    {
        return response()->json($service->send($channel, $request->all()), 201);
    }
}
