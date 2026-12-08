import Ionicons from '@expo/vector-icons/Ionicons';
import { useQueryClient } from '@tanstack/react-query';
import { Image } from 'expo-image';
import { router, useLocalSearchParams } from 'expo-router';
import { useState } from 'react';
import { ActivityIndicator, Linking, Pressable, ScrollView, View } from 'react-native';

import { isApiError } from '@sprynt/api';
import type { CancelOrderRequest, Order, OrderStatus } from '@sprynt/types';
import { Badge, Button, cn, formatPaise, Text } from '@sprynt/ui';

import { BillBox } from '@/components/BillBox';
import { ScreenHeader } from '@/components/ScreenHeader';
import { TrackMap } from '@/components/TrackMap';
import { LIVE, useOrder, usePutOrder, useTracking } from '@/lib/account';
import { addressLine } from '@/lib/address';
import { api } from '@/lib/api';
import { paymentLabel, shortDateTime, statusTone } from '@/lib/orders';
import { startPayment } from '@/lib/payments';
import { useTheme } from '@/lib/theme';
import { toast } from '@/lib/toast';

/** Four steps the customer cares about; each covers some order statuses. */
const STEPS: { label: string; icon: keyof typeof Ionicons.glyphMap; covers: OrderStatus[] }[] = [
  { label: 'Confirmed', icon: 'checkmark-circle', covers: ['accepted'] },
  { label: 'Packing', icon: 'cube', covers: ['picking', 'packed'] },
  { label: 'On the way', icon: 'bicycle', covers: ['rider_assigned', 'picked_up', 'arriving'] },
  { label: 'Delivered', icon: 'home', covers: ['delivered'] },
];

const REASONS: { code: CancelOrderRequest['reasonCode']; label: string }[] = [
  { code: 'ordered_by_mistake', label: 'Ordered by mistake' },
  { code: 'changed_mind', label: 'Changed my mind' },
  { code: 'wrong_address', label: 'Wrong address' },
  { code: 'delivery_too_slow', label: 'Delivery is taking too long' },
  { code: 'other', label: 'Something else' },
];

