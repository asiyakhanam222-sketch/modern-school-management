<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class PermissionController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['groups' => DB::table('permission_group')->get(), 'categories' => DB::table('permission_category')->get(), 'portal' => DB::table('permission_student')->get()]);
    }
}
