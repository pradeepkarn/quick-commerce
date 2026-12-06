import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import * as Location from 'expo-location';
import { Redirect, router } from 'expo-router';
import { useEffect } from 'react';
import { Pressable, RefreshControl, ScrollView, Switch, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { brand, colors } from '@sprynt/brand';
import { Badge, Button, formatPaise, Text } from '@sprynt/ui';

import { api } from '@/lib/api';
import { useSession } from '@/lib/session';

export default function Dashboard() {
  const insets = useSafeAreaInsets();
  const qc = useQueryClient();
  const token = useSession((s) => s.token);
  const user = useSession((s) => s.user);
  const signOut = useSession((s) => s.signOut);

  const profile = useQuery({
    queryKey: ['rider-profile'],
    queryFn: async () => (await api.request('GET /rider/profile')).data,
    enabled: !!token && !!user?.isRider,
  });

  const active = useQuery({
    queryKey: ['rider-active'],
    queryFn: async () => (await api.request('GET /rider/orders/active')).data,
    enabled: !!token && !!user?.isRider,
    refetchInterval: 10_000,
  });

  const available = useQuery({
    queryKey: ['rider-available'],
    queryFn: async () => (await api.request('GET /rider/orders/available')).data,
    enabled: !!token && !!user?.isRider && !!profile.data?.isOnline,
    refetchInterval: 10_000,
  });

  const toggleOnline = useMutation({
    mutationFn: async (isOnline: boolean) => (await api.request('POST /rider/online', { body: { isOnline } })).data,
    onSuccess: (data) => {
      qc.setQueryData(['rider-profile'], data);
      void qc.invalidateQueries({ queryKey: ['rider-available'] });
    },
  });

  const accept = useMutation({
    mutationFn: async (id: string) => (await api.request('POST /rider/orders/{id}/accept', { params: { id } })).data,
    onSuccess: (order) => {
      void qc.invalidateQueries({ queryKey: ['rider-available'] });
      void qc.invalidateQueries({ queryKey: ['rider-active'] });
      router.push({ pathname: '/delivery/[id]', params: { id: order.id } });
    },
  });

  // Periodically share GPS coordinates while online
  useEffect(() => {
    if (!profile.data?.isOnline) return;
    let alive = true;
    const pushLoc = async () => {
      try {
        const perm = await Location.requestForegroundPermissionsAsync();
        if (!perm.granted || !alive) return;
        const pos = await Location.getCurrentPositionAsync({});
        if (!alive) return;
        await api.request('POST /rider/location', { body: { lat: pos.coords.latitude, lng: pos.coords.longitude } });
      } catch {
        // Ignore location errors
      }
    };
    void pushLoc();
    const timer = setInterval(() => void pushLoc(), 20_000);
    return () => {
      alive = false;
      clearInterval(timer);
    };
  }, [profile.data?.isOnline]);

  if (!token || !user) return <Redirect href="/login" />;
  if (!user.isRider) return <Redirect href="/" />;

  const refresh = () => {
    void profile.refetch();
    void active.refetch();
    void available.refetch();
  };

  return (
    <View className="flex-1 bg-surface-sunken">
      <View className="bg-primary px-4 pb-5" style={{ paddingTop: insets.top + 14 }}>
        <View className="flex-row items-center justify-between">
          <View>
            <Text variant="title" tone="inverse">
              {profile.data?.name ?? brand.apps.rider.displayName}
            </Text>
            <Text variant="caption" tone="inverse" className="opacity-80">
              {profile.data?.payType === 'salary' ? 'Salary Rider' : 'Commission Rider'} · +91 {user.phone}
            </Text>
          </View>
          <Pressable onPress={() => { signOut(); router.replace('/login'); }} className="rounded-lg bg-white/15 px-3 py-1.5">
            <Text variant="caption" tone="inverse">
              Sign out
            </Text>
          </Pressable>
        </View>

        <View className="mt-4 flex-row items-center justify-between rounded-xl bg-white/15 px-4 py-2.5">
          <Text variant="label" tone="inverse">
            {profile.data?.isOnline ? 'Online — Receiving orders' : 'Offline'}
          </Text>
          <Switch
            value={!!profile.data?.isOnline}
            onValueChange={(v) => toggleOnline.mutate(v)}
            trackColor={{ false: '#6B6478', true: colors.accent.DEFAULT }}
            thumbColor="#FFFFFF"
          />
        </View>
      </View>

      <ScrollView
        contentContainerStyle={{ padding: 14, gap: 14 }}
        refreshControl={<RefreshControl refreshing={profile.isRefetching} onRefresh={refresh} tintColor={colors.primary.DEFAULT} />}
      >
        <View className="flex-row gap-3">
          <View className="flex-1 rounded-xl border border-surface-line bg-surface p-3.5">
            <Text variant="caption" tone="muted">
              Delivered
            </Text>
            <Text variant="display" tone="primary" className="mt-1">
              {profile.data?.deliveredCount ?? 0}
            </Text>
          </View>
          <View className="flex-1 rounded-xl border border-surface-line bg-surface p-3.5">
            <Text variant="caption" tone="muted">
              COD Cash
            </Text>
            <Text variant="display" className="mt-1">
              {formatPaise(profile.data?.codCashInHandPaise ?? 0)}
            </Text>
          </View>
        </View>

        {(active.data ?? []).length > 0 ? (
          <View className="gap-2">
            <Text variant="heading">Active Deliveries</Text>
            {(active.data ?? []).map((o) => (
              <Pressable
                key={o.id}
                onPress={() => router.push({ pathname: '/delivery/[id]', params: { id: o.id } })}
                className="gap-1.5 rounded-xl border-2 border-primary bg-surface p-4"
              >
                <View className="flex-row items-center justify-between">
                  <Text variant="label">{o.orderNumber}</Text>
                  <Badge label={o.status} tone="primary" />
                </View>
                <Text variant="caption" tone="muted">
                  Pick up: {o.pickup.name || 'Store'}
                </Text>
                <Text variant="caption" tone="muted">
                  Drop: {o.customerName} · {o.addressLine}
                </Text>
                <Text variant="label" tone="primary">
                  Open Delivery →
                </Text>
              </Pressable>
            ))}
          </View>
        ) : null}

        <View className="gap-2">
          <Text variant="heading">Available Orders</Text>
          {!profile.data?.isOnline ? (
            <View className="rounded-xl border border-surface-line bg-surface p-5 items-center">
              <Text tone="muted">Go Online above to see nearby orders.</Text>
            </View>
          ) : (available.data ?? []).length === 0 ? (
            <View className="rounded-xl border border-surface-line bg-surface p-5 items-center">
              <Text tone="muted">No orders waiting for pickup right now.</Text>
            </View>
          ) : (
            (available.data ?? []).map((o) => (
              <View key={o.id} className="gap-2.5 rounded-xl border border-surface-line bg-surface p-4">
                <View className="flex-row items-center justify-between">
                  <Text variant="label">{o.orderNumber}</Text>
                  <Badge label={o.paymentMethod === 'cod' ? `COD ${formatPaise(o.grandTotal)}` : 'PREPAID'} tone="warning" />
                </View>
                <Text variant="caption" tone="muted">
                  Pick up: {o.pickup.name || 'Store'}
                  {o.pickup.addressLine ? ` · ${o.pickup.addressLine}` : ''}
                </Text>
                <Text variant="caption" tone="muted">
                  Drop: {o.itemCount} items · {o.addressLine}
                </Text>
                <Button
                  title={accept.isPending && accept.variables === o.id ? 'Accepting...' : 'Accept Delivery'}
                  look="accent"
                  disabled={accept.isPending}
                  onPress={() => accept.mutate(o.id)}
                />
              </View>
            ))
          )}
        </View>
      </ScrollView>
    </View>
  );
}
