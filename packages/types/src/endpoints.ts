/**
 * Every customer endpoint in one typed table. The real API client and the mock layer both implement this,
 * so switching `USE_MOCK` can't change what a screen receives.
 *
 * Key: "METHOD /path" with `{param}` placeholders, relative to `/api/v1/customer`.
 * `auth`: 'none' = open, 'optional' = works signed out (guest cart by device id), 'required' = Bearer token.
 * `store`: true = needs the `X-Store-Id` header.
 */
import type { Id, Ok, Page, Ulid } from './common';
import type { DeleteAccountResponse, GoogleSignInRequest, PasswordLoginRequest, SellerApplyLinkResponse, SendEmailCodeRequest, SendOtpRequest, SendOtpResponse, UpdateMeRequest, User, VerifyEmailCodeRequest, VerifyOtpRequest, VerifyOtpResponse } from './auth';
import type { NearbyStore, PlaceDetail, PlaceSuggestion, ReverseGeocodeResponse, ServiceabilityResponse } from './location';
import type { Category, ProductCard, ProductDetail, ProductListQuery, SearchSuggestResponse, TrendingSearchesResponse } from './catalog';
import type { CollectionHeader, HomeResponse } from './home';
import type { Address, AddressInput } from './address';
import type { ApplyCouponRequest, Cart, Coupon, SetCartAddressRequest, SetCartItemRequest, SetTipRequest } from './cart';
import type {
  CancelOrderRequest,
  Order,
  OrderInvoice,
  OrderSummary,
  PlaceOrderRequest,
  PlaceOrderResponse,
  RateOrderRequest,
  Tracking,
  VerifyPaymentRequest,
} from './order';
import type { CreateTicketRequest, HelpTopic, ReplyTicketRequest, Ticket } from './help';
import type { AppConfig, RegisterDeviceRequest } from './app';
import type { RiderOrder, RiderProfile } from './rider';
import type {
  AddSellerListingRequest,
  AddSellerRiderRequest,
  CreateSellerProductRequest,
  GrantSellerStaffRequest,
  SellerBarcodeLookupResponse,
  ReportCatalogueRequest,
  SellerCataloguePage,
  SellerCatalogueReport,
  SellerBilling,
  SellerDashboard,
  SellerListingItem,
  SellerOnboarding,
  SellerOrderSummary,
  SellerPackRead,
  SellerPhotoReadStatus,
  SellerPayouts,
  SellerProductDetail,
  SellerProductFilter,
  SellerProductType,
  SellerRider,
  SellerStaffMember,
  SellerStore,
  ReadPackPhotosForm,
  UpdateSellerListingRequest,
  UpdateSellerProductRequest,
} from './seller';

type Auth = 'none' | 'optional' | 'required';

interface Endpoint<Params, Query, Body, Res, A extends Auth, S extends boolean> {
  params: Params;
  query: Query;
  body: Body;
  response: Res;
  auth: A;
  store: S;
}

type None = undefined;
type Cursor = { cursor?: string };

export interface CustomerEndpoints {
  // App
  'GET /app/config': Endpoint<None, None, None, Ok<AppConfig>, 'none', false>;

