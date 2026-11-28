<?php

namespace App\Livewire\Storefront;

use App\Makers\MakerConsentText;
use App\Makers\MakerService;
use App\SEO\SeoData;
use App\Support\CustomerAddressRules;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Handmade makers sign up to supply Khilauna (docs/prompts/artisan-makers.md, A1): a short form in Hindi or English,
 * mobile required, and one consent tick. Only while ARTISAN_MAKERS_ENABLED is on.
 */
new #[Layout('layouts.storefront')] class extends Component {
    use WithFileUploads;

    /** Labels in both languages */
    public const LABELS = [
        'en' => [
            'title' => 'Sell your handmade work through Khilauna',
            'signed_up' => 'Already a maker with us? Sign in to your maker page',
            'intro' => 'Do you make soft toys, dolls, crochet or other handmade items? Tell us about your work. We buy from makers and sell across India under the Khilauna name, with your name on every piece.',
            'name' => 'Your name', 'group' => 'Group or self-help group name (if any)', 'mobile' => 'Mobile number',
            'alt' => 'Another mobile number (optional)', 'email' => 'Email (optional)', 'craft' => 'What do you make?',
            'craft_hint' => 'For example: crochet toys, fabric dolls, felt animals', 'district' => 'District', 'state' => 'State',
            'english' => 'Please fill in this form in English letters.',
            'photos' => 'Photos of your work (up to 3, optional)', 'consent' => 'I agree', 'send' => 'Send',
            'thanks' => 'Thank you! We will call you on your mobile within a few days.',
            'pick_state' => 'Choose your state',
        ],
        'hi' => [
            'title' => 'अपना हाथ का बना सामान खिलौना के ज़रिए बेचें',
            'signed_up' => 'पहले से हमारे कारीगर हैं? अपने कारीगर पेज पर साइन इन करें',
            'intro' => 'क्या आप सॉफ़्ट टॉय, गुड़िया, क्रोशिया या कोई और हाथ का बना सामान बनाते हैं? अपने काम के बारे में बताइए। हम बनाने वालों से सामान ख़रीदते हैं और खिलौना के नाम से पूरे भारत में बेचते हैं, हर सामान पर आपके नाम के साथ।',
            'name' => 'आपका नाम', 'group' => 'समूह या स्वयं सहायता समूह का नाम (अगर है)', 'mobile' => 'मोबाइल नंबर',
            'alt' => 'दूसरा मोबाइल नंबर (ज़रूरी नहीं)', 'email' => 'ईमेल (ज़रूरी नहीं)', 'craft' => 'आप क्या बनाते हैं?',
            'craft_hint' => 'जैसे: crochet toys, sikki grass art, Madhubani painting', 'district' => 'ज़िला', 'state' => 'राज्य',
            'english' => 'यह फ़ॉर्म अंग्रेज़ी (English) अक्षरों में भरें। जैसे नाम: Sita Devi, ज़िला: Darbhanga',
            'photos' => 'अपने काम की फ़ोटो (3 तक, ज़रूरी नहीं)', 'consent' => 'मैं सहमत हूँ', 'send' => 'भेजें',
            'thanks' => 'धन्यवाद! हम कुछ दिनों में आपके मोबाइल पर फ़ोन करेंगे।',
            'pick_state' => 'अपना राज्य चुनें',
        ],
    ];

    public string $lang = 'hi';

    public string $name = '';

    public string $groupName = '';

    public string $mobile = '';

    public string $altMobile = '';

    public string $email = '';

    public string $craft = '';

    public string $district = '';

    public string $state = '';

    public bool $consent = false;

    /** @var array<int, \Livewire\Features\SupportFileUploads\TemporaryUploadedFile> */
    public array $photos = [];

    /** Spam trap: people never see or fill it */
    public string $website = '';

    public bool $sent = false;

    public function setLang(string $lang): void
    {
        $this->lang = array_key_exists($lang, MakerConsentText::LANGUAGES) ? $lang : 'en';
    }

    public function submit(MakerService $makers): void
    {
        // Closed by admin (Makers → Rates): nothing is taken
        if (! \App\Makers\Models\MakerSetting::current()->signup_open) {
            return;
        }
        if ($this->website !== '') {
            $this->sent = true; // a bot: look done, save nothing

            return;
        }

        $this->validate([
            'consent' => ['accepted'],
            'photos' => ['array', 'max:'.(int) config('makers.max_photos', 3)],
            'photos.*' => ['image', 'max:'.(int) config('makers.photo_max_kb', 5120)],
        ], [
            'consent.accepted' => $this->lang === 'hi' ? 'आगे बढ़ने के लिए सहमति पर टिक करें।' : 'Tick the box to agree before sending.',
            'photos.max' => $this->lang === 'hi' ? '3 फ़ोटो तक भेजें।' : 'Send up to 3 photos.',
            'photos.*.image' => $this->lang === 'hi' ? 'केवल फ़ोटो भेजें।' : 'Only photos, please.',
        ]);

        $key = 'maker-signup:'.request()->ip();
        if (RateLimiter::tooManyAttempts($key, (int) config('makers.leads_per_hour', 5))) {
            $this->addError('mobile', $this->lang === 'hi' ? 'बहुत बार भेजा गया। एक घंटे बाद फिर कोशिश करें।' : 'Too many sign-ups from here. Please try again in an hour.');

            return;
        }

        try {
            $makers->signUp([
                'name' => $this->name, 'group_name' => $this->groupName, 'mobile' => $this->mobile,
                'alt_mobile' => $this->altMobile, 'email' => $this->email, 'craft' => $this->craft,
                'district' => $this->district, 'state' => $this->state, 'language' => $this->lang,
            ], array_values($this->photos), request()->ip(), request()->userAgent());
        } catch (ValidationException $e) {
            // Field names in the service match these, written in camel case here
            foreach ($e->errors() as $field => $messages) {
                $this->addError(\Illuminate\Support\Str::camel($field), $messages[0]);
            }

            return;
        }

        RateLimiter::hit($key, 3600);
        $this->reset(['name', 'groupName', 'mobile', 'altMobile', 'email', 'craft', 'district', 'state', 'consent', 'photos']);
        $this->sent = true;
    }

    public function seo(): SeoData
    {
        return SeoData::make(
            title: 'Sell your handmade work | '.brand_name(),
            description: 'Handmade makers and self-help groups: sell your soft toys, dolls and crochet across India through Khilauna.',
            canonical: route('makers.sign-up'),
            robots: 'noindex, follow',
        );
    }
}; ?>

