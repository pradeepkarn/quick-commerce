<?php

namespace App\Http\Requests\Api\V1;

class SellerReadPhotosRequest extends ApiFormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        $max = (int) config('photo_read.max_photos', 4);

        return [
            'photos' => ['required', 'array', 'min:1', "max:{$max}"],
            'photos.*' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
            'barcode' => ['nullable', 'string', 'max:32'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'photos.required' => 'Add at least one photo of the pack.',
            'photos.max' => 'Up to :max photos.',
            'photos.*.mimes' => 'Photos must be JPG, PNG or WebP.',
            'photos.*.max' => 'Each photo must be under 8 MB.',
        ];
    }
}
