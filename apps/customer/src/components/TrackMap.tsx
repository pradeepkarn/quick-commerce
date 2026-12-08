import Ionicons from '@expo/vector-icons/Ionicons';
import { View } from 'react-native';
import MapView, { Marker, Polyline } from 'react-native-maps';

import type { Tracking } from '@sprynt/types';

import { useTheme } from '@/lib/theme';

const ll = (p: { lat: number; lng: number }) => ({ latitude: p.lat, longitude: p.lng });

/** Store, home and (once assigned) the rider on a map. */
export function TrackMap({ t, height = 220 }: { t: Tracking; height?: number }) {
  const { colors } = useTheme();
  const rider = t.rider?.location;
  const pts = [t.store, t.destination, ...(rider ? [rider] : [])];
  const lat = pts.map((p) => p.lat);
  const lng = pts.map((p) => p.lng);
  const region = {
    latitude: (Math.min(...lat) + Math.max(...lat)) / 2,
    longitude: (Math.min(...lng) + Math.max(...lng)) / 2,
    latitudeDelta: Math.max(0.01, (Math.max(...lat) - Math.min(...lat)) * 1.8),
    longitudeDelta: Math.max(0.01, (Math.max(...lng) - Math.min(...lng)) * 1.8),
  };

  return (
    <View style={{ height }} className="overflow-hidden rounded-lg">
      <MapView style={{ flex: 1 }} region={region} scrollEnabled={false} zoomEnabled={false} pitchEnabled={false} rotateEnabled={false}>
        <Polyline coordinates={[ll(t.store), ll(t.destination)]} strokeColor={colors.primary[300]} strokeWidth={3} lineDashPattern={[6, 6]} />
        <Marker coordinate={ll(t.store)} title="Store">
          <Ionicons name="storefront" size={26} color={colors.primary[700]} />
        </Marker>
        <Marker coordinate={ll(t.destination)} title="You">
          <Ionicons name="home" size={26} color={colors.primary.DEFAULT} />
        </Marker>
        {rider && (
          <Marker coordinate={ll(rider)} title={t.rider?.name}>
            <View className="rounded-full border-2 border-primary bg-accent p-1">
              <Ionicons name="bicycle" size={20} color={colors.primary[900]} />
            </View>
          </Marker>
        )}
      </MapView>
    </View>
  );
}
