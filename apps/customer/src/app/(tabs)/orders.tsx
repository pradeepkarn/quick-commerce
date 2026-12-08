import { Image } from 'expo-image';
import { router } from 'expo-router';
import { ActivityIndicator, FlatList, Pressable, RefreshControl, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import type { OrderSummary } from '@sprynt/types';
import { Badge, Button, formatPaise, Text } from '@sprynt/ui';

import { EmptyState } from '@/components/EmptyState';
import { SignInPrompt } from '@/components/SignInPrompt';
import { api } from '@/lib/api';
import { useOrders } from '@/lib/account';
import { shortDateTime, statusTone } from '@/lib/orders';
import { useQueryClient } from '@tanstack/react-query';
import { useSession } from '@/lib/session';
import { useTheme } from '@/lib/theme';
import { toast } from '@/lib/toast';

export default function Orders() {
  const insets = useSafeAreaInsets();
  const { colors } = useTheme();
  const signedIn = useSession((s) => !!s.token);
  const orders = useOrders();
  const list = orders.data?.pages.flatMap((p) => p.data) ?? [];

  return (
    <View className="flex-1 bg-surface-sunken">
      <View className="border-b border-surface-line bg-surface px-4 pb-3" style={{ paddingTop: insets.top + 10 }}>
        <Text variant="title">Your orders</Text>
      </View>
      {!signedIn ? (
        <SignInPrompt icon="receipt-outline" title="See your orders" text="Sign in to track live orders and reorder in one tap." />
      ) : orders.isPending ? (
        <ActivityIndicator className="py-16" color={colors.primary.DEFAULT} />
      ) : (
        <FlatList
          data={list}
          keyExtractor={(o) => o.id}
          contentContainerStyle={{ padding: 12, gap: 10, paddingBottom: 40, flexGrow: 1 }}
          refreshControl={<RefreshControl refreshing={orders.isRefetching} onRefresh={() => void orders.refetch()} tintColor={colors.primary.DEFAULT} />}
          onEndReached={() => orders.hasNextPage && orders.fetchNextPage()}
          renderItem={({ item }) => <OrderCard order={item} />}
          ListEmptyComponent={
            <EmptyState
              icon="receipt-outline"
              badgeIcon="bag-handle-outline"
              title="No orders yet"
              message="Once you place an order, you can track the rider live and reorder in one tap."
              actionLabel="Start shopping"
              onAction={() => router.navigate('/home')}
            />
          }
        />
      )}
    </View>
  );
}

function OrderCard({ order: o }: { order: OrderSummary }) {
  const qc = useQueryClient();
  const reorder = async () => {
    try {
      await api.request('POST /orders/{id}/reorder', { params: { id: o.id } });
      await qc.invalidateQueries({ queryKey: ['cart'] });
      router.push('/cart');
    } catch {
      toast('Couldn’t add these items again. Please try again.');
    }
  };

  return (
    <Pressable
      accessibilityHint="Opens the order"
      accessibilityLabel={`Order ${o.number}, ${o.statusLabel}`}
      onPress={() => router.push({ pathname: '/order/[id]', params: { id: o.id } })}
      className="gap-3 rounded-lg border border-surface-line bg-surface p-3.5 shadow-sm active:opacity-80"
    >
      <View className="flex-row items-center justify-between">
        <Badge label={o.statusLabel} tone={statusTone(o.status)} />
        <Text variant="caption">{shortDateTime(o.placedAt)}</Text>
      </View>
      <View className="flex-row gap-2">
        {o.thumbnails.map((t, i) => (
          <Image key={`${t.thumbUrl}-${i}`} source={{ uri: t.thumbUrl }} style={{ width: 44, height: 44, borderRadius: 8, backgroundColor: '#F6F5F9' }} />
        ))}
      </View>
      <View className="flex-row items-center justify-between">
        <Text variant="label">
          {formatPaise(o.grandTotal)} · {o.itemCount} {o.itemCount === 1 ? 'item' : 'items'}
        </Text>
        {o.canReorder && <Button title="Order again" look="outline" size="sm" onPress={reorder} />}
      </View>
    </Pressable>
  );
}
