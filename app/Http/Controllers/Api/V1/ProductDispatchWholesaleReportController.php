<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ProductDispatch\ListProductDispatchWholesaleReportRequest;
use App\Services\OperationContextService;
use App\Services\ProductDispatchWholesaleReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class ProductDispatchWholesaleReportController extends Controller
{
    public function show(
        ListProductDispatchWholesaleReportRequest $request,
        OperationContextService $context,
        ProductDispatchWholesaleReportService $reports,
    ): JsonResponse {
        $report = DB::transaction(fn () => $reports->report(
            $context->companyId($request), $context->branch($request), $request->validated(),
        ));

        return response()->json(['data' => $report])->header('Cache-Control', 'private, no-store');
    }
}
