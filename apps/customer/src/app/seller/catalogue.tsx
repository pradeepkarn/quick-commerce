import Ionicons from '@expo/vector-icons/Ionicons';
import { useInfiniteQuery } from '@tanstack/react-query';
import { Image } from 'expo-image';
import { router } from 'expo-router';
import { useEffect, useState } from 'react';
import { ActivityIndicator, FlatList, Pressable, ScrollView, TextInput, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { isApiError } from '@sprynt/api';
import { colors } from '@sprynt/brand';
import type { SellerCatalogueFacet, SellerCatalogueItem } from '@sprynt/types';
import { Badge, Button, cn, Text } from '@sprynt/ui';

import { AddToStoreForm } from '@/seller/components/AddToStoreForm';
import { SomethingWrong } from '@/seller/components/SomethingWrong';
import { BarcodeScanButton } from '@/seller/components/BarcodeScanButton';
import { sellerApi } from '@/seller/lib/api';
import { useKeyboardLift } from '@/seller/lib/keyboard';
import { useSession } from '@/seller/lib/session';

function useDebounced<T>(value: T, ms: number): T {
  const [v, setV] = useState(value);
  useEffect(() => {
    const t = setTimeout(() => setV(value), ms);
    return () => clearTimeout(t);
  }, [value, ms]);
  return v;
}

/**
 * Add from catalogue (docs/prompts/catalogue-templates.md, T1): search the shared catalogue by name, brand or barcode,
 * narrow by category or brand, and add a product to this store with its own price and stock.
 */
export default function Catalogue() {
  const insets = useSafeAreaInsets();
  const keypad = useKeyboardLift<FlatList<SellerCatalogueItem>>();
  const storeId = useSession((s) => s.storeId);
  const [text, setText] = useState('');
  const q = useDebounced(text.trim(), 350);
  const [categoryId, setCategoryId] = useState<string | null>(null);
  const [brandId, setBrandId] = useState<string | null>(null);
  const [openId, setOpenId] = useState<string | null>(null);
  const [added, setAdded] = useState<Record<string, true>>({});

  const list = useInfiniteQuery({
    queryKey: ['seller-catalogue', storeId, q, categoryId, brandId],
    queryFn: ({ pageParam }) =>
      sellerApi.request('GET /seller/catalogue', {
        query: { ...(q ? { q } : {}), ...(categoryId ? { categoryId } : {}), ...(brandId ? { brandId } : {}), ...(pageParam ? { cursor: pageParam } : {}) },
      }),
    initialPageParam: undefined as string | undefined,
    getNextPageParam: (last) => last.nextCursor ?? undefined,
  });

  // The chips come with the first page and stay while chips are tapped (they count the search, not the chips)
  const facets = list.data?.pages[0]?.facets ?? null;
  const items = list.data?.pages.flatMap((p) => p.data) ?? [];

  const chip = (f: SellerCatalogueFacet, on: boolean, onPress: () => void) => (
    <Pressable
      key={f.id}
      accessibilityRole="button"
      accessibilityState={{ selected: on }}
      onPress={onPress}
      className={cn('rounded-full border px-3 py-1.5', on ? 'border-primary bg-primary-50' : 'border-surface-line bg-surface')}
    >
      <Text variant="caption" tone={on ? 'primary' : 'default'} className="font-semibold">
        {f.name} · {f.count}
      </Text>
    </Pressable>
  );

  const row = ({ item }: { item: SellerCatalogueItem }) => {
    const inStore = item.inStore || added[item.variantId] === true;
    const open = openId === item.variantId && !inStore;
    return (
      <View className="gap-3 rounded-xl border border-surface-line bg-surface p-3">
        <Pressable
          accessibilityRole="button"
          accessibilityLabel={`${item.title}, ${item.variantLabel}${inStore ? ', in your store' : ''}`}
          disabled={inStore}
          onPress={() => setOpenId(open ? null : item.variantId)}
          className="flex-row items-center gap-3"
        >
          <Image source={{ uri: item.image.thumbUrl }} style={{ width: 56, height: 56, borderRadius: 8, backgroundColor: colors.surface.sunken }} contentFit="cover" />
          <View className="flex-1 gap-0.5">
            <Text variant="label" numberOfLines={2}>
              {item.title}
            </Text>
            <Text variant="caption" tone="muted" numberOfLines={1}>
              {[item.brand?.name, item.variantLabel, item.categoryName].filter(Boolean).join(' · ')}
            </Text>
          </View>
          {inStore ? (
            <Badge label="In your store" tone="success" />
          ) : (
            <Ionicons name={open ? 'chevron-up' : 'add-circle'} size={26} color={colors.primary.DEFAULT} />
          )}
        </Pressable>
        {open ? (
          <>
            <AddToStoreForm
              variantId={item.variantId}
              mrpHint={item.mrpHint}
              onAdded={() => {
                setAdded((a) => ({ ...a, [item.variantId]: true }));
                setOpenId(null);
              }}
            />
            <SomethingWrong productId={item.productId} variantId={item.variantId} title={item.title} />
          </>
        ) : null}
      </View>
    );
  };

  return (
    <View className="flex-1 bg-surface-sunken">
      <View className="gap-3 border-b border-surface-line bg-surface px-4 pb-3" style={{ paddingTop: insets.top + 10 }}>
        <View className="flex-row items-center gap-2">
          <Pressable accessibilityRole="button" accessibilityLabel="Back" onPress={() => router.back()}>
            <Ionicons name="arrow-back" size={22} color={colors.ink.DEFAULT} />
          </Pressable>
          <Text variant="heading">Add from catalogue</Text>
        </View>
        <View className="flex-row items-center gap-2">
        <View className="h-11 flex-1 flex-row items-center gap-2 rounded-lg border border-surface-line bg-surface-sunken px-3">
          <Ionicons name="search" size={18} color={colors.ink.muted} />
          <TextInput
            value={text}
            onChangeText={setText}
            placeholder="Search name, brand or barcode"
            placeholderTextColor={colors.ink.faint}
            accessibilityLabel="Search the catalogue"
            autoCorrect={false}
            className="flex-1 text-base text-ink"
          />
          {text ? (
            <Pressable accessibilityRole="button" accessibilityLabel="Clear search" hitSlop={8} onPress={() => setText('')}>
              <Ionicons name="close-circle" size={18} color={colors.ink.faint} />
            </Pressable>
          ) : null}
        </View>
          <BarcodeScanButton onScanned={setText} />
        </View>
        {facets && facets.categories.length > 0 ? (
          <ScrollView horizontal showsHorizontalScrollIndicator={false} style={{ flexGrow: 0 }} contentContainerStyle={{ gap: 8 }}>
            {facets.categories.map((f) => chip(f, categoryId === f.id, () => setCategoryId(categoryId === f.id ? null : f.id)))}
          </ScrollView>
        ) : null}
        {facets && facets.brands.length > 0 ? (
          <ScrollView horizontal showsHorizontalScrollIndicator={false} style={{ flexGrow: 0 }} contentContainerStyle={{ gap: 8 }}>
            {facets.brands.map((f) => chip(f, brandId === f.id, () => setBrandId(brandId === f.id ? null : f.id)))}
          </ScrollView>
        ) : null}
      </View>

      {list.isPending ? (
        <ActivityIndicator className="py-16" color={colors.primary.DEFAULT} />
      ) : list.isError ? (
        <View className="items-center gap-3 p-8">
          <Text tone="danger" className="text-center">
            {isApiError(list.error) ? list.error.message : 'Could not load the catalogue.'}
          </Text>
          <Button title="Try again" look="outline" onPress={() => void list.refetch()} />
        </View>
      ) : (
        <FlatList
          data={items}
          keyExtractor={(i) => i.variantId}
          renderItem={row}
          {...keypad.scrollProps}
          contentContainerStyle={{ padding: 12, gap: 10, paddingBottom: insets.bottom + 24 + keypad.pad }}
          onEndReachedThreshold={0.5}
          onEndReached={() => list.hasNextPage && !list.isFetchingNextPage && void list.fetchNextPage()}
          ListFooterComponent={list.isFetchingNextPage ? <ActivityIndicator className="py-4" color={colors.primary.DEFAULT} /> : undefined}
          ListEmptyComponent={
            <View className="items-center gap-3 py-12">
              <Text tone="muted" className="text-center">
                {q ? `Nothing in the catalogue matches “${q}”.` : 'The catalogue is empty for now.'}
              </Text>
              <Button title="Create a new product" look="outline" onPress={() => router.push('/seller/create')} />
            </View>
          }
        />
      )}
    </View>
  );
}
