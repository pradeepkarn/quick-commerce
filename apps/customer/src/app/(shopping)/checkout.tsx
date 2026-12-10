import Ionicons from '@expo/vector-icons/Ionicons';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Redirect, router } from 'expo-router';
import { useEffect, useRef, useState } from 'react';
import { ActivityIndicator, Pressable, ScrollView, TextInput, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { isApiError } from '@sprynt/api';
import type { PaymentMethod } from '@sprynt/types';
import { Button, cn, formatPaise, Text } from '@sprynt/ui';

import { BillBox } from '@/components/BillBox';
import { ScreenHeader } from '@/components/ScreenHeader';
import { useAddresses, usePutOrder } from '@/lib/account';
import { addressLabel, addressLine } from '@/lib/address';
import { api } from '@/lib/api';
import { paymentLabel } from '@/lib/orders';
import { startPayment } from '@/lib/payments';
import { useCart } from '@/lib/queries';
import { useSession } from '@/lib/session';
import { useTheme } from '@/lib/theme';
import { toast } from '@/lib/toast';

const METHODS: { value: PaymentMethod; icon: keyof typeof Ionicons.glyphMap; note: string }[] = [
  { value: 'upi', icon: 'phone-portrait-outline', note: 'Any UPI app' },
  { value: 'card', icon: 'card-outline', note: 'Credit or debit card' },
  { value: 'netbanking', icon: 'business-outline', note: 'All major banks' },
  { value: 'cod', icon: 'cash-outline', note: 'Pay cash or UPI to the rider' },
];

export default function Checkout() {
  const insets = useSafeAreaInsets();
  const { colors } = useTheme();
  const qc = useQueryClient();
  const signedIn = useSession((s) => !!s.token);
  const { data: cart, refetch } = useCart();
  const addresses = useAddresses();
  const putOrder = usePutOrder();
  const config = useQuery({ queryKey: ['app-config'], queryFn: async () => (await api.request('GET /app/config')).data, staleTime: Infinity });

  const [method, setMethod] = useState<PaymentMethod>('upi');
  const [noBell, setNoBell] = useState(false);
  const [atDoor, setAtDoor] = useState(false);
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  const picked = useRef(false);

  // No address on the cart yet: use the default one, if the store serves it
  useEffect(() => {
    if (picked.current || !cart || cart.address || !addresses.data) return;
    const best = addresses.data.find((a) => a.isDefault && a.serviceable) ?? addresses.data.find((a) => a.serviceable);
    if (!best) return;
    picked.current = true;
    void api.request('PUT /cart/address', { body: { addressId: best.id } }).then((r) => qc.setQueriesData({ queryKey: ['cart', r.data.storeId] }, r.data));
  }, [cart, addresses.data, qc]);

  if (!signedIn) return <Redirect href={{ pathname: '/login', params: { next: '/checkout' } }} />;
  if (!cart) return <ActivityIndicator className="flex-1" color={colors.primary.DEFAULT} />;
  if (cart.items.length === 0) return <Redirect href="/cart" />;

  const methods = METHODS.filter((m) => m.value !== 'cod' || config.data?.features.cod !== false);
  const ready = cart.canCheckout && !!cart.address;

  const place = async () => {
    if (!cart.address) return;
    setBusy(true);
    try {
      const r = (
        await api.request('POST /orders', {
          body: { cartVersion: cart.version, addressId: cart.address.id, paymentMethod: method, deliveryInstructions: note.trim() || undefined, dontRingBell: noBell, leaveAtDoor: atDoor },
        })
      ).data;
      void qc.invalidateQueries({ queryKey: ['cart'] });
      putOrder(r.order);

      if (r.razorpay) {
        const paid = await startPayment(r.razorpay);
        if (paid.ok) {
          try {
            putOrder((await api.request('POST /orders/{id}/payment/verify', { params: { id: r.order.id }, body: { razorpayOrderId: r.razorpay.razorpayOrderId, ...paid } })).data);
          } catch (e) {
            toast(isApiError(e) ? e.message : 'Payment could not be confirmed.');
          }
        } else {
          toast(paid.reason === 'failed' ? 'Payment failed. No money was taken. You can retry from the order.' : 'Payment not finished. You can pay from the order within 15 minutes.');
        }
      }
      if (router.canDismiss()) router.dismissAll();
      router.replace({ pathname: '/order/[id]', params: { id: r.order.id, placed: '1' } });
    } catch (e) {
      if (isApiError(e) && (e.code === 'cart_changed' || e.code === 'out_of_stock')) {
        await refetch();
        toast('Your cart changed. Please check the new total.');
      } else toast(isApiError(e) ? e.message : (e as Error).message || 'Something went wrong. Please try again.');
    } finally {
      setBusy(false);
    }
  };

  const toggle = (on: boolean, label: string, onPress: () => void) => (
    <Pressable accessibilityRole="checkbox" accessibilityState={{ checked: on }} onPress={onPress} className={cn('flex-1 items-center rounded-lg border-[1.5px] px-2 py-2.5', on ? 'border-primary bg-primary-50' : 'border-surface-line')}>
      <Text variant="caption" tone={on ? 'primary' : 'default'} className="text-center font-semibold">
        {label}
      </Text>
    </Pressable>
  );

  return (
    <View className="flex-1 bg-surface-sunken">
      <ScreenHeader title="Checkout" subtitle={cart.etaMinutes ? `Arrives in about ${cart.etaMinutes} minutes` : null} />
      <ScrollView contentContainerStyle={{ padding: 12, gap: 12, paddingBottom: 140 }}>
        <View className="gap-2.5 rounded-lg border border-surface-line bg-surface p-3.5">
          <View className="flex-row items-center justify-between">
            <Text variant="heading">Delivering to</Text>
            <Pressable accessibilityRole="button" hitSlop={8} onPress={() => router.push({ pathname: '/addresses', params: { select: '1' } })}>
              <Text variant="label" tone="primary">
                {cart.address ? 'Change' : 'Choose'}
              </Text>
            </Pressable>
          </View>
          {cart.address ? (
            <View className="flex-row gap-2">
              <Ionicons name="location" size={20} color={colors.primary.DEFAULT} />
              <View className="flex-1">
                <Text variant="label">{addressLabel(cart.address)}</Text>
                <Text variant="caption" tone="default">
                  {addressLine(cart.address)}
                </Text>
                <Text variant="caption">
                  {cart.address.receiverName} · {cart.address.receiverPhone}
                </Text>
              </View>
            </View>
          ) : addresses.isPending ? (
            <ActivityIndicator color={colors.primary.DEFAULT} />
          ) : (
            <Button title="Add delivery address" look="outline" onPress={() => router.push({ pathname: '/address-edit', params: { select: '1' } })} />
          )}
        </View>

        <View className="gap-2.5 rounded-lg border border-surface-line bg-surface p-3.5">
          <Text variant="heading">Delivery instructions</Text>
          <View className="flex-row gap-2">
            {toggle(noBell, 'Don’t ring the bell', () => setNoBell(!noBell))}
            {toggle(atDoor, 'Leave at the door', () => setAtDoor(!atDoor))}
          </View>
          <TextInput
            value={note}
            onChangeText={setNote}
            placeholder="Anything else for the rider? (optional)"
            placeholderTextColor={colors.ink.faint}
            accessibilityLabel="Note for the rider"
            maxLength={200}
            className="h-11 rounded-lg border border-surface-line px-3 text-sm text-ink"
          />
        </View>

        <View className="gap-1.5 rounded-lg border border-surface-line bg-surface p-3.5">
          <Text variant="heading" className="mb-1">
            Pay with
          </Text>
          {methods.map((m) => {
            const on = method === m.value;
            return (
              <Pressable
                key={m.value}
                accessibilityRole="radio"
                accessibilityState={{ selected: on }}
                onPress={() => setMethod(m.value)}
                className={cn('flex-row items-center gap-3 rounded-lg px-2 py-2.5', on && 'bg-primary-50')}
              >
                <Ionicons name={m.icon} size={20} color={on ? colors.primary.DEFAULT : colors.ink.muted} />
                <View className="flex-1">
                  <Text variant="label">{paymentLabel[m.value]}</Text>
                  <Text variant="caption">{m.note}</Text>
                </View>
                <View className={cn('h-5 w-5 items-center justify-center rounded-full border-2', on ? 'border-primary' : 'border-surface-line')}>
                  {on && <View className="h-2.5 w-2.5 rounded-full bg-primary" />}
                </View>
              </Pressable>
            );
          })}
        </View>

        <BillBox bill={cart.bill} />
      </ScrollView>

      <View className="absolute inset-x-0 bottom-0 gap-2 border-t border-surface-line bg-surface px-4 pt-3" style={{ paddingBottom: insets.bottom + 12 }}>
        {cart.blockReason && (
          <Text variant="caption" tone="danger" className="text-center">
            {cart.blockReason}
          </Text>
        )}
        <Button
          title={method === 'cod' ? `Place order · ${formatPaise(cart.bill.grandTotal)}` : `Pay ${formatPaise(cart.bill.grandTotal)}`}
          look={method === 'cod' ? 'primary' : 'accent'}
          size="lg"
          fullWidth
          loading={busy}
          disabled={!ready}
          onPress={place}
        />
      </View>
    </View>
  );
}
