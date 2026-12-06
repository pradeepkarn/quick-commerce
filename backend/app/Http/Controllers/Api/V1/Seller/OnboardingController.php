<?php

namespace App\Http\Controllers\Api\V1\Seller;

use App\Enums\SellerStatus;
use App\Models\User;
use App\Stores\Access\SellerAccessResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Where the account stands in the seller app: an applicant sees their review status and the web KYC link, an approved
 * owner without a store is sent to set one up, and staff simply work.
 */
class OnboardingController
{
    public function __invoke(Request $request, SellerAccessResolver $resolver): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $profile = $user->sellerProfile;
        $storeCount = $resolver->stores($user)->count();
        $status = $profile === null ? null : $profile->status;
        $businessName = $profile === null ? null : ($profile->store_name ?: null);
        $rejectionReason = $profile !== null && $status === SellerStatus::Rejected ? ($profile->rejection_reason ?: null) : null;

        return response()->json(['data' => [
            'status' => $status === null ? 'staff' : $status->value,
            'businessName' => $businessName,
            'rejectionReason' => $rejectionReason,
            'storeCount' => $storeCount,
            'canWork' => $resolver->admissible($user) && $storeCount > 0,
            // Applications, KYC and store setup stay on the web panel
            'webUrl' => match (true) {
                $status === null => route('home'),
                in_array($status, [SellerStatus::Approved, SellerStatus::Suspended], true) => route('seller.dashboard'),
                default => route('seller.apply'),
            },
        ]]);
    }
}
