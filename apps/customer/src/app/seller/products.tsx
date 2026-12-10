import Ionicons from '@expo/vector-icons/Ionicons';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { File } from 'expo-file-system';
import { Image } from 'expo-image';
import { ImageManipulator, SaveFormat } from 'expo-image-manipulator';
import * as ImagePicker from 'expo-image-picker';
import { router, useLocalSearchParams } from 'expo-router';
import { useState } from 'react';
import { ActivityIndicator, FlatList, Modal, Platform, Pressable, ScrollView, TextInput, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { isApiError } from '@sprynt/api';
import { colors } from '@sprynt/brand';
import type { SellerListingItem, SellerProductFilter } from '@sprynt/types';
import { Badge, Button, cn, formatPaise, Text } from '@sprynt/ui';

import { SomethingWrong } from '@/seller/components/SomethingWrong';
import { sellerApi } from '@/seller/lib/api';
import { useSheetLift } from '@/seller/lib/keyboard';

const FILTERS: { key: SellerProductFilter; label: string }[] = [
  { key: 'all', label: 'All' },
  { key: 'active', label: 'Active' },
  { key: 'low_stock', label: 'Low Stock' },
  { key: 'out_of_stock', label: 'Out of Stock' },
  { key: 'paused', label: 'Paused' },
];

async function shrinkListingPhoto(asset: ImagePicker.ImagePickerAsset): Promise<string> {
  const long = Math.max(asset.width, asset.height);
  const ctx = ImageManipulator.manipulate(asset.uri);
  if (long > 1600) {
    ctx.resize(asset.width >= asset.height ? { width: 1600 } : { height: 1600 });
  }
  const image = await ctx.renderAsync();
  const saved = await image.saveAsync({ compress: 0.8, format: SaveFormat.JPEG });
  return saved.uri;
}

export default function Products() {
  const insets = useSafeAreaInsets();
  const { ref: sheetRef, lift } = useSheetLift();
  const qc = useQueryClient();
  const { filter: paramFilter, submitted } = useLocalSearchParams<{ filter?: string; submitted?: string }>();
  const validFilter = (v?: string): SellerProductFilter =>
    v === 'active' || v === 'low_stock' || v === 'out_of_stock' || v === 'paused' ? v : 'all';

  const [filter, setFilter] = useState<SellerProductFilter>(() => validFilter(paramFilter));
  const [previousParamFilter, setPreviousParamFilter] = useState(paramFilter);
  const [q, setQ] = useState('');
  const [editing, setEditing] = useState<SellerListingItem | null>(null);
  const [stock, setStock] = useState('');
  const [priceRupees, setPriceRupees] = useState('');
  const [note, setNote] = useState('');
  const [photoBusy, setPhotoBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  if (paramFilter !== previousParamFilter) {
    setPreviousParamFilter(paramFilter);
    setFilter(validFilter(paramFilter));
  }

  const list = useQuery({
    queryKey: ['seller-products', filter, q],
    queryFn: async () =>
      (await sellerApi.request('GET /seller/products', { query: { filter, ...(q.trim() ? { q: q.trim() } : {}) } })).data,
  });

  const update = useMutation({
    mutationFn: async (vars: { id: string; stock: number; price: number; status: 'active' | 'paused'; note: string | null }) =>
      (await sellerApi.request('PATCH /seller/listings/{id}', {
        params: { id: vars.id },
        body: { stock: vars.stock, price: vars.price, status: vars.status, note: vars.note },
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
    setNote(item.note ?? '');
    setError(null);
  };

  const addStorePhoto = async (from: 'camera' | 'gallery') => {
    if (!editing) return;
    const room = 3 - (editing.photos?.length ?? 0);
    if (room < 1) return;
    setError(null);
    setPhotoBusy(true);
    try {
      if (from === 'camera') {
        const perm = await ImagePicker.requestCameraPermissionsAsync();
        if (!perm.granted) {
          setError('Allow camera access to take a photo.');
          return;
        }
      }
      const opts: ImagePicker.ImagePickerOptions = { mediaTypes: ['images'], quality: 1 };
      const res =
        from === 'camera'
          ? await ImagePicker.launchCameraAsync(opts)
          : await ImagePicker.launchImageLibraryAsync({ ...opts, allowsMultipleSelection: true, selectionLimit: room });
      if (res.canceled) return;
      const uris = await Promise.all(res.assets.slice(0, room).map(shrinkListingPhoto));
      const form = new FormData();
      for (const [i, uri] of uris.entries()) {
        const name = `store-photo-${i + 1}.jpg`;
        if (Platform.OS === 'web') {
          const blob = await (await fetch(uri)).blob();
          form.append('photos[]', blob, name);
        } else {
          const file = new File(uri);
          const part = { name, type: 'image/jpeg', bytes: () => file.bytes() };
          form.append('photos[]', part as unknown as Blob);
        }
      }
      const updated = (await sellerApi.request('POST /seller/listings/{id}/photos', { params: { id: editing.listingId }, body: form })).data;
      setEditing(updated);
      void qc.invalidateQueries({ queryKey: ['seller-products'] });
    } catch (e) {
      setError(isApiError(e) ? e.message : 'Could not upload store photo.');
    } finally {
      setPhotoBusy(false);
    }
  };

  const removeStorePhoto = async (photoId: string) => {
    if (!editing) return;
    setError(null);
    setPhotoBusy(true);
    try {
      const updated = (await sellerApi.request('DELETE /seller/listings/{id}/photos/{photoId}', {
        params: { id: editing.listingId, photoId },
      })).data;
      setEditing(updated);
      void qc.invalidateQueries({ queryKey: ['seller-products'] });
    } catch (e) {
      setError(isApiError(e) ? e.message : 'Could not remove store photo.');
    } finally {
      setPhotoBusy(false);
    }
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
      note: note.trim() || null,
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
            <Pressable onPress={() => router.push('/seller/create')} className="flex-row items-center gap-1 rounded-lg bg-accent px-3 py-1.5">
              <Ionicons name="add" size={18} color={colors.primary[900]} />
              <Text variant="caption" className="font-semibold text-primary-900">
                Add
              </Text>
            </Pressable>
            <Pressable onPress={() => router.push('/seller/catalogue')} className="flex-row items-center gap-1 rounded-lg bg-primary-50 px-3 py-1.5">
              <Ionicons name="library-outline" size={18} color={colors.primary.DEFAULT} />
              <Text variant="caption" tone="primary">
                Catalogue
              </Text>
            </Pressable>
            <Pressable onPress={() => router.push('/seller/scan')} className="flex-row items-center gap-1 rounded-lg bg-primary-50 px-3 py-1.5">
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
          <View ref={sheetRef} className="gap-4 rounded-t-2xl bg-surface p-5" style={{ paddingBottom: insets.bottom + 20 + lift }}>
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
            <View className="gap-1">
              <View className="flex-row items-center justify-between">
                <Text variant="caption" tone="muted">
                  Note for customers (optional)
                </Text>
                <Text variant="tiny" tone="muted">
                  {note.length}/80
                </Text>
              </View>
              <TextInput
                value={note}
                onChangeText={setNote}
                maxLength={80}
                placeholder='e.g. "Chilled" or "Local favourite"'
                placeholderTextColor={colors.ink.faint}
                className="h-10 rounded-lg border border-surface-line px-3 text-sm text-ink"
              />
            </View>
            <View className="gap-2">
              <View className="flex-row items-center justify-between">
                <Text variant="caption" tone="muted">
                  Your photos (optional)
                </Text>
                <Text variant="tiny" tone="muted">
                  {editing?.photos?.length ?? 0}/3
                </Text>
              </View>
              {(editing?.photos?.length ?? 0) > 0 ? (
                <View className="flex-row flex-wrap gap-2">
                  {(editing?.photos ?? []).map((p) => (
                    <View key={p.id} className="relative">
                      <Image source={{ uri: p.thumbUrl }} style={{ width: 56, height: 56, borderRadius: 8 }} contentFit="cover" />
                      <Pressable
                        disabled={photoBusy}
                        onPress={() => void removeStorePhoto(p.id)}
                        className="absolute -right-2 -top-2 rounded-full bg-surface"
                        accessibilityLabel="Remove store photo"
                      >
                        <Ionicons name="close-circle" size={20} color={colors.ink.muted} />
                      </Pressable>
                    </View>
                  ))}
                </View>
              ) : null}
              {(editing?.photos?.length ?? 0) < 3 ? (
                <View className="flex-row gap-2">
                  <View className="flex-1">
                    <Button title={photoBusy ? 'Uploading...' : 'Take photo'} look="outline" disabled={photoBusy} onPress={() => void addStorePhoto('camera')} />
                  </View>
                  <View className="flex-1">
                    <Button title="From gallery" look="outline" disabled={photoBusy} onPress={() => void addStorePhoto('gallery')} />
                  </View>
                </View>
              ) : null}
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
                  router.push({ pathname: '/seller/product/[id]', params: { id: productId } });
                }}
              />
            ) : null}
            {/* Shared details of another store's product are reported, not edited (T5) */}
            {editing && !editing.canEdit ? <SomethingWrong productId={editing.productId} variantId={editing.variantId} title={editing.title} /> : null}
            <Button title="Cancel" look="ghost" onPress={() => setEditing(null)} />
          </View>
        </View>
      </Modal>
    </View>
  );
}
