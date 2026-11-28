<?php

use App\Models\Admin;
use App\Support\AdminPermissions;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

/**
 * SMTP settings as on the live site, delivered to memory instead of a mail server; returns the sent messages.
 *
 * @return ArrayObject<int, MessageSent>
 */
function captureMail(): ArrayObject
{
    config(['mail.default' => 'smtp', 'mail.mailers.smtp' => [
        'transport' => 'array', 'host' => 'smtp.example.com', 'port' => 587, 'username' => 'shop@example.com', 'password' => 'secret-pass',
    ]]);
    app()->forgetInstance('mail.manager');
    Mail::clearResolvedInstances();

    $sent = new ArrayObject;
    Event::listen(MessageSent::class, fn (MessageSent $e) => $sent->append($e));

    return $sent;
}

function mailAdmin(array $permissions): Admin
{
    Artisan::call('permissions:sync');
    $admin = Admin::factory()->create();
    $admin->assignRole(Role::findOrCreate('Mail '.implode(',', $permissions), 'admin')->syncPermissions($permissions));

    return $admin;
}

test('mail:test sends a test email and shows the settings without the password', function () {
    $sent = captureMail();

    $this->artisan('mail:test', ['to' => 'owner@example.com'])
        ->expectsOutputToContain('smtp.example.com')
        ->expectsOutputToContain('sh**@example.com')
        ->doesntExpectOutputToContain('secret-pass')
        ->expectsOutputToContain('Sent to owner@example.com')
        ->assertSuccessful();

    expect($sent)->toHaveCount(1)
        ->and($sent[0]->message->getTo()[0]->getAddress())->toBe('owner@example.com')
        ->and($sent[0]->message->getSubject())->toEndWith(': test email');
});

test('mail:test reports the mail server error', function () {
    Mail::shouldReceive('raw')->andThrow(new RuntimeException('Connection could not be established with host smtp.example.com'));

    $this->artisan('mail:test', ['to' => 'owner@example.com'])
        ->expectsOutputToContain('Not sent: Connection could not be established')
        ->assertFailed();
});

test('admin staff send a test email from Settings → Email', function () {
    $sent = captureMail();

    Livewire::actingAs(mailAdmin([AdminPermissions::BRANDING_VIEW, AdminPermissions::BRANDING_MANAGE]), 'admin')
        ->test('pages::admin.settings.email')
        ->set('testTo', 'owner@example.com')
        ->call('sendTest')
        ->assertSee('Sent to owner@example.com')
        ->assertSee('smtp.example.com')
        ->assertDontSee('secret-pass');

    expect($sent)->toHaveCount(1);
});

test('staff who can only view settings cannot send test emails', function () {
    $sent = captureMail();

    Livewire::actingAs(mailAdmin([AdminPermissions::BRANDING_VIEW]), 'admin')
        ->test('pages::admin.settings.email')
        ->assertDontSee('Send test email</span>', false)
        ->call('sendTest')
        ->assertForbidden();

    expect($sent)->toHaveCount(0);
});

test('a log mailer is reported as not delivering, not as sent', function () {
    config(['mail.default' => 'log']);

    $this->artisan('mail:test', ['to' => 'owner@example.com'])
        ->expectsOutputToContain('Not delivered: the mailer is "log"')
        ->assertFailed();

    Livewire::actingAs(mailAdmin([AdminPermissions::BRANDING_VIEW, AdminPermissions::BRANDING_MANAGE]), 'admin')
        ->test('pages::admin.settings.email')
        ->set('testTo', 'owner@example.com')
        ->call('sendTest')
        ->assertSee('Not delivered')
        ->assertDontSee('Sent to owner@example.com');
});
