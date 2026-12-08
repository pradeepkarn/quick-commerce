import { Image } from 'expo-image';
import { useLocalSearchParams } from 'expo-router';
import { useState } from 'react';
import { ActivityIndicator, Pressable, ScrollView, useWindowDimensions, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { AddStepper, Badge, cn, PriceTag, Text, VegMark } from '@sprynt/ui';

import { FloatingCart } from '@/components/FloatingCart';
import { ProductRail } from '@/components/Product';
import { ScreenHeader } from '@/components/ScreenHeader';
import { useCartAction, useProduct, useQtyOf } from '@/lib/queries';
import { useTheme } from '@/lib/theme';

export default function ProductScreen() {
  const { id } = useLocalSearchParams<{ id: string }>();
  const insets = useSafeAreaInsets();
  const { colors } = useTheme();
  const { width } = useWindowDimensions();
  const { data: p, isPending } = useProduct(id);
  const qtyOf = useQtyOf();
  const { setQty, pendingId } = useCartAction();
  const [picked, setPicked] = useState<string | null>(null);

  if (isPending || !p) {
    return (
      <View className="flex-1 bg-surface">
        <ScreenHeader title="" />
        <ActivityIndicator className="py-16" color={colors.primary.DEFAULT} />
      </View>
    );
  }

  const variant = p.variants.find((v) => v.id === picked) ?? p.variants.find((v) => v.inStock) ?? p.variants[0]!;
  const imgSize = Math.min(width, 520) - 64;

  return (
    <View className="flex-1 bg-surface">
      <ScreenHeader title={p.name} />
      <ScrollView contentContainerStyle={{ paddingBottom: 180 }}>
        <ScrollView horizontal pagingEnabled showsHorizontalScrollIndicator={false} contentContainerStyle={{ padding: 32, gap: 32 }}>
          {p.images.map((img) => (
            <Image key={img.url} source={{ uri: img.url }} contentFit="contain" accessibilityLabel={img.alt} style={{ width: imgSize, height: imgSize, borderRadius: 16 }} />
          ))}
        </ScrollView>

        <View className="gap-2 px-4">
          <View className="flex-row items-center gap-2">
            {p.isVeg !== null && <VegMark veg={p.isVeg} />}
            {p.brand && (
              <Text variant="caption" tone="primary" className="font-semibold">
                {p.brand}
              </Text>
            )}
          </View>
          <Text variant="title">{p.name}</Text>
          <View className="flex-row items-center gap-2">
            <PriceTag price={variant.price} mrp={variant.mrp} size="lg" />
            {variant.discountPercent > 0 && <Badge label={`${variant.discountPercent}% off`} tone="accent" />}
          </View>
          <Text variant="caption">Inclusive of all taxes</Text>
          {p.storeNote ? (
            <Text variant="caption" tone="muted">
              {p.storeNote}
            </Text>
          ) : null}
        </View>

        {p.variants.length > 1 && (
          <View className="mt-5 gap-2 px-4">
            <Text variant="label">Pick a size</Text>
            <View className="flex-row flex-wrap gap-2">
              {p.variants.map((v) => {
                const on = v.id === variant.id;
                return (
                  <Pressable
                    key={v.id}
                    accessibilityRole="radio"
                    accessibilityState={{ selected: on, disabled: !v.inStock }}
                    onPress={() => setPicked(v.id)}
                    className={cn('min-w-[96px] rounded-lg border-[1.5px] px-3 py-2', on ? 'border-primary bg-primary-50' : 'border-surface-line', !v.inStock && 'opacity-50')}
                  >
                    <Text variant="label">{v.label}</Text>
                    <Text variant="caption">{v.inStock ? `₹${v.price / 100}` : 'Sold out'}</Text>
                  </Pressable>
                );
              })}
            </View>
          </View>
        )}

        <View className="mx-4 mt-6 gap-2 rounded-lg bg-surface-sunken p-3">
          <Text variant="label">Product details</Text>
          {p.details.map((d) => (
            <View key={d.label} className="flex-row gap-3">
              <Text variant="caption" className="w-32">
                {d.label}
              </Text>
              <Text variant="caption" tone="default" className="flex-1">
                {d.value}
              </Text>
            </View>
          ))}
          <View className="flex-row gap-3">
            <Text variant="caption" className="w-32">
              Sold by
            </Text>
            <Text variant="caption" tone="default" className="flex-1">
              {p.seller.name}
            </Text>
          </View>
          {p.description && (
            <Text variant="caption" className="mt-1">
              {p.description}
            </Text>
          )}
        </View>

        {p.similar.length > 0 && (
          <View className="mt-6 gap-3">
            <Text variant="heading" className="px-4">
              You might also like
            </Text>
            <ProductRail products={p.similar} />
          </View>
        )}
      </ScrollView>

      {/* Bottom bar: the size in view and its Add / stepper. The cart bar floats above it. */}
      <View className="absolute inset-x-0 bottom-0 flex-row items-center justify-between border-t border-surface-line bg-surface px-4 pt-3" style={{ paddingBottom: insets.bottom + 12 }}>
        <View>
          <Text variant="label">{variant.label}</Text>
          <PriceTag price={variant.price} mrp={variant.mrp} />
          {variant.lowStockQty !== null && (
            <Text variant="tiny" tone="danger">
              Only {variant.lowStockQty} left
            </Text>
          )}
        </View>
        <AddStepper size="md" qty={qtyOf(variant.id)} onChange={(q) => setQty(variant.id, q)} max={variant.maxQty} disabled={!variant.inStock} busy={pendingId === variant.id} />
      </View>
      <FloatingCart bottom={insets.bottom + 84} />
    </View>
  );
}
