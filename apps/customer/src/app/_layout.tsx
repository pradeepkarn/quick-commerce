import '../global.css';

import { QueryClientProvider } from '@tanstack/react-query';
import { Stack } from 'expo-router';
import * as SplashScreen from 'expo-splash-screen';
import { useEffect } from 'react';
import { SafeAreaProvider } from 'react-native-safe-area-context';

import { Toast } from '@/components/Toast';
import { VariantSheet } from '@/components/VariantSheet';
import { queryClient } from '@/lib/queryClient';
import { useSession } from '@/lib/session';
import { refreshSpot } from '@/lib/store';
import { ThemeProvider } from '@/lib/theme';

void SplashScreen.preventAutoHideAsync();

export default function RootLayout() {
  const hydrated = useSession((s) => s.hydrated);

  useEffect(() => {
    void useSession.getState().hydrate();
  }, []);

  useEffect(() => {
    if (!hydrated) return;
    void SplashScreen.hideAsync();
    void refreshSpot();
  }, [hydrated]);

  if (!hydrated) return null;

  return (
    <SafeAreaProvider>
      <QueryClientProvider client={queryClient}>
        <ThemeProvider>
          <Stack screenOptions={{ headerShown: false, contentStyle: { backgroundColor: '#F6F5F9' } }}>
            <Stack.Screen name="location" options={{ presentation: 'modal' }} />
            <Stack.Screen name="login" options={{ presentation: 'modal' }} />
            <Stack.Screen name="stores" options={{ presentation: 'modal' }} />
            <Stack.Screen name="pay" options={{ presentation: 'transparentModal', animation: 'fade', contentStyle: { backgroundColor: 'transparent' } }} />
            {/* Seller routes stay unavailable until the mode switch is wired. */}
            <Stack.Protected guard={false}>
              <Stack.Screen name="seller" />
            </Stack.Protected>
          </Stack>
          <VariantSheet />
          <Toast />
        </ThemeProvider>
      </QueryClientProvider>
    </SafeAreaProvider>
  );
}