@php
    $t = $this::LABELS[$lang];
    $input = 'mt-1 w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-base text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white';
    $label = 'text-sm font-semibold text-zinc-800 dark:text-zinc-200';
@endphp

<div class="mx-auto max-w-xl px-4 py-8 sm:py-12" data-test="maker-sign-up">
    <div class="flex justify-end gap-2 text-sm" role="group" aria-label="Language">
        @foreach (\App\Makers\MakerConsentText::LANGUAGES as $code => $languageName)
            <button type="button" wire:click="setLang('{{ $code }}')" lang="{{ $code }}"
                    class="rounded-lg px-3 py-1.5 font-semibold {{ $lang === $code ? 'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900' : 'border border-zinc-300 text-zinc-700 dark:border-zinc-700 dark:text-zinc-300' }}">{{ $languageName }}</button>
        @endforeach
    </div>

    <h1 class="mt-4 text-2xl font-black tracking-tight text-zinc-900 dark:text-white sm:text-3xl" lang="{{ $lang }}">{{ $t['title'] }}</h1>
    <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-400" lang="{{ $lang }}">{{ $t['intro'] }}</p>
    <p class="mt-3 rounded-lg bg-sky-50 p-3 text-sm font-semibold text-sky-900 dark:bg-sky-950/40 dark:text-sky-200" lang="{{ $lang }}" data-test="signup-english">{{ $t['english'] }}</p>
    <a href="{{ route('maker.login') }}" class="mt-3 flex items-center justify-between gap-3 rounded-lg border border-emerald-600 px-3 py-2.5 text-sm font-semibold text-emerald-700 dark:text-emerald-400" lang="{{ $lang }}" data-test="maker-sign-in-link">
        {{ $t['signed_up'] }} <span aria-hidden="true">→</span>
    </a>

    @php $makerSettings = \App\Makers\Models\MakerSetting::current(); @endphp
    @if (! $makerSettings->signup_open)
        <p class="mt-6 rounded-xl bg-zinc-100 p-4 text-base font-semibold text-zinc-700 dark:bg-zinc-800 dark:text-zinc-200" data-test="maker-sign-up-closed">{{ $makerSettings->closedMessage($lang) }}</p>
    @elseif ($sent)
        <p class="mt-6 rounded-xl bg-emerald-50 p-4 text-base font-semibold text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300" data-test="maker-sign-up-thanks" lang="{{ $lang }}">{{ $t['thanks'] }}</p>
    @else
        <form wire:submit="submit" class="mt-6 space-y-4" lang="{{ $lang }}">
            <div>
                <label for="m-name" class="{{ $label }}">{{ $t['name'] }} *</label>
                <input id="m-name" lang="en" type="text" wire:model="name" required maxlength="120" autocomplete="name" class="{{ $input }}" />
                @error('name') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
            </div>
            <div>
                <label for="m-group" class="{{ $label }}">{{ $t['group'] }}</label>
                <input id="m-group" lang="en" type="text" wire:model="groupName" maxlength="160" class="{{ $input }}" />
            </div>
            <div>
                <label for="m-mobile" class="{{ $label }}">{{ $t['mobile'] }} *</label>
                <input id="m-mobile" type="tel" inputmode="numeric" wire:model="mobile" required autocomplete="tel" placeholder="98XXXXXXXX" class="{{ $input }}" />
                @error('mobile') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
            </div>
            <div>
                <label for="m-alt" class="{{ $label }}">{{ $t['alt'] }}</label>
                <input id="m-alt" type="tel" inputmode="numeric" wire:model="altMobile" class="{{ $input }}" />
                @error('altMobile') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
            </div>
            <div>
                <label for="m-email" class="{{ $label }}">{{ $t['email'] }}</label>
                <input id="m-email" type="email" wire:model="email" maxlength="190" autocomplete="email" class="{{ $input }}" />
                @error('email') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
            </div>
            <div>
                <label for="m-craft" class="{{ $label }}">{{ $t['craft'] }} *</label>
                <input id="m-craft" lang="en" type="text" wire:model="craft" required maxlength="190" placeholder="{{ $t['craft_hint'] }}" class="{{ $input }}" />
                @error('craft') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
            </div>
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label for="m-district" class="{{ $label }}">{{ $t['district'] }}</label>
                    <input id="m-district" lang="en" type="text" wire:model="district" maxlength="100" class="{{ $input }}" />
                </div>
                <div>
                    <label for="m-state" class="{{ $label }}">{{ $t['state'] }} *</label>
                    <select id="m-state" wire:model="state" required class="{{ $input }}">
                        <option value="">{{ $t['pick_state'] }}</option>
                        @foreach (\App\Support\CustomerAddressRules::STATES as $stateName)
                            <option value="{{ $stateName }}">{{ $stateName }}</option>
                        @endforeach
                    </select>
                    @error('state') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
            </div>
            <div>
                <label for="m-photos" class="{{ $label }}">{{ $t['photos'] }}</label>
                <input id="m-photos" type="file" wire:model="photos" multiple accept="image/*" class="mt-1 block w-full text-sm text-zinc-700 dark:text-zinc-300" />
                @error('photos') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                @error('photos.*') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
            </div>

            <input type="text" wire:model="website" name="website" tabindex="-1" autocomplete="off" class="hidden" aria-hidden="true" />

            <label class="flex items-start gap-3 rounded-xl border border-zinc-200 bg-zinc-50 p-4 text-sm text-zinc-700 dark:border-zinc-800 dark:bg-zinc-900 dark:text-zinc-300" data-test="maker-consent">
                <input type="checkbox" wire:model="consent" class="mt-1 size-5 shrink-0 rounded border-zinc-400" />
                <span><strong>{{ $t['consent'] }}:</strong> {{ \App\Makers\MakerConsentText::text($lang) }}</span>
            </label>
            @error('consent') <p class="text-sm text-red-600">{{ $message }}</p> @enderror

            <button type="submit" wire:loading.attr="disabled" class="w-full rounded-xl bg-zinc-900 px-6 py-3 text-base font-bold text-white hover:bg-zinc-800 dark:bg-white dark:text-zinc-900" data-test="maker-sign-up-send">{{ $t['send'] }}</button>
        </form>
    @endif
</div>
