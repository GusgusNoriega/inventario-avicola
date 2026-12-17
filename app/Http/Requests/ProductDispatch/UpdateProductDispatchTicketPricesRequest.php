<?php

namespace App\Http\Requests\ProductDispatch;

use Illuminate\Foundation\Http\FormRequest;

class UpdateProductDispatchTicketPricesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'version' => ['required', 'date'],
            'correction_reason' => ['nullable', 'string', 'min:3', 'max:250'],
            'prices' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'prices.*' => ['required', 'array:id,unit_price'],
            'prices.*.id' => ['required', 'integer', 'min:1', 'distinct'],
            'prices.*.unit_price' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:9999999999.9999'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'version.required' => 'Actualiza el detalle del ticket antes de guardar.',
            'correction_reason.min' => 'El motivo de la corrección debe tener al menos 3 caracteres.',
            'prices.required' => 'Cambia al menos un precio antes de guardar.',
            'prices.*.array' => 'Envía solo el identificador de la pesada y su precio.',
            'prices.*.id.required' => 'Identifica la pesada que quieres corregir.',
            'prices.*.id.distinct' => 'Una pesada aparece más de una vez.',
            'prices.*.unit_price.required' => 'Indica el precio de cada pesada.',
            'prices.*.unit_price.numeric' => 'Ingresa un precio válido.',
            'prices.*.unit_price.decimal' => 'El precio admite hasta cuatro decimales.',
            'prices.*.unit_price.gt' => 'El precio debe ser mayor que cero.',
            'prices.*.unit_price.max' => 'El precio supera el máximo permitido.',
        ];
    }
}
