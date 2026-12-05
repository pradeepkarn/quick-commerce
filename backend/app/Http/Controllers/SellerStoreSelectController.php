<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Stores\Access\SellerAccessResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Seller panel: switch the store to work in. Store-specific pages start fresh in the new store. */
class SellerStoreSelectController
{
    public function __invoke(Request $request, SellerAccessResolver $resolver, string $storeId): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $resolver->select($user, $request->session(), $storeId), 404);

        return redirect()->route('seller.orders.index');
    }
}
