<?php

namespace App\Http\Requests\Api\V1;

class RiderUpdateOrderStatusRequest extends ApiFormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'status' => ['required', 'in:picked_up,arriving,delivered'],
            'deliveryOtp' => ['required_if:status,delivered', 'string', 'max:6'],
        ];
    }
}
