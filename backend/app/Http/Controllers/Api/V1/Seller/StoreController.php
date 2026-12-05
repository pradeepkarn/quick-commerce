<?php

namespace App\Http\Controllers\Api\V1\Seller;

use App\Models\User;
use App\Stores\Access\SellerAccessResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StoreController
{
    /** The stores this account may work in, with its role in each, to pick one as X-Store-Id. */
    public function __invoke(Request $request, SellerAccessResolver $resolver): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return response()->json(['data' => $resolver->stores($user)->map(fn (array $entry) => [
            'id' => $entry['store']->id,
            'name' => $entry['store']->name,
            'role' => $entry['role']->value,
            'isOpen' => (bool) $entry['store']->is_open,
        ])->all()]);
    }
}
