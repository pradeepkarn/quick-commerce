import type { Id, IsoDateTime } from './common';

/** Indian mobile number as 10 digits, no +91 (e.g. `9876543210`). */
export type Phone = string;

export type AppName = 'customer' | 'seller' | 'rider';

// POST /auth/otp/send
export interface SendOtpRequest {
  phone: Phone;
}
export interface SendOtpResponse {
  requestId: string;
  /** Digits in the code (4 or 6). */
  otpLength: number;
  expiresInSec: number;
  /** Wait this long before "Resend" is allowed. */
  resendInSec: number;
}

// POST /auth/otp/verify
export interface VerifyOtpRequest {
  phone: Phone;
  requestId: string;
  otp: string;
  /** Shown in "signed in devices" later, e.g. "Pixel 8". */
  deviceName: string;
  /** Which app is requesting the token (defaults to "customer" on the server). */
  app?: AppName;
}
export interface VerifyOtpResponse {
  token: string;
  user: User;
  /** True on first sign-in: the app asks for a name next. */
  isNewUser: boolean;
}

// POST /auth/email/send (customer app): email a one-time code. Answers with SendOtpResponse.
export interface SendEmailCodeRequest {
  email: string;
}

// POST /auth/email/verify (customer app): sign in with the emailed code. Answers with VerifyOtpResponse.
export interface VerifyEmailCodeRequest {
  email: string;
  requestId: string;
  otp: string;
  /** Shown in "signed in devices" later, e.g. "Pixel 8". */
  deviceName: string;
}

// POST /auth/google (customer app): sign in with the ID token from "Sign in with Google". Answers with VerifyOtpResponse.
export interface GoogleSignInRequest {
  idToken: string;
  /** Shown in "signed in devices" later, e.g. "Pixel 8". */
  deviceName: string;
}

// POST /auth/login (seller app only): the email and password from the seller website
export interface PasswordLoginRequest {
  email: string;
  password: string;
  /** Shown in "signed in devices" later, e.g. "Pixel 8". */
  deviceName: string;
}

export interface User {
  id: Id;
  /** Null for customers who signed up with email or Google and never added a mobile number. */
  phone: Phone | null;
  name: string | null;
  /** Null for customers who signed up by phone and never added an email. */
  email: string | null;
  createdAt: IsoDateTime;
  /** True only when this account has an approved SellerProfile. */
  isSeller?: boolean;
  seller?: { id: Id; storeName: string } | null;
  isRider?: boolean;
}

// PATCH /me
/** DELETE /me: `deleted` signs the app out; `requested` means support will delete it (self-deletion off). */
export interface DeleteAccountResponse {
  status: 'deleted' | 'requested';
  /** Short text to show the person. */
  message: string;
}

// POST /me/seller-apply-link (customer app): "Sell on WaahShop"
export interface SellerApplyLinkResponse {
  /** Opens the seller application on the website, signed in as this account. Works once. */
  url: string;
  expiresInSec: number;
}

export interface UpdateMeRequest {
  name?: string;
  email?: string | null;
}
