import { QueryClientProvider } from '@tanstack/react-query';
import { Stack } from 'expo-router';
import { StatusBar } from 'expo-status-bar';
import { View } from 'react-native';

import { colors } from '@sprynt/brand';
import { UiThemeProvider } from '@sprynt/ui';

import { sellerThemeColors, sellerThemeVars } from '@/seller/lib/brandTheme';
import { sellerQueryClient } from '@/seller/lib/queryClient';
import { useSession } from '@/seller/lib/session';

export default function SellerLayout() {
  const signedIn = useSession((s) => !!s.token && !!s.user);

  return (
    <QueryClientProvider client={sellerQueryClient}>
      <UiThemeProvider value={sellerThemeColors}>
        <StatusBar style="dark" />
        <View style={[{ flex: 1 }, sellerThemeVars]}>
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
        </View>
      </UiThemeProvider>
    </QueryClientProvider>
  );
}
