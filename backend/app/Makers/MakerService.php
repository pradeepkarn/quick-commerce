<?php

namespace App\Makers;

use App\Alerts\Models\OrderAlertSetting;
use App\Makers\Mail\MakerLeadMail;
use App\Makers\Models\Maker;
use App\Makers\Models\MakerConsent;
use App\Services\AdminActivityLogger;
use App\Support\CustomerAddressRules;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Makers and their consent (docs/prompts/artisan-makers.md, A1). Every maker has a consent record: from the sign-up
 * page, or entered by admin with how it was given.
 */
class MakerService
{
    /**
     * A sign-up from the public page. One maker per mobile: signing up again updates the details and records the
     * consent again.
     *
     * @param  array<string, mixed>  $data  name, group_name, mobile, alt_mobile, email, craft, district, state, language
     * @param  list<UploadedFile>  $photos
     */
    public function signUp(array $data, array $photos, ?string $ip, ?string $userAgent): Maker
    {
        $clean = $this->validated($data);
        $language = array_key_exists((string) ($data['language'] ?? ''), MakerConsentText::LANGUAGES) ? (string) $data['language'] : 'en';

        $maker = DB::transaction(function () use ($clean, $language, $ip, $userAgent) {
            /** @var Maker|null $maker */
            $maker = Maker::where('mobile', $clean['mobile'])->lockForUpdate()->first();
            $isNew = $maker === null;
            $maker ??= new Maker(['mobile' => $clean['mobile'], 'source' => 'web_form', 'is_artisan' => true]);

            // Signing up again after withdrawing starts over as a lead
            if (! $isNew && $maker->status === Maker::WITHDRAWN) {
                $maker->status = Maker::LEAD;
                $maker->withdrawn_at = null;
            }
            $maker->fill(array_filter($clean, fn ($v) => $v !== null && $v !== ''));
            $maker->status ??= Maker::LEAD;
            $maker->save();

            $this->recordConsent($maker, 'given', 'web_form', $language, $ip, $userAgent);

            return $maker;
        });

        if ($photos !== []) {
            $this->storePhotos($maker, $photos);
        }

        $this->alertOwner($maker);

        return $maker;
    }

    /**
     * Admin adds a maker they met, called or messaged, with how the consent was given (and optionally a photo of a
     * signed form).
     *
     * @param  array<string, mixed>  $data
     */
    public function addByAdmin(array $data, string $channel, string $language, int $adminId, ?UploadedFile $proof = null, bool $activate = false): Maker
    {
        if (! array_key_exists($channel, MakerConsent::CHANNELS) || $channel === 'web_form') {
            throw new DomainException('Choose how the maker gave their consent.');
        }
        $clean = $this->validated($data);
        if (Maker::where('mobile', $clean['mobile'])->exists()) {
            throw new DomainException('A maker with this mobile number is already in the list.');
        }

        return DB::transaction(function () use ($clean, $channel, $language, $adminId, $proof, $activate) {
            $maker = Maker::create(array_merge($clean, [
                'status' => $activate ? Maker::ACTIVE : Maker::LEAD,
                'activated_at' => $activate ? now() : null,
                'source' => 'admin',
                'is_artisan' => true,
                'tax_model' => $this->suggestedTaxModel($clean['state']),
                'created_by_admin_id' => $adminId,
            ]));
            $proofPath = $proof?->store("makers/{$maker->id}/consent", 'local');
            $this->recordConsent($maker, 'given', $channel, $language, null, null, $adminId, $proofPath ?: null);

            return $maker;
        });
    }

