import Ionicons from '@expo/vector-icons/Ionicons';
import { useQuery } from '@tanstack/react-query';
import { Redirect, router } from 'expo-router';
import { Pressable, RefreshControl, ScrollView, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { brand, colors } from '@sprynt/brand';
import { Badge, Button, Text } from '@sprynt/ui';

import { signOutSeller } from '@/mode/coordinator';
import { BackToShopping } from '@/seller/components/BackToShopping';
import { sellerApi } from '@/seller/lib/api';
import { useSession } from '@/seller/lib/session';
import { useCurrentStore } from '@/seller/lib/stores';
import { BrandedHeaderStatusBar } from '@/theme/BrandedHeaderStatusBar';

const ROLE_LABEL = { owner: 'Owner', manager: 'Manager', picker: 'Picker' } as const;

export default function Dashboard() {
  const insets = useSafeAreaInsets();
  const token = useSession((s) => s.token);
  const user = useSession((s) => s.user);
  const storeId = useSession((s) => s.storeId);
  const { store, role, storeCount } = useCurrentStore();

  const dash = useQuery({
    queryKey: ['seller-dashboard', storeId],
    queryFn: async () => (await sellerApi.request('GET /seller/dashboard')).data,
    enabled: !!token && !!user?.isSeller && !!storeId && role !== 'picker',
  });

  // Owner: the plan and trial (managed on the website)
  const billing = useQuery({
    queryKey: ['seller-billing', storeId],
    queryFn: async () => (await sellerApi.request('GET /seller/billing')).data,
    enabled: !!token && !!user?.isSeller && !!storeId && role === 'owner',
  });

  if (!token || !user) return <Redirect href="/seller/login" />;
  if (!user.isSeller || !storeId) return <Redirect href="/seller" />;
  // Pickers work from the order queue
  if (role === 'picker') return <Redirect href="/seller/orders" />;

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
        <BrandedHeaderStatusBar />
        <View>
          <Text variant="title" tone="inverse">
            {store?.name ?? dash.data?.storeName ?? 'Seller Dashboard'}
          </Text>
          <Text variant="caption" tone="inverse" className="opacity-80">
            {role ? `${ROLE_LABEL[role]} · ` : ''}{user.phone ? `+91 ${user.phone}` : user.email}
          </Text>
          {storeCount > 1 ? (
            <Pressable accessibilityRole="button" onPress={() => router.push('/seller/stores')} className="mt-1 flex-row items-center gap-1">
              <Ionicons name="swap-horizontal" size={14} color={colors.ink.inverse} />
              <Text variant="caption" tone="inverse" className="underline">
                Switch store
              </Text>
            </Pressable>
          ) : null}
        </View>
        <Pressable accessibilityRole="button" onPress={() => void signOutSeller()} className="rounded-lg bg-white/15 px-3 py-1.5">
          <Text variant="caption" tone="inverse">
            Sign out
          </Text>
        </Pressable>
      </View>

      <ScrollView
        contentContainerStyle={{ padding: 16, gap: 14 }}
        refreshControl={<RefreshControl refreshing={dash.isRefetching} onRefresh={() => void dash.refetch()} tintColor={colors.primary.DEFAULT} />}
      >
        <BackToShopping />
        {billing.data?.plan ? (
          <View className="gap-1 rounded-xl border border-surface-line bg-surface p-4">
            <View className="flex-row items-center justify-between">
              <Text variant="label">{billing.data.plan.name} plan</Text>
              <Badge label={billing.data.plan.statusLabel} tone={['lapsed', 'cancelled', 'past_due'].includes(billing.data.plan.status) ? 'danger' : 'success'} />
            </View>
            {billing.data.plan.sellingPaused ? (
              <Text variant="caption" tone="danger">
                Selling is paused: your stores are hidden from customers until the plan is paid on the website. Orders already placed can still be packed.
              </Text>
            ) : null}
            {billing.data.plan.graceEndsAt ? (
              <Text variant="caption" tone="warning">
                Payment due. Your stores keep selling until {new Date(billing.data.plan.graceEndsAt).toLocaleDateString('en-IN', { day: 'numeric', month: 'short' })}.
              </Text>
            ) : null}
            {billing.data.plan.trialEndsAt ? (
              <Text variant="caption" tone="muted">
                Free trial: {Math.max(0, Math.ceil((new Date(billing.data.plan.trialEndsAt).getTime() - billing.dataUpdatedAt) / 86_400_000))} days left
              </Text>
            ) : null}
            <Text variant="caption" tone="muted">
              {billing.data.usage
                .filter((u) => u.allowed !== null)
                .map((u) => `${u.label}: ${u.used}/${u.allowed}`)
                .join(' · ')}
            </Text>
            <Text variant="caption" tone="muted">
              Manage your plan in the {brand.name} store panel on the website.
            </Text>
          </View>
        ) : null}

        <View className="flex-row gap-3">
          {kpi('Active Listings', dash.data?.activeListings ?? '—', () => router.push({ pathname: '/seller/products', params: { filter: 'active' } }), 'primary')}
          {kpi('Low Stock (≤5)', dash.data?.lowStockCount ?? '—', () => router.push({ pathname: '/seller/products', params: { filter: 'low_stock' } }), 'warning')}
        </View>
        <View className="flex-row gap-3">
          {kpi('Out of Stock', dash.data?.outOfStockCount ?? '—', () => router.push({ pathname: '/seller/products', params: { filter: 'out_of_stock' } }), 'danger')}
          {kpi('Orders', dash.data?.appOrdersCount ?? '—', () => router.push('/seller/orders'), 'default')}
        </View>

        <View className="mt-2 gap-3">
          <Button
            title="Add from Catalogue"
            look="primary"
            size="lg"
            fullWidth
            onPress={() => router.push('/seller/catalogue')}
          />
          <Button
            title="+ Add New Product"
            look="accent"
            size="lg"
            fullWidth
            onPress={() => router.push('/seller/create')}
          />
          <Button
            title="Scan Product Barcode"
            look="primary"
            size="lg"
            fullWidth
            onPress={() => router.push('/seller/scan')}
          />
          <Button
            title="Manage Products & Stock"
            look="outline"
            size="lg"
            fullWidth
            onPress={() => router.push('/seller/products')}
          />
          <Button title="My Catalogue Reports" look="outline" size="lg" fullWidth onPress={() => router.push('/seller/reports')} />
          {role === 'owner' ? (
            <>
              <Button title="Store Staff" look="outline" size="lg" fullWidth onPress={() => router.push('/seller/staff')} />
              <Button title="Your Riders" look="outline" size="lg" fullWidth onPress={() => router.push('/seller/riders')} />
              <Button title="Payouts" look="outline" size="lg" fullWidth onPress={() => router.push('/seller/payouts')} />
            </>
          ) : null}
        </View>

        <Pressable onPress={() => router.push({ pathname: '/seller/products', params: { filter: 'paused' } })} className="mt-2 flex-row items-center justify-between rounded-xl border border-surface-line bg-surface p-4">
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
