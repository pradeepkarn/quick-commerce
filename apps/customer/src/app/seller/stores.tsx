import Ionicons from '@expo/vector-icons/Ionicons';
import { router } from 'expo-router';
import { ActivityIndicator, Pressable, ScrollView, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { colors } from '@sprynt/brand';
import type { SellerStore } from '@sprynt/types';
import { Button, cn, Text } from '@sprynt/ui';

import { signOutSeller } from '@/mode/coordinator';
import { BackToShopping } from '@/seller/components/BackToShopping';
import { useSession } from '@/seller/lib/session';
import { homeFor, useStores } from '@/seller/lib/stores';
import { BrandedHeaderStatusBar } from '@/theme/BrandedHeaderStatusBar';

const ROLE_LABEL = { owner: 'Owner', manager: 'Manager', picker: 'Picker' } as const;

/** Pick the store to work in. Each store has its own products, stock and orders. */
export default function Stores() {
  const insets = useSafeAreaInsets();
  const current = useSession((s) => s.storeId);
  const setStore = useSession((s) => s.setStore);
  const stores = useStores();

  const pick = (store: SellerStore) => {
    setStore(store.id);
    router.replace(homeFor(store.role));
  };

  return (
    <View className="flex-1 bg-surface-sunken">
      <View className="bg-primary px-4 pb-5" style={{ paddingTop: insets.top + 14 }}>
        <BrandedHeaderStatusBar />
        <Text variant="title" tone="inverse">
          Choose a store
        </Text>
        <Text variant="caption" tone="inverse" className="opacity-80">
          You can switch any time from the top of the screen.
        </Text>
      </View>

      <ScrollView contentContainerStyle={{ padding: 16, gap: 10 }}>
        {stores.isPending && <ActivityIndicator className="py-10" color={colors.primary.DEFAULT} />}
        {stores.isError && <Button title="Try again" look="outline" onPress={() => void stores.refetch()} />}
        {stores.data?.length === 0 && (
          <Text tone="muted" className="text-center">
            You don&apos;t have a store to work in yet. Ask the store owner to add your mobile number.
          </Text>
        )}
        {(stores.data ?? []).map((store) => (
          <Pressable
            key={store.id}
            accessibilityRole="button"
            accessibilityState={{ selected: store.id === current }}
            onPress={() => pick(store)}
            className={cn(
              'flex-row items-center gap-3 rounded-xl border bg-surface p-4 active:bg-surface-sunken',
              store.id === current ? 'border-primary' : 'border-surface-line',
            )}
          >
            <Ionicons name="storefront" size={22} color={colors.primary.DEFAULT} />
            <View className="flex-1">
              <Text variant="label">{store.name}</Text>
              <Text variant="caption" tone="muted">
                {ROLE_LABEL[store.role]} · {store.isOpen ? 'Open' : 'Closed'}
              </Text>
            </View>
            <Ionicons name="chevron-forward" size={18} color={colors.ink.faint} />
          </Pressable>
        ))}
        <Button title="Sign out" look="outline" onPress={() => void signOutSeller()} />
        <BackToShopping />
      </ScrollView>
    </View>
  );
}
