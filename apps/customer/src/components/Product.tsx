import { router } from 'expo-router';
import { ActivityIndicator, FlatList, ScrollView, View } from 'react-native';

import type { ProductCard as ProductCardData } from '@sprynt/types';
import { ProductCard, Text } from '@sprynt/ui';

import { useCartAction, useQtyOf } from '@/lib/queries';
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
  header?: React.ReactElement | null;
}

/** A scrolling grid that loads more at the end. Leaves room at the bottom for the cart bar. */
export function ProductGrid({ products, columns = 2, loading, loadingMore, onEndReached, empty = 'Nothing here yet.', header }: GridProps) {
  if (loading) return <ActivityIndicator className="py-16" color="#6C2BD9" />;
  return (
    <FlatList
      data={products}
      key={columns}
      numColumns={columns}
      keyExtractor={(p) => p.id}
      ListHeaderComponent={header ?? undefined}
      contentContainerStyle={{ padding: 10, paddingBottom: 120, gap: 10 }}
      columnWrapperStyle={columns > 1 ? { gap: 10 } : undefined}
      renderItem={({ item }) => (
        <View style={{ flex: 1 / columns }}>
          <ConnectedCard product={item} />
        </View>
      )}
      onEndReachedThreshold={0.5}
      onEndReached={onEndReached}
      ListEmptyComponent={
        <Text tone="muted" className="py-16 text-center">
          {empty}
        </Text>
      }
      ListFooterComponent={loadingMore ? <ActivityIndicator className="py-4" color="#6C2BD9" /> : undefined}
    />
  );
}
