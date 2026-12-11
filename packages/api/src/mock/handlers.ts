import { brand } from '@sprynt/brand';
import type { Address, AddressInput, BodyOf, CustomerEndpointKey, HelpTopic, HomeResponse, ParamsOf, ProductCard, ProductSort, QueryOf, ResponseOf, Ticket } from '@sprynt/types';

import { fail } from '../errors';
import { bannerImages, buildCategories, categorySeeds, parentCategoryOf, places, type ProductSeed } from './data';
import { STORE_ID, type MockDb } from './db';
import { iso, paginate, randomToken } from './util';

export interface Ctx {
  db: MockDb;
  /** Signed-in customer, or null. Endpoints that need sign-in get it checked before the handler runs. */
  userId: string | null;
  token: string | null;
  storeId: string | null;
  deviceId: string;
}

export interface MockReq<K extends CustomerEndpointKey> {
  params: ParamsOf<K>;
  query: QueryOf<K>;
  body: BodyOf<K>;
  ctx: Ctx;
}

/** One handler per endpoint: the type fails to compile if an endpoint is missing or returns the wrong shape. */
export type MockHandlers = { [K in CustomerEndpointKey]: (req: MockReq<K>) => ResponseOf<K> };

const me = (ctx: Ctx) => ctx.userId!;
const cartOf = (ctx: Ctx) => ctx.db.cartState(ctx.db.cartKey(ctx.userId, ctx.deviceId, ctx.storeId!));
const cartRes = (ctx: Ctx) => ({ data: ctx.db.buildCart(cartOf(ctx), ctx.storeId!, ctx.userId) });
/** Email or Google sign-in: the mock user with that email, or a new one; then a token, like the phone code. */
const mockEmailSignIn = (ctx: Ctx, email: string, name: string | null) => {
  const { db } = ctx;
  let user = [...db.users.values()].find((u) => u.email?.toLowerCase() === email);
  const isNewUser = !user;
  if (!user) {
    user = { id: db.nextId('u'), phone: null, name, email, createdAt: iso(db.now()) };
    db.users.set(user.id, user);
  }
  const token = randomToken();
  db.tokens.set(token, user.id);
  db.mergeGuestCart(ctx.deviceId, user.id);
  return { token, user, isNewUser };
};

function sortCards(seeds: ProductSeed[], sort: ProductSort | undefined, db: MockDb, storeId: string): ProductCard[] {
  const cards = seeds.map((s) => db.card(s, storeId));
  const by: Record<ProductSort, (a: ProductCard, b: ProductCard) => number> = {
    relevance: () => 0,
    newest: (a, b) => Number(b.id.slice(1)) - Number(a.id.slice(1)),
    price_asc: (a, b) => a.defaultVariant.price - b.defaultVariant.price,
    price_desc: (a, b) => b.defaultVariant.price - a.defaultVariant.price,
    discount: (a, b) => b.defaultVariant.discountPercent - a.defaultVariant.discountPercent,
  };
  // In-stock items first, like the real shelf
  return cards.sort((a, b) => Number(b.defaultVariant.inStock) - Number(a.defaultVariant.inStock) || by[sort ?? 'relevance'](a, b));
}

function matches(seed: ProductSeed, q: string): boolean {
  const cat = categorySeeds.find((c) => c.id === parentCategoryOf(seed.sub));
  const sub = cat?.subs.find((s) => s.id === seed.sub);
  const hay = `${seed.name} ${seed.brand ?? ''} ${cat?.name ?? ''} ${sub?.name ?? ''}`.toLowerCase();
  return q
    .toLowerCase()
    .split(/\s+/)
    .filter(Boolean)
    .every((word) => hay.includes(word));
}

const COLLECTIONS: Record<string, { title: string; ids: string[] }> = {
  'col-bestsellers': { title: 'Bestsellers', ids: ['p1', 'p8', 'p16', 'p25', 'p5', 'p13', 'p21', 'p19'] },
  'col-fresh': { title: 'Fresh picks', ids: ['p2', 'p3', 'p4', 'p5', 'p6', 'p7', 'p9'] },
  'col-snacks': { title: 'Snack time', ids: ['p16', 'p17', 'p18', 'p19', 'p20', 'p22', 'p24'] },
};

