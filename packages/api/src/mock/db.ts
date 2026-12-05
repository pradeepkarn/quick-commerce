/**
 * The mock backend's memory and rules. It resets when the app reloads.
 * The fee, coupon and status rules here are stand-ins: the real backend owns them (contract "Rules the server owns").
 */
import type {
  Address,
  Bill,
  BillLine,
  Cart,
  CartItem,
  LatLng,
  Order,
  OrderStatus,
  OrderSummary,
  NearbyStore,
  Paise,
  PaymentMethod,
  PaymentStatus,
  ProductCard,
  ProductDetail,
  ServiceabilityResponse,
  Ticket,
  Tracking,
  User,
  Variant,
} from '@sprynt/types';

import { fail } from '../errors';
import { categorySeeds, places, productImage, productSeeds, type ProductSeed } from './data';
import { distanceKm, indiaHour, iso, lerp, ulid } from './util';

export interface MockOptions {
  /** Random delay per call, to feel like a network. Default [150, 450] ms; tests use [0, 0]. */
  latencyMs?: [number, number];
  /** The OTP that signs in. Default "123456". */
  otp?: string;
  /** Default true: every location is served (the store sits about 1.5 km away). False: only within 6 km of Sector 18, Noida. */
  serviceableEverywhere?: boolean;
  /** Default true. False: the store is open 6 AM to 1 AM India time. */
  alwaysOpen?: boolean;
  /** "Delivering in X mins". Default 9. */
  etaMinutes?: number;
  /** 1 = an order takes the real ETA; 10 = ten times faster. Default 1. */
  orderSpeed?: number;
  /** Clock, for tests. */
  now?: () => number;
}

/** The seeded demo stores, with the same ULIDs as the backend seeders. The first is the default store. */
export const STORE_ID = '01J00000000000000000000001';
export const SECOND_STORE_ID = '01J00000000000000000000002';

interface MockStore {
  id: string;
  name: string;
  sellerName: string;
  /** Where it is when only fixed areas are served (`serviceableEverywhere: false`). */
  fixed: LatLng;
  radiusKm: number;
  /** Where it sits relative to the customer when every location is served. */
  offset: LatLng;
  /** The second store sells only part of the catalogue, a little dearer, with its own stock and cart. */
  sells: (seed: ProductSeed) => boolean;
  priceFactor: number;
}

export const STORES: MockStore[] = [
  { id: STORE_ID, name: 'Origin Items', sellerName: 'OriginItems', fixed: { lat: 28.5708, lng: 77.3261 }, radiusKm: 6, offset: { lat: 0.012, lng: 0.008 }, sells: () => true, priceFactor: 1 },
  {
    id: SECOND_STORE_ID,
    name: 'Giftkidukan',
    sellerName: 'Giftkidukan',
    fixed: { lat: 28.5355, lng: 77.391 },
    radiusKm: 3.5,
    offset: { lat: -0.018, lng: 0.011 },
    sells: (seed) => Number(seed.id.slice(1)) % 2 === 0,
    priceFactor: 1.05,
  },
];

export function storeById(id: string | null): MockStore | null {
  return STORES.find((s) => s.id === id) ?? null;
}

// Fee rules (paise)
const DELIVERY_FEE = 3000;
const FREE_DELIVERY_FROM = 19900;
const SMALL_CART_FEE = 2000;
const SMALL_CART_BELOW = 9900;
const HANDLING_FEE = 600;
const MAX_PER_ITEM = 8;
const PAYMENT_WINDOW_MS = 15 * 60_000;

/** When each status is reached, as a share of the whole delivery time. */
const STEPS: [OrderStatus, number][] = [
  ['accepted', 0.03],
  ['picking', 0.08],
  ['packed', 0.3],
  ['rider_assigned', 0.38],
  ['picked_up', 0.5],
  ['arriving', 0.85],
  ['delivered', 1],
];

const LABELS: Record<OrderStatus, string> = {
  placed: 'Order placed',
  accepted: 'Order accepted',
  picking: 'Picking your items',
  packed: 'Packed',
  rider_assigned: 'Rider on the way to the store',
  picked_up: 'On the way',
  arriving: 'Arriving now',
  delivered: 'Delivered',
  cancelled: 'Cancelled',
  refunded: 'Refunded',
};

const COUPONS = [
  { code: 'SPRYNT50', title: '₹50 off', description: '₹50 off on orders of ₹299 or more', min: 29900, off: 5000, firstOrderOnly: false },
  { code: 'FIRST100', title: '₹100 off your first order', description: 'First order only, on ₹199 or more', min: 19900, off: 10000, firstOrderOnly: true },
];

