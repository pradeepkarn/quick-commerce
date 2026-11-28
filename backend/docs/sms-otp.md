# Mobile number login (OTP by SMS)

Customers can sign up and log in with a mobile number and a 6-digit code. **Log in** and **Sign up** then show a
**Mobile number | Email** switch, one form at a time (mobile first); `/login/mobile` is the stand-alone page. A new
number creates an account after a name; email is optional.

## Turning it on and off

It is **off** until you set this in `.env` (then `php artisan optimize`):

```
SMS_LOGIN_ENABLED=true
```

While it is off, Log in and Sign up show only the email form (and Google, if set up), and `/login/mobile` is a 404.

## How it behaves

- Codes are valid for 5 minutes, die after 5 wrong tries, and are stored hashed, never in plain text.
- One number can ask for a code every 30 seconds, at most 5 an hour. One IP address can ask for 15 an hour.
  (`config/sms.php`)
- Customers who turned on two-factor authentication still get its challenge after the code.
- Deactivated accounts are refused.
- A verified number counts as verified contact, so customers without an email can use the whole store. Order,
  refund and support emails are skipped for them.

## Local and staging: no SMS needed

With `SMS_LOGIN_ENABLED=true` and `SMS_DRIVER=log` (the default driver) the code is written to
`storage/logs/laravel-YYYY-MM-DD.log`:

```
local.INFO: Login OTP for 9876543210: 123456
```

On production (`APP_ENV=production`) the mobile login stays **hidden** while the driver is `log`, so customers are
never asked for a code that cannot arrive.

## Going live with a provider

Indian SMS needs **DLT registration** (TRAI): your business, a sender ID (e.g. `KHLNA`) and the OTP message
template must be approved on an operator's DLT portal (Jio, Airtel or Vi). Most providers help with this. Expect
roughly ₹5,900 one-time and 1–3 weeks.

A template that works with both providers: `Your Khilauna login code is {#var#}. It is valid for 5 minutes. Do not
share it with anyone.`

### MSG91

1. Create an OTP template in MSG91 linked to your DLT template; use `##OTP##` where the code goes.
2. In `.env`:
   ```
   SMS_LOGIN_ENABLED=true
   SMS_DRIVER=msg91
   MSG91_AUTH_KEY=your-auth-key
   MSG91_OTP_TEMPLATE_ID=your-template-id
   ```

### 2Factor.in

1. Register your DLT template with 2Factor and note its template name.
2. In `.env`:
   ```
   SMS_LOGIN_ENABLED=true
   SMS_DRIVER=2factor
   TWOFACTOR_API_KEY=your-api-key
   TWOFACTOR_OTP_TEMPLATE=your-template-name
   ```

Then run `php artisan optimize`. If a driver's keys are missing, codes go to the log and a warning is logged
(and on production the mobile login stays hidden).

Check the provider's current API documentation before going live; the request formats here are in
`app/PhoneAuth/Drivers/`.
