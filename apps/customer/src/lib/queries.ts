import { keepPreviousData, useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';

import { isApiError } from '@sprynt/api';
import type { Cart, ProductSort } from '@sprynt/types';

import { api } from './api';
import { useSession } from './session';
import { toast } from './toast';

/** Store-specific data is cached per store, so changing location never shows the old store's prices. */
function useStoreKey() {
  return useSession((s) => s.spot?.storeId ?? null);
}

export function useHome() {
  const store = useStoreKey();
  return useQuery({ queryKey: ['home', store], queryFn: async () => (await api.request('GET /home')).data, enabled: !!store });
}

export function useCategories() {
  const store = useStoreKey();
  return useQuery({ queryKey: ['categories', store], queryFn: async () => (await api.request('GET /categories')).data, enabled: !!store, staleTime: 10 * 60_000 });
}

export function useCategoryProducts(id: string, subCategoryId: string | undefined, sort: ProductSort) {
  const store = useStoreKey();
  return useInfiniteQuery({
    queryKey: ['category-products', store, id, subCategoryId, sort],
    queryFn: ({ pageParam }) => api.request('GET /categories/{id}/products', { params: { id }, query: { subCategoryId, sort, cursor: pageParam } }),
    initialPageParam: undefined as string | undefined,
    getNextPageParam: (last) => last.nextCursor ?? undefined,
    placeholderData: keepPreviousData,
    enabled: !!store,
  });
}

export function useCollection(id: string) {
  const store = useStoreKey();
  return useInfiniteQuery({
    queryKey: ['collection', store, id],
    queryFn: ({ pageParam }) => api.request('GET /collections/{id}', { params: { id }, query: { cursor: pageParam } }),
    initialPageParam: undefined as string | undefined,
    getNextPageParam: (last) => last.nextCursor ?? undefined,
    enabled: !!store,
  });
}

export function useProduct(id: string) {
  const store = useStoreKey();
  return useQuery({ queryKey: ['product', store, id], queryFn: async () => (await api.request('GET /products/{id}', { params: { id } })).data, enabled: !!store });
}

export function useSearch(q: string, sort: ProductSort) {
  const store = useStoreKey();
  return useInfiniteQuery({
    queryKey: ['search', store, q, sort],
    queryFn: ({ pageParam }) => api.request('GET /search', { query: { q, sort, cursor: pageParam } }),
    initialPageParam: undefined as string | undefined,
    getNextPageParam: (last) => last.nextCursor ?? undefined,
    enabled: !!store && q.trim().length > 0,
  });
}

export function useSuggest(q: string) {
  const store = useStoreKey();
  return useQuery({
    queryKey: ['suggest', store, q],
    queryFn: async () => (await api.request('GET /search/suggest', { query: { q } })).data,
    enabled: !!store && q.trim().length > 0,
    placeholderData: keepPreviousData,
  });
}

export function useTrending() {
  const store = useStoreKey();
  return useQuery({ queryKey: ['trending', store], queryFn: async () => (await api.request('GET /search/trending')).data, enabled: !!store, staleTime: 10 * 60_000 });
}

// ---------- cart ----------

function useCartKey() {
  const store = useStoreKey();
  const who = useSession((s) => s.user?.id ?? 'guest');
  return ['cart', store, who] as const;
}

export function useCart() {
  const key = useCartKey();
  return useQuery({ queryKey: key, queryFn: async () => (await api.request('GET /cart')).data, enabled: !!key[1] });
}

/** Units of a variant in the cart (0 when not in it). */
export function useQtyOf() {
  const { data } = useCart();
  return (variantId: string) => data?.items.find((i) => i.variant.id === variantId)?.qty ?? 0;
}

/**
 * Cart changes run one after another, so fast taps reach the server in order. The screen updates at once
 * (optimistic), then takes the server's cart, which carries the real bill.
 */
let queue: Promise<unknown> = Promise.resolve();

export function useCartAction() {
  const qc = useQueryClient();
  const key = useCartKey();

  const apply = (next: Cart) => {
    const cur = qc.getQueryData<Cart>(key);
    if (!cur || next.version >= cur.version) qc.setQueryData(key, next);
  };

  const run = (fn: () => Promise<{ data: Cart }>) => {
    const p = queue.then(fn).then(
      (r) => apply(r.data),
      (e: unknown) => {
        toast(isApiError(e) ? e.message : 'Something went wrong. Please try again.');
        void qc.invalidateQueries({ queryKey: key });
        throw e;
      },
    );
    queue = p.catch(() => undefined);
    return p;
  };

  const setQty = useMutation({
    mutationFn: ({ variantId, qty }: { variantId: string; qty: number }) =>
      run(() => api.request('PUT /cart/items/{variantId}', { params: { variantId }, body: { qty } })),
    onMutate: ({ variantId, qty }) => {
      const cur = qc.getQueryData<Cart>(key);
      if (!cur) return;
      const items = cur.items.map((i) => (i.variant.id === variantId ? { ...i, qty, lineTotal: i.variant.price * qty, lineMrp: i.variant.mrp * qty } : i)).filter((i) => i.qty > 0);
      const itemCount = items.reduce((s, i) => s + i.qty, 0);
      // New items show up when the server answers; quantities of known items change at once
      if (cur.items.some((i) => i.variant.id === variantId)) qc.setQueryData<Cart>(key, { ...cur, items, itemCount });
    },
  });

  return {
    setQty: (variantId: string, qty: number) => setQty.mutate({ variantId, qty }),
    pendingId: setQty.isPending ? setQty.variables?.variantId : undefined,
    clear: () => run(() => api.request('DELETE /cart')),
    applyCoupon: (code: string) => run(() => api.request('POST /cart/coupon', { body: { code } })),
    removeCoupon: () => run(() => api.request('DELETE /cart/coupon')),
    setTip: (tip: number) => run(() => api.request('PUT /cart/tip', { body: { tip } })),
  };
}