interface CartState {
  lines: Map<string, number>;
  coupon: string | null;
  tip: Paise;
  addressId: string | null;
  version: number;
}

interface OrderState {
  id: string;
  number: string;
  userId: string;
  items: CartItem[];
  bill: Bill;
  address: Address;
  storeId: string;
  store: LatLng;
  paymentMethod: PaymentMethod;
  paymentStatus: PaymentStatus;
  placedAt: number;
  /** When the store's clock started: on placing for COD, on payment for online. */
  clockStart: number | null;
  cancelledAt: number | null;
  rated: boolean;
  deliveryOtp: string;
  instructions: string | null;
  razorpayOrderId: string;
}

export class MockDb {
  readonly opt: Required<MockOptions>;
  private seq = 1000;
  readonly users = new Map<string, User>();
  readonly tokens = new Map<string, string>();
  readonly otpRequests = new Map<string, { phone: string; expiresAt: number }>();
  readonly addresses = new Map<string, Address[]>();
  readonly carts = new Map<string, CartState>();
  readonly orders = new Map<string, OrderState>();
  readonly tickets = new Map<string, Ticket & { userId: string }>();
  readonly devices = new Map<string, string>();
  readonly stock = new Map<string, number>();

  constructor(options: MockOptions = {}) {
    this.opt = {
      latencyMs: options.latencyMs ?? [150, 450],
      otp: options.otp ?? '123456',
      serviceableEverywhere: options.serviceableEverywhere ?? true,
      alwaysOpen: options.alwaysOpen ?? true,
      etaMinutes: options.etaMinutes ?? 9,
      orderSpeed: options.orderSpeed ?? 1,
      now: options.now ?? Date.now,
    };
    for (const store of STORES) for (const s of productSeeds) if (store.sells(s)) s.variants.forEach((v, i) => this.stock.set(stockKey(store.id, variantId(s, i)), v[5]));
  }

  now(): number {
    return this.opt.now();
  }

  nextId(prefix: string): string {
    return `${prefix}${++this.seq}`;
  }

  // ---------- store and location ----------

  /** Where a store is, as seen from a customer at `point`. */
  storeLocation(store: MockStore, point: LatLng): LatLng {
    return this.opt.serviceableEverywhere ? { lat: point.lat + store.offset.lat, lng: point.lng + store.offset.lng } : store.fixed;
  }

  covers(store: MockStore, point: LatLng): boolean {
    return distanceKm(point, this.storeLocation(store, point)) <= store.radiusKm;
  }

  /** Stores that deliver to the point, nearest first. */
  storesFor(point: LatLng): { store: MockStore; location: LatLng }[] {
    return STORES.filter((s) => this.covers(s, point))
      .map((store) => ({ store, location: this.storeLocation(store, point) }))
      .sort((a, b) => distanceKm(point, a.location) - distanceKm(point, b.location));
  }

  serviceable(point: LatLng): { ok: boolean; store: LatLng } {
    const first = this.storesFor(point)[0];
    return { ok: !!first, store: first?.location ?? point };
  }

  serviceability(point: LatLng): ServiceabilityResponse {
    const first = this.storesFor(point)[0];
    const open = this.isOpen();
    return {
      serviceable: !!first,
      store: first ? { id: first.store.id, name: first.store.name, location: first.location, opensAt: '06:00', closesAt: '01:00' } : null,
      etaMinutes: first && open ? this.opt.etaMinutes : null,
      isOpen: !!first && open,
      message: !first ? "We don't deliver here yet. We're growing fast!" : open ? null : 'Opens at 6:00 AM',
    };
  }

  nearby(point: LatLng): NearbyStore[] {
    if (!this.isOpen()) return [];
    return this.storesFor(point).map(({ store, location }, i) => ({
      id: store.id,
      name: store.name,
      location,
      opensAt: '06:00',
      closesAt: '01:00',
      etaMinutes: this.opt.etaMinutes + i * 4,
    }));
  }

  isOpen(): boolean {
    if (this.opt.alwaysOpen) return true;
    const h = indiaHour(this.now());
    return h >= 6 || h < 1;
  }

  nearestPlace(point: LatLng) {
    return [...places].sort((a, b) => distanceKm(point, a) - distanceKm(point, b))[0]!;
  }

  // ---------- catalogue ----------

