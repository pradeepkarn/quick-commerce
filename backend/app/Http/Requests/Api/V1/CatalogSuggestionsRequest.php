<?php

namespace App\Http\Requests\Api\V1;

class CatalogSuggestionsRequest extends ApiFormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:120'],
        ];
    }
}
