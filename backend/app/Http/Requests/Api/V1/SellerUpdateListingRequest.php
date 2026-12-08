<?php

namespace App\Http\Requests\Api\V1;

class SellerUpdateListingRequest extends ApiFormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'mrp' => ['sometimes', 'integer', 'min:100'],
            'price' => ['sometimes', 'integer', 'min:100'],
            'stock' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'status' => ['sometimes', 'in:active,paused'],
            'note' => ['sometimes', 'nullable', 'string', 'max:80'],
        ];
    }
}
