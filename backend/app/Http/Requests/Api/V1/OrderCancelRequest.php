<?php

namespace App\Http\Requests\Api\V1;

class OrderCancelRequest extends ApiFormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'reasonCode' => ['required', 'in:ordered_by_mistake,changed_mind,delivery_too_slow,wrong_address,other'],
            'note' => ['nullable', 'string', 'max:300'],
        ];
    }
}
