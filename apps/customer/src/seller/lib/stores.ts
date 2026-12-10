import { useQuery } from '@tanstack/react-query';

import type { SellerStore, SellerStoreRole } from '@sprynt/types';

import { sellerApi } from './api';
import { useSession } from './session';

/** The stores this account works in, with its role in each. */
export function useStores() {
  const token = useSession((s) => s.token);
  return useQuery({
    queryKey: ['seller-stores', token],
    queryFn: async () => (await sellerApi.request('GET /seller/stores')).data,
    enabled: !!token,
  });
}

/** The store being worked in and the role there (null until the list loads or a store is picked). */
export function useCurrentStore(): { store: SellerStore | null; role: SellerStoreRole | null; storeCount: number } {
  const storeId = useSession((s) => s.storeId);
  const { data } = useStores();
  const store = data?.find((s) => s.id === storeId) ?? null;
  return { store, role: store?.role ?? null, storeCount: data?.length ?? 0 };
}

/** Where each role starts: pickers go straight to the order queue. */
export function homeFor(role: SellerStoreRole | null): '/seller/orders' | '/seller/dashboard' {
  return role === 'picker' ? '/seller/orders' : '/seller/dashboard';
}
