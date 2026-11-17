<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreStandalonePharmacySaleRequest;
use App\Http\Resources\Api\V1\DrugResource;
use App\Http\Resources\Api\V1\PharmacySaleResource;
use App\Models\DrugStockBatch;
use App\Models\PharmacySale;
use App\Services\StandalonePharmacySaleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class StandalonePharmacySaleController extends Controller
{
    public function index(Request $request, StandalonePharmacySaleService $sales): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
        ]);
        $data = $sales->dashboardData($filters);

        return PharmacySaleResource::collection($data['sales'])->additional([
            'filters' => $data['filters'],
            'range_label' => $data['rangeLabel'],
            'summary' => $data['todaySummary'],
            'expiry_alerts' => [
                'expired' => $data['expiredBatches']->map(fn (DrugStockBatch $batch): array => $this->batchData($batch))->all(),
                'expiring_soon' => $data['expiringSoonBatches']->map(fn (DrugStockBatch $batch): array => $this->batchData($batch))->all(),
            ],
        ]);
    }

    public function products(StandalonePharmacySaleService $sales): AnonymousResourceCollection
    {
        return DrugResource::collection($sales->productsForSale());
    }

    public function store(
        StoreStandalonePharmacySaleRequest $request,
        StandalonePharmacySaleService $sales,
    ): JsonResponse {
        $sale = $sales->createSale($request->validated(), $request->user()->id);

        return (new PharmacySaleResource($sale))->response()->setStatusCode(201);
    }

    public function show(PharmacySale $sale): PharmacySaleResource
    {
        return new PharmacySaleResource($sale->load(['items', 'seller']));
    }

    /** @return array<string, mixed> */
    private function batchData(DrugStockBatch $batch): array
    {
        return [
            'id' => $batch->id,
            'drug_id' => $batch->drug_id,
            'drug' => $batch->drug?->display_name,
            'batch_number' => $batch->batch_number,
            'quantity_remaining' => $batch->quantity_remaining,
            'expiry_date' => $batch->expiry_date->toDateString(),
            'days_to_expiry' => today()->diffInDays($batch->expiry_date, false),
        ];
    }
}
