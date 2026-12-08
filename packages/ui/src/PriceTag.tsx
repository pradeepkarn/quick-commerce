import { Text, View } from 'react-native';

import type { Paise } from '@sprynt/types';

import { cn, formatPaise } from './format';

export interface PriceTagProps {
  price: Paise;
  mrp?: Paise;
  size?: 'sm' | 'lg';
  className?: string;
}

/** Selling price, with MRP struck through when it is higher. */
export function PriceTag({ price, mrp, size = 'sm', className }: PriceTagProps) {
  const showMrp = mrp !== undefined && mrp > price;
  return (
    <View className={cn('flex-row items-baseline gap-1.5', className)}>
      <Text
        className={cn('font-extrabold text-ink', size === 'lg' ? 'text-2xl' : 'text-base')}
        style={{ fontVariant: ['tabular-nums'] }}
      >
        {formatPaise(price)}
      </Text>
      {showMrp && (
        <Text
          accessibilityLabel={`MRP ${formatPaise(mrp)}`}
          className={cn('text-ink-muted line-through', size === 'lg' ? 'text-base' : 'text-xs')}
          style={{ fontVariant: ['tabular-nums'] }}
        >
          {formatPaise(mrp)}
        </Text>
      )}
    </View>
  );
}
