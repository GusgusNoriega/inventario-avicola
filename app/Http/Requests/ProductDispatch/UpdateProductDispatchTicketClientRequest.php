<?php

namespace App\Http\Requests\ProductDispatch;

use Illuminate\Foundation\Http\FormRequest;

class UpdateProductDispatchTicketClientRequest extends FormRequest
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
            'client_id' => ['present', 'nullable', 'integer', 'min:1'],
            'correction_reason' => ['nullable', 'string', 'min:3', 'max:250'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'version.required' => 'Actualiza el detalle del ticket antes de guardar.',
            'client_id.present' => 'Selecciona un cliente o elige Venta al público.',
            'client_id.integer' => 'El cliente seleccionado no es válido.',
            'client_id.min' => 'El cliente seleccionado no es válido.',
            'correction_reason.min' => 'El motivo de la corrección debe tener al menos 3 caracteres.',
        ];
    }
}
