import '../global.css';

import { Stack, router } from 'expo-router';
import * as SplashScreen from 'expo-splash-screen';
import { useEffect, useRef, useState, useSyncExternalStore } from 'react';
import { SafeAreaProvider } from 'react-native-safe-area-context';

import { getMode, onModeChange, type AppMode } from '@sprynt/api';

import { restoreAppMode } from '@/mode/coordinator';

void SplashScreen.preventAutoHideAsync();

export default function RootLayout() {
  const mode = useSyncExternalStore(onModeChange, getMode, getMode);
  const [ready, setReady] = useState(false);
  const lastMode = useRef<AppMode | null>(null);

  useEffect(() => {
    let mounted = true;
    void restoreAppMode().then(() => {
      if (mounted) setReady(true);
    });
    return () => { mounted = false; };
  }, []);

  useEffect(() => {
    if (!ready) return;
    const previous = lastMode.current;
    lastMode.current = mode;
    if (previous && previous !== mode) router.replace(mode === 'seller' ? '/seller' : '/home');
    if (mode === 'seller') void SplashScreen.hideAsync();
  }, [ready, mode]);

  if (!ready) return null;

  return (
    <SafeAreaProvider>
      <Stack screenOptions={{ headerShown: false, animation: 'none' }}>
        <Stack.Protected guard={mode === 'customer'}>
          <Stack.Screen name="(shopping)" />
        </Stack.Protected>
        <Stack.Protected guard={mode === 'seller'}>
          <Stack.Screen name="seller" />
        </Stack.Protected>
      </Stack>
    </SafeAreaProvider>
  );
}
