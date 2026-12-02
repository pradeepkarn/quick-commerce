<?php

namespace App\Http\Requests\Api\V1;

class CartSetTipRequest extends ApiFormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'tip' => ['required', 'integer', 'min:0', 'max:50000'],
        ];
    }
}