/** The listed products that the store sells, in list order. */
function seedsFor(ids: string[], db: MockDb, storeId: string): ProductSeed[] {
  const sold = db.seedsAt(storeId);
  return ids.map((id) => sold.find((s) => s.id === id)).filter((s): s is ProductSeed => !!s);
}

function checkAddress(body: Partial<AddressInput>, partial: boolean): void {
  const fields: Record<string, string[]> = {};
  const need = (k: keyof AddressInput, msg: string) => {
    const v = body[k];
    if ((!partial || k in body) && (v === undefined || v === null || (typeof v === 'string' && !v.trim()))) fields[k] = [msg];
  };
  need('houseDetails', 'Add your flat or house number.');
  need('area', 'Add the area or street.');
  need('receiverName', "Add the receiver's name.");
  need('location', 'Drop the pin on the map.');
  if ((!partial || 'receiverPhone' in body) && !/^[6-9]\d{9}$/.test(body.receiverPhone ?? '')) fields.receiverPhone = ['Enter a 10-digit mobile number.'];
  if (Object.keys(fields).length) fail('validation_failed', 'Please check the address.', { fields });
}

const GENERAL_TOPICS: HelpTopic[] = [
  { id: 't-account', title: 'Account and sign-in', answer: 'You sign in with your mobile number and a one-time code. No password needed.', needsPhotos: false, needsItems: false },
  { id: 't-payments', title: 'Payments and refunds', answer: 'Refunds reach your original payment method in 3 to 5 working days.', needsPhotos: false, needsItems: false },
  { id: 't-coupons', title: 'Offers and coupons', answer: 'Open the cart and tap "Apply coupon" to see offers that work on your cart.', needsPhotos: false, needsItems: false },
  { id: 't-other', title: 'Something else', answer: null, needsPhotos: false, needsItems: false },
];
const ORDER_TOPICS: HelpTopic[] = [
  { id: 't-missing', title: 'Items missing from my order', answer: null, needsPhotos: false, needsItems: true },
  { id: 't-damaged', title: 'Items damaged or spoiled', answer: null, needsPhotos: true, needsItems: true },
  { id: 't-wrong', title: 'Received the wrong item', answer: null, needsPhotos: true, needsItems: true },
  { id: 't-late', title: 'My order is late', answer: 'Sorry for the wait. Check live tracking for where your rider is right now.', needsPhotos: false, needsItems: false },
];

