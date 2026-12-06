import Ionicons from '@expo/vector-icons/Ionicons';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { router, useLocalSearchParams } from 'expo-router';
import { type ComponentRef, useEffect, useRef, useState } from 'react';
import { ActivityIndicator, Keyboard, Linking, Platform, Pressable, ScrollView, TextInput, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { isApiError } from '@sprynt/api';
import { colors } from '@sprynt/brand';
import { Badge, Button, formatPaise, Text } from '@sprynt/ui';

import { api } from '@/lib/api';

export default function DeliveryDetail() {
  const insets = useSafeAreaInsets();
  const qc = useQueryClient();
  const { id } = useLocalSearchParams<{ id: string }>();
  const [otp, setOtp] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [kbHeight, setKbHeight] = useState(0);
  const scrollRef = useRef<ComponentRef<typeof ScrollView>>(null);

  useEffect(() => {
    const showEvent = Platform.OS === 'ios' ? 'keyboardWillShow' : 'keyboardDidShow';
    const hideEvent = Platform.OS === 'ios' ? 'keyboardWillHide' : 'keyboardDidHide';
    const s1 = Keyboard.addListener(showEvent, (e) => {
      setKbHeight(e.endCoordinates.height);
      setTimeout(() => scrollRef.current?.scrollToEnd({ animated: true }), 80);
    });
    const s2 = Keyboard.addListener(hideEvent, () => setKbHeight(0));
    return () => {
      s1.remove();
      s2.remove();
    };
  }, []);

  const active = useQuery({
    queryKey: ['rider-active'],
    queryFn: async () => (await api.request('GET /rider/orders/active')).data,
  });

  const order = (active.data ?? []).find((o) => o.id === id);

  const updateStatus = useMutation({
    mutationFn: async (vars: { status: 'picked_up' | 'arriving' | 'delivered'; deliveryOtp?: string }) =>
      (await api.request('POST /rider/orders/{id}/status', { params: { id }, body: vars })).data,
    onSuccess: (updated) => {
      setError(null);
      void qc.invalidateQueries({ queryKey: ['rider-active'] });
      void qc.invalidateQueries({ queryKey: ['rider-profile'] });
      if (updated.status === 'delivered') {
        router.replace('/dashboard');
      }
    },
    onError: (e) => {
      setError(isApiError(e) ? e.message : 'Could not update delivery.');
    },
  });

  if (active.isPending) {
    return (
      <View className="flex-1 items-center justify-center bg-surface">
        <ActivityIndicator color={colors.primary.DEFAULT} />
      </View>
    );
  }

  if (!order) {
    return (
      <View className="flex-1 items-center justify-center gap-3 bg-surface p-6">
        <Text>Delivery not found or already completed.</Text>
        <Button title="Back to Dashboard" onPress={() => router.replace('/dashboard')} />
      </View>
    );
  }

  return (
    <View className="flex-1 bg-surface-sunken">
      <View className="flex-row items-center gap-2 border-b border-surface-line bg-surface px-4 pb-3" style={{ paddingTop: insets.top + 10 }}>
        <Pressable onPress={() => router.back()}>
          <Ionicons name="arrow-back" size={22} color={colors.ink.DEFAULT} />
        </Pressable>
        <Text variant="heading" className="flex-1">
          {order.orderNumber}
        </Text>
        <Badge label={order.status} tone="primary" />
      </View>

      <ScrollView
        ref={scrollRef}
        contentContainerStyle={{ padding: 14, gap: 14, paddingBottom: kbHeight + 40 }}
        keyboardShouldPersistTaps="handled"
      >
        <View className="gap-2 rounded-xl border border-surface-line bg-surface p-4">
          <Text variant="label">Pick Up From</Text>
          <Text>{order.pickup.name || 'Store'}</Text>
          {order.pickup.addressLine ? <Text tone="muted">{order.pickup.addressLine}</Text> : null}
          {order.pickup.location ? (
            <View className="mt-2 flex-row gap-2">
              <Button
                title="Navigate to Store"
                look="outline"
                onPress={() => void Linking.openURL(`https://maps.google.com/?q=${order.pickup.location?.lat},${order.pickup.location?.lng}`)}
              />
            </View>
          ) : null}
        </View>

        <View className="gap-2 rounded-xl border border-surface-line bg-surface p-4">
          <Text variant="label">Customer &amp; Drop Address</Text>
          <Text>{order.customerName}</Text>
          <Text tone="muted">{order.addressLine}</Text>
          {order.deliveryInstructions ? (
            <Text variant="caption" tone="warning">
              Note: {order.deliveryInstructions}
            </Text>
          ) : null}
          <View className="mt-2 flex-row gap-2">
            {order.customerPhone ? (
              <Button title="Call Customer" look="outline" onPress={() => void Linking.openURL(`tel:${order.customerPhone}`)} />
            ) : null}
            <Button
              title="Navigate"
              look="outline"
              onPress={() => void Linking.openURL(`https://maps.google.com/?q=${order.destination.lat},${order.destination.lng}`)}
            />
          </View>
        </View>

        <View className="gap-2 rounded-xl border border-surface-line bg-surface p-4">
          <Text variant="label">Items ({order.itemCount})</Text>
          {order.items.map((it, i) => (
            <Text key={i} variant="caption" tone="muted">
              {it.qty}× {it.name} {it.variantLabel ? `(${it.variantLabel})` : ''}
            </Text>
          ))}
          {order.paymentMethod === 'cod' && order.paymentStatus !== 'paid' ? (
            <View className="mt-2 rounded-lg bg-warning-soft p-3">
              <Text variant="label" tone="warning">
                Collect COD Cash: {formatPaise(order.grandTotal)}
              </Text>
            </View>
          ) : (
            <Text variant="caption" tone="success">
              Prepaid — No cash to collect
            </Text>
          )}
        </View>

        {order.status === 'rider_assigned' ? (
          <Button
            title={updateStatus.isPending ? 'Updating...' : 'Picked Up — On the way'}
            look="accent"
            size="lg"
            disabled={updateStatus.isPending}
            onPress={() => updateStatus.mutate({ status: 'picked_up' })}
          />
        ) : null}

        {order.status === 'picked_up' ? (
          <Button
            title={updateStatus.isPending ? 'Updating...' : 'Reached Area — Arriving'}
            look="primary"
            size="lg"
            disabled={updateStatus.isPending}
            onPress={() => updateStatus.mutate({ status: 'arriving' })}
          />
        ) : null}

        {order.status === 'picked_up' || order.status === 'arriving' ? (
          <View className="gap-3 rounded-xl border border-surface-line bg-surface p-4">
            <Text variant="label">Enter 4-digit Delivery OTP from Customer</Text>
            {error ? (
              <Text variant="caption" tone="danger">
                {error}
              </Text>
            ) : null}
            <TextInput
              value={otp}
              onChangeText={setOtp}
              onFocus={() => setTimeout(() => scrollRef.current?.scrollToEnd({ animated: true }), 100)}
              keyboardType="number-pad"
              maxLength={4}
              placeholder="4-digit OTP"
              placeholderTextColor={colors.ink.faint}
              className="h-12 rounded-lg border border-surface-line px-3 text-lg font-bold tracking-widest text-ink"
            />
            <Button
              title={updateStatus.isPending ? 'Completing...' : 'Verify OTP & Mark Delivered'}
              look="accent"
              size="lg"
              disabled={updateStatus.isPending || otp.trim().length < 4}
              onPress={() => updateStatus.mutate({ status: 'delivered', deliveryOtp: otp.trim() })}
            />
          </View>
        ) : error ? (
          <Text variant="caption" tone="danger">
            {error}
          </Text>
        ) : null}
      </ScrollView>
    </View>
  );
}
