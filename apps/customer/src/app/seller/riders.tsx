import Ionicons from '@expo/vector-icons/Ionicons';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Redirect, router } from 'expo-router';
import { useState } from 'react';
import { ActivityIndicator, Alert, Pressable, ScrollView, TextInput, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { isApiError } from '@sprynt/api';
import { brand, colors } from '@sprynt/brand';
import type { AddSellerRiderRequest, SellerRider } from '@sprynt/types';
import { Badge, Button, cn, Text } from '@sprynt/ui';

import { sellerApi } from '@/seller/lib/api';
import { useKeyboardLift, type ScrollViewRef } from '@/seller/lib/keyboard';
import { useCurrentStore } from '@/seller/lib/stores';

type Vehicle = NonNullable<AddSellerRiderRequest['vehicleType']>;
const VEHICLES: { value: Vehicle; label: string }[] = [
  { value: 'bike', label: 'Bike' },
  { value: 'scooter', label: 'Scooter' },
  { value: 'cycle', label: 'Cycle' },
  { value: 'ev', label: 'EV' },
];

/** Owner: the merchant's own riders. They deliver for stores set to "Own riders" and sign in to the rider app. */
export default function Riders() {
  const insets = useSafeAreaInsets();
  const keypad = useKeyboardLift<ScrollViewRef>();
  const qc = useQueryClient();
  const { store, role } = useCurrentStore();
  const [phone, setPhone] = useState('');
  const [vehicle, setVehicle] = useState<Vehicle>('bike');
  const [error, setError] = useState<string | null>(null);

  const key = ['seller-riders', store?.id];
  const riders = useQuery({
    queryKey: key,
    queryFn: async () => (await sellerApi.request('GET /seller/riders')).data,
    enabled: !!store && role === 'owner',
  });

  const add = useMutation({
    mutationFn: async () => (await sellerApi.request('POST /seller/riders', { body: { phone: phone.trim(), vehicleType: vehicle } })).data,
    onSuccess: () => {
      setPhone('');
      setError(null);
      void qc.invalidateQueries({ queryKey: key });
    },
    onError: (e) => {
      const field = isApiError(e) ? e.fields?.phone?.[0] : undefined;
      setError(field ?? (isApiError(e) ? e.message : 'Could not add this rider.'));
    },
  });

  const remove = useMutation({
    mutationFn: async (r: SellerRider) => sellerApi.request('DELETE /seller/riders/{riderId}', { params: { riderId: r.id } }),
    onSuccess: () => void qc.invalidateQueries({ queryKey: key }),
  });

  if (store && role !== 'owner') return <Redirect href="/seller/dashboard" />;

  const confirmRemove = (r: SellerRider) =>
    Alert.alert('Remove rider?', `${r.name || r.phone} will stop getting your delivery jobs.`, [
      { text: 'Cancel', style: 'cancel' },
      { text: 'Remove', style: 'destructive', onPress: () => remove.mutate(r) },
    ]);

  const active = (riders.data ?? []).filter((r) => r.isActive);

  return (
    <View className="flex-1 bg-surface-sunken">
      <View className="gap-1 border-b border-surface-line bg-surface px-4 pb-3" style={{ paddingTop: insets.top + 10 }}>
        <Pressable onPress={() => router.back()} className="flex-row items-center gap-2">
          <Ionicons name="arrow-back" size={22} color={colors.ink.DEFAULT} />
          <Text variant="heading">Your Riders</Text>
        </Pressable>
        <Text variant="caption" tone="muted">
          Your riders deliver orders from stores set to &quot;Own riders&quot;. They sign in to the {brand.apps.rider.displayName} app with this mobile number.
        </Text>
      </View>

      <ScrollView {...keypad.scrollProps} contentContainerStyle={{ padding: 16, gap: 12, paddingBottom: 16 + keypad.pad }}>
        <View className="gap-3 rounded-xl border border-surface-line bg-surface p-4">
          <TextInput
            value={phone}
            onChangeText={(t) => setPhone(t.replace(/\D/g, '').slice(0, 10))}
            placeholder="Rider's 10-digit mobile number"
            placeholderTextColor={colors.ink.faint}
            keyboardType="number-pad"
            accessibilityLabel="Rider mobile number"
            className="h-11 rounded-lg border border-surface-line bg-surface-sunken px-3 text-base text-ink"
          />
          <View className="flex-row gap-2">
            {VEHICLES.map((v) => (
              <Pressable
                key={v.value}
                accessibilityRole="radio"
                accessibilityState={{ selected: vehicle === v.value }}
                onPress={() => setVehicle(v.value)}
                className={cn('flex-1 items-center rounded-lg border py-2', vehicle === v.value ? 'border-primary bg-primary-50' : 'border-surface-line')}
              >
                <Text variant="label" tone={vehicle === v.value ? 'primary' : 'default'}>
                  {v.label}
                </Text>
              </Pressable>
            ))}
          </View>
          {error ? (
            <Text variant="caption" tone="danger">
              {error}
            </Text>
          ) : null}
          <Button title={add.isPending ? 'Adding...' : 'Add rider'} disabled={phone.length !== 10 || add.isPending} onPress={() => add.mutate()} />
        </View>

        {riders.isPending && <ActivityIndicator className="py-6" color={colors.primary.DEFAULT} />}
        {riders.isSuccess && active.length === 0 ? (
          <View className="items-center rounded-xl border border-surface-line bg-surface p-5">
            <Text tone="muted">No riders yet. Orders from &quot;Own riders&quot; stores need at least one.</Text>
          </View>
        ) : null}
        {active.map((r) => (
          <View key={r.id} className="flex-row items-center gap-3 rounded-xl border border-surface-line bg-surface p-4">
            <View className="flex-1 gap-0.5">
              <Text variant="label">{r.name || 'No name yet'}</Text>
              <Text variant="caption" tone="muted">
                +91 {r.phone} · {VEHICLES.find((v) => v.value === r.vehicleType)?.label ?? r.vehicleType}
              </Text>
            </View>
            <Badge label={r.isOnline ? 'Online' : 'Offline'} tone={r.isOnline ? 'success' : 'warning'} />
            <Pressable accessibilityRole="button" accessibilityLabel={`Remove ${r.name || r.phone}`} onPress={() => confirmRemove(r)} hitSlop={8}>
              <Ionicons name="trash-outline" size={20} color={colors.danger.DEFAULT} />
            </Pressable>
          </View>
        ))}
      </ScrollView>
    </View>
  );
}