export const handlers: MockHandlers = {
  // ---------- app ----------
  'GET /app/config': () => ({
    data: {
      brand: { name: brand.name, tagline: brand.tagline, supportPhone: '+91 80 0000 0000', supportEmail: 'help@example.invalid' },
      minVersion: '0.1.0',
      latestVersion: '0.1.0',
      features: { cod: true, tipping: true, coupons: true, guestBrowsing: true, phoneLogin: true },
      legal: { terms: 'https://example.invalid/terms', privacy: 'https://example.invalid/privacy', refunds: 'https://example.invalid/refunds' },
      theme: null,
    },
  }),

  // ---------- sign-in ----------
  'POST /auth/otp/send': ({ body, ctx }) => {
    if (!/^[6-9]\d{9}$/.test(body.phone)) fail('validation_failed', 'Enter a valid 10-digit mobile number.', { fields: { phone: ['Enter a valid 10-digit mobile number.'] } });
    const requestId = randomToken();
    ctx.db.otpRequests.set(requestId, { phone: body.phone, expiresAt: ctx.db.now() + 5 * 60_000 });
    return { data: { requestId, otpLength: ctx.db.opt.otp.length, expiresInSec: 300, resendInSec: 30 } };
  },
  'POST /auth/otp/verify': ({ body, ctx }) => {
    const { db } = ctx;
    const r = db.otpRequests.get(body.requestId);
    if (!r || r.phone !== body.phone) fail('otp_invalid', 'Please request a new code.');
    if (db.now() > r.expiresAt) fail('otp_expired', 'This code has expired. Request a new one.');
    if (body.otp !== db.opt.otp) fail('otp_invalid', 'Wrong code. Please check and try again.');
    db.otpRequests.delete(body.requestId);
    let user = [...db.users.values()].find((u) => u.phone === body.phone);
    const isNewUser = !user;
    if (!user) {
      user = { id: db.nextId('u'), phone: body.phone, name: null, email: null, createdAt: iso(db.now()) };
      db.users.set(user.id, user);
    }
    const token = randomToken();
    db.tokens.set(token, user.id);
    db.mergeGuestCart(ctx.deviceId, user.id);
    return { data: { token, user, isNewUser } };
  },
  'POST /auth/email/send': ({ body, ctx }) => {
    const email = body.email.trim().toLowerCase();
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) fail('validation_failed', 'Enter a valid email address.', { fields: { email: ['Enter a valid email address.'] } });
    const requestId = randomToken();
    ctx.db.otpRequests.set(requestId, { phone: `email:${email}`, expiresAt: ctx.db.now() + 10 * 60_000 });
    return { data: { requestId, otpLength: ctx.db.opt.otp.length, expiresInSec: 600, resendInSec: 30 } };
  },
  'POST /auth/email/verify': ({ body, ctx }) => {
    const { db } = ctx;
    const email = body.email.trim().toLowerCase();
    const r = db.otpRequests.get(body.requestId);
    if (!r || r.phone !== `email:${email}`) fail('otp_invalid', 'Please request a new code.');
    if (db.now() > r.expiresAt) fail('otp_expired', 'This code has expired. Request a new one.');
    if (body.otp !== db.opt.otp) fail('otp_invalid', 'Wrong code. Please check and try again.');
    db.otpRequests.delete(body.requestId);
    return { data: mockEmailSignIn(ctx, email, null) };
  },
  'POST /auth/google': ({ body, ctx }) => {
    // Mock rule: any token signs in as one fixed Google account
    if (!body.idToken) fail('unauthenticated', 'Google sign-in did not work. Please try again.');
    return { data: mockEmailSignIn(ctx, 'mock.google@example.com', 'Google Tester') };
  },
  'POST /auth/login': ({ body, ctx }) => {
    // Mock rule: any mock user with that email, password "password"
    const email = body.email.trim().toLowerCase();
    const user = [...ctx.db.users.values()].find((u) => u.email?.toLowerCase() === email);
    if (!user || body.password !== 'password') {
      fail('validation_failed', 'Wrong email or password.', { fields: { email: ['Wrong email or password.'] } });
    }
    const token = randomToken();
    ctx.db.tokens.set(token, user.id);
    return { data: { token, user, isNewUser: false } };
  },
  'POST /auth/logout': ({ ctx }) => {
    if (ctx.token) ctx.db.tokens.delete(ctx.token);
    return undefined;
  },
  'GET /me': ({ ctx }) => ({ data: ctx.db.user(me(ctx)) }),
  'PATCH /me': ({ body, ctx }) => {
    const u = ctx.db.user(me(ctx));
    if (body.name !== undefined) {
      if (!body.name.trim()) fail('validation_failed', 'Please enter your name.', { fields: { name: ['Please enter your name.'] } });
      u.name = body.name.trim();
    }
    if (body.email !== undefined) {
      if (body.email && !/^\S+@\S+\.\S+$/.test(body.email)) fail('validation_failed', 'Enter a valid email.', { fields: { email: ['Enter a valid email.'] } });
      u.email = body.email || null;
    }
    return { data: u };
  },
  'POST /me/seller-apply-link': ({ ctx }) => {
    me(ctx); // signed in only
    return { data: { url: 'https://example.com/seller/apply', expiresInSec: 300 } };
  },
  'DELETE /me': ({ ctx }) => {
    const id = me(ctx);
    ctx.db.users.delete(id);
    for (const [t, uid] of ctx.db.tokens) if (uid === id) ctx.db.tokens.delete(t);
    return { data: { status: 'deleted' as const, message: 'Your account has been deleted.' } };
  },

  // ---------- location ----------
  'GET /serviceability': ({ query, ctx }) => ({ data: ctx.db.serviceability({ lat: Number(query.lat), lng: Number(query.lng) }) }),
  'GET /stores/nearby': ({ query, ctx }) => ({ data: ctx.db.nearby({ lat: Number(query.lat), lng: Number(query.lng) }) }),
  'GET /geo/reverse': ({ query, ctx }) => {
    const pl = ctx.db.nearestPlace({ lat: Number(query.lat), lng: Number(query.lng) });
    const [city = '', state = ''] = pl.subtitle.split(', ');
    return { data: { title: pl.title, formatted: `${pl.title}, ${pl.subtitle} ${pl.postalCode}`, city, state, postalCode: pl.postalCode } };
  },
  'GET /geo/autocomplete': ({ query }) => {
    const q = query.q.toLowerCase();
    return { data: places.filter((p) => `${p.title} ${p.subtitle}`.toLowerCase().includes(q)).map(({ placeId, title, subtitle }) => ({ placeId, title, subtitle })) };
  },
  'GET /geo/place/{placeId}': ({ params }) => {
    const pl = places.find((p) => p.placeId === params.placeId);
    if (!pl) fail('not_found', 'Place not found.');
    const [city = '', state = ''] = pl.subtitle.split(', ');
    return { data: { title: pl.title, formatted: `${pl.title}, ${pl.subtitle} ${pl.postalCode}`, city, state, postalCode: pl.postalCode, location: { lat: pl.lat, lng: pl.lng } } };
  },

  // ---------- browse ----------
  'GET /home': ({ ctx }) => {
    const { db } = ctx;
    const rail = (id: string) => {
      const c = COLLECTIONS[id]!;
      const products = seedsFor(c.ids, db, ctx.storeId!).map((s) => db.card(s, ctx.storeId!));
      return { type: 'productRail' as const, id, title: c.title, seeAll: { type: 'collection' as const, collectionId: id }, products };
    };
    const data: HomeResponse = {
      sections: [
        {
          type: 'banners',
          id: 'banners',
          items: [
            { image: bannerImages[0]!, link: { type: 'collection', collectionId: 'col-fresh' } },
            { image: bannerImages[1]!, link: { type: 'category', categoryId: 'c-snacks' } },
            { image: bannerImages[2]!, link: { type: 'category', categoryId: 'c-staples' } },
          ],
        },
        { type: 'offerStrip', id: 'offer-free-delivery', text: 'Free delivery on orders above ₹199', link: null },
        { type: 'categoryGrid', id: 'shop-by-category', title: 'Shop by category', categories: buildCategories() },
        rail('col-bestsellers'),
        rail('col-fresh'),
        rail('col-snacks'),
      ],
    };
    return { data };
  },
  'GET /categories': () => ({ data: buildCategories() }),
  'GET /categories/{id}/products': ({ params, query, ctx }) => {
    const cat = categorySeeds.find((c) => c.id === params.id);
    if (!cat) fail('not_found', 'Category not found.');
    const subs = query.subCategoryId ? [query.subCategoryId] : cat.subs.map((s) => s.id);
    return paginate(sortCards(ctx.db.seedsAt(ctx.storeId!).filter((s) => subs.includes(s.sub)), query.sort, ctx.db, ctx.storeId!), query.cursor);
  },
  'GET /collections/{id}': ({ params, query, ctx }) => {
    const c = COLLECTIONS[params.id];
    if (!c) fail('not_found', 'Collection not found.');
    return { ...paginate(seedsFor(c.ids, ctx.db, ctx.storeId!).map((s) => ctx.db.card(s, ctx.storeId!)), query.cursor), header: { id: params.id, title: c.title, banner: null } };
  },
  'GET /products/{id}': ({ params, ctx }) => {
    // A product this store doesn't sell is not found, like the real API
    const seed = ctx.db.seedsAt(ctx.storeId!).find((s) => s.id === params.id);
    if (!seed) fail('not_found', 'Product not found.');
    return { data: ctx.db.detail(seed, ctx.storeId!) };
  },
  'GET /search': ({ query, ctx }) =>
    paginate(sortCards(ctx.db.seedsAt(ctx.storeId!).filter((s) => matches(s, query.q)), query.sort, ctx.db, ctx.storeId!), query.cursor),
  'GET /search/suggest': ({ query, ctx }) => {
    const q = query.q.trim().toLowerCase();
    if (!q) return { data: { terms: [], products: [] } };
    const found = ctx.db.seedsAt(ctx.storeId!).filter((s) => matches(s, q));
    const terms = [...new Set(found.map((s) => s.name.toLowerCase()))].slice(0, 6);
    return { data: { terms, products: found.slice(0, 4).map((s) => ctx.db.card(s, ctx.storeId!)) } };
  },
  'GET /search/trending': () => ({ data: { terms: ['milk', 'bread', 'eggs', 'chips', 'atta', 'banana'] } }),

  // ---------- cart ----------
  'GET /cart': ({ ctx }) => cartRes(ctx),
  'PUT /cart/items/{variantId}': ({ params, body, ctx }) => {
    ctx.db.setQty(cartOf(ctx), ctx.storeId!, params.variantId, body.qty);
    return cartRes(ctx);
  },
  'DELETE /cart': ({ ctx }) => {
    const c = cartOf(ctx);
    c.lines.clear();
    c.coupon = null;
    c.version++;
    return cartRes(ctx);
  },
  'GET /coupons': ({ ctx }) => ({ data: ctx.db.coupons(ctx.db.buildCart(cartOf(ctx), ctx.storeId!, ctx.userId).bill.itemsTotal, ctx.userId) }),
  'POST /cart/coupon': ({ body, ctx }) => {
    const c = cartOf(ctx);
    const r = ctx.db.couponCheck(body.code, ctx.db.buildCart(c, ctx.storeId!, ctx.userId).bill.itemsTotal, ctx.userId);
    if (!r.ok) fail('coupon_invalid', r.reason ?? 'This code is not valid.');
    c.coupon = body.code.toUpperCase();
    c.version++;
    return cartRes(ctx);
  },
  'DELETE /cart/coupon': ({ ctx }) => {
    const c = cartOf(ctx);
    c.coupon = null;
    c.version++;
    return cartRes(ctx);
  },
  'PUT /cart/tip': ({ body, ctx }) => {
    if (!Number.isInteger(body.tip) || body.tip < 0 || body.tip > 50000) fail('validation_failed', 'Tip must be between ₹0 and ₹500.', { fields: { tip: ['Between ₹0 and ₹500.'] } });
    const c = cartOf(ctx);
    c.tip = body.tip;
    c.version++;
    return cartRes(ctx);
  },
  'PUT /cart/address': ({ body, ctx }) => {
    const a = ctx.db.userAddresses(me(ctx)).find((x) => x.id === body.addressId);
    if (!a) fail('not_found', 'Address not found.');
    const c = cartOf(ctx);
    c.addressId = a.id;
    c.version++;
    return cartRes(ctx);
  },

  // ---------- addresses ----------
  'GET /addresses': ({ ctx }) => ({ data: ctx.db.userAddresses(me(ctx)) }),
  'POST /addresses': ({ body, ctx }) => {
    checkAddress(body, false);
    const list = ctx.db.addresses.get(me(ctx)) ?? [];
    const isDefault = body.isDefault || list.length === 0;
    if (isDefault) list.forEach((a) => (a.isDefault = false));
    const a: Address = { ...body, id: ctx.db.nextId('a'), isDefault, serviceable: true };
    list.push(a);
    ctx.db.addresses.set(me(ctx), list);
    return { data: ctx.db.userAddresses(me(ctx)).find((x) => x.id === a.id)! };
  },
  'PATCH /addresses/{id}': ({ params, body, ctx }) => {
    checkAddress(body, true);
    const list = ctx.db.addresses.get(me(ctx)) ?? [];
    const a = list.find((x) => x.id === params.id);
    if (!a) fail('not_found', 'Address not found.');
    if (body.isDefault) list.forEach((x) => (x.isDefault = false));
    Object.assign(a, body);
    return { data: ctx.db.userAddresses(me(ctx)).find((x) => x.id === a.id)! };
  },
  'DELETE /addresses/{id}': ({ params, ctx }) => {
    const list = (ctx.db.addresses.get(me(ctx)) ?? []).filter((x) => x.id !== params.id);
    if (list.length && !list.some((a) => a.isDefault)) list[0]!.isDefault = true;
    ctx.db.addresses.set(me(ctx), list);
    return undefined;
  },

  // ---------- orders ----------
  'POST /orders': ({ body, ctx }) => {
    const { db } = ctx;
    const c = cartOf(ctx);
    const cart = db.buildCart(c, ctx.storeId!, ctx.userId);
    if (body.cartVersion !== cart.version) fail('cart_changed', 'Your cart changed. Please check it again.');
    if (cart.items.length === 0) fail('validation_failed', 'Your cart is empty.');
    if (cart.unavailableItems.length > 0) fail('out_of_stock', 'Some items are no longer available.');
    if (!db.isOpen()) fail('store_closed', 'The store is closed right now.');
    const address = db.userAddresses(me(ctx)).find((a) => a.id === body.addressId);
    if (!address) fail('not_found', 'Address not found.');
    // The saved address decides: it must be inside the selected store's area (the store is never switched here)
    if (!db.storeCovers(ctx.storeId!, address.location)) fail('not_serviceable', "This store doesn't deliver to the selected address.");

    const notes = [body.deliveryInstructions?.trim(), body.dontRingBell ? "Don't ring the bell" : null, body.leaveAtDoor ? 'Leave at the door' : null].filter(Boolean);
    const o = db.createOrder({ userId: me(ctx), storeId: ctx.storeId!, cart, address, method: body.paymentMethod, instructions: notes.length ? notes.join('. ') : null });
    c.lines.clear();
    c.coupon = null;
    c.tip = 0;
    c.version++;

    const user = db.user(me(ctx));
    return {
      data: {
        order: db.full(o),
        razorpay:
          o.paymentMethod === 'cod'
            ? null
            : {
                keyId: 'rzp_test_mock',
                razorpayOrderId: o.razorpayOrderId,
                amount: o.bill.grandTotal,
                currency: 'INR',
                prefill: { name: user.name, contact: user.phone ?? db.full(o).address.receiverPhone, email: user.email },
              },
      },
    };
  },
  'POST /orders/{id}/payment/verify': ({ params, body, ctx }) => {
    const { db } = ctx;
    const o = db.order(params.id, me(ctx));
    if (db.status(o) === 'cancelled') fail('order_not_cancellable', 'This order was cancelled because payment was not completed.');
    if (body.razorpayOrderId !== o.razorpayOrderId || body.razorpaySignature === 'fail') {
      o.paymentStatus = 'failed';
      fail('payment_failed', 'Payment failed. No money was taken. Please try again.');
    }
    if (o.paymentStatus !== 'paid') {
      o.paymentStatus = 'paid';
      o.clockStart = db.now();
    }
    return { data: db.full(o) };
  },
  'POST /orders/{id}/payment/retry': ({ params, ctx }) => {
    const { db } = ctx;
    const o = db.order(params.id, me(ctx));
    if (db.status(o) === 'cancelled' || o.paymentStatus === 'paid' || o.paymentMethod === 'cod') fail('validation_failed', 'This order does not need payment.');
    o.razorpayOrderId = `order_mock${Math.floor(Math.random() * 1e10)}`;
    o.paymentStatus = 'pending';
    const user = db.user(me(ctx));
    return {
      data: {
        order: db.full(o),
        razorpay: { keyId: 'rzp_test_mock', razorpayOrderId: o.razorpayOrderId, amount: o.bill.grandTotal, currency: 'INR', prefill: { name: user.name, contact: user.phone ?? db.full(o).address.receiverPhone, email: user.email } },
      },
    };
  },
  'GET /orders': ({ query, ctx }) => {
    const mine = [...ctx.db.orders.values()].filter((o) => o.userId === me(ctx)).sort((a, b) => b.placedAt - a.placedAt);
    return paginate(mine.map((o) => ctx.db.summary(o)), query.cursor);
  },
  'GET /orders/{id}': ({ params, ctx }) => ({ data: ctx.db.full(ctx.db.order(params.id, me(ctx))) }),
  'GET /orders/{id}/tracking': ({ params, ctx }) => ({ data: ctx.db.tracking(ctx.db.order(params.id, me(ctx))) }),
  // Invoices are issued at delivery; the mock has none (the real backend renders them)
  'GET /orders/{id}/invoices': ({ params, ctx }) => {
    ctx.db.order(params.id, me(ctx));
    return { data: [] };
  },
  'POST /orders/{id}/cancel': ({ params, ctx }) => {
    const { db } = ctx;
    const o = db.order(params.id, me(ctx));
    if (!db.full(o).canCancel) fail('order_not_cancellable', 'Your order is already packed, so it can no longer be cancelled.');
    db.cancel(o);
    return { data: db.full(o) };
  },
  'POST /orders/{id}/reorder': ({ params, ctx }) => {
    const { db } = ctx;
    const o = db.order(params.id, me(ctx));
    const c = cartOf(ctx);
    for (const item of o.items) {
      // Into the selected store, at its current price and stock; items it doesn't sell are skipped
      const found = db.findVariant(item.variant.id, ctx.storeId!);
      if (!found) continue;
      const v = db.variant(found.seed, found.index, ctx.storeId!);
      if (!v.inStock) continue;
      c.lines.set(v.id, Math.min(v.maxQty, (c.lines.get(v.id) ?? 0) + item.qty));
    }
    c.version++;
    return cartRes(ctx);
  },
  'POST /orders/{id}/rating': ({ params, body, ctx }) => {
    const o = ctx.db.order(params.id, me(ctx));
    if (!ctx.db.full(o).canRate) fail('validation_failed', 'You can rate an order once it is delivered.');
    if (![1, 2, 3, 4, 5].includes(body.deliveryRating)) fail('validation_failed', 'Pick 1 to 5 stars.', { fields: { deliveryRating: ['Pick 1 to 5 stars.'] } });
    o.rated = true;
    return undefined;
  },

  // ---------- help ----------
  'GET /help/topics': ({ query }) => {
    return { data: query.orderId ? [...ORDER_TOPICS, ...GENERAL_TOPICS] : GENERAL_TOPICS };
  },
  'GET /tickets': ({ query, ctx }) => {
    const mine = [...ctx.db.tickets.values()].filter((t) => t.userId === me(ctx)).reverse();
    return paginate(mine.map(({ userId: _u, ...t }) => t), query.cursor);
  },
  'GET /tickets/{id}': ({ params, ctx }) => {
    const t = ctx.db.tickets.get(params.id);
    if (!t || t.userId !== me(ctx)) fail('not_found', 'Ticket not found.');
    const { userId: _u, ...ticket } = t;
    return { data: ticket };
  },
  'POST /tickets': ({ body, ctx }) => {
    const { db } = ctx;
    if (!body.message.trim()) fail('validation_failed', 'Tell us what happened.', { fields: { message: ['Tell us what happened.'] } });
    if (body.orderId) db.order(body.orderId, me(ctx));
    const now = iso(db.now());
    const id = db.nextId('tk');
    const ticket: Ticket & { userId: string } = {
      id,
      userId: me(ctx),
      number: `HT-${id.slice(2)}`,
      topicTitle: [...ORDER_TOPICS, ...GENERAL_TOPICS].find((t) => t.id === body.topicId)?.title ?? body.topicId,
      orderId: body.orderId ?? null,
      status: 'open',
      createdAt: now,
      updatedAt: now,
      messages: [
        { id: db.nextId('m'), from: 'customer', body: body.message.trim(), photos: [], at: now },
        { id: db.nextId('m'), from: 'support', body: "Thanks for telling us. We're looking into it and will reply here shortly.", photos: [], at: now },
      ],
    };
    db.tickets.set(id, ticket);
    const { userId: _u, ...out } = ticket;
    return { data: out };
  },
  'POST /tickets/{id}/messages': ({ params, body, ctx }) => {
    const t = ctx.db.tickets.get(params.id);
    if (!t || t.userId !== me(ctx)) fail('not_found', 'Ticket not found.');
    if (!body.body.trim()) fail('validation_failed', 'Write a message.', { fields: { body: ['Write a message.'] } });
    const now = iso(ctx.db.now());
    t.messages.push({ id: ctx.db.nextId('m'), from: 'customer', body: body.body.trim(), photos: [], at: now });
    t.status = 'open';
    t.updatedAt = now;
    const { userId: _u, ...out } = t;
    return { data: out };
  },

  // ---------- push ----------
  'POST /devices': ({ body, ctx }) => {
    ctx.db.devices.set(body.expoPushToken, me(ctx));
    return undefined;
  },
  'DELETE /devices/{token}': ({ params, ctx }) => {
    ctx.db.devices.delete(params.token);
    return undefined;
  },

  // ---------- seller ----------
  'GET /seller/stores': () => ({ data: [{ id: STORE_ID, name: 'Origin Items', role: 'owner', isOpen: true }] }),
  'GET /seller/stores/{storeId}/staff': () => ({ data: [] }),
  'POST /seller/stores/{storeId}/staff': () => fail('validation_failed', 'Mock only'),
  'DELETE /seller/stores/{storeId}/staff/{userId}': () => fail('not_found', 'Staff member not found.'),
  'GET /seller/onboarding': () => ({
    data: { status: 'approved', businessName: 'Origin Items', rejectionReason: null, storeCount: 1, canWork: true, webUrl: 'http://localhost:8000/seller' },
  }),
  'GET /seller/dashboard': () => ({
    data: { storeName: 'WaahShop Demo Store', activeListings: 0, pausedListings: 0, lowStockCount: 0, outOfStockCount: 0, appOrdersCount: 0 },
  }),
  'GET /seller/orders': () => ({ data: [] }),
  'POST /seller/orders/{id}/advance': () => fail('not_found', 'Order not found.'),
  'GET /seller/product-types': () => ({ data: [] }),
  'GET /seller/products': () => ({ data: [], nextCursor: null }),
  'POST /seller/products': () => fail('validation_failed', 'Mock only'),
  'GET /seller/products/{id}': () => fail('not_found', 'Product not found.'),
  'PATCH /seller/products/{id}': () => fail('not_found', 'Product not found.'),
  'GET /seller/products/barcode/{code}': ({ params }) => ({ data: { barcode: params.code, state: 'none', mine: false, listing: null, catalogProduct: null, missingDetails: [], rejectionReason: null } }),
  'GET /seller/catalogue': () => ({ data: [], nextCursor: null, facets: { brands: [], categories: [] } }),
  'GET /seller/catalogue/reports': () => ({ data: [], nextCursor: null }),
  'POST /seller/catalogue/{productId}/reports': () => fail('not_found', 'Product not found.'),
  // The mock has no AI: Snap to add shows as off
  'GET /seller/products/read-photos': () => ({ data: { enabled: false, remainingToday: 0, maxPhotos: 4 } }),
  'POST /seller/products/read-photos': () => fail('photo_read_off', 'Reading photos is switched off. Fill the form yourself.'),
  'POST /seller/listings': () => fail('validation_failed', 'Mock only'),
  'PATCH /seller/listings/{id}': () => fail('not_found', 'Listing not found.'),
  'POST /seller/listings/{id}/photos': () => fail('not_found', 'Listing not found.'),
  'DELETE /seller/listings/{id}/photos/{photoId}': () => fail('not_found', 'Photo not found.'),
  'GET /seller/riders': () => ({ data: [] }),
  'POST /seller/riders': () => fail('validation_failed', 'Mock only'),
  'DELETE /seller/riders/{riderId}': () => fail('not_found', 'Rider not found.'),
  'GET /seller/billing': () => ({
    data: {
      plan: { name: 'Starter', status: 'trialing', statusLabel: 'Free trial', monthlyPrice: 49900, trialEndsAt: new Date(Date.now() + 20 * 86_400_000).toISOString(), paidUntil: null, graceEndsAt: null, sellingPaused: false },
      usage: [
        { key: 'max_stores', label: 'Stores', used: 1, allowed: 1 },
        { key: 'max_listings_per_store', label: 'Products per store', used: 32, allowed: 300 },
        { key: 'max_staff', label: 'Staff', used: 0, allowed: 2 },
        { key: 'max_riders', label: 'Riders', used: 0, allowed: 2 },
      ],
    },
  }),
  'GET /seller/payouts': () => ({
    data: { balance: { onHold: 0, eligible: 0, inPayout: 0, lifetimePaid: 0, carriedNegative: 0 }, settlements: [], payouts: [], webUrl: 'http://localhost:8000/seller/payments' },
  }),

  // ---------- rider ----------
  'GET /rider/profile': () => ({
    data: { id: '1', name: 'Demo Rider', phone: '9876543211', vehicleType: 'bike', payType: 'commission', isOnline: false, deliveredCount: 0, earningsPaise: 0, codCashInHandPaise: 0 },
  }),
  'POST /rider/online': ({ body }) => ({
    data: { id: '1', name: 'Demo Rider', phone: '9876543211', vehicleType: 'bike', payType: 'commission', isOnline: body.isOnline, deliveredCount: 0, earningsPaise: 0, codCashInHandPaise: 0 },
  }),
  'POST /rider/location': () => ({ data: { ok: true } }),
  'GET /rider/orders/available': () => ({ data: [] }),
  'GET /rider/orders/active': () => ({ data: [] }),
  'POST /rider/orders/{id}/accept': () => fail('not_found', 'Order not found.'),
  'POST /rider/orders/{id}/status': () => fail('not_found', 'Order not found.'),
};
