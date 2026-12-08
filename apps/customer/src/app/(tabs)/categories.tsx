import { router } from 'expo-router';
import { ScrollView, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { Skeleton, Text } from '@sprynt/ui';

import { CategoryTile } from '@/components/CategoryTile';
import { FloatingCart } from '@/components/FloatingCart';
import { useCategories } from '@/lib/queries';

function CategoriesSkeleton() {
  return (
    <View className="gap-6 p-4">
      {[0, 1, 2].map((section) => (
        <View key={section} className="gap-2.5">
          <Skeleton height={20} width={150} />
          <View className="flex-row flex-wrap" style={{ marginHorizontal: -5 }}>
            {[0, 1, 2, 3].map((tile) => (
              <View key={tile} className="items-center p-[5px]" style={{ width: '25%' }}>
                <Skeleton className="aspect-square w-full rounded-lg" />
                <Skeleton height={10} width="72%" className="mt-1.5" />
              </View>
            ))}
          </View>
        </View>
      ))}
    </View>
  );
}

/** Every category with its sub-categories as tiles. A tile opens the category on that sub-category. */
export default function Categories() {
  const insets = useSafeAreaInsets();
  const { data, isPending } = useCategories();

  return (
    <View className="flex-1 bg-surface">
      <View className="border-b border-surface-line px-4 pb-3" style={{ paddingTop: insets.top + 10 }}>
        <Text variant="title">All categories</Text>
      </View>
      {isPending ? (
        <CategoriesSkeleton />
      ) : (
        <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 110, gap: 22 }}>
          {(data ?? []).map((c) => (
            <View key={c.id} className="gap-2.5">
              <Text variant="heading">{c.name}</Text>
              <View className="flex-row flex-wrap" style={{ marginHorizontal: -5 }}>
                {c.children.map((s) => (
                  <CategoryTile
                    key={s.id}
                    name={s.name}
                    imageUrl={s.image.thumbUrl}
                    onPress={() => router.push({ pathname: '/category/[id]', params: { id: c.id, sub: s.id } })}
                  />
                ))}
              </View>
            </View>
          ))}
        </ScrollView>
      )}
      <FloatingCart />
    </View>
  );
}
