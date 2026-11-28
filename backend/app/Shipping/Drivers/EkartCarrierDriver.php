<?php

namespace App\Shipping\Drivers;

use App\Orders\DTOs\SellerOrderInvoiceDto;
use App\Orders\DTOs\SellerOrderShippingDetailsDto;
use App\Sellers\DTOs\SellerPickupAddressDto;
use App\Shipping\Contracts\ShippingCarrierInterface;
use App\Shipping\DTOs\CreateShipmentRequestDto;
use App\Shipping\DTOs\CreateShipmentResponseDto;
use App\Shipping\DTOs\SellerWarehouseRegistrationDto;
use App\Shipping\DTOs\ServiceabilityResultDto;
use App\Shipping\DTOs\TrackingStatusDto;
use App\Shipping\Enums\ShipmentStatus;
use App\Shipping\Models\Shipment;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use DomainException;
use Exception;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class EkartCarrierDriver implements ShippingCarrierInterface
{
    /**
     * How long a rejected login (wrong client ID, username or password) stops further login attempts.
     */
    public const LOGIN_FAILURE_COOLDOWN_MINUTES = 30;

    /** Ekart account key from config('shipping.ekart_accounts'), or null for the single EKART_* login */
    protected ?string $account;

    protected string $webhookSecret;

    protected string $baseUrl;

    protected string $clientId;

    protected string $username;

    protected string $password;

    protected string $service;

    protected int $timeoutSeconds;

    protected int $retryAttempts;

    protected bool $safeMode;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config = [])
    {
        $this->baseUrl = rtrim((string) ($config['base_url'] ?? config('shipping.ekart.base_url', 'https://app.elite.ekartlogistics.in')), '/');
        $this->clientId = (string) ($config['client_id'] ?? config('shipping.ekart.client_id', ''));
        $this->username = (string) ($config['username'] ?? config('shipping.ekart.username', ''));
        $this->password = (string) ($config['password'] ?? config('shipping.ekart.password', ''));
        $this->service = (string) ($config['service'] ?? config('shipping.ekart.service', 'SURFACE'));
        $this->timeoutSeconds = (int) ($config['timeout_seconds'] ?? config('shipping.ekart.timeout_seconds', 15));
        $this->retryAttempts = (int) ($config['retry_attempts'] ?? config('shipping.ekart.retry_attempts', 3));
        $this->safeMode = (bool) (array_key_exists('safe_mode', $config) ? $config['safe_mode'] : config('shipping.safe_mode', true));
        $this->account = isset($config['account']) && $config['account'] !== '' ? (string) $config['account'] : null;
        $this->webhookSecret = (string) ($config['webhook_secret'] ?? config('shipping.ekart.webhook_secret', ''));
    }

    /**
     * 'ekart', or 'ekart:{account}' for one of several Ekart accounts: stored on each shipment and warehouse,
     * so later calls for them go to the account that booked them.
     */
    public function name(): string
    {
        return $this->account !== null ? 'ekart:'.$this->account : 'ekart';
    }

    public function account(): ?string
    {
        return $this->account;
    }

    /**
     * Get or fetch cached OAuth Bearer token.
     *
     * A login Ekart rejects is remembered for LOGIN_FAILURE_COOLDOWN_MINUTES, so pincode checks and tracking polls
     * don't send the same wrong password again on every request. Changing the credentials lifts the pause.
     */
    public function getAccessToken(): string
    {
        if (empty($this->clientId)) {
            return 'fake-ekart-token';
        }

        $cacheKey = "ekart_auth_token_{$this->clientId}";

        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $failure = Cache::get($this->loginFailureCacheKey());
        if (is_string($failure)) {
            throw new DomainException('Ekart login is paused after a rejected login ('.$failure.'). Fix the credentials or use Test Connection to try again.');
        }

        $url = "{$this->baseUrl}/integrations/v2/auth/token/{$this->clientId}";

        // Only retry network errors and Ekart server errors; a rejected password is not sent again
        $response = $this->baseRequest()
            ->retry(
                $this->retryAttempts,
                200,
                fn (Throwable $e) => $e instanceof ConnectionException
                    || ($e instanceof RequestException && $e->response->serverError()),
                throw: false,
            )
            ->post($url, [
                'username' => $this->username,
                'password' => $this->password,
            ]);

        if (! $response->successful()) {
            if ($response->clientError()) {
                Cache::put($this->loginFailureCacheKey(), 'HTTP '.$response->status(), now()->addMinutes(self::LOGIN_FAILURE_COOLDOWN_MINUTES));
            }

            Log::error('Ekart authentication failed', [
                'account' => $this->name(),
                'status' => $response->status(),
                'body' => $response->body(),
            ]);
            throw new DomainException('Ekart carrier authentication failed: '.$response->body());
        }

        $data = $response->json();
        $token = $data['access_token'] ?? null;
        if (! $token) {
            throw new DomainException('Ekart authentication returned empty access_token.');
        }

        Cache::put($cacheKey, (string) $token, now()->addHours(20));

        return (string) $token;
    }

    /**
     * Lets the next getAccessToken() call try logging in again (Test Connection button).
     */
    public function forgetLoginFailure(): void
    {
        Cache::forget($this->loginFailureCacheKey());
    }

    protected function loginFailureCacheKey(): string
    {
        return 'ekart_login_failed_'.md5($this->clientId.'|'.$this->username.'|'.$this->password);
    }

    /**
     * Build base pending request with timeout, JSON headers, and SSL options.
     */
    protected function baseRequest(): PendingRequest
    {
        $request = Http::timeout($this->timeoutSeconds)->acceptJson();

        $verify = config('shipping.ssl_verify', true);
        $caPath = config('shipping.ca_bundle_path');

        if (! empty($caPath) && file_exists($caPath)) {
            $request = $request->withOptions(['verify' => $caPath]);
        } elseif ($verify === false || $verify === 'false' || $verify === 0 || $verify === '0') {
            $request = $request->withOptions(['verify' => false]);
        } elseif (PHP_OS_FAMILY === 'Windows') {
            $curlCa = (string) ini_get('curl.cainfo');
            $sslCa = (string) ini_get('openssl.cafile');

            if ((empty($curlCa) || ! file_exists($curlCa)) && (empty($sslCa) || ! file_exists($sslCa))) {
                $candidates = [
                    'D:/xampp/php/extras/ssl/cacert.pem',
                    'D:/xampp/apache/bin/curl-ca-bundle.crt',
                    'C:/xampp/php/extras/ssl/cacert.pem',
                    'C:/xampp/apache/bin/curl-ca-bundle.crt',
                ];
                foreach ($candidates as $candidate) {
                    if (file_exists($candidate)) {
                        $request = $request->withOptions(['verify' => $candidate]);
                        break;
                    }
                }
            }
        }

        return $request;
    }

    /**
     * Authenticated HTTP client with bearer token and base URL.
     */
    protected function client(): PendingRequest
    {
        return $this->baseRequest()
            ->baseUrl($this->baseUrl)
            ->withToken($this->getAccessToken());
    }

    public function checkServiceability(string $pincode, ?string $pickupPincode = null): ServiceabilityResultDto
    {
        $cleanPincode = (int) preg_replace('/\D/', '', $pincode);

        try {
            $response = $this->client()->get("/api/v2/serviceability/{$cleanPincode}");

            if (in_array($response->status(), [401, 403, 408, 429], true) || $response->serverError()) {
                throw new \RuntimeException('Ekart serviceability check failed (HTTP '.$response->status().'): '.mb_substr($response->body(), 0, 300));
            }

            if (! $response->successful()) {
                return new ServiceabilityResultDto(
                    serviceable: false,
                    codAvailable: false,
                    maxCodAmountPaise: 0,
                    errorMessage: 'Carrier serviceability check failed: '.$response->body(),
                );
            }

            $data = $response->json();
            $status = (bool) ($data['status'] ?? false);
            $details = $data['details'] ?? [];

            $cod = (bool) ($details['cod'] ?? false);
            $maxCodInr = (int) ($details['max_cod_amount'] ?? 0);
            $maxCodPaise = $maxCodInr * 100;
            $city = $details['city'] ?? null;
            $state = $details['state'] ?? null;

            return new ServiceabilityResultDto(
                serviceable: $status,
                codAvailable: $status && $cod,
                maxCodAmountPaise: $maxCodPaise,
                city: $city,
                state: $state,
                tatMinDays: 2,
                tatMaxDays: 5,
                rawResponse: $data,
            );
        } catch (Exception $e) {
            Log::warning('Ekart serviceability exception', ['error' => $e->getMessage()]);

            return new ServiceabilityResultDto(
                serviceable: true,
                codAvailable: true,
                maxCodAmountPaise: 4999900,
                errorMessage: $e->getMessage(),
            );
        }
    }

    public function registerPickupAddress(SellerPickupAddressDto $address): SellerWarehouseRegistrationDto
    {
        $alias = $address->alias ?: 'WH-'.$address->sellerProfileId;
        $cleanPhone = (int) preg_replace('/\D/', '', $address->phone);
        $cleanPincode = (int) preg_replace('/\D/', '', $address->postalCode);

        $payload = [
            'alias' => $alias,
            'phone' => $cleanPhone ?: 9876543210,
            'address_line1' => substr($address->addressLine1, 0, 100),
            'address_line2' => $address->addressLine2 ? substr($address->addressLine2, 0, 100) : null,
            'pincode' => $cleanPincode,
            'city' => $address->city,
            'state' => $address->state,
            'country' => 'India',
        ];

        try {
            $response = $this->client()->post('/api/v2/address', $payload);

            if (! $response->successful()) {
                return new SellerWarehouseRegistrationDto(
                    success: false,
                    alias: $alias,
                    message: $response->body(),
                    rawResponse: $response->json(),
                );
            }

            $data = $response->json();
            $success = (bool) ($data['status'] ?? false);

            return new SellerWarehouseRegistrationDto(
                success: $success,
                alias: $alias,
                message: $data['remark'] ?? ($success ? 'Warehouse registered successfully' : 'Failed'),
                rawResponse: $data,
            );
        } catch (Exception $e) {
            return new SellerWarehouseRegistrationDto(
                success: false,
                alias: $alias,
                message: $e->getMessage(),
            );
        }
    }

    public function getRegisteredAddresses(): array
    {
        try {
            $response = $this->client()->get('/api/v2/addresses');

            if (! $response->successful()) {
                return [];
            }

            $data = $response->json();

            return is_array($data) ? $data : [];
        } catch (Exception $e) {
            Log::warning('Ekart getRegisteredAddresses error', ['error' => $e->getMessage()]);

            return [];
        }
    }

    public function createShipment(
        CreateShipmentRequestDto $request,
        SellerOrderShippingDetailsDto $details,
        SellerOrderInvoiceDto $invoice,
    ): CreateShipmentResponseDto {
        return $this->createPackage($request, $details, $invoice, null);
    }

    /**
     * Reverse shipment per docs/carriers/ekart/spec.yaml "Reverse Shipments": same package create call with
     * payment_mode Pickup and a return_reason. drop_location stays the customer and pickup_location the seller
     * (semantically opposite on the ground). QC (qc_shipment) only when shipping.ekart.reverse_qc is enabled.
     */
    public function createReverseShipment(
        CreateShipmentRequestDto $request,
        SellerOrderShippingDetailsDto $details,
        SellerOrderInvoiceDto $invoice,
        string $returnReason,
        ?Shipment $shipment = null,
    ): CreateShipmentResponseDto {
        return $this->createPackage($request, $details, $invoice, $returnReason !== '' ? $returnReason : 'Customer return');
    }

    protected function createPackage(
        CreateShipmentRequestDto $request,
        SellerOrderShippingDetailsDto $details,
        SellerOrderInvoiceDto $invoice,
        ?string $returnReason,
    ): CreateShipmentResponseDto {
        $isReverse = $returnReason !== null;

        if ($this->safeMode) {
            throw new DomainException('Shipping safe mode is active. Live shipment creation is blocked.');
        }

        $totalAmountInr = round($details->grandTotalPaise / 100, 2);
        $taxableAmountInr = $totalAmountInr;
        $taxValueInr = 0.0;

        $itemsSummary = [];
        $totalQty = 0;
        foreach ($details->items as $item) {
            $itemsSummary[] = "{$item->title} (x{$item->quantity})";
            $totalQty += $item->quantity;
            $taxValueInr += round($item->taxAmountPaise / 100, 2);
        }
        $taxableAmountInr = max(1, round($totalAmountInr - $taxValueInr, 2));

        $codAmountInr = ! $isReverse && $details->isCod ? min(49999, round($details->codAmountPaise / 100, 2)) : 0;
        $alias = $request->pickupLocationAlias ?: ('WH-'.$details->sellerProfileId);

        $customerPhone = preg_replace('/\D/', '', $details->customerPhone);
        $altPhone = self::alternatePhone($customerPhone, [
            (string) $details->customerAlternatePhone,
            (string) config('shipping.ekart.alternate_phone', ''),
            (string) $details->sellerPhone,
        ]);

        $payload = [
            'seller_name' => substr($details->sellerStoreName, 0, 100),
            'seller_address' => substr((string) ($details->sellerPickupAddress1 ?: 'Registered Warehouse'), 0, 100),
            'seller_gst_tin' => $details->sellerGstin ?: 'URP',
            'seller_gst_amount' => $taxValueInr,
            'consignee_gst_amount' => 0,
            'order_number' => $details->orderNumber,
            'invoice_number' => $invoice->invoiceNumber,
            'invoice_date' => $invoice->invoiceDate->format('Y-m-d'),
            'consignee_name' => substr($details->customerName, 0, 100),
            'consignee_alternate_phone' => substr($altPhone, -10),
            'payment_mode' => $isReverse ? 'Pickup' : ($details->isCod ? 'COD' : 'Prepaid'),
            'category_of_goods' => 'Toys & Games',
            'products_desc' => substr(implode(', ', $itemsSummary), 0, 150),
            'total_amount' => max(1, $totalAmountInr),
            'cod_amount' => $codAmountInr,
            'taxable_amount' => max(1, $taxableAmountInr),
            'commodity_value' => (string) max(1, $taxableAmountInr),
            'tax_value' => $taxValueInr,
            'return_reason' => $returnReason ?? '',
            'quantity' => max(1, $totalQty),
            'weight' => max(50, $request->actualWeightGrams),
            'length' => max(1, $request->lengthCm),
            'width' => max(1, $request->widthCm),
            'height' => max(1, $request->heightCm),
            'service' => $this->service,
            'delayed_dispatch' => $request->delayedDispatch,
            // Ekart's locationV1 (spec.yaml): one full address line and 'pin' (not the Address API's
            // address_line1/address_line2/pincode, which Ekart rejects here)
            'drop_location' => [
                'name' => substr($details->customerName, 0, 100),
                'phone' => (int) substr($customerPhone, -10) ?: 9876543210,
                'address' => substr(implode(', ', array_filter([
                    trim($details->customerAddress1),
                    trim((string) $details->customerAddress2),
                ], fn (string $part) => $part !== '')), 0, 250),
                'pin' => (int) preg_replace('/\D/', '', $details->customerPostalCode),
                'city' => $details->customerCity,
                'state' => $details->customerState,
                'country' => 'India',
            ],
            'pickup_location' => [
                'name' => $alias,
            ],
            'return_location' => [
                'name' => $alias,
            ],
        ];

        if ($isReverse && config('shipping.ekart.reverse_qc', false)) {
            $payload['qc_shipment'] = true;
            $payload['product_name'] = substr($details->items[0]->title ?? 'Returned item', 0, 100);
        }

        if (! $request->delayedDispatch && ! empty($request->preferredDispatchDate)) {
            $payload['preferred_dispatch_date'] = $request->preferredDispatchDate;
        }

        $response = $this->client()->put('/api/v1/package/create', $payload);

        if (! $response->successful()) {
            return new CreateShipmentResponseDto(
                success: false,
                awb: null,
                vendorWbn: null,
                publicTrackingUrl: null,
                errorMessage: 'Ekart package creation failed: '.$response->body(),
                rawResponse: $response->json(),
            );
        }

        $data = $response->json();
        $trackingId = $data['tracking_id'] ?? null;
        $vendorWbn = $data['barcodes']['wbn'] ?? null;
        $publicUrl = $trackingId ? "{$this->baseUrl}/track/{$trackingId}" : null;

        return new CreateShipmentResponseDto(
            success: true,
            awb: $trackingId,
            vendorWbn: $vendorWbn,
            publicTrackingUrl: $publicUrl,
            estimatedChargesPaise: 0,
            rawResponse: $data,
        );
    }

    /**
     * Ekart requires a consignee alternate phone that is NOT the same as the main phone ("Phone and Alternate Phone
     * cannot be same"). The first candidate with 10 digits that differs from the main phone wins: the customer's own
     * alternate, Khilauna's business number (shipping.ekart.alternate_phone), then the seller's phone.
     *
     * @param  list<string>  $candidates
     */
    public static function alternatePhone(string $mainPhone, array $candidates): string
    {
        $main = substr((string) preg_replace('/\D/', '', $mainPhone), -10);
        foreach ($candidates as $candidate) {
            $digits = substr((string) preg_replace('/\D/', '', $candidate), -10);
            if (strlen($digits) === 10 && $digits !== $main) {
                return $digits;
            }
        }

        // Nothing different to give: a number that differs from the main one, so the package is not refused
        return $main === '9876543210' ? '9876543211' : '9876543210';
    }

    public function downloadLabel(string $awb): string
    {
        $response = $this->client()->post('/api/v1/package/label?json_only=false', [
            'ids' => [$awb],
        ]);

        if (! $response->successful()) {
            throw new DomainException('Ekart label download failed: '.$response->body());
        }

        return $response->body();
    }

    public function setDispatchDate(array $awbs, string $date): bool
    {
        $response = $this->client()->post('/data/shipment/dispatch-date', [
            'ids' => $awbs,
            'dispatchDate' => $date,
        ]);

        return $response->successful();
    }

    public function cancelShipment(string $awb): bool
    {
        // Ekart reads tracking_id from the query string (docs/carriers/ekart/spec.yaml); in the body it is ignored and
        // nothing is cancelled
        $response = $this->client()->delete('/api/v1/package/cancel?'.http_build_query(['tracking_id' => $awb]));

        if (! $response->successful()) {
            Log::warning('Ekart cancel failed', ['awb' => $awb, 'status' => $response->status(), 'body' => mb_substr((string) $response->body(), 0, 500)]);
            // Ekart's own words, so admin sees why (e.g. "already picked up")
            $json = (array) $response->json();
            $said = trim((string) ($json['description'] ?? $json['message'] ?? $json['error'] ?? ''));
            throw new DomainException('Ekart said: '.($said !== '' ? $said : 'HTTP '.$response->status()));
        }

        return true;
    }

    /**
     * Register a webhook endpoint with Ekart (POST /api/v2/webhook).
     *
     * @param  array<int, string>  $topics
     */
    public function registerWebhook(string $url, array $topics = ['track_updated']): bool
    {
        $header = config('shipping.ekart.webhook_header');
        $algo = config('shipping.ekart.webhook_algorithm');
        $secret = $this->webhookSecret;

        if (empty($header) || empty($algo) || empty($secret)) {
            throw new DomainException('Cannot register Ekart webhook: Webhook header, algorithm, and secret are not configured. Relying on polling.');
        }

        $response = $this->client()->post('/api/v2/webhook', [
            'url' => $url,
            'secret' => $secret,
            'topics' => $topics,
        ]);

        return $response->successful();
    }

    /**
     * Take NDR actions for a particular shipment.
     * Cites spec.yaml: POST /api/v2/package/ndr (actions Re-Attempt / RTO)
     */
    public function requestNdrAction(string $awb, string $action, array $payload = []): array
    {
        $normalized = strtolower(trim($action));
        $ekartAction = match ($normalized) {
            'reattempt', 're-attempt' => 'Re-Attempt',
            'rto', 'return' => 'RTO',
            default => null,
        };

        if ($ekartAction === null) {
            return ['success' => false, 'message' => "Unsupported NDR action for Ekart: {$action}"];
        }

        // Body per docs/carriers/ekart/spec.yaml, POST /api/v2/package/ndr, schema ndr_data_v2
        $body = [
            'action' => $ekartAction,
            'wbn' => $awb,
        ];

        if ($ekartAction === 'Re-Attempt') {
            try {
                $body['date'] = $this->reattemptDateMs((string) ($payload['reattempt_date'] ?? ''));
            } catch (DomainException $e) {
                return ['success' => false, 'message' => $e->getMessage()];
            }

            if (! empty($payload['phone'])) {
                $phone = (string) $payload['phone'];
                if (! preg_match('/^\d{10}$/', $phone)) {
                    return ['success' => false, 'message' => 'Ekart requires the updated phone to be exactly 10 digits.'];
                }
                $body['phone'] = $phone;
            }

            if (! empty($payload['address'])) {
                $body['address'] = (string) $payload['address'];
            }
        }

        if (! empty($payload['instructions'])) {
            $body['instructions'] = (string) $payload['instructions'];
        }

        if ($this->safeMode) {
            Log::info("Safe Mode: Ekart NDR action [{$ekartAction}] simulated for AWB {$awb}.", $body);

            return [
                'success' => true,
                'message' => "Safe Mode: NDR action [{$ekartAction}] simulated for AWB {$awb}.",
            ];
        }

        try {
            $response = $this->client()->post('/api/v2/package/ndr', $body);
            if ($response->successful()) {
                return [
                    'success' => true,
                    'message' => "NDR action [{$ekartAction}] processed successfully by Ekart.",
                ];
            }

            Log::error("Ekart NDR action failed for AWB {$awb}: ".$response->body(), $body);

            return [
                'success' => false,
                'message' => 'Ekart NDR error: '.$response->body(),
            ];
        } catch (Throwable $e) {
            Log::error("Ekart NDR request exception for AWB {$awb}: ".$e->getMessage());

            return [
                'success' => false,
                'message' => 'Ekart NDR exception: '.$e->getMessage(),
            ];
        }
    }

    /**
     * Ekart ndr_data_v2.date: re-attempt date in ms since epoch, within seven days of the
     * current day, excluding today. Days are counted in the business timezone (IST).
     */
    protected function reattemptDateMs(string $date): int
    {
        $timezone = (string) config('app.display_timezone', 'Asia/Kolkata');

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new DomainException('Ekart re-attempt needs a date (YYYY-MM-DD) between tomorrow and 7 days from today.');
        }

        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date, $timezone);
        $today = CarbonImmutable::now($timezone)->startOfDay();

        if (! $day || $day->format('Y-m-d') !== $date || $day->lte($today) || $day->gt($today->addDays(7))) {
            throw new DomainException("Ekart re-attempt date must be between {$today->addDay()->format('d M Y')} and {$today->addDays(7)->format('d M Y')} (today is not allowed).");
        }

        return $day->getTimestamp() * 1000;
    }

    public function track(string $awb): TrackingStatusDto
    {
        $response = $this->client()->get("/api/v1/track/{$awb}");

        if (! $response->successful()) {
            throw new DomainException("Ekart tracking query failed for {$awb}: ".$response->body());
        }

        $data = $response->json();
        $track = $data['track'] ?? [];
        $providerStatus = (string) ($track['status'] ?? 'Created');
        $providerNdrStatus = $track['ndrStatus'] ?? null;
        $location = $track['location'] ?? null;
        $description = $track['desc'] ?? null;

        $occurredAt = ! empty($track['ctime']) ? Carbon::createFromTimestampMs($track['ctime']) : null;
        $edd = ! empty($data['edd']) ? Carbon::createFromTimestampMs($data['edd']) : null;
        $pickedUpAt = ! empty($track['pickupTime']) ? Carbon::createFromTimestampMs($track['pickupTime']) : null;

        $status = $this->mapSwiftStatus($providerStatus);

        return new TrackingStatusDto(
            awb: $awb,
            status: $status,
            providerStatus: $providerStatus,
            providerNdrStatus: $providerNdrStatus,
            location: $location,
            description: $description,
            occurredAt: $occurredAt,
            estimatedDeliveryAt: $edd,
            pickedUpAt: $pickedUpAt,
            rawResponse: $data,
        );
    }

    /**
     * Map Ekart swift_status to domain ShipmentStatus enum.
     */
    public function mapSwiftStatus(string $swiftStatus): ShipmentStatus
    {
        return match ($swiftStatus) {
            'Delivered' => ShipmentStatus::Delivered,
            'Out for Delivery' => ShipmentStatus::OutForDelivery,
            'In Transit', 'Shipment Delayed', 'Out for Pickup' => ShipmentStatus::InTransit,
            'Picked Up' => ShipmentStatus::PickedUp,
            'Pickup Scheduled', 'Pickup Pending' => ShipmentStatus::PickupScheduled,
            'Undelivered' => ShipmentStatus::DeliveryFailed,
            'RTO Requested', 'Seller RTO Requested', 'RTO In Transit', 'RTO Out for Delivery', 'RTO Shipment Delayed' => ShipmentStatus::RtoInitiated,
            'RTO Delivered' => ShipmentStatus::RtoDelivered,
            'Cancelled', 'Seller Cancelled', 'Pickup Cancelled' => ShipmentStatus::Cancelled,
            'Lost' => ShipmentStatus::Lost,
            'Not Picked', 'Not Serviceable', 'Damaged' => ShipmentStatus::Exception,
            'Order Placed' => ShipmentStatus::Created,
            default => ShipmentStatus::InTransit,
        };
    }
}
