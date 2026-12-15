<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\ProductDispatch\ListProductDispatchWholesaleReportRequest;
use App\Services\OperationContextService;
use App\Services\ProductDispatchReportPdf;
use App\Services\ProductDispatchWholesaleReportService;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class ProductDispatchWholesaleReportController extends Controller
{
    public function pdf(
        ListProductDispatchWholesaleReportRequest $request,
        OperationContextService $context,
        ProductDispatchWholesaleReportService $reports,
        ProductDispatchReportPdf $pdf,
    ): Response {
        $companyId = $context->companyId($request);
        $report = DB::transaction(fn () => $reports->report(
            $companyId, $context->branch($request), $request->validated(), export: true,
        ));
        $section = match ($report['section']) {
            'receipts' => 'entradas',
            'dispatches' => 'salidas',
            default => 'resumen',
        };

        return $pdf->render(
            $companyId, $report, 'reports.product-dispatch-wholesale',
            'Reporte mayorista · '.ucfirst($section), 'reporte-mayorista-'.$section, $request->boolean('preview'),
        );
    }
}
