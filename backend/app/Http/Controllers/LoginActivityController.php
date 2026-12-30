<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LoginActivityController extends Controller
{
    public function index(Request $r): JsonResponse
    {
        $q = DB::table('userlog')->where('user', 'like', 'identity:%')->orderByDesc('id');
        if ($r->routeIs('mine')) {
            $q->where('user', 'identity:'.$r->user()->id);
        } else {
            $q->orWhere('user', 'unknown');
        }

        return response()->json($q->simplePaginate(25));
    }
}
