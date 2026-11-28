import type { Id, Image } from './common';
import type { Category, ProductCard } from './catalog';

/** Where a banner or tile takes the customer. */
export type Link =
  | { type: 'category'; categoryId: Id; subCategoryId?: Id }
  | { type: 'product'; productId: Id }
  | { type: 'search'; query: string }
  | { type: 'collection'; collectionId: Id }
  | { type: 'url'; url: string };

/** The home page is a list of sections, drawn in order. Unknown `type`s are skipped by the app. */
export type HomeSection =
  | { type: 'banners'; id: Id; items: { image: Image; link: Link }[] }
  | { type: 'categoryGrid'; id: Id; title: string; categories: Category[] }
  | { type: 'productRail'; id: Id; title: string; seeAll: Link | null; products: ProductCard[] }
  | { type: 'offerStrip'; id: Id; text: string; link: Link | null };

// GET /home   (needs X-Store-Id)
export interface HomeResponse {
  sections: HomeSection[];
}

// GET /collections/{id}?cursor=   (a "see all" list from a rail or banner)
export interface CollectionHeader {
  id: Id;
  title: string;
  banner: Image | null;
}
