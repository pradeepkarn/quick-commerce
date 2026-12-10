import { QueryClientProvider } from '@tanstack/react-query';
import { Stack } from 'expo-router';
import { StatusBar } from 'expo-status-bar';
import { useEffect } from 'react';
import { ActivityIndicator, View } from 'react-native';
import { SafeAreaProvider } from 'react-native-safe-area-context';

import { colors } from '@sprynt/brand';

import { sellerQueryClient } from '@/seller/lib/queryClient';
import { useSession } from '@/seller/lib/session';

export default function RootLayout() {
  const ready = useSession((s) => s.ready);
  const hydrate = useSession((s) => s.hydrate);

  useEffect(() => {
    void hydrate();
  }, [hydrate]);

  return (
    <SafeAreaProvider>
      <QueryClientProvider client={sellerQueryClient}>
        <StatusBar style="dark" />
        {!ready ? (
          <View className="flex-1 items-center justify-center bg-surface">
            <ActivityIndicator color={colors.primary.DEFAULT} />
          </View>
        ) : (
          <Stack screenOptions={{ headerShown: false, contentStyle: { backgroundColor: colors.surface.sunken } }} />
        )}
      </QueryClientProvider>
    </SafeAreaProvider>
  );
}
