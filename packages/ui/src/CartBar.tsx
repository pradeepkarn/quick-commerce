import { Pressable, Text, View } from 'react-native';

import type { Paise } from '@sprynt/types';

import { cn, formatPaise } from './format';

export interface CartBarProps {
  itemCount: number;
  total: Paise;
  /** e.g. "Delivery in 9 mins" */
  hint?: string | null;
  onPress: () => void;
  className?: string;
}

/** The floating bar above the tabs once the cart has something in it. Hidden when empty. */
export function CartBar({ itemCount, total, hint, onPress, className }: CartBarProps) {
  if (itemCount <= 0) return null;
  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={`View cart, ${itemCount} items, ${formatPaise(total)}`}
      onPress={onPress}
      className={cn('mx-3 flex-row items-center justify-between rounded-xl bg-primary px-4 py-3 shadow-lg active:bg-primary-700', className)}
    >
      <View>
        <Text className="text-sm font-extrabold text-ink-inverse">
          {itemCount} {itemCount === 1 ? 'item' : 'items'} · {formatPaise(total)}
        </Text>
        {hint && <Text className="text-xs text-primary-100">{hint}</Text>}
      </View>
      <View className="flex-row items-center rounded-lg bg-accent px-3 py-2">
        <Text className="text-sm font-extrabold text-primary-900">View cart  ›</Text>
      </View>
    </Pressable>
  );
}
