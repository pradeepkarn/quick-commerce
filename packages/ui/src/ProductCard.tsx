import { Image } from 'expo-image';
import { Pressable, Text, View } from 'react-native';

import type { ProductCard as ProductCardData } from '@sprynt/types';

import { AddStepper } from './AddStepper';
import { Badge, VegMark } from './Badge';
import { cn } from './format';
import { PriceTag } from './PriceTag';

export interface ProductCardProps {
  product: ProductCardData;
  /** Units of the default variant in the cart. */
  qty: number;
  onChangeQty: (qty: number) => void;
  onPress: () => void;
  /** Called instead of adding when the product has several sizes. */
  onPickVariant?: () => void;
  busy?: boolean;
  /** Fixed width for horizontal rails; grids leave it out. */
  width?: number;
  className?: string;
}

export function ProductCard({ product, qty, onChangeQty, onPress, onPickVariant, busy, width, className }: ProductCardProps) {
  const v = product.defaultVariant;
  const many = product.variantCount > 1;

  const change = (next: number) => {
    if (qty === 0 && many && onPickVariant) return onPickVariant();
    onChangeQty(next);
  };

  return (
    // No "button" role here: the card holds the Add buttons, and a button can't contain buttons (web warns, screen readers merge them)
    <Pressable
      accessibilityLabel={`${product.name}, ${v.label}`}
      accessibilityHint="Opens the product"
      onPress={onPress}
      style={width ? { width } : undefined}
      className={cn('rounded-lg border border-surface-line bg-surface p-2.5 shadow-sm', !width && 'flex-1', className)}
    >
      <View className="relative mb-2 aspect-square overflow-hidden rounded bg-surface-sunken">
        <Image source={{ uri: product.image.thumbUrl }} contentFit="contain" style={{ width: '100%', height: '100%' }} accessibilityIgnoresInvertColors />
        {v.discountPercent > 0 && (
          <View className="absolute left-0 top-0 rounded-br bg-accent px-2 py-0.5">
            <Text className="text-2xs font-extrabold text-primary-900" style={{ fontVariant: ['tabular-nums'] }}>
              {v.discountPercent}% OFF
            </Text>
          </View>
        )}
      </View>

      <View className="mb-1 min-h-[18px] flex-row items-center gap-1.5">
        {product.isVeg !== null && <VegMark veg={product.isVeg} />}
        {product.badge && <Badge label={product.badge} tone="primary" />}
      </View>

      <Text numberOfLines={2} className="min-h-[36px] text-sm font-semibold text-ink">
        {product.name}
      </Text>
      <Text className="mb-2 text-xs text-ink-muted">{v.label}</Text>

      {v.lowStockQty !== null && v.inStock && <Text className="mb-1 text-2xs font-semibold text-danger">Only {v.lowStockQty} left</Text>}

      {/* Price on its own line and a full-width button, so three cards fit on a 360 px phone */}
      <View className="mt-auto gap-1.5">
        <PriceTag price={v.price} mrp={v.mrp} />
        <AddStepper
          fill
          reserveCaption
          qty={qty}
          onChange={change}
          max={v.maxQty}
          disabled={!v.inStock}
          busy={busy}
          optionsLabel={many && qty === 0 ? `${product.variantCount} options` : undefined}
        />
      </View>
    </Pressable>
  );
}
