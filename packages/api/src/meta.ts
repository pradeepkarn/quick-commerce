import type { AppName, CustomerEndpointKey, CustomerEndpoints } from '@sprynt/types';

type Meta = { [K in CustomerEndpointKey]: { auth: CustomerEndpoints[K]['auth']; store: CustomerEndpoints[K]['store'] } };

/**
 * The contract's sign-in and store rules at runtime. The type forces one row per endpoint with exactly the values
 * in `endpoints.ts`, so this table can't drift from the contract.
 */
export const endpointMeta: Meta = {
  'GET /app/config': { auth: 'none', store: false },
  'POST /auth/otp/send': { auth: 'none', store: false },
  'POST /auth/otp/verify': { auth: 'none', store: false },
  'POST /auth/email/send': { auth: 'none', store: false },
  'POST /auth/email/verify': { auth: 'none', store: false },
  'POST /auth/google': { auth: 'none', store: false },
  'POST /auth/login': { auth: 'none', store: false },
  'POST /auth/logout': { auth: 'required', store: false },
  'GET /me': { auth: 'required', store: false },
  'PATCH /me': { auth: 'required', store: false },
  'DELETE /me': { auth: 'required', store: false },
  'POST /me/seller-apply-link': { auth: 'required', store: false },
  'GET /serviceability': { auth: 'none', store: false },
  'GET /stores/nearby': { auth: 'none', store: false },
  'GET /geo/reverse': { auth: 'none', store: false },
  'GET /geo/autocomplete': { auth: 'none', store: false },
  'GET /geo/place/{placeId}': { auth: 'none', store: false },
  'GET /home': { auth: 'optional', store: true },
  'GET /categories': { auth: 'none', store: true },
  'GET /categories/{id}/products': { auth: 'optional', store: true },
  'GET /collections/{id}': { auth: 'optional', store: true },
  'GET /products/{id}': { auth: 'optional', store: true },
  'GET /search': { auth: 'optional', store: true },
  'GET /search/suggest': { auth: 'optional', store: true },
  'GET /search/trending': { auth: 'none', store: true },
  'GET /cart': { auth: 'optional', store: true },
  'PUT /cart/items/{variantId}': { auth: 'optional', store: true },
  'DELETE /cart': { auth: 'optional', store: true },
  'GET /coupons': { auth: 'required', store: true },
  'POST /cart/coupon': { auth: 'required', store: true },
  'DELETE /cart/coupon': { auth: 'required', store: true },
  'PUT /cart/tip': { auth: 'required', store: true },
  'PUT /cart/address': { auth: 'required', store: true },
  'GET /addresses': { auth: 'required', store: false },
  'POST /addresses': { auth: 'required', store: false },
  'PATCH /addresses/{id}': { auth: 'required', store: false },
  'DELETE /addresses/{id}': { auth: 'required', store: false },
  'POST /orders': { auth: 'required', store: true },
  'POST /orders/{id}/payment/verify': { auth: 'required', store: false },
  'POST /orders/{id}/payment/retry': { auth: 'required', store: false },
  'GET /orders': { auth: 'required', store: false },
  'GET /orders/{id}': { auth: 'required', store: false },
  'GET /orders/{id}/tracking': { auth: 'required', store: false },
  'GET /orders/{id}/invoices': { auth: 'required', store: false },
  'POST /orders/{id}/cancel': { auth: 'required', store: false },
  'POST /orders/{id}/reorder': { auth: 'required', store: true },
  'POST /orders/{id}/rating': { auth: 'required', store: false },
  'GET /help/topics': { auth: 'required', store: false },
  'GET /tickets': { auth: 'required', store: false },
  'GET /tickets/{id}': { auth: 'required', store: false },
  'POST /tickets': { auth: 'required', store: false },
  'POST /tickets/{id}/messages': { auth: 'required', store: false },
  'POST /devices': { auth: 'required', store: false },
  'DELETE /devices/{token}': { auth: 'required', store: false },
  'GET /seller/stores': { auth: 'required', store: false },
  'GET /seller/stores/{storeId}/staff': { auth: 'required', store: false },
  'POST /seller/stores/{storeId}/staff': { auth: 'required', store: false },
  'DELETE /seller/stores/{storeId}/staff/{userId}': { auth: 'required', store: false },
  'GET /seller/onboarding': { auth: 'required', store: false },
  'GET /seller/dashboard': { auth: 'required', store: false },
  'GET /seller/orders': { auth: 'required', store: false },
  'POST /seller/orders/{id}/advance': { auth: 'required', store: false },
  'GET /seller/product-types': { auth: 'required', store: false },
  'GET /seller/products': { auth: 'required', store: false },
  'POST /seller/products': { auth: 'required', store: false },
  'GET /seller/products/{id}': { auth: 'required', store: false },
  'PATCH /seller/products/{id}': { auth: 'required', store: false },
  'GET /seller/products/barcode/{code}': { auth: 'required', store: false },
  'GET /seller/catalogue': { auth: 'required', store: false },
  'GET /seller/catalogue/reports': { auth: 'required', store: false },
  'POST /seller/catalogue/{productId}/reports': { auth: 'required', store: false },
  'GET /seller/products/read-photos': { auth: 'required', store: false },
  'POST /seller/products/read-photos': { auth: 'required', store: false },
  'POST /seller/listings': { auth: 'required', store: false },
  'PATCH /seller/listings/{id}': { auth: 'required', store: false },
  'POST /seller/listings/{id}/photos': { auth: 'required', store: false },
  'DELETE /seller/listings/{id}/photos/{photoId}': { auth: 'required', store: false },
  'GET /seller/riders': { auth: 'required', store: false },
  'POST /seller/riders': { auth: 'required', store: false },
  'DELETE /seller/riders/{riderId}': { auth: 'required', store: false },
  'GET /seller/payouts': { auth: 'required', store: false },
  'GET /seller/billing': { auth: 'required', store: false },
  'GET /rider/profile': { auth: 'required', store: false },
  'POST /rider/online': { auth: 'required', store: false },
  'POST /rider/location': { auth: 'required', store: false },
  'GET /rider/orders/available': { auth: 'required', store: false },
  'GET /rider/orders/active': { auth: 'required', store: false },
  'POST /rider/orders/{id}/accept': { auth: 'required', store: false },
  'POST /rider/orders/{id}/status': { auth: 'required', store: false },
};

/** `GET /products/{id}` → method "GET", path "/products/p1". Strips the app prefix for seller/rider mounts. */
export function splitKey(key: CustomerEndpointKey, params: Record<string, string> | undefined, app: AppName = 'customer'): { method: string; path: string } {
  const space = key.indexOf(' ');
  const method = key.slice(0, space);
  let path = key.slice(space + 1).replace(/\{(\w+)\}/g, (_, name: string) => {
    const value = params?.[name];
    if (value === undefined) throw new Error(`Missing path param "${name}" for ${key}`);
    return encodeURIComponent(value);
  });
  if (app !== 'customer' && path.startsWith(`/${app}/`)) {
    path = path.slice(app.length + 1);
  }
  return { method, path };
}
