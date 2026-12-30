<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class RoleController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(DB::table('roles')->orderBy('id')->get(['id', 'name', 'is_superadmin', 'is_system']));
    }

    public function grants(int $role): JsonResponse
    {
        abort_unless(DB::table('roles')->where('id', $role)->exists(), 404);

        return response()->json(DB::table('roles_permissions')->where('role_id', $role)->orderBy('id')->get());
    }
}