  // Sign-in and profile
  'POST /auth/otp/send': Endpoint<None, None, SendOtpRequest, Ok<SendOtpResponse>, 'none', false>;
  'POST /auth/otp/verify': Endpoint<None, None, VerifyOtpRequest, Ok<VerifyOtpResponse>, 'none', false>;
  'POST /auth/email/send': Endpoint<None, None, SendEmailCodeRequest, Ok<SendOtpResponse>, 'none', false>; // customer API only; 429 otp_throttled
  'POST /auth/email/verify': Endpoint<None, None, VerifyEmailCodeRequest, Ok<VerifyOtpResponse>, 'none', false>; // customer API only; 403 when the email is unconfirmed on another account
  'POST /auth/google': Endpoint<None, None, GoogleSignInRequest, Ok<VerifyOtpResponse>, 'none', false>; // customer and seller APIs (seller: existing sellers and staff only); 401 bad token, 403 not set up or no seller account
  'POST /auth/login': Endpoint<None, None, PasswordLoginRequest, Ok<VerifyOtpResponse>, 'none', false>; // seller API only; 422 wrong email/password, 429 rate_limited
  'POST /auth/logout': Endpoint<None, None, None, None, 'required', false>;
  'GET /me': Endpoint<None, None, None, Ok<User>, 'required', false>;
  'PATCH /me': Endpoint<None, None, UpdateMeRequest, Ok<User>, 'required', false>;
  'DELETE /me': Endpoint<None, None, None, Ok<DeleteAccountResponse>, 'required', false>; // account deletion (store rule); 409 account_delete_blocked
  'POST /me/seller-apply-link': Endpoint<None, None, None, Ok<SellerApplyLinkResponse>, 'required', false>; // customer API; 403 two-step accounts

  // Location
  'GET /serviceability': Endpoint<None, { lat: number; lng: number }, None, Ok<ServiceabilityResponse>, 'none', false>;
  'GET /stores/nearby': Endpoint<None, { lat: number; lng: number }, None, Ok<NearbyStore[]>, 'none', false>;
  'GET /geo/reverse': Endpoint<None, { lat: number; lng: number }, None, Ok<ReverseGeocodeResponse>, 'none', false>;
  'GET /geo/autocomplete': Endpoint<None, { q: string; lat?: number; lng?: number }, None, Ok<PlaceSuggestion[]>, 'none', false>;
  'GET /geo/place/{placeId}': Endpoint<{ placeId: string }, None, None, Ok<PlaceDetail>, 'none', false>;

  // Browse
  'GET /home': Endpoint<None, None, None, Ok<HomeResponse>, 'optional', true>;
  'GET /categories': Endpoint<None, None, None, Ok<Category[]>, 'none', true>;
  'GET /categories/{id}/products': Endpoint<{ id: Id }, ProductListQuery, None, Page<ProductCard>, 'optional', true>;
  'GET /collections/{id}': Endpoint<{ id: Id }, Cursor, None, Page<ProductCard> & { header: CollectionHeader }, 'optional', true>;
  'GET /products/{id}': Endpoint<{ id: Id }, None, None, Ok<ProductDetail>, 'optional', true>;
  'GET /search': Endpoint<None, ProductListQuery & { q: string }, None, Page<ProductCard>, 'optional', true>;
  'GET /search/suggest': Endpoint<None, { q: string }, None, Ok<SearchSuggestResponse>, 'optional', true>;
  'GET /search/trending': Endpoint<None, None, None, Ok<TrendingSearchesResponse>, 'none', true>;

  // Cart (every call returns the whole cart)
  'GET /cart': Endpoint<None, None, None, Ok<Cart>, 'optional', true>;
  'PUT /cart/items/{variantId}': Endpoint<{ variantId: Id }, None, SetCartItemRequest, Ok<Cart>, 'optional', true>;
  'DELETE /cart': Endpoint<None, None, None, Ok<Cart>, 'optional', true>;
  'GET /coupons': Endpoint<None, None, None, Ok<Coupon[]>, 'required', true>;
  'POST /cart/coupon': Endpoint<None, None, ApplyCouponRequest, Ok<Cart>, 'required', true>;
  'DELETE /cart/coupon': Endpoint<None, None, None, Ok<Cart>, 'required', true>;
  'PUT /cart/tip': Endpoint<None, None, SetTipRequest, Ok<Cart>, 'required', true>;
  'PUT /cart/address': Endpoint<None, None, SetCartAddressRequest, Ok<Cart>, 'required', true>;

  // Addresses
  'GET /addresses': Endpoint<None, None, None, Ok<Address[]>, 'required', false>;
  'POST /addresses': Endpoint<None, None, AddressInput, Ok<Address>, 'required', false>;
  'PATCH /addresses/{id}': Endpoint<{ id: Id }, None, Partial<AddressInput>, Ok<Address>, 'required', false>;
  'DELETE /addresses/{id}': Endpoint<{ id: Id }, None, None, None, 'required', false>;

