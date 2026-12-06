import * as Location from 'expo-location';
import { Platform } from 'react-native';

import { isApiError } from '@sprynt/api';
import type { LatLng } from '@sprynt/types';

import { api, USE_MOCK } from './api';

/** A reason the phone's location couldn't be read, worded for the customer. */
export class GeoError extends Error {}

export interface PlaceText {
  /** e.g. "Sector 50" */
  title: string;
  city: string;
  state: string;
  postalCode: string;
}

/** The phone's address lookup is used while the mock runs, because the mock only knows 6 sample places. */
const useDeviceGeocoder = USE_MOCK && Platform.OS !== 'web';

function timeout<T>(p: Promise<T>, ms: number, message: string): Promise<T> {
  return Promise.race([p, new Promise<T>((_, reject) => setTimeout(() => reject(new GeoError(message)), ms))]);
}

/**
 * Where the phone is now. Checks that location is switched on and allowed, uses a recent fix at once if there is one,
 * and gives up after 15 seconds instead of spinning for ever.
 */
export async function currentPosition(): Promise<LatLng> {
  if (Platform.OS !== 'web' && !(await Location.hasServicesEnabledAsync())) {
    throw new GeoError('Location is switched off on your phone. Turn it on, or search for your area below.');
  }
  const perm = await Location.requestForegroundPermissionsAsync();
  if (!perm.granted) {
    throw new GeoError(
      perm.canAskAgain ? 'Please allow location so we can find your nearest store, or search for your area below.' : 'Location is blocked for this app. Allow it in your phone settings, or search for your area below.',
    );
  }
  if (Platform.OS !== 'web') {
    const last = await Location.getLastKnownPositionAsync({ maxAge: 2 * 60_000, requiredAccuracy: 200 }).catch(() => null);
    if (last) return { lat: last.coords.latitude, lng: last.coords.longitude };
  }
  const pos = await timeout(
    Location.getCurrentPositionAsync({ accuracy: Location.Accuracy.High }),
    15_000,
    'Couldn’t get a GPS fix. Move near a window or outdoors and try again, or search for your area below.',
  );
  return { lat: pos.coords.latitude, lng: pos.coords.longitude };
}

/** The phone's own address lookup (native apps only). */
async function placeOnDevice(p: LatLng): Promise<PlaceText | null> {
  if (Platform.OS === 'web') return null;
  try {
    const [a] = await Location.reverseGeocodeAsync({ latitude: p.lat, longitude: p.lng });
    if (!a) return null;
    return {
      title: a.district ?? a.street ?? a.name ?? a.subregion ?? 'Your location',
      city: a.city ?? a.subregion ?? '',
      state: a.region ?? '',
      postalCode: a.postalCode ?? '',
    };
  } catch {
    return null;
  }
}

/** Area, city, state and PIN code for a point. Falls back to the phone's geocoder when the maps service is down. */
export async function placeAt(p: LatLng): Promise<PlaceText> {
  if (useDeviceGeocoder) {
    const found = await placeOnDevice(p);
    if (found) return found;
  }
  try {
    const g = (await api.request('GET /geo/reverse', { query: p })).data;
    return { title: g.title, city: g.city, state: g.state, postalCode: g.postalCode };
  } catch (e) {
    if (isApiError(e) && (e.code === 'maps_unavailable' || e.code === 'not_found')) {
      const found = await placeOnDevice(p);
      if (found) return found;
    }
    throw e;
  }
}

export interface FoundPlace extends PlaceText {
  key: string;
  location: LatLng;
}

/** Mock mode on a phone: look up what the customer typed with the phone's own geocoder (up to 3 matches). */
export async function searchOnDevice(q: string): Promise<FoundPlace[]> {
  if (!useDeviceGeocoder || q.trim().length < 3) return [];
  const hits = (await Location.geocodeAsync(q).catch(() => [])).slice(0, 3);
  return Promise.all(
    hits.map(async (h, i) => {
      const location = { lat: h.latitude, lng: h.longitude };
      const text = await placeAt(location).catch(() => ({ title: q, city: '', state: '', postalCode: '' }));
      return { ...text, location, key: `dev-${i}-${h.latitude}-${h.longitude}` };
    }),
  );
}