  /** The products the store sells. */
  seedsAt(storeId: string): ProductSeed[] {
    const store = storeById(storeId);
    return store ? productSeeds.filter((s) => store.sells(s)) : [];
  }

  variant(seed: ProductSeed, i: number, storeId: string): Variant {
    const [label, netQuantity, unit, mrp, listPrice] = seed.variants[i]!;
    const factor = storeById(storeId)?.priceFactor ?? 1;
    const price = factor === 1 ? listPrice : Math.min(mrp, Math.round((listPrice * factor) / 100) * 100);
    const left = this.stock.get(stockKey(storeId, variantId(seed, i))) ?? 0;
    return {
      id: variantId(seed, i),
      label,
      netQuantity,
      unit,
      mrp,
      price,
      discountPercent: mrp > price ? Math.round(((mrp - price) / mrp) * 100) : 0,
      inStock: left > 0,
      maxQty: Math.min(MAX_PER_ITEM, Math.max(left, 0)),
      lowStockQty: left > 0 && left <= 5 ? left : null,
    };
  }

  card(seed: ProductSeed, storeId: string): ProductCard {
    const variants = seed.variants.map((_, i) => this.variant(seed, i, storeId));
    return {
      id: seed.id,
      name: seed.name,
      image: productImage(seed),
      defaultVariant: variants.find((v) => v.inStock) ?? variants[0]!,
      variantCount: variants.length,
      badge: seed.badge,
      isVeg: seed.isVeg,
    };
  }

  detail(seed: ProductSeed, storeId: string): ProductDetail {
    const parent = categorySeeds.find((c) => c.subs.some((s) => s.id === seed.sub));
    const details = [
      seed.shelfLife ? { label: 'Shelf life', value: seed.shelfLife } : null,
      { label: 'Country of origin', value: 'India' },
      seed.brand ? { label: 'Manufacturer', value: `${seed.brand} Foods Pvt Ltd (sample)` } : null,
      seed.isVeg !== null ? { label: 'FSSAI licence', value: '10000000000000 (sample)' } : null,
    ].filter((d): d is { label: string; value: string } => d !== null);
    return {
      id: seed.id,
      name: seed.name,
      brand: seed.brand,
      images: [productImage(seed)],
      variants: seed.variants.map((_, i) => this.variant(seed, i, storeId)),
      details,
      description: `${seed.name}${seed.brand ? ` by ${seed.brand}` : ''}. Sample product for the Sprynt mock catalogue.`,
      isVeg: seed.isVeg,
      seller: { id: `seller-${storeId}`, name: storeById(storeId)?.sellerName ?? 'OriginItems' },
      categoryId: parent?.id ?? seed.sub,
      similar: this.seedsAt(storeId)
        .filter((s) => s.sub === seed.sub && s.id !== seed.id)
        .map((s) => this.card(s, storeId)),
    };
  }

  /** A variant the store sells, or null. */
  findVariant(id: string, storeId: string): { seed: ProductSeed; index: number } | null {
    for (const seed of this.seedsAt(storeId)) {
      const index = seed.variants.findIndex((_, i) => variantId(seed, i) === id);
      if (index >= 0) return { seed, index };
    }
    return null;
  }

  // ---------- users ----------

  user(userId: string): User {
    const u = this.users.get(userId);
    if (!u) fail('unauthenticated', 'Please sign in again.');
    return u;
  }

  userAddresses(userId: string): Address[] {
    const list = this.addresses.get(userId) ?? [];
    this.addresses.set(userId, list);
    return list.map((a) => ({ ...a, serviceable: this.storesFor(a.location).length > 0 }));
  }

  hasOrders(userId: string): boolean {
    return [...this.orders.values()].some((o) => o.userId === userId && !o.cancelledAt);
  }

  // ---------- cart ----------

  cartKey(userId: string | null, deviceId: string, storeId: string): string {
    return `${userId ? `u:${userId}` : `g:${deviceId}`}|${storeId}`;
  }

  cartState(key: string): CartState {
    let c = this.carts.get(key);
    if (!c) {
      c = { lines: new Map(), coupon: null, tip: 0, addressId: null, version: 1 };
      this.carts.set(key, c);
    }
    return c;
  }