  // Orders and payment
  'POST /orders': Endpoint<None, None, PlaceOrderRequest, Ok<PlaceOrderResponse>, 'required', true>;
  'POST /orders/{id}/payment/verify': Endpoint<{ id: Ulid }, None, VerifyPaymentRequest, Ok<Order>, 'required', false>;
  'POST /orders/{id}/payment/retry': Endpoint<{ id: Ulid }, None, None, Ok<PlaceOrderResponse>, 'required', false>;
  'GET /orders': Endpoint<None, Cursor, None, Page<OrderSummary>, 'required', false>;
  'GET /orders/{id}': Endpoint<{ id: Ulid }, None, None, Ok<Order>, 'required', false>;
  'GET /orders/{id}/tracking': Endpoint<{ id: Ulid }, None, None, Ok<Tracking>, 'required', false>;
  'GET /orders/{id}/invoices': Endpoint<{ id: Ulid }, None, None, Ok<OrderInvoice[]>, 'required', false>;
  'POST /orders/{id}/cancel': Endpoint<{ id: Ulid }, None, CancelOrderRequest, Ok<Order>, 'required', false>;
  'POST /orders/{id}/reorder': Endpoint<{ id: Ulid }, None, None, Ok<Cart>, 'required', true>;
  'POST /orders/{id}/rating': Endpoint<{ id: Ulid }, None, RateOrderRequest, None, 'required', false>;

  // Help
  'GET /help/topics': Endpoint<None, { orderId?: Ulid }, None, Ok<HelpTopic[]>, 'required', false>;
  'GET /tickets': Endpoint<None, Cursor, None, Page<Ticket>, 'required', false>;
  'GET /tickets/{id}': Endpoint<{ id: Id }, None, None, Ok<Ticket>, 'required', false>;
  'POST /tickets': Endpoint<None, None, CreateTicketRequest, Ok<Ticket>, 'required', false>;
  'POST /tickets/{id}/messages': Endpoint<{ id: Id }, None, ReplyTicketRequest, Ok<Ticket>, 'required', false>;

  // Push
  'POST /devices': Endpoint<None, None, RegisterDeviceRequest, None, 'required', false>;
  'DELETE /devices/{token}': Endpoint<{ token: string }, None, None, None, 'required', false>;

