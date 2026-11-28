import Ionicons from '@expo/vector-icons/Ionicons';
import { router } from 'expo-router';
import { Pressable, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { colors } from '@sprynt/brand';
import { Text } from '@sprynt/ui';

import { useSession } from '@/lib/session';

/** Violet top band: delivery time, address (tap to change) and the search box. */
export function ShopHeader() {
  const insets = useSafeAreaInsets();
  const spot = useSession((s) => s.spot);
  const eta = spot?.etaMinutes;

  return (
    <View className="gap-3 bg-primary px-4 pb-4" style={{ paddingTop: insets.top + 8 }}>
      <Pressable accessibilityRole="button" accessibilityLabel="Change delivery location" onPress={() => router.push('/location')}>
        <Text variant="tiny" tone="accent" className="uppercase tracking-widest">
          {spot?.isOpen === false ? 'Store closed now' : eta ? `Delivery in ${eta} mins` : 'Delivery'}
        </Text>
        <View className="mt-0.5 flex-row items-center gap-1">
          <Text variant="title" tone="inverse" numberOfLines={1} className="shrink">
            {spot?.title ?? 'Pick location'}
          </Text>
          <Ionicons name="chevron-down" size={18} color={colors.ink.inverse} />
        </View>
        {spot?.subtitle ? (
          <Text variant="caption" tone="inverse" numberOfLines={1} className="opacity-75">
            {spot.subtitle}
          </Text>
        ) : null}
      </Pressable>

      <Pressable
        accessibilityRole="search"
        accessibilityLabel="Search products"
        onPress={() => router.push('/search')}
        className="h-11 flex-row items-center gap-2 rounded-lg bg-surface px-3"
      >
        <Ionicons name="search" size={18} color={colors.ink.muted} />
        <Text tone="faint">Search milk, chips, atta…</Text>
      </Pressable>
    </View>
  );
}
