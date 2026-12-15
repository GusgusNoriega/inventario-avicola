<?php

namespace App\Http\Requests\ProductDispatch;

use Illuminate\Validation\Rule;

class ListProductDispatchWholesaleReportRequest extends ListProductDispatchReportRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'section' => ['sometimes', Rule::in(['summary', 'receipts', 'dispatches'])],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'section.in' => 'Selecciona el resumen, las entradas o las salidas.',
            'page.*' => 'Selecciona una página válida.',
        ];
    }
}