  // Seller (only accessible when user.isSeller === true)
  'GET /seller/stores': Endpoint<None, None, None, Ok<SellerStore[]>, 'required', false>;
  'GET /seller/stores/{storeId}/staff': Endpoint<{ storeId: Id }, None, None, Ok<SellerStaffMember[]>, 'required', false>;
  'POST /seller/stores/{storeId}/staff': Endpoint<{ storeId: Id }, None, GrantSellerStaffRequest, Ok<SellerStaffMember>, 'required', false>;
  'DELETE /seller/stores/{storeId}/staff/{userId}': Endpoint<{ storeId: Id; userId: Id }, None, None, None, 'required', false>;
  'GET /seller/onboarding': Endpoint<None, None, None, Ok<SellerOnboarding>, 'required', false>;
  'GET /seller/dashboard': Endpoint<None, None, None, Ok<SellerDashboard>, 'required', false>;
  'GET /seller/orders': Endpoint<None, { status?: string }, None, Ok<SellerOrderSummary[]>, 'required', false>;
  'POST /seller/orders/{id}/advance': Endpoint<{ id: Id }, None, None, Ok<SellerOrderSummary>, 'required', false>;
  'GET /seller/product-types': Endpoint<None, None, None, Ok<SellerProductType[]>, 'required', false>;
  'GET /seller/products': Endpoint<None, { q?: string; filter?: SellerProductFilter; cursor?: string }, None, Page<SellerListingItem>, 'required', false>;
  'POST /seller/products': Endpoint<None, None, CreateSellerProductRequest | FormData, Ok<SellerListingItem>, 'required', false>;
  'GET /seller/products/{id}': Endpoint<{ id: Id }, None, None, Ok<SellerProductDetail>, 'required', false>;
  'PATCH /seller/products/{id}': Endpoint<{ id: Id }, None, UpdateSellerProductRequest | FormData, Ok<SellerProductDetail>, 'required', false>;
  'GET /seller/products/read-photos': Endpoint<None, None, None, Ok<SellerPhotoReadStatus>, 'required', false>;
  'POST /seller/products/read-photos': Endpoint<None, None, ReadPackPhotosForm, Ok<SellerPackRead>, 'required', false>;
  'GET /seller/products/barcode/{code}': Endpoint<{ code: string }, None, None, Ok<SellerBarcodeLookupResponse>, 'required', false>;
  'GET /seller/catalogue': Endpoint<None, { q?: string; brandId?: Id; categoryId?: Id; cursor?: string }, None, SellerCataloguePage, 'required', false>;
  'GET /seller/catalogue/reports': Endpoint<None, { cursor?: string }, None, Page<SellerCatalogueReport>, 'required', false>;
  'POST /seller/catalogue/{productId}/reports': Endpoint<{ productId: Id }, None, ReportCatalogueRequest, Ok<SellerCatalogueReport>, 'required', false>;
  'POST /seller/listings': Endpoint<None, None, AddSellerListingRequest, Ok<SellerListingItem>, 'required', false>;
  'PATCH /seller/listings/{id}': Endpoint<{ id: Id }, None, UpdateSellerListingRequest, Ok<SellerListingItem>, 'required', false>;
  'POST /seller/listings/{id}/photos': Endpoint<{ id: Id }, None, FormData, Ok<SellerListingItem>, 'required', false>;
  'DELETE /seller/listings/{id}/photos/{photoId}': Endpoint<{ id: Id; photoId: Id }, None, None, Ok<SellerListingItem>, 'required', false>;
  'GET /seller/riders': Endpoint<None, None, None, Ok<SellerRider[]>, 'required', false>;
  'POST /seller/riders': Endpoint<None, None, AddSellerRiderRequest, Ok<SellerRider>, 'required', false>;
  'DELETE /seller/riders/{riderId}': Endpoint<{ riderId: Id }, None, None, None, 'required', false>;
  'GET /seller/payouts': Endpoint<None, None, None, Ok<SellerPayouts>, 'required', false>;
  'GET /seller/billing': Endpoint<None, None, None, Ok<SellerBilling>, 'required', false>;

  // Rider (only accessible when user.isRider === true)
  'GET /rider/profile': Endpoint<None, None, None, Ok<RiderProfile>, 'required', false>;
  'POST /rider/online': Endpoint<None, None, { isOnline: boolean }, Ok<RiderProfile>, 'required', false>;
  'POST /rider/location': Endpoint<None, None, { lat: number; lng: number }, Ok<{ ok: boolean }>, 'required', false>;
  'GET /rider/orders/available': Endpoint<None, None, None, Ok<RiderOrder[]>, 'required', false>;
  'GET /rider/orders/active': Endpoint<None, None, None, Ok<RiderOrder[]>, 'required', false>;
  'POST /rider/orders/{id}/accept': Endpoint<{ id: Id }, None, None, Ok<RiderOrder>, 'required', false>;
  'POST /rider/orders/{id}/status': Endpoint<{ id: Id }, None, { status: 'picked_up' | 'arriving' | 'delivered'; deliveryOtp?: string }, Ok<RiderOrder>, 'required', false>;
}

export type CustomerEndpointKey = keyof CustomerEndpoints;
export type ResponseOf<K extends CustomerEndpointKey> = CustomerEndpoints[K]['response'];
export type BodyOf<K extends CustomerEndpointKey> = CustomerEndpoints[K]['body'];
export type QueryOf<K extends CustomerEndpointKey> = CustomerEndpoints[K]['query'];
export type ParamsOf<K extends CustomerEndpointKey> = CustomerEndpoints[K]['params'];
