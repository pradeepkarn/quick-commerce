import type { Id, Image, Paise } from './common';

export interface SellerDashboard {
  storeName: string;
  activeListings: number;
  pausedListings: number;
  lowStockCount: number;
  outOfStockCount: number;
  appOrdersCount: number;
}

export interface SellerListingItem {
  listingId: Id;
  productId: Id;
  variantId: Id;
  title: string;
  variantLabel: string;
  barcode: string | null;
  sku: string;
  image: Image;
  mrp: Paise;
  price: Paise;
  stock: number;
  status: 'active' | 'paused' | 'inactive';
  /** New products wait for admin QC before customers can buy them. */
  qcStatus: 'approved' | 'qc_pending' | 'draft' | 'rejected';
  /** Declarations are required and missing: the merchant declares origin and licences on the web before it sells. */
  needsDeclaration: boolean;
}

// POST /seller/listings   (list an approved catalogue product, found by barcode, in the selected store)
export interface AddSellerListingRequest {
  variantId: Id;
  mrp: Paise;
  price: Paise;
  stock: number;
  maxPerOrder?: number;
}

// GET /seller/onboarding   (applicants sign in to see this; staff get status "staff")
export interface SellerOnboarding {
  status: 'staff' | 'draft' | 'pending' | 'approved' | 'rejected' | 'suspended';
  businessName: string | null;
  rejectionReason: string | null;
  storeCount: number;
  /** Has a store to work in: false means show this status screen instead of the dashboard. */
  canWork: boolean;
  /** Application, KYC and store setup happen on the web panel. */
  webUrl: string;
}

// GET/POST/DELETE /seller/riders   (owner only: the merchant's own riders, shared by its stores)
export interface SellerRider {
  id: Id;
  name: string;
  phone: string;
  vehicleType: string;
  isActive: boolean;
  isOnline: boolean;
}

export interface AddSellerRiderRequest {
  /** The rider's mobile number; they sign in to the rider app with it. */
  phone: string;
  vehicleType?: 'bike' | 'scooter' | 'cycle' | 'ev';
}

// GET /seller/billing   (owner only, read-only; plans are managed on the website)
export interface SellerBilling {
  plan: {
    name: string;
    status: 'trialing' | 'active' | 'past_due' | 'lapsed' | 'cancelled' | 'complimentary';
    statusLabel: string;
    /** Before GST. */
    monthlyPrice: Paise;
    trialEndsAt: string | null;
    paidUntil: string | null;
    /** Payment due: selling continues until then. */
    graceEndsAt: string | null;
    /** Unpaid after the grace days (or cancelled): stores hidden from customers, only open orders can be finished. */
    sellingPaused: boolean;
  } | null;
  /** Each plan limit with what is used; allowed null = unlimited. */
  usage: { key: string; label: string; used: number; allowed: number | null }[];
}

// GET /seller/payouts   (owner only, read-only)
export interface SellerPayouts {
  balance: { onHold: Paise; eligible: Paise; inPayout: Paise; lifetimePaid: Paise; carriedNegative: Paise };
  settlements: {
    id: Id;
    orderNumber: string | null;
    gross: Paise;
    deductions: Paise;
    net: Paise;
    status: 'pending' | 'on_hold' | 'eligible' | 'in_payout' | 'paid';
    holdUntil: string | null;
    paidAt: string | null;
    createdAt: string;
  }[];
  payouts: { id: Id; net: Paise; status: 'draft' | 'processing' | 'paid' | 'failed'; bankAccount: string; utr: string | null; paidAt: string | null; createdAt: string }[];
  /** Full statement and fee invoices on the web panel. */
  webUrl: string;
}

/** Owner: every store of the merchant. Manager: products, stock and orders. Picker: picks and packs orders. */
export type SellerStoreRole = 'owner' | 'manager' | 'picker';

// GET /seller/stores   (the stores this account works in; send the chosen one as X-Store-Id)
export interface SellerStore {
  id: Id;
  name: string;
  role: SellerStoreRole;
  isOpen: boolean;
}

// GET /seller/stores/{storeId}/staff   (owner only)
export interface SellerStaffMember {
  userId: Id;
  name: string | null;
  phone: string;
  role: SellerStoreRole;
}

export interface GrantSellerStaffRequest {
  /** The mobile number of an account that has signed in once. */
  phone: string;
  role: 'manager' | 'picker';
}

export interface UpdateSellerListingRequest {
  mrp?: Paise;
  price?: Paise;
  stock?: number;
  status?: 'active' | 'paused';
}

export interface SellerBarcodeLookupResponse {
  barcode: string;
  listing: SellerListingItem | null;
  catalogProduct: {
    productId: Id;
    variantId: Id;
    title: string;
    variantLabel: string;
    image: Image;
  } | null;
}

export interface SellerProductType {
  id: Id;
  name: string;
  slug: string;
  categoryName: string;
  requiresFssai: boolean;
}

export type SellerProductFilter = 'all' | 'active' | 'low_stock' | 'out_of_stock' | 'paused';

export interface SellerOrderSummary {
  id: Id;
  orderNumber: string;
  status: string;
  statusLabel?: string;
  nextStatus: string | null;
  nextStatusLabel?: string | null;
  paymentMethod: string;
  paymentStatus: string;
  grandTotal: Paise;
  itemCount: number;
  customerName: string;
  customerPhone: string;
  addressLine: string;
  items: { name: string; variantLabel: string; qty: number; lineTotal: Paise }[];
  placedAt: string;
}

export interface CreateSellerProductRequest {
  verticalId: Id;
  title: string;
  brandName?: string;
  foodMark?: 'veg' | 'non_veg' | 'egg' | null;
  barcode?: string;
  netQuantity: number;
  netQuantityUnit: 'g' | 'kg' | 'ml' | 'l' | 'count' | 'pack';
  mrp: Paise;
  price: Paise;
  stock: number;
  maxPerOrder?: number;
  description?: string;
}
