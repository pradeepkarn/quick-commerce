<?php

namespace App\Http\Requests\Api\V1;

class OrderPlaceRequest extends ApiFormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'cartVersion' => ['required', 'integer', 'min:1'],
            'addressId' => ['required', 'string'],
            'paymentMethod' => ['required', 'in:upi,card,netbanking,wallet,cod'],
            'deliveryInstructions' => ['nullable', 'string', 'max:300'],
            'dontRingBell' => ['sometimes', 'boolean'],
            'leaveAtDoor' => ['sometimes', 'boolean'],
        ];
    }
}
