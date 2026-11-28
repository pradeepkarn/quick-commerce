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
  Paise,
  PaymentMethod,
  PaymentStatus,
  ProductCard,
  ProductDetail,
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

export const STORE_ID = 'store-1';
const FIXED_STORE: LatLng = { lat: 28.5708, lng: 77.3261 };
const SERVICE_RADIUS_KM = 6;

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
    for (const s of productSeeds) s.variants.forEach((v, i) => this.stock.set(variantId(s, i), v[5]));
  }

  now(): number {
    return this.opt.now();
  }

  nextId(prefix: string): string {
    return `${prefix}${++this.seq}`;
  }

  // ---------- store and location ----------

  serviceable(point: LatLng): { ok: boolean; store: LatLng } {
    if (this.opt.serviceableEverywhere) return { ok: true, store: { lat: point.lat + 0.012, lng: point.lng + 0.008 } };
    return { ok: distanceKm(point, FIXED_STORE) <= SERVICE_RADIUS_KM, store: FIXED_STORE };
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

  variant(seed: ProductSeed, i: number): Variant {
    const [label, netQuantity, unit, mrp, price] = seed.variants[i]!;
    const left = this.stock.get(variantId(seed, i)) ?? 0;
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

  card(seed: ProductSeed): ProductCard {
    const variants = seed.variants.map((_, i) => this.variant(seed, i));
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

  detail(seed: ProductSeed): ProductDetail {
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
      variants: seed.variants.map((_, i) => this.variant(seed, i)),
      details,
      description: `${seed.name}${seed.brand ? ` by ${seed.brand}` : ''}. Sample product for the Sprynt mock catalogue.`,
      isVeg: seed.isVeg,
      seller: { id: 'seller-originitems', name: 'OriginItems' },
      categoryId: parent?.id ?? seed.sub,
      similar: productSeeds.filter((s) => s.sub === seed.sub && s.id !== seed.id).map((s) => this.card(s)),
    };
  }

  findVariant(id: string): { seed: ProductSeed; index: number } | null {
    for (const seed of productSeeds) {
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
    return list.map((a) => ({ ...a, serviceable: this.serviceable(a.location).ok }));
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

  setQty(c: CartState, variantIdValue: string, qty: number): void {
    const found = this.findVariant(variantIdValue);
    if (!found) fail('not_found', 'This item is no longer sold.');
    if (!Number.isInteger(qty) || qty < 0) fail('validation_failed', 'Quantity must be 0 or more.', { fields: { qty: ['Must be a whole number, 0 or more.'] } });
    const v = this.variant(found.seed, found.index);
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
      const found = this.findVariant(vid);
      if (!found) continue;
      const v = this.variant(found.seed, found.index);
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
    else if (address && !address.serviceable) blockReason = "We don't deliver to this address yet";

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

  createOrder(input: { userId: string; cart: Cart; address: Address; method: PaymentMethod; instructions: string | null }): OrderState {
    const now = this.now();
    const o: OrderState = {
      id: ulid(now),
      number: `SP-${48000 + this.orders.size + 1}`,
      userId: input.userId,
      items: input.cart.items,
      bill: input.cart.bill,
      address: input.address,
      store: this.serviceable(input.address.location).store,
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
    for (const i of o.items) this.stock.set(i.variant.id, (this.stock.get(i.variant.id) ?? 0) - i.qty);
    this.orders.set(o.id, o);
    return o;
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
    for (const i of o.items) this.stock.set(i.variant.id, (this.stock.get(i.variant.id) ?? 0) + i.qty);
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

export function variantId(seed: ProductSeed, i: number): string {
  return `${seed.id}-${String.fromCharCode(97 + i)}`;
}

function rupees(p: Paise): string {
  return `₹${Math.ceil(p / 100)}`;
}
