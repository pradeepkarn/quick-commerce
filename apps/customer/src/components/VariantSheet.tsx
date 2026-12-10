import { Image } from 'expo-image';
import { ActivityIndicator, Modal, Pressable, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { create } from 'zustand';

import { AddStepper, PriceTag, Text } from '@sprynt/ui';

import { useCartAction, useProduct, useQtyOf } from '@/lib/queries';

const useSheet = create<{ productId: string | null }>(() => ({ productId: null }));

/** Opens the size picker for a product with more than one size. */
export function openVariantSheet(productId: string) {
  useSheet.setState({ productId });
}

export const closeVariantSheet = () => useSheet.setState({ productId: null });

/** Bottom sheet listing every size of a product, each with its own Add / stepper. Mounted once in the root layout. */
export function VariantSheet() {
  const productId = useSheet((s) => s.productId);
  return (
    <Modal visible={!!productId} transparent animationType="slide" onRequestClose={closeVariantSheet}>
      <Pressable accessibilityLabel="Close" className="flex-1 bg-black/40" onPress={closeVariantSheet} />
      {productId && <SheetBody productId={productId} />}
    </Modal>
  );
}

function SheetBody({ productId }: { productId: string }) {
  const insets = useSafeAreaInsets();
  const { data } = useProduct(productId);
  const qtyOf = useQtyOf();
  const { setQty, pendingId } = useCartAction();

  return (
    <View className="rounded-t-xl bg-surface px-4 pt-4" style={{ paddingBottom: insets.bottom + 16 }}>
      {!data ? (
        <ActivityIndicator className="py-10" color="#6C2BD9" />
      ) : (
        <>
          <View className="mb-3 flex-row items-center gap-3">
            <Image source={{ uri: data.images[0]?.thumbUrl }} style={{ width: 48, height: 48, borderRadius: 8 }} />
            <Text variant="heading" className="flex-1" numberOfLines={2}>
              {data.name}
            </Text>
          </View>
          {data.variants.map((v) => (
            <View key={v.id} className="flex-row items-center justify-between border-t border-surface-line py-3">
              <View className="flex-1 gap-0.5">
                <Text variant="label">{v.label}</Text>
                <PriceTag price={v.price} mrp={v.mrp} />
              </View>
              <AddStepper qty={qtyOf(v.id)} onChange={(q) => setQty(v.id, q)} max={v.maxQty} disabled={!v.inStock} busy={pendingId === v.id} />
            </View>
          ))}
        </>
      )}
    </View>
  );
}
