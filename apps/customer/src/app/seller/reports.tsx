import Ionicons from '@expo/vector-icons/Ionicons';
import { useInfiniteQuery } from '@tanstack/react-query';
import { Image } from 'expo-image';
import { router } from 'expo-router';
import { ActivityIndicator, FlatList, Pressable, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { isApiError } from '@sprynt/api';
import { colors } from '@sprynt/brand';
import type { SellerCatalogueReport } from '@sprynt/types';
import { Badge, Button, Text } from '@sprynt/ui';

import { REPORT_FIELDS } from '@/seller/components/SomethingWrong';
import { sellerApi } from '@/seller/lib/api';
import { useSession } from '@/seller/lib/session';

const STATUS: Record<SellerCatalogueReport['status'], { label: string; tone: 'warning' | 'success' | 'primary' }> = {
  open: { label: 'Open', tone: 'warning' },
  fixed: { label: 'Fixed', tone: 'success' },
  not_changed: { label: 'Not changed', tone: 'primary' },
};

const day = (iso: string) => new Date(iso).toLocaleDateString('en-IN', { day: 'numeric', month: 'short' });

/** My reports (T5): what this store said was wrong in the shared catalogue, and what our team did about it. */
export default function Reports() {
  const insets = useSafeAreaInsets();
  const storeId = useSession((s) => s.storeId);
  const list = useInfiniteQuery({
    queryKey: ['seller-catalogue-reports', storeId],
    queryFn: ({ pageParam }) => sellerApi.request('GET /seller/catalogue/reports', { query: pageParam ? { cursor: pageParam } : {} }),
    initialPageParam: undefined as string | undefined,
    getNextPageParam: (last) => last.nextCursor ?? undefined,
  });
  const items = list.data?.pages.flatMap((p) => p.data) ?? [];

  const row = ({ item }: { item: SellerCatalogueReport }) => {
    const status = STATUS[item.status];
    const field = REPORT_FIELDS.find((f) => f.key === item.field)?.label ?? item.field;
    return (
      <View className="gap-2 rounded-xl border border-surface-line bg-surface p-3">
        <View className="flex-row items-center gap-3">
          <Image source={{ uri: item.image.thumbUrl }} style={{ width: 48, height: 48, borderRadius: 8, backgroundColor: colors.surface.sunken }} contentFit="cover" />
          <View className="flex-1 gap-0.5">
            <Text variant="label" numberOfLines={2}>
              {item.productTitle}
            </Text>
            <Text variant="caption" tone="muted">
              {[field, item.variantLabel, day(item.createdAt)].filter(Boolean).join(' · ')}
            </Text>
          </View>
          <Badge label={status.label} tone={status.tone} />
        </View>
        <Text variant="caption">“{item.message}”</Text>
        {item.status !== 'open' ? (
          <View className="rounded-lg bg-surface-sunken p-2">
            <Text variant="caption" tone="muted">
              {item.adminNote
                ? `Our team: ${item.adminNote}`
                : item.status === 'fixed'
                  ? 'Our team fixed the product for every store.'
                  : 'Our team checked it and left the product as it is.'}
            </Text>
          </View>
        ) : null}
      </View>
    );
  };

  return (
    <View className="flex-1 bg-surface-sunken">
      <View className="flex-row items-center gap-2 border-b border-surface-line bg-surface px-4 pb-3" style={{ paddingTop: insets.top + 10 }}>
        <Pressable accessibilityRole="button" accessibilityLabel="Back" onPress={() => router.back()}>
          <Ionicons name="arrow-back" size={22} color={colors.ink.DEFAULT} />
        </Pressable>
        <Text variant="heading">My reports</Text>
      </View>

      {list.isPending ? (
        <ActivityIndicator className="py-16" color={colors.primary.DEFAULT} />
      ) : list.isError ? (
        <View className="items-center gap-3 p-8">
          <Text tone="danger" className="text-center">
            {isApiError(list.error) ? list.error.message : 'Could not load your reports.'}
          </Text>
          <Button title="Try again" look="outline" onPress={() => void list.refetch()} />
        </View>
      ) : (
        <FlatList
          data={items}
          keyExtractor={(r) => r.id}
          renderItem={row}
          contentContainerStyle={{ padding: 16, gap: 12, paddingBottom: insets.bottom + 24 }}
          onEndReachedThreshold={0.5}
          onEndReached={() => list.hasNextPage && !list.isFetchingNextPage && void list.fetchNextPage()}
          refreshing={list.isRefetching}
          onRefresh={() => void list.refetch()}
          ListEmptyComponent={
            <View className="items-center gap-2 p-8">
              <Ionicons name="flag-outline" size={32} color={colors.ink.faint} />
              <Text tone="muted" className="text-center">
                No reports yet. If a product&apos;s name, size, photo, barcode or veg mark is wrong, tap &quot;Something wrong?&quot; on it.
              </Text>
            </View>
          }
          ListFooterComponent={list.isFetchingNextPage ? <ActivityIndicator color={colors.primary.DEFAULT} /> : undefined}
        />
      )}
    </View>
  );
}
