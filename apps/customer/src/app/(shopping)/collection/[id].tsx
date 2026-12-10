import { useLocalSearchParams } from 'expo-router';
import { View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { FloatingCart } from '@/components/FloatingCart';
import { ProductGrid } from '@/components/Product';
import { ScreenHeader } from '@/components/ScreenHeader';
import { useCollection } from '@/lib/queries';

/** "See all" from a home rail or banner. */
export default function CollectionScreen() {
  const { id } = useLocalSearchParams<{ id: string }>();
  const insets = useSafeAreaInsets();
  const c = useCollection(id);
  const list = c.data?.pages.flatMap((p) => p.data) ?? [];

  return (
    <View className="flex-1 bg-surface-sunken">
      <ScreenHeader title={c.data?.pages[0]?.header.title ?? 'Products'} subtitle={c.data ? `${list.length} items` : null} />
      <ProductGrid
        products={list}
        columns={3}
        loading={c.isPending}
        loadingMore={c.isFetchingNextPage}
        onEndReached={() => c.hasNextPage && c.fetchNextPage()}
      />
      <FloatingCart bottom={insets.bottom + 12} />
    </View>
  );
}
