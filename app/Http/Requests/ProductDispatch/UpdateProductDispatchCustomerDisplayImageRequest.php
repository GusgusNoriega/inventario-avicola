<?php

namespace App\Http\Requests\ProductDispatch;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateProductDispatchCustomerDisplayImageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'image' => ['sometimes', 'required', 'image', 'mimes:jpeg,jpg,png,webp', 'max:4096'],
            'remove_image' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<int, callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $hasImage = $this->hasFile('image');
            $removeImage = filter_var($this->input('remove_image', false), FILTER_VALIDATE_BOOLEAN);

            if (! $hasImage && ! $removeImage) {
                $validator->errors()->add('image', 'Selecciona una imagen o indica que deseas quitarla.');
            }

            if ($hasImage && $removeImage) {
                $validator->errors()->add('image', 'Sube una imagen o quita la actual, pero no ambas cosas.');
            }
        }];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'image.required' => 'Selecciona una imagen para la pantalla cliente.',
            'image.image' => 'El archivo debe ser una imagen válida.',
            'image.mimes' => 'La imagen debe estar en formato JPG, PNG o WEBP.',
            'image.max' => 'La imagen no puede pesar más de 4 MB.',
            'remove_image.boolean' => 'La opción para quitar la imagen no es válida.',
        ];
    }
}