export default function OrderScreen() {
  const { id, placed } = useLocalSearchParams<{ id: string; placed?: string }>();
  const { colors } = useTheme();
  const { data: o, isPending } = useOrder(id);
  const live = !!o && LIVE.includes(o.status);
  const tracking = useTracking(id, live && o.status !== 'placed');

  if (isPending || !o) {
    return (
      <View className="flex-1 bg-surface-sunken">
        <ScreenHeader title="Order" />
        <ActivityIndicator className="py-16" color={colors.primary.DEFAULT} />
      </View>
    );
  }

  const stepIndex = STEPS.findIndex((s) => s.covers.includes(o.status));
  const awaitingPayment = o.status === 'placed' && o.paymentMethod !== 'cod' && o.paymentStatus !== 'paid';

  return (
    <View className="flex-1 bg-surface-sunken">
      <ScreenHeader title={`Order ${o.number}`} subtitle={shortDateTime(o.placedAt)} />
      <ScrollView contentContainerStyle={{ padding: 12, gap: 12, paddingBottom: 40 }}>
        {placed === '1' && !awaitingPayment && o.status !== 'cancelled' && (
          <View className="flex-row items-center gap-3 rounded-lg bg-accent p-3">
            <Ionicons name="checkmark-circle" size={26} color={colors.primary[900]} />
            <Text variant="label" className="flex-1 text-primary-900">
              Order placed! We’re on it.
            </Text>
          </View>
        )}

        {awaitingPayment && <PayNow order={o} />}

        {o.deliveryOtp && live && (
          <View className="flex-row items-center justify-between rounded-lg border border-primary-200 bg-primary-50 px-4 py-3">
            <View>
              <Text variant="label" tone="primary">
                Delivery OTP
              </Text>
              <Text variant="caption" tone="muted">
                Share this 4-digit code with your rider
              </Text>
            </View>
            <Text variant="display" tone="primary" className="tracking-widest">
              {o.deliveryOtp}
            </Text>
          </View>
        )}

        <View className="gap-3 rounded-lg bg-surface p-4">
          <View className="flex-row items-center justify-between">
            <Text variant="title">{o.statusLabel}</Text>
            {!live && <Badge label={o.status === 'delivered' ? 'Delivered' : o.statusLabel} tone={statusTone(o.status)} />}
          </View>
          {live && tracking.data?.etaMinutes != null && (
            <Text variant="heading" tone="primary">
              Arriving in {tracking.data.etaMinutes} {tracking.data.etaMinutes === 1 ? 'minute' : 'minutes'}
            </Text>
          )}
          {o.status !== 'cancelled' && o.status !== 'refunded' && (
            <View className="flex-row">
              {STEPS.map((s, i) => {
                const reached = i <= stepIndex;
                return (
                  <View key={s.label} className="flex-1 items-center gap-1">
                    <View className={cn('h-9 w-9 items-center justify-center rounded-full', reached ? 'bg-primary' : 'bg-surface-sunken')}>
                      <Ionicons name={s.icon} size={18} color={reached ? colors.accent.DEFAULT : colors.ink.faint} />
                    </View>
                    <Text variant="tiny" tone={reached ? 'primary' : 'faint'} className="text-center">
                      {s.label}
                    </Text>
                  </View>
                );
              })}
            </View>
          )}
          {live && tracking.data && <TrackMap t={tracking.data} />}
        </View>

        {o.deliveryOtp && (
          <View className="flex-row items-center gap-3 rounded-lg bg-primary p-4">
            <Ionicons name="key" size={22} color={colors.accent.DEFAULT} />
            <View className="flex-1">
              <Text variant="caption" tone="inverse">
                Share this code with your rider
              </Text>
              <Text variant="display" tone="accent" className="tracking-[8px]">
                {o.deliveryOtp}
              </Text>
            </View>
          </View>
        )}

        {tracking.data?.rider && live && (
          <View className="flex-row items-center gap-3 rounded-lg bg-surface p-3">
            <View className="h-10 w-10 items-center justify-center rounded-full bg-primary-50">
              <Ionicons name="person" size={20} color={colors.primary.DEFAULT} />
            </View>
            <View className="flex-1">
              <Text variant="label">{tracking.data.rider.name}</Text>
              <Text variant="caption">Your delivery partner</Text>
            </View>
            <Button title="Call" look="outline" size="sm" onPress={() => void Linking.openURL(`tel:${tracking.data!.rider!.callNumber.replace(/\s/g, '')}`)} />
          </View>
        )}

        {o.canRate && <RateBox order={o} />}

        {o.refund && (
          <View className="flex-row items-center gap-2 rounded-lg bg-success-soft p-3">
            <Ionicons name="return-down-back" size={18} color={colors.success.DEFAULT} />
            <Text variant="caption" tone="success" className="flex-1 font-semibold">
              Refund of {formatPaise(o.refund.amount)} {o.refund.status === 'done' ? 'sent' : 'is on its way'} to your {o.refund.toMethod.toLowerCase()}.
            </Text>
          </View>
        )}

        <View className="rounded-lg bg-surface px-3">
          <Text variant="label" className="pt-3">
            {o.itemCount} {o.itemCount === 1 ? 'item' : 'items'}
          </Text>
          {o.items.map((i) => (
            <View key={i.variant.id} className="flex-row items-center gap-3 border-b border-surface-line py-2.5">
              <Image source={{ uri: i.product.image.thumbUrl }} style={{ width: 44, height: 44, borderRadius: 8, backgroundColor: '#F6F5F9' }} />
              <View className="flex-1">
                <Text variant="label" numberOfLines={1}>
                  {i.product.name}
                </Text>
                <Text variant="caption">
                  {i.variant.label} × {i.qty}
                </Text>
              </View>
              <Text variant="label">{formatPaise(i.lineTotal)}</Text>
            </View>
          ))}
        </View>

        <BillBox bill={o.bill} />

        <View className="gap-2 rounded-lg bg-surface p-3">
          <Text variant="label">Order details</Text>
          <Detail label="Paid by" value={`${paymentLabel[o.paymentMethod]} · ${o.paymentStatus === 'paid' ? 'paid' : o.paymentStatus === 'pending' ? (o.paymentMethod === 'cod' ? 'pay on delivery' : 'waiting') : o.paymentStatus.replace('_', ' ')}`} />
          <Detail label="Deliver to" value={`${o.address.receiverName}, ${addressLine(o.address)}`} />
          {o.deliveryInstructions && <Detail label="Instructions" value={o.deliveryInstructions} />}
          {o.timeline.map((t) => (
            <Detail key={t.status + t.at} label={shortDateTime(t.at)} value={t.label} />
          ))}
        </View>

        <Actions order={o} />
      </ScrollView>
    </View>
  );
}

function Detail({ label, value }: { label: string; value: string }) {
  return (
    <View className="flex-row gap-3">
      <Text variant="caption" className="w-28">
        {label}
      </Text>
      <Text variant="caption" tone="default" className="flex-1">
        {value}
      </Text>
    </View>
  );
}

