import { beforeEach, describe, expect, it } from 'vitest';

import { type ApiClient, ApiError, createApiClient, endpointMeta, mockTransport, SECOND_STORE_ID, type Session, STORE_ID } from '../src';
import { splitKey } from '../src/meta';

let clock = Date.UTC(2026, 10, 28, 6, 0, 0); // 11:30 AM India time
let session: Session;
let api: ApiClient;
let mock: ReturnType<typeof mockTransport>;

const home = { lat: 28.5355, lng: 77.391 };

async function signIn(phone = '9876543210') {
  const sent = await api.request('POST /auth/otp/send', { body: { phone } });
  const res = await api.request('POST /auth/otp/verify', { body: { phone, requestId: sent.data.requestId, otp: '123456', deviceName: 'Test phone', app: 'customer' } });
  session.token = res.data.token;
  return res.data;
}

async function addAddress() {
  const a = await api.request('POST /addresses', {
    body: {
      label: 'home',
      customLabel: null,
      houseDetails: 'Flat 12, Tower B',
      area: 'Sector 50',
      landmark: null,
      city: 'Noida',
      state: 'Uttar Pradesh',
      postalCode: '201301',
      location: home,
      receiverName: 'Test Customer',
      receiverPhone: '9876543210',
      isDefault: true,
    },
  });
  return a.data;
}

async function expectError(p: Promise<unknown>, code: string) {
  await expect(p).rejects.toBeInstanceOf(ApiError);
  await p.catch((e: ApiError) => expect(e.code).toBe(code));
}

beforeEach(() => {
  clock = Date.UTC(2026, 10, 28, 6, 0, 0);
  session = { token: null, storeId: null, deviceId: 'device-1', appVersion: '0.1.0', platform: 'android' };
  mock = mockTransport({ latencyMs: [0, 0], now: () => clock });
  api = createApiClient(mock, () => session);
});

