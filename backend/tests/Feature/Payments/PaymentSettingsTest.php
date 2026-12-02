<?php

use App\Models\Admin;
use App\Models\AdminActivityLog;
use App\Payments\Contracts\PaymentGatewayInterface;
use App\Payments\Enums\PaymentMethod;
use App\Payments\Enums\PaymentMode;
use App\Payments\Models\PaymentSetting;
use App\Payments\Services\PaymentGatewayManager;
use App\Payments\Services\PaymentSettingsService;
use App\Support\AdminPermissions;
use App\Support\SchedulerHeartbeat;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

class PaymentsTestOnlineGateway implements PaymentGatewayInterface
{
    public static bool $configured = false;

    public function code(): string
    {
        return 'fakepay';
    }

    public function label(): string
    {
        return 'FakePay';
    }

    public function method(): PaymentMethod
    {
        return PaymentMethod::CashOnDelivery;
    }

    public function isOnline(): bool
    {
        return true;
    }

    public function isConfigured(PaymentMode $mode): bool
    {
        return self::$configured;
    }
}

beforeEach(function () {
    Artisan::call('permissions:sync');
    Cache::forget(PaymentSettingsService::CACHE_KEY);
    PaymentsTestOnlineGateway::$configured = false;
});

function paymentsAdmin(array $permissions = [AdminPermissions::PAYMENTS_MANAGE]): Admin
{
    $admin = Admin::factory()->create(['is_active' => true]);
    $role = Role::findOrCreate('Payments '.uniqid(), 'admin');
    $role->givePermissionTo($permissions);
    $admin->assignRole($role);

    return $admin->fresh();
}

function paymentsSettingsInput(array $overrides = []): array
{
    return array_merge([
        'cod_enabled' => true,
        'cod_max_order_rupees' => null,
        'online_enabled' => false,
        'online_gateway' => null,
        'mode' => 'test',
        'pending_expiry_minutes' => 30,
    ], $overrides);
}

test('with no saved settings, Cash on Delivery is the only method and has no limit', function () {
    $options = app(PaymentSettingsService::class)->options(5_000_000_00);

    expect($options)->toHaveCount(1)
        ->and($options[0]->method)->toBe(PaymentMethod::CashOnDelivery)
        ->and($options[0]->available)->toBeTrue();
});

test('admin with payments.manage saves a COD limit, which is logged and used at once', function () {
    $admin = paymentsAdmin();
    $service = app(PaymentSettingsService::class);
    expect($service->options(149900)[0]->available)->toBeTrue();

    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.payment-settings')
        ->set('cod_max_order_rupees', '1,000')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('Payment settings saved');

    expect(PaymentSetting::query()->sole()->cod_max_order_paise)->toBe(100000);
    expect(AdminActivityLog::where('action', 'payments.settings_updated')->where('admin_id', $admin->id)->exists())->toBeTrue();

    $cod = $service->options(149900)[0];
    expect($cod->available)->toBeFalse()
        ->and($cod->reason)->toBe('Cash on Delivery is available on orders up to ₹1,000.');
    expect($service->options(100000)[0]->available)->toBeTrue();
});

test('a blank COD limit means no limit', function () {
    app(PaymentSettingsService::class)->update(paymentsSettingsInput(['cod_max_order_rupees' => 500]), paymentsAdmin());
    app(PaymentSettingsService::class)->update(paymentsSettingsInput(['cod_max_order_rupees' => null]), paymentsAdmin());

    expect(PaymentSetting::query()->sole()->cod_max_order_paise)->toBeNull();
});

test('at least one payment method must stay on', function () {
    Livewire::actingAs(paymentsAdmin(), 'admin')
        ->test('pages::admin.payment-settings')
        ->set('cod_enabled', false)
        ->call('save')
        ->assertHasErrors(['cod_enabled']);

    expect(PaymentSetting::query()->exists())->toBeFalse();
});

test('live mode is refused outside the live site', function () {
    Livewire::actingAs(paymentsAdmin(), 'admin')
        ->test('pages::admin.payment-settings')
        ->set('mode', 'live')
        ->call('save')
        ->assertHasErrors(['mode']);
});

test('online payments cannot be switched on without choosing a gateway', function () {
    expect(fn () => app(PaymentSettingsService::class)->update(paymentsSettingsInput(['online_enabled' => true]), paymentsAdmin()))
        ->toThrow(ValidationException::class);
});

test('online payments need the gateway keys for the chosen mode', function () {
    config(['payments.drivers.fakepay' => PaymentsTestOnlineGateway::class]);
    app()->forgetInstance(PaymentGatewayManager::class);
    app()->forgetInstance(PaymentSettingsService::class);

    $page = Livewire::actingAs(paymentsAdmin(), 'admin')
        ->test('pages::admin.payment-settings')
        ->assertSee('FakePay')
        ->assertSee('Not set')
        ->set('online_enabled', true)
        ->set('online_gateway', 'fakepay')
        ->call('save')
        ->assertHasErrors(['online_enabled']);

    expect(PaymentSetting::query()->exists())->toBeFalse();

    PaymentsTestOnlineGateway::$configured = true;
    $page->call('save')->assertHasNoErrors();

    $settings = app(PaymentSettingsService::class)->get();
    expect($settings->onlineEnabled)->toBeTrue()
        ->and($settings->onlineGateway)->toBe('fakepay');
});

test('the payment settings page needs payments.manage', function () {
    $this->actingAs(paymentsAdmin([AdminPermissions::ORDERS_VIEW]), 'admin')
        ->get(route('admin.payments.settings'))
        ->assertForbidden();

    $this->actingAs(paymentsAdmin(), 'admin')
        ->get(route('admin.payments.settings'))
        ->assertOk()
        ->assertSee('Razorpay');
});

test('the settings page shows whether the scheduler is running', function () {
    Cache::forget(SchedulerHeartbeat::CACHE_KEY);
    $admin = paymentsAdmin();

    Livewire::actingAs($admin, 'admin')->test('pages::admin.payment-settings')->assertSee('No run seen yet');

    SchedulerHeartbeat::beat();
    expect(SchedulerHeartbeat::isHealthy())->toBeTrue();
    Livewire::actingAs($admin, 'admin')->test('pages::admin.payment-settings')->assertSee('Running. Last ran');

    $this->travel(SchedulerHeartbeat::STALE_AFTER_MINUTES + 1)->minutes();
    expect(SchedulerHeartbeat::isHealthy())->toBeFalse();
});
