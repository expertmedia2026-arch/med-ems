<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\GeneralReportRequest;
use App\Models\Department;
use App\Services\GeneralReportService;
use Illuminate\Http\JsonResponse;

class GeneralReportController extends Controller
{
    public function __invoke(GeneralReportRequest $request, GeneralReportService $reports): JsonResponse
    {
        $data = $reports->indexData($request->validated());
        $data['departments'] = $data['departments']->map(fn (Department $department): array => [
            'id' => $department->id,
            'name' => $department->name,
        ])->values();
        $data['selectedDepartment'] = $data['selectedDepartment'] ? [
            'id' => $data['selectedDepartment']->id,
            'name' => $data['selectedDepartment']->name,
        ] : null;

        return response()->json(['data' => $data]);
    }
}
