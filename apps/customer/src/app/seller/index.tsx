import { Redirect } from 'expo-router';
import { useEffect } from 'react';
import { ActivityIndicator, View } from 'react-native';

import { colors } from '@sprynt/brand';

import { useSession } from '@/seller/lib/session';
import { homeFor, useStores } from '@/seller/lib/stores';

/** Signed in: pick up the store worked in last, the only store, or ask which store; no store shows onboarding. */
export default function Index() {
  const token = useSession((s) => s.token);
  const user = useSession((s) => s.user);
  const storeId = useSession((s) => s.storeId);
  const setStore = useSession((s) => s.setStore);
  const stores = useStores();

  const list = stores.data;
  const current = list?.find((s) => s.id === storeId) ?? null;
  const only = list?.length === 1 ? list[0]! : null;

  useEffect(() => {
    // The only store is picked for them; a store they no longer work in is forgotten
    if (!current && only) setStore(only.id);
    else if (storeId && list && !current) setStore(null);
  }, [current, only, storeId, list, setStore]);

  if (!token || !user) return <Redirect href="/seller/login" />;
  // Applicants, approved owners without a store and staff with no store left see where things stand
  if (!user.isSeller || (list && list.length === 0)) return <Redirect href="/seller/onboarding" />;
  if (current) return <Redirect href={homeFor(current.role)} />;
  if (list && list.length > 1) return <Redirect href="/seller/stores" />;

  return (
    <View className="flex-1 items-center justify-center bg-surface">
      <ActivityIndicator color={colors.primary.DEFAULT} />
    </View>
  );
}
