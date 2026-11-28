import type { Id, Paise } from './common';
import type { ProductCard, Variant } from './catalog';
import type { Address } from './address';

/**
 * The cart lives on the server, per customer and store (guests: per device id until sign-in, then merged).
 * Every cart call returns the whole cart, so the floating cart bar and the cart page stay in step.
 */
export interface Cart {
  /** Goes up on every change. Sent back when placing the order, so the customer pays what they saw. */
  version: number;
  storeId: Id;
  items: CartItem[];
  /** Items that can't be bought any more (out of stock, removed). Shown greyed out with "Remove". */
  unavailableItems: CartItem[];
  /** Total units, for the floating cart bar. */
  itemCount: number;
  bill: Bill;
  coupon: AppliedCoupon | null;
  /** Rupee tip chosen for the rider; 0 when none. */
  tip: Paise;
  /** Preset tip buttons, e.g. [2000, 3000, 5000]. */
  tipOptions: Paise[];
  address: Address | null;
  etaMinutes: number | null;
  /** Things to nudge, e.g. "Add ₹49 more to save the ₹25 small-cart fee". */
  nudges: string[];
  /** False with a reason when checkout must be blocked (store closed, below the minimum, address not serviceable…). */
  canCheckout: boolean;
  blockReason: string | null;
}

export interface CartItem {
  product: Pick<ProductCard, 'id' | 'name' | 'image'>;
  variant: Variant;
  qty: number;
  /** price × qty */
  lineTotal: Paise;
  lineMrp: Paise;
}

/** One row on the bill. `waivedFrom` set = show it struck out ("~₹25~ FREE"). */
export interface BillLine {
  code: 'items' | 'delivery_fee' | 'small_cart_fee' | 'handling_fee' | 'surge_fee' | 'coupon' | 'tip';
  label: string;
  amount: Paise;
  waivedFrom: Paise | null;
  /** Small "i" note, e.g. why a surge fee applies. */
  info: string | null;
}

export interface Bill {
  lines: BillLine[];
  itemsMrp: Paise;
  itemsTotal: Paise;
  /** MRP savings + coupon + waived fees, for "You saved ₹X". */
  totalSavings: Paise;
  /** What the customer pays. */
  grandTotal: Paise;
}

export interface AppliedCoupon {
  code: string;
  title: string;
  discount: Paise;
}

// PUT /cart/items/{variantId}   body: { qty }   (qty 0 removes it)
export interface SetCartItemRequest {
  qty: number;
}

// POST /cart/coupon
export interface ApplyCouponRequest {
  code: string;
}

// PUT /cart/tip
export interface SetTipRequest {
  tip: Paise;
}

// PUT /cart/address
export interface SetCartAddressRequest {
  addressId: Id;
}

// GET /coupons   (offers the customer can pick from the cart)
export interface Coupon {
  code: string;
  title: string;
  description: string;
  /** Whether it works on the current cart; if not, why ("Add ₹120 more"). */
  applicable: boolean;
  reason: string | null;
}
