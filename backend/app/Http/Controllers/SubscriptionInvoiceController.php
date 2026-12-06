<?php

namespace App\Http\Controllers;

use App\Billing\Models\SubscriptionInvoice;
use App\Models\User;
use App\Support\AdminPermissions;
use Illuminate\View\View;

/** The printable GST invoice for a plan payment: the merchant sees their own, admins see all. */
class SubscriptionInvoiceController extends Controller
{
    public function seller(string $invoice): View
    {
        $user = auth('web')->user();
        $merchantId = $user instanceof User ? $user->sellerProfile?->id : null;
        $found = $merchantId !== null ? SubscriptionInvoice::query()->whereKey($invoice)->where('merchant_id', $merchantId)->first() : null;
        abort_if($found === null, 404);

        return view('billing.subscription-invoice', ['invoice' => $found, 'backUrl' => route('seller.billing')]);
    }

    public function admin(string $invoice): View
    {
        abort_unless(auth('admin')->user()?->can(AdminPermissions::BILLING_SUBSCRIPTIONS_VIEW), 403);
        $found = SubscriptionInvoice::query()->find($invoice);
        abort_if($found === null, 404);

        return view('billing.subscription-invoice', ['invoice' => $found, 'backUrl' => route('admin.billing.subscriptions.show', $found->merchant_id)]);
    }
}
