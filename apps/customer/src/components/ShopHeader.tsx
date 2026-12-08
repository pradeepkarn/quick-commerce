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

      <Pressable
        accessibilityRole="button"
        accessibilityLabel="Change delivery location"
        onPress={() => router.push('/location')}
        className="gap-1"
      >
        <View className="flex-row items-center gap-2">
          <View className="flex-row items-center gap-1 self-start rounded-full bg-accent px-2.5 py-0.5">
            <Ionicons name={spot?.isOpen === false ? 'time-outline' : 'flash'} size={11} color={colors.primary[900]} />
            <Text variant="tiny" className="font-extrabold uppercase tracking-wider text-primary-900">
              {spot?.isOpen === false ? 'Store closed now' : eta ? `${eta} mins` : 'Fast delivery'}
            </Text>
          </View>
          {spot?.storeName ? (
            <Text variant="caption" tone="inverse" numberOfLines={1} className="shrink opacity-85">
              {spot.storeName}
            </Text>
          ) : null}
        </View>
        <View className="mt-0.5 flex-row items-center gap-1">
          <Text variant="title" tone="inverse" numberOfLines={1} className="shrink">
            {spot?.title ?? 'Pick location'}
          </Text>
          <Ionicons name="chevron-down" size={18} color={colors.ink.inverse} />
        </View>
        {spot?.subtitle ? (
          <Text variant="caption" tone="inverse" numberOfLines={1} className="opacity-80">
            {spot.subtitle}
          </Text>
        ) : null}
      </Pressable>

      {canSwitch && spot?.storeName ? (
        <Pressable
          accessibilityRole="button"
          accessibilityLabel={`Shopping from ${spot.storeName}. Change store`}
          hitSlop={{ top: 8, bottom: 8, left: 6, right: 6 }}
          onPress={() => router.push('/stores')}
          className="flex-row items-center gap-1.5 self-start py-0.5"
        >
          <Ionicons name="storefront-outline" size={14} color={colors.ink.inverse} />
          <Text variant="caption" tone={labelTone} className="font-bold">
            {nearby.data!.length} stores nearby · Switch store
          </Text>
          <Ionicons name="chevron-forward" size={13} color={labelTone === 'accent' ? colors.accent.DEFAULT : colors.ink.inverse} />
        </Pressable>
      ) : null}

      <Pressable
        accessibilityRole="search"
        accessibilityLabel="Search products"
        onPress={() => router.push('/search')}
        className="h-12 flex-row items-center gap-2.5 rounded-lg bg-surface px-3.5 shadow-sm"
      >
        <Ionicons name="search" size={18} color={colors.primary.DEFAULT} />
        <Text tone="faint" className="flex-1">
          Search milk, chips, atta…
        </Text>
      </Pressable>
    </View>
  );
}
