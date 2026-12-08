import type { Id, Image, Paise } from './common';

export type NetQuantityUnit = 'g' | 'kg' | 'ml' | 'l' | 'pc' | 'pack';

export interface Category {
  id: Id;
  name: string;
  image: Image;
  /** Sub-categories shown in the left rail of a category page. Empty for a leaf. */
  children: Category[];
}

/** One buyable size or pack, e.g. "500 g". The cart is keyed by variant. */
export interface Variant {
  id: Id;
  /** e.g. "500 g", "Pack of 6" */
  label: string;
  netQuantity: number;
  unit: NetQuantityUnit;
  mrp: Paise;
  price: Paise;
  /** Whole percent off MRP, 0 when none. */
  discountPercent: number;
  inStock: boolean;
  /** Most the customer may add in one order. */
  maxQty: number;
  /** Set when stock is low, to show "Only 3 left". */
  lowStockQty: number | null;
}

/** A product as it shows on a card in a grid or rail. */
export interface ProductCard {
  id: Id;
  name: string;
  image: Image;
  /** The variant shown on the card and added by its "Add" button. */
  defaultVariant: Variant;
  /** More than 1 means the "Add" button opens a size picker. */
  variantCount: number;
  /** Small tag on the card, e.g. "Bestseller". */
  badge: string | null;
  isVeg: boolean | null;
}

// GET /products/{id}
export interface ProductDetail {
  id: Id;
  name: string;
  brand: string | null;
  images: Image[];
  variants: Variant[];
  /** Label/value rows: "Shelf life", "Country of origin", "FSSAI licence", "Manufacturer" … */
  details: { label: string; value: string }[];
  description: string | null;
  storeNote?: string | null;
  isVeg: boolean | null;
  /** Who sells it. OriginItems at launch; other sellers when the owner switches them on. */
  seller: { id: Id; name: string };
  categoryId: Id;
  /** "You might also like" rail. */
  similar: ProductCard[];
}

export type ProductSort = 'relevance' | 'price_asc' | 'price_desc' | 'discount' | 'newest';

// GET /categories/{id}/products?subCategoryId=&sort=&cursor=
// GET /search?q=&sort=&cursor=
export interface ProductListQuery {
  subCategoryId?: Id;
  sort?: ProductSort;
  cursor?: string;
}

// GET /search/suggest?q=
export interface SearchSuggestResponse {
  /** Text completions, e.g. "milk", "milk bread". */
  terms: string[];
  products: ProductCard[];
}

// GET /search/trending
export interface TrendingSearchesResponse {
  terms: string[];
}
