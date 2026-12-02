<?php

namespace App\Http\Requests\Api\V1;

class CatalogSearchRequest extends ApiFormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'q' => ['required', 'string', 'max:120'],
            'sort' => ['sometimes', 'required', 'in:relevance,price_asc,price_desc,discount,newest'],
            'cursor' => ['sometimes', 'required', 'string', 'max:512'],
        ];
    }
}
