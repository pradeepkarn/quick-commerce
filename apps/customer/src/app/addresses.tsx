import Ionicons from '@expo/vector-icons/Ionicons';
import { useQueryClient } from '@tanstack/react-query';
import { router, useLocalSearchParams } from 'expo-router';
import { ActivityIndicator, Pressable, ScrollView, View } from 'react-native';

import { isApiError } from '@sprynt/api';
import type { Address } from '@sprynt/types';
import { Badge, Button, cn, Text } from '@sprynt/ui';

import { ScreenHeader } from '@/components/ScreenHeader';
import { useAddresses, useDeleteAddress } from '@/lib/account';
import { addressLabel, addressLine } from '@/lib/address';
import { api } from '@/lib/api';
import { useTheme } from '@/lib/theme';
import { toast } from '@/lib/toast';

/** Saved addresses. With `select=1` (from checkout) tapping one makes it the delivery address and goes back. */
export default function Addresses() {
  const { select } = useLocalSearchParams<{ select?: string }>();
  const { colors } = useTheme();
  const picking = select === '1';
  const { data, isPending } = useAddresses();
  const del = useDeleteAddress();
  const qc = useQueryClient();

  const choose = async (a: Address) => {
    if (!a.serviceable) return toast('We don’t deliver to this address yet.');
    try {
      const cart = (await api.request('PUT /cart/address', { body: { addressId: a.id } })).data;
      qc.setQueriesData({ queryKey: ['cart', cart.storeId] }, cart);
      router.back();
    } catch (e) {
      toast(isApiError(e) ? e.message : 'Couldn’t pick this address.');
    }
  };

  return (
    <View className="flex-1 bg-surface-sunken">
      <ScreenHeader title={picking ? 'Deliver to' : 'Saved addresses'} />
      <ScrollView contentContainerStyle={{ padding: 12, gap: 10, paddingBottom: 40 }}>
        <Pressable
          accessibilityRole="button"
          onPress={() => router.push({ pathname: '/address-edit', params: picking ? { select: '1' } : {} })}
          className="flex-row items-center gap-2 rounded-lg border border-dashed border-primary bg-surface p-4"
        >
          <Ionicons name="add-circle" size={22} color={colors.primary.DEFAULT} />
          <Text variant="label" tone="primary">
            Add a new address
          </Text>
        </Pressable>

        {isPending && <ActivityIndicator className="py-10" color={colors.primary.DEFAULT} />}

        {(data ?? []).map((a) => (
          <Pressable
            key={a.id}
            accessibilityRole={picking ? "button" : undefined}
            disabled={!picking}
            onPress={() => choose(a)}
            className={cn('gap-2 rounded-lg bg-surface p-4', picking && 'active:bg-primary-50', !a.serviceable && 'opacity-60')}
          >
            <View className="flex-row items-center gap-2">
              <Ionicons name={a.label === 'work' ? 'briefcase-outline' : a.label === 'home' ? 'home-outline' : 'location-outline'} size={18} color={colors.primary.DEFAULT} />
              <Text variant="label" className="flex-1">
                {addressLabel(a)}
              </Text>
              {a.isDefault && <Badge label="Default" />}
              {!a.serviceable && <Badge label="Not served" tone="danger" />}
            </View>
            <Text variant="caption" tone="default">
              {addressLine(a)}
            </Text>
            <Text variant="caption">
              {a.receiverName} · {a.receiverPhone}
            </Text>
            {!picking && (
              <View className="flex-row gap-2">
                <Button title="Edit" look="outline" size="sm" onPress={() => router.push({ pathname: '/address-edit', params: { id: a.id } })} />
                <Button title="Delete" look="ghost" size="sm" loading={del.isPending && del.variables === a.id} onPress={() => del.mutate(a.id)} />
              </View>
            )}
          </Pressable>
        ))}

        {data?.length === 0 && (
          <Text tone="muted" className="py-6 text-center">
            No saved addresses yet.
          </Text>
        )}
      </ScrollView>
    </View>
  );
}
