import Ionicons from '@expo/vector-icons/Ionicons';
import { View } from 'react-native';

import { Text } from '@sprynt/ui';

import { useTheme } from '@/lib/theme';

import type { MapPickerProps } from './MapPicker';

/** Web preview only: react-native-maps has no web version, so the pin stays where the location screen put it. */
export function MapPicker({ value, height = 260 }: MapPickerProps) {
  const { colors } = useTheme();
  return (
    <View style={{ height }} className="items-center justify-center gap-2 rounded-lg bg-primary-50">
      <Ionicons name="location" size={40} color={colors.primary.DEFAULT} />
      <Text variant="label" tone="primary">
        Map pin (phone only)
      </Text>
      <Text variant="caption">
        {value.lat.toFixed(5)}, {value.lng.toFixed(5)}
      </Text>
    </View>
  );
}
