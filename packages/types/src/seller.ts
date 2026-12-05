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
