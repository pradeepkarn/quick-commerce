import Ionicons from '@expo/vector-icons/Ionicons';
import { Image } from 'expo-image';
import { router, useFocusEffect } from 'expo-router';
import { StatusBar } from 'expo-status-bar';
import { useCallback, useState } from 'react';
import { Pressable, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { Text } from '@sprynt/ui';

import { useSession } from '@/lib/session';
import { useNearbyStores } from '@/lib/store';
import { contrastRatio, useTheme } from '@/lib/theme';

/** Branded top band: logo (when configured), delivery time, address (tap to change) and the search box. */
export function ShopHeader() {
  const insets = useSafeAreaInsets();
  const { colors, headerStyle, logo } = useTheme();
  const spot = useSession((s) => s.spot);
  const eta = spot?.etaMinutes;
  const nearby = useNearbyStores();
  const canSwitch = (nearby.data?.length ?? 0) > 1;
  const logoUri = logo?.darkUrl ?? logo?.url ?? null;
  // Small accent text on the header must stay readable; fall back to white when the accent is too faint there.
  const labelTone = contrastRatio(colors.accent.DEFAULT, colors.primary.DEFAULT) >= 4.5 ? 'accent' : 'inverse';
  // Light status-bar icons only while this coloured header is on screen; every other screen keeps the dark default.
  const [focused, setFocused] = useState(false);
  useFocusEffect(
    useCallback(() => {
      setFocused(true);
      return () => setFocused(false);
    }, []),
  );

  return (
    <View
      className="relative overflow-hidden gap-3 bg-primary px-4 pb-4"
      style={{
        paddingTop: insets.top + 8,
        backgroundColor: colors.primary.DEFAULT,
      }}
    >
      {focused ? <StatusBar style="light" /> : null}
      {headerStyle === 'gradient' ? (
        <View
          pointerEvents="none"
          style={{
            position: 'absolute',
            top: -40,
            right: -30,
            width: 220,
            height: 220,
            borderRadius: 110,
            backgroundColor: colors.primary[700],
            opacity: 0.45,
          }}
        />
      ) : null}

      {headerStyle === 'pattern' ? (
        <>
          <View
            pointerEvents="none"
            style={{
              position: 'absolute',
              top: -28,
              right: -20,
              width: 140,
              height: 140,
              borderRadius: 70,
              backgroundColor: '#FFFFFF',
              opacity: 0.1,
            }}
          />
          <View
            pointerEvents="none"
            style={{
              position: 'absolute',
              bottom: -36,
              left: 36,
              width: 110,
              height: 110,
              borderRadius: 55,
              backgroundColor: colors.accent.DEFAULT,
              opacity: 0.14,
            }}
          />
        </>
      ) : null}

      {logoUri ? (
        <View className="flex-row items-center justify-between">
          <Image
            source={{ uri: logoUri }}
            contentFit="contain"
            contentPosition="left center"
            style={{ width: 120, height: 28 }}
            accessibilityLabel="Store logo"
          />
        </View>
      ) : null}

      <Pressable accessibilityRole="button" accessibilityLabel="Change delivery location" onPress={() => router.push('/location')}>
        <Text variant="tiny" tone={labelTone} className="uppercase tracking-widest">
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

      {spot?.storeName ? (
        <Pressable
          accessibilityRole="button"
          accessibilityLabel={canSwitch ? `Shopping from ${spot.storeName}. Change store` : `Shopping from ${spot.storeName}`}
          disabled={!canSwitch}
          onPress={() => router.push('/stores')}
          className="flex-row items-center gap-1.5 self-start"
        >
          <Ionicons name="storefront-outline" size={14} color={colors.ink.inverse} />
          <Text variant="caption" tone="inverse" numberOfLines={1}>
            From {spot.storeName}
          </Text>
          {canSwitch ? (
            <Text variant="caption" tone={labelTone} className="font-bold">
              · {nearby.data!.length} stores nearby
            </Text>
          ) : null}
        </Pressable>
      ) : null}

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
