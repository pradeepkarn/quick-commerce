<?php

namespace App\Sellers\Services;

use App\Mail\SellerBusinessDetailsChangedMail;
use App\Models\Admin;
use App\Models\SellerProfile;
use App\Models\User;
use App\Orders\Enums\SellerOrderStatus;
use App\Sellers\Data\SellerBusinessDetails;
use App\Sellers\Models\SellerProfileChange;
use App\Sellers\Support\SellerBusinessRules;
use App\Services\AdminActivityLogger;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * Changing a seller's business details (docs/prompts/seller-snapshot.md, Part 2). An admin unlocks them for one
 * change; the seller saves once and they lock again. Orders already placed keep their own copy of the seller, so
 * nothing here touches orders, invoices or payouts already made.
 */
class SellerBusinessDetailsService
{
    public const DEFAULT_DAYS = 7;

    public function allowEditing(SellerProfile $seller, Admin $admin, int $days = self::DEFAULT_DAYS): void
    {
        $seller->update(['details_edit_until' => now()->addDays(max(1, $days)), 'details_edit_allowed_by' => $admin->id]);

        AdminActivityLogger::log('seller.details_edit_allowed', $seller, ['until' => $seller->details_edit_until?->toIso8601String()], $admin);
    }

    public function lockEditing(SellerProfile $seller, ?Admin $admin = null): void
    {
        $seller->update(['details_edit_until' => null, 'details_edit_allowed_by' => null]);

        if ($admin) {
            AdminActivityLogger::log('seller.details_edit_locked', $seller, [], $admin);
        }
    }

    /**
     * Admin has checked the new bank account, so payouts can go to it.
     */
    public function markBankVerified(SellerProfile $seller, Admin $admin): void
    {
        $seller->update(['bank_verified_at' => now()]);

        AdminActivityLogger::log('seller.bank_verified', $seller, ['ifsc' => $seller->ifsc], $admin);
    }

    /**
     * Packages not yet with a courier: they still go from the address saved on each order.
     */
    public function unshippedOrderCount(SellerProfile $seller): int
    {
        return $seller->sellerOrders()
            ->whereIn('status', [SellerOrderStatus::Placed, SellerOrderStatus::Confirmed, SellerOrderStatus::Packed])
            ->count();
    }

    /**
     * Save the seller's new details. Fields are expected to be format-checked already; this adds the checks across
     * fields, records every change, and locks the details again.
     *
     * @return list<string> the fields that changed
     *
     * @throws DomainException when editing is not unlocked
     * @throws ValidationException when the details do not fit together
     */
    public function update(SellerProfile $seller, SellerBusinessDetails $details, User $by): array
    {
        if (! $seller->canEditBusinessDetails()) {
            throw new DomainException('Your business details are locked. Ask support to unlock them for a change.');
        }

        $errors = SellerBusinessRules::crossCheck($details);
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $before = SellerBusinessDetails::fromProfile($seller);
        $changed = $details->changedFrom($before);
        $allowedBy = $seller->details_edit_allowed_by;

        DB::transaction(function () use ($seller, $details, $before, $changed, $by, $allowedBy) {
            $old = $before->toArray();
            $new = $details->toArray();

            foreach ($changed as $field) {
                SellerProfileChange::create([
                    'seller_profile_id' => $seller->id,
                    'field' => $field,
                    'old_value' => SellerBusinessRules::forHistory($field, $old[$field]),
                    'new_value' => SellerBusinessRules::forHistory($field, $new[$field]),
                    'changed_by_user_id' => $by->id,
                    'allowed_by_admin_id' => $allowedBy,
                ]);
            }

            $seller->update([
                ...array_intersect_key($new, array_flip($changed)),
                // A new bank account is paid only after admin checks it
                ...(array_intersect($changed, SellerBusinessDetails::BANK_FIELDS) !== [] ? ['bank_updated_at' => now()] : []),
                'details_edit_until' => null,
                'details_edit_allowed_by' => null,
            ]);
        });

        if ($changed !== [] && filled($seller->user->email)) {
            Mail::to($seller->user->email)->queue(new SellerBusinessDetailsChangedMail($seller, $changed));
        }

        return $changed;
    }
}
