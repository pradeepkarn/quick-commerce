<?php

namespace App\Http\Requests\Api\V1;

class SellerAddListingRequest extends ApiFormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'variantId' => ['required', 'string', 'regex:/^\d{1,18}$/'],
            'mrp' => ['required', 'integer', 'min:100'],
            'price' => ['required', 'integer', 'min:100'],
            'stock' => ['required', 'integer', 'min:0', 'max:100000'],
            'maxPerOrder' => ['sometimes', 'integer', 'min:1', 'max:99'],
        ];
    }
}
