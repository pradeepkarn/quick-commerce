<?php

namespace App\Personalisation;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * What a seller may ask customers for on a made-to-order product, and what customers may type into it.
 * docs/personalisation-rules.md explains them to people; this class enforces them everywhere (seller product forms,
 * admin approval, the catalog import, and customers' answers).
 *
 * The rule: ask only for what goes on the product (names, a short message, a date, one photo). Never identity numbers,
 * bank or card details, passwords or OTPs, or contact details: the seller reaches the customer only through Khilauna.
 */
class PersonalisationRules
{
    public const MAX_FIELDS = 5;

    public const MAX_PHOTOS = 1;

    public const TYPES = ['text' => 'Text', 'date' => 'Date', 'photo' => 'Photo'];

    public const LABEL_MAX = 40;

    public const HELP_MAX = 140;

    public const PLACEHOLDER_MAX = 60;

    public const TEXT_MAX = 120;

    public const TEXT_DEFAULT_MAX = 40;

    public const ANSWER_REFUSED = 'Please do not enter phone numbers, email, ID, bank or card details here. Write only what goes on the product.';

    /**
     * Words and phrases a field may not ask for, by what they are. Matched as whole words, case-insensitively.
     */
    public const BLOCKED_TERMS = [
        'identity documents' => ['aadhaar', 'aadhar', 'aadhar card', 'pan card', 'pan number', 'passport', 'voter id', 'driving licence', 'driving license', 'licence number', 'license number', 'id number', 'id proof', 'kyc'],
        'bank and payment details' => ['bank', 'account number', 'account no', 'ifsc', 'upi', 'card number', 'credit card', 'debit card', 'cvv', 'expiry', 'net banking', 'netbanking', 'gpay', 'paytm', 'phonepe'],
        'passwords and codes' => ['password', 'passcode', 'otp', 'one time password', 'one-time password', 'pin', 'login', 'username'],
        'contact details' => ['phone', 'mobile', 'whatsapp', 'contact number', 'email', 'e-mail', 'address', 'pincode', 'pin code', 'location', 'instagram', 'facebook'],
    ];

    /**
     * Check a seller's field list and return it cleaned, with keys made from the labels.
     *
     * @param  array<int, mixed>  $fields  rows of {label, type, required?, max?, help?, placeholder?}
     * @return list<array{key: string, label: string, type: string, required: bool, max?: int, help?: string, placeholder?: string}>
     *
     * @throws ValidationException keyed "{$errorKey}.{index}.{attribute}"
     */
    public function clean(array $fields, string $errorKey = 'personalisationFields'): array
    {
        $errors = [];
        $clean = [];
        $keys = [];
        $photos = 0;

        $fields = array_values($fields);
        if (count($fields) > self::MAX_FIELDS) {
            $errors[$errorKey] = __('A product can ask for at most :max details.', ['max' => self::MAX_FIELDS]);
        }

        foreach ($fields as $i => $raw) {
            $raw = is_array($raw) ? $raw : [];
            $at = "{$errorKey}.{$i}";

            $label = $this->plain($raw['label'] ?? '');
            $type = (string) ($raw['type'] ?? 'text');
            $help = $this->plain($raw['help'] ?? '');
            $placeholder = $this->plain($raw['placeholder'] ?? '');

            if (! isset(self::TYPES[$type])) {
                $errors["{$at}.type"] = __('Choose text, date or photo.');

                continue;
            }

            if (mb_strlen($label) < 2 || mb_strlen($label) > self::LABEL_MAX) {
                $errors["{$at}.label"] = __('Give it a name of 2 to :max characters.', ['max' => self::LABEL_MAX]);
            }
            if (mb_strlen($help) > self::HELP_MAX) {
                $errors["{$at}.help"] = __('Keep the hint to :max characters.', ['max' => self::HELP_MAX]);
            }
            if (mb_strlen($placeholder) > self::PLACEHOLDER_MAX) {
                $errors["{$at}.placeholder"] = __('Keep the example to :max characters.', ['max' => self::PLACEHOLDER_MAX]);
            }

            foreach (['label' => $label, 'help' => $help, 'placeholder' => $placeholder] as $attribute => $text) {
                if ($kind = $this->blockedKind($text)) {
                    $errors["{$at}.{$attribute}"] = __('Customers cannot be asked for :kind. Ask only for what goes on the product.', ['kind' => $kind]);
                }
            }

            if ($type === 'photo' && ++$photos > self::MAX_PHOTOS) {
                $errors["{$at}.type"] = __('A product can ask for one photo.');
            }

            $key = Str::slug($label, '_') ?: 'detail';
            $base = $key;
            for ($n = 2; in_array($key, $keys, true); $n++) {
                $key = "{$base}_{$n}";
            }
            $keys[] = $key;

            $field = ['key' => $key, 'label' => $label, 'type' => $type, 'required' => filter_var($raw['required'] ?? false, FILTER_VALIDATE_BOOLEAN)];
            if ($type === 'text') {
                $max = (int) ($raw['max'] ?? self::TEXT_DEFAULT_MAX);
                if ($max < 1 || $max > self::TEXT_MAX) {
                    $errors["{$at}.max"] = __('Allow between 1 and :max characters.', ['max' => self::TEXT_MAX]);
                }
                $field['max'] = max(1, min($max, self::TEXT_MAX));
            }
            if ($help !== '') {
                $field['help'] = $help;
            }
            if ($placeholder !== '') {
                $field['placeholder'] = $placeholder;
            }

            $clean[] = $field;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $clean;
    }

    /**
     * Whether stored fields (from a product or an import file) follow the rules.
     *
     * @param  array<string, mixed>|null  $personalisation
     */
    public function passes(?array $personalisation): bool
    {
        if ($personalisation === null) {
            return true;
        }

        try {
            $this->clean((array) ($personalisation['fields'] ?? []));

            return true;
        } catch (ValidationException) {
            return false;
        }
    }

    /**
     * Why a customer's text answer cannot be sent, or null when it is fine: no phone numbers, emails, ID, bank or card
     * numbers, even if a field was worded to invite them.
     */
    public function answerProblem(string $value): ?string
    {
        $compact = (string) preg_replace('/[\s\-.]/', '', $value);

        $sensitive = preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $value)          // email
            || preg_match('/(?<!\d)(\+?91)?[6-9]\d{9}(?!\d)/', $compact)                      // Indian mobile number
            || preg_match('/(?<!\d)\d{12}(?!\d)/', $compact)                                   // Aadhaar
            || preg_match('/\b[A-Z]{5}\d{4}[A-Z]\b/i', $value)                                 // PAN
            || preg_match('/\b[A-Z]{4}0[A-Z0-9]{6}\b/i', $value)                               // IFSC
            || preg_match('/\b[\w.-]{2,}@[a-z]{2,}\b/i', $value)                                // UPI id
            || $this->looksLikeCardNumber($compact);

        return $sensitive ? self::ANSWER_REFUSED : null;
    }

    /**
     * The kind of sensitive detail a text asks for, or null.
     */
    public function blockedKind(string $text): ?string
    {
        $text = Str::lower($text);
        if ($text === '') {
            return null;
        }

        foreach (self::BLOCKED_TERMS as $kind => $terms) {
            foreach ($terms as $term) {
                if (preg_match('/(?<![a-z])'.preg_quote($term, '/').'(?![a-z])/', $text)) {
                    return $kind;
                }
            }
        }

        return null;
    }

    protected function looksLikeCardNumber(string $digits): bool
    {
        if (! preg_match('/(?<!\d)(\d{13,19})(?!\d)/', $digits, $match)) {
            return false;
        }

        // Luhn check, so long order or reference numbers are not mistaken for cards
        $sum = 0;
        foreach (array_reverse(str_split($match[1])) as $i => $digit) {
            $d = (int) $digit;
            if ($i % 2 === 1) {
                $d *= 2;
                if ($d > 9) {
                    $d -= 9;
                }
            }
            $sum += $d;
        }

        return $sum % 10 === 0;
    }

    protected function plain(mixed $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', strip_tags(is_scalar($text) ? (string) $text : '')));
    }
}
