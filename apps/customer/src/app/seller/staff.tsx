import Ionicons from '@expo/vector-icons/Ionicons';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Redirect, router } from 'expo-router';
import { useState } from 'react';
import { ActivityIndicator, Alert, Pressable, ScrollView, TextInput, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { isApiError } from '@sprynt/api';
import { colors } from '@sprynt/brand';
import type { SellerStaffMember } from '@sprynt/types';
import { Button, cn, Text } from '@sprynt/ui';

import { sellerApi } from '@/seller/lib/api';
import { useKeyboardLift, type ScrollViewRef } from '@/seller/lib/keyboard';
import { useCurrentStore } from '@/seller/lib/stores';

const ROLE_LABEL = { owner: 'Owner', manager: 'Manager', picker: 'Picker' } as const;

/** Owner: add managers and pickers to the current store by mobile number, or remove them. */
export default function Staff() {
  const insets = useSafeAreaInsets();
  const keypad = useKeyboardLift<ScrollViewRef>();
  const qc = useQueryClient();
  const { store, role } = useCurrentStore();
  const [phone, setPhone] = useState('');
  const [newRole, setNewRole] = useState<'manager' | 'picker'>('picker');
  const [error, setError] = useState<string | null>(null);

  const key = ['seller-staff', store?.id];
  const members = useQuery({
    queryKey: key,
    queryFn: async () => (await sellerApi.request('GET /seller/stores/{storeId}/staff', { params: { storeId: store!.id } })).data,
    enabled: !!store && role === 'owner',
  });

  const add = useMutation({
    mutationFn: async () => (await sellerApi.request('POST /seller/stores/{storeId}/staff', { params: { storeId: store!.id }, body: { phone: phone.trim(), role: newRole } })).data,
    onSuccess: () => {
      setPhone('');
      setError(null);
      void qc.invalidateQueries({ queryKey: key });
    },
    onError: (e) => {
      const field = isApiError(e) ? e.fields?.phone?.[0] : undefined;
      setError(field ?? (isApiError(e) ? e.message : 'Could not add this person.'));
    },
  });

  const remove = useMutation({
    mutationFn: async (m: SellerStaffMember) => sellerApi.request('DELETE /seller/stores/{storeId}/staff/{userId}', { params: { storeId: store!.id, userId: m.userId } }),
    onSuccess: () => void qc.invalidateQueries({ queryKey: key }),
  });

  if (store && role !== 'owner') return <Redirect href="/seller/dashboard" />;

  const confirmRemove = (m: SellerStaffMember) =>
    Alert.alert('Remove from store?', `${m.name ?? m.phone} will lose access straight away.`, [
      { text: 'Cancel', style: 'cancel' },
      { text: 'Remove', style: 'destructive', onPress: () => remove.mutate(m) },
    ]);

  return (
    <View className="flex-1 bg-surface-sunken">
      <View className="gap-1 border-b border-surface-line bg-surface px-4 pb-3" style={{ paddingTop: insets.top + 10 }}>
        <Pressable onPress={() => router.back()} className="flex-row items-center gap-2">
          <Ionicons name="arrow-back" size={22} color={colors.ink.DEFAULT} />
          <Text variant="heading">Staff · {store?.name ?? ''}</Text>
        </Pressable>
        <Text variant="caption" tone="muted">
          Managers run products, stock and orders. Pickers pick and pack orders. They sign in to this app with their mobile number.
        </Text>
      </View>

      <ScrollView {...keypad.scrollProps} contentContainerStyle={{ padding: 16, gap: 12, paddingBottom: 16 + keypad.pad }}>
        <View className="gap-3 rounded-xl border border-surface-line bg-surface p-4">
          <TextInput
            value={phone}
            onChangeText={(t) => setPhone(t.replace(/\D/g, '').slice(0, 10))}
            placeholder="10-digit mobile number"
            placeholderTextColor={colors.ink.faint}
            keyboardType="number-pad"
            accessibilityLabel="Mobile number"
            className="h-11 rounded-lg border border-surface-line bg-surface-sunken px-3 text-base text-ink"
          />
          <View className="flex-row gap-2">
            {(['picker', 'manager'] as const).map((r) => (
              <Pressable
                key={r}
                accessibilityRole="radio"
                accessibilityState={{ selected: newRole === r }}
                onPress={() => setNewRole(r)}
                className={cn('flex-1 items-center rounded-lg border py-2', newRole === r ? 'border-primary bg-primary-50' : 'border-surface-line')}
              >
                <Text variant="label" tone={newRole === r ? 'primary' : 'default'}>
                  {ROLE_LABEL[r]}
                </Text>
              </Pressable>
            ))}
          </View>
          {error ? (
            <Text variant="caption" tone="danger">
              {error}
            </Text>
          ) : null}
          <Button title={add.isPending ? 'Adding...' : 'Add to store'} disabled={phone.length !== 10 || add.isPending} onPress={() => add.mutate()} />
        </View>

        {members.isPending && <ActivityIndicator className="py-6" color={colors.primary.DEFAULT} />}
        {(members.data ?? []).map((m) => (
          <View key={m.userId} className="flex-row items-center gap-3 rounded-xl border border-surface-line bg-surface p-4">
            <View className="flex-1">
              <Text variant="label">{m.name ?? 'No name yet'}</Text>
              <Text variant="caption" tone="muted">
                +91 {m.phone} · {ROLE_LABEL[m.role]}
              </Text>
            </View>
            {m.role !== 'owner' ? (
              <Pressable accessibilityRole="button" accessibilityLabel={`Remove ${m.name ?? m.phone}`} onPress={() => confirmRemove(m)} hitSlop={8}>
                <Ionicons name="trash-outline" size={20} color={colors.danger.DEFAULT} />
              </Pressable>
            ) : null}
          </View>
        ))}
      </ScrollView>
    </View>
  );
}
