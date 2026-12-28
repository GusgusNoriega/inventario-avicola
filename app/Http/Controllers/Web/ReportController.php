<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\UpdateReportPaletteRequest;
use App\Models\Empresa;
use App\Models\EntidadFinanciera;
use App\Models\Pago;
use App\Models\TipoPollo;
use App\Services\ReportDataService;
use App\Services\ReportImageRenderer;
use App\Services\ReportPaletteService;
use App\Services\RetailDispatchPdfTable;
use App\Services\RetailDispatchReportService;
use App\Support\OperatingDate;
use Carbon\CarbonImmutable;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

class ReportController extends Controller
{
    private const PRODUCT_REPORTS = ['ventas-clientes', 'estado-cliente', 'deuda-clientes', 'despachos-minoristas'];

    public function __construct(
        private readonly ReportDataService $reports,
        private readonly ReportImageRenderer $images,
        private readonly ReportPaletteService $reportPalettes,
        private readonly RetailDispatchReportService $retailReports,
    ) {}

    public function index(Request $request): View
    {
        $companyId = (int) $request->user()->empresa_id;
        $company = Empresa::query()->findOrFail($companyId);
        $thirdParties = fn (string $role) => DB::table('terceros as tercero')
            ->join('tercero_roles as rol', 'rol.tercero_id', '=', 'tercero.id')
            ->where('tercero.empresa_id', $companyId)
            ->where('rol.rol', $role)
            ->orderBy('tercero.nombre_razon_social')
            ->get(['tercero.id', 'tercero.nombre_razon_social', 'tercero.numero_documento']);

        $products = $this->reportProducts();

        return view('finanzas-reportes', [
            'reportProducts' => $products,
            'retailProducts' => $products->whereIn('codigo', TipoPollo::retailDispatchCodes()),
            'clients' => $thirdParties('CLIENTE'),
            'providers' => $thirdParties('PROVEEDOR'),
            'users' => DB::table('usuarios')
                ->where('empresa_id', $companyId)
                ->orderBy('estado')
                ->orderBy('nombre')
                ->get(['id', 'nombre', 'estado']),
            'paymentMethods' => DB::table('metodos_pago')
                ->where('estado', 'ACTIVO')
                ->orderBy('nombre')
                ->get(['id', 'nombre']),
            'paymentTypes' => Pago::TYPES,
            'retailModules' => RetailDispatchReportService::MODULES,
            'retailPaymentFilters' => RetailDispatchReportService::PAYMENT_FILTERS,
            'retailOperatingDate' => OperatingDate::forTimestamp(
                CarbonImmutable::now($company->zona_horaria ?: config('app.timezone')),
                $company->hora_corte_operativo ?: '21:00:00',
            ),
            'routeCollectionDate' => now($company->zona_horaria ?: config('app.timezone'))->format('Y-m-d'),
            'reportCurrencies' => $this->reportCurrencies($companyId, $company),
            'defaultReportCurrency' => $this->defaultReportCurrency($company),
            'reportPalette' => $this->reportPalettes->current($company),
            'reportPaletteFields' => $this->reportPalettes->fields(),
            'canConfigureReportPalette' => $request->user()->isAdministrator(),
            'accounts' => $this->ownAccountsQuery($companyId)
                ->orderBy('entidad.razon_social')
                ->orderBy('cuenta.estado')
                ->orderBy('cuenta.alias')
                ->get(),
        ]);
    }

    public function updatePalette(UpdateReportPaletteRequest $request): RedirectResponse
    {
        $company = Empresa::query()->findOrFail((int) $request->user()->empresa_id);
        $validated = $request->validated();

        $this->reportPalettes->save($company, $validated['colors']);

        return to_route('finanzas.reportes')
            ->with('report_palette_status', 'La paleta de los reportes se actualizó correctamente.');
    }

