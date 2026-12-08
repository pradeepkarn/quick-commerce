import Ionicons from '@expo/vector-icons/Ionicons';
import { Image } from 'expo-image';
import { router } from 'expo-router';
import { useState } from 'react';
import { ActivityIndicator, Pressable, ScrollView, TextInput, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import type { Cart, CartItem } from '@sprynt/types';
import { AddStepper, Button, cn, formatPaise, PriceTag, Text } from '@sprynt/ui';

import { BillBox } from '@/components/BillBox';
import { ScreenHeader } from '@/components/ScreenHeader';
import { useCart, useCartAction } from '@/lib/queries';
import { useSession } from '@/lib/session';
import { useTheme } from '@/lib/theme';
import { toast } from '@/lib/toast';

export default function CartScreen() {
  const insets = useSafeAreaInsets();
  const { colors } = useTheme();
  const { data: cart, isPending } = useCart();
  const signedIn = useSession((s) => !!s.token);

  if (isPending || !cart) {
    return (
      <View className="flex-1 bg-surface-sunken">
        <ScreenHeader title="Cart" />
        <ActivityIndicator className="py-16" color={colors.primary.DEFAULT} />
      </View>
    );
  }

  if (cart.items.length === 0 && cart.unavailableItems.length === 0) {
    return (
      <View className="flex-1 bg-surface-sunken">
        <ScreenHeader title="Cart" />
        <View className="flex-1 items-center justify-center gap-3 px-10">
          <Ionicons name="basket-outline" size={64} color={colors.primary[300]} />
          <Text variant="heading">Your cart is empty</Text>
          <Text tone="muted" className="text-center">
            Add a few things and we’ll bring them over in minutes.
          </Text>
          <Button title="Start shopping" onPress={() => router.replace('/home')} className="mt-2" />
        </View>
      </View>
    );
  }

  const checkout = () => {
    if (!cart.canCheckout) return;
    if (signedIn) router.push('/checkout');
    else router.push({ pathname: '/login', params: { next: '/checkout' } });
  };

  return (
    <View className="flex-1 bg-surface-sunken">
      <ScreenHeader title="Cart" subtitle={`${cart.itemCount} ${cart.itemCount === 1 ? 'item' : 'items'}`} />
      <ScrollView contentContainerStyle={{ padding: 12, paddingBottom: 140, gap: 12 }}>
        <View className="flex-row items-center gap-3 rounded-lg bg-primary px-3 py-3">
          <View className="h-9 w-9 items-center justify-center rounded-full bg-accent">
            <Ionicons name="flash" size={18} color={colors.primary[900]} />
          </View>
          <View className="flex-1">
            <Text variant="label" tone="inverse">
              {cart.etaMinutes ? `Delivery in ${cart.etaMinutes} minutes` : 'Delivery'}
            </Text>
            <Text variant="caption" tone="inverse" className="opacity-75">
              Shipment of {cart.itemCount} {cart.itemCount === 1 ? 'item' : 'items'}
            </Text>
          </View>
        </View>

        {cart.nudges.map((n) => (
          <View key={n} className="flex-row items-center gap-2 rounded-lg bg-accent-100 px-3 py-2">
            <Ionicons name="sparkles" size={16} color={colors.accent[800]} />
            <Text variant="caption" className="flex-1 font-semibold text-accent-800">
              {n}
            </Text>
          </View>
        ))}

        <View className="rounded-lg bg-surface px-3">
          {cart.items.map((i) => (
            <CartRow key={i.variant.id} item={i} />
          ))}
        </View>

        {cart.unavailableItems.length > 0 && (
          <View className="rounded-lg bg-surface px-3">
            <Text variant="label" tone="danger" className="pt-3">
              No longer available
            </Text>
            {cart.unavailableItems.map((i) => (
              <CartRow key={i.variant.id} item={i} unavailable />
            ))}
          </View>
        )}

        {signedIn ? (
          <>
            <CouponBox cart={cart} />
            <TipBox cart={cart} />
          </>
        ) : (
          <View className="flex-row items-center gap-2 rounded-lg bg-surface p-3">
            <Ionicons name="ticket-outline" size={18} color={colors.primary.DEFAULT} />
            <Text variant="caption" className="flex-1">
              Sign in to use coupons and tip your rider.
            </Text>
          </View>
        )}

        <BillBox bill={cart.bill} />

        <Text variant="caption" className="px-1">
          Cancel for free until your order is packed. Items are sold by OriginItems.
        </Text>
      </ScrollView>

      <View className="absolute inset-x-0 bottom-0 gap-2 border-t border-surface-line bg-surface px-4 pt-3" style={{ paddingBottom: insets.bottom + 12 }}>
        {cart.blockReason && (
          <Text variant="caption" tone="danger" className="text-center">
            {cart.blockReason}
          </Text>
        )}
        <Pressable
          accessibilityRole="button"
          accessibilityState={{ disabled: !cart.canCheckout }}
          disabled={!cart.canCheckout}
          onPress={checkout}
          className={cn('h-14 flex-row items-center justify-between rounded-lg px-4', cart.canCheckout ? 'bg-primary active:bg-primary-700' : 'bg-surface-line')}
        >
          <View>
            <Text variant="label" tone={cart.canCheckout ? 'inverse' : 'muted'}>
              {formatPaise(cart.bill.grandTotal)}
            </Text>
            <Text variant="tiny" tone={cart.canCheckout ? 'accent' : 'muted'}>
              TOTAL
            </Text>
          </View>
          <Text variant="label" tone={cart.canCheckout ? 'inverse' : 'muted'}>
            {signedIn ? 'Checkout  ›' : 'Sign in to order  ›'}
          </Text>
        </Pressable>
      </View>
    </View>
  );
}

function CartRow({ item, unavailable }: { item: CartItem; unavailable?: boolean }) {
  const { setQty, pendingId } = useCartAction();
  const v = item.variant;
  return (
    <View className={cn('flex-row items-center gap-3 border-b border-surface-line py-3', unavailable && 'opacity-60')}>
      <Pressable onPress={() => router.push({ pathname: '/product/[id]', params: { id: item.product.id } })}>
        <Image source={{ uri: item.product.image.thumbUrl }} style={{ width: 56, height: 56, borderRadius: 10, backgroundColor: '#F6F5F9' }} />
      </Pressable>
      <View className="flex-1 gap-0.5">
        <Text variant="label" numberOfLines={2}>
          {item.product.name}
        </Text>
        <Text variant="caption">{v.label}</Text>
        {!unavailable && <PriceTag price={item.lineTotal} mrp={item.lineMrp} />}
      </View>
      {unavailable ? (
        <Button title="Remove" look="ghost" size="sm" onPress={() => setQty(v.id, 0)} />
      ) : (
        <AddStepper qty={item.qty} onChange={(q) => setQty(v.id, q)} max={v.maxQty} busy={pendingId === v.id} />
      )}
    </View>
  );
}

function CouponBox({ cart }: { cart: Cart }) {
  const { colors } = useTheme();
  const { applyCoupon, removeCoupon } = useCartAction();
  const [code, setCode] = useState('');
  const [busy, setBusy] = useState(false);

  const apply = async () => {
    if (!code.trim()) return;
    setBusy(true);
    try {
      await applyCoupon(code.trim());
      setCode('');
      toast('Coupon applied');
    } catch {
      // The toast from the cart action already explains why
    } finally {
      setBusy(false);
    }
  };

  if (cart.coupon) {
    return (
      <View className="flex-row items-center gap-3 rounded-lg border border-dashed border-success bg-success-soft p-3">
        <Ionicons name="checkmark-circle" size={20} color={colors.success.DEFAULT} />
        <View className="flex-1">
          <Text variant="label">{cart.coupon.code} applied</Text>
          <Text variant="caption" tone="success">
            You save {formatPaise(cart.coupon.discount)}
          </Text>
        </View>
        <Button title="Remove" look="ghost" size="sm" onPress={() => void removeCoupon().catch(() => undefined)} />
      </View>
    );
  }

  return (
    <View className="flex-row items-center gap-2 rounded-lg bg-surface p-3">
      <Ionicons name="ticket-outline" size={18} color={colors.primary.DEFAULT} />
      <TextInput
        value={code}
        onChangeText={setCode}
        autoCapitalize="characters"
        placeholder="Coupon code"
        placeholderTextColor={colors.ink.faint}
        accessibilityLabel="Coupon code"
        className="h-10 flex-1 text-base text-ink"
      />
      <Button title="Apply" look="outline" size="sm" loading={busy} onPress={apply} />
    </View>
  );
}

function TipBox({ cart }: { cart: Cart }) {
  const { setTip } = useCartAction();
  return (
    <View className="gap-2 rounded-lg bg-surface p-3">
      <Text variant="label">Tip your rider</Text>
      <Text variant="caption">All of it goes to them.</Text>
      <View className="flex-row gap-2">
        {cart.tipOptions.map((t) => {
          const on = cart.tip === t;
          return (
            <Pressable
              key={t}
              accessibilityRole="radio"
              accessibilityState={{ selected: on }}
              onPress={() => void setTip(on ? 0 : t).catch(() => undefined)}
              className={cn('flex-1 items-center rounded-lg border-[1.5px] py-2', on ? 'border-primary bg-primary-50' : 'border-surface-line')}
            >
              <Text variant="label" tone={on ? 'primary' : 'default'}>
                {formatPaise(t)}
              </Text>
            </Pressable>
          );
        })}
      </View>
    </View>
  );
}
