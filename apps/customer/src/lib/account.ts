/** Data hooks for signed-in parts: addresses, orders, tracking, help. Store-browsing hooks live in queries.ts. */
import { useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';

import type { AddressInput, Order, OrderStatus } from '@sprynt/types';

import { api } from './api';
import { useSession } from './session';

const useUid = () => useSession((s) => s.user?.id ?? null);

/** Order states that still change, so screens keep polling while one is showing. */
export const LIVE: OrderStatus[] = ['placed', 'accepted', 'picking', 'packed', 'rider_assigned', 'picked_up', 'arriving'];
const POLL_MS = 15_000;

export function useAddresses() {
  const uid = useUid();
  return useQuery({ queryKey: ['addresses', uid], queryFn: async () => (await api.request('GET /addresses')).data, enabled: !!uid });
}

export function useSaveAddress() {
  const qc = useQueryClient();
  const uid = useUid();
  return useMutation({
    mutationFn: async ({ id, body }: { id?: string; body: AddressInput }) =>
      id ? (await api.request('PATCH /addresses/{id}', { params: { id }, body })).data : (await api.request('POST /addresses', { body })).data,
    onSuccess: () => qc.invalidateQueries({ queryKey: ['addresses', uid] }),
  });
}

export function useDeleteAddress() {
  const qc = useQueryClient();
  const uid = useUid();
  return useMutation({
    mutationFn: (id: string) => api.request('DELETE /addresses/{id}', { params: { id } }),
    onSuccess: () => qc.invalidateQueries({ queryKey: ['addresses', uid] }),
  });
}

export function useOrders() {
  const uid = useUid();
  return useInfiniteQuery({
    queryKey: ['orders', uid],
    queryFn: ({ pageParam }) => api.request('GET /orders', { query: { cursor: pageParam } }),
    initialPageParam: undefined as string | undefined,
    getNextPageParam: (last) => last.nextCursor ?? undefined,
    enabled: !!uid,
    refetchInterval: (q) => (q.state.data?.pages.some((p) => p.data.some((o) => LIVE.includes(o.status))) ? POLL_MS : false),
  });
}

export function useOrder(id: string) {
  const uid = useUid();
  return useQuery({
    queryKey: ['order', uid, id],
    queryFn: async () => (await api.request('GET /orders/{id}', { params: { id } })).data,
    enabled: !!uid,
    refetchInterval: (q) => (q.state.data && LIVE.includes(q.state.data.status) ? POLL_MS : false),
  });
}

/** Rider position and ETA. Polls every 15 s; the realtime channel replaces this when the backend has it. */
export function useTracking(id: string, live: boolean) {
  const uid = useUid();
  return useQuery({
    queryKey: ['tracking', uid, id],
    queryFn: async () => (await api.request('GET /orders/{id}/tracking', { params: { id } })).data,
    enabled: !!uid && live,
    refetchInterval: live ? POLL_MS : false,
  });
}

/** After any order change, refresh the order everywhere it shows. */
export function usePutOrder() {
  const qc = useQueryClient();
  const uid = useUid();
  return (o: Order) => {
    qc.setQueryData(['order', uid, o.id], o);
    void qc.invalidateQueries({ queryKey: ['orders', uid] });
    void qc.invalidateQueries({ queryKey: ['tracking', uid, o.id] });
  };
}

export function useHelpTopics(orderId?: string) {
  const uid = useUid();
  return useQuery({
    queryKey: ['help-topics', uid, orderId ?? null],
    queryFn: async () => (await api.request('GET /help/topics', { query: { orderId } })).data,
    enabled: !!uid,
  });
}

export function useTickets() {
  const uid = useUid();
  return useQuery({ queryKey: ['tickets', uid], queryFn: async () => (await api.request('GET /tickets', { query: {} })).data, enabled: !!uid });
}

export function useTicket(id: string) {
  const uid = useUid();
  return useQuery({ queryKey: ['ticket', uid, id], queryFn: async () => (await api.request('GET /tickets/{id}', { params: { id } })).data, enabled: !!uid });
}
