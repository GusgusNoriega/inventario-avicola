<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\ProductDispatch\ListProductDispatchReportRequest;
use App\Services\OperationContextService;
use App\Services\ProductDispatchGeneralReportService;
use App\Services\ProductDispatchReportPdf;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class ProductDispatchGeneralReportController extends Controller
{
    public function __construct(
        private readonly OperationContextService $context,
        private readonly ProductDispatchGeneralReportService $reports,
        private readonly ProductDispatchReportPdf $pdf,
    ) {}

    public function pdf(ListProductDispatchReportRequest $request): Response
    {
        $companyId = $this->context->companyId($request);
        $branch = $this->context->branch($request);
        $filters = $request->validated();
        $report = DB::transaction(fn (): array => $this->reports->report(
            $companyId,
            $branch,
            $filters['date_from'],
            $filters['date_to'],
            $filters['product_id'] ?? null,
            $filters['client_id'] ?? null,
        ));

        return $this->pdf->render(
            $companyId, $report, 'reports.product-dispatch-general',
            'Reporte general', 'reporte-general-despacho-productos', $request->boolean('preview'),
        );
    }
}
