<?php

use App\Branding\Models\AppTheme;
use App\Branding\Services\AppThemeService;
use App\Models\Admin;
use App\Support\AdminPermissions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Artisan::call('permissions:sync');
});

function createBrandingAdmin(array $permissions): Admin
{
    $admin = Admin::factory()->create();
    $role = Role::findOrCreate('Branding Test Role '.implode('-', $permissions), 'admin');
    $role->syncPermissions($permissions);
    $admin->assignRole($role);

    return $admin;
}

test('customer app config returns null theme by default', function (): void {
    $response = $this->getJson('/api/v1/customer/app/config');

    $response->assertOk()
        ->assertJsonPath('data.theme', null);
});

test('admin with branding manage can publish theme, raises version, and generates 50-900 plus DEFAULT shades', function (): void {
    $admin = createBrandingAdmin([
        AdminPermissions::BRANDING_VIEW,
        AdminPermissions::BRANDING_MANAGE,
    ]);

    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.settings.branding')
        ->set('activeTab', 'appearance')
        ->call('applyPreset', 'fresh_green')
        ->call('publishTheme')
        ->assertHasNoErrors();

    $theme = AppTheme::query()->where('is_active', true)->first();
    expect($theme)->not->toBeNull()
        ->and($theme->primary_hex)->toBe('#15803D')
        ->and($theme->accent_hex)->toBe('#BEF264')
        ->and($theme->header_style)->toBe('gradient')
        ->and($theme->version)->toBe(1);

    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.settings.branding')
        ->call('applyPreset', 'festive')
        ->call('publishTheme')
        ->assertHasNoErrors();

    $second = AppTheme::query()->where('is_active', true)->first();
    expect($second)->not->toBeNull()
        ->and($second->version)->toBe(2)
        ->and($second->header_style)->toBe('pattern');

    $response = $this->getJson('/api/v1/customer/app/config');
    $response->assertOk()
        ->assertJsonPath('data.theme.version', 2)
        ->assertJsonPath('data.theme.headerStyle', 'pattern')
        ->assertJsonPath('data.theme.colors.primary.500', '#C2410C')
        ->assertJsonPath('data.theme.colors.primary.DEFAULT', '#C2410C')
        ->assertJsonPath('data.theme.colors.accent.500', '#FDE047')
        ->assertJsonPath('data.theme.colors.accent.DEFAULT', '#FDE047');

    $expectedKeys = ['50', '100', '200', '300', '400', '500', '600', '700', '800', '900', 'DEFAULT'];
    $primaryShades = $response->json('data.theme.colors.primary');
    $accentShades = $response->json('data.theme.colors.accent');

    expect(array_keys($primaryShades))->toEqualCanonicalizing($expectedKeys)
        ->and(array_keys($accentShades))->toEqualCanonicalizing($expectedKeys);
});

test('low contrast theme is refused when publishing', function (): void {
    $admin = createBrandingAdmin([
        AdminPermissions::BRANDING_VIEW,
        AdminPermissions::BRANDING_MANAGE,
    ]);

    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.settings.branding')
        ->set('theme_primary', '#E5E5E5')
        ->set('theme_accent', '#C6F432')
        ->set('theme_header_style', 'solid')
        ->call('publishTheme')
        ->assertHasErrors(['theme_primary']);

    expect(AppTheme::query()->count())->toBe(0);

    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.settings.branding')
        ->set('theme_primary', '#6C2BD9')
        ->set('theme_accent', '#1F1B24')
        ->set('theme_header_style', 'solid')
        ->call('publishTheme')
        ->assertHasErrors(['theme_primary']);

    expect(AppTheme::query()->count())->toBe(0);
});

test('reset to default clears active theme from app config', function (): void {
    $admin = createBrandingAdmin([
        AdminPermissions::BRANDING_VIEW,
        AdminPermissions::BRANDING_MANAGE,
    ]);

    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.settings.branding')
        ->call('applyPreset', 'waahshop_purple')
        ->call('publishTheme')
        ->assertHasNoErrors();

    $this->getJson('/api/v1/customer/app/config')
        ->assertOk()
        ->assertJsonPath('data.theme.version', 1);

    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.settings.branding')
        ->call('resetTheme')
        ->assertHasNoErrors();

    $this->getJson('/api/v1/customer/app/config')
        ->assertOk()
        ->assertJsonPath('data.theme', null);
});

test('admin without branding manage permission cannot publish or reset theme', function (): void {
    $viewer = createBrandingAdmin([AdminPermissions::BRANDING_VIEW]);

    Livewire::actingAs($viewer, 'admin')
        ->test('pages::admin.settings.branding')
        ->call('publishTheme')
        ->assertForbidden();

    Livewire::actingAs($viewer, 'admin')
        ->test('pages::admin.settings.branding')
        ->call('resetTheme')
        ->assertForbidden();
});

