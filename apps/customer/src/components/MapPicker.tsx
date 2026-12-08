import Ionicons from '@expo/vector-icons/Ionicons';
import { useState } from 'react';
import { View } from 'react-native';
import MapView from 'react-native-maps';

import type { LatLng } from '@sprynt/types';

import { useTheme } from '@/lib/theme';

export interface MapPickerProps {
  value: LatLng;
  /** Called when the map stops moving, with the point under the pin. */
  onChange: (p: LatLng) => void;
  height?: number;
}

/** Map with a pin fixed in the middle: the customer moves the map until the pin sits on their door. */
export function MapPicker({ value, onChange, height = 260 }: MapPickerProps) {
  const { colors } = useTheme();
  const [initial] = useState(() => ({ latitude: value.lat, longitude: value.lng, latitudeDelta: 0.004, longitudeDelta: 0.004 }));
  return (
    <View style={{ height }} className="overflow-hidden rounded-lg">
      <MapView
        style={{ flex: 1 }}
        initialRegion={initial}
        showsUserLocation
        showsMyLocationButton
        onRegionChangeComplete={(r) => onChange({ lat: r.latitude, lng: r.longitude })}
      />
      <View pointerEvents="none" className="absolute inset-0 items-center justify-center">
        <View style={{ marginBottom: 36 }}>
          <Ionicons name="location" size={40} color={colors.primary.DEFAULT} />
        </View>
      </View>
    </View>
  );
}
