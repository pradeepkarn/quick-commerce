import { abortAll, getMode, setMode, type AppMode } from '@sprynt/api';

import { queryClient as customerQueryClient } from '@/lib/queryClient';
import { sellerQueryClient } from '@/seller/lib/queryClient';
import { useSession as useSellerSession } from '@/seller/lib/session';

import { readSavedMode, saveMode } from './storage';

let activeSwitch: Promise<void> | null = null;

export function isSwitchingMode(): boolean {
  return activeSwitch !== null;
}

export function useHasSellerSession(): boolean {
  return useSellerSession((s) => !!s.token && !!s.user);
}

export async function restoreAppMode(): Promise<void> {
  const [savedMode] = await Promise.all([readSavedMode(), useSellerSession.getState().hydrate()]);
  const { token, user } = useSellerSession.getState();
  if (savedMode === 'seller' && token && user) setMode('seller');
}

export function switchAppMode(next: AppMode): Promise<void> {
  if (activeSwitch) return activeSwitch;
  const previous = getMode();
  if (previous === next) return Promise.resolve();

  const outgoing = previous === 'customer' ? customerQueryClient : sellerQueryClient;
  abortAll(previous);
  activeSwitch = outgoing.cancelQueries().then(() => {
    outgoing.clear();
    saveMode(next);
    setMode(next);
  }).finally(() => {
    activeSwitch = null;
  });
  return activeSwitch;
}

export function signOutSeller(): Promise<void> {
  const switched = switchAppMode('customer');
  useSellerSession.getState().signOut();
  return switched;
}
