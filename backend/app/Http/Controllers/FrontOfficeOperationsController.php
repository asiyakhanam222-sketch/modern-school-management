<?php

namespace App\Http\Controllers;

use App\Models\FrontOfficeRecord;
use App\Services\FrontOfficeOperations;
use App\Services\FrontOfficeService;
use App\Services\ReportExport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FrontOfficeOperationsController extends Controller
{
    public function __construct(private FrontOfficeOperations $service) {}

    public function index(Request $request, string $resource): JsonResponse
    {
        return response()->json($this->service->index($request, $resource));
    }

    public function export(Request $request, string $resource, string $format, FrontOfficeService $setup, ReportExport $export)
    {
        $limit = $format === 'pdf' ? 1000 : 5000;
        if (isset(FrontOfficeRecord::definitions()[$resource])) {
            $data = $setup->index($resource);
            $search = $request->validate(['q' => 'nullable|string|max:100'])['q'] ?? '';
            $rows = collect($data['rows'])->map(function ($row) use ($data) {
                $result = [];
                foreach ($data['fields'] as $key => $field) {
                    $result[$field[0]] = $row->$key ?? '';
                }

                return $result;
            })->filter(fn ($row) => str_contains(mb_strtolower(implode(' ', $row)), mb_strtolower($search)))->values()->all();
            abort_if(count($rows) > $limit, 422, 'Too many records to export. Narrow the filters and try again.');
            $filters = [];
        } else {
            [$rows, $filters] = $this->service->exportRows($request, $resource, $limit);
        }
        abort_if(! $rows, 422, 'No matching records to export.');
        $name = 'front-office-'.$resource;

        if ($format === 'csv') {
            return response()->streamDownload(function () use ($rows) {
                $output = fopen('php://output', 'w');
                fwrite($output, "\xEF\xBB\xBF");
                fputcsv($output, array_keys($rows[0]), ',', '"', '');
                foreach ($rows as $row) {
                    $cells = array_map(function ($value) {
                        $value = str_replace(["\t", "\r", "\n"], ' ', (string) $value);

                        return preg_match('/^\s*[=+\-@]/', $value) ? "'".$value : $value;
                    }, $row);
                    fputcsv($output, $cells, ',', '"', '');
                }
                fclose($output);
            }, $name.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        return $export->download($name, $format, ['rows' => $rows], $filters);
    }

    public function show(string $resource, int $id): JsonResponse
    {
        return response()->json($this->service->show($resource, $id));
    }

    public function store(Request $request, string $resource): JsonResponse
    {
        return response()->json($this->service->save($request, $resource), 201);
    }

    public function update(Request $request, string $resource, int $id): JsonResponse
    {
        return response()->json($this->service->save($request, $resource, $id));
    }

    public function destroy(string $resource, int $id): JsonResponse
    {
        return response()->json($this->service->delete($resource, $id));
    }

    public function attachment(string $resource, int $id)
    {
        return $this->service->download($resource, $id);
    }

    public function contactMatch(Request $request): JsonResponse
    {
        return response()->json($this->service->contactMatch($request));
    }

    public function followUps(int $id): JsonResponse
    {
        return response()->json($this->service->followUps($id));
    }

    public function addFollowUp(Request $request, int $id): JsonResponse
    {
        return response()->json($this->service->addFollowUp($request, $id), 201);
    }

    public function deleteFollowUp(int $id, int $followUp): JsonResponse
    {
        return response()->json($this->service->deleteFollowUp($id, $followUp));
    }
}
