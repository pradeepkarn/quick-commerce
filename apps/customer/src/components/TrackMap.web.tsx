import Ionicons from '@expo/vector-icons/Ionicons';
import { View } from 'react-native';

import type { Tracking } from '@sprynt/types';
import { Text } from '@sprynt/ui';

import { useTheme } from '@/lib/theme';

/** Web preview only (no react-native-maps on web): how far the rider is between the store and home. */
export function TrackMap({ t, height = 220 }: { t: Tracking; height?: number }) {
  const { colors } = useTheme();
  const r = t.rider?.location;
  const span = Math.hypot(t.destination.lat - t.store.lat, t.destination.lng - t.store.lng) || 1;
  const done = r ? 1 - Math.hypot(t.destination.lat - r.lat, t.destination.lng - r.lng) / span : 0;
  const pct = `${Math.round(Math.min(1, Math.max(0, done)) * 100)}%` as const;

  return (
    <View style={{ height }} className="justify-center gap-3 rounded-lg bg-primary-50 px-5">
      <Text variant="caption" tone="primary" className="text-center">
        Live map shows on the phone
      </Text>
      <View className="flex-row items-center gap-2">
        <Ionicons name="storefront" size={22} color={colors.primary[700]} />
        <View className="h-2 flex-1 rounded-full bg-primary-100">
          <View className="h-2 rounded-full bg-primary" style={{ width: pct }} />
        </View>
        <Ionicons name="home" size={22} color={colors.primary.DEFAULT} />
      </View>
      <Text variant="caption" className="text-center">
        {r ? `Rider is ${pct} of the way` : 'Rider not assigned yet'}
      </Text>
    </View>
  );
}
