<?php

namespace App\Stores\Services;

use App\Models\Store;
use App\Stores\Tenancy\MerchantContext;
use App\Stores\Tenancy\MerchantScope;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Str;

final class SellerStoreSelection
{
    public function find(int $merchantId): ?Store
    {
        $request = request();
        // Seller API: the store was already checked against the account's memberships for this request
        $access = MerchantContext::access($request);
        if ($access !== null) {
            return $access->merchant?->id === $merchantId ? $access->store : null;
        }

        $selected = $request->is('api/v1/seller/*')
            ? $request->header('X-Store-Id')
            : ($request->hasSession() ? $request->session()->get('seller_store_id') : null);
        $stores = Store::withoutGlobalScope(MerchantScope::class)
            ->where('merchant_id', $merchantId)->whereNull('archived_at');

        if ($selected !== null) {
            return is_string($selected) && Str::isUlid($selected) ? $stores->find($selected) : null;
        }

        $available = $stores->limit(2)->get();

        return $available->count() === 1 ? $available->first() : null;
    }

    public function require(int $merchantId): Store
    {
        return $this->find($merchantId) ?? throw new HttpResponseException(response()->json(['error' => [
            'code' => 'validation_failed', 'message' => 'Select one of your stores.',
            'fields' => ['X-Store-Id' => ['Select one of your active stores.']],
        ]], 422));
    }
}
