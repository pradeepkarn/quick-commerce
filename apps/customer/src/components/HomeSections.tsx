import Ionicons from '@expo/vector-icons/Ionicons';
import { Image } from 'expo-image';
import { router } from 'expo-router';
import { Pressable, ScrollView, useWindowDimensions, View } from 'react-native';

import type { Category, HomeSection } from '@sprynt/types';
import { Text } from '@sprynt/ui';

import { openLink } from '@/lib/links';
import { useTheme } from '@/lib/theme';
import { ProductRail } from './Product';

/** Draws the home page sections in the order the server sends them. Unknown types are skipped. */
export function HomeSections({ sections }: { sections: HomeSection[] }) {
  const { colors } = useTheme();
  return (
    <View className="gap-6 py-4">
      {sections.map((s) => {
        switch (s.type) {
          case 'banners':
            return <Banners key={s.id} items={s.items} />;
          case 'offerStrip':
            return (
              <Pressable key={s.id} disabled={!s.link} onPress={() => s.link && openLink(s.link)} className="mx-4 flex-row items-center gap-2 rounded-lg bg-accent px-3 py-2.5">
                <Ionicons name="pricetag" size={16} color={colors.primary[900]} />
                <Text variant="label" className="flex-1 text-primary-900">
                  {s.text}
                </Text>
              </Pressable>
            );
          case 'categoryGrid':
            return <CategoryGrid key={s.id} title={s.title} categories={s.categories} />;
          case 'productRail':
            return (
              <View key={s.id} className="gap-3">
                <View className="flex-row items-center justify-between px-4">
                  <Text variant="heading">{s.title}</Text>
                  {s.seeAll && (
                    <Pressable accessibilityRole="link" hitSlop={8} onPress={() => openLink(s.seeAll!)} className="flex-row items-center">
                      <Text variant="label" tone="primary">
                        See all
                      </Text>
                      <Ionicons name="chevron-forward" size={16} color={colors.primary.DEFAULT} />
                    </Pressable>
                  )}
                </View>
                <ProductRail products={s.products} />
              </View>
            );
          default:
            return null;
        }
      })}
    </View>
  );
}

function Banners({ items }: { items: Extract<HomeSection, { type: 'banners' }>['items'] }) {
  const { width } = useWindowDimensions();
  const w = Math.min(width, 520) - 48;
  return (
    <ScrollView horizontal showsHorizontalScrollIndicator={false} snapToInterval={w + 10} decelerationRate="fast" contentContainerStyle={{ paddingHorizontal: 16, gap: 10 }}>
      {items.map((b, i) => (
        <Pressable key={i} accessibilityRole="link" accessibilityLabel={b.image.alt} onPress={() => openLink(b.link)}>
          <Image source={{ uri: b.image.url }} contentFit="cover" style={{ width: w, height: w * 0.45, borderRadius: 14 }} />
        </Pressable>
      ))}
    </ScrollView>
  );
}

export function CategoryGrid({ title, categories }: { title?: string; categories: Category[] }) {
  return (
    <View className="gap-3 px-4">
      {title ? <Text variant="heading">{title}</Text> : null}
      <View className="flex-row flex-wrap" style={{ marginHorizontal: -5 }}>
        {categories.map((c) => (
          <Pressable
            key={c.id}
            accessibilityRole="button"
            accessibilityLabel={c.name}
            onPress={() => router.push({ pathname: '/category/[id]', params: { id: c.id } })}
            className="items-center p-[5px]"
            style={{ width: '25%' }}
          >
            <View className="aspect-square w-full overflow-hidden rounded-lg bg-primary-50">
              <Image source={{ uri: c.image.thumbUrl }} contentFit="cover" style={{ width: '100%', height: '100%' }} />
            </View>
            <Text variant="tiny" tone="default" numberOfLines={2} className="mt-1 text-center">
              {c.name}
            </Text>
          </Pressable>
        ))}
      </View>
    </View>
  );
}
