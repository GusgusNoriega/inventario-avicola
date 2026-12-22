<?php

namespace App\Http\Requests\ProductDispatch;

use App\Services\ProductDispatchQuickReportService;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

class ProductDispatchQuickReportRequest extends ListProductDispatchReportRequest
{
    public function rules(): array
    {
        return [
            ...Arr::only(parent::rules(), ['date_from', 'date_to', 'preview']),
            'station' => ['required', 'integer', Rule::in(array_keys(ProductDispatchQuickReportService::STATIONS))],
            'buscar' => ['nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'version' => [Rule::requiredIf($this->isMethod('POST')), 'string', 'size:64'],
            'expected_phone' => ['sometimes', 'string', 'max:15'],
        ];
    }

    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();
        $this->mergeIfMissing(['station' => 1]);
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'station.*' => 'Selecciona un módulo de despacho válido.',
            'buscar.*' => 'Busca por nombre o documento con un máximo de 100 caracteres.',
            'page.*' => 'Selecciona una página válida.',
            'version.*' => 'Actualiza la vista previa antes de enviar el reporte.',
            'expected_phone.*' => 'Actualiza el teléfono del cliente antes de enviar el reporte.',
        ];
    }
}