  /** On sign-in, the guest cart on this device moves into the customer's cart. */
  mergeGuestCart(deviceId: string, userId: string): void {
    for (const [key, guest] of [...this.carts]) {
      if (!key.startsWith(`g:${deviceId}|`) || guest.lines.size === 0) continue;
      const storeId = key.split('|')[1]!;
      const mine = this.cartState(this.cartKey(userId, deviceId, storeId));
      for (const [vid, qty] of guest.lines) mine.lines.set(vid, Math.min(MAX_PER_ITEM, (mine.lines.get(vid) ?? 0) + qty));
      mine.version++;
      this.carts.delete(key);
    }
  }

  setQty(c: CartState, storeId: string, variantIdValue: string, qty: number): void {
    const found = this.findVariant(variantIdValue, storeId);
    if (!found) fail('not_found', 'This item is no longer sold.');
    if (!Number.isInteger(qty) || qty < 0) fail('validation_failed', 'Quantity must be 0 or more.', { fields: { qty: ['Must be a whole number, 0 or more.'] } });
    const v = this.variant(found.seed, found.index, storeId);
    if (qty > 0 && !v.inStock) fail('out_of_stock', `${found.seed.name} is out of stock.`);
    if (qty > v.maxQty) fail('qty_limit', v.maxQty < MAX_PER_ITEM ? `Only ${v.maxQty} left in stock.` : `You can add up to ${MAX_PER_ITEM} of this item.`);
    if (qty === 0) c.lines.delete(variantIdValue);
    else c.lines.set(variantIdValue, qty);
    c.version++;
  }

  couponCheck(code: string, itemsTotal: Paise, userId: string | null): { ok: boolean; reason: string | null; off: Paise; title: string } {
    const c = COUPONS.find((x) => x.code === code.toUpperCase());
    if (!c) return { ok: false, reason: 'This code is not valid.', off: 0, title: '' };
    if (c.firstOrderOnly && userId && this.hasOrders(userId)) return { ok: false, reason: 'Only for your first order.', off: 0, title: c.title };
    if (itemsTotal < c.min) return { ok: false, reason: `Add ₹${Math.ceil((c.min - itemsTotal) / 100)} more to use this.`, off: 0, title: c.title };
    return { ok: true, reason: null, off: c.off, title: c.title };
  }

  coupons(itemsTotal: Paise, userId: string | null) {
    return COUPONS.map((c) => {
      const r = this.couponCheck(c.code, itemsTotal, userId);
      return { code: c.code, title: c.title, description: c.description, applicable: r.ok, reason: r.reason };
    });
  }

  buildCart(c: CartState, storeId: string, userId: string | null): Cart {
    const items: CartItem[] = [];
    const unavailableItems: CartItem[] = [];
    for (const [vid, qty] of c.lines) {
      const found = this.findVariant(vid, storeId);
      if (!found) continue;
      const v = this.variant(found.seed, found.index, storeId);
      const item: CartItem = {
        product: { id: found.seed.id, name: found.seed.name, image: productImage(found.seed) },
        variant: v,
        qty,
        lineTotal: v.price * qty,
        lineMrp: v.mrp * qty,
      };
      (v.inStock && qty <= v.maxQty ? items : unavailableItems).push(item);
    }

    const itemsTotal = items.reduce((s, i) => s + i.lineTotal, 0);
    const itemsMrp = items.reduce((s, i) => s + i.lineMrp, 0);
    const nudges: string[] = [];

    let coupon: Cart['coupon'] = null;
    if (c.coupon) {
      const r = this.couponCheck(c.coupon, itemsTotal, userId);
      if (r.ok) coupon = { code: c.coupon, title: r.title, discount: r.off };
      else nudges.push(`${c.coupon}: ${r.reason}`);
    }

    const address = c.addressId && userId ? (this.userAddresses(userId).find((a) => a.id === c.addressId) ?? null) : null;
    const bill = this.bill(itemsTotal, itemsMrp, coupon?.discount ?? 0, c.tip, items.length > 0);

    if (items.length > 0 && itemsTotal < SMALL_CART_BELOW) nudges.push(`Add ${rupees(SMALL_CART_BELOW - itemsTotal)} more to skip the ${rupees(SMALL_CART_FEE)} small-cart fee`);
    else if (items.length > 0 && itemsTotal < FREE_DELIVERY_FROM) nudges.push(`Add ${rupees(FREE_DELIVERY_FROM - itemsTotal)} more for free delivery`);

    let blockReason: string | null = null;
    if (items.length === 0) blockReason = 'Your cart is empty';
    else if (unavailableItems.length > 0) blockReason = 'Remove the items that are no longer available';
    else if (!this.isOpen()) blockReason = 'The store is closed right now. Opens at 6:00 AM';
    else if (address && !this.storeCovers(storeId, address.location)) blockReason = "This store doesn't deliver to the selected address";

    return {
      version: c.version,
      storeId,
      items,
      unavailableItems,
      itemCount: items.reduce((s, i) => s + i.qty, 0),
      bill,
      coupon,
      tip: c.tip,
      tipOptions: [2000, 3000, 5000],
      address,
      etaMinutes: this.opt.etaMinutes,
      nudges,
      canCheckout: blockReason === null,
      blockReason,
    };
  }

