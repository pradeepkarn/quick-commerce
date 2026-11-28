<?php

namespace App\Sellers\Support;

use App\Sellers\Data\SellerBusinessDetails;
use App\Support\GstStateCodes;

/**
 * Format and consistency checks for a seller's business details (docs/prompts/seller-snapshot.md). One account has
 * one GSTIN, and a GSTIN belongs to one state, so the pickup address must be in the GSTIN's state.
 */
final class SellerBusinessRules
{
    public const PAN = '/^[A-Z]{5}[0-9]{4}[A-Z]$/';

    public const GSTIN = '/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/';

    public const IFSC = '/^[A-Z]{4}0[A-Z0-9]{6}$/';

    public const PIN = '/^[1-9][0-9]{5}$/';

    /** Same choices as seller onboarding */
    public const BUSINESS_TYPES = ['individual' => 'Individual / proprietor', 'company' => 'Company / firm'];

    /**
     * Laravel validation rules for the form fields, keyed by profile column.
     *
     * @return array<string, list<string>>
     */
    public static function validation(): array
    {
        return [
            'legal_name' => ['required', 'string', 'min:2', 'max:191'],
            'business_type' => ['required', 'in:'.implode(',', array_keys(self::BUSINESS_TYPES))],
            'pan' => ['required', 'string', 'regex:'.self::PAN],
            'gstin' => ['nullable', 'string', 'regex:'.self::GSTIN],
            'bank_account_holder' => ['required', 'string', 'max:255'],
            'bank_account_number' => ['required', 'string', 'regex:/^[0-9]{9,18}$/', 'confirmed'],
            'ifsc' => ['required', 'string', 'regex:'.self::IFSC],
            'pickup_address_line1' => ['required', 'string', 'max:255'],
            'pickup_address_line2' => ['nullable', 'string', 'max:255'],
            'pickup_city' => ['required', 'string', 'max:100'],
            'pickup_state' => ['required', 'string', 'max:100'],
            'pickup_postal_code' => ['required', 'string', 'regex:'.self::PIN],
        ];
    }

    /**
     * Checks across fields, once each field is valid on its own.
     *
     * @return array<string, string> field => message
     */
    public static function crossCheck(SellerBusinessDetails $details): array
    {
        $errors = [];

        if ($details->gstin === null) {
            return $errors;
        }

        // Characters 3 to 12 of a GSTIN are the holder's PAN
        if (substr($details->gstin, 2, 10) !== $details->pan) {
            $errors['gstin'] = 'This GSTIN belongs to another PAN. Characters 3 to 12 of a GSTIN must be your PAN.';
        }

        $gstState = substr($details->gstin, 0, 2);
        $stateCode = GstStateCodes::for($details->pickupState);
        if ($stateCode === null) {
            $errors['pickup_state'] = 'Enter the full state name, for example Maharashtra.';
        } elseif ($gstState !== $stateCode) {
            $errors['pickup_state'] = "The GSTIN is registered in another state (code {$gstState}). The pickup address must be in the GSTIN's state; for another state, open a separate seller account.";
        }

        return $errors;
    }

    /**
     * How a value is kept in the change history: PAN and account numbers show only their last 4 characters.
     */
    public static function forHistory(string $field, ?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (in_array($field, ['pan', 'bank_account_number'], true)) {
            return str_repeat('•', max(0, mb_strlen($value) - 4)).mb_substr($value, -4);
        }

        return $value;
    }
}
