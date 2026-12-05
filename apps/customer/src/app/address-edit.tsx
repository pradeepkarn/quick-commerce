import { useQueryClient } from '@tanstack/react-query';
import { router, useLocalSearchParams } from 'expo-router';
import { useEffect, useRef, useState } from 'react';
import { KeyboardAvoidingView, Platform, Pressable, ScrollView, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { isApiError } from '@sprynt/api';
import type { AddressInput, AddressLabel, LatLng } from '@sprynt/types';
import { Button, cn, Text } from '@sprynt/ui';

import { Field, fieldError } from '@/components/Field';
import { MapPicker } from '@/components/MapPicker';
import { ScreenHeader } from '@/components/ScreenHeader';
import { useAddresses, useSaveAddress } from '@/lib/account';
import { api } from '@/lib/api';
import { placeAt } from '@/lib/geo';
import { useSession } from '@/lib/session';

const LABELS: { value: AddressLabel; text: string }[] = [
  { value: 'home', text: 'Home' },
  { value: 'work', text: 'Work' },
  { value: 'other', text: 'Other' },
];

/** Add or edit an address: map pin first, then the details a rider needs. */
export default function AddressEdit() {
  const { id, select } = useLocalSearchParams<{ id?: string; select?: string }>();
  const insets = useSafeAreaInsets();
  const qc = useQueryClient();
  const user = useSession((s) => s.user);
  const spot = useSession((s) => s.spot);
  const existing = useAddresses().data?.find((a) => a.id === id);
  const save = useSaveAddress();

  const [f, setF] = useState<AddressInput>(() => ({
    label: 'home',
    customLabel: null,
    houseDetails: '',
    area: spot?.title ?? '',
    landmark: null,
    city: spot?.subtitle.split(', ')[0] ?? '',
    state: spot?.subtitle.split(', ')[1] ?? '',
    postalCode: '',
    location: spot?.location ?? { lat: 28.5708, lng: 77.3261 },
    receiverName: user?.name ?? '',
    receiverPhone: user?.phone ?? '',
    isDefault: false,
  }));
  const loaded = useRef(false);
  const [fields, setFields] = useState<Record<string, string[]>>();
  const [error, setError] = useState<string | null>(null);

  // Editing: fill the form once the address arrives
  useEffect(() => {
    if (existing && !loaded.current) {
      loaded.current = true;
      const { id: _id, serviceable: _s, ...rest } = existing;
      setF(rest);
    }
  }, [existing]);

  const set = <K extends keyof AddressInput>(k: K, v: AddressInput[K]) => setF((s) => ({ ...s, [k]: v }));

  /** The pin moved: fill area, city, state and PIN code from the map. */
  const onPin = async (p: LatLng) => {
    set('location', p);
    try {
      const g = await placeAt(p);
      setF((s) => ({ ...s, location: p, area: g.title, city: g.city, state: g.state, postalCode: g.postalCode }));
    } catch {
      // Keep what the customer typed
    }
  };

  const submit = async () => {
    setError(null);
    setFields(undefined);
    try {
      const a = await save.mutateAsync({ id, body: { ...f, landmark: f.landmark?.trim() || null } });
      if (select === '1') {
        const cart = (await api.request('PUT /cart/address', { body: { addressId: a.id } })).data;
        qc.setQueriesData({ queryKey: ['cart', cart.storeId] }, cart);
        // Opened from checkout directly or through the address list: either way, return to checkout
        router.dismissTo('/checkout');
      } else router.back();
    } catch (e) {
      if (isApiError(e)) {
        setFields(e.fields);
        setError(e.message);
      } else setError('Something went wrong. Please try again.');
    }
  };

  return (
    <KeyboardAvoidingView behavior={Platform.OS === 'ios' ? 'padding' : undefined} className="flex-1 bg-surface">
      <ScreenHeader title={id ? 'Edit address' : 'Add address'} />
      <ScrollView keyboardShouldPersistTaps="handled" contentContainerStyle={{ padding: 16, gap: 14, paddingBottom: 120 }}>
        <MapPicker value={f.location} onChange={onPin} />
        <View className="rounded-lg bg-primary-50 p-3">
          <Text variant="label">{f.area || 'Move the map to your door'}</Text>
          <Text variant="caption">{[f.city, f.state, f.postalCode].filter(Boolean).join(', ')}</Text>
        </View>

        <Field label="Flat / house no., floor, building" value={f.houseDetails} onChangeText={(t) => set('houseDetails', t)} error={fieldError(fields, 'houseDetails')} placeholder="e.g. Flat 12, 3rd floor, Tower B" />
        <Field label="Area / street" value={f.area} onChangeText={(t) => set('area', t)} error={fieldError(fields, 'area')} />
        <Field label="Landmark (optional)" value={f.landmark ?? ''} onChangeText={(t) => set('landmark', t)} placeholder="e.g. Near the park gate" />

        <View className="gap-1">
          <Text variant="label" tone="muted">
            Save as
          </Text>
          <View className="flex-row gap-2">
            {LABELS.map((l) => {
              const on = f.label === l.value;
              return (
                <Pressable
                  key={l.value}
                  accessibilityRole="radio"
                  accessibilityState={{ selected: on }}
                  onPress={() => set('label', l.value)}
                  className={cn('rounded-full border px-4 py-2', on ? 'border-primary bg-primary-50' : 'border-surface-line')}
                >
                  <Text variant="label" tone={on ? 'primary' : 'muted'}>
                    {l.text}
                  </Text>
                </Pressable>
              );
            })}
          </View>
        </View>
        {f.label === 'other' && <Field label="Name this place" value={f.customLabel ?? ''} onChangeText={(t) => set('customLabel', t)} placeholder="e.g. Mom’s place" />}

        <Field label="Receiver’s name" value={f.receiverName} onChangeText={(t) => set('receiverName', t)} error={fieldError(fields, 'receiverName')} />
        <Field
          label="Receiver’s mobile"
          value={f.receiverPhone}
          onChangeText={(t) => set('receiverPhone', t.replace(/\D/g, '').slice(0, 10))}
          keyboardType="phone-pad"
          error={fieldError(fields, 'receiverPhone')}
        />

        <Pressable accessibilityRole="checkbox" accessibilityState={{ checked: f.isDefault }} onPress={() => set('isDefault', !f.isDefault)} className="flex-row items-center gap-2">
          <View className={cn('h-5 w-5 items-center justify-center rounded border-2', f.isDefault ? 'border-primary bg-primary' : 'border-surface-line')}>
            {f.isDefault && <Text className="text-xs font-bold text-ink-inverse">✓</Text>}
          </View>
          <Text variant="label">Make this my default address</Text>
        </Pressable>

        {error && (
          <Text variant="label" tone="danger">
            {error}
          </Text>
        )}
      </ScrollView>
      <View className="absolute inset-x-0 bottom-0 border-t border-surface-line bg-surface px-4 pt-3" style={{ paddingBottom: insets.bottom + 12 }}>
        <Button title="Save address" size="lg" fullWidth loading={save.isPending} onPress={submit} />
      </View>
    </KeyboardAvoidingView>
  );
}
