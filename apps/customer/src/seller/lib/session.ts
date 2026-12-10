import * as SecureStore from 'expo-secure-store';
import { Platform } from 'react-native';
import { create } from 'zustand';

import type { User } from '@sprynt/types';

import { sellerQueryClient } from './queryClient';

const STORAGE_KEY = 'sprynt.seller.session.v1';

interface Persisted {
  token: string | null;
  user: User | null;
  deviceId: string;
  /** The store being worked in, sent as X-Store-Id. */
  storeId: string | null;
}

const storage = {
  async get(): Promise<string | null> {
    if (Platform.OS === 'web') return globalThis.localStorage?.getItem(STORAGE_KEY) ?? null;
    return SecureStore.getItemAsync(STORAGE_KEY);
  },
  async set(value: string): Promise<void> {
    if (Platform.OS === 'web') globalThis.localStorage?.setItem(STORAGE_KEY, value);
    else await SecureStore.setItemAsync(STORAGE_KEY, value);
  },
};

function newDeviceId(): string {
  return `seller-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 10)}`;
}

interface SessionState extends Persisted {
  ready: boolean;
  hydrate: () => Promise<void>;
  signIn: (token: string, user: User) => void;
  setStore: (storeId: string | null) => void;
  setUser: (user: User) => void;
  signOut: () => void;
}

export const useSession = create<SessionState>((set, get) => ({
  ready: false,
  token: null,
  user: null,
  deviceId: newDeviceId(),
  storeId: null,

  async hydrate() {
    if (get().ready) return;
    try {
      const raw = await storage.get();
      if (raw) {
        const saved = JSON.parse(raw) as Partial<Persisted>;
        set({
          token: saved.token ?? null,
          user: saved.user ?? null,
          deviceId: saved.deviceId ?? get().deviceId,
          storeId: saved.storeId ?? null,
          ready: true,
        });
        return;
      }
    } catch {
      // Ignore corrupt cache
    }
    set({ ready: true });
    void save(get());
  },

  signIn(token, user) {
    sellerQueryClient.clear();
    set({ token, user, storeId: null });
    void save(get());
  },

  // Another store's prices, stock and orders must never show: start the cache fresh
  setStore(storeId) {
    sellerQueryClient.clear();
    set({ storeId });
    void save(get());
  },

  setUser(user) {
    set({ user });
    void save(get());
  },

  signOut() {
    set({ token: null, user: null, storeId: null });
    void save(get());
  },
}));

let pendingSave = Promise.resolve();

function save(s: SessionState): void {
  const payload: Persisted = { token: s.token, user: s.user, deviceId: s.deviceId, storeId: s.storeId };
  pendingSave = pendingSave.then(() => storage.set(JSON.stringify(payload))).catch(() => undefined);
}
