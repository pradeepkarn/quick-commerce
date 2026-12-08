import type { Id, Image, Page, Paise } from './common';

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
  /** True only for the merchant who created this product (can edit shared facts). */
  canEdit?: boolean;
  missingDetails?: string[];
  note?: string | null;
  photos?: { id: Id; url: string; thumbUrl: string }[];
}

export interface SellerProductImage {
  id: Id;
  url: string;
  thumbUrl: string;
  isPrimary: boolean;
  status: 'live' | 'pending_add' | 'pending_remove';
}

export interface SellerProductDetail {
  id: Id;
  title: string;
  genericName: string;
  brandName: string;
  foodMark: 'veg' | 'non_veg' | 'egg' | null;
  netQuantity: number;
  netQuantityUnit: CreateSellerProductRequest['netQuantityUnit'];
  description: string;
  qcStatus: 'approved' | 'qc_pending' | 'draft' | 'rejected';
  editPending: boolean;
  rejectionReason: string | null;
  editRejectedReason: string | null;
  missingDetails: string[];
  requiresFssai: boolean;
  images: SellerProductImage[];
}

export interface UpdateSellerProductRequest {
  title?: string;
  genericName?: string;
  brandName?: string;
  foodMark?: 'veg' | 'non_veg' | 'egg' | null;
  netQuantity?: number;
  netQuantityUnit?: CreateSellerProductRequest['netQuantityUnit'];
  description?: string;
  removeImageIds?: Id[];
  primaryImageId?: Id;
  photoReadId?: Id;
  resubmit?: boolean;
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
  note?: string | null;
}

export type SellerBarcodeState = 'none' | 'approved' | 'pending' | 'rejected';

export interface SellerBarcodeLookupResponse {
  barcode: string;
  state: SellerBarcodeState;
  mine: boolean;
  listing: SellerListingItem | null;
  catalogProduct: {
    productId: Id;
    variantId: Id;
    title: string;
    variantLabel: string;
    image: Image;
  } | null;
  missingDetails: string[];
  rejectionReason: string | null;
}

/** One listable size from the shared catalogue (GET /seller/catalogue, docs/prompts/catalogue-templates.md T1). */
export interface SellerCatalogueItem {
  productId: Id;
  variantId: Id;
  title: string;
  /** e.g. "52 g" */
  variantLabel: string;
  brand: { id: Id; name: string } | null;
  /** The top category, e.g. "Snacks" */
  categoryName: string;
  barcode: string | null;
  image: Image;
  /** The highest MRP stores list it at now: a starting point for this store's MRP. Null when nobody lists it */
  mrpHint: Paise | null;
  /** This store already sells it */
  inStore: boolean;
  listingId: Id | null;
}

export interface SellerCatalogueFacet {
  id: Id;
  name: string;
  /** Sizes matching the search */
  count: number;
}

/** A catalogue page. `facets` only on the first page (no cursor). */
export interface SellerCataloguePage extends Page<SellerCatalogueItem> {
  facets: { brands: SellerCatalogueFacet[]; categories: SellerCatalogueFacet[] } | null;
}

/** What a store says is wrong with a shared product ("Something wrong?", T5) */
export type SellerCatalogueReportField = 'name' | 'size' | 'photo' | 'barcode' | 'veg_mark' | 'other';

/** open until admin marks it fixed or not_changed */
export type SellerCatalogueReportStatus = 'open' | 'fixed' | 'not_changed';

export interface ReportCatalogueRequest {
  field: SellerCatalogueReportField;
  /** 3 to 300 characters */
  message: string;
  /** The pack size the seller was looking at, when known */
  variantId?: Id | null;
}

export interface SellerCatalogueReport {
  id: Id;
  productId: Id;
  productTitle: string;
  /** e.g. "52 g"; null when the report is about the product as a whole */
  variantLabel: string | null;
  image: Image;
  field: SellerCatalogueReportField;
  message: string;
  status: SellerCatalogueReportStatus;
  /** Admin's note to the store, once resolved */
  adminNote: string | null;
  createdAt: string;
  resolvedAt: string | null;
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
  genericName?: string;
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
  /** Snap to add: the read whose photos become this product's photos */
  photoReadId?: Id;
  keepReadPhotoIndexes?: number[];
  primaryIndex?: number;
}

/** Snap to add (T6): is AI pack reading on, and how many reads this seller has left today. */
export interface SellerPhotoReadStatus {
  enabled: boolean;
  remainingToday: number;
  maxPhotos: number;
}

/** One field read off the pack: null when it was not printed or not readable; sure is false for unclear print. */
export interface SellerPackField<T> {
  value: T | null;
  sure: boolean;
}

export interface SellerPackFields {
  brand: SellerPackField<string>;
  name: SellerPackField<string>;
  genericName: SellerPackField<string>;
  netQuantity: SellerPackField<number>;
  netQuantityUnit: SellerPackField<CreateSellerProductRequest['netQuantityUnit']>;
  /** Printed MRP, in paise */
  mrp: SellerPackField<Paise>;
  foodMark: SellerPackField<'veg' | 'non_veg' | 'egg'>;
  fssaiLicence: SellerPackField<string>;
  ingredients: SellerPackField<string>;
  allergens: SellerPackField<string>;
  manufacturerName: SellerPackField<string>;
  manufacturerAddress: SellerPackField<string>;
  packerName: SellerPackField<string>;
  packerAddress: SellerPackField<string>;
  /** ISO 3166 2-letter code, e.g. IN */
  countryOfOrigin: SellerPackField<string>;
  shelfLife: SellerPackField<string>;
  barcode: SellerPackField<string>;
  /** One of GET /seller/product-types */
  productTypeId: SellerPackField<Id>;
}

export interface SellerPackRead {
  /** Send as photoReadId when creating the product: its photos become the product's photos. */
  readId: Id;
  fields: SellerPackFields;
  photos: string[];
}

/** Multipart form: photos[] (1 to maxPhotos images, JPG/PNG/WebP, under 8 MB each). */
export type ReadPackPhotosForm = FormData;
