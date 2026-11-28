<?php

namespace App\Shipping\Services;

use App\Orders\Contracts\SellerOrderFulfillmentInterface;
use App\Orders\Contracts\SellerOrderShippingDetailsLookupInterface;
use App\Orders\DTOs\SellerOrderShippingDetailsDto;
use App\Sellers\Contracts\SellerPickupAddressLookupInterface;
use App\Shipping\Contracts\CarrierManagerInterface;
use App\Shipping\Contracts\ShipmentLookupInterface;
use App\Shipping\Contracts\ShipmentServiceInterface;
use App\Shipping\Drivers\FakeCarrierDriver;
use App\Shipping\Drivers\ShiprocketCarrierDriver;
use App\Shipping\DTOs\CreateShipmentRequestDto;
use App\Shipping\DTOs\CreateShipmentResponseDto;
use App\Shipping\DTOs\ShipmentSummaryDto;
use App\Shipping\DTOs\TrackingStatusDto;
use App\Shipping\Enums\ShipmentDirection;
use App\Shipping\Enums\ShipmentEventType;
use App\Shipping\Enums\ShipmentPurpose;
use App\Shipping\Enums\ShipmentStatus;
use App\Shipping\Events\ShipmentDeliveryFailed;
use App\Shipping\Events\ShipmentLost;
use App\Shipping\Events\ShipmentPartialDelivered;
use App\Shipping\Events\ShipmentReshipCancelled;
use App\Shipping\Events\ShipmentReshipDelivered;
use App\Shipping\Events\ShipmentReshipReturned;
use App\Shipping\Events\ShipmentReturnLost;
use App\Shipping\Events\ShipmentReturnPickupCancelled;
use App\Shipping\Events\ShipmentReturnPickupFailed;
use App\Shipping\Events\ShipmentReturnReceived;
use App\Shipping\Events\ShipmentRtoDelivered;
use App\Shipping\Events\ShipmentRtoInitiated;
use App\Shipping\Models\Shipment;
use App\Shipping\Models\ShipmentEvent;
use App\Shipping\Models\ShipmentItem;
use App\Shipping\Support\CarrierPriceQuote;
use Carbon\Carbon;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ShipmentService implements ShipmentServiceInterface
{
    public function __construct(
        protected CarrierManagerInterface $carrierManager,
        protected SellerOrderFulfillmentInterface $orderFulfillment,
        protected SellerOrderShippingDetailsLookupInterface $shippingDetailsLookup,
        protected SellerPickupAddressLookupInterface $pickupAddressLookup,
        protected SellerWarehouseRegistry $warehouses,
    ) {}

    public function requestShipmentForSellerOrder(
        string $sellerOrderId,
        int $actualWeightGrams,
        int $lengthCm,
        int $widthCm,
        int $heightCm,
        ?string $pickupDate = null,
    ): Shipment {
        $details = $this->shippingDetailsLookup->getShippingDetails($sellerOrderId);
        if (! $details) {
            throw new DomainException("Order details not found for seller order {$sellerOrderId}.");
        }

        $divisor = (int) config('shipping.volumetric_divisor', 5000);
        $volumetricWeightGrams = (int) round((($lengthCm * $widthCm * $heightCm) / $divisor) * 1000);
        $chargeableWeightGrams = max($actualWeightGrams, $volumetricWeightGrams);

        // Suggested account only (no courier call); admin staff confirm or change it when booking
        $suggested = $this->quotesFor($details, $chargeableWeightGrams)[0] ?? null;

        $box = [
            'provider' => $suggested->provider ?? $this->carrierManager->getActiveDriverName(),
            'actual_weight_grams' => $actualWeightGrams,
            'volumetric_weight_grams' => $volumetricWeightGrams,
            'chargeable_weight_grams' => $chargeableWeightGrams,
            'length_cm' => $lengthCm,
            'width_cm' => $widthCm,
            'height_cm' => $heightCm,
            'is_cod' => $details->isCod,
            'cod_amount_paise' => $details->codAmountPaise,
            'declared_value_paise' => $details->grandTotalPaise,
            'pickup_date' => $pickupDate,
            'estimated_carrier_charges_paise' => $suggested ? $suggested->forwardPaise + $suggested->codPaise : 0,
        ];

        return DB::transaction(function () use ($sellerOrderId, $details, $box) {
            /** @var Shipment|null $existing */
            $existing = Shipment::where('seller_order_id', $sellerOrderId)
                ->where('direction', ShipmentDirection::Forward->value)
                ->where('purpose', ShipmentPurpose::Original->value)
                ->where('status', '!=', ShipmentStatus::Cancelled->value)
                ->lockForUpdate()
                ->first();

            if ($existing && $existing->booking_status === Shipment::BOOKING_IN_PROGRESS) {
                throw new DomainException('The courier is being booked for this order right now.');
            }

            if ($existing && ($existing->isBooked() || $existing->awb)) {
                throw new DomainException('This order is already booked with the courier.');
            }

            if ($existing) {
                $existing->update($box + ['booking_status' => Shipment::BOOKING_PENDING, 'booking_error' => null]);

                return $existing;
            }

            /** @var Shipment $shipment */
            $shipment = Shipment::create($box + [
                'seller_order_id' => $details->sellerOrderId,
                'order_id' => $details->orderId,
                'seller_profile_id' => $details->sellerProfileId,
                'fulfillment_attempt' => Shipment::where('seller_order_id', $sellerOrderId)
                    ->where('direction', ShipmentDirection::Forward->value)
                    ->where('purpose', ShipmentPurpose::Original->value)
                    ->count() + 1,
                'creation_step' => 'awaiting_review',
                'booking_status' => Shipment::BOOKING_PENDING,
                'status' => ShipmentStatus::Created,
            ]);

            return $shipment;
        });
    }

    public function quotesForShipment(string $shipmentId): array
    {
        /** @var Shipment $shipment */
        $shipment = Shipment::findOrFail($shipmentId);
        $details = $this->shippingDetailsLookup->getShippingDetails($shipment->seller_order_id);

        return $details ? $this->quotesFor($details, (int) $shipment->chargeable_weight_grams) : [];
    }

    /**
     * @return list<CarrierPriceQuote>
     */
    protected function quotesFor(SellerOrderShippingDetailsDto $details, int $chargeableWeightGrams): array
    {
        return $this->carrierManager->quotesFor(
            chargeableWeightGrams: $chargeableWeightGrams,
            pickupPincode: $details->sellerPickup->postalCode ?? $details->sellerPickupPostalCode,
            pickupCity: $details->sellerPickup->city ?? $details->sellerPickupCity,
            deliveryPincode: $details->customerPostalCode,
            deliveryCity: $details->customerCity,
            isCod: $details->isCod,
            codAmountPaise: $details->codAmountPaise,
        );
    }

    public function createShipmentForSellerOrder(
        string $sellerOrderId,
        int $actualWeightGrams,
        int $lengthCm,
        int $widthCm,
        int $heightCm,
        ?string $pickupDate = null,
    ): Shipment {
        // Idempotency: check if active non-cancelled shipment already exists
        /** @var Shipment|null $existing */
        $existing = Shipment::where('seller_order_id', $sellerOrderId)
            ->where('direction', ShipmentDirection::Forward->value)
            ->where('purpose', ShipmentPurpose::Original->value)
            ->where('status', '!=', ShipmentStatus::Cancelled->value)
            ->first();

        if ($existing && $existing->creation_step === 'label_ready') {
            return $existing;
        }

        $details = $this->shippingDetailsLookup->getShippingDetails($sellerOrderId);
        if (! $details) {
            throw new DomainException("Order details not found for seller order {$sellerOrderId}.");
        }

        // Calculate volumetric and chargeable weights
        $divisor = (int) config('shipping.volumetric_divisor', 5000);
        $volumetricWeightGrams = (int) round((($lengthCm * $widthCm * $heightCm) / $divisor) * 1000);
        $chargeableWeightGrams = max($actualWeightGrams, $volumetricWeightGrams);

        // A retry stays on the courier account it started on; a new package goes to the cheapest account whose
        // warehouse for the order's pickup address is (or can be) registered
        [$provider, $pickupAlias, $estimatedChargesPaise] = $existing
            ? [$existing->provider, $this->pickupWarehouseAlias($details, $existing->provider), (int) $existing->estimated_carrier_charges_paise]
            : $this->chooseProvider($details, $chargeableWeightGrams);

        $driver = $this->carrierManager->driver($provider);

        // Generate GST Invoice Number
        $invoice = $this->orderFulfillment->getOrCreateInvoiceNumber($sellerOrderId);

        $requestDto = new CreateShipmentRequestDto(
            sellerOrderId: $sellerOrderId,
            actualWeightGrams: $actualWeightGrams,
            lengthCm: $lengthCm,
            widthCm: $widthCm,
            heightCm: $heightCm,
            preferredDispatchDate: $pickupDate,
            pickupLocationAlias: $pickupAlias,
        );

        $previousAttempts = Shipment::where('seller_order_id', $sellerOrderId)
            ->where('direction', ShipmentDirection::Forward->value)
            ->where('purpose', ShipmentPurpose::Original->value)
            ->count();
        $attempt = $existing ? ($existing->fulfillment_attempt ?: 1) : ($previousAttempts + 1);

        $targetShipment = $existing;
        if (! $targetShipment) {
            /** @var Shipment $targetShipment */
            $targetShipment = Shipment::create([
                'seller_order_id' => $details->sellerOrderId,
                'order_id' => $details->orderId,
                'seller_profile_id' => $details->sellerProfileId,
                'provider' => $provider,
                'fulfillment_attempt' => $attempt,
                'creation_step' => 'pending',
                'status' => ShipmentStatus::Created,
                'actual_weight_grams' => $actualWeightGrams,
                'volumetric_weight_grams' => $volumetricWeightGrams,
                'chargeable_weight_grams' => $chargeableWeightGrams,
                'length_cm' => $lengthCm,
                'width_cm' => $widthCm,
                'height_cm' => $heightCm,
                'is_cod' => $details->isCod,
                'cod_amount_paise' => $details->codAmountPaise,
                'declared_value_paise' => $details->grandTotalPaise,
                'pickup_date' => $pickupDate,
            ]);
        }

        $response = $driver instanceof ShiprocketCarrierDriver
            ? $driver->createShipment($requestDto, $details, $invoice, $targetShipment)
            : $driver->createShipment($requestDto, $details, $invoice);
        if (! $response->success || empty($response->awb)) {
            throw new DomainException('Carrier shipment manifestation failed: '.($response->errorMessage ?? 'Unknown error'));
        }

        return DB::transaction(function () use (
            $details,
            $driver,
            $estimatedChargesPaise,
            $response,
            $targetShipment,
            $actualWeightGrams,
            $volumetricWeightGrams,
            $chargeableWeightGrams,
            $lengthCm,
            $widthCm,
            $heightCm,
            $pickupDate,
            $attempt
        ) {
            $rawMeta = $response->rawResponse ?? [];
            $courierName = $rawMeta['courier_name'] ?? null;
            $provOrderId = isset($rawMeta['shiprocket_order_id']) ? (string) $rawMeta['shiprocket_order_id'] : null;
            $provShipmentId = isset($rawMeta['shiprocket_shipment_id']) ? (string) $rawMeta['shiprocket_shipment_id'] : null;

            $targetShipment->update([
                'courier_name' => $courierName,
                'awb' => $response->awb,
                'vendor_wbn' => $response->vendorWbn,
                'provider_order_id' => $provOrderId,
                'provider_shipment_id' => $provShipmentId,
                'fulfillment_attempt' => $attempt,
                'creation_step' => 'label_ready',
                'booking_status' => Shipment::BOOKING_BOOKED,
                'booking_error' => null,
                'public_tracking_url' => $response->publicTrackingUrl,
                'status' => ShipmentStatus::Created,
                'actual_weight_grams' => $actualWeightGrams,
                'volumetric_weight_grams' => $volumetricWeightGrams,
                'chargeable_weight_grams' => $chargeableWeightGrams,
                'length_cm' => $lengthCm,
                'width_cm' => $widthCm,
                'height_cm' => $heightCm,
                'is_cod' => $details->isCod,
                'cod_amount_paise' => $details->codAmountPaise,
                'declared_value_paise' => $details->grandTotalPaise,
                'pickup_date' => $pickupDate,
                'estimated_carrier_charges_paise' => $response->estimatedChargesPaise ?: $estimatedChargesPaise,
                'raw_metadata' => $response->rawResponse,
            ]);

            // Attempt to fetch label PDF if not already saved
            if (! $targetShipment->label_path || ! Storage::disk('local')->exists($targetShipment->label_path)) {
                try {
                    $labelBinary = $driver->downloadLabel($targetShipment->awb);
                    $labelPath = "shipping_labels/{$targetShipment->id}.pdf";
                    Storage::disk('local')->put($labelPath, $labelBinary);
                    $targetShipment->update([
                        'label_path' => $labelPath,
                        'label_generated_at' => now(),
                    ]);
                } catch (\Throwable $e) {
                    Log::warning('Initial label download deferred', [
                        'shipment_id' => $targetShipment->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            // Create initial event if not created (once per shipment, so the key needs no timestamp)
            if (! ShipmentEvent::where('shipment_id', $targetShipment->id)->where('status', ShipmentStatus::Created)->exists()) {
                ShipmentEvent::create([
                    'shipment_id' => $targetShipment->id,
                    'event_key' => "{$targetShipment->id}:created",
                    'event_type' => ShipmentEventType::ShipmentCreated,
                    'provider' => $driver->name(),
                    'status' => ShipmentStatus::Created,
                    'provider_status' => 'Created',
                    'description' => 'Shipment package created with carrier',
                    'occurred_at' => now(),
                    'received_at' => now(),
                ]);
            }

            // Mark seller order as Shipped in Orders module
            $this->orderFulfillment->markShipped(
                sellerOrderId: $details->sellerOrderId,
                courierName: $driver->name(),
                trackingNumber: $response->awb,
            );

            return $targetShipment;
        });
    }

    public function createReshipBooking(string $sellerOrderId, array $units, int $codAmountPaise, int $declaredValuePaise): ShipmentSummaryDto
    {
        $parent = $this->originalShipmentFor($sellerOrderId);

        return $this->createPendingBooking($parent, ShipmentPurpose::Reship, $units, [
            'is_cod' => $codAmountPaise > 0,
            'cod_amount_paise' => $codAmountPaise,
            'declared_value_paise' => $declaredValuePaise,
        ]);
    }

    public function createShipBackBooking(string $sellerOrderId, array $units, int $declaredValuePaise): ShipmentSummaryDto
    {
        return $this->createPendingBooking($this->originalShipmentFor($sellerOrderId), ShipmentPurpose::ShipBack, $units, [
            'is_cod' => false,
            'cod_amount_paise' => 0,
            'declared_value_paise' => $declaredValuePaise,
        ]);
    }

    public function createReturnPickupBooking(string $sellerOrderId, array $units, int $declaredValuePaise, string $returnReason): ShipmentSummaryDto
    {
        $parent = $this->originalShipmentFor($sellerOrderId);

        return $this->createPendingBooking($parent, ShipmentPurpose::CustomerReturn, $units, [
            'is_cod' => false,
            'cod_amount_paise' => 0,
            'declared_value_paise' => $declaredValuePaise,
            'return_reason' => substr($returnReason, 0, 120),
        ]);
    }

    public function bookShipment(string $shipmentId, ?string $provider = null): ShipmentSummaryDto
    {
        if ($provider !== null) {
            /** @var Shipment $pending */
            $pending = Shipment::findOrFail($shipmentId);
            $this->assertBookableProvider($pending, $provider);
        }

        // Claim the booking atomically (no lock is held while the courier is called); a second click finds nothing to claim
        $claimed = Shipment::where('id', $shipmentId)
            ->whereIn('booking_status', [Shipment::BOOKING_PENDING, Shipment::BOOKING_FAILED])
            ->update(['booking_status' => Shipment::BOOKING_IN_PROGRESS, 'booking_error' => null]);
        if ($claimed === 0) {
            throw new DomainException('This shipment is not waiting for a courier booking.');
        }

        /** @var Shipment $shipment */
        $shipment = Shipment::with('items')->findOrFail($shipmentId);

        // A seller's package (Ready to ship): booked on the account admin staff picked, then the order is shipped
        if ($shipment->direction === ShipmentDirection::Forward && $shipment->purpose === ShipmentPurpose::Original) {
            return $this->bookSellerPackage($shipment, $provider);
        }
        $driver = $this->carrierManager->driver($shipment->provider);

        try {
            $details = $this->shippingDetailsLookup->getShippingDetails($shipment->seller_order_id);
            if (! $details) {
                throw new DomainException("Order details not found for seller order {$shipment->seller_order_id}.");
            }

            $units = $shipment->items->mapWithKeys(fn (ShipmentItem $item) => [$item->order_item_id => $item->qty])->all();
            $bookingDetails = $details->forReship($units, $shipment->cod_amount_paise, (int) $shipment->declared_value_paise);
            $invoice = $this->orderFulfillment->getOrCreateInvoiceNumber($shipment->seller_order_id);
            $requestDto = new CreateShipmentRequestDto(
                sellerOrderId: $shipment->seller_order_id,
                actualWeightGrams: $shipment->actual_weight_grams,
                lengthCm: $shipment->length_cm,
                widthCm: $shipment->width_cm,
                heightCm: $shipment->height_cm,
                preferredDispatchDate: null,
                pickupLocationAlias: $this->pickupWarehouseAlias($details, $shipment->provider),
            );

            $response = match (true) {
                $shipment->isReverse() => $driver->createReverseShipment($requestDto, $bookingDetails, $invoice, (string) $shipment->return_reason, $shipment),
                $driver instanceof ShiprocketCarrierDriver => $driver->createShipment($requestDto, $bookingDetails, $invoice, $shipment),
                default => $driver->createShipment($requestDto, $bookingDetails, $invoice),
            };
        } catch (\Throwable $e) {
            $response = new CreateShipmentResponseDto(success: false, awb: null, vendorWbn: null, publicTrackingUrl: null, errorMessage: $e->getMessage());
        }

        if (! $response->success || empty($response->awb)) {
            // Kept for retry: same shipment, same items; nothing is reserved or charged again
            $shipment->update([
                'booking_status' => Shipment::BOOKING_FAILED,
                'booking_error' => substr((string) ($response->errorMessage ?? 'Courier booking failed'), 0, 2000),
            ]);

            return $this->summary($shipment->id);
        }

        $rawMeta = $response->rawResponse ?? [];
        $shipment->update([
            'courier_name' => $rawMeta['courier_name'] ?? $shipment->courier_name,
            'awb' => $response->awb,
            'vendor_wbn' => $response->vendorWbn,
            'provider_order_id' => $shipment->provider_order_id ?? (isset($rawMeta['shiprocket_order_id']) ? (string) $rawMeta['shiprocket_order_id'] : null),
            'provider_shipment_id' => $shipment->provider_shipment_id ?? (isset($rawMeta['shiprocket_shipment_id']) ? (string) $rawMeta['shiprocket_shipment_id'] : null),
            'creation_step' => 'label_ready',
            'booking_status' => Shipment::BOOKING_BOOKED,
            'public_tracking_url' => $response->publicTrackingUrl,
            'estimated_carrier_charges_paise' => $response->estimatedChargesPaise,
            'raw_metadata' => $response->rawResponse,
        ]);

        ShipmentEvent::firstOrCreate(['event_key' => "{$shipment->id}:created"], [
            'shipment_id' => $shipment->id,
            'event_type' => ShipmentEventType::ShipmentCreated,
            'provider' => $driver->name(),
            'status' => ShipmentStatus::Created,
            'provider_status' => 'Created',
            'description' => $shipment->isReverse() ? 'Return pickup booked with carrier' : 'Shipment booked with carrier',
            'occurred_at' => now(),
            'received_at' => now(),
        ]);

        if (! $shipment->isReverse()) {
            try {
                $labelPath = "shipping_labels/{$shipment->id}.pdf";
                Storage::disk('local')->put($labelPath, $driver->downloadLabel((string) $shipment->awb));
                $shipment->update(['label_path' => $labelPath, 'label_generated_at' => now()]);
            } catch (\Throwable $e) {
                Log::warning('Label download deferred', ['shipment_id' => $shipment->id, 'error' => $e->getMessage()]);
            }
        }

        return $this->summary($shipment->id);
    }

    public function assignProvider(string $shipmentId, string $provider): ShipmentSummaryDto
    {
        /** @var Shipment $shipment */
        $shipment = Shipment::findOrFail($shipmentId);
        $isSellerPackage = $shipment->direction === ShipmentDirection::Forward && $shipment->purpose === ShipmentPurpose::Original;
        if (! $isSellerPackage || $shipment->status === ShipmentStatus::Cancelled
            || ! in_array($shipment->booking_status, [Shipment::BOOKING_PENDING, Shipment::BOOKING_FAILED], true)) {
            throw new DomainException('Only a seller package waiting to be booked can move to another courier account.');
        }
        $this->assertBookableProvider($shipment, $provider);

        $quote = collect($this->quotesForShipment($shipment->id))->firstWhere('provider', $provider);
        $shipment->update([
            'provider' => $provider,
            'estimated_carrier_charges_paise' => $quote ? $quote->forwardPaise + $quote->codPaise : 0,
        ]);

        return $this->summary($shipment->id);
    }

    public function recordManualBooking(string $shipmentId, string $awb, ?string $provider = null): ShipmentSummaryDto
    {
        $awb = strtoupper(trim($awb));
        if (! preg_match('/^[A-Z0-9-]{6,40}$/', $awb)) {
            throw new DomainException('Enter the AWB / tracking ID exactly as the courier shows it (letters and digits).');
        }

        /** @var Shipment $shipment */
        $shipment = Shipment::findOrFail($shipmentId);
        $isSellerPackage = $shipment->direction === ShipmentDirection::Forward && $shipment->purpose === ShipmentPurpose::Original;
        if (! $isSellerPackage) {
            throw new DomainException('Only a seller package can be recorded as booked in the courier panel.');
        }
        if ($provider !== null) {
            $this->assertBookableProvider($shipment, $provider);
        }
        if (Shipment::where('awb', $awb)->where('id', '!=', $shipment->id)->exists()) {
            throw new DomainException("AWB {$awb} is already on another shipment.");
        }

        $details = $this->shippingDetailsLookup->getShippingDetails($shipment->seller_order_id);
        if (! $details) {
            throw new DomainException("Order details not found for seller order {$shipment->seller_order_id}.");
        }

        DB::transaction(function () use ($shipment, $awb, $provider, $details) {
            /** @var Shipment $locked */
            $locked = Shipment::whereKey($shipment->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === ShipmentStatus::Cancelled
                || ! in_array($locked->booking_status, [Shipment::BOOKING_PENDING, Shipment::BOOKING_FAILED], true)) {
                throw new DomainException('This shipment is not waiting for a courier booking.');
            }

            $chosen = $provider ?? $locked->provider;
            $estimate = (int) $locked->estimated_carrier_charges_paise;
            if ($chosen !== $locked->provider) {
                $quote = collect($this->quotesFor($details, (int) $locked->chargeable_weight_grams))->firstWhere('provider', $chosen);
                $estimate = $quote ? $quote->forwardPaise + $quote->codPaise : 0;
            }

            // The GST invoice is numbered when the package is handed to the courier, as for an API booking
            $this->orderFulfillment->getOrCreateInvoiceNumber($locked->seller_order_id);

            $locked->update([
                'provider' => $chosen,
                'awb' => $awb,
                'vendor_wbn' => $awb,
                'creation_step' => 'label_ready',
                'booking_status' => Shipment::BOOKING_BOOKED,
                'booking_error' => null,
                'estimated_carrier_charges_paise' => $estimate,
                'raw_metadata' => ['booked_in' => 'courier_panel'],
            ]);

            ShipmentEvent::firstOrCreate(['event_key' => "{$locked->id}:created"], [
                'shipment_id' => $locked->id,
                'event_type' => ShipmentEventType::ShipmentCreated,
                'provider' => $chosen,
                'status' => ShipmentStatus::Created,
                'provider_status' => 'Created',
                'description' => 'Shipment booked in the courier panel',
                'occurred_at' => now(),
                'received_at' => now(),
            ]);

            $this->orderFulfillment->markShipped(
                sellerOrderId: $locked->seller_order_id,
                courierName: $chosen,
                trackingNumber: $awb,
            );
        });

        return $this->summary($shipment->id);
    }

    protected function bookSellerPackage(Shipment $shipment, ?string $provider): ShipmentSummaryDto
    {
        if ($provider !== null && $provider !== $shipment->provider) {
            $quote = collect($this->quotesForShipment($shipment->id))->firstWhere('provider', $provider);
            $shipment->update([
                'provider' => $provider,
                'estimated_carrier_charges_paise' => $quote ? $quote->forwardPaise + $quote->codPaise : 0,
            ]);
        }

        try {
            $this->createShipmentForSellerOrder(
                sellerOrderId: $shipment->seller_order_id,
                actualWeightGrams: (int) $shipment->actual_weight_grams,
                lengthCm: (int) $shipment->length_cm,
                widthCm: (int) $shipment->width_cm,
                heightCm: (int) $shipment->height_cm,
                pickupDate: $shipment->pickup_date?->toDateString(),
            );
        } catch (\Throwable $e) {
            // Kept for retry: the box and chosen account stay on the shipment
            $shipment->update([
                'booking_status' => Shipment::BOOKING_FAILED,
                'booking_error' => substr($e->getMessage(), 0, 2000),
            ]);
        }

        return $this->summary($shipment->id);
    }

    /**
     * Admin staff can book a seller's package on any courier account new packages can use; other shipments keep
     * the courier of the package they belong to.
     */
    protected function assertBookableProvider(Shipment $shipment, string $provider): void
    {
        $isSellerPackage = $shipment->direction === ShipmentDirection::Forward && $shipment->purpose === ShipmentPurpose::Original;
        if (! $isSellerPackage && $provider !== $shipment->provider) {
            throw new DomainException('Only a seller package can be booked on a different courier account.');
        }

        if ($isSellerPackage && $provider !== $shipment->provider && ! in_array($provider, $this->carrierManager->providersFor(), true)) {
            throw new DomainException("Courier account [{$provider}] is not available for new packages.");
        }
    }

    protected function originalShipmentFor(string $sellerOrderId): Shipment
    {
        /** @var Shipment|null $parent */
        $parent = Shipment::where('seller_order_id', $sellerOrderId)
            ->where('direction', ShipmentDirection::Forward->value)
            ->where('purpose', ShipmentPurpose::Original->value)
            ->where('status', '!=', ShipmentStatus::Cancelled->value)
            ->latest()
            ->first();

        if (! $parent) {
            throw new DomainException("Seller order {$sellerOrderId} has no original shipment.");
        }

        return $parent;
    }

    /**
     * Database only (safe inside a transaction): the shipment row and its items, waiting for bookShipment().
     *
     * @param  array<int, int>  $units
     * @param  array<string, mixed>  $attributes
     */
    protected function createPendingBooking(Shipment $parent, ShipmentPurpose $purpose, array $units, array $attributes): ShipmentSummaryDto
    {
        /** @var Shipment $shipment */
        $shipment = Shipment::create($attributes + [
            'seller_order_id' => $parent->seller_order_id,
            'order_id' => $parent->order_id,
            'seller_profile_id' => $parent->seller_profile_id,
            'direction' => $purpose->direction(),
            'purpose' => $purpose,
            'parent_shipment_id' => $parent->id,
            // Same courier and box as the original package
            'provider' => $parent->provider,
            'fulfillment_attempt' => Shipment::where('seller_order_id', $parent->seller_order_id)->count() + 1,
            'creation_step' => 'pending',
            'booking_status' => Shipment::BOOKING_PENDING,
            'status' => ShipmentStatus::Created,
            'actual_weight_grams' => $parent->actual_weight_grams,
            'volumetric_weight_grams' => $parent->volumetric_weight_grams,
            'chargeable_weight_grams' => $parent->chargeable_weight_grams,
            'length_cm' => $parent->length_cm,
            'width_cm' => $parent->width_cm,
            'height_cm' => $parent->height_cm,
        ]);

        foreach ($units as $orderItemId => $count) {
            ShipmentItem::create(['shipment_id' => $shipment->id, 'order_item_id' => (int) $orderItemId, 'qty' => (int) $count]);
        }

        return $this->summary($shipment->id);
    }

    protected function summary(string $shipmentId): ShipmentSummaryDto
    {
        /** @var ShipmentSummaryDto $summary */
        $summary = app(ShipmentLookupInterface::class)->getShipmentById($shipmentId);

        return $summary;
    }

    public function cancelShipment(
        string $shipmentId,
        string $actorType,
        int $actorId,
        ?string $reason = null,
    ): void {
        /** @var Shipment $shipment */
        $shipment = Shipment::findOrFail($shipmentId);

        if ($shipment->status === ShipmentStatus::Cancelled) {
            return;
        }

        if ($shipment->status === ShipmentStatus::Delivered || $shipment->status === ShipmentStatus::RtoDelivered) {
            throw new DomainException('Cannot cancel a shipment that has already been delivered.');
        }

        // Sellers never reach the courier: once booked, only admin staff can cancel with the courier
        $isCourierApi = ! in_array($shipment->provider, ['manual', 'fake'], true);
        if ($actorType === 'seller' && $isCourierApi && ! config('shipping.seller_direct_booking') && ($shipment->awb || $shipment->booking_status === Shipment::BOOKING_IN_PROGRESS)) {
            throw new DomainException('This package is already booked with the courier. Please contact the Khilauna team to cancel it.');
        }

        // Only mark it cancelled once the courier has cancelled it, or the courier still comes for a parcel we think is off
        if ($shipment->awb) {
            try {
                $cancelled = $this->carrierManager->driver($shipment->provider)->cancelShipment($shipment->awb);
            } catch (\Throwable $e) {
                throw new DomainException("The courier did not cancel AWB {$shipment->awb}. {$e->getMessage()}", 0, $e);
            }
            if (! $cancelled) {
                throw new DomainException("The courier did not cancel AWB {$shipment->awb}. Cancel it in the courier's panel, then try again.");
            }
        }

        DB::transaction(function () use ($shipment, $reason) {
            $shipment->update([
                'status' => ShipmentStatus::Cancelled,
                'cancelled_at' => now(),
            ]);

            ShipmentEvent::create([
                'shipment_id' => $shipment->id,
                'event_key' => "{$shipment->id}:cancelled",
                'event_type' => ShipmentEventType::ShipmentCancelled,
                'provider' => $shipment->provider,
                'status' => ShipmentStatus::Cancelled,
                'provider_status' => 'Cancelled',
                'description' => $reason ?? 'Shipment cancelled',
                'occurred_at' => now(),
                'received_at' => now(),
            ]);

            // A cancelled return pickup closes the return request; the delivered order is untouched
            if ($shipment->isReverse()) {
                DB::afterCommit(fn () => event(new ShipmentReturnPickupCancelled((string) $shipment->id, (string) $shipment->seller_order_id, $reason)));

                return;
            }

            // A cancelled reship leaves the order as it is; Returns puts the items back in the queue
            if ($shipment->purpose === ShipmentPurpose::Reship) {
                DB::afterCommit(fn () => event(new ShipmentReshipCancelled((string) $shipment->id, (string) $shipment->seller_order_id, $reason)));

                return;
            }

            // Any other secondary shipment (e.g. a ship-back) never reverts the delivered order
            if ($shipment->purpose !== ShipmentPurpose::Original) {
                return;
            }

            // Revert seller order to Packed (shipment cancellation only cancels shipment)
            $this->orderFulfillment->revertToPacked(
                sellerOrderId: $shipment->seller_order_id,
                reason: $reason ?? 'Shipment cancelled',
            );
        });
    }

    public function syncTracking(Shipment $shipment): void
    {
        if ($shipment->status->isTerminal() || empty($shipment->awb)) {
            return;
        }

        $driver = $this->carrierManager->driver($shipment->provider);
        $trackingDto = $driver->track($shipment->awb);

        $this->recordShipmentEvent($shipment, $trackingDto);

        $shipment->update(['last_polled_at' => now()]);
    }

    public function recordShipmentEvent(Shipment $shipment, TrackingStatusDto $trackingDto): ?ShipmentEvent
    {
        $eventKey = $this->courierEventKey($shipment, $trackingDto);

        // Idempotency: a courier event already recorded (webhook redelivery, repeated poll) is ignored
        $existing = ShipmentEvent::where('event_key', $eventKey)->first();
        if ($existing) {
            return $existing;
        }

        try {
            return $this->storeCourierEvent($shipment, $trackingDto, $eventKey);
        } catch (UniqueConstraintViolationException) {
            // A concurrent delivery of the same courier event won the insert
            return ShipmentEvent::where('event_key', $eventKey)->first();
        }
    }

    /**
     * Build the dedup key from the courier's own data, never from our clock: the courier's
     * event id when it sends one, otherwise a fingerprint of the scan (status, courier
     * timestamp and scan details).
     */
    protected function courierEventKey(Shipment $shipment, TrackingStatusDto $trackingDto): string
    {
        if ($trackingDto->providerEventId !== null && $trackingDto->providerEventId !== '') {
            $eventId = strlen($trackingDto->providerEventId) > 100
                ? sha1($trackingDto->providerEventId)
                : $trackingDto->providerEventId;

            return "{$shipment->id}:{$shipment->provider}:{$eventId}";
        }

        $fingerprint = sha1((string) json_encode([
            $trackingDto->status->value,
            $trackingDto->providerStatus,
            $trackingDto->providerNdrStatus,
            $trackingDto->occurredAt?->format('Y-m-d\TH:i:s.uP'),
            $trackingDto->location,
            $trackingDto->description,
        ]));

        return "{$shipment->id}:{$trackingDto->status->value}:{$fingerprint}";
    }

    protected function storeCourierEvent(Shipment $shipment, TrackingStatusDto $trackingDto, string $eventKey): ShipmentEvent
    {
        return DB::transaction(function () use ($shipment, $trackingDto, $eventKey) {
            /** @var ShipmentEvent $event */
            $event = ShipmentEvent::create([
                'shipment_id' => $shipment->id,
                'event_key' => $eventKey,
                'event_type' => ShipmentEventType::CourierUpdate,
                'provider' => $shipment->provider,
                'status' => $trackingDto->status,
                'provider_status' => $trackingDto->providerStatus,
                'provider_ndr_status' => $trackingDto->providerNdrStatus,
                'location' => $trackingDto->location,
                'description' => $trackingDto->description,
                'occurred_at' => $trackingDto->occurredAt ?? now(),
                'received_at' => now(),
                'raw_payload' => $trackingDto->rawResponse,
            ]);

            // Update shipment state
            $updates = [
                'status' => $trackingDto->status,
            ];

            if ($trackingDto->pickedUpAt && ! $shipment->picked_up_at) {
                $updates['picked_up_at'] = $trackingDto->pickedUpAt;
            }

            // Return pickups never touch order status; they only report progress of the return
            if ($shipment->isReverse()) {
                $this->applyReverseCourierEvent($shipment, $trackingDto, $updates);

                return $event;
            }

            // Reships and ship-backs carry only some units of an order that already reached the customer;
            // they never change the order status (Returns handles their outcome)
            if ($shipment->purpose !== ShipmentPurpose::Original) {
                $this->applyReshipCourierEvent($shipment, $trackingDto, $updates);

                return $event;
            }

            if ($trackingDto->status === ShipmentStatus::Delivered && ! $shipment->delivered_at) {
                $deliveredAt = $trackingDto->occurredAt ? Carbon::instance($trackingDto->occurredAt) : now();
                $updates['delivered_at'] = $deliveredAt;

                $this->orderFulfillment->markDelivered(
                    sellerOrderId: $shipment->seller_order_id,
                    deliveredAt: $deliveredAt,
                );
            }

            if ($trackingDto->status === ShipmentStatus::DeliveryFailed) {
                $updates['ndr_attempt_count'] = ($shipment->ndr_attempt_count ?? 0) + 1;
                $updates['latest_ndr_reason'] = $trackingDto->description ?? $trackingDto->providerNdrStatus ?? 'Delivery attempt failed';
            }

            if ($trackingDto->status === ShipmentStatus::RtoDelivered) {
                $this->orderFulfillment->markReturnedToOrigin(
                    sellerOrderId: $shipment->seller_order_id,
                    reason: $trackingDto->description ?? 'RTO Delivered to seller',
                );
            }

            if ($trackingDto->status === ShipmentStatus::PartialDelivered) {
                // Keep settlement on hold via Orders contract event
                $this->orderFulfillment->markPartialDelivered($shipment->seller_order_id, $trackingDto->description);
            }

            $shipment->update($updates);

            // Fire domain events after DB transaction commit
            DB::afterCommit(function () use ($shipment, $trackingDto, $updates) {
                match ($trackingDto->status) {
                    ShipmentStatus::DeliveryFailed => event(new ShipmentDeliveryFailed(
                        shipmentId: (string) $shipment->id,
                        sellerOrderId: (string) $shipment->seller_order_id,
                        attemptCount: (int) ($updates['ndr_attempt_count'] ?? 1),
                        reason: $updates['latest_ndr_reason'] ?? null,
                    )),
                    ShipmentStatus::RtoInitiated => event(new ShipmentRtoInitiated(
                        shipmentId: (string) $shipment->id,
                        sellerOrderId: (string) $shipment->seller_order_id,
                        reason: $trackingDto->description,
                    )),
                    ShipmentStatus::RtoDelivered => event(new ShipmentRtoDelivered(
                        shipmentId: (string) $shipment->id,
                        sellerOrderId: (string) $shipment->seller_order_id,
                        reason: $trackingDto->description,
                    )),
                    ShipmentStatus::Lost => event(new ShipmentLost(
                        shipmentId: (string) $shipment->id,
                        sellerOrderId: (string) $shipment->seller_order_id,
                        reason: $trackingDto->description,
                    )),
                    ShipmentStatus::PartialDelivered => event(new ShipmentPartialDelivered(
                        shipmentId: (string) $shipment->id,
                        sellerOrderId: (string) $shipment->seller_order_id,
                        deliveredItemIds: $shipment->partial_delivery_data['delivered_item_ids'] ?? [],
                        undeliveredItemIds: $shipment->partial_delivery_data['undelivered_item_ids'] ?? [],
                    )),
                    default => null,
                };
            });

            return $event;
        });
    }

    /**
     * @param  array<string, mixed>  $updates
     */
    protected function applyReshipCourierEvent(Shipment $shipment, TrackingStatusDto $trackingDto, array $updates): void
    {
        $status = $trackingDto->status;

        if ($status === ShipmentStatus::Delivered && ! $shipment->delivered_at) {
            $updates['delivered_at'] = $trackingDto->occurredAt ? Carbon::instance($trackingDto->occurredAt) : now();
        }

        if ($status === ShipmentStatus::DeliveryFailed) {
            $updates['ndr_attempt_count'] = ($shipment->ndr_attempt_count ?? 0) + 1;
            $updates['latest_ndr_reason'] = $trackingDto->description ?? $trackingDto->providerNdrStatus ?? 'Delivery attempt failed';
        }

        $shipment->update($updates);

        DB::afterCommit(function () use ($shipment, $trackingDto, $updates, $status) {
            $shipmentId = (string) $shipment->id;
            $sellerOrderId = (string) $shipment->seller_order_id;

            $isReship = $shipment->purpose === ShipmentPurpose::Reship;

            match (true) {
                ! $isReship => null,
                $status === ShipmentStatus::Delivered => event(new ShipmentReshipDelivered($shipmentId, $sellerOrderId, Carbon::parse($updates['delivered_at'] ?? $shipment->delivered_at ?? now())->toIso8601String())),
                $status === ShipmentStatus::RtoDelivered => event(new ShipmentReshipReturned($shipmentId, $sellerOrderId, $trackingDto->description)),
                $status === ShipmentStatus::DeliveryFailed => event(new ShipmentDeliveryFailed(
                    shipmentId: $shipmentId,
                    sellerOrderId: $sellerOrderId,
                    attemptCount: (int) $updates['ndr_attempt_count'],
                    reason: $updates['latest_ndr_reason'],
                )),
                // Lost: the admin confirms it through the lost flow, which knows this is a reship
                $status === ShipmentStatus::Lost => event(new ShipmentLost($shipmentId, $sellerOrderId, $trackingDto->description)),
                default => null,
            };
        });
    }

    /**
     * @param  array<string, mixed>  $updates
     */
    protected function applyReverseCourierEvent(Shipment $shipment, TrackingStatusDto $trackingDto, array $updates): void
    {
        $status = $trackingDto->status;

        if ($status === ShipmentStatus::Delivered && ! $shipment->delivered_at) {
            $updates['delivered_at'] = $trackingDto->occurredAt ? Carbon::instance($trackingDto->occurredAt) : now();
        }

        // Pickup attempts reuse the NDR attempt counters (same meaning: a failed courier attempt)
        if ($status === ShipmentStatus::PickupFailed) {
            $updates['ndr_attempt_count'] = ($shipment->ndr_attempt_count ?? 0) + 1;
            $updates['latest_ndr_reason'] = $trackingDto->description ?? $trackingDto->providerNdrStatus ?? 'Pickup attempt failed';
        }

        if ($status === ShipmentStatus::Cancelled && ! $shipment->cancelled_at) {
            $updates['cancelled_at'] = now();
        }

        $shipment->update($updates);

        DB::afterCommit(function () use ($shipment, $trackingDto, $updates, $status) {
            $shipmentId = (string) $shipment->id;
            $sellerOrderId = (string) $shipment->seller_order_id;

            match ($status) {
                ShipmentStatus::Delivered => event(new ShipmentReturnReceived($shipmentId, $sellerOrderId, $trackingDto->description)),
                ShipmentStatus::PickupFailed => event(new ShipmentReturnPickupFailed(
                    shipmentId: $shipmentId,
                    sellerOrderId: $sellerOrderId,
                    attemptCount: (int) $updates['ndr_attempt_count'],
                    reason: $updates['latest_ndr_reason'],
                )),
                ShipmentStatus::Cancelled => event(new ShipmentReturnPickupCancelled($shipmentId, $sellerOrderId, $trackingDto->description)),
                ShipmentStatus::Lost => event(new ShipmentReturnLost($shipmentId, $sellerOrderId, $trackingDto->description)),
                default => null,
            };
        });
    }

    public function actionNdr(string $shipmentId, string $action, array $payload = []): array
    {
        /** @var Shipment $shipment */
        $shipment = Shipment::findOrFail($shipmentId);

        if ($shipment->isReverse() || $shipment->status !== ShipmentStatus::DeliveryFailed) {
            throw new DomainException('NDR actions can only be taken on shipments in Delivery Failed (NDR) status.');
        }

        $normalized = strtolower(trim($action));
        $normalized = match ($normalized) {
            'reattempt', 're-attempt' => 'reattempt',
            'rto', 'return' => 'rto',
            default => throw new DomainException("Unsupported NDR action: {$action}"),
        };

        // Contact/address/date changes only apply to a re-attempt; an RTO carries instructions at most
        $carrierPayload = array_filter([
            'instructions' => trim((string) ($payload['instructions'] ?? '')),
        ]);

        if ($normalized === 'reattempt') {
            $phone = trim((string) ($payload['phone'] ?? ''));
            if ($phone !== '') {
                $phone = $this->normalizeIndianMobile($phone);
            }

            $carrierPayload += array_filter([
                'phone' => $phone,
                'address' => trim((string) ($payload['address'] ?? '')),
                'reattempt_date' => trim((string) ($payload['reattempt_date'] ?? '')),
            ]);
        }

        $driver = $this->carrierManager->driver($shipment->provider);
        $result = $driver->requestNdrAction($shipment->awb ?: $shipment->id, $normalized, $carrierPayload);

        if (! $result['success']) {
            return $result;
        }

        // Updated contact details live on the shipment only; the customer's saved addresses are never touched
        $shipment->update([
            'ndr_action' => $normalized,
            'ndr_actioned_at' => now(),
            'ndr_updated_phone' => $carrierPayload['phone'] ?? $shipment->ndr_updated_phone,
            'ndr_updated_address' => $carrierPayload['address'] ?? $shipment->ndr_updated_address,
        ]);

        // Sync tracking to reflect the updated state immediately
        $this->syncTracking($shipment);

        return $result;
    }

    /**
     * Both carriers accept exactly 10 digits; strip formatting and a +91/0 prefix, reject anything else.
     */
    protected function normalizeIndianMobile(string $phone): string
    {
        $digits = (string) preg_replace('/\D/', '', $phone);

        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            $digits = substr($digits, 2);
        } elseif (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }

        if (strlen($digits) !== 10) {
            throw new DomainException('Updated phone must be a 10-digit mobile number.');
        }

        return $digits;
    }

    public function simulateStatusTransition(
        string $shipmentId,
        ShipmentStatus $status,
        array $extra = []
    ): ShipmentEvent {
        if (! config('shipping.fake_simulation_enabled', false)) {
            throw new DomainException('Fake carrier simulation is disabled.');
        }

        /** @var Shipment $shipment */
        $shipment = Shipment::findOrFail($shipmentId);

        if ($shipment->provider !== 'fake') {
            throw new DomainException('Simulation is only allowed for shipments using the fake carrier.');
        }

        if (! in_array($status, $shipment->nextCourierStatuses(), true)) {
            throw new DomainException("Cannot simulate {$status->labelFor($shipment->direction)} from {$shipment->statusLabel()}.");
        }

        $driver = $this->carrierManager->driver('fake');
        if (! ($driver instanceof FakeCarrierDriver)) {
            throw new DomainException('Fake driver not active.');
        }

        $reason = $extra['reason'] ?? null;
        $location = $extra['location'] ?? null;

        $trackingDto = $driver->simulateStatusChange($shipment->awb ?: $shipment->id, $status, $reason, $location);

        if ($status === ShipmentStatus::PartialDelivered && ! empty($extra['partial_delivery_data'])) {
            $shipment->update(['partial_delivery_data' => $extra['partial_delivery_data']]);
        }

        /** @var ShipmentEvent $event */
        $event = $this->recordShipmentEvent($shipment, $trackingDto);

        return $event;
    }

    public function resolvePartialDelivery(
        string $shipmentId,
        array $deliveredItemIds,
        array $undeliveredItemIds,
        int $adminId,
        ?string $notes = null
    ): ShipmentEvent {
        return DB::transaction(function () use ($shipmentId, $deliveredItemIds, $undeliveredItemIds, $adminId, $notes) {
            /** @var Shipment $shipment */
            $shipment = Shipment::lockForUpdate()->findOrFail($shipmentId);

            if ($shipment->status !== ShipmentStatus::PartialDelivered) {
                throw new DomainException('Delivered items can only be confirmed for a shipment the courier marked as Partially Delivered.');
            }

            if (! empty($shipment->partial_delivery_data['resolved_at'])) {
                throw new DomainException('Delivered items for this shipment have already been confirmed.');
            }

            $resolution = [
                'delivered_item_ids' => array_values($deliveredItemIds),
                'undelivered_item_ids' => array_values($undeliveredItemIds),
                'resolved_by_admin_id' => $adminId,
                'resolved_at' => now()->toIso8601String(),
                'notes' => $notes,
            ];

            // Shipment status stays PartialDelivered (the courier's verdict); only the admin's resolution is added
            $shipment->update([
                'partial_delivery_data' => array_merge($shipment->partial_delivery_data ?? [], $resolution),
            ]);

            /** @var ShipmentEvent $event */
            $event = ShipmentEvent::create([
                'shipment_id' => $shipment->id,
                'event_key' => "{$shipment->id}:partial_delivery_resolved:".Str::ulid(),
                'event_type' => ShipmentEventType::PartialDeliveryResolved,
                'provider' => $shipment->provider,
                'status' => ShipmentStatus::PartialDelivered,
                'provider_status' => 'Partial Delivery Confirmed',
                'description' => 'Delivered items confirmed: '.count($deliveredItemIds).' delivered, '.count($undeliveredItemIds).' not delivered',
                'occurred_at' => now(),
                'received_at' => now(),
                'raw_payload' => $resolution,
            ]);

            return $event;
        });
    }

    public function getLabelPdf(Shipment $shipment, bool $fetchFromCourier = true): string
    {
        // A cancelled shipment's label must never go on a parcel
        if ($shipment->status === ShipmentStatus::Cancelled) {
            throw new DomainException('This shipment was cancelled, so its label can no longer be used.');
        }
        if ($shipment->label_path && Storage::disk('local')->exists($shipment->label_path)) {
            return (string) Storage::disk('local')->get($shipment->label_path);
        }

        // Sellers only get a label already saved at booking; fetching one from the courier is for admin staff
        if (! $fetchFromCourier) {
            throw new DomainException('The packing label is not ready yet. The Khilauna team will share it once the courier is booked.');
        }

        $driver = $this->carrierManager->driver($shipment->provider);
        $binary = $driver->downloadLabel($shipment->awb);

        $path = "shipping_labels/{$shipment->id}.pdf";
        Storage::disk('local')->put($path, $binary);

        $shipment->update([
            'label_path' => $path,
            'label_generated_at' => now(),
        ]);

        return $binary;
    }

    /**
     * The courier account to book a new package on: the cheapest one for its chargeable weight, zone and payment
     * mode (several Ekart accounts), otherwise the active carrier. An account whose warehouse for this pickup
     * address is not registered (or waits for OTP) is skipped for the next cheapest.
     *
     * @return array{0: string, 1: string, 2: int} provider, pickup warehouse alias, estimated charges in paise
     */
    protected function chooseProvider(SellerOrderShippingDetailsDto $details, int $chargeableWeightGrams): array
    {
        $quotes = $this->quotesFor($details, $chargeableWeightGrams);

        $firstError = null;
        foreach ($quotes as $quote) {
            try {
                $alias = $this->pickupWarehouseAlias($details, $quote->provider);
            } catch (DomainException $e) {
                $firstError ??= $e;
                Log::warning('Courier account skipped: pickup warehouse not ready', [
                    'seller_order_id' => $details->sellerOrderId,
                    'provider' => $quote->provider,
                    'error' => $e->getMessage(),
                ]);

                continue;
            }

            if (count($quotes) > 1) {
                Log::info('Courier account chosen by price', [
                    'seller_order_id' => $details->sellerOrderId,
                    'provider' => $quote->provider,
                    'zone' => $quote->zone,
                    'chargeable_weight_grams' => $chargeableWeightGrams,
                    'quotes_paise' => collect($quotes)->mapWithKeys(fn ($q) => [$q->provider => $q->totalPaise()])->all(),
                ]);
            }

            return [$quote->provider, $alias, $quote->forwardPaise + $quote->codPaise];
        }

        throw $firstError ?? new DomainException('No courier account is set up to book this package.');
    }

    /**
     * The courier warehouse to book this package with: the one registered for the pickup address saved on the order
     * (registered the first time it is needed). Manual and test couriers need no registration.
     */
    protected function pickupWarehouseAlias(SellerOrderShippingDetailsDto $details, string $provider): string
    {
        if ($provider === 'manual' || $provider === 'fake') {
            return 'WH-'.$details->sellerProfileId;
        }

        $address = $details->sellerPickup ?? $this->pickupAddressLookup->getSellerPickupAddress($details->sellerProfileId);
        if (! $address) {
            throw new DomainException("Pickup address not found for seller profile ID {$details->sellerProfileId}.");
        }

        return $this->warehouses->ensureRegistered($address, $provider);
    }
}
