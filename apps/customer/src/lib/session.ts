import { create } from 'zustand';

import type { LatLng, User } from '@sprynt/types';

import { queryClient } from './queryClient';
import { storage } from './storage';

/** Where the customer is shopping for: picked on the location screen, kept between launches. */
export interface DeliverySpot {
  location: LatLng;
  /** e.g. "Sector 50" */
  title: string;
  /** e.g. "Noida, Uttar Pradesh" */
  subtitle: string;
  storeId: string;
  etaMinutes: number | null;
  isOpen: boolean;
}

interface SessionState {
  hydrated: boolean;
  deviceId: string;
  token: string | null;
  user: User | null;
  spot: DeliverySpot | null;
  hydrate: () => Promise<void>;
  setSpot: (spot: DeliverySpot) => void;
  signIn: (token: string, user: User) => void;
  setUser: (user: User) => void;
  signOut: () => void;
}

const K = { device: 'sprynt.deviceId', token: 'sprynt.token', user: 'sprynt.user', spot: 'sprynt.spot' };

function newDeviceId(): string {
  return `dev-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 10)}`;
}

function parse<T>(raw: string | null): T | null {
  try {
    return raw ? (JSON.parse(raw) as T) : null;
  } catch {
    return null;
  }
}

export const useSession = create<SessionState>((set) => ({
  hydrated: false,
  deviceId: '',
  token: null,
  user: null,
  spot: null,

  async hydrate() {
    const [device, token, user, spot] = await Promise.all([storage.get(K.device), storage.get(K.token), storage.get(K.user), storage.get(K.spot)]);
    const deviceId = device ?? newDeviceId();
    if (!device) void storage.set(K.device, deviceId);
    set({ hydrated: true, deviceId, token, user: parse<User>(user), spot: parse<DeliverySpot>(spot) });
  },

  setSpot(spot) {
    set({ spot });
    void storage.set(K.spot, JSON.stringify(spot));
  },

  signIn(token, user) {
    // Another person's (or an expired session's) data must never show: start the cache fresh
    queryClient.clear();
    set({ token, user });
    void storage.set(K.token, token);
    void storage.set(K.user, JSON.stringify(user));
  },

  setUser(user) {
    set({ user });
    void storage.set(K.user, JSON.stringify(user));
  },

  signOut() {
    queryClient.clear();
    set({ token: null, user: null });
    void storage.remove(K.token);
    void storage.remove(K.user);
  },
}));
