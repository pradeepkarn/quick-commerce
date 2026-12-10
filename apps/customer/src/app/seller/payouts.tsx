import Ionicons from '@expo/vector-icons/Ionicons';
import { useQuery } from '@tanstack/react-query';
import { Redirect, router } from 'expo-router';
import { ActivityIndicator, Linking, Pressable, RefreshControl, ScrollView, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { colors } from '@sprynt/brand';
import type { SellerPayouts } from '@sprynt/types';
import { Badge, type BadgeProps, Button, formatPaise, Text } from '@sprynt/ui';

import { sellerApi } from '@/seller/lib/api';
import { useCurrentStore } from '@/seller/lib/stores';

const SETTLEMENT: Record<SellerPayouts['settlements'][number]['status'], { label: string; tone: NonNullable<BadgeProps['tone']> }> = {
  pending: { label: 'Pending', tone: 'warning' },
  on_hold: { label: 'On hold', tone: 'warning' },
  eligible: { label: 'Next payout', tone: 'primary' },
  in_payout: { label: 'Being paid', tone: 'primary' },
  paid: { label: 'Paid', tone: 'success' },
};

const PAYOUT: Record<SellerPayouts['payouts'][number]['status'], { label: string; tone: NonNullable<BadgeProps['tone']> }> = {
  draft: { label: 'Preparing', tone: 'warning' },
  processing: { label: 'Processing', tone: 'primary' },
  paid: { label: 'Paid', tone: 'success' },
  failed: { label: 'Failed', tone: 'danger' },
};

function day(iso: string | null): string {
  return iso ? new Date(iso).toLocaleDateString('en-IN', { day: 'numeric', month: 'short' }) : '';
}

/** Owner: what the merchant has earned and been paid. Read-only; statements and fee invoices are on the web. */
export default function Payouts() {
  const insets = useSafeAreaInsets();
  const { store, role } = useCurrentStore();
  const money = useQuery({
    queryKey: ['seller-payouts', store?.id],
    queryFn: async () => (await sellerApi.request('GET /seller/payouts')).data,
    enabled: !!store && role === 'owner',
  });

  if (store && role !== 'owner') return <Redirect href="/seller/dashboard" />;

  const b = money.data?.balance;
  const tile = (label: string, paise: number | undefined, hint: string) => (
    <View className="min-w-[46%] flex-1 gap-0.5 rounded-xl border border-surface-line bg-surface p-3">
      <Text variant="caption" tone="muted">
        {label}
      </Text>
      <Text variant="heading">{paise === undefined ? '—' : formatPaise(paise)}</Text>
      <Text variant="caption" tone="muted">
        {hint}
      </Text>
    </View>
  );

  return (
    <View className="flex-1 bg-surface-sunken">
      <View className="gap-1 border-b border-surface-line bg-surface px-4 pb-3" style={{ paddingTop: insets.top + 10 }}>
        <Pressable onPress={() => router.back()} className="flex-row items-center gap-2">
          <Ionicons name="arrow-back" size={22} color={colors.ink.DEFAULT} />
          <Text variant="heading">Payouts</Text>
        </Pressable>
        <Text variant="caption" tone="muted">
          For all your stores. Earnings wait out the hold period, then go out in the weekly payout to your bank.
        </Text>
      </View>

      <ScrollView
        contentContainerStyle={{ padding: 16, gap: 14 }}
        refreshControl={<RefreshControl refreshing={money.isRefetching} onRefresh={() => void money.refetch()} />}
      >
        {money.isPending ? <ActivityIndicator className="py-6" color={colors.primary.DEFAULT} /> : null}
        {money.isError ? <Text tone="danger">Couldn’t load payouts. Pull down to try again.</Text> : null}

        <View className="flex-row flex-wrap gap-2">
          {tile('Next payout', b?.eligible, 'Ready to be paid')}
          {tile('On hold', b?.onHold, 'Recent deliveries')}
          {tile('Being paid', b?.inPayout, 'In a payout now')}
          {tile('Paid so far', b?.lifetimePaid, 'All time')}
        </View>
        {b && b.carriedNegative > 0 ? (
          <Text variant="caption" tone="warning">
            {formatPaise(b.carriedNegative)} from refunds will be taken off your next payout.
          </Text>
        ) : null}

        <View className="gap-2">
          <Text variant="heading">Bank payouts</Text>
          {money.data && money.data.payouts.length === 0 ? <Text tone="muted">No payouts yet.</Text> : null}
          {money.data?.payouts.map((p) => (
            <View key={p.id} className="flex-row items-center gap-3 rounded-xl border border-surface-line bg-surface p-3">
              <View className="flex-1 gap-0.5">
                <Text variant="label">{formatPaise(p.net)}</Text>
                <Text variant="caption" tone="muted">
                  {day(p.paidAt ?? p.createdAt)} · {p.bankAccount}
                  {p.utr ? ` · UTR ${p.utr}` : ''}
                </Text>
              </View>
              <Badge label={PAYOUT[p.status].label} tone={PAYOUT[p.status].tone} />
            </View>
          ))}
        </View>

        <View className="gap-2">
          <Text variant="heading">Recent orders</Text>
          {money.data && money.data.settlements.length === 0 ? <Text tone="muted">Delivered orders show up here.</Text> : null}
          {money.data?.settlements.map((s) => (
            <View key={s.id} className="flex-row items-center gap-3 rounded-xl border border-surface-line bg-surface p-3">
              <View className="flex-1 gap-0.5">
                <Text variant="label">
                  {s.orderNumber ?? 'Order'} · {formatPaise(s.net)}
                </Text>
                <Text variant="caption" tone="muted">
                  {formatPaise(s.gross)} sale − {formatPaise(s.deductions)} fees
                  {s.status === 'on_hold' && s.holdUntil ? ` · free on ${day(s.holdUntil)}` : ''}
                </Text>
              </View>
              <Badge label={SETTLEMENT[s.status].label} tone={SETTLEMENT[s.status].tone} />
            </View>
          ))}
        </View>

        {money.data ? <Button title="Statements and fee invoices (website)" look="outline" onPress={() => void Linking.openURL(money.data.webUrl)} /> : null}
      </ScrollView>
    </View>
  );
}
