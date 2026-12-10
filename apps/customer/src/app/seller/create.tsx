import Ionicons from '@expo/vector-icons/Ionicons';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { File } from 'expo-file-system';
import { Image } from 'expo-image';
import { ImageManipulator, SaveFormat } from 'expo-image-manipulator';
import * as ImagePicker from 'expo-image-picker';
import { router, useLocalSearchParams } from 'expo-router';
import { useMemo, useState } from 'react';
import { ActivityIndicator, Platform, Pressable, ScrollView, TextInput, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { isApiError } from '@sprynt/api';
import { colors } from '@sprynt/brand';
import type { CreateSellerProductRequest, SellerBarcodeLookupResponse, SellerPackField, SellerPackRead, SellerProductType } from '@sprynt/types';
import { Button, cn, Text } from '@sprynt/ui';

import { BarcodeMatchCard } from '@/seller/components/BarcodeMatchCard';
import { BarcodeScanButton } from '@/seller/components/BarcodeScanButton';
import { SnapToAdd } from '@/seller/components/SnapToAdd';
import { sellerApi } from '@/seller/lib/api';
import { useKeyboardLift, type ScrollViewRef } from '@/seller/lib/keyboard';

/** How a field got its value from the photos: read clearly, or unclear so the seller must check it. */
type FromPhoto = 'sure' | 'check';
type PhotoField = 'title' | 'genericName' | 'brandName' | 'foodMark' | 'barcode' | 'pack' | 'mrp' | 'type' | 'description';

/** Under each field the photos filled. */
function PhotoTag({ state }: { state?: FromPhoto }) {
  if (!state) return null;
  return (
    <Text variant="tiny" tone={state === 'check' ? 'warning' : 'primary'}>
      {state === 'check' ? 'Unclear on the photo: check this' : 'From photo, please check'}
    </Text>
  );
}

/** Input border: amber when the photo was unclear. */
const photoBorder = (state?: FromPhoto) => (state === 'check' ? 'border-warning' : 'border-surface-line');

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

const PACK_PRESETS: { label: string; qty: string; unit: Unit }[] = [
  { label: '100 g', qty: '100', unit: 'g' },
  { label: '250 g', qty: '250', unit: 'g' },
  { label: '500 g', qty: '500', unit: 'g' },
  { label: '1 kg', qty: '1', unit: 'kg' },
  { label: '500 ml', qty: '500', unit: 'ml' },
  { label: '1 L', qty: '1', unit: 'l' },
  { label: '6 pcs', qty: '6', unit: 'count' },
  { label: '1 pack', qty: '1', unit: 'pack' },
];

const STOCK_PRESETS = ['10', '25', '50', '100'];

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

export default function CreateProduct() {
  const insets = useSafeAreaInsets();
  const keypad = useKeyboardLift<ScrollViewRef>();
  const qc = useQueryClient();
  const { barcode: initialBarcode } = useLocalSearchParams<{ barcode?: string }>();

  const [step, setStep] = useState<1 | 2>(1);
  const [typeSearch, setTypeSearch] = useState('');
  const [selectedType, setSelectedType] = useState<SellerProductType | null>(null);
  const [title, setTitle] = useState('');
  const [genericName, setGenericName] = useState('');
  const [genericNameEdited, setGenericNameEdited] = useState(false);
  const [brandName, setBrandName] = useState('');
  const [foodMark, setFoodMark] = useState<Mark>('veg');
  const [barcode, setBarcode] = useState(initialBarcode ?? '');
  const [netQuantity, setNetQuantity] = useState('500');
  const [unit, setUnit] = useState<Unit>('g');
  const [priceRupees, setPriceRupees] = useState('');
  const [mrpRupees, setMrpRupees] = useState('');
  const [stock, setStock] = useState('25');
  const [description, setDescription] = useState('');
  const [error, setError] = useState<string | null>(null);
  // Snap to add: the read whose photos become the product's photos, and which fields it filled
  const [read, setRead] = useState<SellerPackRead | null>(null);
  const [fromPhoto, setFromPhoto] = useState<Partial<Record<PhotoField, FromPhoto>>>({});
  const [keptReadPhotos, setKeptReadPhotos] = useState<{ index: number; url: string }[]>([]);
  const [newPhotos, setNewPhotos] = useState<string[]>([]);
  const [primaryPos, setPrimaryPos] = useState(0);
  const [barcodeMatch, setBarcodeMatch] = useState<SellerBarcodeLookupResponse | null>(null);

  const checkBarcode = async (code: string) => {
    const clean = code.trim();
    if (!clean) return;
    setBarcode(clean);
    setError(null);
    try {
      const res = (await sellerApi.request('GET /seller/products/barcode/{code}', { params: { code: clean } })).data;
      if (res.state !== 'none' && !(res.state === 'rejected' && !res.mine)) {
        setBarcodeMatch(res);
      } else {
        setBarcodeMatch(null);
      }
    } catch {
      // If lookup fails, let the seller continue with the form.
    }
  };

  const types = useQuery({
    queryKey: ['seller-product-types'],
    queryFn: async () => (await sellerApi.request('GET /seller/product-types')).data,
  });

  const photoRead = useQuery({
    queryKey: ['seller-photo-read'],
    queryFn: async () => (await sellerApi.request('GET /seller/products/read-photos')).data,
  });

  /** Fill the form from the pack. Only what was read is filled; the rest stays as the seller left it. */
  const applyRead = (r: SellerPackRead) => {
    const f = r.fields;
    const marks: Partial<Record<PhotoField, FromPhoto>> = {};
    const take = <T,>(key: PhotoField, field: SellerPackField<T>, set: (v: T) => void) => {
      if (field.value === null) return;
      set(field.value);
      marks[key] = field.sure ? 'sure' : 'check';
    };

    const type = (types.data ?? []).find((t) => t.id === f.productTypeId.value);
    if (type) {
      setSelectedType(type);
      setFoodMark(type.requiresFssai ? 'veg' : null);
      marks.type = f.productTypeId.sure ? 'sure' : 'check';
      if (!genericNameEdited && !f.genericName.value) setGenericName(type.name);
    }
    take('title', f.name, setTitle);
    take('genericName', f.genericName, (v) => {
      setGenericName(v);
      setGenericNameEdited(true);
    });
    take('brandName', f.brand, setBrandName);
    take('foodMark', f.foodMark, setFoodMark);
    // A scanned barcode always wins over one read off a photo
    if (!initialBarcode) take('barcode', f.barcode, setBarcode);
    if (f.netQuantity.value !== null && f.netQuantityUnit.value !== null) {
      setNetQuantity(String(f.netQuantity.value));
      setUnit(f.netQuantityUnit.value);
      marks.pack = f.netQuantity.sure && f.netQuantityUnit.sure ? 'sure' : 'check';
    }
    take('mrp', f.mrp, (paise) => setMrpRupees(String(paise / 100)));

    const details = [
      f.ingredients.value ? `Ingredients: ${f.ingredients.value}` : null,
      f.allergens.value ? `Allergens: ${f.allergens.value}` : null,
      f.shelfLife.value ? `Shelf life: ${f.shelfLife.value}` : null,
    ].filter(Boolean);
    if (details.length) {
      setDescription(details.join('\n').slice(0, 1000));
      marks.description = [f.ingredients, f.allergens, f.shelfLife].every((x) => x.value === null || x.sure) ? 'sure' : 'check';
    }

    setFromPhoto(marks);
    setRead(r);
    setKeptReadPhotos(r.photos.map((url, index) => ({ index, url })).slice(0, Math.max(0, 5 - newPhotos.length)));
    setPrimaryPos(0);
    setError(null);
    if (!initialBarcode && f.barcode.value) {
      void checkBarcode(f.barcode.value);
    }
  };

  const pickProductPhoto = async (from: 'camera' | 'gallery') => {
    setError(null);
    const room = 5 - (keptReadPhotos.length + newPhotos.length);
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
      setNewPhotos((prev) => [...prev, ...uris].slice(0, Math.max(0, 5 - keptReadPhotos.length)));
    } catch {
      setError('Could not add that photo.');
    }
  };

  const declarationFromPack = read
    ? [read.fields.manufacturerName, read.fields.countryOfOrigin, read.fields.fssaiLicence].some((x) => x.value !== null)
    : false;

  const filteredTypes = useMemo(() => {
    const q = typeSearch.trim().toLowerCase();
    const all = types.data ?? [];
    if (!q) return all;
    return all.filter((t) => t.name.toLowerCase().includes(q) || t.categoryName.toLowerCase().includes(q));
  }, [types.data, typeSearch]);

  const create = useMutation({
    mutationFn: async (body: CreateSellerProductRequest | FormData) => (await sellerApi.request('POST /seller/products', { body })).data,
    onSuccess: () => {
      void qc.invalidateQueries({ queryKey: ['seller-products'] });
      void qc.invalidateQueries({ queryKey: ['seller-dashboard'] });
      // New products are checked by our team before customers can buy them
      router.replace({ pathname: '/seller/products', params: { submitted: '1' } });
    },
    onError: (e) => {
      setError(isApiError(e) ? e.message : 'Could not create product.');
    },
  });

  const nextStep = () => {
    setError(null);
    if (!selectedType) {
      setError('Tap a product type first.');
      return;
    }
    if (title.trim().length < 2) {
      setError('Enter the product name.');
      return;
    }
    setStep(2);
  };

  const publish = async () => {
    if (!selectedType) return;
    setError(null);
    const q = Number.parseFloat(netQuantity);
    const price = Math.round(Number.parseFloat(priceRupees) * 100);
    const mrp = Math.round(Number.parseFloat(mrpRupees || priceRupees) * 100);
    const st = Number.parseInt(stock, 10);

    if (!Number.isFinite(q) || q <= 0) {
      setError('Enter a valid pack quantity.');
      return;
    }
    if (!Number.isFinite(price) || price < 100) {
      setError('Enter selling price in ₹ (at least ₹1).');
      return;
    }
    if (!Number.isFinite(mrp) || mrp < price) {
      setError('MRP must be equal to or higher than selling price.');
      return;
    }
    if (!Number.isFinite(st) || st < 0) {
      setError('Enter a valid stock quantity.');
      return;
    }

    const totalPhotos = keptReadPhotos.length + newPhotos.length;
    const clampedPrimary = totalPhotos > 0 ? Math.min(primaryPos, totalPhotos - 1) : 0;
    const customPhotos = newPhotos.length > 0 || (read !== null && keptReadPhotos.length !== read.photos.length) || clampedPrimary > 0;

    if (customPhotos) {
      const form = new FormData();
      form.append('verticalId', selectedType.id);
      form.append('title', title.trim());
      if (genericName.trim()) form.append('genericName', genericName.trim());
      if (brandName.trim()) form.append('brandName', brandName.trim());
      if (foodMark) form.append('foodMark', foodMark);
      if (barcode.trim()) form.append('barcode', barcode.trim());
      form.append('netQuantity', String(q));
      form.append('netQuantityUnit', unit);
      form.append('mrp', String(mrp));
      form.append('price', String(price));
      form.append('stock', String(st));
      if (description.trim()) form.append('description', description.trim());
      if (read?.readId) {
        form.append('photoReadId', read.readId);
        for (const p of keptReadPhotos) form.append('keepReadPhotoIndexes[]', String(p.index));
      }
      form.append('primaryIndex', String(clampedPrimary));
      for (const [i, uri] of newPhotos.entries()) {
        const name = `product-${i + 1}.jpg`;
        if (Platform.OS === 'web') {
          const blob = await (await fetch(uri)).blob();
          form.append('images[]', blob, name);
        } else {
          const file = new File(uri);
          const part = { name, type: 'image/jpeg', bytes: () => file.bytes() };
          form.append('images[]', part as unknown as Blob);
        }
      }
      create.mutate(form);
      return;
    }

    create.mutate({
      verticalId: selectedType.id,
      title: title.trim(),
      genericName: genericName.trim() || undefined,
      brandName: brandName.trim() || undefined,
      foodMark,
      barcode: barcode.trim() || undefined,
      netQuantity: q,
      netQuantityUnit: unit,
      mrp,
      price,
      stock: st,
      description: description.trim() || undefined,
      photoReadId: read?.readId,
    });
  };

  return (
    <View className="flex-1 bg-surface-sunken">
      <View className="border-b border-surface-line bg-surface px-4 pb-3" style={{ paddingTop: insets.top + 10 }}>
        <View className="flex-row items-center justify-between">
          <Pressable onPress={() => (step === 2 ? setStep(1) : router.back())} className="flex-row items-center gap-2">
            <Ionicons name="arrow-back" size={22} color={colors.ink.DEFAULT} />
            <Text variant="heading">Add Product</Text>
          </Pressable>
          <Text variant="caption" tone="primary">
            Step {step} of 2
          </Text>
        </View>
        <View className="mt-3 flex-row gap-2">
          <View className="h-1.5 flex-1 rounded-full bg-primary" />
          <View className={cn('h-1.5 flex-1 rounded-full', step === 2 ? 'bg-primary' : 'bg-surface-line')} />
        </View>
      </View>

      <ScrollView {...keypad.scrollProps} contentContainerStyle={{ padding: 16, gap: 14, paddingBottom: 40 + keypad.pad }}>
        {barcodeMatch ? (
          <View className="gap-3 rounded-xl border border-surface-line bg-surface p-4">
            <Text variant="caption" tone="muted">
              Barcode: {barcodeMatch.barcode}
            </Text>
            <BarcodeMatchCard
              match={barcodeMatch}
              onListingChange={(listing) => {
                setBarcodeMatch({ ...barcodeMatch, listing });
                void qc.invalidateQueries({ queryKey: ['seller-products'] });
                void qc.invalidateQueries({ queryKey: ['seller-dashboard'] });
              }}
            />
            <Button
              title="Use a different barcode"
              look="outline"
              onPress={() => {
                setBarcodeMatch(null);
                setBarcode('');
              }}
            />
          </View>
        ) : step === 1 ? (
          <>
            {read ? (
              <View className="gap-2 rounded-xl border border-surface-line bg-surface p-3">
                <View className="flex-row items-center justify-between">
                  <View className="flex-row items-center gap-2">
                    <Ionicons name="checkmark-circle" size={18} color={colors.primary.DEFAULT} />
                    <Text variant="label">Filled from your photos</Text>
                  </View>
                  <Pressable
                    onPress={() => {
                      setRead(null);
                      setFromPhoto({});
                    }}
                  >
                    <Text variant="caption" tone="primary">
                      Take again
                    </Text>
                  </Pressable>
                </View>
                <Text variant="caption" tone="muted">
                  Check every field marked below; amber ones were unclear. Your photos become the product photos.
                  {declarationFromPack ? ' Maker, origin and FSSAI number will be ready in your product declaration on the website.' : ''}
                </Text>
              </View>
            ) : photoRead.data?.enabled ? (
              <SnapToAdd
                maxPhotos={photoRead.data.maxPhotos}
                remainingToday={photoRead.data.remainingToday}
                barcode={barcode}
                onBarcodeScanned={(code) => void checkBarcode(code)}
                onBarcodeMatch={(match) => setBarcodeMatch(match)}
                onRead={applyRead}
              />
            ) : null}

            <View className="gap-2 rounded-xl border border-surface-line bg-surface p-3">
              <View className="flex-row items-center justify-between">
                <Text variant="label">Product Photos (up to 5)</Text>
                <Text variant="caption" tone="muted">
                  {keptReadPhotos.length + newPhotos.length}/5
                </Text>
              </View>
              <Text variant="caption" tone="muted">
                Remove back-label shots if needed, add clean front photos, and tap one to set it as the Main storefront image.
              </Text>
              {keptReadPhotos.length + newPhotos.length > 0 ? (
                <View className="flex-row flex-wrap gap-2">
                  {[
                    ...keptReadPhotos.map((p) => ({ kind: 'read' as const, key: `r-${p.index}`, uri: p.url, readIndex: p.index })),
                    ...newPhotos.map((uri, idx) => ({ kind: 'new' as const, key: `n-${uri}-${idx}`, uri, newIdx: idx })),
                  ].map((item, pos) => {
                    const isMain = pos === Math.min(primaryPos, keptReadPhotos.length + newPhotos.length - 1);
                    return (
                      <View key={item.key} className="relative items-center gap-1">
                        <Pressable onPress={() => setPrimaryPos(pos)}>
                          <Image
                            source={{ uri: item.uri }}
                            style={{ width: 72, height: 72, borderRadius: 8, borderWidth: isMain ? 2 : 0, borderColor: colors.primary.DEFAULT }}
                            contentFit="cover"
                          />
                        </Pressable>
                        <Pressable
                          onPress={() => {
                            if (item.kind === 'read') {
                              setKeptReadPhotos((all) => all.filter((x) => x.index !== item.readIndex));
                            } else {
                              setNewPhotos((all) => all.filter((_, j) => j !== item.newIdx));
                            }
                            setPrimaryPos(0);
                          }}
                          className="absolute -right-2 -top-2 rounded-full bg-surface"
                          accessibilityLabel="Remove photo"
                        >
                          <Ionicons name="close-circle" size={22} color={colors.ink.muted} />
                        </Pressable>
                        <Pressable onPress={() => setPrimaryPos(pos)}>
                          <Text variant="tiny" tone={isMain ? 'primary' : 'muted'}>
                            {isMain ? 'Main' : 'Set Main'}
                          </Text>
                        </Pressable>
                      </View>
                    );
                  })}
                </View>
              ) : null}
              {keptReadPhotos.length + newPhotos.length < 5 ? (
                <View className="flex-row gap-2">
                  <View className="flex-1">
                    <Button title="Take photo" look="outline" onPress={() => void pickProductPhoto('camera')} />
                  </View>
                  <View className="flex-1">
                    <Button title="From gallery" look="outline" onPress={() => void pickProductPhoto('gallery')} />
                  </View>
                </View>
              ) : null}
            </View>

            <View className="gap-1.5">
              <Text variant="label">Product Name</Text>
              <TextInput
                value={title}
                onChangeText={setTitle}
                placeholder="e.g. Amul Gold Milk"
                placeholderTextColor={colors.ink.faint}
                className={cn('h-12 rounded-lg border bg-surface px-3 text-base text-ink', photoBorder(fromPhoto.title))}
              />
              <PhotoTag state={fromPhoto.title} />
            </View>

            <View className="gap-1.5">
              <Text variant="label">Generic Name</Text>
              <TextInput
                value={genericName}
                onChangeText={(v) => {
                  setGenericName(v);
                  setGenericNameEdited(v.trim() !== '');
                }}
                placeholder="e.g. Biscuits"
                placeholderTextColor={colors.ink.faint}
                className={cn('h-12 rounded-lg border bg-surface px-3 text-base text-ink', photoBorder(fromPhoto.genericName))}
              />
              <PhotoTag state={fromPhoto.genericName} />
            </View>

            <View className="gap-2">
              <Text variant="label">Product Type</Text>
              <PhotoTag state={fromPhoto.type} />
              <TextInput
                value={typeSearch}
                onChangeText={setTypeSearch}
                placeholder="Filter types (e.g. milk, vegetables, chips)..."
                placeholderTextColor={colors.ink.faint}
                className="h-10 rounded-lg border border-surface-line bg-surface px-3 text-sm text-ink"
              />
              {types.isPending ? (
                <ActivityIndicator color={colors.primary.DEFAULT} />
              ) : (
                <View className="flex-row flex-wrap gap-2">
                  {filteredTypes.map((t) => {
                    const active = selectedType?.id === t.id;
                    return (
                      <Pressable
                        key={t.id}
                        onPress={() => {
                          setSelectedType(t);
                          setFoodMark(t.requiresFssai ? 'veg' : null);
                          if (!genericNameEdited || genericName.trim() === '' || genericName === selectedType?.name) {
                            setGenericName(t.name);
                            setGenericNameEdited(false);
                          }
                        }}
                        className={cn(
                          'rounded-full border px-3 py-1.5',
                          active ? 'border-primary bg-primary-50' : 'border-surface-line bg-surface'
                        )}
                      >
                        <Text variant="caption" tone={active ? 'primary' : 'default'}>
                          {t.name}
                        </Text>
                      </Pressable>
                    );
                  })}
                </View>
              )}
            </View>

            <View className="gap-1.5">
              <Text variant="label">Brand (optional)</Text>
              <TextInput
                value={brandName}
                onChangeText={setBrandName}
                placeholder="Leave blank to use store name"
                placeholderTextColor={colors.ink.faint}
                className={cn('h-11 rounded-lg border bg-surface px-3 text-sm text-ink', photoBorder(fromPhoto.brandName))}
              />
              <PhotoTag state={fromPhoto.brandName} />
            </View>

            <View className="gap-2">
              <Text variant="label">Food Mark</Text>
              <PhotoTag state={fromPhoto.foodMark} />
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

            <Button title="Next: Size, Price & Stock →" size="lg" onPress={nextStep} />
          </>
        ) : (
          <>
            <View className="rounded-xl border border-surface-line bg-surface p-3">
              <Text variant="label">{title.trim()}</Text>
              <Text variant="caption" tone="muted">
                {selectedType?.name}
                {brandName.trim() ? ` · ${brandName.trim()}` : ''}
              </Text>
            </View>

            <View className="gap-2">
              <Text variant="label">Quick Pack Size</Text>
              <PhotoTag state={fromPhoto.pack} />
              <View className="flex-row flex-wrap gap-2">
                {PACK_PRESETS.map((p) => {
                  const active = netQuantity === p.qty && unit === p.unit;
                  return (
                    <Pressable
                      key={p.label}
                      onPress={() => {
                        setNetQuantity(p.qty);
                        setUnit(p.unit);
                      }}
                      className={cn(
                        'rounded-full border px-3 py-1.5',
                        active ? 'border-primary bg-primary-50' : 'border-surface-line bg-surface'
                      )}
                    >
                      <Text variant="caption" tone={active ? 'primary' : 'default'}>
                        {p.label}
                      </Text>
                    </Pressable>
                  );
                })}
              </View>
              <View className="flex-row gap-2 mt-1">
                <TextInput
                  value={netQuantity}
                  onChangeText={setNetQuantity}
                  keyboardType="decimal-pad"
                  placeholder="Qty"
                  className={cn('h-11 w-24 rounded-lg border bg-surface px-3 text-base text-ink', photoBorder(fromPhoto.pack))}
                />
                <View className="flex-1 flex-row flex-wrap gap-1.5">
                  {UNITS.map((u) => (
                    <Pressable
                      key={u.key}
                      onPress={() => setUnit(u.key)}
                      className={cn(
                        'rounded-lg border px-3 py-2',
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

            <View className="flex-row gap-3">
              <View className="flex-1 gap-1">
                <Text variant="label">Selling Price (₹)</Text>
                <TextInput
                  value={priceRupees}
                  onChangeText={setPriceRupees}
                  keyboardType="decimal-pad"
                  placeholder="e.g. 55"
                  placeholderTextColor={colors.ink.faint}
                  className="h-12 rounded-lg border border-surface-line bg-surface px-3 text-base text-ink"
                />
              </View>
              <View className="flex-1 gap-1">
                <Text variant="label">MRP (₹ optional)</Text>
                <TextInput
                  value={mrpRupees}
                  onChangeText={setMrpRupees}
                  keyboardType="decimal-pad"
                  placeholder={priceRupees || 'Same as price'}
                  placeholderTextColor={colors.ink.faint}
                  className={cn('h-12 rounded-lg border bg-surface px-3 text-base text-ink', photoBorder(fromPhoto.mrp))}
                />
                <PhotoTag state={fromPhoto.mrp} />
              </View>
            </View>

            <View className="gap-2">
              <Text variant="label">Opening Stock</Text>
              <View className="flex-row items-center gap-2">
                <TextInput
                  value={stock}
                  onChangeText={setStock}
                  keyboardType="number-pad"
                  className="h-11 w-24 rounded-lg border border-surface-line bg-surface px-3 text-base text-ink"
                />
                <View className="flex-1 flex-row gap-1.5">
                  {STOCK_PRESETS.map((s) => (
                    <Pressable
                      key={s}
                      onPress={() => setStock(s)}
                      className={cn(
                        'flex-1 items-center rounded-lg border py-2.5',
                        stock === s ? 'border-primary bg-primary-50' : 'border-surface-line bg-surface'
                      )}
                    >
                      <Text variant="caption" tone={stock === s ? 'primary' : 'default'}>
                        {s}
                      </Text>
                    </Pressable>
                  ))}
                </View>
              </View>
            </View>

            <View className="gap-1">
              <Text variant="label">Barcode (optional)</Text>
              <View className="flex-row gap-2">
                <TextInput
                  value={barcode}
                  onChangeText={setBarcode}
                  keyboardType="number-pad"
                  placeholder="EAN / UPC barcode"
                  placeholderTextColor={colors.ink.faint}
                  className={cn('h-11 flex-1 rounded-lg border bg-surface px-3 text-sm text-ink', photoBorder(fromPhoto.barcode))}
                />
                <BarcodeScanButton
                  onScanned={(code) => {
                    setFromPhoto((m) => ({ ...m, barcode: undefined }));
                    void checkBarcode(code);
                  }}
                />
              </View>
              <PhotoTag state={fromPhoto.barcode} />
            </View>

            <View className="gap-1">
              <Text variant="label">Description (optional)</Text>
              <TextInput
                value={description}
                onChangeText={setDescription}
                multiline
                maxLength={1000}
                placeholder="Ingredients, allergens, shelf life…"
                placeholderTextColor={colors.ink.faint}
                className={cn('min-h-20 rounded-lg border bg-surface px-3 py-2 text-sm text-ink', photoBorder(fromPhoto.description))}
                style={{ textAlignVertical: 'top' }}
              />
              <PhotoTag state={fromPhoto.description} />
            </View>

            <Button
              title={create.isPending ? 'Publishing...' : 'Publish Product'}
              look="accent"
              size="lg"
              disabled={create.isPending}
              onPress={() => void publish()}
            />
          </>
        )}

        {error ? (
          <Text variant="caption" tone="danger">
            {error}
          </Text>
        ) : null}
      </ScrollView>
    </View>
  );
}