    public function pdf(Request $request, string $type): Response
    {
        $payload = $this->payload($request, $type);
        $validated = $payload['validated'];
        $html = view(
            $type === 'ruta-cobranza-2' ? 'reports.collection-route-two' : 'reports.pdf',
            $payload,
        )->render();

        $options = new Options;
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);
        $options->set('tempDir', storage_path('framework/cache'));
        if ($type === 'ruta-cobranza-2' && is_dir('C:/Windows/Fonts')) {
            $fontDirectory = storage_path('framework/cache/dompdf-route-fonts');
            File::ensureDirectoryExists($fontDirectory);
            $options->setFontDir($fontDirectory);
            $options->setFontCache($fontDirectory);
            $options->setChroot([...$options->getChroot(), 'C:/Windows/Fonts']);
        }
        $dompdf = new Dompdf($options);
        if ($type === 'ruta-cobranza-2') {
            $this->registerLegacyCollectionFonts($dompdf);
        }
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper(
            in_array($type, ['deuda-clientes', 'ruta-cobranza-2'], true) ? 'letter' : 'A4',
            in_array($type, ['ventas-clientes', 'despachos-minoristas', 'responsable'], true) ? 'landscape' : 'portrait',
        );
        $prefix = $type;
        if ($type === 'despachos-minoristas') {
            $colors = array_map($this->reportPalettes->dompdfColor(...), $payload['reportPalette']);
            (new RetailDispatchPdfTable($dompdf, $colors))->render($payload);
            if (($validated['cliente_id'] ?? null) === 'publico-2') {
                $prefix .= '-publico-2';
            } else {
                $prefix .= isset($validated['modulo']) ? '-'.$validated['modulo'] : '';
                $prefix .= isset($validated['cliente_id']) ? '-cliente-'.$validated['cliente_id'] : '';
            }
            $prefix .= isset($validated['estado_pago']) ? '-'.strtolower($validated['estado_pago']) : '';
        } else {
            $this->addPageNumbers(
                $dompdf,
                $type === 'ruta-cobranza-2',
                $type === 'ruta-cobranza-2'
                    ? (string) ($payload['company']->nombre_comercial ?: $payload['company']->razon_social)
                    : null,
                $payload['reportPalette']['muted_text'],
                $payload['reportPalette']['page_background'],
            );
            $dompdf->render();
        }
        $filename = $prefix.$payload['productSuffix'].'-'.($validated['fecha'] ?? $validated['desde'].'-'.$validated['hasta']).'.pdf';

