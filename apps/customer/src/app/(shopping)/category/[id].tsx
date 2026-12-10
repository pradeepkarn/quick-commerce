import Ionicons from '@expo/vector-icons/Ionicons';
import { Image } from 'expo-image';
import { router, useLocalSearchParams } from 'expo-router';
import { useState } from 'react';
import { Pressable, ScrollView, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { colors } from '@sprynt/brand';
import type { ProductSort } from '@sprynt/types';
import { cn, Text } from '@sprynt/ui';

import { FloatingCart } from '@/components/FloatingCart';
import { ProductGrid } from '@/components/Product';
import { ScreenHeader } from '@/components/ScreenHeader';
import { SortChips } from '@/components/SortChips';
import { useCategories, useCategoryProducts } from '@/lib/queries';

/** Sub-categories down the left, products on the right. */
export default function CategoryScreen() {
  const { id, sub } = useLocalSearchParams<{ id: string; sub?: string }>();
  const insets = useSafeAreaInsets();
  const [subId, setSubId] = useState<string | undefined>(sub || undefined);
  const [sort, setSort] = useState<ProductSort>('relevance');
  const category = useCategories().data?.find((c) => c.id === id);
  const products = useCategoryProducts(id, subId, sort);
  const list = products.data?.pages.flatMap((p) => p.data) ?? [];

  const rail = [{ id: undefined, name: 'All', image: category?.image }, ...(category?.children ?? []).map((c) => ({ id: c.id as string | undefined, name: c.name, image: c.image }))];

  return (
    <View className="flex-1 bg-surface">
      <ScreenHeader
        title={category?.name ?? 'Category'}
        subtitle={subId ? category?.children.find((c) => c.id === subId)?.name : `${list.length}${products.hasNextPage ? '+' : ''} items`}
        right={
          <Pressable accessibilityRole="button" accessibilityLabel="Search" hitSlop={8} onPress={() => router.push('/search')} className="h-9 w-9 items-center justify-center">
            <Ionicons name="search" size={22} color={colors.ink.DEFAULT} />
          </Pressable>
        }
      />
      <View className="flex-1 flex-row">
        <ScrollView className="border-r border-surface-line" style={{ width: 84, flexGrow: 0, flexShrink: 0 }} contentContainerStyle={{ paddingBottom: 100 }}>
          {rail.map((r) => {
            const on = r.id === subId;
            return (
              <Pressable
                key={r.id ?? 'all'}
                accessibilityRole="tab"
                accessibilityState={{ selected: on }}
                onPress={() => setSubId(r.id)}
                className={cn('items-center px-1 py-2.5', on ? 'border-r-[3px] border-primary bg-primary-50' : 'border-r-[3px] border-transparent')}
              >
                <View className="h-12 w-12 overflow-hidden rounded-full bg-surface-sunken">
                  {r.image && <Image source={{ uri: r.image.thumbUrl }} contentFit="cover" style={{ width: '100%', height: '100%' }} />}
                </View>
                <Text variant="tiny" tone={on ? 'primary' : 'muted'} numberOfLines={2} className="mt-1 text-center">
                  {r.name}
                </Text>
              </Pressable>
            );
          })}
        </ScrollView>
        <View className="flex-1 bg-surface-sunken">
          <SortChips value={sort} onChange={setSort} />
          <ProductGrid
            products={list}
            loading={products.isPending}
            loadingMore={products.isFetchingNextPage}
            onEndReached={() => products.hasNextPage && products.fetchNextPage()}
            empty="No products here yet."
          />
        </View>
      </View>
      <FloatingCart bottom={insets.bottom + 12} />
    </View>
  );
}