    /**
     * Admin edits a maker: their details, how we buy from them, and the payment details needed before the first payment
     * (stored encrypted).
     *
     * @param  array<string, mixed>  $details  as for validated()
     * @param  array<string, mixed>  $settings  tax_model, is_artisan, notes, pan, udyam_number, bank_account_holder,
     *                                          bank_account_number, bank_ifsc, address, pincode
     */
    public function update(Maker $maker, array $details, array $settings): void
    {
        if ($maker->status === Maker::WITHDRAWN) {
            throw new DomainException('This maker withdrew their consent, so their details can no longer be changed.');
        }
        $clean = $this->validated($details);
        if (Maker::where('mobile', $clean['mobile'])->whereKeyNot($maker->id)->exists()) {
            throw new DomainException('Another maker already has this mobile number.');
        }

        foreach (['pan', 'bank_ifsc', 'udyam_number'] as $upper) {
            if (isset($settings[$upper]) && is_string($settings[$upper])) {
                $settings[$upper] = strtoupper(trim($settings[$upper]));
            }
        }
        /** @var array<string, mixed> $more */
        $more = Validator::make($settings, [
            'tax_model' => ['nullable', Rule::in(array_keys(Maker::TAX_MODELS))],
            'is_artisan' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'pan' => ['nullable', 'regex:/^[A-Z]{5}[0-9]{4}[A-Z]$/'],
            'udyam_number' => ['nullable', 'regex:/^UDYAM-[A-Z]{2}-\d{2}-\d{7}$/'],
            'bank_account_holder' => ['nullable', 'string', 'max:100'],
            'bank_account_number' => ['nullable', 'regex:/^\d{9,18}$/'],
            'bank_ifsc' => ['nullable', 'regex:/^[A-Z]{4}0[A-Z0-9]{6}$/'],
            'address' => ['nullable', 'string', 'max:500'],
            'pincode' => ['nullable', 'regex:/^[1-9]\d{5}$/'],
        ], [
            'pan.regex' => 'Enter a PAN like ABCDE1234F.',
            'udyam_number.regex' => 'Enter an Udyam number like UDYAM-HR-05-0012345.',
            'bank_account_number.regex' => 'Account number must be 9 to 18 digits.',
            'bank_ifsc.regex' => 'Enter an IFSC like HDFC0001234.',
            'pincode.regex' => 'Enter a 6-digit PIN code.',
        ])->validate();

        // A same-state maker without GST can only be in Haryana, where Khilauna is registered
        if (($more['tax_model'] ?? null) === 'unregistered_local' && $clean['state'] !== 'Haryana') {
            throw new DomainException('"No GST, same state" is only for makers in Haryana. Use "No GST, handmade" for other states.');
        }

        $maker->update($clean + array_map(fn ($v) => $v === '' ? null : $v, $more));
    }

    /** A lead becomes an active maker once admin has spoken to them (and, later, checked samples). */
    public function activate(Maker $maker): void
    {
        if ($maker->status === Maker::WITHDRAWN) {
            throw new DomainException('This maker withdrew their consent. They must agree again before being added.');
        }
        $maker->update(['status' => Maker::ACTIVE, 'activated_at' => $maker->activated_at ?? now(), 'tax_model' => $maker->tax_model ?? $this->suggestedTaxModel($maker->state)]);
    }

    /**
     * Consent withdrawn: everything stops and their personal details and photos are deleted. Their name, mobile and
     * the consent records stay, as proof of what they agreed to and when they withdrew.
     */
    public function withdraw(Maker $maker, string $channel, ?int $adminId): void
    {
        if (! array_key_exists($channel, MakerConsent::CHANNELS)) {
            throw new DomainException('Choose how the maker asked to withdraw.');
        }

        DB::transaction(function () use ($maker, $channel, $adminId) {
            Storage::disk('local')->delete((array) $maker->photos);
            if (filled($maker->story_photo)) {
                Storage::disk('public')->delete((string) $maker->story_photo);
            }
            // Their products stop showing "Handmade by …"
            $maker->makerListings()->update(['approved_at' => null, 'approved_by_admin_id' => null]);
            $maker->forceFill(array_fill_keys(Maker::PERSONAL_DETAILS, null))
                ->forceFill(['status' => Maker::WITHDRAWN, 'withdrawn_at' => now()])
                // Their sign-in stops too (A4a)
                ->forceFill(['pin_hash' => null, 'pin_set_at' => null, 'pin_locked_until' => null, 'pin_failed_attempts' => 0, 'remember_token' => null])
                ->save();
            $this->recordConsent($maker, 'withdrawn', $channel, null, null, null, $adminId);
        });
    }

