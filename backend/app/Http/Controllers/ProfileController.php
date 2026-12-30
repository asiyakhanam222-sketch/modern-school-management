<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ProfileController extends Controller
{
    public function show(Request $r): JsonResponse
    {
        return response()->json($this->showData($r));
    }

    private function showData(Request $r)
    {
        return $r->attributes->get('school');
    }

    public function update(Request $r): JsonResponse
    {
        $data = $r->validate(['name' => 'required|string|max:100']);
        if ($data['name'] !== $r->user()->name && ! preg_match('/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u', $data['name'])) {
            throw ValidationException::withMessages(['name' => 'Use letters, spaces, apostrophes, periods or hyphens.']);
        }
        $r->user()->update($data);

        return response()->json(array_replace($this->showData($r), ['name' => $r->user()->name]));
    }

    public function child(Request $r): JsonResponse
    {
        $id = (int) $r->validate(['student_id' => 'required|integer'])['student_id'];
        $context = $this->showData($r);
        abort_unless($context['portal'] === 'parent' && in_array($id, array_column($context['children'], 'id'), true), 403);
        $r->session()->put('child', $id);

        return response()->json(['selected_student_id' => $id]);
    }
}
