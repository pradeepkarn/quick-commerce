<?php

namespace App\Http\Requests\Api\V1;

class CartSetAddressRequest extends ApiFormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'addressId' => ['nullable', 'string'],
        ];
    }
}
