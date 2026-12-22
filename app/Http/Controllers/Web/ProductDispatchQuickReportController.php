<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\ProductDispatch\ProductDispatchQuickReportRequest;
use App\Services\OperationContextService;
use App\Services\ProductDispatchQuickReportService;
use App\Services\ProductDispatchReportLinks;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ProductDispatchQuickReportController extends Controller
{
    public function __construct(
        private readonly OperationContextService $context,
        private readonly ProductDispatchQuickReportService $reports,
        private readonly ProductDispatchReportLinks $links,
    ) {}

    public function index(ProductDispatchQuickReportRequest $request): Response
    {
        $branch = $this->context->branch($request);
        $filters = $request->validated();

        return response()->view('despacho-productos-reportes-rapidos', [
            'branch' => $branch,
            'filters' => $filters,
            'stations' => ProductDispatchQuickReportService::STATIONS,
            'clients' => $this->reports->clients($branch, $filters),
            'sharingEnabled' => $this->links->publicUrl() !== null,
            'hours' => ProductDispatchReportLinks::HOURS,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function pdf(ProductDispatchQuickReportRequest $request, int $cliente): Response
    {
        $branch = $this->context->branch($request);
        $report = $this->reports->report($branch, $request->validated(), $cliente);
        abort_unless($report, 404, 'No hay despachos para el cliente y el periodo seleccionados.');

        $pdf = $this->reports->pdf($branch->empresa_id, $report, $request->boolean('preview'));
        $pdf->headers->set('X-Report-Version', $report['version']);

        return $pdf;
    }

    public function whatsapp(ProductDispatchQuickReportRequest $request, int $cliente): Response
    {
        $branch = $this->context->branch($request);
        $report = $this->reports->report($branch, $request->validated(), $cliente);
        abort_unless($report, 404, 'No hay despachos para esta consulta.');
        if (! hash_equals($report['version'], $request->validated('version'))
            || $request->validated('expected_phone', $report['client']['phone']) !== $report['client']['phone']) {
            abort(409, 'Los datos del reporte o del cliente cambiaron. Vuelve a consultar antes de enviarlo.');
        }

        return response()->json(['url' => $this->links->whatsapp($branch->empresa_id, $report)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function shared(Request $request, string $token): Response
    {
        $headers = [
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
            'X-Frame-Options' => 'DENY',
        ];

        // WhatsApp y otros lectores de enlaces pueden consultar GET y HEAD automáticamente.
        if ($request->isMethod('POST')) {
            $pdf = $this->links->download($token);
            if ($pdf) {
                $pdf->headers->add($headers);

                return $pdf;
            }
            $available = false;
        } else {
            $available = $this->links->available($token);
        }

        return response()->view('reports.product-dispatch-download', compact('available'), $available ? 200 : 410, $headers);
    }
}
