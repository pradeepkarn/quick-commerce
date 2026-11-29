import Ionicons from '@expo/vector-icons/Ionicons';
import { useQuery } from '@tanstack/react-query';
import { Redirect, router } from 'expo-router';
import { Pressable, RefreshControl, ScrollView, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { colors } from '@sprynt/brand';
import { Button, Text } from '@sprynt/ui';

import { api } from '@/lib/api';
import { useSession } from '@/lib/session';

export default function Dashboard() {
  const insets = useSafeAreaInsets();
  const token = useSession((s) => s.token);
  const user = useSession((s) => s.user);
  const signOut = useSession((s) => s.signOut);

  const dash = useQuery({
    queryKey: ['seller-dashboard'],
    queryFn: async () => (await api.request('GET /seller/dashboard')).data,
    enabled: !!token && !!user?.isSeller,
  });

  if (!token || !user) return <Redirect href="/login" />;
  if (!user.isSeller) return <Redirect href="/" />;

  const kpi = (
    label: string,
    value: number | string,
    onPress: () => void,
    tone: 'default' | 'primary' | 'warning' | 'danger' = 'default'
  ) => (
    <Pressable onPress={onPress} className="flex-1 rounded-xl border border-surface-line bg-surface p-4 active:bg-surface-sunken">
      <View className="flex-row items-center justify-between">
        <Text variant="caption" tone="muted">
          {label}
        </Text>
        <Ionicons name="chevron-forward" size={14} color={colors.ink.faint} />
      </View>
      <Text variant="display" tone={tone} className="mt-1">
        {value}
      </Text>
    </Pressable>
  );

  return (
    <View className="flex-1 bg-surface-sunken">
      <View className="flex-row items-center justify-between bg-primary px-4 pb-5" style={{ paddingTop: insets.top + 14 }}>
        <View>
          <Text variant="title" tone="inverse">
            {dash.data?.storeName ?? user.seller?.storeName ?? 'Seller Dashboard'}
          </Text>
          <Text variant="caption" tone="inverse" className="opacity-80">
            +91 {user.phone}
          </Text>
        </View>
        <Pressable onPress={() => { signOut(); router.replace('/login'); }} className="rounded-lg bg-white/15 px-3 py-1.5">
          <Text variant="caption" tone="inverse">
            Sign out
          </Text>
        </Pressable>
      </View>

      <ScrollView
        contentContainerStyle={{ padding: 16, gap: 14 }}
        refreshControl={<RefreshControl refreshing={dash.isRefetching} onRefresh={() => void dash.refetch()} tintColor={colors.primary.DEFAULT} />}
      >
        <View className="flex-row gap-3">
          {kpi('Active Listings', dash.data?.activeListings ?? '—', () => router.push({ pathname: '/products', params: { filter: 'active' } }), 'primary')}
          {kpi('Low Stock (≤5)', dash.data?.lowStockCount ?? '—', () => router.push({ pathname: '/products', params: { filter: 'low_stock' } }), 'warning')}
        </View>
        <View className="flex-row gap-3">
          {kpi('Out of Stock', dash.data?.outOfStockCount ?? '—', () => router.push({ pathname: '/products', params: { filter: 'out_of_stock' } }), 'danger')}
          {kpi('Orders', dash.data?.appOrdersCount ?? '—', () => router.push('/orders'), 'default')}
        </View>

        <View className="mt-2 gap-3">
          <Button
            title="+ Add New Product"
            look="accent"
            size="lg"
            fullWidth
            onPress={() => router.push('/create')}
          />
          <Button
            title="Scan Product Barcode"
            look="primary"
            size="lg"
            fullWidth
            onPress={() => router.push('/scan')}
          />
          <Button
            title="Manage Products & Stock"
            look="outline"
            size="lg"
            fullWidth
            onPress={() => router.push('/products')}
          />
        </View>

        <Pressable onPress={() => router.push({ pathname: '/products', params: { filter: 'paused' } })} className="mt-2 flex-row items-center justify-between rounded-xl border border-surface-line bg-surface p-4">
          <View className="flex-row items-center gap-3">
            <Ionicons name="cube-outline" size={22} color={colors.primary.DEFAULT} />
            <View>
              <Text variant="label">Paused listings</Text>
              <Text variant="caption" tone="muted">
                {dash.data?.pausedListings ?? 0} currently paused
              </Text>
            </View>
          </View>
          <Ionicons name="chevron-forward" size={18} color={colors.ink.faint} />
        </Pressable>
      </ScrollView>
    </View>
  );
}
