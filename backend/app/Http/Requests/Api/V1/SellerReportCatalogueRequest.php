<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\CatalogueReportField;
use Illuminate\Validation\Rule;

class SellerReportCatalogueRequest extends ApiFormRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'field' => ['required', Rule::enum(CatalogueReportField::class)],
            'message' => ['required', 'string', 'min:3', 'max:300'],
            'variantId' => ['nullable', 'string', 'regex:/^[0-9]{1,18}$/D'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'field.required' => 'Pick what is wrong.',
            'message.required' => 'Write a line about what is wrong.',
            'message.min' => 'Write a little more about what is wrong.',
        ];
    }
}
