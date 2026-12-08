import Ionicons from '@expo/vector-icons/Ionicons';
import { Image } from 'expo-image';
import { router } from 'expo-router';
import { useState } from 'react';
import { Pressable, ScrollView, useWindowDimensions, View } from 'react-native';

import type { Category, HomeSection } from '@sprynt/types';
import { Text } from '@sprynt/ui';

import { openLink } from '@/lib/links';
import { useTheme } from '@/lib/theme';
import { CategoryTile } from './CategoryTile';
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
  const [page, setPage] = useState(0);
  const w = Math.min(width, 520) - (items.length > 1 ? 48 : 32);
  const step = w + 10;
  return (
    <View className="gap-2.5">
      <ScrollView
        horizontal
        showsHorizontalScrollIndicator={false}
        snapToInterval={step}
        decelerationRate="fast"
        scrollEventThrottle={32}
        onScroll={(e) => setPage(Math.max(0, Math.min(items.length - 1, Math.round(e.nativeEvent.contentOffset.x / step))))}
        contentContainerStyle={{ paddingHorizontal: 16, gap: 10 }}
      >
        {items.map((b, i) => (
          <Pressable
            key={i}
            accessibilityRole="link"
            accessibilityLabel={b.image.alt ?? `Banner ${i + 1} of ${items.length}`}
            onPress={() => openLink(b.link)}
            className="overflow-hidden rounded-lg bg-primary-50 active:opacity-90"
            style={{ width: w, height: w * 0.45 }}
          >
            <Image source={{ uri: b.image.url }} contentFit="cover" transition={150} style={{ width: '100%', height: '100%' }} accessibilityIgnoresInvertColors />
          </Pressable>
        ))}
      </ScrollView>
      {items.length > 1 ? (
        <View className="flex-row items-center justify-center gap-1.5" accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
          {items.map((_, i) => (
            <View key={i} className={i === page ? 'h-1.5 w-4 rounded-full bg-primary' : 'h-1.5 w-1.5 rounded-full bg-primary-200'} />
          ))}
        </View>
      ) : null}
    </View>
  );
}

export function CategoryGrid({ title, categories }: { title?: string; categories: Category[] }) {
  return (
    <View className="gap-3 px-4">
      {title ? <Text variant="heading">{title}</Text> : null}
      <View className="flex-row flex-wrap" style={{ marginHorizontal: -5 }}>
        {categories.map((c) => (
          <CategoryTile
            key={c.id}
            name={c.name}
            imageUrl={c.image.thumbUrl}
            onPress={() => router.push({ pathname: '/category/[id]', params: { id: c.id } })}
          />
        ))}
      </View>
    </View>
  );
}
