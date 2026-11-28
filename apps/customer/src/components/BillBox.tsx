import { View } from 'react-native';

import type { Bill } from '@sprynt/types';
import { formatPaise, Text } from '@sprynt/ui';

/** The bill exactly as the server sends it: one row per line, struck-out fees shown as FREE. */
export function BillBox({ bill }: { bill: Bill }) {
  return (
    <View className="gap-2 rounded-lg bg-surface p-3">
      <Text variant="label">Bill details</Text>
      {bill.lines.map((l) => (
        <View key={l.code} className="flex-row items-center justify-between">
          <Text variant="caption" tone="default">
            {l.label}
          </Text>
          <View className="flex-row items-center gap-1.5">
            {l.waivedFrom !== null && (
              <Text variant="caption" tone="faint" className="line-through">
                {formatPaise(l.waivedFrom)}
              </Text>
            )}
            <Text variant="caption" tone={l.amount < 0 || l.waivedFrom !== null ? 'success' : 'default'} className="font-semibold">
              {l.waivedFrom !== null && l.amount === 0 ? 'FREE' : formatPaise(l.amount)}
            </Text>
          </View>
        </View>
      ))}
      <View className="mt-1 flex-row justify-between border-t border-surface-line pt-2">
        <Text variant="label">To pay</Text>
        <Text variant="label">{formatPaise(bill.grandTotal)}</Text>
      </View>
      {bill.totalSavings > 0 && (
        <View className="mt-1 rounded bg-success-soft px-2 py-1.5">
          <Text variant="caption" tone="success" className="text-center font-semibold">
            You’re saving {formatPaise(bill.totalSavings)} on this order
          </Text>
        </View>
      )}
    </View>
  );
}
