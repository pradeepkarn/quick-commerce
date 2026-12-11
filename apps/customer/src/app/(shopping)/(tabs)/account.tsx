import Ionicons from '@expo/vector-icons/Ionicons';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { type Href, router } from 'expo-router';
import * as WebBrowser from 'expo-web-browser';
import { useState } from 'react';
import { Alert, Linking, Platform, Pressable, ScrollView, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { isApiError, isSilentApiError } from '@sprynt/api';
import { brand } from '@sprynt/brand';
import { Text } from '@sprynt/ui';

import { api } from '@/lib/api';
import { useSession } from '@/lib/session';
import { useTheme } from '@/lib/theme';
import { switchAppMode, useHasSellerSession } from '@/mode/coordinator';
import { BrandedHeaderStatusBar } from '@/theme/BrandedHeaderStatusBar';

function notify(title: string, message: string) {
  if (Platform.OS === 'web') globalThis.alert?.(`${title}\n\n${message}`);
  else Alert.alert(title, message);
}

function confirm(title: string, message: string, ok: string, onOk: () => void) {
  if (Platform.OS === 'web') {
    if (globalThis.confirm?.(`${title}\n\n${message}`)) onOk();
    return;
  }
  Alert.alert(title, message, [{ text: 'Cancel', style: 'cancel' }, { text: ok, style: 'destructive', onPress: onOk }]);
}

export default function Account() {
  const insets = useSafeAreaInsets();
  const { colors } = useTheme();
  const user = useSession((s) => s.user);
  const spot = useSession((s) => s.spot);
  const hasSellerSession = useHasSellerSession();
  const qc = useQueryClient();
  const config = useQuery({ queryKey: ['app-config'], queryFn: async () => (await api.request('GET /app/config')).data, staleTime: Infinity });

  // "Sell on WaahShop": the seller application on the website, signed in as this same account (a one-time link), so
  // the customer account becomes the seller account
  const [opening, setOpening] = useState(false);
  const sellOnBrand = async () => {
    if (!user) {
      router.push('/login?next=/account');
      return;
    }
    if (opening) return;
    setOpening(true);
    try {
      const { url } = (await api.request('POST /me/seller-apply-link')).data;
      if (Platform.OS === 'web') await Linking.openURL(url);
      else await WebBrowser.openBrowserAsync(url);
    } catch (e) {
      if (!isSilentApiError(e)) notify('Couldn’t open the application', isApiError(e) ? e.message : 'Check your internet and try again.');
    } finally {
      setOpening(false);
    }
  };

  const signOut = () =>
    confirm('Sign out?', 'Your cart stays on this phone.', 'Sign out', async () => {
      await api.request('POST /auth/logout').catch(() => undefined);
      useSession.getState().signOut();
      qc.clear();
    });

  const deleteAccount = () =>
    confirm('Delete your account?', 'Your profile, addresses and personal details will be removed. This can’t be undone.', 'Delete', async () => {
      try {
        const res = await api.request('DELETE /me');
        if (res.data.status === 'requested') {
          notify('Request received', res.data.message);
          return;
        }
        notify('Account deleted', res.data.message);
        useSession.getState().signOut();
        qc.clear();
      } catch (e) {
        if (isSilentApiError(e)) return;
        notify('Can’t delete yet', isApiError(e) ? e.message : 'Something went wrong. Please try again.');
      }
    });

  const row = (icon: keyof typeof Ionicons.glyphMap, label: string, onPress: () => void, detail?: string | null) => (
    <Pressable key={label} accessibilityRole="button" onPress={onPress} className="flex-row items-center gap-3 border-b border-surface-line px-4 py-3.5 active:bg-surface-sunken">
      <Ionicons name={icon} size={20} color={colors.primary.DEFAULT} />
      <View className="flex-1">
        <Text variant="label">{label}</Text>
        {detail ? (
          <Text variant="caption" numberOfLines={1}>
            {detail}
          </Text>
        ) : null}
      </View>
      <Ionicons name="chevron-forward" size={18} color={colors.ink.faint} />
    </Pressable>
  );

  const go = (href: Href) => () => router.push(href);
  const legal = config.data?.legal;

  return (
    <View className="flex-1 bg-surface-sunken">
      <View className="bg-primary px-4 pb-5" style={{ paddingTop: insets.top + 12 }}>
        <BrandedHeaderStatusBar />
        {user ? (
          <>
            <Text variant="title" tone="inverse">
              {user.name ?? 'Hello!'}
            </Text>
            <Text tone="inverse" className="opacity-80">
              {user.phone ? `+91 ${user.phone}` : user.email}
            </Text>
          </>
        ) : (
          <>
            <Text variant="title" tone="inverse">
              Your account
            </Text>
            <Pressable accessibilityRole="button" onPress={go('/login')} className="mt-3 self-start rounded-lg bg-accent px-4 py-2.5">
              <Text variant="label" className="text-primary-900">
                Sign in or sign up
              </Text>
            </Pressable>
          </>
        )}
      </View>

      <ScrollView contentContainerStyle={{ paddingVertical: 12, gap: 12 }}>
        <View className="bg-surface">
          {row('location-outline', 'Delivery location', go('/location'), spot ? `${spot.title}, ${spot.subtitle}` : null)}
          {user && row('home-outline', 'Saved addresses', go('/addresses'))}
          {user && row('receipt-outline', 'Your orders', () => router.navigate('/orders'))}
          {user && row('chatbubbles-outline', 'Help and support', go('/help'))}
          {!user?.isSeller &&
            !hasSellerSession &&
            row('storefront-outline', `Sell on ${brand.name}`, () => void sellOnBrand(), opening ? 'Opening…' : 'Open your store with this same account')}
        </View>

        <View className="bg-surface">
          {legal && row('document-text-outline', 'Terms of use', () => void Linking.openURL(legal.terms))}
          {legal && row('shield-checkmark-outline', 'Privacy policy', () => void Linking.openURL(legal.privacy))}
          {legal && row('return-down-back-outline', 'Refund policy', () => void Linking.openURL(legal.refunds))}
          {config.data && row('call-outline', 'Call support', () => void Linking.openURL(`tel:${config.data.brand.supportPhone.replace(/\s/g, '')}`), config.data.brand.supportPhone)}
        </View>

        {user && (
          <View className="bg-surface">
            {row('log-out-outline', 'Sign out', signOut)}
            {row('trash-outline', 'Delete account', deleteAccount)}
          </View>
        )}

        <Text variant="caption" className="text-center">
          {brand.name} · version 0.1.0
        </Text>
        <Pressable
          accessibilityRole="link"
          hitSlop={10}
          onPress={() => void switchAppMode('seller')}
          className="self-center px-3 py-1.5"
        >
          <Text variant="caption" tone="muted">{hasSellerSession ? 'Open seller dashboard' : 'Seller login'}</Text>
        </Pressable>
      </ScrollView>
    </View>
  );
}