        return response($dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($request->boolean('descargar') ? 'attachment' : 'inline').'; filename="'.$filename.'"',
        ]);
    }

    public function image(Request $request, string $type): Response
    {
        abort_if(in_array($type, ['ruta-cobranza-2', 'despachos-minoristas'], true), 404);

        $payload = $this->payload($request, $type);
        $validated = $payload['validated'];
        $pages = $this->images->render($payload);
        $basename = $type.$payload['productSuffix'].'-'.$validated['desde'].'-'.$validated['hasta'];

        if (count($pages) === 1) {
            return response($pages[0], 200, [
                'Content-Type' => 'image/png',
                'Content-Disposition' => 'attachment; filename="'.$basename.'.png"',
            ]);
        }

        $temporaryFile = tempnam(storage_path('framework/cache'), 'report-images-');
        abort_if($temporaryFile === false, 500, 'No se pudo preparar el archivo de imagenes.');
        $zip = new ZipArchive;
        abort_unless($zip->open($temporaryFile, ZipArchive::OVERWRITE) === true, 500, 'No se pudo crear el archivo de imagenes.');
        foreach ($pages as $index => $page) {
            $zip->addFromString($basename.'-pagina-'.($index + 1).'.png', $page);
        }
        $zip->close();

        try {
            $contents = file_get_contents($temporaryFile);
            abort_if($contents === false, 500, 'No se pudo leer el archivo de imagenes.');
        } finally {
            @unlink($temporaryFile);
        }

        return response($contents, 200, [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => 'attachment; filename="'.$basename.'-imagenes.zip"',
        ]);
    }

    public function paymentsCsv(Request $request): StreamedResponse
    {
        $payload = $this->payload($request, 'pagos');
        $validated = $payload['validated'];
        $rows = $payload['data']['rows'];
        $filename = 'pagos-'.$validated['desde'].'-'.$validated['hasta'].'.csv';

        return response()->streamDownload(function () use ($rows): void {
            $output = fopen('php://output', 'wb');
            if ($output === false) {
                throw new RuntimeException('No se pudo preparar el archivo CSV.');
            }

            try {
                fwrite($output, "\xEF\xBB\xBFsep=;\r\n");
                $this->writeCsvRow($output, [
                    'Fecha y hora',
                    'Código',
                    'Contraparte',
                    'Tipo',
                    'Método',
                    'Detalle',
                    'Responsable',
                    'Flujo',
                    'Monto',
                ]);

                foreach ($rows as $row) {
                    $this->writeCsvRow($output, [
                        $row['date']->format('d/m/Y H:i:s'),
                        $this->csvText($row['code']),
                        $this->csvText($row['counterparty']),
                        $this->csvText($row['type']),
                        $this->csvText($row['method']),
                        $this->csvText($row['detail']),
                        $this->csvText($row['user']),
                        $this->csvText($row['flow']),
                        number_format((float) $row['amount'], 2, ',', ''),
                    ]);
                }
            } finally {
                fclose($output);
            }
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @return array<string, mixed> */
    private function payload(Request $request, string $type): array
    {
        abort_unless(in_array($type, [
            'deuda-clientes',
            'ruta-cobranza-2',
            'ventas-clientes',
            'despachos-minoristas',
            'estado-cliente',
            'estado-proveedor',
            'pagos',
            'responsable',
        ], true), 404);

        $request->merge([
            'tipo' => $request->filled('tipo') ? strtoupper(trim((string) $request->input('tipo'))) : null,
        ]);
        $companyId = (int) $request->user()->empresa_id;
        $company = Empresa::query()->findOrFail($companyId);
        if ($type === 'deuda-clientes') {
            $request->merge([
                'moneda' => strtoupper(trim((string) ($request->input('moneda') ?: $this->defaultReportCurrency($company)))),
            ]);
        }
        $rules = $type === 'ruta-cobranza-2'
            ? [
                'fecha' => ['required', 'date_format:Y-m-d'],
                'descargar' => ['nullable', 'boolean'],
            ]
            : [
                'desde' => ['required', 'date_format:Y-m-d'],
                'hasta' => ['required', 'date_format:Y-m-d', 'after_or_equal:desde'],
                'descargar' => ['nullable', 'boolean'],
            ];
        $products = collect();
        if (in_array($type, self::PRODUCT_REPORTS, true)) {
            $products = $this->reportProducts();
            if ($type === 'despachos-minoristas') {
                $products = $products->whereIn('codigo', TipoPollo::retailDispatchCodes());
            }
            $allowedProduct = Rule::in($products->keys()->all());
            if (is_array($request->input('producto_id'))) {
                $rules['producto_id'] = ['array', 'list'];
                $rules['producto_id.*'] = ['required', 'integer', 'distinct', $allowedProduct];
            } else {
                // Los enlaces anteriores envían un solo identificador.
                $rules['producto_id'] = ['nullable', 'integer', $allowedProduct];
            }
        }
        $publicStatement = $type === 'estado-cliente' && $request->input('cliente_id') === 'publico-2';
        // Los enlaces anteriores enviaban la venta sin cliente en el campo de módulo.
        $publicDispatches = $type === 'despachos-minoristas'
            && ($request->input('modulo') === 'publico-2' || $request->input('cliente_id') === 'publico-2');
        if ($publicStatement) {
            $rules['cliente_id'] = ['required', 'in:publico-2'];
            $rules['moneda'] = ['nullable', 'string', 'regex:/^[A-Z]{3}$/'];
        } elseif ($type === 'estado-cliente') {
            $rules['cliente_id'] = ['required', 'integer'];
        }
        if ($type === 'despachos-minoristas') {
            $rules['modulo'] = ['nullable', Rule::in($publicDispatches ? [2, 'publico-2'] : array_keys(RetailDispatchReportService::MODULES))];
            $rules['cliente_id'] = $publicDispatches ? ['nullable', 'in:publico-2'] : ['nullable', 'integer'];
            $rules['estado_pago'] = ['nullable', 'string', Rule::in(array_keys(RetailDispatchReportService::PAYMENT_FILTERS))];
        }
        if ($type === 'deuda-clientes') {
            $rules['moneda'] = ['required', 'string', 'size:3', 'regex:/^[A-Z]{3}$/'];
        }
        if ($type === 'estado-proveedor') {
            $rules['proveedor_id'] = ['required', 'integer'];
        }
        if ($type === 'pagos') {
            $rules['tipo'] = ['nullable', 'string', Rule::in(Pago::TYPES)];
            $rules['estacion_minorista'] = ['nullable', 'integer', Rule::in(array_keys(RetailDispatchReportService::MODULES))];
            $rules['metodo_pago_id'] = ['nullable', 'integer'];
            $rules['cuenta_id'] = ['nullable', 'integer'];
            $rules['usuario_id'] = ['nullable', 'integer'];
        }
        if ($type === 'responsable') {
            $rules['usuario_id'] = ['required', 'integer'];
            $rules['cuenta_id'] = ['nullable', 'integer'];
        }
        $validated = $request->validate($rules);
        $productIds = array_map('intval', (array) ($validated['producto_id'] ?? []));
        $selectedProducts = $products->only($productIds);
        $hasTurkey = $selectedProducts->contains('codigo', TipoPollo::TURKEY);
        $accountNote = match (true) {
            $hasTurkey && $selectedProducts->count() === 1 => 'Cuenta Pavo. Los cargos, pagos y saldos corresponden únicamente a pavo, incluso en tickets mixtos.',
            $type === 'estado-cliente' && $hasTurkey => 'Cuenta consolidada. El detalle muestra los productos elegidos. Los importes y saldos incluyen ambas cuentas.',
            $type === 'estado-cliente' => 'Cuenta General (sin pavo). El detalle muestra los productos elegidos. Los importes y saldos incluyen toda la cuenta General.',
            $hasTurkey => 'Cuenta consolidada. El importe filtrado suma los productos elegidos. Los pagos y saldos incluyen ambas cuentas.',
            default => 'Cuenta General (sin pavo). El importe filtrado suma los productos elegidos. Los pagos y saldos excluyen pavo.',
        };
        if ($type === 'ruta-cobranza-2') {
            $validated['desde'] = CarbonImmutable::parse($validated['fecha'])->subDay()->format('Y-m-d');
            $validated['hasta'] = $validated['fecha'];
        }
        $selectedAccount = null;
        if (isset($validated['cuenta_id'])) {
            $selectedAccount = $this->ownAccountsQuery($companyId)
                ->where('cuenta.id', (int) $validated['cuenta_id'])
                ->first();

            if (! $selectedAccount) {
                throw ValidationException::withMessages([
                    'cuenta_id' => 'La cuenta seleccionada no pertenece a una empresa propia.',
                ]);
            }
        }
        $selectedUser = null;
        if (isset($validated['usuario_id'])) {
            $selectedUser = DB::table('usuarios')
                ->where('empresa_id', $companyId)
                ->where('id', (int) $validated['usuario_id'])
                ->first(['id', 'nombre', 'estado']);

            if (! $selectedUser) {
                throw ValidationException::withMessages([
                    'usuario_id' => 'El usuario seleccionado no pertenece a esta empresa.',
                ]);
            }
        }
        $data = match ($type) {
            'deuda-clientes' => $this->reports->customerDebtSummary(
                $companyId,
                $validated['desde'],
                $validated['hasta'],
                $validated['moneda'],
                $productIds,
            ),
            'ruta-cobranza-2' => $this->reports->collectionRouteTwo(
                $companyId,
                $validated['fecha'],
                $this->defaultReportCurrency($company),
            ),
            'ventas-clientes' => $this->reports->salesByCustomer($companyId, $validated['desde'], $validated['hasta'], $productIds),
            'despachos-minoristas' => DB::transaction(fn () => $this->retailReports->build(
                $companyId,
                $validated['desde'],
                $validated['hasta'],
                $publicDispatches ? 2 : (isset($validated['modulo']) ? (int) $validated['modulo'] : null),
                $validated['estado_pago'] ?? null,
                $productIds,
                $publicDispatches,
                ! $publicDispatches && isset($validated['cliente_id']) ? (int) $validated['cliente_id'] : null,
            )),
            'estado-cliente' => $publicStatement
                ? $this->reports->publicRetailStatement($companyId, $validated['desde'], $validated['hasta'],
                    $validated['moneda'] ?? $this->defaultReportCurrency($company), $productIds)
                : $this->reports->customerStatement($companyId, (int) $validated['cliente_id'], $validated['desde'], $validated['hasta'], $productIds),
            'estado-proveedor' => $this->reports->providerStatement($companyId, (int) $validated['proveedor_id'], $validated['desde'], $validated['hasta']),
            'pagos' => $this->reports->payments($companyId, $validated['desde'], $validated['hasta'], $validated),
            'responsable' => $this->reports->responsibleMovements(
                $companyId,
                (int) $validated['usuario_id'],
                $validated['desde'],
                $validated['hasta'],
                isset($validated['cuenta_id']) ? (int) $validated['cuenta_id'] : null,
            ),
        };
        $titles = [
            'deuda-clientes' => 'Reporte de cuentas de clientes',
            'ruta-cobranza-2' => 'Ruta de cobranza 2',
            'ventas-clientes' => 'Reporte de ventas por cliente',
            'despachos-minoristas' => 'Despachos minoristas por módulo',
            'estado-cliente' => 'Estado de cuenta de cliente',
            'estado-proveedor' => 'Estado de cuenta de proveedor',
            'pagos' => 'Reporte de pagos y cobros',
            'responsable' => 'Movimientos por responsable',
        ];
        if ($type === 'pagos' && isset($validated['estacion_minorista'])) {
            $titles['pagos'] .= ' · '.RetailDispatchReportService::MODULES[$validated['estacion_minorista']];
        }

        return [
            'company' => $company,
            'type' => $type,
            'title' => $titles[$type].(count($productIds) === 1 ? ' · '.$selectedProducts->first()->nombre : ''),
            'productNames' => $selectedProducts->pluck('nombre')->all(),
            'productSuffix' => ($publicStatement ? '-publico-2' : '').($productIds ? '-'.Str::slug($selectedProducts->implode('codigo', '-')) : ''),
            'productNote' => $productIds && in_array($type, ['estado-cliente', 'deuda-clientes', 'despachos-minoristas'], true)
                ? $accountNote : null,
            'from' => $validated['desde'],
            'to' => $validated['hasta'],
            'data' => $data,
            'selectedAccount' => $selectedAccount,
            'selectedUser' => $selectedUser,
            'generatedAt' => now($company->zona_horaria ?: config('app.timezone')),
            'reportPalette' => $this->reportPalettes->current($company),
            'validated' => $validated,
        ];
    }

    private function reportProducts(): Collection
    {
        // También se pueden consultar tipos históricos y el pavo, habilitado por módulo.
        return TipoPollo::query()->orderBy('nombre')->get(['id', 'codigo', 'nombre'])->keyBy('id');
    }

    private function ownAccountsQuery(int $companyId): Builder
    {
        return DB::table('cuentas_financieras as cuenta')
            ->join('entidades_financieras as entidad', 'entidad.id', '=', 'cuenta.entidad_financiera_id')
            ->where('entidad.empresa_id', $companyId)
            ->where('entidad.tipo', EntidadFinanciera::TYPE_OWN)
            ->select([
                'cuenta.id',
                'cuenta.entidad_financiera_id',
                'cuenta.alias',
                'cuenta.tipo',
                'cuenta.moneda',
                'cuenta.estado as cuenta_estado',
                'entidad.razon_social as entidad_razon_social',
                'entidad.nombre_comercial as entidad_nombre_comercial',
                'entidad.estado as entidad_estado',
            ]);
    }

    private function defaultReportCurrency(Empresa $company): string
    {
        $currency = strtoupper(trim((string) $company->moneda));

        return preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : 'PEN';
    }

    /** @return Collection<int, string> */
    private function reportCurrencies(int $companyId, Empresa $company): Collection
    {
        return collect([
            $this->defaultReportCurrency($company),
            'PEN',
            'USD',
        ])
            ->merge(DB::table('comprobantes')
                ->where('empresa_id', $companyId)
                ->where('operacion', 'VENTA')
                ->distinct()
                ->pluck('moneda'))
            ->merge(DB::table('pagos')
                ->where('empresa_id', $companyId)
                ->where(fn ($query) => $query->whereNotNull('cliente_id')->orWhere('estacion_minorista', 2))
                ->distinct()
                ->pluck('moneda'))
            ->map(fn (mixed $currency): string => strtoupper(trim((string) $currency)))
            ->filter(fn (string $currency): bool => preg_match('/^[A-Z]{3}$/', $currency) === 1)
            ->unique()
            ->sort()
            ->values();
    }

    /**
     * @param  resource  $output
     * @param  list<string>  $values
     */
    private function writeCsvRow(mixed $output, array $values): void
    {
        if (fputcsv($output, $values, ';', '"', '', "\r\n") === false) {
            throw new RuntimeException('No se pudo escribir el archivo CSV.');
        }
    }

    private function csvText(mixed $value): string
    {
        $text = (string) ($value ?? '');

        return preg_match('/^\s*[=+\-@]/u', $text) === 1 ? "'".$text : $text;
    }

    private function addPageNumbers(
        Dompdf $dompdf,
        bool $legacyCollectionLayout = false,
        ?string $legacyHeader = null,
        string $mutedText = '#59636E',
        string $pageBackground = '#FFFFFF',
    ): void {
        $mutedColor = $this->reportPalettes->dompdfColor($mutedText);
        $pageBackgroundColor = $this->reportPalettes->dompdfColor($pageBackground);
        $dompdf->setCallbacks([
            [
                'event' => 'begin_page_render',
                'f' => static function (mixed $frame, mixed $canvas) use ($pageBackgroundColor): void {
                    $canvas->filled_rectangle(
                        0,
                        0,
                        $canvas->get_width(),
                        $canvas->get_height(),
                        $pageBackgroundColor,
                    );
                },
            ],
            [
                'event' => 'end_page_render',
                'f' => function (mixed $frame, mixed $canvas, mixed $fontMetrics) use (
                    $legacyCollectionLayout,
                    $legacyHeader,
                    $mutedColor,
                ): void {
                    $wordSpacing = $legacyCollectionLayout && is_file('C:/Windows/Fonts/micross.ttf') ? .3 : 0;
                    $characterSpacing = $legacyCollectionLayout && is_file('C:/Windows/Fonts/micross.ttf') ? .12 : 0;
                    if ($legacyCollectionLayout && $legacyHeader !== null) {
                        $headerFont = $fontMetrics->getFont(
                            is_file('C:/Windows/Fonts/micross.ttf') ? 'Route MS Sans' : 'Helvetica',
                            'normal',
                        ) ?: $fontMetrics->getFont('Helvetica', 'normal');
                        $headerWidth = $fontMetrics->getTextWidth(
                            $legacyHeader,
                            $headerFont,
                            7.8,
                            $wordSpacing,
                            $characterSpacing,
                        );
                        $canvas->text(
                            (($canvas->get_width() - $headerWidth) / 2) - .55,
                            36.17,
                            $legacyHeader,
                            $headerFont,
                            7.8,
                            $mutedColor,
                            $wordSpacing,
                            $characterSpacing,
                        );
                    }

                    $text = 'Pagina '.$canvas->get_page_number();
                    $size = $legacyCollectionLayout ? 7.8 : 8;
                    $font = $fontMetrics->getFont(
                        $legacyCollectionLayout && is_file('C:/Windows/Fonts/micross.ttf')
                            ? 'Route MS Sans'
                            : ($legacyCollectionLayout ? 'Helvetica' : 'DejaVu Sans'),
                        'normal',
                    ) ?: $fontMetrics->getFont('Helvetica', 'normal');
                    $width = $fontMetrics->getTextWidth(
                        $text,
                        $font,
                        $size,
                        $wordSpacing,
                        $characterSpacing,
                    );
                    $canvas->text(
                        (($canvas->get_width() - $width) / 2) - ($legacyCollectionLayout ? .55 : 0),
                        $canvas->get_height() - ($legacyCollectionLayout ? 47.83 : 22),
                        $text,
                        $font,
                        $size,
                        $mutedColor,
                        $wordSpacing,
                        $characterSpacing,
                    );
                },
            ],
        ]);
    }

    private function registerLegacyCollectionFonts(Dompdf $dompdf): void
    {
        foreach ([
            [['family' => 'Route Tahoma', 'weight' => 'normal', 'style' => 'normal'], 'C:/Windows/Fonts/tahoma.ttf'],
            [['family' => 'Route Tahoma', 'weight' => 'bold', 'style' => 'normal'], 'C:/Windows/Fonts/tahomabd.ttf'],
            [['family' => 'Route MS Sans', 'weight' => 'normal', 'style' => 'normal'], 'C:/Windows/Fonts/micross.ttf'],
        ] as [$style, $path]) {
            if (is_file($path)) {
                $dompdf->getFontMetrics()->registerFont($style, 'file://'.$path);
            }
        }
    }
}
