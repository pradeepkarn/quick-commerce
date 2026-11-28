# Continue with Google

Customers can sign up and log in with their Google account. The button sits under the mobile number form on
**Log in** and **Sign up**, and appears only once the keys below are set.

## How it behaves

- A Google account signs into the customer it was linked to before (even if their Gmail address changed since).
- Otherwise it signs into the customer with the same **verified** email and links the Google account to it.
- An account whose email was never verified is **not** linked: whoever registered it may know its password. The
  customer is asked to log in with that password and verify the email first, or use their mobile number.
- Otherwise a new customer is created with Google's name and email, already verified.
- Google accounts without a verified email, deactivated customers and cancelled sign-ins go back to the login page
  with a message. Customers with two-factor authentication still get its challenge.

Google does not share phone numbers; checkout asks for one with the delivery address.

## Setting it up (once per domain)

1. In [Google Cloud Console](https://console.cloud.google.com/), create a project (free).
2. **APIs & Services → OAuth consent screen**: External; app name (e.g. Khilauna), support email, logo, and links
   to your home page and Privacy Policy page. Scopes: only the defaults (`openid`, `email`, `profile`).
3. **APIs & Services → Credentials → Create credentials → OAuth client ID**: Web application.
   - Authorised JavaScript origin: `https://khilauna.com`
   - Authorised redirect URI: `https://khilauna.com/auth/google/callback`
   - For staging, add `https://staging.khilauna.com` and `https://staging.khilauna.com/auth/google/callback` too
     (or create a separate client).
4. Put the client ID and secret in `.env`:
   ```
   GOOGLE_CLIENT_ID=....apps.googleusercontent.com
   GOOGLE_CLIENT_SECRET=...
   ```
5. `php artisan optimize`.

While the consent screen is in "Testing", only test users you add can sign in; publish it to open it to everyone.
