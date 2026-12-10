import Ionicons from '@expo/vector-icons/Ionicons';
import { useQuery } from '@tanstack/react-query';
import { router } from 'expo-router';
import { useEffect, useState } from 'react';
import { ActivityIndicator, Pressable, ScrollView, TextInput, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { isApiError } from '@sprynt/api';
import { brand } from '@sprynt/brand';
import type { LatLng } from '@sprynt/types';
import { Button, Text } from '@sprynt/ui';

import { BackButton } from '@/components/ScreenHeader';
import { api } from '@/lib/api';
import { currentPosition, type FoundPlace, GeoError, placeAt, searchOnDevice } from '@/lib/geo';
import { useSession } from '@/lib/session';
import { useTheme } from '@/lib/theme';
import { BrandedHeaderStatusBar } from '@/theme/BrandedHeaderStatusBar';

function useDebounced<T>(value: T, ms: number): T {
  const [v, setV] = useState(value);
  useEffect(() => {
    const t = setTimeout(() => setV(value), ms);
    return () => clearTimeout(t);
  }, [value, ms]);
  return v;
}

/** Pick where to deliver: current location or a searched place, then check a store serves it. */
export default function LocationScreen() {
  const insets = useSafeAreaInsets();
  const { colors } = useTheme();
  const hasSpot = useSession((s) => !!s.spot);
  const [q, setQ] = useState('');
  const [busy, setBusy] = useState<'gps' | 'place' | null>(null);
  const [problem, setProblem] = useState<string | null>(null);

  const typed = useDebounced(q, 400);
  const suggestions = useQuery({
    queryKey: ['places', typed],
    queryFn: async () => (await api.request('GET /geo/autocomplete', { query: { q: typed } })).data,
    enabled: typed.trim().length >= 2,
  });
  // Mock mode on a phone: also find the real area with the phone's own geocoder
  const onDevice = useQuery({ queryKey: ['device-places', typed], queryFn: () => searchOnDevice(typed), enabled: typed.trim().length >= 3 });
  const searching = suggestions.isFetching || onDevice.isFetching;
  const noneFound = typed.trim().length >= 2 && !searching && (suggestions.data?.length ?? 0) + (onDevice.data?.length ?? 0) === 0;

  /** Check the point, remember it and open the shop, or explain why not. */
  const choose = async (location: LatLng, title: string, subtitle: string) => {
    const s = (await api.request('GET /serviceability', { query: location })).data;
    if (!s.serviceable || !s.store) {
      setProblem(s.message ?? "We don't deliver here yet.");
      return;
    }
    useSession.getState().setSpot({ location, title, subtitle, storeId: s.store.id, storeName: s.store.name, etaMinutes: s.etaMinutes, isOpen: s.isOpen });
    router.replace('/home');
  };

  const locateMe = async () => {
    setBusy('gps');
    setProblem(null);
    try {
      const point = await currentPosition();
      const place = await placeAt(point);
      await choose(point, place.title, [place.city, place.state].filter(Boolean).join(', '));
    } catch (e) {
      setProblem(e instanceof GeoError || isApiError(e) ? e.message : 'Couldn’t get your location. Search for your area below instead.');
    } finally {
      setBusy(null);
    }
  };

  const pickFound = async (p: FoundPlace) => {
    setBusy('place');
    setProblem(null);
    try {
      await choose(p.location, p.title, [p.city, p.state].filter(Boolean).join(', '));
    } catch (e) {
      setProblem(isApiError(e) ? e.message : 'Something went wrong. Please try again.');
    } finally {
      setBusy(null);
    }
  };

  const pickPlace = async (placeId: string) => {
    setBusy('place');
    setProblem(null);
    try {
      const p = (await api.request('GET /geo/place/{placeId}', { params: { placeId } })).data;
      await choose(p.location, p.title, [p.city, p.state].filter(Boolean).join(', '));
    } catch (e) {
      setProblem(isApiError(e) ? e.message : 'Something went wrong. Please try again.');
    } finally {
      setBusy(null);
    }
  };

  return (
    <View className="flex-1 bg-surface">
      <View className="bg-primary px-4 pb-6" style={{ paddingTop: insets.top + 8 }}>
        <BrandedHeaderStatusBar />
        {hasSpot && (
          <View className="-ml-2 mb-2 self-start rounded-full bg-surface">
            <BackButton />
          </View>
        )}
        <Text variant="tiny" tone="accent" className="uppercase tracking-widest">
          {brand.name}
        </Text>
        <Text variant="title" tone="inverse" className="mt-1">
          Where should we deliver?
        </Text>
        <Text tone="inverse" className="mt-1 opacity-80">
          We’ll find the nearest store and show what reaches you in minutes.
        </Text>
      </View>

      <ScrollView keyboardShouldPersistTaps="handled" contentContainerStyle={{ padding: 16, gap: 14 }}>
        <Button title="Use my current location" look="accent" size="lg" fullWidth loading={busy === 'gps'} onPress={locateMe} />

        <View className="flex-row items-center gap-3">
          <View className="h-px flex-1 bg-surface-line" />
          <Text variant="caption">or search your area</Text>
          <View className="h-px flex-1 bg-surface-line" />
        </View>

        <View className="h-12 flex-row items-center gap-2 rounded-lg border border-surface-line bg-surface-sunken px-3">
          <Ionicons name="search" size={18} color={colors.ink.muted} />
          <TextInput
            value={q}
            onChangeText={setQ}
            placeholder="Area, street or landmark"
            placeholderTextColor={colors.ink.faint}
            accessibilityLabel="Search your area"
            autoCorrect={false}
            className="flex-1 text-base text-ink"
          />
          {searching && <ActivityIndicator size="small" color={colors.primary.DEFAULT} />}
        </View>

        {problem && (
          <View className="flex-row gap-2 rounded-lg bg-danger-soft p-3">
            <Ionicons name="alert-circle" size={18} color={colors.danger.DEFAULT} />
            <Text variant="label" tone="danger" className="flex-1">
              {problem}
            </Text>
          </View>
        )}

        {(onDevice.data ?? []).map((p) => (
          <Pressable
            key={p.key}
            accessibilityRole="button"
            disabled={!!busy}
            onPress={() => pickFound(p)}
            className="flex-row items-center gap-3 border-b border-surface-line py-3 active:bg-surface-sunken"
          >
            <Ionicons name="navigate-outline" size={20} color={colors.primary.DEFAULT} />
            <View className="flex-1">
              <Text variant="label">{p.title}</Text>
              <Text variant="caption">{[p.city, p.state, p.postalCode].filter(Boolean).join(', ')}</Text>
            </View>
          </Pressable>
        ))}
        {(suggestions.data ?? []).map((p) => (
          <Pressable
            key={p.placeId}
            accessibilityRole="button"
            disabled={!!busy}
            onPress={() => pickPlace(p.placeId)}
            className="flex-row items-center gap-3 border-b border-surface-line py-3 active:bg-surface-sunken"
          >
            <Ionicons name="location-outline" size={20} color={colors.primary.DEFAULT} />
            <View className="flex-1">
              <Text variant="label">{p.title}</Text>
              <Text variant="caption">{p.subtitle}</Text>
            </View>
          </Pressable>
        ))}
        {noneFound && <Text variant="caption">No places found. Try a different spelling.</Text>}
        {busy === 'place' && <ActivityIndicator color={colors.primary.DEFAULT} />}
      </ScrollView>
    </View>
  );
}
