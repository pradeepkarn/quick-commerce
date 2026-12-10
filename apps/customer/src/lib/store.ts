import { useQuery } from '@tanstack/react-query';
import { useEffect } from 'react';
import { AppState } from 'react-native';

import { isSilentApiError } from '@sprynt/api';
import type { NearbyStore } from '@sprynt/types';

import { api } from './api';
import { queryClient } from './queryClient';
import { type DeliverySpot, isStoreId, useSession } from './session';

/** Open stores that deliver to the chosen spot, nearest first. More than one means the customer can switch. */
export function useNearbyStores() {
  const location = useSession((s) => s.spot?.location ?? null);
  return useQuery({
    queryKey: ['stores-nearby', location?.lat, location?.lng],
    queryFn: async () => (await api.request('GET /stores/nearby', { query: location! })).data,
    enabled: !!location,
    staleTime: 2 * 60_000,
  });
}

/**
 * Shop from another store that delivers here. Store data is cached per store, so its own catalogue, prices and
 * cart show at once and the previous store's cart is kept for later.
 */
export function switchStore(store: NearbyStore): void {
  const spot = useSession.getState().spot;
  if (!spot || spot.storeId === store.id) return;
  useSession.getState().setSpot({ ...spot, storeId: store.id, storeName: store.name, etaMinutes: store.etaMinutes, isOpen: true });
}

/**
 * Check the saved spot again on launch: keeps the chosen store while it still delivers there and is open,
 * otherwise falls back to the server's default for the point. A spot no store serves any more is cleared, which
 * sends the customer back to the location screen.
 */
export async function refreshSpot(): Promise<void> {
  const spot = useSession.getState().spot;
  if (!spot) return;
  try {
    const [check, nearby] = await Promise.all([
      api.request('GET /serviceability', { query: spot.location }),
      api.request('GET /stores/nearby', { query: spot.location }),
    ]);
    const s = check.data;
    if (!s.serviceable || !s.store) {
      useSession.getState().clearSpot();
      return;
    }
    const kept = isStoreId(spot.storeId) ? nearby.data.find((n) => n.id === spot.storeId) : undefined;
    const next: DeliverySpot = kept
      ? { ...spot, storeName: kept.name, etaMinutes: kept.etaMinutes, isOpen: true }
      : { ...spot, storeId: s.store.id, storeName: s.store.name, etaMinutes: s.etaMinutes, isOpen: s.isOpen };
    // Only the spot this check started from: the customer may have picked a new place meanwhile
    if (useSession.getState().spot !== spot) return;
    useSession.getState().setSpot(next);
    // The store opened or closed since the last check: show its catalogue (or the closed state) without a restart
    if (next.isOpen !== spot.isOpen || next.storeId !== spot.storeId) void queryClient.invalidateQueries();
  } catch (error) {
    if (isSilentApiError(error)) return;
    // Offline: keep what we have. A spot with no store yet goes back to the location screen.
    if (!isStoreId(spot.storeId) && useSession.getState().spot === spot) useSession.getState().clearSpot();
  }
}

/** How often to check again while the app stays on screen. */
const SPOT_REFRESH_MS = 3 * 60_000;

/**
 * Keep the store's open/closed state current: check on launch, whenever the app comes back to the screen, and every
 * few minutes while it is in use. Without this an app opened before opening time kept showing "Store closed".
 */
export function useSpotRefresh(enabled: boolean): void {
  useEffect(() => {
    if (!enabled) return;
    let last = 0;
    const check = () => {
      if (Date.now() - last < 30_000) return;
      last = Date.now();
      void refreshSpot();
    };
    check();
    const timer = setInterval(() => {
      if (AppState.currentState === 'active') check();
    }, SPOT_REFRESH_MS);
    const sub = AppState.addEventListener('change', (state) => {
      if (state === 'active') check();
    });
    return () => {
      clearInterval(timer);
      sub.remove();
    };
  }, [enabled]);
}
