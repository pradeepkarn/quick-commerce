<?php

namespace App\Http\Requests\Api\V1;

class SellerUpdateProductRequest extends ApiFormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'title' => ['sometimes', 'required', 'string', 'min:2', 'max:180'],
            'genericName' => ['sometimes', 'nullable', 'string', 'min:2', 'max:120'],
            'brandName' => ['sometimes', 'nullable', 'string', 'max:100'],
            'foodMark' => ['sometimes', 'nullable', 'in:veg,non_veg,egg'],
            'netQuantity' => ['sometimes', 'required', 'numeric', 'gt:0'],
            'netQuantityUnit' => ['sometimes', 'required', 'in:g,kg,ml,l,count,pack'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'removeImageIds' => ['sometimes', 'array'],
            'removeImageIds.*' => ['integer'],
            'newImages' => ['sometimes', 'array', 'max:5'],
            'newImages.*' => ['file', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
            'primaryImageId' => ['sometimes', 'nullable', 'integer'],
            'photoReadId' => ['sometimes', 'nullable', 'string', 'regex:/^[0-9]+$/D'],
            'resubmit' => ['sometimes', 'boolean'],
        ];
    }
}
