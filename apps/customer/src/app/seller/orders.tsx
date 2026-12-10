import Ionicons from '@expo/vector-icons/Ionicons';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { router } from 'expo-router';
import { useState } from 'react';
import { ActivityIndicator, FlatList, Pressable, RefreshControl, ScrollView, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { colors } from '@sprynt/brand';
import { Badge, Button, cn, formatPaise, Text } from '@sprynt/ui';

import { signOutSeller } from '@/mode/coordinator';
import { BackToShopping } from '@/seller/components/BackToShopping';
import { sellerApi } from '@/seller/lib/api';
import { useSession } from '@/seller/lib/session';
import { useCurrentStore } from '@/seller/lib/stores';

const STATUS_TABS = [
  { key: 'all', label: 'All' },
  { key: 'accepted', label: 'Accepted' },
  { key: 'picking', label: 'Packing' },
  { key: 'packed', label: 'Packed' },
  { key: 'rider_assigned', label: 'Rider Assigned' },
  { key: 'picked_up', label: 'On the way' },
  { key: 'delivered', label: 'Delivered' },
  { key: 'cancelled', label: 'Cancelled' },
];

export default function Orders() {
  const insets = useSafeAreaInsets();
  const qc = useQueryClient();
  const [status, setStatus] = useState('all');
  const storeId = useSession((s) => s.storeId);
  const { store, role, storeCount } = useCurrentStore();
  // Accepting a new order is for owners and managers; pickers pick and pack
  const canMove = (next: string | null) => !!next && !(role === 'picker' && next === 'accepted');

  const list = useQuery({
    queryKey: ['seller-orders', storeId, status],
    queryFn: async () => (await sellerApi.request('GET /seller/orders', { query: status === 'all' ? {} : { status } })).data,
  });

  const advance = useMutation({
    mutationFn: async (id: string) =>
      (await sellerApi.request('POST /seller/orders/{id}/advance', { params: { id } })).data,
    onSuccess: () => {
      void qc.invalidateQueries({ queryKey: ['seller-orders'] });
      void qc.invalidateQueries({ queryKey: ['seller-dashboard'] });
    },
  });

  return (
    <View className="flex-1 bg-surface-sunken">
      <View className="gap-3 border-b border-surface-line bg-surface px-4 pb-3" style={{ paddingTop: insets.top + 10 }}>
        <View className="flex-row items-center justify-between gap-2">
          <View className="flex-row items-center gap-2">
            {router.canGoBack() ? (
              <Pressable onPress={() => router.back()} accessibilityLabel="Back">
                <Ionicons name="arrow-back" size={22} color={colors.ink.DEFAULT} />
              </Pressable>
            ) : null}
            <View>
              <Text variant="heading">Orders</Text>
              {store ? (
                <Text variant="caption" tone="muted">
                  {store.name}
                </Text>
              ) : null}
            </View>
          </View>
          {storeCount > 1 ? (
            <Pressable onPress={() => router.push('/seller/stores')} className="flex-row items-center gap-1 rounded-lg bg-primary-50 px-3 py-1.5">
              <Ionicons name="swap-horizontal" size={16} color={colors.primary.DEFAULT} />
              <Text variant="caption" tone="primary">
                Switch store
              </Text>
            </Pressable>
          ) : null}
        </View>
        <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={{ gap: 8 }}>
          {STATUS_TABS.map((t) => (
            <Pressable
              key={t.key}
              onPress={() => setStatus(t.key)}
              className={cn(
                'rounded-full border px-3 py-1',
                status === t.key ? 'border-primary bg-primary-50' : 'border-surface-line bg-surface'
              )}
            >
              <Text variant="caption" tone={status === t.key ? 'primary' : 'default'}>
                {t.label}
              </Text>
            </Pressable>
          ))}
        </ScrollView>
        {role === 'picker' && (
          <View className="flex-row items-center gap-2">
            <BackToShopping />
            <Button title="Sign out" look="outline" onPress={() => void signOutSeller()} />
          </View>
        )}
      </View>

      {list.isPending ? (
        <ActivityIndicator className="py-12" color={colors.primary.DEFAULT} />
      ) : (
        <FlatList
          data={list.data ?? []}
          keyExtractor={(item) => item.id}
          refreshControl={<RefreshControl refreshing={list.isRefetching} onRefresh={() => void list.refetch()} tintColor={colors.primary.DEFAULT} />}
          contentContainerStyle={{ padding: 12, gap: 12 }}
          ListEmptyComponent={
            <View className="items-center py-12">
              <Text tone="muted">No orders in this status.</Text>
            </View>
          }
          renderItem={({ item }) => (
            <View className="gap-2.5 rounded-xl border border-surface-line bg-surface p-4">
              <View className="flex-row items-center justify-between">
                <View>
                  <Text variant="label">{item.orderNumber}</Text>
                  <Text variant="caption" tone="muted">
                    {item.customerName}
                    {item.customerPhone ? ` · ${item.customerPhone}` : ''}
                  </Text>
                </View>
                <Badge
                  label={item.statusLabel ?? item.status}
                  tone={item.status === 'delivered' ? 'success' : item.status === 'cancelled' ? 'danger' : 'primary'}
                />
              </View>

              {item.addressLine ? (
                <Text variant="caption" tone="muted" numberOfLines={2}>
                  {item.addressLine}
                </Text>
              ) : null}

              <View className="gap-1 rounded-lg bg-surface-sunken p-2.5">
                {item.items.map((line, idx) => (
                  <View key={idx} className="flex-row items-center justify-between">
                    <Text variant="caption" className="flex-1" numberOfLines={1}>
                      {line.qty}× {line.name} {line.variantLabel ? `(${line.variantLabel})` : ''}
                    </Text>
                    <Text variant="caption">{formatPaise(line.lineTotal)}</Text>
                  </View>
                ))}
              </View>

              <View className="flex-row items-center justify-between pt-1">
                <View>
                  <Text variant="label" tone="primary">
                    {formatPaise(item.grandTotal)}
                  </Text>
                  <Text variant="tiny" tone="muted">
                    {item.paymentMethod.toUpperCase()} · {item.paymentStatus}
                  </Text>
                </View>
                {canMove(item.nextStatus) ? (
                  <Button
                    title={advance.isPending && advance.variables === item.id ? 'Updating...' : `Move to ${item.nextStatusLabel ?? item.nextStatus}`}
                    size="sm"
                    disabled={advance.isPending}
                    onPress={() => advance.mutate(item.id)}
                  />
                ) : null}
              </View>
            </View>
          )}
        />
      )}
    </View>
  );
}
