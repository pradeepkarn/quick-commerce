import { Image } from 'expo-image';
import { router } from 'expo-router';
import { ActivityIndicator, Pressable, ScrollView, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { Text } from '@sprynt/ui';

import { FloatingCart } from '@/components/FloatingCart';
import { useCategories } from '@/lib/queries';
import { useTheme } from '@/lib/theme';

/** Every category with its sub-categories as tiles. A tile opens the category on that sub-category. */
export default function Categories() {
  const insets = useSafeAreaInsets();
  const { colors } = useTheme();
  const { data, isPending } = useCategories();

  return (
    <View className="flex-1 bg-surface">
      <View className="border-b border-surface-line px-4 pb-3" style={{ paddingTop: insets.top + 10 }}>
        <Text variant="title">All categories</Text>
      </View>
      {isPending ? (
        <ActivityIndicator className="py-16" color={colors.primary.DEFAULT} />
      ) : (
        <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 110, gap: 22 }}>
          {(data ?? []).map((c) => (
            <View key={c.id} className="gap-2.5">
              <Text variant="heading">{c.name}</Text>
              <View className="flex-row flex-wrap" style={{ marginHorizontal: -5 }}>
                {c.children.map((s) => (
                  <Pressable
                    key={s.id}
                    accessibilityRole="button"
                    accessibilityLabel={s.name}
                    onPress={() => router.push({ pathname: '/category/[id]', params: { id: c.id, sub: s.id } })}
                    className="items-center p-[5px]"
                    style={{ width: '25%' }}
                  >
                    <View className="aspect-square w-full overflow-hidden rounded-lg bg-surface-sunken">
                      <Image source={{ uri: s.image.thumbUrl }} contentFit="cover" style={{ width: '100%', height: '100%' }} />
                    </View>
                    <Text variant="tiny" tone="default" numberOfLines={2} className="mt-1 text-center">
                      {s.name}
                    </Text>
                  </Pressable>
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
