import Ionicons from '@expo/vector-icons/Ionicons';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { router } from 'expo-router';
import { useEffect } from 'react';
import { ActivityIndicator, Linking, RefreshControl, ScrollView, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { colors } from '@sprynt/brand';
import type { SellerOnboarding } from '@sprynt/types';
import { Button, Text } from '@sprynt/ui';

import { signOutSeller } from '@/mode/coordinator';
import { BackToShopping } from '@/seller/components/BackToShopping';
import { sellerApi } from '@/seller/lib/api';
import { useSession } from '@/seller/lib/session';

type Copy = { icon: keyof typeof Ionicons.glyphMap; color: string; title: string; body: string; action: string | null };

function copyFor(o: SellerOnboarding): Copy {
  switch (o.status) {
    case 'draft':
      return {
        icon: 'document-text-outline',
        color: colors.primary.DEFAULT,
        title: 'Finish your application',
        body: 'Add your business, KYC and bank details on the website. We review it once you submit.',
        action: 'Continue on website',
      };
    case 'pending':
      return {
        icon: 'time-outline',
        color: colors.warning.DEFAULT,
        title: 'Application under review',
        body: 'We are checking your business and KYC details. You can start selling here once it is approved.',
        action: 'View application',
      };
    case 'rejected':
      return {
        icon: 'close-circle-outline',
        color: colors.danger.DEFAULT,
        title: 'Application not approved',
        body: o.rejectionReason ? `Reason: ${o.rejectionReason}\n\nFix the details on the website and submit again.` : 'Fix the details on the website and submit again.',
        action: 'Update application',
      };
    case 'suspended':
      return {
        icon: 'pause-circle-outline',
        color: colors.danger.DEFAULT,
        title: 'Selling is paused',
        body: 'Your account is suspended, so there is no store to work in here. Contact support from the website.',
        action: 'Open website',
      };
    case 'approved':
      return {
        icon: 'storefront-outline',
        color: colors.success.DEFAULT,
        title: 'Approved: set up your store',
        body: 'Add your first store on the website: its location, hours and delivery area. It shows up here after that.',
        action: 'Set up store on website',
      };
    default:
      return {
        icon: 'people-outline',
        color: colors.ink.faint,
        title: 'No store yet',
        body: 'You are not added to any store right now. Ask the store owner to add your mobile number.',
        action: null,
      };
  }
}

/** Signed in but nothing to work on yet: where the application or store setup stands, with the web link. */
export default function Onboarding() {
  const insets = useSafeAreaInsets();
  const user = useSession((s) => s.user);
  const setUser = useSession((s) => s.setUser);
  const qc = useQueryClient();
  const status = useQuery({ queryKey: ['seller-onboarding'], queryFn: async () => (await sellerApi.request('GET /seller/onboarding')).data });
  const canWork = status.data?.canWork === true;

  // Approved (or added to a store) since signing in: refresh the account and the store list, then go in
  useEffect(() => {
    if (!canWork) return;
    void (async () => {
      const me = await sellerApi.request('GET /me').catch(() => null);
      if (me) setUser(me.data);
      await qc.invalidateQueries({ queryKey: ['seller-stores'] });
      router.replace('/seller');
    })();
  }, [canWork, qc, setUser]);

  const copy = status.data ? copyFor(status.data) : null;

  return (
    <ScrollView
      className="flex-1 bg-surface"
      contentContainerStyle={{ flexGrow: 1, justifyContent: 'center', padding: 24, paddingTop: insets.top + 24, gap: 16 }}
      refreshControl={<RefreshControl refreshing={status.isRefetching} onRefresh={() => void status.refetch()} />}
    >
      {status.isPending ? <ActivityIndicator color={colors.primary.DEFAULT} /> : null}
      {status.isError ? (
        <Text tone="danger" className="text-center">
          Couldn’t load your status. Pull down to try again.
        </Text>
      ) : null}
      {copy && status.data ? (
        <View className="items-center gap-3">
          <Ionicons name={copy.icon} size={56} color={copy.color} />
          <Text variant="title" className="text-center">
            {copy.title}
          </Text>
          {status.data.businessName ? (
            <Text variant="label" tone="muted" className="text-center">
              {status.data.businessName}
            </Text>
          ) : null}
          <Text tone="muted" className="text-center">
            {copy.body}
          </Text>
          {copy.action ? <Button title={copy.action} fullWidth onPress={() => void Linking.openURL(status.data.webUrl)} /> : null}
        </View>
      ) : null}
      <View className="items-center gap-2 pt-4">
        <Text variant="caption" tone="muted">
          Signed in as {user?.phone ? `+91 ${user.phone}` : user?.email}
        </Text>
        <Button title="Sign out" look="outline" onPress={() => void signOutSeller()} />
        <BackToShopping />
      </View>
    </ScrollView>
  );
}