  bill(itemsTotal: Paise, itemsMrp: Paise, couponOff: Paise, tip: Paise, hasItems: boolean): Bill {
    if (!hasItems) return { lines: [], itemsMrp: 0, itemsTotal: 0, totalSavings: 0, grandTotal: 0 };
    const lines: BillLine[] = [{ code: 'items', label: 'Items total', amount: itemsTotal, waivedFrom: null, info: null }];
    const freeDelivery = itemsTotal >= FREE_DELIVERY_FROM;
    lines.push({
      code: 'delivery_fee',
      label: 'Delivery fee',
      amount: freeDelivery ? 0 : DELIVERY_FEE,
      waivedFrom: freeDelivery ? DELIVERY_FEE : null,
      info: `Free on orders of ${rupees(FREE_DELIVERY_FROM)} or more`,
    });
    if (itemsTotal < SMALL_CART_BELOW) {
      lines.push({ code: 'small_cart_fee', label: 'Small cart fee', amount: SMALL_CART_FEE, waivedFrom: null, info: `For orders below ${rupees(SMALL_CART_BELOW)}` });
    }
    lines.push({ code: 'handling_fee', label: 'Handling fee', amount: HANDLING_FEE, waivedFrom: null, info: 'Covers packing and store costs' });
    if (couponOff > 0) lines.push({ code: 'coupon', label: 'Coupon discount', amount: -Math.min(couponOff, itemsTotal), waivedFrom: null, info: null });
    if (tip > 0) lines.push({ code: 'tip', label: 'Rider tip', amount: tip, waivedFrom: null, info: 'All of it goes to your rider' });
    const grandTotal = lines.reduce((s, l) => s + l.amount, 0);
    const totalSavings = itemsMrp - itemsTotal + Math.min(couponOff, itemsTotal) + (freeDelivery ? DELIVERY_FEE : 0);
    return { lines, itemsMrp, itemsTotal, totalSavings, grandTotal };
  }

  // ---------- orders ----------

  /** Does the selected store deliver to this point? */
  storeCovers(storeId: string, point: LatLng): boolean {
    const store = storeById(storeId);
    return !!store && this.covers(store, point);
  }

  createOrder(input: { userId: string; storeId: string; cart: Cart; address: Address; method: PaymentMethod; instructions: string | null }): OrderState {
    const now = this.now();
    const o: OrderState = {
      id: ulid(now),
      number: `SP-${48000 + this.orders.size + 1}`,
      userId: input.userId,
      items: input.cart.items,
      bill: input.cart.bill,
      address: input.address,
      storeId: input.storeId,
      store: this.storeLocation(storeById(input.storeId)!, input.address.location),
      paymentMethod: input.method,
      paymentStatus: 'pending',
      placedAt: now,
      clockStart: input.method === 'cod' ? now : null,
      cancelledAt: null,
      rated: false,
      deliveryOtp: String(1000 + Math.floor(Math.random() * 9000)),
      instructions: input.instructions,
      razorpayOrderId: `order_mock${Math.floor(Math.random() * 1e10)}`,
    };
    for (const i of o.items) this.moveStock(o.storeId, i.variant.id, -i.qty);
    this.orders.set(o.id, o);
    return o;
  }

  moveStock(storeId: string, variantIdValue: string, by: number): void {
    const key = stockKey(storeId, variantIdValue);
    this.stock.set(key, (this.stock.get(key) ?? 0) + by);
  }

  order(id: string, userId: string): OrderState {
    const o = this.orders.get(id);
    if (!o || o.userId !== userId) fail('not_found', 'Order not found.');
    return o;
  }

  private totalMs(): number {
    return (this.opt.etaMinutes * 60_000) / this.opt.orderSpeed;
  }

