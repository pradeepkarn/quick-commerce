import Ionicons from '@expo/vector-icons/Ionicons';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { File } from 'expo-file-system';
import { Image } from 'expo-image';
import { ImageManipulator, SaveFormat } from 'expo-image-manipulator';
import * as ImagePicker from 'expo-image-picker';
import { router, useLocalSearchParams } from 'expo-router';
import { useEffect, useState } from 'react';
import { ActivityIndicator, Platform, Pressable, ScrollView, TextInput, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { isApiError } from '@sprynt/api';
import { colors } from '@sprynt/brand';
import type { CreateSellerProductRequest, SellerPackRead } from '@sprynt/types';
import { Button, cn, Text } from '@sprynt/ui';

import { SnapToAdd } from '@/components/SnapToAdd';
import { api } from '@/lib/api';
import { useKeyboardLift, type ScrollViewRef } from '@/lib/keyboard';

type Unit = CreateSellerProductRequest['netQuantityUnit'];
type Mark = 'veg' | 'non_veg' | 'egg' | null;

const UNITS: { key: Unit; label: string }[] = [
  { key: 'g', label: 'g' },
  { key: 'kg', label: 'kg' },
  { key: 'ml', label: 'ml' },
  { key: 'l', label: 'L' },
  { key: 'count', label: 'pcs' },
  { key: 'pack', label: 'pack' },
];

const MARKS: { key: Mark; label: string }[] = [
  { key: 'veg', label: 'Veg' },
  { key: 'non_veg', label: 'Non-Veg' },
  { key: 'egg', label: 'Egg' },
  { key: null, label: 'Not Food' },
];

async function shrinkPhoto(asset: ImagePicker.ImagePickerAsset): Promise<string> {
  const long = Math.max(asset.width, asset.height);
  const ctx = ImageManipulator.manipulate(asset.uri);
  if (long > 1600) {
    ctx.resize(asset.width >= asset.height ? { width: 1600 } : { height: 1600 });
  }
  const image = await ctx.renderAsync();
  const saved = await image.saveAsync({ compress: 0.8, format: SaveFormat.JPEG });
  return saved.uri;
}

export default function EditProduct() {
  const { id } = useLocalSearchParams<{ id: string }>();
  const insets = useSafeAreaInsets();
  const keypad = useKeyboardLift<ScrollViewRef>();
  const qc = useQueryClient();

  const detail = useQuery({
    queryKey: ['seller-product', id],
    queryFn: async () => (await api.request('GET /seller/products/{id}', { params: { id: id ?? '' } })).data,
    enabled: !!id,
  });

  const photoRead = useQuery({
    queryKey: ['seller-photo-read'],
    queryFn: async () => (await api.request('GET /seller/products/read-photos')).data,
  });

  const [title, setTitle] = useState('');
  const [genericName, setGenericName] = useState('');
  const [brandName, setBrandName] = useState('');
  const [foodMark, setFoodMark] = useState<Mark>(null);
  const [netQuantity, setNetQuantity] = useState('1');
  const [unit, setUnit] = useState<Unit>('count');
  const [description, setDescription] = useState('');
  const [removeImageIds, setRemoveImageIds] = useState<string[]>([]);
  const [primaryImageId, setPrimaryImageId] = useState<string | null>(null);
  const [newPhotos, setNewPhotos] = useState<string[]>([]);
  const [read, setRead] = useState<SellerPackRead | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [hydrated, setHydrated] = useState(false);

  useEffect(() => {
    if (!detail.data || hydrated) return;
    const d = detail.data;
    setTitle(d.title);
    setGenericName(d.genericName);
    setBrandName(d.brandName);
    setFoodMark(d.foodMark);
    setNetQuantity(String(d.netQuantity));
    setUnit(d.netQuantityUnit);
    setDescription(d.description);
    setPrimaryImageId(d.images.find((i) => i.isPrimary)?.id ?? null);
    setHydrated(true);
  }, [detail.data, hydrated]);

  const applyRead = (r: SellerPackRead) => {
    const f = r.fields;
    if (f.name.value) setTitle(f.name.value);
    if (f.genericName.value) setGenericName(f.genericName.value);
    if (f.brand.value) setBrandName(f.brand.value);
    if (f.foodMark.value) setFoodMark(f.foodMark.value);
    if (f.netQuantity.value !== null && f.netQuantityUnit.value !== null) {
      setNetQuantity(String(f.netQuantity.value));
      setUnit(f.netQuantityUnit.value);
    }
    const extra = [
      f.ingredients.value ? `Ingredients: ${f.ingredients.value}` : null,
      f.allergens.value ? `Allergens: ${f.allergens.value}` : null,
      f.shelfLife.value ? `Shelf life: ${f.shelfLife.value}` : null,
    ].filter(Boolean);
    // Keep what the seller already wrote; the pack details only fill an empty description
    if (extra.length && !description.trim()) setDescription(extra.join('\n').slice(0, 1000));
    setRead(r);
    setError(null);
  };

  const activeExistingCount = (detail.data?.images ?? []).filter((img) => !removeImageIds.includes(img.id) && img.status !== 'pending_remove').length;

  const pickPhoto = async (from: 'camera' | 'gallery') => {
    setError(null);
    const room = 5 - (activeExistingCount + newPhotos.length);
    if (room < 1) return;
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
      const uris = await Promise.all(res.assets.slice(0, room).map(shrinkPhoto));
      setNewPhotos((prev) => [...prev, ...uris].slice(0, Math.max(0, 5 - activeExistingCount)));
    } catch {
      setError('Could not add that photo.');
    }
  };

  const save = useMutation({
    mutationFn: async () => {
      const q = Number.parseFloat(netQuantity);
      if (!Number.isFinite(q) || q <= 0) throw new Error('Enter a valid pack quantity.');
      if (title.trim().length < 2) throw new Error('Enter the product name.');

      const resubmit = detail.data?.qcStatus === 'rejected';
      if (newPhotos.length > 0) {
        const form = new FormData();
        form.append('title', title.trim());
        if (genericName.trim()) form.append('genericName', genericName.trim());
        if (brandName.trim()) form.append('brandName', brandName.trim());
        if (foodMark) form.append('foodMark', foodMark);
        form.append('netQuantity', String(q));
        form.append('netQuantityUnit', unit);
        if (description.trim()) form.append('description', description.trim());
        for (const imgId of removeImageIds) form.append('removeImageIds[]', imgId);
        if (primaryImageId && !removeImageIds.includes(primaryImageId)) form.append('primaryImageId', primaryImageId);
        if (read?.readId) form.append('photoReadId', read.readId);
        if (resubmit) form.append('resubmit', '1');
        for (const [i, uri] of newPhotos.entries()) {
          const name = `product-${i + 1}.jpg`;
          if (Platform.OS === 'web') {
            const blob = await (await fetch(uri)).blob();
            form.append('newImages[]', blob, name);
          } else {
            const file = new File(uri);
            const part = { name, type: 'image/jpeg', bytes: () => file.bytes() };
            form.append('newImages[]', part as unknown as Blob);
          }
        }
        return (await api.request('PATCH /seller/products/{id}', { params: { id: id ?? '' }, body: form })).data;
      }

      return (
        await api.request('PATCH /seller/products/{id}', {
          params: { id: id ?? '' },
          body: {
            title: title.trim(),
            genericName: genericName.trim() || undefined,
            brandName: brandName.trim() || undefined,
            foodMark,
            netQuantity: q,
            netQuantityUnit: unit,
            description: description.trim() || undefined,
            removeImageIds: removeImageIds.length ? removeImageIds : undefined,
            primaryImageId: primaryImageId && !removeImageIds.includes(primaryImageId) ? primaryImageId : undefined,
            photoReadId: read?.readId,
            resubmit,
          },
        })
      ).data;
    },
    onSuccess: () => {
      void qc.invalidateQueries({ queryKey: ['seller-products'] });
      void qc.invalidateQueries({ queryKey: ['seller-product', id] });
      void qc.invalidateQueries({ queryKey: ['seller-dashboard'] });
      router.back();
    },
    onError: (e) => {
      setError(isApiError(e) ? e.message : e instanceof Error ? e.message : 'Could not save details.');
    },
  });

  const d = detail.data;

  return (
    <View className="flex-1 bg-surface-sunken">
      <View className="border-b border-surface-line bg-surface px-4 pb-3" style={{ paddingTop: insets.top + 10 }}>
        <Pressable onPress={() => router.back()} className="flex-row items-center gap-2">
          <Ionicons name="arrow-back" size={22} color={colors.ink.DEFAULT} />
          <Text variant="heading">{d?.qcStatus === 'rejected' ? 'Fix & Resubmit' : 'Fix Details'}</Text>
        </Pressable>
      </View>

      {detail.isPending ? (
        <ActivityIndicator className="py-12" color={colors.primary.DEFAULT} />
      ) : detail.isError || !d ? (
        <View className="p-6 gap-3">
          <Text tone="danger">{isApiError(detail.error) ? detail.error.message : 'Could not load product.'}</Text>
          <Button title="Go Back" look="outline" onPress={() => router.back()} />
        </View>
      ) : (
        <ScrollView {...keypad.scrollProps} contentContainerStyle={{ padding: 16, gap: 14, paddingBottom: 40 + keypad.pad }}>
          {d.qcStatus === 'rejected' ? (
            <View className="rounded-xl border border-danger bg-surface p-3 gap-1">
              <Text variant="label" tone="danger">
                Rejected by QC
              </Text>
              <Text variant="caption" tone="muted">
                {d.rejectionReason ?? 'Fix the details below and resubmit for approval.'}
              </Text>
            </View>
          ) : d.qcStatus === 'approved' ? (
            <View className="rounded-xl border border-primary bg-primary-50 p-3 gap-1">
              <Text variant="label" tone="primary">
                Live product
              </Text>
              <Text variant="caption" tone="muted">
                Edits go to our team for QC. The current version stays live until approved.
              </Text>
            </View>
          ) : null}

          {d.missingDetails.length > 0 ? (
            <View className="rounded-xl border border-warning bg-surface p-3 gap-1">
              <Text variant="label" tone="warning">
                Missing details: {d.missingDetails.join(', ')}
              </Text>
            </View>
          ) : null}

          {photoRead.data?.enabled && !read ? (
            <SnapToAdd maxPhotos={photoRead.data.maxPhotos} remainingToday={photoRead.data.remainingToday} onRead={applyRead} />
          ) : null}

          <View className="gap-1.5">
            <Text variant="label">Product Name</Text>
            <TextInput
              value={title}
              onChangeText={setTitle}
              placeholderTextColor={colors.ink.faint}
              className="h-12 rounded-lg border border-surface-line bg-surface px-3 text-base text-ink"
            />
          </View>

          <View className="gap-1.5">
            <Text variant="label">Generic Name</Text>
            <TextInput
              value={genericName}
              onChangeText={setGenericName}
              placeholder="e.g. Biscuits"
              placeholderTextColor={colors.ink.faint}
              className="h-12 rounded-lg border border-surface-line bg-surface px-3 text-base text-ink"
            />
          </View>

          <View className="gap-1.5">
            <Text variant="label">Brand</Text>
            <TextInput
              value={brandName}
              onChangeText={setBrandName}
              placeholderTextColor={colors.ink.faint}
              className="h-11 rounded-lg border border-surface-line bg-surface px-3 text-sm text-ink"
            />
          </View>

          <View className="gap-2">
            <Text variant="label">Food Mark</Text>
            <View className="flex-row gap-2">
              {MARKS.map((m) => (
                <Pressable
                  key={String(m.key)}
                  onPress={() => setFoodMark(m.key)}
                  className={cn(
                    'flex-1 items-center rounded-lg border py-2',
                    foodMark === m.key ? 'border-primary bg-primary-50' : 'border-surface-line bg-surface'
                  )}
                >
                  <Text variant="caption" tone={foodMark === m.key ? 'primary' : 'default'}>
                    {m.label}
                  </Text>
                </Pressable>
              ))}
            </View>
          </View>

          <View className="flex-row gap-2">
            <View className="flex-1 gap-1">
              <Text variant="label">Net Quantity</Text>
              <TextInput
                value={netQuantity}
                onChangeText={setNetQuantity}
                keyboardType="decimal-pad"
                className="h-11 rounded-lg border border-surface-line bg-surface px-3 text-base text-ink"
              />
            </View>
            <View className="flex-1 gap-1">
              <Text variant="label">Unit</Text>
              <View className="flex-row flex-wrap gap-1.5">
                {UNITS.map((u) => (
                  <Pressable
                    key={u.key}
                    onPress={() => setUnit(u.key)}
                    className={cn(
                      'rounded-lg border px-2.5 py-2',
                      unit === u.key ? 'border-primary bg-primary-50' : 'border-surface-line bg-surface'
                    )}
                  >
                    <Text variant="caption" tone={unit === u.key ? 'primary' : 'default'}>
                      {u.label}
                    </Text>
                  </Pressable>
                ))}
              </View>
            </View>
          </View>

          <View className="gap-2">
            <View className="flex-row items-center justify-between">
              <Text variant="label">Photos (up to 5)</Text>
              <Text variant="caption" tone="muted">
                {activeExistingCount + newPhotos.length}/5
              </Text>
            </View>
            <View className="flex-row flex-wrap gap-2">
              {d.images
                .filter((img) => !removeImageIds.includes(img.id) && img.status !== 'pending_remove')
                .map((img) => {
                  const isMain = (primaryImageId ?? (img.isPrimary ? img.id : null)) === img.id;
                  return (
                    <View key={img.id} className="relative items-center gap-1">
                      <Pressable onPress={() => d.qcStatus !== 'approved' && img.status === 'live' && setPrimaryImageId(img.id)}>
                        <Image
                          source={{ uri: img.thumbUrl }}
                          style={{ width: 72, height: 72, borderRadius: 8, borderWidth: isMain ? 2 : 0, borderColor: colors.primary.DEFAULT }}
                          contentFit="cover"
                        />
                      </Pressable>
                      <Pressable
                        onPress={() => setRemoveImageIds((ids) => [...ids, img.id])}
                        className="absolute -right-2 -top-2 rounded-full bg-surface"
                        accessibilityLabel="Remove photo"
                      >
                        <Ionicons name="close-circle" size={22} color={colors.ink.muted} />
                      </Pressable>
                      {d.qcStatus !== 'approved' && img.status === 'live' ? (
                        <Pressable onPress={() => setPrimaryImageId(img.id)}>
                          <Text variant="tiny" tone={isMain ? 'primary' : 'muted'}>
                            {isMain ? 'Main' : 'Set Main'}
                          </Text>
                        </Pressable>
                      ) : null}
                    </View>
                  );
                })}
              {newPhotos.map((uri, i) => (
                <View key={uri} className="relative">
                  <Image source={{ uri }} style={{ width: 72, height: 72, borderRadius: 8 }} contentFit="cover" />
                  <Pressable
                    onPress={() => setNewPhotos((all) => all.filter((_, j) => j !== i))}
                    className="absolute -right-2 -top-2 rounded-full bg-surface"
                    accessibilityLabel="Remove new photo"
                  >
                    <Ionicons name="close-circle" size={22} color={colors.ink.muted} />
                  </Pressable>
                </View>
              ))}
            </View>
            {activeExistingCount + newPhotos.length < 5 ? (
              <View className="flex-row gap-2">
                <View className="flex-1">
                  <Button title="Take photo" look="outline" onPress={() => void pickPhoto('camera')} />
                </View>
                <View className="flex-1">
                  <Button title="From gallery" look="outline" onPress={() => void pickPhoto('gallery')} />
                </View>
              </View>
            ) : null}
          </View>

          <View className="gap-1">
            <Text variant="label">Description (optional)</Text>
            <TextInput
              value={description}
              onChangeText={setDescription}
              multiline
              maxLength={1000}
              className="min-h-20 rounded-lg border border-surface-line bg-surface px-3 py-2 text-sm text-ink"
              style={{ textAlignVertical: 'top' }}
            />
          </View>

          {error ? (
            <Text variant="caption" tone="danger">
              {error}
            </Text>
          ) : null}

          <Button
            title={
              save.isPending
                ? 'Saving...'
                : d.qcStatus === 'rejected'
                  ? 'Save & Resubmit'
                  : d.qcStatus === 'approved'
                    ? 'Send Changes for QC'
                    : 'Save Details'
            }
            look="accent"
            size="lg"
            disabled={save.isPending}
            onPress={() => save.mutate()}
          />
        </ScrollView>
      )}
    </View>
  );
}
