<?php

namespace App\Http\Requests\Api\V1;

class CartSetItemRequest extends ApiFormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'qty' => ['required', 'integer', 'min:0', 'max:99'],
        ];
    }
}
