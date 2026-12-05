<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Validation\Rule;

class SellerAddRiderRequest extends ApiFormRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'regex:/^[6-9]\d{9}$/'],
            'vehicleType' => ['sometimes', 'string', Rule::in(['bike', 'scooter', 'cycle', 'ev'])],
        ];
    }
}
