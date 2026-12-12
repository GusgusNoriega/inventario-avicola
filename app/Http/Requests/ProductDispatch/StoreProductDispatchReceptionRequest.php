<?php

namespace App\Http\Requests\ProductDispatch;

use App\Models\Balanza;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Throwable;

class StoreProductDispatchReceptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'reference_id' => ['required', 'uuid'],
            'product_id' => ['required', 'integer', 'min:1'],
            'weight_kg' => ['required', 'numeric', 'decimal:0,3', 'gt:0', 'max:999999999.999'],
            'weight_source' => ['required', Rule::in([
                'MANUAL',
                Balanza::CODE_PRODUCT_DISPATCH,
            ])],
            'scale_reading' => ['nullable', 'array'],
            'scale_reading.raw_frame' => ['nullable', 'string', 'max:500'],
            'scale_reading.connection_mode' => ['nullable', Rule::in(['ble', 'serial'])],
            'scale_reading.device_name' => ['nullable', 'string', 'max:180'],
            'scale_reading.captured_at' => ['nullable', 'date'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'reference_id.required' => 'No se recibió el identificador de esta recepción.',
            'reference_id.uuid' => 'El identificador de la recepción no es válido.',
            'product_id.required' => 'Selecciona el producto que vas a recibir.',
            'weight_kg.required' => 'Captura o ingresa el peso del producto.',
            'weight_kg.gt' => 'El peso debe ser mayor que cero.',
            'weight_kg.decimal' => 'El peso puede tener hasta tres decimales.',
            'weight_source.required' => 'Indica si el peso viene de la balanza o fue manual.',
            'weight_source.in' => 'La procedencia del peso no corresponde a esta recepción.',
        ];
    }

    /** @return array<int, callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->input('weight_source') !== Balanza::CODE_PRODUCT_DISPATCH) {
                if (filled($this->input('scale_reading'))) {
                    $validator->errors()->add(
                        'scale_reading',
                        'Una pesada manual no debe incluir datos de una balanza.',
                    );
                }

                return;
            }

            $metadata = $this->input('scale_reading');
            if (! is_array($metadata)) {
                $validator->errors()->add(
                    'scale_reading',
                    'La captura física debe incluir evidencia de la balanza.',
                );

                return;
            }

            if (blank($metadata['captured_at'] ?? null)) {
                $validator->errors()->add(
                    'scale_reading.captured_at',
                    'La captura física debe incluir su fecha y hora.',
                );

                return;
            }

            try {
                $capturedAt = CarbonImmutable::parse((string) $metadata['captured_at']);
                if ($capturedAt->greaterThan(now()->addMinutes(5))) {
                    $validator->errors()->add(
                        'scale_reading.captured_at',
                        'La fecha de captura de la balanza no puede estar en el futuro.',
                    );
                }

                if ($capturedAt->lessThan(now()->subMinutes(5))) {
                    $validator->errors()->add(
                        'scale_reading.captured_at',
                        'La lectura de la balanza venció. Espera una lectura estable y vuelve a guardar.',
                    );
                }
            } catch (Throwable) {
                // La regla `date` presenta el mensaje de formato correspondiente.
            }
        }];
    }
}
