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

    public function show(Request $request): JsonResponse
    {
        $logo = DB::table('logos_ticket')->where('empresa_id', $request->user()->empresa_id)->first();
        $response = response()->json(['data' => [
            'width_mm' => $logo->ancho_mm ?? self::DEFAULT_WIDTH,
            'png' => $logo->png_base64 ?? null,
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
            'action' => ['required', 'in:replace,resize,restore'],
            'width_mm' => ['required_unless:action,restore', 'integer', 'between:10,55'],
            'logo' => [
                'bail', 'required_if:action,replace', 'prohibited_unless:action,replace',
                'file', 'max:2048', 'mimetypes:image/png', 'dimensions:max_width=3000,max_height=3000',
            ],
        ], [
            'width_mm.*' => 'El ancho debe ser un número entero entre 10 y 55 mm.',
            'logo.required_if' => 'Selecciona una imagen PNG.',
            'logo.max' => 'El archivo PNG no debe superar los 2 MB.',
            'logo.mimetypes' => 'Selecciona una imagen en formato PNG.',
            'logo.dimensions' => 'Usa una imagen PNG válida de hasta 3000 × 3000 píxeles.',
        ]);

        $company = $request->user()->empresa_id;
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

        return $this->show($request);
    }
}
