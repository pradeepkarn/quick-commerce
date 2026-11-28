import { router } from 'expo-router';
import { View } from 'react-native';

import { CartBar } from '@sprynt/ui';

import { useCart } from '@/lib/queries';

/** The cart bar floating above the content. `bottom` leaves room for a tab bar or the home indicator. */
export function FloatingCart({ bottom = 12 }: { bottom?: number }) {
  const { data } = useCart();
  if (!data || data.itemCount === 0) return null;
  return (
    <View className="absolute inset-x-0" style={{ bottom }} pointerEvents="box-none">
      <CartBar itemCount={data.itemCount} total={data.bill.grandTotal} hint={data.etaMinutes ? `Delivery in ${data.etaMinutes} mins` : null} onPress={() => router.push('/cart')} />
    </View>
  );
}
