<?php

namespace App\Http\Requests\Api\V1;

class OrderVerifyPaymentRequest extends ApiFormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'razorpayPaymentId' => ['required', 'string', 'max:120'],
            'razorpayOrderId' => ['required', 'string', 'max:120'],
            'razorpaySignature' => ['required', 'string', 'max:256'],
        ];
    }
}
