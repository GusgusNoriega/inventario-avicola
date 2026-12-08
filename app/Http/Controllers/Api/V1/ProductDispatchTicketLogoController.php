<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductDispatchTicketLogoController extends Controller
{
    private const DEFAULT_WIDTH = 20;

    private const VIEWS = [
        'despacho_1' => 'logo_despacho_1_activo',
        'despacho_2' => 'logo_despacho_2_activo',
        'tickets' => 'logo_tickets_activo',
    ];

    public function show(Request $request): JsonResponse
    {
        $view = $request->query('view');
        if ($view !== null) {
            $request->validate([
                'view' => ['required', 'string', 'in:'.implode(',', array_keys(self::VIEWS))],
            ]);
        }

        $settings = DB::table('logos_ticket_despacho_productos')
            ->where('empresa_id', $request->user()->empresa_id)
            ->first();
        $views = [];
        foreach (self::VIEWS as $key => $column) {
            $views[$key] = (bool) ($settings->{$column} ?? true);
        }

        $response = response()->json(['data' => [
            'width_mm' => $settings->ancho_mm ?? self::DEFAULT_WIDTH,
            'png' => $settings->png_base64 ?? null,
            'views' => $views,
            'enabled' => $view === null ? true : ($views[$view] ?? true),
        ]]);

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
            'views' => ['sometimes', 'array:'.implode(',', array_keys(self::VIEWS))],
            'views.*' => ['boolean'],
        ], [
            'width_mm.*' => 'El ancho debe ser un número entero entre 10 y 55 mm.',
            'logo.required_if' => 'Selecciona una imagen PNG.',
            'logo.max' => 'El archivo PNG no debe superar los 2 MB.',
            'logo.mimetypes' => 'Selecciona una imagen en formato PNG.',
            'logo.dimensions' => 'Usa una imagen PNG válida de hasta 3000 × 3000 píxeles.',
        ]);

        if ($data['action'] === 'visibility' && empty($data['views'])) {
            throw ValidationException::withMessages([
                'views' => 'Selecciona al menos una vista para guardar la configuración.',
            ]);
        }

        $values = ['empresa_id' => $request->user()->empresa_id];

        if ($data['action'] !== 'visibility') {
            $width = (int) ($data['width_mm'] ?? self::DEFAULT_WIDTH);
            $values['ancho_mm'] = $width;

            if ($data['action'] === 'restore') {
                $values['png_base64'] = null;
            } elseif ($data['action'] === 'replace') {
                $file = $data['logo'];
                if (function_exists('imagecreatefrompng') && ! @imagecreatefrompng($file->getRealPath())) {
                    throw ValidationException::withMessages(['logo' => 'El archivo PNG está dañado.']);
                }
                $values['png_base64'] = base64_encode($file->get());
            }
        }

        foreach ($data['views'] ?? [] as $view => $enabled) {
            $values[self::VIEWS[$view]] = (bool) $enabled;
        }

        $updateColumns = array_values(array_diff(array_keys($values), ['empresa_id']));
        DB::table('logos_ticket_despacho_productos')->upsert(
            [$values],
            ['empresa_id'],
            $updateColumns,
        );

        return $this->show($request);
    }
}
