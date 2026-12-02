<?php

namespace App\Http\Requests\Api\V1;

class RiderSetOnlineRequest extends ApiFormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'isOnline' => ['required', 'boolean'],
        ];
    }
}
