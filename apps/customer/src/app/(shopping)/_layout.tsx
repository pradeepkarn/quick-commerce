import { QueryClientProvider } from '@tanstack/react-query';
import { Stack } from 'expo-router';
import * as SplashScreen from 'expo-splash-screen';
import { useEffect } from 'react';

import { Toast } from '@/components/Toast';
import { closeVariantSheet, VariantSheet } from '@/components/VariantSheet';
import { queryClient } from '@/lib/queryClient';
import { useSession } from '@/lib/session';
import { useSpotRefresh } from '@/lib/store';
import { ThemeProvider } from '@/lib/theme';
import { clearToast } from '@/lib/toast';

export default function ShoppingLayout() {
  const hydrated = useSession((s) => s.hydrated);

  useEffect(() => {
    if (!useSession.getState().hydrated) void useSession.getState().hydrate();
    return () => {
      closeVariantSheet();
      clearToast();
    };
  }, []);

  useEffect(() => {
    if (!hydrated) return;
    void SplashScreen.hideAsync();
  }, [hydrated]);

  useSpotRefresh(hydrated);

  if (!hydrated) return null;

  return (
    <QueryClientProvider client={queryClient}>
      <ThemeProvider>
        <Stack screenOptions={{ headerShown: false, contentStyle: { backgroundColor: '#F6F5F9' } }}>
          <Stack.Screen name="location" options={{ presentation: 'modal' }} />
          <Stack.Screen name="login" options={{ presentation: 'modal' }} />
          <Stack.Screen name="stores" options={{ presentation: 'modal' }} />
          <Stack.Screen name="pay" options={{ presentation: 'transparentModal', animation: 'fade', contentStyle: { backgroundColor: 'transparent' } }} />
        </Stack>
        <VariantSheet />
        <Toast />
      </ThemeProvider>
    </QueryClientProvider>
  );
}
