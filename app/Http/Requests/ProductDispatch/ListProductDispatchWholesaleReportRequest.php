<?php

namespace App\Http\Requests\ProductDispatch;

use Illuminate\Validation\Rule;

class ListProductDispatchWholesaleReportRequest extends ListProductDispatchReportRequest
{
    public function rules(): array
    {
        $rules = parent::rules();

        return [
            ...$rules,
            'client_id' => [...$rules['client_id'], 'prohibited_if:section,receipts'],
            'section' => ['sometimes', Rule::in(['summary', 'receipts', 'dispatches'])],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'client_id.prohibited_if' => 'Las entradas de recepción no tienen cliente. Selecciona el resumen o las salidas.',
            'section.in' => 'Selecciona el resumen, las entradas o las salidas.',
            'page.*' => 'Selecciona una página válida.',
        ];
    }
}