test('contrast check reports when the accent is too faint on the header without blocking publish', function (): void {
    $service = app(AppThemeService::class);

    $green = $service->checkContrast('#15803D', '#BEF264');
    expect($green['passes'])->toBeTrue()
        ->and($green['accentOnHeader'])->toBeFalse()
        ->and($green['accentOnPrimary'])->toBeLessThan(4.5);

    $purple = $service->checkContrast('#6C2BD9', '#C6F432');
    expect($purple['passes'])->toBeTrue()
        ->and($purple['accentOnHeader'])->toBeTrue();
});

describe('scheduled themes', function (): void {
    beforeEach(function (): void {
        CarbonImmutable::setTestNow('2026-10-25 06:00:00');
    });

    afterEach(function (): void {
        CarbonImmutable::setTestNow();
    });

    test('a scheduled theme is served inside its dates and the normal theme outside them', function (): void {
        $service = app(AppThemeService::class);
        $normal = $service->publish('#15803D', '#BEF264', 'gradient');
        $festive = $service->schedule('#C2410C', '#FDE047', 'pattern', now()->subDay(), now()->addDays(10));

        $this->getJson('/api/v1/customer/app/config')->assertOk()
            ->assertJsonPath('data.theme.version', $festive->version)
            ->assertJsonPath('data.theme.colors.primary.DEFAULT', '#C2410C')
            ->assertJsonPath('data.theme.headerStyle', 'pattern');

        CarbonImmutable::setTestNow(now()->addDays(11));
        $this->getJson('/api/v1/customer/app/config')->assertOk()
            ->assertJsonPath('data.theme.version', $normal->version)
            ->assertJsonPath('data.theme.colors.primary.DEFAULT', '#15803D');

        expect($festive->version)->not->toBe($normal->version);
    });

    test('a future schedule waits, then switches the app on its start date', function (): void {
        $service = app(AppThemeService::class);
        $festive = $service->schedule('#C2410C', '#FDE047', 'pattern', now()->addDays(2), now()->addDays(5));

        $this->getJson('/api/v1/customer/app/config')->assertJsonPath('data.theme', null);

        CarbonImmutable::setTestNow(now()->addDays(2));
        $this->getJson('/api/v1/customer/app/config')->assertJsonPath('data.theme.version', $festive->version);
    });

    test('overlapping schedules, past ranges and low contrast are refused', function (): void {
        $service = app(AppThemeService::class);
        $service->schedule('#C2410C', '#FDE047', 'pattern', now()->addDay(), now()->addDays(5));

        expect(fn () => $service->schedule('#15803D', '#BEF264', 'solid', now()->addDays(4), now()->addDays(8)))
            ->toThrow(InvalidArgumentException::class, 'Another scheduled theme')
            ->and(fn () => $service->schedule('#15803D', '#BEF264', 'solid', now()->subDays(3), now()->subDay()))
            ->toThrow(InvalidArgumentException::class)
            ->and(fn () => $service->schedule('#22C55E', '#FFFFFF', 'solid', now()->addDays(6), now()->addDays(8)))
            ->toThrow(InvalidArgumentException::class);

        // Back-to-back is fine.
        expect($service->schedule('#15803D', '#BEF264', 'solid', now()->addDays(5), now()->addDays(8))->id)->toBeInt();
    });

    test('publishing and resetting the normal theme leave schedules alone', function (): void {
        $service = app(AppThemeService::class);
        $festive = $service->schedule('#C2410C', '#FDE047', 'pattern', now()->addDay(), now()->addDays(5));

        $service->publish('#15803D', '#BEF264', 'gradient');
        $service->resetToDefault();

        expect(AppTheme::query()->find($festive->id))->not->toBeNull()
            ->and($service->activeTheme())->toBeNull()
            ->and($service->scheduledThemes()->pluck('id')->all())->toBe([$festive->id]);
    });

    test('admin schedules a theme in IST from the Appearance tab and can delete it', function (): void {
        $admin = createBrandingAdmin([AdminPermissions::BRANDING_VIEW, AdminPermissions::BRANDING_MANAGE]);

        Livewire::actingAs($admin, 'admin')
            ->test('pages::admin.settings.branding')
            ->set('activeTab', 'appearance')
            ->call('applyPreset', 'festive')
            ->set('schedule_starts_at', '2026-10-26T00:00')
            ->set('schedule_ends_at', '2026-11-05T23:59')
            ->call('scheduleTheme')
            ->assertHasNoErrors()
            ->assertSee('Upcoming');

        $theme = AppTheme::query()->whereNotNull('starts_at')->sole();
        expect($theme->starts_at->utc()->format('Y-m-d H:i'))->toBe('2026-10-25 18:30')
            ->and($theme->is_active)->toBeFalse();

        Livewire::actingAs($admin, 'admin')
            ->test('pages::admin.settings.branding')
            ->call('deleteSchedule', $theme->id);
        expect(AppTheme::query()->count())->toBe(0);

        $viewer = createBrandingAdmin([AdminPermissions::BRANDING_VIEW]);
        Livewire::actingAs($viewer, 'admin')
            ->test('pages::admin.settings.branding')
            ->set('schedule_starts_at', '2026-10-26T00:00')
            ->set('schedule_ends_at', '2026-11-05T23:59')
            ->call('scheduleTheme')
            ->assertForbidden();
    });
});
