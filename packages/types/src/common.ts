/**
 * Shared rules for every Sprynt API call (spec: docs/prompts/customer-api-contract.md).
 *
 * - Base URL: `{API_URL}/api/v1`, JSON in and out, keys in camelCase.
 * - Money is always whole paise (₹1 = 100 paise). Never decimals.
 * - Ids are strings. Orders use ULIDs (26 characters).
 * - Times are ISO 8601 in UTC (`2026-11-28T10:15:00Z`); apps show them in India time.
 */

/** Whole paise. `14900` means ₹149. */
export type Paise = number;

/** ISO 8601 date-time in UTC. */
export type IsoDateTime = string;

/** A string id. */
export type Id = string;

/** A 26-character ULID (orders, payments). */
export type Ulid = string;

export interface LatLng {
  lat: number;
  lng: number;
}

export interface Image {
  url: string;
  /** Small square version for lists and the cart. */
  thumbUrl: string;
  width?: number;
  height?: number;
  alt?: string;
}

/** A list that loads more by cursor. Send `cursor` back to get the next page; `null` means the end. */
export interface Page<T> {
  data: T[];
  nextCursor: string | null;
}

/** A successful response with one object. */
export interface Ok<T> {
  data: T;
}

/** Error codes the apps react to. Anything else is shown as `message`. */
export type ErrorCode =
  | 'unauthenticated' // 401: token missing or expired, go to login
  | 'forbidden' // 403
  | 'not_found' // 404
  | 'validation_failed' // 422: see `fields`
  | 'otp_invalid'
  | 'otp_expired'
  | 'otp_throttled' // see `retryAfterSec`
  | 'not_serviceable' // address outside every store's delivery area
  | 'store_closed'
  | 'cart_changed' // prices, stock or fees changed since the cart was shown: reload the cart
  | 'out_of_stock'
  | 'qty_limit' // more than the per-order limit
  | 'coupon_invalid'
  | 'payment_failed'
  | 'order_not_cancellable'
  | 'maps_unavailable' // 503: address lookups are down or not set up; let the customer type the address
  | 'plan_limit' // 422: over the merchant's plan (stores, products, staff, riders); show `message`
  | 'account_delete_blocked' // 409: open orders or a refund still owed, see `message`
  | 'app_update_required' // 426: app version below `minVersion`
  | 'photo_read_off' // 503: Snap to add is switched off; fill the form by hand
  | 'photo_read_limit' // 429: today's photo reads are used up
  | 'photo_read_failed' // 422: the photos could not be read; show `message`
  | 'barcode_exists' // 409: Snap to add found the barcode in the catalogue
  | 'rate_limited' // 429
  | 'wrong_mode' // client-side: the request belongs to the inactive app mode
  | 'aborted' // client-side: an in-flight request was explicitly cancelled
  | 'server_error'; // 500

/** Every error response: HTTP status 4xx/5xx with this body. */
export interface ApiError {
  error: {
    code: ErrorCode;
    /** Short text the app may show as it is. */
    message: string;
    /** For `validation_failed`: field name → messages. */
    fields?: Record<string, string[]>;
    retryAfterSec?: number;
  };
}

/**
 * Headers the customer app sends.
 * - `Authorization: Bearer <token>` once signed in
 * - `X-Store-Id` on catalogue, home, search and cart calls (from the serviceability check)
 * - `X-Device-Id` on every call: a random id made on first launch, kept on the phone. Signed out, it keys the guest cart
 * - `X-App-Version`, `X-Platform` on every call
 */
export interface ClientHeaders {
  Authorization?: `Bearer ${string}`;
  'X-Store-Id'?: Id;
  'X-Device-Id': string;
  'X-App-Version': string;
  'X-Platform': 'ios' | 'android';
}
