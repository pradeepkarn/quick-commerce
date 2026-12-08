import { router } from 'expo-router';
import { ActivityIndicator, FlatList, ScrollView, View } from 'react-native';

import type { ProductCard as ProductCardData } from '@sprynt/types';
import { ProductCard, Skeleton, Text } from '@sprynt/ui';

import { useCartAction, useQtyOf } from '@/lib/queries';
import { useTheme } from '@/lib/theme';
import { openVariantSheet } from './VariantSheet';

/** A product card wired to the cart, the product page and the size picker. */
export function ConnectedCard({ product, width }: { product: ProductCardData; width?: number }) {
  const qtyOf = useQtyOf();
  const { setQty, pendingId } = useCartAction();
  const v = product.defaultVariant;
  return (
    <ProductCard
      product={product}
      width={width}
      qty={qtyOf(v.id)}
      busy={pendingId === v.id}
      onChangeQty={(q) => setQty(v.id, q)}
      onPickVariant={() => openVariantSheet(product.id)}
      onPress={() => router.push({ pathname: '/product/[id]', params: { id: product.id } })}
    />
  );
}

export function ProductRail({ products }: { products: ProductCardData[] }) {
  return (
    <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={{ paddingHorizontal: 16, gap: 10 }}>
      {products.map((p) => (
        <ConnectedCard key={p.id} product={p} width={132} />
      ))}
    </ScrollView>
  );
}

interface GridProps {
  products: ProductCardData[];
  columns?: number;
  loading?: boolean;
  loadingMore?: boolean;
  onEndReached?: () => void;
  empty?: string;
  emptyNode?: React.ReactElement;
  header?: React.ReactElement | null;
}

function SkeletonCard() {
  return (
    <View className="flex-1 gap-2 rounded-lg border border-surface-line bg-surface p-2.5">
      <Skeleton className="aspect-square w-full rounded" />
      <Skeleton height={12} width="75%" />
      <Skeleton height={10} width="45%" />
      <View className="mt-1 flex-row items-center justify-between">
        <Skeleton height={14} width={44} />
        <Skeleton height={32} width="100%" className="mt-1" />
      </View>
    </View>
  );
}

/** A scrolling grid that loads more at the end. Leaves room at the bottom for the cart bar. */
export function ProductGrid({ products, columns = 2, loading, loadingMore, onEndReached, empty = 'Nothing here yet.', emptyNode, header }: GridProps) {
  const { colors } = useTheme();
  if (loading) {
    const rows = [0, 1, 2];
    return (
      <View className="gap-2.5 p-2.5">
        {rows.map((r) => (
          <View key={r} className="flex-row gap-2.5">
            {Array.from({ length: columns }).map((_, c) => (
              <SkeletonCard key={c} />
            ))}
          </View>
        ))}
      </View>
    );
  }
  return (
    <FlatList
      data={products}
      key={columns}
      numColumns={columns}
      keyExtractor={(p) => p.id}
      ListHeaderComponent={header ?? undefined}
      contentContainerStyle={{ padding: 10, paddingBottom: 120, gap: 10, flexGrow: 1 }}
      columnWrapperStyle={columns > 1 ? { gap: 10 } : undefined}
      renderItem={({ item }) => (
        <View style={{ flex: 1 / columns }}>
          <ConnectedCard product={item} />
        </View>
      )}
      onEndReachedThreshold={0.5}
      onEndReached={onEndReached}
      ListEmptyComponent={
        emptyNode ?? (
          <Text tone="muted" className="py-16 text-center">
            {empty}
          </Text>
        )
      }
      ListFooterComponent={loadingMore ? <ActivityIndicator className="py-4" color={colors.primary.DEFAULT} /> : undefined}
    />
  );
}
