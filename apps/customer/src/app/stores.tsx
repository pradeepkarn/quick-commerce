import Ionicons from '@expo/vector-icons/Ionicons';
import { router } from 'expo-router';
import { ActivityIndicator, Pressable, ScrollView, View } from 'react-native';

import type { NearbyStore } from '@sprynt/types';
import { cn, Text } from '@sprynt/ui';

import { EmptyState } from '@/components/EmptyState';
import { ScreenHeader } from '@/components/ScreenHeader';
import { useSession } from '@/lib/session';
import { switchStore, useNearbyStores } from '@/lib/store';
import { useTheme } from '@/lib/theme';

/** The open stores that deliver to the chosen spot. Each keeps its own catalogue, prices and cart. */
export default function Stores() {
  const { colors } = useTheme();
  const spot = useSession((s) => s.spot);
  const { data, isPending, isError, refetch } = useNearbyStores();

  const pick = (store: NearbyStore) => {
    switchStore(store);
    router.dismissTo('/home');
  };

  return (
    <View className="flex-1 bg-surface-sunken">
      <ScreenHeader title="Choose a store" subtitle={spot ? `Delivering to ${spot.title}` : null} />
      <ScrollView contentContainerStyle={{ padding: 12, gap: 10, paddingBottom: 40 }}>
        <Text variant="caption">Each store has its own prices and stock. Your cart at each store is kept.</Text>

        {isPending && <ActivityIndicator className="py-10" color={colors.primary.DEFAULT} />}
        {isError && (
          <Pressable accessibilityRole="button" onPress={() => void refetch()} className="rounded-lg bg-surface p-4">
            <Text variant="label" tone="danger">
              Couldn’t load the stores. Tap to try again.
            </Text>
          </Pressable>
        )}
        {data?.length === 0 && (
          <EmptyState
            icon="storefront-outline"
            badgeIcon="location-outline"
            title="No stores open nearby"
            message="No store is delivering to this spot right now. Try another address nearby."
            actionLabel="Change location"
            onAction={() => router.push('/location')}
          />
        )}

        {(data ?? []).map((store) => {
          const current = store.id === spot?.storeId;
          return (
            <Pressable
              key={store.id}
              accessibilityRole="button"
              accessibilityState={{ selected: current }}
              accessibilityLabel={`${store.name}, delivery in ${store.etaMinutes} minutes${current ? ', selected' : ''}`}
              onPress={() => pick(store)}
              className={cn('flex-row items-center gap-3 rounded-lg border bg-surface p-4 active:bg-primary-50', current ? 'border-primary' : 'border-surface-line')}
            >
              <Ionicons name="storefront" size={22} color={colors.primary.DEFAULT} />
              <View className="flex-1">
                <Text variant="label">{store.name}</Text>
                <Text variant="caption">
                  Delivery in {store.etaMinutes} mins · Open till {store.closesAt}
                </Text>
              </View>
              {current && <Ionicons name="checkmark-circle" size={22} color={colors.primary.DEFAULT} />}
            </Pressable>
          );
        })}
      </ScrollView>
    </View>
  );
}