  /** Works out where the order is now, and closes unpaid online orders after the payment window. */
  status(o: OrderState): OrderStatus {
    if (o.cancelledAt) return 'cancelled';
    const now = this.now();
    if (o.clockStart === null) {
      if (now - o.placedAt > PAYMENT_WINDOW_MS) {
        this.cancel(o, o.placedAt + PAYMENT_WINDOW_MS);
        return 'cancelled';
      }
      return 'placed';
    }
    const f = (now - o.clockStart) / this.totalMs();
    let s: OrderStatus = 'placed';
    for (const [step, at] of STEPS) if (f >= at) s = step;
    if (s === 'delivered' && o.paymentMethod === 'cod') o.paymentStatus = 'paid';
    return s;
  }

  cancel(o: OrderState, at = this.now()): void {
    o.cancelledAt = at;
    // Back to the store the order came from, whichever store the customer has picked now
    for (const i of o.items) this.moveStock(o.storeId, i.variant.id, i.qty);
    if (o.paymentStatus === 'paid') o.paymentStatus = 'refunded';
  }

  summary(o: OrderState): OrderSummary {
    const status = this.status(o);
    const deliveredAt = status === 'delivered' && o.clockStart !== null ? iso(o.clockStart + this.totalMs()) : null;
    return {
      id: o.id,
      number: o.number,
      status,
      statusLabel: LABELS[status],
      placedAt: iso(o.placedAt),
      deliveredAt,
      grandTotal: o.bill.grandTotal,
      itemCount: o.items.reduce((s, i) => s + i.qty, 0),
      thumbnails: o.items.slice(0, 4).map((i) => i.product.image),
      canReorder: o.items.length > 0,
    };
  }

  full(o: OrderState): Order {
    const s = this.summary(o);
    const timeline: Order['timeline'] = [{ status: 'placed', label: LABELS.placed, at: iso(o.placedAt) }];
    if (o.clockStart !== null) {
      for (const [step, at] of STEPS) {
        const when = o.clockStart + at * this.totalMs();
        if (when > this.now() || (o.cancelledAt && when > o.cancelledAt)) break;
        timeline.push({ status: step, label: LABELS[step], at: iso(when) });
      }
    }
    if (o.cancelledAt) timeline.push({ status: 'cancelled', label: LABELS.cancelled, at: iso(o.cancelledAt) });
    const riderOn = ['rider_assigned', 'picked_up', 'arriving'].includes(s.status);
    const paidOnline = o.paymentMethod !== 'cod' && o.paymentStatus === 'refunded';
    return {
      ...s,
      items: o.items,
      bill: o.bill,
      address: o.address,
      paymentMethod: o.paymentMethod,
      paymentStatus: o.paymentStatus,
      deliveryOtp: riderOn ? o.deliveryOtp : null,
      deliveryInstructions: o.instructions,
      timeline,
      canCancel: ['placed', 'accepted', 'picking'].includes(s.status),
      canRate: s.status === 'delivered' && !o.rated,
      invoiceUrl: s.status === 'delivered' ? `https://example.invalid/invoices/${o.number}.pdf` : null,
      refund: paidOnline ? { amount: o.bill.grandTotal, status: 'processing', toMethod: 'Original payment method' } : null,
    };
  }

  tracking(o: OrderState): Tracking {
    const status = this.status(o);
    const total = this.totalMs();
    const elapsed = o.clockStart === null ? 0 : this.now() - o.clockStart;
    const live = !['delivered', 'cancelled', 'refunded'].includes(status);
    const hasRider = ['rider_assigned', 'picked_up', 'arriving', 'delivered'].includes(status);
    const pickedAt = 0.5 * total;
    const riderAt = status === 'delivered' ? o.address.location : elapsed < pickedAt ? o.store : lerp(o.store, o.address.location, (elapsed - pickedAt) / (total - pickedAt));
    return {
      orderId: o.id,
      status,
      statusLabel: LABELS[status],
      etaMinutes: live ? Math.max(1, Math.ceil((total - elapsed) / 60_000 / 1)) : null,
      store: o.store,
      destination: o.address.location,
      rider: hasRider
        ? { name: 'Ravi K.', photo: null, callNumber: '+91 80 4718 2210', location: riderAt, locationAt: iso(this.now()) }
        : null,
    };
  }
}

export function stockKey(storeId: string, variantIdValue: string): string {
  return `${storeId}|${variantIdValue}`;
}

export function variantId(seed: ProductSeed, i: number): string {
  return `${seed.id}-${String.fromCharCode(97 + i)}`;
}

function rupees(p: Paise): string {
  return `₹${Math.ceil(p / 100)}`;
}
