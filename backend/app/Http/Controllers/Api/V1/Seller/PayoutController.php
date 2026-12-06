<?php

namespace App\Http\Controllers\Api\V1\Seller;

use App\Settlements\Contracts\SellerLedgerServiceInterface;
use App\Settlements\Contracts\SellerMoneyOverviewInterface;
use App\Stores\Tenancy\MerchantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Owner only (route permission): read-only money view for the app; statements and fee invoices stay on the web. */
class PayoutController
{
    public function __invoke(Request $request, SellerLedgerServiceInterface $ledger, SellerMoneyOverviewInterface $overview): JsonResponse
    {
        $merchant = MerchantContext::access($request)?->merchant;
        abort_unless($merchant !== null, 403);

        $balance = $ledger->getSellerBalance($merchant->id);

        return response()->json(['data' => [
            'balance' => [
                'onHold' => $balance->onHoldPaise,
                'eligible' => $balance->eligiblePaise,
                'inPayout' => $balance->inPayoutPaise,
                'lifetimePaid' => $balance->lifetimePaidPaise,
                'carriedNegative' => $balance->carriedNegativePaise,
            ],
            ...$overview->recent($merchant->id),
            'webUrl' => route('seller.payments.index'),
        ]]);
    }
}
