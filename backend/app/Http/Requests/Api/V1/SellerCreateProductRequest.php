<?php

namespace App\Http\Requests\Api\V1;

class SellerCreateProductRequest extends ApiFormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'verticalId' => ['required', 'integer', 'exists:verticals,id'],
            'title' => ['required', 'string', 'min:2', 'max:180'],
            'genericName' => ['nullable', 'string', 'min:2', 'max:120'],
            'brandName' => ['nullable', 'string', 'max:100'],
            'foodMark' => ['nullable', 'in:veg,non_veg,egg'],
            'barcode' => ['nullable', 'string', 'max:32'],
            'netQuantity' => ['required', 'numeric', 'gt:0'],
            'netQuantityUnit' => ['required', 'in:g,kg,ml,l,count,pack'],
            'mrp' => ['required', 'integer', 'min:100'],
            'price' => ['required', 'integer', 'min:100'],
            'stock' => ['required', 'integer', 'min:0', 'max:100000'],
            'maxPerOrder' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'description' => ['nullable', 'string', 'max:1000'],
            // Snap to add: the read whose photos become this product's photos
            'photoReadId' => ['nullable', 'string', 'regex:/^[0-9]+$/D'],
            'keepReadPhotoIndexes' => ['sometimes', 'array', 'max:5'],
            'keepReadPhotoIndexes.*' => ['integer', 'min:0', 'max:10'],
            'images' => ['sometimes', 'array', 'max:5'],
            'images.*' => ['file', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
            'primaryIndex' => ['sometimes', 'integer', 'min:0', 'max:4'],
        ];
    }
}
