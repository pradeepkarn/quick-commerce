import { QueryClientProvider } from '@tanstack/react-query';
import { Stack } from 'expo-router';
import { StatusBar } from 'expo-status-bar';

import { colors } from '@sprynt/brand';

import { sellerQueryClient } from '@/seller/lib/queryClient';
import { useSession } from '@/seller/lib/session';

export default function SellerLayout() {
  const signedIn = useSession((s) => !!s.token && !!s.user);

  return (
    <QueryClientProvider client={sellerQueryClient}>
      <StatusBar style="dark" />
      <Stack screenOptions={{ headerShown: false, contentStyle: { backgroundColor: colors.surface.sunken } }}>
        <Stack.Screen name="index" />
        <Stack.Protected guard={!signedIn}>
          <Stack.Screen name="login" />
        </Stack.Protected>
        <Stack.Protected guard={signedIn}>
          <Stack.Screen name="catalogue" />
          <Stack.Screen name="create" />
          <Stack.Screen name="dashboard" />
          <Stack.Screen name="onboarding" />
          <Stack.Screen name="orders" />
          <Stack.Screen name="payouts" />
          <Stack.Screen name="product/[id]" />
          <Stack.Screen name="products" />
          <Stack.Screen name="reports" />
          <Stack.Screen name="riders" />
          <Stack.Screen name="scan" />
          <Stack.Screen name="staff" />
          <Stack.Screen name="stores" />
        </Stack.Protected>
      </Stack>
    </QueryClientProvider>
  );
}
