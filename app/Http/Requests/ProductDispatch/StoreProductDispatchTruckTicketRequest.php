<?php

namespace App\Http\Requests\ProductDispatch;

use App\Models\ProductoDespacho;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreProductDispatchTruckTicketRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $unitPrice = ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:9999999999.9999'];

        return [
            'draft_id' => ['required', 'uuid'],
            'list_number' => ['required', 'integer', 'between:1,3'],
            'client_id' => ['nullable', 'integer', 'min:1'],
            'truck_reference' => ['nullable', 'string', 'max:60'],
            'items' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'items.*' => ['required', 'array:barcode,price_mode,unit_price'],
            'items.*.barcode' => ['required', 'string', 'regex:/^[0-9]{13}$/D', 'distinct:strict'],
            'items.*.price_mode' => ['required', Rule::in([
                ProductoDespacho::PRICE_MODE_KG,
                ProductoDespacho::PRICE_MODE_UNIT,
            ])],
            'items.*.unit_price' => $unitPrice,
            'price_overrides' => ['sometimes', 'array', 'list', 'max:100'],
            'price_overrides.*' => ['required', 'array:product_id,unit_price'],
            'price_overrides.*.product_id' => ['required', 'integer', 'min:1', 'distinct'],
            'price_overrides.*.unit_price' => $unitPrice,
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'draft_id.required' => 'Falta el identificador de la lista del camión.',
            'draft_id.uuid' => 'El identificador de la lista del camión no es válido.',
            'list_number.required' => 'Indica la columna de despacho.',
            'list_number.between' => 'Elige una columna del 1 al 3.',
            'truck_reference.max' => 'La referencia del camión admite hasta 60 caracteres.',
            'items.required' => 'Escanea al menos una etiqueta antes de despachar.',
            'items.max' => 'Un ticket admite hasta 100 etiquetas.',
            'items.*.array' => 'Envía solo el código, el modo de precio y el precio de cada etiqueta.',
            'items.*.barcode.required' => 'Falta el código de una etiqueta.',
            'items.*.barcode.regex' => 'El código de la etiqueta debe tener 13 dígitos.',
            'items.*.barcode.distinct' => 'Una misma etiqueta no puede despacharse dos veces.',
            'items.*.price_mode.in' => 'El modo de precio no es válido.',
            'items.*.unit_price.decimal' => 'El precio admite hasta cuatro decimales.',
            'items.*.unit_price.gt' => 'El precio debe ser mayor que cero.',
            'price_overrides.array' => 'Los precios manuales deben enviarse en una lista.',
            'price_overrides.list' => 'Los precios manuales deben enviarse en una lista.',
            'price_overrides.max' => 'Solo se pueden ajustar los precios de hasta 100 productos.',
            'price_overrides.*.array' => 'Indica solo el producto y su precio manual.',
            'price_overrides.*.product_id.required' => 'Indica a qué producto se aplica el precio.',
            'price_overrides.*.product_id.distinct' => 'Cada producto admite un solo precio por ticket.',
            'price_overrides.*.unit_price.required' => 'Indica el precio del producto.',
            'price_overrides.*.unit_price.numeric' => 'Ingresa un precio válido.',
            'price_overrides.*.unit_price.decimal' => 'El precio admite hasta cuatro decimales.',
            'price_overrides.*.unit_price.gt' => 'El precio debe ser mayor que cero.',
            'price_overrides.*.unit_price.max' => 'El precio supera el máximo permitido.',
        ];
    }
}
