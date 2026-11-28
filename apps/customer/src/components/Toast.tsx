import { Text, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { useToast } from '@/lib/toast';

export function Toast() {
  const message = useToast((s) => s.message);
  const insets = useSafeAreaInsets();
  if (!message) return null;
  return (
    <View pointerEvents="none" className="absolute inset-x-4 items-center" style={{ bottom: insets.bottom + 96 }}>
      <View accessibilityLiveRegion="polite" className="rounded-lg bg-ink px-4 py-3 shadow-lg">
        <Text className="text-center text-sm font-semibold text-ink-inverse">{message}</Text>
      </View>
    </View>
  );
}
