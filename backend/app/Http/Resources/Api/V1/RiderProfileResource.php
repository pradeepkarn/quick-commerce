<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Rider;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Rider */
class RiderProfileResource extends JsonResource
{
    public function __construct(
        Rider $resource,
        private readonly int $deliveredCount = 0,
        private readonly int $earningsPaise = 0,
    ) {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'name' => (string) $this->name,
            'phone' => (string) $this->phone,
            'vehicleType' => (string) $this->vehicle_type,
            'payType' => (string) $this->pay_type,
            'isOnline' => (bool) $this->is_online,
            'deliveredCount' => $this->deliveredCount,
            'earningsPaise' => $this->earningsPaise,
            'codCashInHandPaise' => (int) $this->cod_cash_in_hand_paise,
        ];
    }
}
