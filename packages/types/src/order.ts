import type { Id, Image, IsoDateTime, LatLng, Paise, Ulid } from './common';
import type { Address } from './address';
import type { Bill, CartItem } from './cart';

/** The order's journey, in order. `cancelled` and `refunded` can end it early. */
export type OrderStatus =
  | 'placed'
  | 'accepted'
  | 'picking'
  | 'packed'
  | 'rider_assigned'
  | 'picked_up'
  | 'arriving'
  | 'delivered'
  | 'cancelled'
  | 'refunded';

export type PaymentMethod = 'upi' | 'card' | 'netbanking' | 'wallet' | 'cod';

export type PaymentStatus = 'pending' | 'paid' | 'failed' | 'refunded' | 'partially_refunded';

/** A GST tax invoice issued at delivery: one per seller for the goods, one from the platform for its fees. */
export interface OrderInvoice {
  id: Ulid;
  kind: 'goods' | 'fees';
  number: string;
  /** YYYY-MM-DD */
  date: string;
  supplierName: string;
  total: Paise;
  /** Signed link to view or print it; valid for 7 days, ask again for a fresh one. */
  url: string;
}

export interface OrderSummary {
  id: Ulid;
  /** Short number for the customer and support, e.g. "SP-48213". */
  number: string;
  status: OrderStatus;
  statusLabel: string;
  placedAt: IsoDateTime;
  deliveredAt: IsoDateTime | null;
  grandTotal: Paise;
  itemCount: number;
  /** Up to 4 thumbnails for the order list. */
  thumbnails: Image[];
  canReorder: boolean;
}

export interface Order extends OrderSummary {
  items: CartItem[];
  bill: Bill;
  address: Address;
  paymentMethod: PaymentMethod;
  paymentStatus: PaymentStatus;
  /** 4-digit code the customer tells the rider at the door. Shown once the rider is assigned. */
  deliveryOtp: string | null;
  deliveryInstructions: string | null;
  timeline: { status: OrderStatus; label: string; at: IsoDateTime }[];
  canCancel: boolean;
  canRate: boolean;
  invoiceUrl: string | null;
  refund: { amount: Paise; status: 'processing' | 'done'; toMethod: string } | null;
}

// POST /orders
export interface PlaceOrderRequest {
  /** The `Cart.version` the customer saw. A different version gets `cart_changed`. */
  cartVersion: number;
  addressId: Id;
  paymentMethod: PaymentMethod;
  deliveryInstructions?: string;
  /** e.g. "Don't ring the bell" ticks */
  dontRingBell?: boolean;
  leaveAtDoor?: boolean;
}

export interface PlaceOrderResponse {
  order: Order;
  /** Present for online methods: open Razorpay checkout with these. Null for COD. */
  razorpay: {
    keyId: string;
    razorpayOrderId: string;
    amount: Paise;
    currency: 'INR';
    prefill: { name: string | null; contact: string; email: string | null };
  } | null;
}

// POST /orders/{id}/payment/verify   (after Razorpay checkout returns)
export interface VerifyPaymentRequest {
  razorpayPaymentId: string;
  razorpayOrderId: string;
  razorpaySignature: string;
}

// POST /orders/{id}/payment/retry   → PlaceOrderResponse['razorpay']

// POST /orders/{id}/cancel
export interface CancelOrderRequest {
  reasonCode: 'ordered_by_mistake' | 'changed_mind' | 'delivery_too_slow' | 'wrong_address' | 'other';
  note?: string;
}

// POST /orders/{id}/rating
export interface RateOrderRequest {
  /** 1 to 5 */
  deliveryRating: number;
  itemsRating?: number;
  comment?: string;
}

// GET /orders/{id}/tracking   (poll every 15 s, or listen on the realtime channel below)
export interface Tracking {
  orderId: Ulid;
  status: OrderStatus;
  statusLabel: string;
  /** "Arriving in 6 mins" */
  etaMinutes: number | null;
  store: LatLng;
  destination: LatLng;
  rider: {
    name: string;
    photo: Image | null;
    /** Masked number for calling through the platform, not the rider's real one. */
    callNumber: string;
    location: LatLng | null;
    locationAt: IsoDateTime | null;
  } | null;
}

/**
 * Realtime: private channel `order.{orderId}` (auth with the same Bearer token).
 * Events:
 * - `status.changed`  → { status, statusLabel, etaMinutes, at }
 * - `rider.location`  → { lat, lng, at, etaMinutes }
 */
export type TrackingEvent =
  | { event: 'status.changed'; data: { status: OrderStatus; statusLabel: string; etaMinutes: number | null; at: IsoDateTime } }
  | { event: 'rider.location'; data: LatLng & { at: IsoDateTime; etaMinutes: number | null } };
