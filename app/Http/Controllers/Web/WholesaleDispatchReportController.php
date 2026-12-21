<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\TipoPollo;
use App\Services\OperationContextService;
use App\Services\ProductDispatchReportPdf;
use App\Services\WholesaleDispatchReportService;
use App\Services\WholesalePriceAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

final class WholesaleDispatchReportController extends Controller
{
    public function __construct(
        private readonly OperationContextService $context,
        private readonly WholesaleDispatchReportService $reports,
    ) {}

    public function index(Request $request): Response
    {
        return response()->view('mayorista-reporte', [
            'report' => $this->report($request),
            'admin' => $request->user()->isAdministrator(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function pdf(Request $request, ProductDispatchReportPdf $pdf): Response
    {
        return $pdf->render(
            $this->context->companyId($request), $this->report($request, true), 'reports.wholesale-dispatch',
            'Despacho mayorista 1', 'despacho-mayorista-1', $request->boolean('preview'),
        );
    }

    private function report(Request $request, bool $export = false): array
    {
        $filters = $request->validate([
            'desde' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'hasta' => ['sometimes', 'required', 'date_format:Y-m-d', Rule::when($request->filled('desde'), 'after_or_equal:desde')],
            'page' => ['sometimes', 'integer', 'min:1'],
        ], [
            'hasta.after_or_equal' => 'La fecha final debe ser igual o posterior a la inicial.',
            'desde.date_format' => 'Revisa la fecha inicial.',
            'hasta.date_format' => 'Revisa la fecha final.',
        ]);

        return DB::transaction(fn () => $this->reports->report(
            $request->user(), $this->context->branch($request), $filters, $export,
        ));
    }

    public function permissions(Request $request): Response
    {
        abort_unless($request->user()->isAdministrator(), 403);

        return response()->view('mayorista-permisos', [
            'roles' => Role::query()->where('empresa_id', $this->context->companyId($request))
                ->with('wholesalePriceProducts:id,codigo')->orderBy('nombre')->get(),
            'products' => TipoPollo::query()->whereIn('codigo', WholesalePriceAccess::PRODUCTS)
                ->orderBy('id')->get(['id', 'nombre']),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function savePermissions(Request $request): RedirectResponse
    {
        abort_unless($request->user()->isAdministrator(), 403);

        $data = $request->validate([
            'roles' => ['required', 'array'],
            'roles.*' => ['array:id,products'],
            'roles.*.id' => ['required', 'integer', 'distinct', Rule::exists('roles', 'id')
                ->where('empresa_id', $this->context->companyId($request))],
            'roles.*.products' => ['sometimes', 'array'],
            'roles.*.products.*' => ['integer', Rule::in(TipoPollo::query()
                ->whereIn('codigo', WholesalePriceAccess::PRODUCTS)->pluck('id'))],
        ]);

        DB::transaction(function () use ($data, $request): void {
            $roles = Role::query()->where('empresa_id', $this->context->companyId($request))
                ->whereIn('id', array_column($data['roles'], 'id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            abort_unless($roles->count() === count($data['roles']), 409);
            foreach ($data['roles'] as $row) {
                $roles[$row['id']]->wholesalePriceProducts()->sync($row['products'] ?? []);
            }
        });

        return to_route('mayorista.permisos')->with('status', 'Permisos de precios guardados.');
    }
}
