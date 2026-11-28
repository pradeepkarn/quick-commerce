<?php

use App\Mail\CustomerWelcomeMail;
use App\Mail\SellerApplicationApproved;
use App\Mail\SellerApplicationRejected;
use App\Mail\StaffInvitationMail;
use App\Models\Admin;
use App\Models\SellerProfile;
use App\Models\User;
use App\Support\EmailTheme;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;

/**
 * Every email carries the Khilauna logo, the logo-colour stripe, brand colours and the same footer
 * (docs/brand-theme.md), including Laravel's own verify-email and password-reset emails.
 */
function expectBranded(string $html): void
{
    expect($html)
        ->toContain('alt="'.brand_name().'"')                  // the logo
        ->toContain(EmailTheme::YELLOW)->toContain(EmailTheme::CORAL)->toContain(EmailTheme::LEAF)->toContain(EmailTheme::SKY) // stripe
        ->toContain(EmailTheme::GREEN)                          // headings and buttons
        ->toContain('Toys, baby gifts and personalised lamps.') // footer
        ->not->toContain('laravel.com')
        ->not->toContain('#18181b')
        ->not->toContain('#2563eb');
}

test('the verify-email and password-reset emails use the brand look', function () {
    $user = User::factory()->unverified()->create();

    expectBranded((string) (new VerifyEmail)->toMail($user)->render());
    expectBranded((string) (new ResetPassword('token-123'))->toMail($user)->render());
});

test('the custom emails use the brand look', function () {
    $user = User::factory()->create(['name' => 'Asha Verma']);
    $seller = SellerProfile::factory()->create(['user_id' => $user->id, 'store_name' => 'Asha Toys']);

    expectBranded((new CustomerWelcomeMail($user, 'token'))->render());
    expectBranded((new StaffInvitationMail(Admin::factory()->create(), 'token'))->render());
    expectBranded((new SellerApplicationApproved($seller))->render());

    $rejected = (new SellerApplicationRejected($seller, 'The GST certificate is unreadable.'))->render();
    expectBranded($rejected);
    expect($rejected)->toContain('The GST certificate is unreadable.');
});

test('every email template is built on the shared layout', function () {
    foreach (glob(resource_path('views/emails/*.blade.php')) as $file) {
        expect(file_get_contents($file))->toContain('<x-email.layout');
    }
});
