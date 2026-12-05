import { Redirect } from 'expo-router';
import { useEffect } from 'react';
import { ActivityIndicator, View } from 'react-native';

import { colors } from '@sprynt/brand';
import { Button, Text } from '@sprynt/ui';

import { useSession } from '@/lib/session';
import { homeFor, useStores } from '@/lib/stores';

/** Signed in: pick up the store worked in last, the only store, or ask which store. */
export default function Index() {
  const token = useSession((s) => s.token);
  const user = useSession((s) => s.user);
  const storeId = useSession((s) => s.storeId);
  const setStore = useSession((s) => s.setStore);
  const signOut = useSession((s) => s.signOut);
  const stores = useStores();

  const list = stores.data;
  const current = list?.find((s) => s.id === storeId) ?? null;
  const only = list?.length === 1 ? list[0]! : null;

  useEffect(() => {
    // The only store is picked for them; a store they no longer work in is forgotten
    if (!current && only) setStore(only.id);
    else if (storeId && list && !current) setStore(null);
  }, [current, only, storeId, list, setStore]);

  if (!token || !user) return <Redirect href="/login" />;
  if (!user.isSeller) {
    return (
      <View className="flex-1 items-center justify-center gap-4 bg-surface p-6">
        <Text variant="title" className="text-center">
          Seller access required
        </Text>
        <Text tone="muted" className="text-center">
          Signed in as +91 {user.phone}, which is not a seller or store staff account.
        </Text>
        <Button title="Sign out" look="outline" onPress={signOut} />
      </View>
    );
  }
  if (current) return <Redirect href={homeFor(current.role)} />;
  if (list && list.length !== 1) return <Redirect href="/stores" />;

  return (
    <View className="flex-1 items-center justify-center bg-surface">
      <ActivityIndicator color={colors.primary.DEFAULT} />
    </View>
  );
}