function PayNow({ order: o }: { order: Order }) {
  const putOrder = usePutOrder();
  const [busy, setBusy] = useState(false);
  const pay = async () => {
    setBusy(true);
    try {
      const r = (await api.request('POST /orders/{id}/payment/retry', { params: { id: o.id } })).data;
      if (!r.razorpay) return;
      const paid = await startPayment(r.razorpay);
      if (paid.ok) putOrder((await api.request('POST /orders/{id}/payment/verify', { params: { id: o.id }, body: { razorpayOrderId: r.razorpay.razorpayOrderId, ...paid } })).data);
      else toast(paid.reason === 'failed' ? 'Payment failed. No money was taken.' : 'Payment not finished.');
    } catch (e) {
      toast(isApiError(e) ? e.message : (e as Error).message);
    } finally {
      setBusy(false);
    }
  };
  return (
    <View className="gap-2 rounded-lg border border-warning bg-warning-soft p-3">
      <Text variant="label">Waiting for payment</Text>
      <Text variant="caption" tone="default">
        The store starts packing once you pay. Unpaid orders are cancelled after 15 minutes.
      </Text>
      <Button title={`Pay ${formatPaise(o.bill.grandTotal)}`} look="accent" loading={busy} onPress={pay} />
    </View>
  );
}

function RateBox({ order: o }: { order: Order }) {
  const { colors } = useTheme();
  const putOrder = usePutOrder();
  const [stars, setStars] = useState(0);
  const [busy, setBusy] = useState(false);
  const send = async () => {
    setBusy(true);
    try {
      await api.request('POST /orders/{id}/rating', { params: { id: o.id }, body: { deliveryRating: stars } });
      putOrder({ ...o, canRate: false });
      toast('Thanks for rating!');
    } catch (e) {
      toast(isApiError(e) ? e.message : 'Couldn’t send your rating.');
    } finally {
      setBusy(false);
    }
  };
  return (
    <View className="items-center gap-2 rounded-lg bg-surface p-4">
      <Text variant="label">How was your delivery?</Text>
      <View className="flex-row gap-2">
        {[1, 2, 3, 4, 5].map((n) => (
          <Pressable key={n} accessibilityRole="button" accessibilityLabel={`${n} star${n > 1 ? 's' : ''}`} hitSlop={4} onPress={() => setStars(n)}>
            <Ionicons name={n <= stars ? 'star' : 'star-outline'} size={32} color={colors.warning.DEFAULT} />
          </Pressable>
        ))}
      </View>
      {stars > 0 && <Button title="Send rating" size="sm" loading={busy} onPress={send} />}
    </View>
  );
}

function Actions({ order: o }: { order: Order }) {
  const qc = useQueryClient();
  const putOrder = usePutOrder();
  const [cancelling, setCancelling] = useState(false);
  const [busy, setBusy] = useState(false);

  const cancel = async (reasonCode: CancelOrderRequest['reasonCode']) => {
    setBusy(true);
    try {
      putOrder((await api.request('POST /orders/{id}/cancel', { params: { id: o.id }, body: { reasonCode } })).data);
      setCancelling(false);
      toast('Order cancelled');
    } catch (e) {
      toast(isApiError(e) ? e.message : 'Couldn’t cancel the order.');
      // The order moved on (e.g. packed) since this screen last checked: show where it is now
      setCancelling(false);
      void qc.invalidateQueries({ queryKey: ['order'] });
    } finally {
      setBusy(false);
    }
  };

  const reorder = async () => {
    try {
      await api.request('POST /orders/{id}/reorder', { params: { id: o.id } });
      await qc.invalidateQueries({ queryKey: ['cart'] });
      router.push('/cart');
    } catch {
      toast('Couldn’t add these items again.');
    }
  };

  return (
    <View className="gap-2">
      {cancelling ? (
        <View className="gap-1 rounded-lg bg-surface p-3">
          <Text variant="label" className="mb-1">
            Why are you cancelling?
          </Text>
          {REASONS.map((r) => (
            <Pressable key={r.code} accessibilityRole="button" disabled={busy} onPress={() => cancel(r.code)} className="rounded-lg px-2 py-2.5 active:bg-danger-soft">
              <Text variant="label">{r.label}</Text>
            </Pressable>
          ))}
          <Button title="Keep my order" look="ghost" onPress={() => setCancelling(false)} />
        </View>
      ) : (
        o.canCancel && <Button title="Cancel order" look="outline" fullWidth onPress={() => setCancelling(true)} />
      )}
      {o.canReorder && !LIVE.includes(o.status) && <Button title="Order again" fullWidth onPress={reorder} />}
      {o.invoiceUrl && <Button title="Download invoice" look="ghost" fullWidth onPress={() => void Linking.openURL(o.invoiceUrl!)} />}
      <Button title="Get help with this order" look="ghost" fullWidth onPress={() => router.push({ pathname: '/help', params: { orderId: o.id } })} />
    </View>
  );
}
