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
