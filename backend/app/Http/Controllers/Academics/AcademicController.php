<?php

namespace App\Http\Controllers\Academics;

use App\Http\Controllers\Controller;
use App\Http\Requests\AcademicRequest;
use App\Http\Resources\AcademicResource;
use App\Services\Academics\AcademicRead;
use App\Services\Academics\AcademicWrite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

abstract class AcademicController extends Controller
{
    public function __construct(protected AcademicRead $read, protected AcademicWrite $write) {}

    public function index(Request $request): JsonResponse
    {
        $this->read->ctx->policy->require(static::MODULE);

        return AcademicResource::collection($this->read->list(static::MODULE, $request))->response();
    }

    public function options(): JsonResponse
    {
        $this->read->ctx->policy->require(static::MODULE);

        return response()->json($this->read->options(static::MODULE));
    }

    public function show(int $id): JsonResponse
    {
        $this->read->ctx->policy->require(static::MODULE);

        return (new AcademicResource($this->read->one(static::MODULE, $id)))->response();
    }

    public function store(AcademicRequest $request): JsonResponse
    {
        return response()->json($this->write->run(static::MODULE, null, $request->validated()), 201);
    }

    public function batch(AcademicRequest $request): JsonResponse
    {
        return response()->json($this->write->run(static::MODULE, null, $request->validated()));
    }

    public function update(AcademicRequest $request, int $id): JsonResponse
    {
        return response()->json($this->write->run(static::MODULE, $id, $request->validated()));
    }

    public function destroy(int $id): JsonResponse
    {
        $this->read->ctx->policy->require(static::MODULE, 'delete');

        return response()->json($this->write->run(static::MODULE, $id, [], true));
    }
}
