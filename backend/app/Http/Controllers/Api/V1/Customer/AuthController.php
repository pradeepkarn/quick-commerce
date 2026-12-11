<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Accounts\Exceptions\AccountDeletionBlocked;
use App\Accounts\Services\AccountDeletionService;
use App\Accounts\Services\EmailCodeService;
use App\Accounts\Services\GoogleIdTokenVerifier;
use App\Accounts\Services\SellerApplyHandoff;
use App\Http\Controllers\Controller;
use App\Models\CustomerApiToken;
use App\Models\User;
use App\Orders\Services\CartService;
use App\PhoneAuth\Exceptions\OtpThrottledException;
use App\PhoneAuth\Services\PhoneOtpService;
use App\Services\CustomerApiTokenService;
use App\Stores\Access\SellerAccessResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;

class AuthController extends Controller
{
    public function sendOtp(Request $request, PhoneOtpService $otp): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'phone' => ['required', 'string', 'max:30'],
        ]);

        if ($validator->fails()) {
            return $this->validationError($validator->errors()->toArray());
        }

        $phone = PhoneOtpService::normalize($request->string('phone')->toString());
        if (! $phone) {
            return $this->validationError(['phone' => ['Enter a valid Indian mobile number.']]);
        }

        if (! $otp->enabled()) {
            return $this->error(403, 'forbidden', 'Phone sign-in is not enabled on this server yet.');
        }

        try {
            $otp->send($phone, $request->ip());
        } catch (OtpThrottledException $exception) {
            return response()->json([
                'error' => [
                    'code' => 'otp_throttled',
                    'message' => $exception->getMessage(),
                    'retryAfterSec' => $exception->retryAfterSeconds,
                ],
            ], 429);
        } catch (RuntimeException $exception) {
            return $this->error(503, 'server_error', $exception->getMessage());
        }

        $requestId = Str::random(48);
        $ttl = (int) config('sms.otp_ttl_minutes', 5);
        Cache::put($this->otpRequestKey($requestId), $phone, now()->addMinutes($ttl));

        return response()->json([
            'data' => [
                'requestId' => $requestId,
                'otpLength' => (int) config('sms.otp_length', 6),
                'expiresInSec' => $ttl * 60,
                'resendInSec' => (int) config('sms.resend_after_seconds', 30),
            ],
        ]);
    }

    public function verifyOtp(Request $request, PhoneOtpService $otp, CustomerApiTokenService $tokens): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'phone' => ['required', 'string', 'max:30'],
            'requestId' => ['required', 'string', 'max:100'],
            'otp' => ['required', 'string', 'digits:'.(int) config('sms.otp_length', 6)],
            'deviceName' => ['required', 'string', 'min:1', 'max:100'],
            'app' => ['sometimes', 'string', Rule::in(CustomerApiToken::APPS)],
        ]);

        if ($validator->fails()) {
            return $this->validationError($validator->errors()->toArray());
        }

        // The API signed into decides the token's app (/api/v1/seller/... gives a seller token); "app" in the body,
        // if sent, must agree
        $app = (string) $request->attributes->get('api_app', CustomerApiToken::APP_CUSTOMER);
        if ($request->filled('app') && $request->string('app')->toString() !== $app) {
            return $this->validationError(['app' => ["Sign in to the {$request->string('app')} app through its own API."]]);
        }
        $phone = PhoneOtpService::normalize($request->string('phone')->toString());
        if (! $phone) {
            return $this->validationError(['phone' => ['Enter a valid Indian mobile number.']]);
        }

        if (! $otp->enabled()) {
            return $this->error(403, 'forbidden', 'Phone sign-in is not enabled on this server yet.');
        }

        $requestId = $request->string('requestId')->toString();
        $requestKey = $this->otpRequestKey($requestId);
        if (Cache::get($requestKey) !== $phone) {
            return $this->error(410, 'otp_expired', 'Please request a new code.');
        }

        if (! $otp->verify($phone, $request->string('otp')->toString())) {
            $expired = ! $otp->hasPendingCode($phone);

            return $this->error($expired ? 410 : 422, $expired ? 'otp_expired' : 'otp_invalid', $expired
                ? 'This code has expired. Request a new one.'
                : 'Wrong code. Please check and try again.');
        }

        Cache::forget($requestKey);
        $user = User::query()->where('phone', $phone)->first();
        $isNewUser = $user === null;

        if ($user && ! $user->is_active) {
            return $this->error(403, 'forbidden', 'This account is not available. Contact support for help.');
        }

        if ($user?->two_factor_confirmed_at) {
            return $this->error(403, 'forbidden', 'This account needs an additional verification step that is not available in the app yet.');
        }

        if ($app === CustomerApiToken::APP_SELLER && (! $user || ! app(SellerAccessResolver::class)->canSignIn($user))) {
            return $this->error(403, 'forbidden', 'Seller access is for sellers and their store staff. Apply to sell on the website first.');
        }

        if ($app === CustomerApiToken::APP_RIDER && (! $user || ! $user->isRider())) {
            return $this->error(403, 'forbidden', 'Rider access is only available for active riders.');
        }

        $token = DB::transaction(function () use ($phone, $request, $tokens, $app, &$user) {
            if (! $user) {
                $user = User::create([
                    'name' => null,
                    'email' => null,
                    'phone' => $phone,
                    'password' => Str::random(64),
                ]);
            }

            if (! $user->phone_verified_at) {
                $user->forceFill(['phone_verified_at' => now()])->save();
            }

            return $tokens->issue($user, $request->string('deviceName')->toString(), $app);
        });

        // Items added as a guest on this device stay in the cart after signing in
        if ($app === CustomerApiToken::APP_CUSTOMER) {
            app(CartService::class)->mergeGuestCarts((string) $request->header('X-Device-Id'), $user);
        }

        return response()->json([
            'data' => [
                'token' => $token['plain'],
                'user' => $this->userPayload($user),
                'isNewUser' => $isNewUser,
            ],
        ]);
    }

    /**
     * Customer app: email a one-time sign-in code (POST /auth/email/send). Same shape as the phone code.
     */
    public function sendEmailCode(Request $request, EmailCodeService $codes): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'email' => ['required', 'string', 'max:254'],
        ]);

        if ($validator->fails()) {
            return $this->validationError($validator->errors()->toArray());
        }

        $email = EmailCodeService::normalize($request->string('email')->toString());
        if (! $email) {
            return $this->validationError(['email' => ['Enter a valid email address.']]);
        }

        if (! $codes->enabled()) {
            return $this->error(403, 'forbidden', 'Email sign-in is not enabled on this server yet.');
        }

        try {
            $codes->send($email, $request->ip());
        } catch (OtpThrottledException $exception) {
            return response()->json([
                'error' => [
                    'code' => 'otp_throttled',
                    'message' => $exception->getMessage(),
                    'retryAfterSec' => $exception->retryAfterSeconds,
                ],
            ], 429);
        } catch (RuntimeException $exception) {
            return $this->error(503, 'server_error', $exception->getMessage());
        }

        $requestId = Str::random(48);
        Cache::put($this->emailRequestKey($requestId), $email, now()->addMinutes(EmailCodeService::TTL_MINUTES));

        return response()->json([
            'data' => [
                'requestId' => $requestId,
                'otpLength' => EmailCodeService::LENGTH,
                'expiresInSec' => EmailCodeService::TTL_MINUTES * 60,
                'resendInSec' => EmailCodeService::RESEND_AFTER_SECONDS,
            ],
        ]);
    }

    /**
     * Customer app: sign in with the emailed code (POST /auth/email/verify). Finds the account whose confirmed email
     * this is, or creates one; the guest cart on this device moves to it.
     */
    public function verifyEmailCode(Request $request, EmailCodeService $codes, CustomerApiTokenService $tokens): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'email' => ['required', 'string', 'max:254'],
            'requestId' => ['required', 'string', 'max:100'],
            'otp' => ['required', 'string', 'digits:'.EmailCodeService::LENGTH],
            'deviceName' => ['required', 'string', 'min:1', 'max:100'],
        ]);

        if ($validator->fails()) {
            return $this->validationError($validator->errors()->toArray());
        }

        $email = EmailCodeService::normalize($request->string('email')->toString());
        if (! $email) {
            return $this->validationError(['email' => ['Enter a valid email address.']]);
        }

        $requestKey = $this->emailRequestKey($request->string('requestId')->toString());
        if (Cache::get($requestKey) !== $email) {
            return $this->error(410, 'otp_expired', 'Please request a new code.');
        }

        if (! $codes->verify($email, $request->string('otp')->toString())) {
            $expired = ! $codes->hasPendingCode($email);

            return $this->error($expired ? 410 : 422, $expired ? 'otp_expired' : 'otp_invalid', $expired
                ? 'This code has expired. Request a new one.'
                : 'Wrong code. Please check and try again.');
        }

        Cache::forget($requestKey);
        $user = $this->userWithEmail($email);
        if ($user && ! $user->email_verified_at) {
            return $this->unconfirmedEmailError();
        }

        return $this->signInByEmail($request, $tokens, $user, $email);
    }

    /**
     * "Sign in with Google" (POST /auth/google) with the ID token from Google on the phone. Finds the account linked to
     * that Google account, else the one whose confirmed email matches. The customer API creates an account when there
     * is none; the seller API (POST /api/v1/seller/auth/google) only signs in existing sellers and their store staff.
     */
    public function googleSignIn(Request $request, GoogleIdTokenVerifier $google, CustomerApiTokenService $tokens): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'idToken' => ['required', 'string', 'max:4096'],
            'deviceName' => ['required', 'string', 'min:1', 'max:100'],
        ]);

        if ($validator->fails()) {
            return $this->validationError($validator->errors()->toArray());
        }

        if (! $google->enabled()) {
            return $this->error(403, 'forbidden', 'Google sign-in is not enabled on this server yet.');
        }

        $app = (string) $request->attributes->get('api_app', CustomerApiToken::APP_CUSTOMER);
        if (! in_array($app, [CustomerApiToken::APP_CUSTOMER, CustomerApiToken::APP_SELLER], true)) {
            return $this->error(403, 'forbidden', 'Google sign-in is not available in this app.');
        }

        $account = $google->verify($request->string('idToken')->toString());
        if (! $account) {
            return $this->error(401, 'unauthenticated', 'Google sign-in did not work. Please try again.');
        }

        $user = User::query()->where('google_id', $account['sub'])->first();
        if (! $user) {
            $user = $this->userWithEmail($account['email']);
            if ($user && ! $user->email_verified_at) {
                return $this->unconfirmedEmailError();
            }
            if ($user?->google_id) {
                // The email's account is already linked to a different Google account
                return $this->error(403, 'forbidden', 'This email is linked to another Google account. Sign in with that account or your mobile number.');
            }
        }

        if ($app === CustomerApiToken::APP_SELLER && (! $user || ! app(SellerAccessResolver::class)->canSignIn($user))) {
            return $this->error(403, 'forbidden', 'No seller account uses this Google email. Sign in with your seller email and password, or apply to sell on the website first.');
        }

        return $this->signInByEmail($request, $tokens, $user, $account['email'], $account['sub'], $account['name'], $app);
    }

    /**
     * Customer app: "Sell on WaahShop" (POST /me/seller-apply-link). A one-time link to the seller application on the
     * website, signed in as this same account.
     */
    public function sellerApplyLink(Request $request, SellerApplyHandoff $handoff): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->two_factor_confirmed_at) {
            return $this->error(403, 'forbidden', 'This account uses two-step sign-in. Sign in on the website to apply.');
        }

        return response()->json([
            'data' => [
                'url' => $handoff->linkFor($user),
                'expiresInSec' => SellerApplyHandoff::TTL_MINUTES * 60,
            ],
        ]);
    }

    /**
     * Shared end of email and Google sign-in: the same account checks as phone sign-in, then a token for the app (a new
     * account only ever for the customer app: the seller API passes an existing seller).
     */
    private function signInByEmail(Request $request, CustomerApiTokenService $tokens, ?User $user, string $email, ?string $googleId = null, ?string $name = null, string $app = CustomerApiToken::APP_CUSTOMER): JsonResponse
    {
        if ($user && ! $user->is_active) {
            return $this->error(403, 'forbidden', 'This account is not available. Contact support for help.');
        }

        if ($user?->two_factor_confirmed_at) {
            return $this->error(403, 'forbidden', 'This account needs an additional verification step that is not available in the app yet.');
        }

        $isNewUser = $user === null;
        $token = DB::transaction(function () use ($request, $tokens, $email, $googleId, $name, $app, &$user) {
            if (! $user) {
                $user = User::create([
                    'name' => $name,
                    'email' => $email,
                    'phone' => null,
                    'password' => Str::random(64),
                ]);
                $user->forceFill(['email_verified_at' => now()])->save();
            }

            $changes = array_filter([
                'google_id' => $googleId && ! $user->google_id ? $googleId : null,
                'name' => $name && ! $user->name ? $name : null,
            ]);
            if ($changes !== []) {
                $user->forceFill($changes)->save();
            }

            return $tokens->issue($user, $request->string('deviceName')->toString(), $app);
        });

        // Items added as a guest on this device stay in the cart after signing in
        if ($app === CustomerApiToken::APP_CUSTOMER) {
            app(CartService::class)->mergeGuestCarts((string) $request->header('X-Device-Id'), $user);
        }

        return response()->json([
            'data' => [
                'token' => $token['plain'],
                'user' => $this->userPayload($user),
                'isNewUser' => $isNewUser,
            ],
        ]);
    }

    private function userWithEmail(string $email): ?User
    {
        return User::query()->whereRaw('lower(email) = ?', [$email])->first();
    }

    /**
     * Someone typed this email into an account without confirming it. Signing in by email must not open that account,
     * and a second account cannot take the same email.
     */
    private function unconfirmedEmailError(): JsonResponse
    {
        return $this->error(403, 'forbidden', 'This email is on an account that has not confirmed it. Sign in with your mobile number instead.');
    }

    /**
     * Seller app only (POST /api/v1/seller/auth/login): sign in with the email and password used on the seller
     * website, so sellers need no SMS. Same rules as the OTP sign-in: active account, no website two-factor,
     * and an owner, applicant or store staff member.
     */
    public function passwordLogin(Request $request, CustomerApiTokenService $tokens): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'email' => ['required', 'string', 'email', 'max:254'],
            'password' => ['required', 'string', 'max:200'],
            'deviceName' => ['required', 'string', 'min:1', 'max:100'],
        ]);

        if ($validator->fails()) {
            return $this->validationError($validator->errors()->toArray());
        }

        $email = Str::lower(trim($request->string('email')->toString()));
        $limiterKey = 'seller-app-login:'.$email.'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($limiterKey, 5)) {
            $seconds = RateLimiter::availableIn($limiterKey);

            return response()->json([
                'error' => [
                    'code' => 'rate_limited',
                    'message' => "Too many attempts. Try again in {$seconds} seconds.",
                    'retryAfterSec' => $seconds,
                ],
            ], 429);
        }

        $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();
        if (! $user || ! Hash::check($request->string('password')->toString(), (string) $user->password)) {
            RateLimiter::hit($limiterKey, 60);

            return $this->validationError(['email' => ['Wrong email or password.']]);
        }

        RateLimiter::clear($limiterKey);

        if (! $user->is_active) {
            return $this->error(403, 'forbidden', 'This account is not available. Contact support for help.');
        }

        if ($user->two_factor_confirmed_at) {
            return $this->error(403, 'forbidden', 'This account uses two-factor sign-in on the website. Sign in with your mobile number instead.');
        }

        if (! app(SellerAccessResolver::class)->canSignIn($user)) {
            return $this->error(403, 'forbidden', 'Seller access is for sellers and their store staff. Apply to sell on the website first.');
        }

        $token = $tokens->issue($user, $request->string('deviceName')->toString(), CustomerApiToken::APP_SELLER);

        return response()->json([
            'data' => [
                'token' => $token['plain'],
                'user' => $this->userPayload($user),
                'isNewUser' => false,
            ],
        ]);
    }

    public function logout(Request $request): Response
    {
        $token = $request->attributes->get('customer_api_token');
        if ($token instanceof CustomerApiToken) {
            $token->delete();
        }

        return response()->noContent();
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json(['data' => $this->userPayload($user)]);
    }

    public function updateMe(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validator = Validator::make($request->all(), [
            'name' => ['sometimes', 'required', 'string', 'min:1', 'max:100'],
            'email' => ['sometimes', 'nullable', 'string', 'email', 'max:254', Rule::unique('users', 'email')->ignore($user->id)],
        ]);

        if ($validator->fails()) {
            return $this->validationError($validator->errors()->toArray());
        }

        $data = $validator->validated();
        if (array_key_exists('email', $data) && $data['email'] !== $user->email) {
            $user->email_verified_at = null;
        }
        $user->fill($data)->save();

        return response()->json(['data' => $this->userPayload($user->refresh())]);
    }

    /**
     * Deletes the account (or, while self-deletion is off, asks support to). Signs out on deletion.
     */
    public function destroyMe(Request $request, AccountDeletionService $deletion): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        try {
            if (! $deletion->selfDeleteEnabled()) {
                $ticketNumber = $deletion->request($user);

                return response()->json(['data' => [
                    'status' => 'requested',
                    'message' => 'We have your request ('.$ticketNumber.'). Our team will delete your account and let you know.',
                ]], 202);
            }

            $deletion->delete($user);
        } catch (AccountDeletionBlocked $e) {
            return $this->error(409, 'account_delete_blocked', $e->getMessage());
        }

        return response()->json(['data' => ['status' => 'deleted', 'message' => 'Your account has been deleted.']]);
    }

    /** @param array<string, array<int, string>> $fields */
    private function validationError(array $fields): JsonResponse
    {
        return response()->json([
            'error' => [
                'code' => 'validation_failed',
                'message' => 'Please check the highlighted fields.',
                'fields' => $fields,
            ],
        ], 422);
    }

    private function error(int $status, string $code, string $message): JsonResponse
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message]], $status);
    }

    private function emailRequestKey(string $requestId): string
    {
        return 'customer-api:email-request:'.hash('sha256', $requestId);
    }

    private function otpRequestKey(string $requestId): string
    {
        return 'customer-api:otp-request:'.hash('sha256', $requestId);
    }

    /** @return array{id: string, phone: string, name: string|null, email: string|null, createdAt: string, isSeller: bool, seller: array{id: string, storeName: string}|null, isRider: bool} */
    private function userPayload(User $user): array
    {
        $user->loadMissing(['sellerProfile', 'riderProfile']);
        // Can use the seller app: an approved owner, or staff in a store of an approved merchant
        $isSeller = app(SellerAccessResolver::class)->admissible($user);

        return [
            'id' => (string) $user->getKey(),
            'phone' => $user->phone,
            'name' => $user->name,
            'email' => $user->email,
            'createdAt' => $user->created_at->toISOString(),
            'isSeller' => $isSeller,
            'seller' => $user->isSeller() && $user->sellerProfile
                ? [
                    'id' => (string) $user->sellerProfile->id,
                    'storeName' => (string) $user->sellerProfile->store_name,
                ]
                : null,
            'isRider' => $user->isRider(),
        ];
    }
}
