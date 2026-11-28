import { Pressable, ScrollView, Text } from 'react-native';

import type { ProductSort } from '@sprynt/types';
import { cn } from '@sprynt/ui';

const OPTIONS: { value: ProductSort; label: string }[] = [
  { value: 'relevance', label: 'Relevance' },
  { value: 'price_asc', label: 'Price: low to high' },
  { value: 'price_desc', label: 'Price: high to low' },
  { value: 'discount', label: 'Biggest discount' },
];

export function SortChips({ value, onChange }: { value: ProductSort; onChange: (s: ProductSort) => void }) {
  return (
    <ScrollView horizontal showsHorizontalScrollIndicator={false} style={{ flexGrow: 0, flexShrink: 0 }} contentContainerStyle={{ paddingHorizontal: 10, paddingVertical: 8, gap: 8 }}>
      {OPTIONS.map((o) => {
        const on = o.value === value;
        return (
          <Pressable
            key={o.value}
            accessibilityRole="radio"
            accessibilityState={{ selected: on }}
            onPress={() => onChange(o.value)}
            className={cn('rounded-full border px-3 py-1.5', on ? 'border-primary bg-primary-50' : 'border-surface-line bg-surface')}
          >
            <Text className={cn('text-xs font-semibold', on ? 'text-primary' : 'text-ink-muted')}>{o.label}</Text>
          </Pressable>
        );
      })}
    </ScrollView>
  );
}
