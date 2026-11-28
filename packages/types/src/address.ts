import type { Id, LatLng } from './common';

export type AddressLabel = 'home' | 'work' | 'other';

export interface Address {
  id: Id;
  label: AddressLabel;
  /** Shown when label is "other", e.g. "Mom's place". */
  customLabel: string | null;
  /** Flat / house no., floor, building */
  houseDetails: string;
  /** Area / street, usually filled from the map pin. */
  area: string;
  landmark: string | null;
  city: string;
  state: string;
  postalCode: string;
  /** The map pin. Serviceability is checked against this point. */
  location: LatLng;
  /** Person receiving the order (may differ from the account holder). */
  receiverName: string;
  receiverPhone: string;
  isDefault: boolean;
  /** Worked out by the server on every read: is the pin inside a store's delivery area right now? */
  serviceable: boolean;
}

// POST /addresses   PATCH /addresses/{id} (any subset)
export type AddressInput = Omit<Address, 'id' | 'serviceable'>;
