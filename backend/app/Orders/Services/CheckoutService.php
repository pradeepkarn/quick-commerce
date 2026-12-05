<?php

namespace App\Orders\Services;

use App\Coupons\Contracts\CouponRedemptionInterface;
use App\Http\Controllers\Api\V1\Customer\AddressController;
use App\Models\CustomerAddress;
use App\Models\CustomerCart;
use App\Models\CustomerOrder;
use App\Models\CustomerOrderTransaction;
use App\Models\Listing;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\Store;
use App\Models\User;
use App\Payments\Enums\PaymentMethod;
use App\Payments\Services\AppOrderPaymentService;
use App\Payments\Services\PaymentSettingsService;
use App\Stores\Enums\DeliveryMode;
use App\Stores\Services\StoreAvailability;
use App\Stores\Tenancy\MerchantScope;
use DomainException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CheckoutService
{
    public function __construct(
        private readonly CartService $carts,
        private readonly AppOrderPaymentService $payments,
        private readonly CouponRedemptionInterface $coupons,
        private readonly PaymentSettingsService $paymentSettings,
        private readonly StoreAvailability $availability,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array{order: CustomerOrder, razorpay: array<string, mixed>|null}
     */
    public function place(Request $request, User $user, array $data): array
    {
        $cart = $this->carts->resolveCart($request);
        $addressId = (string) $data['addressId'];
        $address = ctype_digit($addressId)
            ? CustomerAddress::query()->where('user_id', $user->id)->find((int) $addressId)
            : null;

        if (! $address) {
            $this->abortInvalid(['addressId' => ['Select a valid delivery address.']]);
        }

        $instructions = $this->buildInstructions($data);
        $paymentMethod = (string) $data['paymentMethod'];
        $isCod = $paymentMethod === 'cod';
        $orderId = (string) Str::ulid();
        $orderNumber = 'SP-'.random_int(48000, 99999).strtoupper(Str::random(2));

        $quote = $this->validateQuote($cart, $address, (int) $data['cartVersion']);
        $charge = null;
        if ($isCod) {
            $this->assertCodAllowed((int) $quote['bill']['grandTotal']);
        } else {
            try {
                $charge = $this->payments->openCharge($orderId, $orderNumber, (int) $quote['bill']['grandTotal']);
            } catch (DomainException $e) {
                $this->abortError(503, 'payment_unavailable', $e->getMessage());
            }
        }

        $order = DB::transaction(function () use ($data, $user, $address, $paymentMethod, $instructions, $cart, $isCod, $orderId, $orderNumber, $charge, $quote): CustomerOrder {
            /** @var CustomerCart $lockedCart */
            $lockedCart = CustomerCart::query()->whereKey($cart->id)->lockForUpdate()->firstOrFail();

            // Shared locks: status, hours and archiving can't change under this checkout, while other checkouts at the
            // same store run in parallel. Stock is guarded by the listing row locks below.
            $merchant = SellerProfile::query()->sharedLock()->findOrFail($lockedCart->merchant_id);
            $store = Store::withoutGlobalScope(MerchantScope::class)->sharedLock()->findOrFail($lockedCart->store_id);
            $store->setRelation('merchant', $merchant);
            $lockedCart->setRelation('store', $store);
            $address = CustomerAddress::query()->where('user_id', $user->id)->lockForUpdate()->findOrFail($address->id);
            Listing::query()->where('store_id', $store->id)
                ->whereIn('product_variant_id', $lockedCart->items()->select('product_variant_id'))
                ->orderBy('id')->lockForUpdate()->get();

            $cartPayload = $this->validateQuote($lockedCart, $address, (int) $data['cartVersion']);
            if ($cartPayload['items'] !== $quote['items'] || $cartPayload['bill'] !== $quote['bill']) {
                $this->abortError(409, 'cart_changed', 'Your cart changed. Please check it again.');
            }
            if ($isCod) {
                $this->assertCodAllowed((int) $cartPayload['bill']['grandTotal']);
            }

            $resolvedItems = [];
            foreach ($cartPayload['items'] as $entry) {
                $variantId = (int) $entry['variant']['id'];
                /** @var ProductVariant|null $variant */
                $variant = ProductVariant::query()->with('product')->find($variantId);
                $listing = $variant ? $this->carts->activeListingForVariant($variant, $store->id) : null;

                if (! $listing || $listing->maxPerOrder() < $entry['qty']
                    || $listing->selling_price !== $entry['variant']['price'] || $listing->mrp !== $entry['variant']['mrp']) {
                    $this->abortError(409, 'out_of_stock', "{$entry['product']['name']} is no longer available.");
                }

                $resolvedItems[] = ['entry' => $entry, 'listing_id' => $listing->id, 'variant_id' => $variantId];
            }
            usort($resolvedItems, fn (array $a, array $b) => $a['listing_id'] <=> $b['listing_id']);

            $orderItemsData = [];
            foreach ($resolvedItems as $resolved) {
                $entry = $resolved['entry'];
                $qty = (int) $entry['qty'];

                /** @var Listing $lockedListing */
                $lockedListing = Listing::query()->whereKey($resolved['listing_id'])->lockForUpdate()->firstOrFail();

                $updated = Listing::query()
                    ->whereKey($lockedListing->id)
                    ->where('stock', '>=', $qty)
                    ->decrement('stock', $qty);

                if ($updated === 0) {
                    $available = max(0, (int) $lockedListing->fresh()->stock);
                    $msg = $available === 0
                        ? "{$entry['product']['name']} just went out of stock."
                        : "Only {$available} left for {$entry['product']['name']}.";
                    $this->abortError(409, 'out_of_stock', $msg);
                }

                $orderItemsData[] = [
                    'product_id' => (int) $entry['product']['id'],
                    'product_variant_id' => $resolved['variant_id'],
                    'listing_id' => $lockedListing->id,
                    'qty' => $qty,
                    'unit_price' => (int) $entry['variant']['price'],
                    'unit_mrp' => (int) $entry['variant']['mrp'],
                    'line_total' => (int) $entry['lineTotal'],
                    'line_mrp' => (int) $entry['lineMrp'],
                    'product_snapshot' => $entry['product'],
                    'variant_snapshot' => $entry['variant'],
                ];
            }

            $nowIso = now()->toIso8601String();
            $initialStatus = $isCod ? 'accepted' : 'placed';
            $timeline = [['status' => 'placed', 'label' => OrderStateMachine::label('placed'), 'at' => $nowIso]];
            if ($isCod) {
                $timeline[] = ['status' => 'accepted', 'label' => OrderStateMachine::label('accepted'), 'at' => $nowIso];
            }

            $order = CustomerOrder::query()->create([
                'id' => $orderId,
                'order_number' => $orderNumber,
                'user_id' => $user->id,
                'store_id' => $lockedCart->store_id,
                'merchant_id' => $lockedCart->merchant_id,
                'store_snapshot' => [
                    'name' => $store->name,
                    'location' => ['lat' => (float) $store->lat, 'lng' => (float) $store->lng],
                    'address' => $store->only(['address_line1', 'address_line2', 'city', 'state', 'postal_code']),
                ],
                // Platform pool until Phase 4 enforces rider eligibility by mode
                'delivery_mode' => DeliveryMode::PlatformPool->value,
                'status' => $initialStatus,
                'payment_method' => $paymentMethod,
                'payment_status' => 'pending',
                'grand_total' => (int) $cartPayload['bill']['grandTotal'],
                'item_count' => (int) $cartPayload['itemCount'],
                'bill_snapshot' => $cartPayload['bill'],
                'address_snapshot' => AddressController::serialize($address),
                'timeline' => $timeline,
                'delivery_otp' => (string) random_int(1000, 9999),
                'delivery_instructions' => $instructions,
                'razorpay_order_id' => $charge['gatewayOrderId'] ?? null,
            ]);

            foreach ($orderItemsData as $itemData) {
                $order->items()->create($itemData);
            }

            if ($cartPayload['coupon'] !== null) {
                $evaluation = $this->carts->lastCouponEvaluation();
                try {
                    $redemption = $evaluation !== null
                        ? $this->coupons->redeem($evaluation, (string) $user->id, AppOrderCancellation::couponReference($orderId), AppOrderCancellation::couponReference($orderId))
                        : null;
                } catch (DomainException) {
                    $redemption = null;
                }
                if ($redemption === null || ! $redemption->success) {
                    $this->abortError(409, 'coupon_unavailable', 'Your coupon can no longer be used. Please check your cart again.');
                }
            }

            CustomerOrderTransaction::query()->create(['customer_order_id' => $order->id] + ($charge !== null
                ? $this->payments->chargeAttributes($charge, (int) $order->grand_total, $paymentMethod)
                : [
                    'type' => 'cod_due',
                    'gateway' => 'cod',
                    'status' => 'pending',
                    'amount' => (int) $order->grand_total,
                    'meta' => ['payment_method' => $paymentMethod],
                ]));

            $lockedCart->items()->delete();
            $lockedCart->coupon_code = null;
            $lockedCart->tip = 0;
            $lockedCart->version++;
            $lockedCart->save();

            return $order->load('items');
        }, attempts: 3);

        return [
            'order' => $order,
            'razorpay' => $isCod ? null : $this->payments->start($order, $user),
        ];
    }

    /** @return array<string, mixed> */
    private function validateQuote(CustomerCart $cart, CustomerAddress $address, int $version): array
    {
        if ($cart->version !== $version) {
            $this->abortError(409, 'cart_changed', 'Your cart changed. Please check it again.');
        }
        if (! $cart->store->isOpenAt(now())) {
            $this->abortError(409, 'store_closed', 'The selected store is closed.');
        }
        if (! $this->availability->covers($cart->store, $address->lat, $address->lng)) {
            $this->abortInvalid(['addressId' => ['This address is outside the selected store’s delivery area.']]);
        }
        $quote = $this->carts->serializeCart($cart);
        if ($quote['unavailableItems'] !== []) {
            $this->abortError(409, 'out_of_stock', 'Some items are no longer available.');
        }
        if ($quote['items'] === []) {
            $this->abortInvalid(['cart' => ['Your cart is empty.']]);
        }
        if ($quote['bill']['itemsTotal'] < $cart->store->min_order_paise) {
            $this->abortInvalid(['cart' => [(string) $quote['blockReason']]]);
        }
        if ($cart->coupon_code !== null && $quote['coupon'] === null) {
            $this->abortError(409, 'coupon_unavailable', 'Your coupon can no longer be used. Please check your cart again.');
        }

        return $quote;
    }

    private function assertCodAllowed(int $total): void
    {
        try {
            $this->paymentSettings->assertAllowed(PaymentMethod::CashOnDelivery, $total);
        } catch (DomainException $e) {
            $this->abortInvalid(['paymentMethod' => [$e->getMessage()]]);
        }
    }

    /** @param array<string, mixed> $data */
    private function buildInstructions(array $data): ?string
    {
        $notes = [];
        if (! empty($data['dontRingBell'])) {
            $notes[] = "Don't ring the bell";
        }
        if (! empty($data['leaveAtDoor'])) {
            $notes[] = 'Leave at door';
        }
        if (filled($data['deliveryInstructions'] ?? null)) {
            $notes[] = trim((string) $data['deliveryInstructions']);
        }

        return $notes !== [] ? implode('. ', $notes) : null;
    }

    /** @param array<string, list<string>> $fields */
    private function abortInvalid(array $fields): never
    {
        throw new HttpResponseException(response()->json([
            'error' => [
                'code' => 'validation_failed',
                'message' => 'Please check the highlighted fields.',
                'fields' => $fields,
            ],
        ], 422));
    }

    private function abortError(int $status, string $code, string $message): never
    {
        throw new HttpResponseException(response()->json([
            'error' => ['code' => $code, 'message' => $message],
        ], $status));
    }
}
