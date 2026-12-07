import Ionicons from '@expo/vector-icons/Ionicons';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Image } from 'expo-image';
import { router, useLocalSearchParams } from 'expo-router';
import { useEffect, useState } from 'react';
import { ActivityIndicator, FlatList, Modal, Pressable, ScrollView, TextInput, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { isApiError } from '@sprynt/api';
import { colors } from '@sprynt/brand';
import type { SellerListingItem, SellerProductFilter } from '@sprynt/types';
import { Badge, Button, cn, formatPaise, Text } from '@sprynt/ui';

import { api } from '@/lib/api';
import { useSheetLift } from '@/lib/keyboard';

const FILTERS: { key: SellerProductFilter; label: string }[] = [
  { key: 'all', label: 'All' },
  { key: 'active', label: 'Active' },
  { key: 'low_stock', label: 'Low Stock' },
  { key: 'out_of_stock', label: 'Out of Stock' },
  { key: 'paused', label: 'Paused' },
];

export default function Products() {
  const insets = useSafeAreaInsets();
  const sheet = useSheetLift();
  const qc = useQueryClient();
  const { filter: paramFilter, submitted } = useLocalSearchParams<{ filter?: string; submitted?: string }>();
  const validFilter = (v?: string): SellerProductFilter =>
    v === 'active' || v === 'low_stock' || v === 'out_of_stock' || v === 'paused' ? v : 'all';

  const [filter, setFilter] = useState<SellerProductFilter>(() => validFilter(paramFilter));
  const [q, setQ] = useState('');
  const [editing, setEditing] = useState<SellerListingItem | null>(null);
  const [stock, setStock] = useState('');
  const [priceRupees, setPriceRupees] = useState('');
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    setFilter(validFilter(paramFilter));
  }, [paramFilter]);

  const list = useQuery({
    queryKey: ['seller-products', filter, q],
    queryFn: async () =>
      (await api.request('GET /seller/products', { query: { filter, ...(q.trim() ? { q: q.trim() } : {}) } })).data,
  });

  const update = useMutation({
    mutationFn: async (vars: { id: string; stock: number; price: number; status: 'active' | 'paused' }) =>
      (await api.request('PATCH /seller/listings/{id}', {
        params: { id: vars.id },
        body: { stock: vars.stock, price: vars.price, status: vars.status },
      })).data,
    onSuccess: () => {
      void qc.invalidateQueries({ queryKey: ['seller-products'] });
      void qc.invalidateQueries({ queryKey: ['seller-dashboard'] });
      setEditing(null);
      setError(null);
    },
    onError: (e) => {
      setError(isApiError(e) ? e.message : 'Could not update listing.');
    },
  });

  const openEdit = (item: SellerListingItem) => {
    setEditing(item);
    setStock(String(item.stock));
    setPriceRupees(String(item.price / 100));
    setError(null);
  };

  const saveEdit = (status?: 'active' | 'paused') => {
    if (!editing) return;
    const nextStock = Number.parseInt(stock, 10);
    const nextPrice = Math.round(Number.parseFloat(priceRupees) * 100);
    if (!Number.isFinite(nextStock) || nextStock < 0) {
      setError('Enter a valid stock quantity.');
      return;
    }
    if (!Number.isFinite(nextPrice) || nextPrice < 100) {
      setError('Enter a valid selling price (₹1 or more).');
      return;
    }
    update.mutate({
      id: editing.listingId,
      stock: nextStock,
      price: nextPrice,
      status: status ?? (editing.status === 'paused' ? 'paused' : 'active'),
    });
  };

  const activeTitle = FILTERS.find((f) => f.key === filter)?.label ?? 'Products';

  return (
    <View className="flex-1 bg-surface-sunken">
      <View className="gap-3 border-b border-surface-line bg-surface px-4 pb-3" style={{ paddingTop: insets.top + 10 }}>
        <View className="flex-row items-center justify-between">
          <Pressable onPress={() => router.back()} className="flex-row items-center gap-1">
            <Ionicons name="arrow-back" size={22} color={colors.ink.DEFAULT} />
            <Text variant="heading">{filter === 'all' ? 'All Products' : activeTitle}</Text>
          </Pressable>
          <View className="flex-row items-center gap-2">
            <Pressable onPress={() => router.push('/create')} className="flex-row items-center gap-1 rounded-lg bg-accent px-3 py-1.5">
              <Ionicons name="add" size={18} color={colors.primary[900]} />
              <Text variant="caption" className="font-semibold text-primary-900">
                Add
              </Text>
            </Pressable>
            <Pressable onPress={() => router.push('/catalogue')} className="flex-row items-center gap-1 rounded-lg bg-primary-50 px-3 py-1.5">
              <Ionicons name="library-outline" size={18} color={colors.primary.DEFAULT} />
              <Text variant="caption" tone="primary">
                Catalogue
              </Text>
            </Pressable>
            <Pressable onPress={() => router.push('/scan')} className="flex-row items-center gap-1 rounded-lg bg-primary-50 px-3 py-1.5">
              <Ionicons name="barcode-outline" size={18} color={colors.primary.DEFAULT} />
              <Text variant="caption" tone="primary">
                Scan
              </Text>
            </Pressable>
          </View>
        </View>
        {submitted === '1' ? (
          <View className="rounded-lg bg-warning-soft p-3">
            <Text variant="caption" tone="warning">
              Product sent for checking. Customers can buy it once our team approves it and your product declaration is complete.
            </Text>
          </View>
        ) : null}
        <TextInput
          value={q}
          onChangeText={setQ}
          placeholder="Search by name, SKU or barcode..."
          placeholderTextColor={colors.ink.faint}
          className="h-10 rounded-lg border border-surface-line bg-surface-sunken px-3 text-sm text-ink"
        />
        <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={{ gap: 8 }}>
          {FILTERS.map((f) => (
            <Pressable
              key={f.key}
              onPress={() => setFilter(f.key)}
              className={cn(
                'rounded-full border px-3 py-1',
                filter === f.key ? 'border-primary bg-primary-50' : 'border-surface-line bg-surface'
              )}
            >
              <Text variant="caption" tone={filter === f.key ? 'primary' : 'default'}>
                {f.label}
              </Text>
            </Pressable>
          ))}
        </ScrollView>
      </View>

      {list.isPending ? (
        <ActivityIndicator className="py-12" color={colors.primary.DEFAULT} />
      ) : (
        <FlatList
          data={list.data ?? []}
          keyExtractor={(item) => item.listingId}
          contentContainerStyle={{ padding: 12, gap: 10 }}
          ListEmptyComponent={
            <View className="items-center py-12">
              <Text tone="muted">No products in {activeTitle}.</Text>
            </View>
          }
          renderItem={({ item }) => (
            <Pressable onPress={() => openEdit(item)} className="flex-row items-center gap-3 rounded-xl border border-surface-line bg-surface p-3">
              <Image source={{ uri: item.image.thumbUrl }} style={{ width: 56, height: 56, borderRadius: 8 }} contentFit="cover" />
              <View className="flex-1">
                <Text variant="label" numberOfLines={1}>
                  {item.title}
                </Text>
                <Text variant="caption" tone="muted">
                  {item.variantLabel} · Stock: {item.stock}
                </Text>
                <View className="mt-1 flex-row flex-wrap items-center gap-2">
                  <Text variant="label" tone="primary">
                    {formatPaise(item.price)}
                  </Text>
                  <Badge label={item.status} tone={item.status === 'active' ? 'success' : 'warning'} />
                  {item.qcStatus !== 'approved' ? (
                    <Badge label={item.qcStatus === 'rejected' ? 'Rejected' : 'Waiting for QC'} tone={item.qcStatus === 'rejected' ? 'danger' : 'warning'} />
                  ) : null}
                  {item.canEdit && (item.missingDetails?.length ?? 0) > 0 ? <Badge label="Needs details" tone="warning" /> : null}
                  {item.needsDeclaration ? <Badge label="Needs declaration" tone="warning" /> : null}
                </View>
              </View>
              <Ionicons name="create-outline" size={20} color={colors.ink.muted} />
            </Pressable>
          )}
        />
      )}

      <Modal visible={!!editing} transparent animationType="slide" onRequestClose={() => setEditing(null)}>
        <View className="flex-1 justify-end bg-black/40">
          <View ref={sheet.ref} className="gap-4 rounded-t-2xl bg-surface p-5" style={{ paddingBottom: insets.bottom + 20 + sheet.lift }}>
            <Text variant="heading">{editing?.title}</Text>
            <View className="flex-row gap-3">
              <View className="flex-1 gap-1">
                <Text variant="caption" tone="muted">
                  Selling Price (₹)
                </Text>
                <TextInput
                  value={priceRupees}
                  onChangeText={setPriceRupees}
                  keyboardType="decimal-pad"
                  className="h-11 rounded-lg border border-surface-line px-3 text-base text-ink"
                />
              </View>
              <View className="flex-1 gap-1">
                <Text variant="caption" tone="muted">
                  Stock Qty
                </Text>
                <TextInput
                  value={stock}
                  onChangeText={setStock}
                  keyboardType="number-pad"
                  className="h-11 rounded-lg border border-surface-line px-3 text-base text-ink"
                />
              </View>
            </View>
            {error ? (
              <Text variant="caption" tone="danger">
                {error}
              </Text>
            ) : null}
            <Button title={update.isPending ? 'Saving...' : 'Save Changes'} size="lg" disabled={update.isPending} onPress={() => saveEdit()} />
            <Button
              title={editing?.status === 'paused' ? 'Activate Listing' : 'Pause Listing'}
              look="outline"
              disabled={update.isPending}
              onPress={() => saveEdit(editing?.status === 'paused' ? 'active' : 'paused')}
            />
            {editing?.canEdit ? (
              <Button
                title={editing.qcStatus === 'rejected' ? 'Fix & Resubmit Product' : 'Fix Product Details'}
                look="outline"
                onPress={() => {
                  const productId = editing.productId;
                  setEditing(null);
                  router.push({ pathname: '/product/[id]', params: { id: productId } });
                }}
              />
            ) : null}
            <Button title="Cancel" look="ghost" onPress={() => setEditing(null)} />
          </View>
        </View>
      </Modal>
    </View>
  );
}