describe('mock API', () => {
  it('covers every endpoint in the contract', () => {
    expect(Object.keys(endpointMeta)).toHaveLength(76);
  });

  it('finds a store, then browses home, categories, search and a product', async () => {
    const s = await api.request('GET /serviceability', { query: home });
    expect(s.data.serviceable).toBe(true);
    expect(s.data.etaMinutes).toBe(9);

    await expectError(api.request('GET /home'), 'validation_failed'); // no X-Store-Id yet
    session.storeId = s.data.store!.id;

    const h = await api.request('GET /home');
    expect(h.data.sections.map((x) => x.type)).toEqual(['banners', 'offerStrip', 'categoryGrid', 'productRail', 'productRail', 'productRail']);

    const cats = await api.request('GET /categories');
    const dairy = cats.data.find((c) => c.id === 'c-dairy')!;
    const list = await api.request('GET /categories/{id}/products', { params: { id: dairy.id }, query: { subCategoryId: 'c-milk', sort: 'price_asc' } });
    expect(list.data.length).toBe(3);
    expect(list.data[0]!.defaultVariant.price).toBeLessThanOrEqual(list.data[1]!.defaultVariant.price);

    const found = await api.request('GET /search', { query: { q: 'milk' } });
    expect(found.data.some((p) => p.name === 'Toned Milk')).toBe(true);

    const product = await api.request('GET /products/{id}', { params: { id: 'p8' } });
    expect(product.data.variants).toHaveLength(2);
    expect(product.data.seller.name).toBe('OriginItems');
  });

  it('lists nearby stores and keeps catalogue, search and carts separate per store', async () => {
    const s = await api.request('GET /serviceability', { query: home });
    expect(s.data.store!.id).toBe(STORE_ID); // the nearest store is the default

    const nearby = (await api.request('GET /stores/nearby', { query: home })).data;
    expect(nearby.map((n) => n.id)).toEqual([STORE_ID, SECOND_STORE_ID]);
    expect(nearby[0]!.etaMinutes).toBeLessThan(nearby[1]!.etaMinutes);

    // The second store sells only part of the catalogue, at its own prices
    session.storeId = STORE_ID;
    const firstSearch = (await api.request('GET /search', { query: { q: 'milk' } })).data.map((p) => p.id);
    const firstP8 = (await api.request('GET /products/{id}', { params: { id: 'p8' } })).data.variants[0]!.price;
    await api.request('PUT /cart/items/{variantId}', { params: { variantId: 'p8-a' }, body: { qty: 2 } });
    await api.request('PUT /cart/items/{variantId}', { params: { variantId: 'p1-a' }, body: { qty: 1 } });

    session.storeId = SECOND_STORE_ID;
    const secondSearch = (await api.request('GET /search', { query: { q: 'milk' } })).data.map((p) => p.id);
    expect(secondSearch.every((id) => Number(id.slice(1)) % 2 === 0)).toBe(true);
    expect(secondSearch).not.toEqual(firstSearch);
    const secondP8 = (await api.request('GET /products/{id}', { params: { id: 'p8' } })).data.variants[0]!.price;
    expect(secondP8).toBeGreaterThan(firstP8);
    await expectError(api.request('GET /products/{id}', { params: { id: 'p1' } }), 'not_found');
    await expectError(api.request('PUT /cart/items/{variantId}', { params: { variantId: 'p1-a' }, body: { qty: 1 } }), 'not_found');
    expect((await api.request('GET /cart')).data.itemCount).toBe(0); // its own cart

    session.storeId = STORE_ID;
    const first = (await api.request('GET /cart')).data;
    expect(first.storeId).toBe(STORE_ID);
    expect(first.itemCount).toBe(3); // the first store's cart is kept

    session.storeId = 'store-1'; // a legacy mock ID
    await expectError(api.request('GET /home'), 'validation_failed');
  });

  it('orders from the second store and returns stock to it on cancel', async () => {
    await signIn();
    const address = await addAddress();
    session.storeId = SECOND_STORE_ID;
    const stockOf = (store: string) => mock.db.stock.get(`${store}|p8-a`);
    const [second, first] = [stockOf(SECOND_STORE_ID), stockOf(STORE_ID)];
    const cart = (await api.request('PUT /cart/items/{variantId}', { params: { variantId: 'p8-a' }, body: { qty: 2 } })).data;
    const placed = await api.request('POST /orders', { body: { cartVersion: cart.version, addressId: address.id, paymentMethod: 'cod' } });
    expect(stockOf(SECOND_STORE_ID)).toBe(second! - 2);
    expect(stockOf(STORE_ID)).toBe(first);

    session.storeId = STORE_ID; // switching stores must not move the order's stock
    await api.request('POST /orders/{id}/cancel', { params: { id: placed.data.order.id }, body: { reasonCode: 'changed_mind' } });
    expect(stockOf(SECOND_STORE_ID)).toBe(second);
    expect(stockOf(STORE_ID)).toBe(first);
  });

  it('keeps a guest cart, merges it on sign-in, and works out the bill', async () => {
    session.storeId = STORE_ID;
    let cart = (await api.request('PUT /cart/items/{variantId}', { params: { variantId: 'p8-a' }, body: { qty: 2 } })).data; // 2 × ₹28
    expect(cart.itemCount).toBe(2);
    expect(cart.bill.lines.map((l) => l.code)).toEqual(['items', 'delivery_fee', 'small_cart_fee', 'handling_fee']);
    expect(cart.bill.grandTotal).toBe(5600 + 3000 + 2000 + 600);

    await expectError(api.request('PUT /cart/items/{variantId}', { params: { variantId: 'p8-a' }, body: { qty: 9 } }), 'qty_limit');
    await expectError(api.request('PUT /cart/items/{variantId}', { params: { variantId: 'p7-a' }, body: { qty: 1 } }), 'out_of_stock');
    await expectError(api.request('PUT /cart/tip', { body: { tip: 2000 } }), 'unauthenticated');

    const signed = await signIn();
    expect(signed.isNewUser).toBe(true);
    cart = (await api.request('GET /cart')).data;
    expect(cart.itemCount).toBe(2); // merged from the guest cart

    cart = (await api.request('PUT /cart/items/{variantId}', { params: { variantId: 'p25-a' }, body: { qty: 1 } })).data; // + ₹265 atta
    const delivery = cart.bill.lines.find((l) => l.code === 'delivery_fee')!;
    expect(delivery.amount).toBe(0);
    expect(delivery.waivedFrom).toBe(3000);

    await expectError(api.request('POST /cart/coupon', { body: { code: 'NOPE' } }), 'coupon_invalid');
    cart = (await api.request('POST /cart/coupon', { body: { code: 'first100' } })).data;
    expect(cart.coupon?.discount).toBe(10000);
    cart = (await api.request('PUT /cart/tip', { body: { tip: 2000 } })).data;
    expect(cart.bill.grandTotal).toBe(5600 + 26500 + 0 + 600 - 10000 + 2000);
  });

  it('places a COD order and tracks it to delivered', async () => {
    session.storeId = STORE_ID;
    await signIn();
    const address = await addAddress();
    let cart = (await api.request('PUT /cart/items/{variantId}', { params: { variantId: 'p16-a' }, body: { qty: 3 } })).data;
    cart = (await api.request('PUT /cart/address', { body: { addressId: address.id } })).data;

    await expectError(api.request('POST /orders', { body: { cartVersion: cart.version - 1, addressId: address.id, paymentMethod: 'cod' } }), 'cart_changed');
    const placed = await api.request('POST /orders', { body: { cartVersion: cart.version, addressId: address.id, paymentMethod: 'cod', leaveAtDoor: true } });
    expect(placed.data.razorpay).toBeNull();
    const id = placed.data.order.id;
    expect(id).toHaveLength(26);
    expect((await api.request('GET /cart')).data.itemCount).toBe(0);

    const at = async (sec: number) => {
      clock += sec * 1000;
      return (await api.request('GET /orders/{id}', { params: { id } })).data;
    };
    expect((await at(60)).status).toBe('picking');
    let o = await at(240); // 5 min in
    expect(o.status).toBe('picked_up');
    expect(o.deliveryOtp).toMatch(/^\d{4}$/);
    expect(o.canCancel).toBe(false);
    await expectError(api.request('POST /orders/{id}/cancel', { params: { id }, body: { reasonCode: 'changed_mind' } }), 'order_not_cancellable');

    const t = (await api.request('GET /orders/{id}/tracking', { params: { id } })).data;
    expect(t.rider?.location).not.toBeNull();
    expect(t.etaMinutes).toBeGreaterThan(0);

    o = await at(300);
    expect(o.status).toBe('delivered');
    expect(o.paymentStatus).toBe('paid');
    expect(o.canRate).toBe(true);
    await api.request('POST /orders/{id}/rating', { params: { id }, body: { deliveryRating: 5 } });
    expect((await api.request('GET /orders/{id}', { params: { id } })).data.canRate).toBe(false);

    const re = await api.request('POST /orders/{id}/reorder', { params: { id } });
    expect(re.data.itemCount).toBe(3);
  });

  it('holds an online order until paid, and cancels it after 15 minutes unpaid', async () => {
    session.storeId = STORE_ID;
    await signIn();
    const address = await addAddress();
    let cart = (await api.request('PUT /cart/items/{variantId}', { params: { variantId: 'p26-a' }, body: { qty: 2 } })).data;
    const paid = await api.request('POST /orders', { body: { cartVersion: cart.version, addressId: address.id, paymentMethod: 'upi' } });
    expect(paid.data.razorpay?.amount).toBe(paid.data.order.bill.grandTotal);
    const id = paid.data.order.id;

    clock += 120_000;
    expect((await api.request('GET /orders/{id}', { params: { id } })).data.status).toBe('placed'); // waiting for payment
    await expectError(
      api.request('POST /orders/{id}/payment/verify', { params: { id }, body: { razorpayOrderId: paid.data.razorpay!.razorpayOrderId, razorpayPaymentId: 'pay_1', razorpaySignature: 'fail' } }),
      'payment_failed',
    );
    const ok = await api.request('POST /orders/{id}/payment/verify', { params: { id }, body: { razorpayOrderId: paid.data.razorpay!.razorpayOrderId, razorpayPaymentId: 'pay_2', razorpaySignature: 'sig' } });
    expect(ok.data.paymentStatus).toBe('paid');
    const cancelled = await api.request('POST /orders/{id}/cancel', { params: { id }, body: { reasonCode: 'ordered_by_mistake' } });
    expect(cancelled.data.status).toBe('cancelled');
    expect(cancelled.data.refund?.amount).toBe(cancelled.data.bill.grandTotal);

    cart = (await api.request('PUT /cart/items/{variantId}', { params: { variantId: 'p26-a' }, body: { qty: 1 } })).data;
    const unpaid = await api.request('POST /orders', { body: { cartVersion: cart.version, addressId: address.id, paymentMethod: 'card' } });
    clock += 16 * 60_000;
    expect((await api.request('GET /orders/{id}', { params: { id: unpaid.data.order.id } })).data.status).toBe('cancelled');
  });

  it('rejects wrong OTPs and bad input with the contract error codes', async () => {
    await expectError(api.request('POST /auth/otp/send', { body: { phone: '12345' } }), 'validation_failed');
    const sent = await api.request('POST /auth/otp/send', { body: { phone: '9876543210' } });
    await expectError(api.request('POST /auth/otp/verify', { body: { phone: '9876543210', requestId: sent.data.requestId, otp: '000000', deviceName: 'x' } }), 'otp_invalid');
    await expectError(api.request('GET /me'), 'unauthenticated');
    session.token = 'expired-token';
    session.storeId = STORE_ID;
    await expectError(api.request('GET /cart'), 'unauthenticated'); // optional sign-in, but a bad token still fails
    session.token = null;
    await signIn();
    const bad = api.request('POST /addresses', { body: { label: 'home', customLabel: null, houseDetails: '', area: 'x', landmark: null, city: '', state: '', postalCode: '', location: home, receiverName: 'A', receiverPhone: '123', isDefault: false } });
    await bad.catch((e: ApiError) => expect(Object.keys(e.fields ?? {})).toEqual(expect.arrayContaining(['houseDetails', 'receiverPhone'])));
    await expect(bad).rejects.toBeInstanceOf(ApiError);
  });

  it('runs a help ticket conversation', async () => {
    await signIn();
    const topics = await api.request('GET /help/topics', { query: {} });
    expect(topics.data.length).toBeGreaterThan(0);
    const t = await api.request('POST /tickets', { body: { topicId: 't-other', message: 'Where is my refund?' } });
    expect(t.data.messages.map((m) => m.from)).toEqual(['customer', 'support']);
    const r = await api.request('POST /tickets/{id}/messages', { params: { id: t.data.id }, body: { body: 'Thanks' } });
    expect(r.data.messages).toHaveLength(3);
  });

  it('resolves app-scoped paths for customer, seller and rider transports', () => {
    expect(splitKey('GET /orders', undefined, 'customer')).toEqual({ method: 'GET', path: '/orders' });
    expect(splitKey('GET /seller/orders', undefined, 'seller')).toEqual({ method: 'GET', path: '/orders' });
    expect(splitKey('POST /seller/orders/{id}/advance', { id: 'o1' }, 'seller')).toEqual({ method: 'POST', path: '/orders/o1/advance' });
    expect(splitKey('POST /rider/orders/{id}/status', { id: 'o1' }, 'rider')).toEqual({ method: 'POST', path: '/orders/o1/status' });
  });
});