    /**
     * A5b: the maker's pickup address, from their own page or admin. English letters only (it goes on courier labels),
     * an Indian PIN code and mobile. A change is dated; packages already booked keep the address on their label.
     *
     * @param  array<string, mixed>  $data  pickup_* fields
     * @param  string  $language  hi | en, for the messages
     *
     * @throws ValidationException keyed by field
     */
    public function savePickupAddress(Maker $maker, array $data, string $language = 'en', ?int $adminId = null): void
    {
        if ($maker->status === Maker::WITHDRAWN) {
            throw new DomainException('This maker withdrew their consent, so their details can no longer be changed.');
        }
        $data['pickup_phone'] = Maker::normaliseMobile((string) ($data['pickup_phone'] ?? '')) ?? ($data['pickup_phone'] ?? '');
        $hi = $language === 'hi';
        $english = function (string $attribute, mixed $value, \Closure $fail) use ($hi): void {
            if (! MakerSubmissionService::isEnglish(is_string($value) ? $value : null)) {
                $fail($hi ? 'अंग्रेज़ी (English) अक्षरों में लिखें।' : 'Write this in English letters.');
            }
        };
        $clean = Validator::make($data, [
            'pickup_name' => ['required', 'string', 'min:2', 'max:120', $english],
            'pickup_address' => ['required', 'string', 'min:10', 'max:250', $english],
            'pickup_landmark' => ['nullable', 'string', 'max:120', $english],
            'pickup_city' => ['required', 'string', 'min:2', 'max:80', $english],
            'pickup_district' => ['nullable', 'string', 'max:100', $english],
            'pickup_state' => ['required', Rule::in(CustomerAddressRules::STATES)],
            'pickup_pincode' => ['required', 'regex:/^[1-9]\d{5}$/'],
            'pickup_phone' => ['required', 'regex:/^[6-9]\d{9}$/'],
        ], $hi ? [
            'required' => 'यह भरना ज़रूरी है।',
            'pickup_address.min' => 'पूरा पता लिखें (मकान, गली, गाँव/मोहल्ला)।',
            'pickup_pincode.regex' => '6 अंकों का पिन कोड लिखें।',
            'pickup_phone.regex' => '10 अंकों का मोबाइल नंबर लिखें।',
            'pickup_state.in' => 'राज्य चुनें।',
        ] : [
            'pickup_address.min' => 'Write the full address (house, street, village or locality).',
            'pickup_pincode.regex' => 'Enter a 6-digit PIN code.',
            'pickup_phone.regex' => 'Enter a 10-digit mobile number.',
            'pickup_state.in' => 'Choose the state.',
        ])->validate();

        $values = [];
        foreach (Maker::PICKUP_FIELDS as $field) {
            $value = isset($clean[$field]) ? trim(strip_tags((string) $clean[$field])) : '';
            $values[$field] = $value === '' ? null : $value;
        }
        $maker->forceFill($values + ['pickup_updated_at' => now()])->save();
        if ($adminId !== null) {
            AdminActivityLogger::log('makers.pickup_address_corrected', $maker, ['pincode' => $values['pickup_pincode']]);
        }
    }

