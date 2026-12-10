import Ionicons from '@expo/vector-icons/Ionicons';
import { router } from 'expo-router';
import { useEffect } from 'react';
import { View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { Button, formatPaise, Text } from '@sprynt/ui';

import { finishPayment, usePendingPay } from '@/lib/payments';
import { useTheme } from '@/lib/theme';

/** Mock mode only: stands in for Razorpay Checkout so the paid and failed paths can be tried. */
export default function MockPay() {
  const insets = useSafeAreaInsets();
  const { colors } = useTheme();
  const details = usePendingPay((s) => s.details);

  // Closing the screen any other way counts as cancelling
  useEffect(() => () => finishPayment({ ok: false, reason: 'cancelled' }), []);

  const done = (ok: boolean) => {
    if (details && ok) finishPayment({ ok: true, razorpayPaymentId: `pay_mock${Date.now()}`, razorpaySignature: 'mock-signature' });
    else finishPayment({ ok: false, reason: 'failed' });
    router.back();
  };

  return (
    <View className="flex-1 justify-end bg-black/40">
      <View className="gap-4 rounded-t-xl bg-surface p-5" style={{ paddingBottom: insets.bottom + 20 }}>
        <View className="flex-row items-center gap-2">
          <Ionicons name="card" size={22} color={colors.primary.DEFAULT} />
          <Text variant="heading" className="flex-1">
            Test payment
          </Text>
          <Text variant="caption" tone="warning">
            MOCK
          </Text>
        </View>
        <Text tone="muted">In the real app, Razorpay opens here for UPI, cards and net banking.</Text>
        <Text variant="display">{details ? formatPaise(details.amount) : '—'}</Text>
        <Button title="Pay successfully" look="accent" size="lg" fullWidth onPress={() => done(true)} />
        <Button title="Make the payment fail" look="outline" fullWidth onPress={() => done(false)} />
        <Button title="Cancel" look="ghost" fullWidth onPress={() => router.back()} />
      </View>
    </View>
  );
}
