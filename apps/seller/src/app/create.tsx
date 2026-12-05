import Ionicons from '@expo/vector-icons/Ionicons';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { router, useLocalSearchParams } from 'expo-router';
import { useMemo, useState } from 'react';
import { ActivityIndicator, KeyboardAvoidingView, Platform, Pressable, ScrollView, TextInput, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { isApiError } from '@sprynt/api';
import { colors } from '@sprynt/brand';
import type { CreateSellerProductRequest, SellerProductType } from '@sprynt/types';
import { Button, cn, Text } from '@sprynt/ui';

import { api } from '@/lib/api';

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

export default function CreateProduct() {
  const insets = useSafeAreaInsets();
  const qc = useQueryClient();
  const { barcode: initialBarcode } = useLocalSearchParams<{ barcode?: string }>();

  const [step, setStep] = useState<1 | 2>(1);
  const [typeSearch, setTypeSearch] = useState('');
  const [selectedType, setSelectedType] = useState<SellerProductType | null>(null);
  const [title, setTitle] = useState('');
  const [brandName, setBrandName] = useState('');
  const [foodMark, setFoodMark] = useState<Mark>('veg');
  const [barcode, setBarcode] = useState(initialBarcode ?? '');
  const [netQuantity, setNetQuantity] = useState('500');
  const [unit, setUnit] = useState<Unit>('g');
  const [priceRupees, setPriceRupees] = useState('');
  const [mrpRupees, setMrpRupees] = useState('');
  const [stock, setStock] = useState('25');
  const [error, setError] = useState<string | null>(null);

  const types = useQuery({
    queryKey: ['seller-product-types'],
    queryFn: async () => (await api.request('GET /seller/product-types')).data,
  });

  const filteredTypes = useMemo(() => {
    const q = typeSearch.trim().toLowerCase();
    const all = types.data ?? [];
    if (!q) return all;
    return all.filter((t) => t.name.toLowerCase().includes(q) || t.categoryName.toLowerCase().includes(q));
  }, [types.data, typeSearch]);

  const create = useMutation({
    mutationFn: async (body: CreateSellerProductRequest) => (await api.request('POST /seller/products', { body })).data,
    onSuccess: () => {
      void qc.invalidateQueries({ queryKey: ['seller-products'] });
      void qc.invalidateQueries({ queryKey: ['seller-dashboard'] });
      // New products are checked by our team before customers can buy them
      router.replace({ pathname: '/products', params: { submitted: '1' } });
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

  const publish = () => {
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

    create.mutate({
      verticalId: selectedType.id,
      title: title.trim(),
      brandName: brandName.trim() || undefined,
      foodMark,
      barcode: barcode.trim() || undefined,
      netQuantity: q,
      netQuantityUnit: unit,
      mrp,
      price,
      stock: st,
    });
  };

  return (
    <KeyboardAvoidingView behavior={Platform.OS === 'ios' ? 'padding' : 'height'} className="flex-1 bg-surface-sunken">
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

      <ScrollView contentContainerStyle={{ padding: 16, gap: 14, paddingBottom: 40 }} keyboardShouldPersistTaps="handled">
        {step === 1 ? (
          <>
            <View className="gap-1.5">
              <Text variant="label">Product Name</Text>
              <TextInput
                value={title}
                onChangeText={setTitle}
                placeholder="e.g. Amul Gold Milk"
                placeholderTextColor={colors.ink.faint}
                className="h-12 rounded-lg border border-surface-line bg-surface px-3 text-base text-ink"
              />
            </View>

            <View className="gap-2">
              <Text variant="label">Product Type</Text>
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
                  className="h-11 w-24 rounded-lg border border-surface-line bg-surface px-3 text-base text-ink"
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
                  className="h-12 rounded-lg border border-surface-line bg-surface px-3 text-base text-ink"
                />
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
              <TextInput
                value={barcode}
                onChangeText={setBarcode}
                keyboardType="number-pad"
                placeholder="EAN / UPC barcode"
                placeholderTextColor={colors.ink.faint}
                className="h-11 rounded-lg border border-surface-line bg-surface px-3 text-sm text-ink"
              />
            </View>

            <Button
              title={create.isPending ? 'Publishing...' : 'Publish Product'}
              look="accent"
              size="lg"
              disabled={create.isPending}
              onPress={publish}
            />
          </>
        )}

        {error ? (
          <Text variant="caption" tone="danger">
            {error}
          </Text>
        ) : null}
      </ScrollView>
    </KeyboardAvoidingView>
  );
}
