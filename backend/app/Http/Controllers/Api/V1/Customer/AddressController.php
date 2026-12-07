<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Models\CustomerAddress;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class AddressController
{
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $addresses = CustomerAddress::query()
            ->where('user_id', $user->id)
            ->orderByDesc('is_default')
            ->orderByDesc('id')
            ->get()
            ->map(fn (CustomerAddress $a) => self::serialize($a))
            ->values();

        return response()->json(['data' => $addresses]);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validator = Validator::make($request->all(), [
            'label' => ['required', 'in:home,work,other'],
            'customLabel' => ['nullable', 'string', 'max:60'],
            'houseDetails' => ['required', 'string', 'max:300'],
            'area' => ['required', 'string', 'max:255'],
            'landmark' => ['nullable', 'string', 'max:255'],
            'city' => ['required', 'string', 'max:120'],
            'state' => ['required', 'string', 'max:120'],
            'postalCode' => ['required', 'string', 'max:10'],
            'location' => ['required', 'array'],
            'location.lat' => ['required', 'numeric', 'between:-90,90'],
            'location.lng' => ['required', 'numeric', 'between:-180,180'],
            'receiverName' => ['required', 'string', 'max:120'],
            'receiverPhone' => ['required', 'string', 'max:15'],
            'isDefault' => ['sometimes', 'boolean'],
        ]);

        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        $hasAny = CustomerAddress::query()->where('user_id', $user->id)->exists();
        $makeDefault = (bool) $request->boolean('isDefault') || ! $hasAny;

        $address = DB::transaction(function () use ($user, $request, $makeDefault): CustomerAddress {
            if ($makeDefault) {
                CustomerAddress::query()->where('user_id', $user->id)->update(['is_default' => false]);
            }

            return CustomerAddress::query()->create([
                'user_id' => $user->id,
                'type' => $request->string('label')->toString(),
                'custom_label' => $request->input('customLabel'),
                'address_line' => $request->string('houseDetails')->trim()->toString(),
                'locality' => $request->string('area')->trim()->toString(),
                'landmark' => $request->input('landmark'),
                'city' => $request->string('city')->trim()->toString(),
                'state' => $request->string('state')->trim()->toString(),
                'pincode' => $request->string('postalCode')->trim()->toString(),
                'lat' => (float) $request->input('location.lat'),
                'lng' => (float) $request->input('location.lng'),
                'name' => $request->string('receiverName')->trim()->toString(),
                'phone' => $request->string('receiverPhone')->trim()->toString(),
                'is_default' => $makeDefault,
            ]);
        });

        return response()->json(['data' => self::serialize($address)], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $address = ctype_digit($id)
            ? CustomerAddress::query()->where('user_id', $user->id)->find((int) $id)
            : null;

        if (! $address) {
            return response()->json(['error' => ['code' => 'not_found', 'message' => 'Address not found.']], 404);
        }

        $validator = Validator::make($request->all(), [
            'label' => ['sometimes', 'in:home,work,other'],
            'customLabel' => ['sometimes', 'nullable', 'string', 'max:60'],
            'houseDetails' => ['sometimes', 'string', 'max:300'],
            'area' => ['sometimes', 'string', 'max:255'],
            'landmark' => ['sometimes', 'nullable', 'string', 'max:255'],
            'city' => ['sometimes', 'string', 'max:120'],
            'state' => ['sometimes', 'string', 'max:120'],
            'postalCode' => ['sometimes', 'string', 'max:10'],
            'location' => ['sometimes', 'array'],
            'location.lat' => ['required_with:location', 'numeric', 'between:-90,90'],
            'location.lng' => ['required_with:location', 'numeric', 'between:-180,180'],
            'receiverName' => ['sometimes', 'string', 'max:120'],
            'receiverPhone' => ['sometimes', 'string', 'max:15'],
            'isDefault' => ['sometimes', 'boolean'],
        ]);

        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        DB::transaction(function () use ($user, $request, $address): void {
            if ($request->boolean('isDefault')) {
                CustomerAddress::query()->where('user_id', $user->id)->whereKeyNot($address->id)->update(['is_default' => false]);
            }

            $updates = [];
            if ($request->has('label')) {
                $updates['type'] = $request->string('label')->toString();
            }
            if ($request->has('customLabel')) {
                $updates['custom_label'] = $request->input('customLabel');
            }
            if ($request->has('houseDetails')) {
                $updates['address_line'] = $request->string('houseDetails')->trim()->toString();
            }
            if ($request->has('area')) {
                $updates['locality'] = $request->string('area')->trim()->toString();
            }
            if ($request->has('landmark')) {
                $updates['landmark'] = $request->input('landmark');
            }
            if ($request->has('city')) {
                $updates['city'] = $request->string('city')->trim()->toString();
            }
            if ($request->has('state')) {
                $updates['state'] = $request->string('state')->trim()->toString();
            }
            if ($request->has('postalCode')) {
                $updates['pincode'] = $request->string('postalCode')->trim()->toString();
            }
            if ($request->has('location')) {
                $updates['lat'] = (float) $request->input('location.lat');
                $updates['lng'] = (float) $request->input('location.lng');
            }
            if ($request->has('receiverName')) {
                $updates['name'] = $request->string('receiverName')->trim()->toString();
            }
            if ($request->has('receiverPhone')) {
                $updates['phone'] = $request->string('receiverPhone')->trim()->toString();
            }
            if ($request->has('isDefault')) {
                $updates['is_default'] = $request->boolean('isDefault');
            }

            if ($updates !== []) {
                $address->update($updates);
            }
        });

        $address->refresh();

        return response()->json(['data' => self::serialize($address)]);
    }

    public function destroy(Request $request, string $id): Response|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $address = ctype_digit($id)
            ? CustomerAddress::query()->where('user_id', $user->id)->find((int) $id)
            : null;

        if (! $address) {
            return response()->json(['error' => ['code' => 'not_found', 'message' => 'Address not found.']], 404);
        }

        $address->delete();

        return response()->noContent();
    }

    /**
     * @return array{id: string, label: string, customLabel: string|null, houseDetails: string|null, area: string|null, landmark: string|null, city: string|null, state: string|null, postalCode: string|null, location: array{lat: float, lng: float}, receiverName: string|null, receiverPhone: string|null, isDefault: bool, serviceable: bool}
     */
    public static function serialize(CustomerAddress $address): array
    {
        return [
            'id' => (string) $address->id,
            'label' => in_array($address->type, ['home', 'work', 'other'], true) ? $address->type : 'other',
            'customLabel' => $address->custom_label,
            'houseDetails' => $address->address_line,
            'area' => $address->locality,
            'landmark' => $address->landmark,
            'city' => $address->city,
            'state' => $address->state,
            'postalCode' => $address->pincode,
            'location' => [
                'lat' => (float) ($address->lat ?? 28.5706),
                'lng' => (float) ($address->lng ?? 77.3261),
            ],
            'receiverName' => $address->name,
            'receiverPhone' => $address->phone,
            'isDefault' => (bool) $address->is_default,
            'serviceable' => true,
        ];
    }

    /** @param array<string, array<string>> $fields field name => messages, as the validator gives them */
    private function invalid(array $fields): JsonResponse
    {
        return response()->json(['error' => [
            'code' => 'validation_failed',
            'message' => 'Please check the highlighted fields.',
            'fields' => $fields,
        ]], 422);
    }
}
