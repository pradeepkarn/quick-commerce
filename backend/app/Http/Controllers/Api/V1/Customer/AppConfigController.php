<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Branding\Contracts\BrandingLookupInterface;
use App\Branding\Services\AppThemeService;
use App\Http\Controllers\Controller;
use App\PhoneAuth\Services\PhoneOtpService;
use Illuminate\Http\JsonResponse;

class AppConfigController extends Controller
{
    public function __invoke(BrandingLookupInterface $branding, AppThemeService $themes, PhoneOtpService $phoneOtp): JsonResponse
    {
        $brandName = config('sprynt_api.brand.name') ?: $branding->marketplaceName();
        $termsUrl = config('sprynt_api.legal.terms_url') ?: route('content.page', ['slug' => 'terms-and-conditions']);
        $privacyUrl = config('sprynt_api.legal.privacy_url') ?: route('content.page', ['slug' => 'privacy-policy']);

        return response()->json([
            'data' => [
                'brand' => [
                    'name' => $brandName,
                    'tagline' => config('sprynt_api.brand.tagline'),
                    'supportPhone' => config('sprynt_api.brand.support_phone'),
                    'supportEmail' => $branding->getSettings()->supportEmail ?: config('sprynt_api.brand.support_email'),
                ],
                'minVersion' => config('sprynt_api.versions.minimum'),
                'latestVersion' => config('sprynt_api.versions.latest'),
                'features' => [
                    'cod' => config('sprynt_api.features.cod'),
                    'tipping' => config('sprynt_api.features.tipping'),
                    'coupons' => config('sprynt_api.features.coupons'),
                    'guestBrowsing' => config('sprynt_api.features.guest_browsing'),
                    // Mobile-number sign-in: only with an SMS provider (SMS_LOGIN_ENABLED and a real driver on production)
                    'phoneLogin' => $phoneOtp->enabled(),
                ],
                'legal' => [
                    'terms' => config('sprynt_api.legal.terms_url') ?: $termsUrl,
                    'privacy' => config('sprynt_api.legal.privacy_url') ?: $privacyUrl,
                    'refunds' => config('sprynt_api.legal.refunds_url') ?: $termsUrl,
                ],
                'theme' => $themes->forAppConfig($branding->getSettings()),
            ],
        ]);
    }
}
