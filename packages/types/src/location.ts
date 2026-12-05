import type { Id, LatLng } from './common';

// GET /serviceability?lat=&lng=
export interface ServiceabilityResponse {
  serviceable: boolean;
  /** The dark store that will deliver here. Null when not serviceable. */
  store: StoreSummary | null;
  /** "Delivering in X mins" for this point right now. Null when not serviceable or closed. */
  etaMinutes: number | null;
  /** Open now? A closed store still shows the catalogue, with ordering off. */
  isOpen: boolean;
  /** For example "Opens at 6:00 AM" or "We don't deliver here yet". */
  message: string | null;
}

export interface StoreSummary {
  id: Id;
  name: string;
  location: LatLng;
  /** Times in India time, "06:00" to "01:00" (closing after midnight is allowed). */
  opensAt: string;
  closesAt: string;
}

// GET /stores/nearby?lat=&lng=   (open stores that deliver here, nearest first, to switch between them)
export interface NearbyStore extends StoreSummary {
  /** "Delivering in X mins" from this store to the point. */
  etaMinutes: number;
}

// GET /geo/reverse?lat=&lng=   (fills the address form after the map pin moves)
export interface ReverseGeocodeResponse {
  /** e.g. "Sector 18, Noida" */
  title: string;
  /** Full line from the map provider. */
  formatted: string;
  city: string;
  state: string;
  postalCode: string;
}

// GET /geo/autocomplete?q=&lat=&lng=
export interface PlaceSuggestion {
  placeId: string;
  title: string;
  subtitle: string;
}

// GET /geo/place/{placeId}
export interface PlaceDetail extends ReverseGeocodeResponse {
  location: LatLng;
}
