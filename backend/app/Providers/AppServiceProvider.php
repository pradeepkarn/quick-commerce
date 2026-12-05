<?php

namespace App\Providers;

use App\Http\Middleware\AuthenticateAdminSession;
use App\Http\Middleware\EnsureAdminIsActive;
use App\Http\Middleware\EnsureAdminPasswordChanged;
use App\Http\Middleware\EnsureSellerCanFulfillOrders;
use App\Http\Middleware\EnsureSellerWebPermission;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\EnsureUserIsApprovedSeller;
use App\Http\Middleware\EnsureUserPasswordChanged;
use App\Models\Admin;
use App\Models\User;
use App\PhoneAuth\Contracts\SmsSender;
use App\PhoneAuth\Drivers\LogSmsSender;
use App\PhoneAuth\Drivers\Msg91SmsSender;
use App\PhoneAuth\Drivers\TwoFactorSmsSender;
use App\Stores\Access\SellerAccessResolver;
use App\Stores\Services\SellerStoreSelection;
use App\Stores\Tenancy\MerchantContext;
use App\Support\SeoData;
use Carbon\CarbonImmutable;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Livewire\Livewire;

use function Livewire\before;
use function Livewire\on;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        require_once __DIR__.'/../Support/helpers.php';

        // The owner's order alerts (docs/prompts/order-alerts.md, R3), registered here to keep bootstrap/providers.php
        // free for the multi-site branch

        // One per request, so the overrides a page looked up are not queried again

        // Login OTP delivery (config/sms.php). A provider without its keys falls back to the log, which keeps
        // mobile-number login hidden on production rather than failing at the first code.
        $this->app->bind(SmsSender::class, function () {
            $driver = config('sms.driver');
            $sender = match ($driver) {
                'msg91' => filled(config('sms.msg91.auth_key')) && filled(config('sms.msg91.template_id'))
                    ? new Msg91SmsSender((string) config('sms.msg91.auth_key'), (string) config('sms.msg91.template_id'))
                    : null,
                '2factor' => filled(config('sms.2factor.api_key'))
                    ? new TwoFactorSmsSender((string) config('sms.2factor.api_key'), (string) config('sms.2factor.template'))
                    : null,
                default => new LogSmsSender,
            };

            if ($sender === null) {
                Log::warning("SMS driver \"{$driver}\" is missing its keys in .env; login OTPs go to the log.");
            }

            return $sender ?? new LogSmsSender;
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();

        Blade::directive('datetime', function (string $expression): string {
            return "<?php echo \App\Support\DateFormatter::format({$expression}); ?>";
        });

        Blade::directive('date', function (string $expression): string {
            return "<?php echo \App\Support\DateFormatter::formatDate({$expression}); ?>";
        });

        Gate::before(function ($user, string $ability): ?bool {
            if ($user instanceof Admin && $user->isSuperAdmin()) {
                return true;
            }

            return null;
        });

        Livewire::addPersistentMiddleware([
            AuthenticateSession::class,
            AuthenticateAdminSession::class,
            EnsureAdminIsActive::class,
            EnsureAdminPasswordChanged::class,
            EnsureUserIsActive::class,
            EnsureUserPasswordChanged::class,
            EnsureUserIsApprovedSeller::class,
            EnsureSellerCanFulfillOrders::class,
            EnsureSellerWebPermission::class,
        ]);

        // Livewire verifies each component's snapshot before binding or hydrating it.
        before('snapshot-verified', function (array $snapshot): void {
            $request = request();
            $path = trim((string) data_get($snapshot, 'memo.path'), '/');
            MerchantContext::clear($request);
            $request->attributes->set('sellerInventorySnapshot', self::isSellerInventoryPath($path));
            if ($path === 'seller' || str_starts_with($path, 'seller/')) {
                $user = auth('web')->user();
                $snapshotUser = data_get($snapshot, 'memo.merchantUser');
                abort_if($snapshotUser === null, 419);
                abort_unless($user instanceof User && $user->id === $snapshotUser, 404);
                MerchantContext::setAccess($request, app(SellerAccessResolver::class)->resolveForSession($user, $request->session()));
                $merchantId = MerchantContext::id($request);
                if ($merchantId !== null && self::isSellerInventoryPath($path)) {
                    $storeId = app(SellerStoreSelection::class)->find($merchantId)?->id;
                    abort_unless(data_get($snapshot, 'memo.sellerStore') === $storeId, 409, 'The selected store changed. Reload this page.');
                }
            }
        });
        on('dehydrate', function ($component, $context): void {
            $request = request();
            if (MerchantContext::isSellerRequest($request)) {
                $context->addMemo('merchantUser', auth('web')->id());
                $merchantId = MerchantContext::id($request);
                if ($merchantId !== null && ($request->attributes->get('sellerInventorySnapshot') || self::isSellerInventoryPath($request->path()))) {
                    $context->addMemo('sellerStore', app(SellerStoreSelection::class)->find($merchantId)?->id);
                }
            }
        });

        // A page component's seo() becomes its layout's $seo. Livewire reads layout data only from the
        // page (parent-most) component, so child components that define seo() cannot override it.
        Livewire::listen('render', function (object $component, $view): void {
            // Head tags only render on full page loads, so skip the work on Livewire update requests.
            if (Livewire::isLivewireRequest() || ! method_exists($component, 'seo')) {
                return;
            }

            $seo = $component->seo();

            if ($seo instanceof SeoData || is_array($seo)) {
                $view->layoutData(['seo' => $seo]);
            }
        });
    }

    private static function isSellerInventoryPath(string $path): bool
    {
        return $path === 'seller/products' || str_starts_with($path, 'seller/products/') || $path === 'seller/orders';
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        // Customers and sellers: at least 6 characters (owner's choice, 2026-11-09). Admin staff use the stronger
        // App\Support\StaffPassword::rule().
        Password::defaults(fn (): Password => Password::min(6));
    }
}
