<?php

namespace App\Http\Requests\Api\V1;

class OrderRateRequest extends ApiFormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'deliveryRating' => ['required', 'integer', 'between:1,5'],
            'itemsRating' => ['sometimes', 'integer', 'between:1,5'],
            'comment' => ['nullable', 'string', 'max:500'],
        ];
    }
}