    /** No GST in Haryana can be either; everywhere else only the handicraft route is open. */
    public function suggestedTaxModel(string $state): string
    {
        return 'unregistered_handmade';
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{name: string, group_name: string|null, mobile: string, alt_mobile: string|null, email: string|null, craft: string, district: string|null, state: string}
     */
    public function validated(array $data): array
    {
        $data['mobile'] = Maker::normaliseMobile((string) ($data['mobile'] ?? '')) ?? ($data['mobile'] ?? '');
        if (filled($data['alt_mobile'] ?? null)) {
            $data['alt_mobile'] = Maker::normaliseMobile((string) $data['alt_mobile']) ?? $data['alt_mobile'];
        }

        // Names and what they make are shown to customers and on documents: English letters only (owner, 2026-11-22)
        $englishMessage = ($data['language'] ?? 'en') === 'hi'
            ? 'अंग्रेज़ी (English) अक्षरों में लिखें।'
            : 'Write this in English letters.';
        $english = function (string $attribute, mixed $value, \Closure $fail) use ($englishMessage): void {
            if (! MakerSubmissionService::isEnglish(is_string($value) ? $value : null)) {
                $fail($englishMessage);
            }
        };

        /** @var array{name: string, group_name: string|null, mobile: string, alt_mobile: string|null, email: string|null, craft: string, district: string|null, state: string} $clean */
        $clean = Validator::make($data, [
            'name' => ['required', 'string', 'max:120', $english],
            'group_name' => ['nullable', 'string', 'max:160', $english],
            'mobile' => ['required', 'regex:/^[6-9]\d{9}$/'],
            'alt_mobile' => ['nullable', 'regex:/^[6-9]\d{9}$/', 'different:mobile'],
            'email' => ['nullable', 'email', 'max:190'],
            'craft' => ['required', 'string', 'max:190', $english],
            'district' => ['nullable', 'string', 'max:100', $english],
            'state' => ['required', Rule::in(CustomerAddressRules::STATES)],
        ], [
            'mobile.regex' => 'Enter a 10-digit Indian mobile number.',
            'alt_mobile.regex' => 'Enter a 10-digit Indian mobile number.',
            'alt_mobile.different' => 'The other number must be different.',
        ])->validate();

        return [
            'name' => trim($clean['name']),
            'group_name' => filled($clean['group_name'] ?? null) ? trim((string) $clean['group_name']) : null,
            'mobile' => $clean['mobile'],
            'alt_mobile' => $clean['alt_mobile'] ?? null,
            'email' => filled($clean['email'] ?? null) ? strtolower(trim((string) $clean['email'])) : null,
            'craft' => trim($clean['craft']),
            'district' => filled($clean['district'] ?? null) ? trim((string) $clean['district']) : null,
            'state' => $clean['state'],
        ];
    }

    /**
     * @param  list<UploadedFile>  $photos
     */
    protected function storePhotos(Maker $maker, array $photos): void
    {
        $kept = (array) $maker->photos;
        foreach (array_slice($photos, 0, (int) config('makers.max_photos', 3)) as $photo) {
            $path = $photo->store("makers/{$maker->id}/photos", 'local');
            if ($path !== false) {
                $kept[] = $path;
            }
        }
        // The newest photos only, up to the limit
        $maker->update(['photos' => array_slice($kept, -((int) config('makers.max_photos', 3)))]);
    }

    protected function recordConsent(Maker $maker, string $action, string $channel, ?string $language, ?string $ip, ?string $userAgent, ?int $adminId = null, ?string $proofPath = null): void
    {
        MakerConsent::create([
            'maker_id' => $maker->id,
            'action' => $action,
            'channel' => $channel,
            'wording_version' => $action === 'given' ? MakerConsentText::VERSION : null,
            'language' => $language,
            'wording' => $action === 'given' && $language !== null ? MakerConsentText::text($language) : null,
            'ip' => $ip,
            'user_agent' => $userAgent !== null ? mb_substr($userAgent, 0, 255) : null,
            'proof_path' => $proofPath,
            'recorded_by_admin_id' => $adminId,
        ]);
    }

    /** The owner's alert for a new sign-up (Admin → Settings → Email → Order alerts, "makers"). */
    protected function alertOwner(Maker $maker): void
    {
        try {
            $settings = OrderAlertSetting::current();
            $to = $settings->recipientList();
            if ($to !== [] && $settings->wants('makers')) {
                Mail::to($to)->queue(new MakerLeadMail($maker));
            }
        } catch (Throwable $e) {
            Log::warning('Maker lead alert skipped: '.$e->getMessage());
        }
    }
}
