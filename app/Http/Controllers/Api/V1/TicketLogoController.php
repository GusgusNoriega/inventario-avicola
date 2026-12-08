<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TicketLogoController extends Controller
{
    private const DEFAULT_WIDTH = 20;

    private const VIEWS = [
        'despacho_mayorista_1' => 'Despacho mayorista 1',
        'despacho_mayorista_2' => 'Despacho mayorista 2',
        'despacho_minorista_1' => 'Despacho minorista 1',
        'despacho_minorista_2' => 'Despacho minorista 2',
        'gestion_pesadas' => 'Gestión de pesadas',
        'recepcion_pollo_vivo' => 'Recepción de pollo vivo',
        'despacho_productos' => 'Despacho de productos',
    ];

    public function show(Request $request): JsonResponse
    {
        $view = $request->query('view');
        if ($view !== null) {
            $request->validate([
                'view' => ['required', 'string', 'in:'.implode(',', array_keys(self::VIEWS))],
            ]);
        }

        $logo = DB::table('logos_ticket')->where('empresa_id', $request->user()->empresa_id)->first();
        $storedViews = DB::table('logos_ticket_vistas')
            ->where('empresa_id', $request->user()->empresa_id)
            ->pluck('activo', 'vista');
        $views = [];
        foreach (array_keys(self::VIEWS) as $key) {
            $views[$key] = (bool) ($storedViews[$key] ?? true);
        }

        $response = response()->json(['data' => [
            'width_mm' => $logo->ancho_mm ?? self::DEFAULT_WIDTH,
            'png' => $logo->png_base64 ?? null,
            'views' => $views,
            'enabled' => $view === null ? true : ($views[$view] ?? true),
        ]]);

        // Revalidar en cada impresión, sin reenviar la imagen si no cambió.
        $response->setPrivate()->headers->addCacheControlDirective('no-cache');
        $response->setEtag(hash('sha256', $response->getContent()));
        $response->isNotModified($request);

        return $response;
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', 'in:replace,resize,restore,visibility'],
            'width_mm' => ['required_unless:action,restore,visibility', 'integer', 'between:10,55'],
            'logo' => [
                'bail', 'required_if:action,replace', 'prohibited_unless:action,replace',
                'file', 'max:2048', 'mimetypes:image/png', 'dimensions:max_width=3000,max_height=3000',
            ],
            'views' => [
                'sometimes',
                'array:'.implode(',', array_keys(self::VIEWS)),
            ],
            'views.*' => ['boolean'],
        ], [
            'width_mm.*' => 'El ancho debe ser un número entero entre 10 y 55 mm.',
            'logo.required_if' => 'Selecciona una imagen PNG.',
            'logo.max' => 'El archivo PNG no debe superar los 2 MB.',
            'logo.mimetypes' => 'Selecciona una imagen en formato PNG.',
            'logo.dimensions' => 'Usa una imagen PNG válida de hasta 3000 × 3000 píxeles.',
        ]);

        $company = $request->user()->empresa_id;
        if ($data['action'] === 'visibility' && empty($data['views'])) {
            throw ValidationException::withMessages([
                'views' => 'Selecciona al menos una vista para guardar la configuración.',
            ]);
        }

        DB::transaction(function () use ($data, $company): void {
            if ($data['action'] !== 'visibility') {
                $width = (int) ($data['width_mm'] ?? self::DEFAULT_WIDTH);
                if ($data['action'] === 'restore' && $width === self::DEFAULT_WIDTH) {
                    DB::table('logos_ticket')->where('empresa_id', $company)->delete();
                } else {
                    $values = ['ancho_mm' => $width];
                    if ($data['action'] === 'restore') {
                        $values['png_base64'] = null;
                    }
                    if ($data['action'] === 'replace') {
                        $file = $data['logo'];
                        if (function_exists('imagecreatefrompng') && ! @imagecreatefrompng($file->getRealPath())) {
                            throw ValidationException::withMessages(['logo' => 'El archivo PNG está dañado.']);
                        }
                        $values['png_base64'] = base64_encode($file->get());
                    }

                    DB::table('logos_ticket')->upsert(
                        [['empresa_id' => $company, ...$values]], ['empresa_id'], array_keys($values)
                    );
                }
            }

            if (! empty($data['views'])) {
                $rows = [];
                foreach ($data['views'] as $view => $enabled) {
                    $rows[] = [
                        'empresa_id' => $company,
                        'vista' => $view,
                        'activo' => (bool) $enabled,
                    ];
                }

                DB::table('logos_ticket_vistas')->upsert(
                    $rows,
                    ['empresa_id', 'vista'],
                    ['activo'],
                );
            }
        });

        return $this->show($request);
    }
}
