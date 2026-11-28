# Support sign-in (Super Admin signs in as a user, with their consent)

Owner's request, 2026-11-26: a Super Admin can sign in to a customer's, seller's or artisan's account to help them
(and to test, again and again), but only when **both**: a Super Admin put the account on the support allow-list, and
the person has switched on consent. Full access, nothing blocked (the sellers are the owner's own);
everything done is logged. Also: hide customer self-deletion until a request form exists.

## 1. The support allow-list (admin) and consent (the person): both needed

- **Allow-list:** on the admin customer, seller and artisan pages a Super Admin has **"Allow support sign-in for this
  account"**, off for everyone by default. It stays on until a Super Admin switches it off (which ends any open
  session there). Stored as `support_allowed_at` and `support_allowed_by_admin_id`; switching it is logged
  (`support_access.listed` / `support_access.unlisted`).
- **Consent** (below) is still needed for every account. Neither switch turns itself off.
- Nobody sees the consent switch (or anything about support sign-in) until a Super Admin has put their account on
  the allow-list; before that, switching consent is refused.

- A switch, off by default: **"Allow Khilauna support to sign in to my account"**.
  - Customers (and sellers, who are users too): Account Settings → Profile. Sellers also see it in Seller Settings.
  - Artisans: the Maker app's **Me** tab.
- On stays on until the person switches it off (no expiry). Switching it off ends any open support session at once.
- Below the switch: **"Last support sign-in: 26 Nov 2026, 4:10 pm"** when there has been one.
- Stored on the account: `support_allowed_at`, `support_allowed_by_admin_id` (the allow-list), `support_access_at` (when consent was given, null = off), `last_support_signin_at`,
  `last_support_admin_id`. The same five columns on `users` and `makers`.

## 2. Signing in as the person (as often as needed)

- Only an active **Super Admin** (`Admin::isSuperAdmin()`) sees the support card on the admin customer, seller and
  artisan pages. **"Sign in as this user"** shows only for accounts on the allow-list, and is disabled while the
  person's consent is off.
- Optional reason (up to 200 characters), e.g. "updating prices".
- Customers and sellers are signed in on the `web` guard (sellers land on the seller dashboard, customers on their
  dashboard); artisans on the `maker` guard (Maker home). The admin's own sign-in is untouched; if the browser was
  already signed in to a customer account, that sign-in comes back when the session ends.
- Full access: the Super Admin can do everything the person can.

## 3. During the session

- A red bar on every page of that side: **"Support session: signed in as {name} · End session"**.
- **End session** signs out of the person's account and returns to the admin page the session started from.
- The session ends by itself when: the account is taken off the allow-list, consent is switched off, the admin signs out of admin or stops being Super Admin,
  or after **2 hours without use** (config `admin.support_sign_in.idle_minutes`).

## 4. Log (admin activity log)

- `support_session.started`: admin, account (type and id), reason.
- `support_session.action`: each change made during the session — a form sent, or a Livewire action (button) —
  with the page, the component and the action names. Typing into fields is not logged (it is not a change until
  saved). No field values are logged.
- `support_session.ended`: how it ended (by the admin, consent off, idle, admin signed out) and how long it lasted.

## 5. Customer self-deletion hidden

- `config('app.account_self_delete')` (env `ACCOUNT_SELF_DELETE`, default **false**). While false the "Delete account"
  section is not shown and the delete action refuses, even if called directly.
- In its place: **"Want your account deleted? Contact support"**, linking to Help & Support (DPDP: people can ask).
  When the request form exists, this line points to it.
