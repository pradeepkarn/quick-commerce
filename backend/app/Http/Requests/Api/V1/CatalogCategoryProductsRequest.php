<?php

namespace App\Http\Requests\Api\V1;

class CatalogCategoryProductsRequest extends ApiFormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'subCategoryId' => ['sometimes', 'required', 'integer', 'min:1'],
            'sort' => ['sometimes', 'required', 'in:relevance,price_asc,price_desc,discount,newest'],
            'cursor' => ['sometimes', 'required', 'string', 'max:512'],
        ];
    }
}
